<?php
/**
 * DKIM key management and DNS checks (SPF, DKIM, DMARC).
 *
 * DKIM = a digital signature on each email that proves it came from theepicstorm.com.
 * The private key stays in the database. The public key goes in DNS.
 */

namespace TES_Mailer;

defined( 'ABSPATH' ) || exit;

class Dkim {

	const KEY_OPTION = 'tes_mailer_dkim_private';

	public static function ensure_key() {
		if ( get_option( self::KEY_OPTION ) ) {
			return;
		}
		$res = openssl_pkey_new(
			array(
				'private_key_bits' => 2048,
				'private_key_type' => OPENSSL_KEYTYPE_RSA,
			)
		);
		if ( ! $res ) {
			return;
		}
		openssl_pkey_export( $res, $pem );
		add_option( self::KEY_OPTION, $pem, '', false );
	}

	public static function private_key() {
		return (string) get_option( self::KEY_OPTION, '' );
	}

	public static function public_key_b64() {
		$pem = self::private_key();
		if ( ! $pem ) {
			return '';
		}
		$details = openssl_pkey_get_details( openssl_pkey_get_private( $pem ) );
		$pub     = $details['key'] ?? '';
		return preg_replace( '/-----[^-]+-----|\s+/', '', $pub );
	}

	public static function domain() {
		$from = Settings::get( 'from_email' );
		return strtolower( substr( strrchr( $from, '@' ), 1 ) );
	}

	public static function record_name() {
		return Settings::get( 'dkim_selector' ) . '._domainkey.' . self::domain();
	}

	public static function record_value() {
		return 'v=DKIM1; k=rsa; p=' . self::public_key_b64();
	}

	/** TXT records for a host name, with multi-string records joined. */
	public static function txt( $host ) {
		$out  = array();
		$recs = @dns_get_record( $host, DNS_TXT ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
		foreach ( (array) $recs as $r ) {
			$out[] = isset( $r['entries'] ) ? implode( '', $r['entries'] ) : ( $r['txt'] ?? '' );
		}
		return $out;
	}

	/** True when our public key is live in DNS. Cached for 6 hours. */
	public static function dns_ok( $fresh = false ) {
		$cached = get_transient( 'tes_mailer_dkim_ok' );
		if ( ! $fresh && false !== $cached ) {
			return '1' === $cached;
		}
		$want = self::public_key_b64();
		$ok   = false;
		if ( $want ) {
			foreach ( self::txt( self::record_name() ) as $txt ) {
				if ( false !== strpos( str_replace( array( ' ', '"' ), '', $txt ), 'p=' . $want ) ) {
					$ok = true;
				}
			}
		}
		set_transient( 'tes_mailer_dkim_ok', $ok ? '1' : '0', $ok ? 6 * HOUR_IN_SECONDS : 15 * MINUTE_IN_SECONDS );
		return $ok;
	}

	/** Report for the dashboard: each check has ok (bool), found (string), note (string). */
	public static function report() {
		$domain = self::domain();

		$spf = '';
		foreach ( self::txt( $domain ) as $t ) {
			if ( 0 === stripos( $t, 'v=spf1' ) ) {
				$spf = $t;
			}
		}
		$spf_ok   = $spf && ! preg_match( '/include:\s+/', $spf ) && ! preg_match( '/spf2\.mailchannels/', $spf );
		$spf_note = $spf ? ( $spf_ok ? 'SPF record is valid.' : 'SPF record has a syntax problem. Use the suggested value.' ) : 'No SPF record found.';

		$dmarc = '';
		foreach ( self::txt( '_dmarc.' . $domain ) as $t ) {
			if ( 0 === stripos( $t, 'v=DMARC1' ) ) {
				$dmarc = $t;
			}
		}

		return array(
			'spf'   => array(
				'ok'      => (bool) $spf_ok,
				'name'    => $domain,
				'found'   => $spf,
				'suggest' => 'v=spf1 mx include:netblocks.dreamhost.com include:relay.mailchannels.net include:_spf.google.com ~all',
				'note'    => $spf_note,
			),
			'dkim'  => array(
				'ok'      => self::dns_ok( true ),
				'name'    => self::record_name(),
				'found'   => '',
				'suggest' => self::record_value(),
				'note'    => 'Emails are signed only after this record is live.',
			),
			'dmarc' => array(
				'ok'      => (bool) $dmarc,
				'name'    => '_dmarc.' . $domain,
				'found'   => $dmarc,
				'suggest' => 'v=DMARC1; p=none; rua=mailto:' . Settings::get( 'from_email' ) . '; adkim=r; aspf=r',
				'note'    => 'Gmail and Yahoo require a DMARC record for bulk senders.',
			),
		);
	}

	/** Add DKIM signing to a PHPMailer instance. */
	public static function sign( $mailer, $force = false ) {
		if ( ! $force && ! self::dns_ok() ) {
			return;
		}
		$mailer->DKIM_domain         = self::domain();
		$mailer->DKIM_private_string = self::private_key();
		$mailer->DKIM_selector       = Settings::get( 'dkim_selector' );
		$mailer->DKIM_passphrase     = '';
		$mailer->DKIM_identity       = $mailer->From;
		$mailer->DKIM_copyHeaderFields = false;
		$mailer->DKIM_extraHeaders   = array( 'List-Unsubscribe', 'List-Unsubscribe-Post' );
	}
}
