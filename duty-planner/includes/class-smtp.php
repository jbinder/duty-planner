<?php
namespace DutyPlanner;

defined( 'ABSPATH' ) || exit;

/**
 * Optional SMTP server for the plugin's own emails only. Other mail on the site is not touched.
 *
 * The password is stored encrypted with a key derived from the WordPress salts, or set as
 * DUTYPLAN_SMTP_PASSWORD in wp-config.php, which then wins over the stored one.
 */
class Smtp {

	const ENCRYPTIONS = array( 'tls', 'ssl', '' );

	/** PHPMailer properties set for our mails and restored afterwards. */
	const PROPS = array( 'Mailer', 'Host', 'Port', 'SMTPSecure', 'SMTPAutoTLS', 'SMTPAuth', 'Username', 'Password', 'Timeout' );

	/**
	 * Server settings to send with, or null to send through wp_mail() as configured for the site.
	 *
	 * @return array{host:string,port:int,encryption:string,username:string,password:string}|null
	 */
	public static function config(): ?array {
		$settings = Settings::all();
		if ( empty( $settings['smtp_enabled'] ) || '' === (string) $settings['smtp_host'] ) {
			return null;
		}
		return array(
			'host'       => (string) $settings['smtp_host'],
			'port'       => (int) $settings['smtp_port'],
			'encryption' => (string) $settings['smtp_encryption'],
			'username'   => (string) $settings['smtp_username'],
			'password'   => self::password_from_constant() ?? self::decrypt( (string) $settings['smtp_password'] ),
		);
	}

	/** How the plugin's mails go out right now, for the test email. */
	public static function describe(): string {
		$config = self::config();
		if ( ! $config ) {
			return __( 'the site\'s normal mail (wp_mail)', 'duty-planner' );
		}
		/* translators: 1: SMTP host, 2: port */
		return sprintf( __( 'the SMTP server %1$s:%2$d', 'duty-planner' ), $config['host'], $config['port'] );
	}

	public static function password_from_constant(): ?string {
		return defined( 'DUTYPLAN_SMTP_PASSWORD' ) ? (string) DUTYPLAN_SMTP_PASSWORD : null;
	}

	/**
	 * Points PHPMailer at the configured server.
	 *
	 * @param \PHPMailer\PHPMailer\PHPMailer $mailer
	 * @return array<string,mixed> The previous values, for restore().
	 */
	public static function apply( $mailer, array $config ): array {
		$previous = array();
		foreach ( self::PROPS as $prop ) {
			$previous[ $prop ] = $mailer->$prop;
		}
		$mailer->isSMTP();
		$mailer->Host        = $config['host'];
		$mailer->Port        = $config['port'];
		$mailer->SMTPSecure  = $config['encryption'];
		// "None" really means none: no automatic switch to STARTTLS.
		$mailer->SMTPAutoTLS = '' !== $config['encryption'];
		$mailer->SMTPAuth    = '' !== $config['username'];
		$mailer->Username    = $config['username'];
		$mailer->Password    = $config['password'];
		// PHPMailer waits 5 minutes by default, far too long for a cron run or a button press.
		$mailer->Timeout     = 15;
		return $previous;
	}

	/**
	 * PHPMailer is shared by every wp_mail() call in a request: put it back as it was.
	 *
	 * @param \PHPMailer\PHPMailer\PHPMailer $mailer
	 */
	public static function restore( $mailer, array $previous ): void {
		foreach ( $previous as $prop => $value ) {
			$mailer->$prop = $value;
		}
	}

	public static function encrypt( string $plain ): string {
		if ( '' === $plain ) {
			return '';
		}
		$nonce = random_bytes( SODIUM_CRYPTO_SECRETBOX_NONCEBYTES );
		return base64_encode( $nonce . sodium_crypto_secretbox( $plain, $nonce, self::key() ) );
	}

	/** Empty if nothing is stored or it can't be decrypted (e.g. the salts in wp-config.php changed). */
	public static function decrypt( string $stored ): string {
		$raw = base64_decode( $stored, true );
		if ( false === $raw || strlen( $raw ) <= SODIUM_CRYPTO_SECRETBOX_NONCEBYTES ) {
			return '';
		}
		$plain = sodium_crypto_secretbox_open(
			substr( $raw, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES ),
			substr( $raw, 0, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES ),
			self::key()
		);
		return false === $plain ? '' : $plain;
	}

	private static function key(): string {
		return hash( 'sha256', 'duty-planner-smtp|' . wp_salt( 'auth' ), true );
	}
}
