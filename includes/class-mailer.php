<?php
/**
 * Low-level sender. Builds one PHPMailer message per recipient.
 *
 * Transport "mail" uses the web server's own mail system (no third party).
 * Transport "smtp" sends through any SMTP mailbox, so the plugin keeps
 * working if the site moves to another host.
 */

namespace TES_Mailer;

defined( 'ABSPATH' ) || exit;

class Mailer {

	/** @var \PHPMailer\PHPMailer\SMTP|null Shared SMTP connection across a batch. */
	private static $smtp = null;

	public static function hooks() {
		// Sign all other site email (WooCommerce receipts, etc.) with our DKIM key too.
		add_action( 'phpmailer_init', array( __CLASS__, 'sign_site_mail' ), 9999 );
	}

	public static function sign_site_mail( $phpmailer ) {
		if ( ! Settings::get( 'dkim_sign_all' ) || ! empty( $phpmailer->DKIM_domain ) ) {
			return;
		}
		Dkim::sign( $phpmailer );
	}

	private static function load_phpmailer() {
		if ( ! class_exists( '\PHPMailer\PHPMailer\PHPMailer' ) ) {
			require_once ABSPATH . WPINC . '/PHPMailer/PHPMailer.php';
			require_once ABSPATH . WPINC . '/PHPMailer/SMTP.php';
			require_once ABSPATH . WPINC . '/PHPMailer/Exception.php';
		}
	}

	/**
	 * Sign in to the SMTP server without sending anything.
	 *
	 * @param array $s transport, smtp_host, smtp_port, smtp_secure, smtp_user, smtp_pass.
	 * @return string Empty when the login works or SMTP is off, otherwise the reason.
	 */
	public static function login_error( array $s ) {
		if ( 'smtp' !== $s['transport'] || ! $s['smtp_host'] ) {
			return '';
		}
		self::load_phpmailer();
		$m             = new \PHPMailer\PHPMailer\PHPMailer( true );
		$m->Timeout    = 15;
		$m->Host       = $s['smtp_host'];
		$m->Port       = (int) $s['smtp_port'];
		$m->SMTPSecure = $s['smtp_secure'];
		$m->SMTPAuth   = (bool) $s['smtp_user'];
		$m->Username   = $s['smtp_user'];
		$m->Password   = $s['smtp_pass'];
		$m->isSMTP();
		try {
			$ok = $m->smtpConnect();
			$m->smtpClose();
			return $ok ? '' : 'SMTP Error: Could not connect.';
		} catch ( \Throwable $e ) {
			return $e->getMessage();
		}
	}

