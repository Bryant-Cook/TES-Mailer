<?php
/**
 * Bounce handling (optional).
 *
 * A bounce is an automatic "could not deliver" reply. Sending again to dead
 * addresses hurts inbox placement, so this reads a bounce mailbox over IMAP,
 * finds the failed address in each report, and marks it "cleaned".
 * Hard bounces (5.x.x) clean right away. Three soft bounces (4.x.x) also clean.
 * SES suppression notices (the address complained or bounced before) clean right away.
 * The same mailbox gets mailto unsubscribe requests from the List-Unsubscribe header.
 * A soft bounce to a domain with no mail server counts as hard. Delay warnings do not count.
 *
 * Set "bounce_email" (Return-Path) and the IMAP fields in Settings to turn it on.
 * Runs from the CLI tick only, every 30 minutes.
 */

namespace TES_Mailer;

defined( 'ABSPATH' ) || exit;

class Bounces {

	public static function enabled() {
		return function_exists( 'imap_open' ) && Settings::get( 'imap_host' ) && Settings::get( 'imap_user' ) && Settings::get( 'imap_pass' );
	}

	public static function maybe_process() {
		if ( ! self::enabled() || get_transient( 'tes_mailer_bounce_wait' ) ) {
			return;
		}
		set_transient( 'tes_mailer_bounce_wait', 1, 30 * MINUTE_IN_SECONDS );
		self::process();
	}