	/**
	 * Build a configured message without sending it.
	 *
	 * @param string $to      Recipient address.
	 * @param string $subject Subject line.
	 * @param string $html    HTML body.
	 * @param array  $args    unsubscribe_url, one_click_url, bulk (bool), text,
	 *                        from_name and from_email (override the settings; the address must be on a domain verified in Amazon SES), list_id (List-Id header, for Gmail "list:" filters).
	 * @return PHPMailer_Ext
	 */
	public static function build( $to, $subject, $html, $args = array() ) {
		self::load_phpmailer();
		$s = Settings::all();
		$m = new PHPMailer_Ext( true );

		if ( 'smtp' === $s['transport'] && $s['smtp_host'] ) {
			if ( null === self::$smtp ) {
				self::$smtp = new \PHPMailer\PHPMailer\SMTP();
			}
			$m->setSMTPInstance( self::$smtp );
			$m->SMTPKeepAlive = true;
			// PHPMailer waits 300 seconds by default. A hung connection then held the queue lock,
			// and the next tick marked that tick's whole batch as stuck. Fail fast instead.
			$m->Timeout = 15;
			$m->isSMTP();
			$m->Host       = $s['smtp_host'];
			$m->Port       = (int) $s['smtp_port'];
			$m->SMTPSecure = $s['smtp_secure'];
			$m->SMTPAuth   = (bool) $s['smtp_user'];
			$m->Username   = $s['smtp_user'];
			$m->Password   = $s['smtp_pass'];
		} else {
			$m->isMail();
		}

		$m->CharSet  = 'UTF-8';
		$m->Encoding = 'quoted-printable';
		$m->XMailer  = ' ';
		$m->setFrom( ! empty( $args['from_email'] ) ? $args['from_email'] : $s['from_email'], ! empty( $args['from_name'] ) ? $args['from_name'] : $s['from_name'], false );
		$m->Sender = $s['bounce_email'] ? $s['bounce_email'] : $s['from_email'];
		// Amazon SES (Mail Manager relay) replaces the envelope sender and always returns bounces
		// to the From address (info@, which forwards to Gmail). A Return-Path header does not change
		// that (tested 2026-11-16). A Gmail filter forwards those bounces to bounce_email instead.
		if ( $s['reply_to'] && empty( $args['from_email'] ) ) {
			$m->addReplyTo( $s['reply_to'] );
		}
		$m->addAddress( $to );
		$m->MessageID = sprintf( '<%s@%s>', wp_generate_uuid4(), Dkim::domain() );
		$m->Subject   = $subject;
		$m->isHTML( true );
		$m->Body    = $html;
		$m->AltBody = $args['text'] ?? self::html_to_text( $html );

		if ( ! empty( $args['one_click_url'] ) ) {
			// The mailto version goes to the bounce mailbox, which Bounces::process() reads.
			// The subject carries the token, so the right row unsubscribes even from a forwarding address.
			$token  = (string) wp_parse_url( $args['one_click_url'], PHP_URL_QUERY );
			parse_str( $token, $q );
			$mailto = ( $s['bounce_email'] ? $s['bounce_email'] : $s['from_email'] ) . '?subject=unsubscribe' . ( ! empty( $q['t'] ) ? '-' . $q['t'] : '' );
			$m->addRawHeader( 'List-Unsubscribe', '<' . $args['one_click_url'] . '>, <mailto:' . $mailto . '>' );
			$m->addRawHeader( 'List-Unsubscribe-Post', 'List-Unsubscribe=One-Click' );
		}
		if ( ! empty( $args['bulk'] ) ) {
			$m->addCustomHeader( 'Precedence', 'bulk' );
		}
		if ( ! empty( $args['list_id'] ) ) {
			$m->addCustomHeader( 'List-Id', $args['list_id'] );
		}

		// Our DKIM key covers only our own domain. Amazon SES signs the others (bryantcook.com) itself.
		if ( str_ends_with( strtolower( $m->From ), '@' . Dkim::domain() ) ) {
			Dkim::sign( $m );
		}
		return $m;
	}

	/** Send one message. Returns true or WP_Error. */
	public static function send( $to, $subject, $html, $args = array() ) {
		try {
			$m = self::build( $to, $subject, $html, $args );
			$m->send();
			return true;
		} catch ( \Throwable $e ) {
			return new \WP_Error( 'tes_mailer_send', $e->getMessage() );
		}
	}

	/** Plain-text version of an HTML email. */
	public static function html_to_text( $html ) {
		$t = preg_replace( '#<(head|style|script)[^>]*>.*?</\1>#si', '', $html );
		$t = preg_replace( '#<div[^>]*class="preheader"[^>]*>.*?</div>#si', '', $t );
		$t = preg_replace_callback(
			'#<a[^>]+href="([^"]+)"[^>]*>(.*?)</a>#si',
			static function ( $m ) {
				$label = trim( wp_strip_all_tags( $m[2] ) );
				$url   = html_entity_decode( $m[1] );
				if ( '' === $label ) {
					return '';
				}
				return ( $label === $url ) ? $url : "{$label} ( {$url} )";
			},
			$t
		);
		$t = preg_replace( '#<br\s*/?>#i', "\n", $t );
		$t = preg_replace( '#</(p|h[1-6]|tr|li|table)>#i', "\n\n", $t );
		$t = html_entity_decode( wp_strip_all_tags( $t ), ENT_QUOTES, 'UTF-8' );
		$t = preg_replace( "/[ \t\x{00A0}\x{200C}]+/u", ' ', $t );
		$t = preg_replace( "/ *\n */", "\n", $t );
		$t = preg_replace( "/\n{3,}/", "\n\n", $t );
		return trim( $t );
	}
}