	/** @return array{checked:int, hard:int, soft:int, unsub:int}|\WP_Error */
	public static function process( $limit = 200 ) {
		$mbox = sprintf( '{%s:%d/imap/ssl}INBOX', Settings::get( 'imap_host' ), (int) Settings::get( 'imap_port' ) );
		$imap = @imap_open( $mbox, Settings::get( 'imap_user' ), Settings::get( 'imap_pass' ), 0, 1 ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
		if ( ! $imap ) {
			imap_errors();
			return new \WP_Error( 'imap', 'Could not open the bounce mailbox.' );
		}
		$out = array( 'checked' => 0, 'hard' => 0, 'soft' => 0, 'unsub' => 0 );
		$ids = imap_search( $imap, 'UNSEEN' ) ?: array();
		foreach ( array_slice( $ids, 0, $limit ) as $n ) {
			++$out['checked'];
			$head = imap_fetchheader( $imap, $n );
			$raw  = $head . imap_body( $imap, $n, FT_PEEK );
			// An unsubscribe request from the mailto link in the List-Unsubscribe header.
			$unsub = self::parse_unsubscribe( $head );
			if ( $unsub ) {
				Subscribers::unsubscribe( $unsub, 'mailto' );
				++$out['unsub'];
				imap_delete( $imap, $n );
				continue;
			}
			$hit = self::parse( $raw );
			if ( $hit ) {
				$sub = Subscribers::get_by_email( $hit['email'] );
				if ( $sub && 'delayed' !== $hit['type'] ) {
					if ( 'hard' === $hit['type'] || $sub->bounces + 1 >= 3 ) {
						Subscribers::update( $sub->id, array( 'status' => 'cleaned', 'bounces' => $sub->bounces + 1 ) );
						Queue::cancel_for_email( $sub->email, array( 'campaign', 'welcome', 'abandoned', 'post_purchase' ) );
						++$out['hard'];
					} else {
						Subscribers::update( $sub->id, array( 'bounces' => $sub->bounces + 1 ) );
						++$out['soft'];
					}
				}
				imap_delete( $imap, $n );
			} else {
				imap_setflag_full( $imap, (string) $n, '\\Seen' );
			}
		}
		imap_expunge( $imap );
		imap_close( $imap );
		imap_errors();
		return $out;
	}

	/** Find the failed recipient and bounce type in a delivery report. */
	public static function parse( $raw ) {
		$email = '';
		if ( preg_match( '/^Final-Recipient:\s*rfc822;\s*<?([^\s>]+@[^\s>]+)>?/mi', $raw, $m ) ) {
			$email = $m[1];
		} elseif ( preg_match( '/^Original-Recipient:\s*rfc822;\s*<?([^\s>]+@[^\s>]+)>?/mi', $raw, $m ) ) {
			$email = $m[1];
		} elseif ( preg_match( '/^X-Failed-Recipients:\s*([^\s,]+@[^\s,]+)/mi', $raw, $m ) ) {
			$email = $m[1];
		}
		// SES suppression notice ("did not send the message to this address because it is on the
		// suppression list"). It quotes the original message, so the address is in its To: line.
		// The address complained or hard-bounced before, so it can never get mail: clean it.
		// A manual Gmail forward adds its own quoted To: line (info@), so skip our own addresses
		// and use the last To: line left, which is the innermost quoted original.
		if ( ! $email && preg_match( '/on the suppression list/i', $raw ) && preg_match_all( '/^To:\s*(?:[^<\r\n]*<)?([^\s<>@]+@[^\s<>]+?)>?\s*$/mi', self::body_part( $raw ), $all ) ) {
			$own   = array_filter( array_map( array( Subscribers::class, 'normalize' ), array( Settings::get( 'from_email' ), Settings::get( 'bounce_email' ), Settings::get( 'reply_to' ), get_option( 'admin_email' ) ) ) );
			$found = array_values( array_diff( array_filter( array_map( array( Subscribers::class, 'normalize' ), $all[1] ) ), $own ) );
			return $found ? array( 'email' => end( $found ), 'type' => 'hard' ) : null;
		}
		$email = Subscribers::normalize( $email );
		if ( ! $email ) {
			return null;
		}
		// "Action: delayed" is only a warning. The final report comes later, so do not count it.
		if ( preg_match( '/^Action:\s*delayed/mi', $raw ) ) {
			return array( 'email' => $email, 'type' => 'delayed' );
		}
		$type = 'hard';
		if ( preg_match( '/^Status:\s*(\d)\.\d+\.\d+/mi', $raw, $m ) ) {
			$type = '5' === $m[1] ? 'hard' : 'soft';
		} elseif ( preg_match( '/mailbox (is )?full|quota|temporar|try again later/i', $raw ) ) {
			$type = 'soft';
		}
		// SES gives up after about 9 hours of retries and reports "4.4.7 Message expired".
		// If the domain has no mail server at all, the address can never work, so clean it now.
		if ( 'soft' === $type && ! self::domain_accepts_mail( $email ) ) {
			$type = 'hard';
		}
		return array( 'email' => $email, 'type' => $type );
	}

	/** Everything after the top-level headers (so the To: line found is the quoted original, not the notice's own). */
	private static function body_part( $raw ) {
		$parts = preg_split( '/\r?\n\r?\n/', $raw, 2 );
		return $parts[1] ?? '';
	}

	/**
	 * Find the subscriber in a mailto unsubscribe request. The subject is
	 * "unsubscribe-<token>" (see Mailer::build). Without a token, use the From address.
	 */
	public static function parse_unsubscribe( $head ) {
		if ( ! preg_match( '/^Subject:\s*(?:(?:re|fwd?):\s*)*unsubscribe(?:[\s-]+([a-f0-9]{32}))?\s*$/mi', $head, $m ) ) {
			return null;
		}
		if ( ! empty( $m[1] ) ) {
			$sub = Subscribers::get_by_token( $m[1] );
			if ( $sub ) {
				return $sub;
			}
		}
		if ( preg_match( '/^From:\s*(?:[^<\r\n]*<)?([^\s<>@]+@[^\s<>]+?)>?\s*$/mi', $head, $f ) ) {
			return Subscribers::get_by_email( $f[1] );
		}
		return null;
	}

	/**
	 * True if the address's domain has a real MX record.
	 * An A record alone does not count: parked domains such as dont-reply.me have one but take no mail.
	 * A "null MX" (a single MX that points to ".") means the domain refuses all mail.
	 */
	public static function domain_accepts_mail( $email ) {
		$domain = substr( strrchr( $email, '@' ), 1 );
		if ( ! $domain ) {
			return false;
		}
		$hosts = array();
		if ( ! getmxrr( $domain . '.', $hosts ) ) {
			return false;
		}
		$hosts = array_filter( $hosts, static fn( $h ) => '' !== trim( $h, '. ' ) );
		return ! empty( $hosts );
	}
}
