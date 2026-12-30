<?php
/**
 * Failure Alert: one plain email to Bryant when a problem waits for his Mac and nobody reads it.
 *
 * Red cards need the Mac: ~/bin/YouTube/poll_yt_notifications.sh empties the queue files every
 * 5 minutes. A line that is still there after the wait means that the Mac is off, asleep, or offline.
 * The lines stay in the queue, so the Mac still shows the cards when it is back.
 * While the Mac is away this also looks for PHP crashes and a home page that does not load.
 * Queue::tick() calls maybe_run() every 5 minutes. It cannot run when the whole server is down.
 */

namespace TES_Mailer;

defined( 'ABSPATH' ) || exit;

class Failure_Alert {

	const OPTION = 'tes_failure_alert';

	/** Same idea as is_problem() in the Mac's ~/bin/notify, for the lines that the servers write. */
	public static function is_problem( $msg ) {
		if ( preg_match( '/^(ACTION:|(automatically )?posted|added|sharing: |shared: |pinned comment posted|new .*review)/i', $msg ) && ! str_contains( $msg, ', but ' ) ) {
			return false;
		}
		$msg = preg_replace( '/\b(0|no) (failed|failures?|errors?|problems?)\b/i', '', $msg );
		return (bool) preg_match( '/\bfail(ed|s|ure|ures)?\b|\berrors?\b|\bproblems?\b|crash|did not|could not|cannot|not running|overdue|stuck|stopped|expired|needs you|\balerts?\b|is down\b|⚠|❌/iu', $msg );
	}

	/** Problem lines that wait in the queue files: message => link. */
	public static function waiting() {
		$found = array();
		foreach ( array( Notify::file(), (string) Settings::get( 'failure_alert_queue' ) ) as $file ) {
			if ( '' === $file || ! is_readable( $file ) ) {
				continue;
			}
			foreach ( (array) file( $file, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES ) as $line ) {
				$part = explode( "\t", $line );
				if ( self::is_problem( $part[0] ) ) {
					$found[ $part[0] ] = $part[1] ?? '';
				}
			}
		}
		return $found;
	}

	/** Problems that only the Mac looks for, checked here while it is away. */
	private static function server_checks( $mac_seen ) {
		$found = array();
		$log   = dirname( Notify::file() ) . '/php_fatal.log';
		if ( is_readable( $log ) && filesize( $log ) && filemtime( $log ) > $mac_seen ) {
			$lines = file( $log, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES );
			// No time in the text, so the same crash is one problem.
			$found[ 'The website crashed: ' . preg_replace( '/^\[[^\]]*\] /', '', (string) end( $lines ) ) ] = home_url( '/' );
		}
		$r    = wp_remote_get( add_query_arg( 'failure-alert', time(), home_url( '/' ) ), array( 'timeout' => 20 ) );
		$code = is_wp_error( $r ) ? 0 : (int) wp_remote_retrieve_response_code( $r );
		if ( 0 === $code || $code >= 500 ) {
			$found['The website home page is down.'] = home_url( '/' );
		}
		return $found;
	}

	/**
	 * Pick what to email now and update the record.
	 *
	 * @param array $state message => array( first, last, sent ), Unix times.
	 * @param array $found message => link.
	 * @return array message => link
	 */
	public static function due( &$state, $found, $now, $wait_secs ) {
		$send = array();
		foreach ( $state as $msg => $s ) {
			// Gone: the Mac read it, or it is fixed. A sent one stays for a day, so that it does not repeat.
			if ( ! isset( $found[ $msg ] ) && ( ! $s['sent'] || $now - $s['sent'] > DAY_IN_SECONDS ) ) {
				unset( $state[ $msg ] );
			}
		}
		foreach ( $found as $msg => $url ) {
			$state[ $msg ] = $state[ $msg ] ?? array( 'first' => $now, 'sent' => 0 );
			if ( $now - $state[ $msg ]['first'] >= $wait_secs && ( ! $state[ $msg ]['sent'] || $now - $state[ $msg ]['sent'] > DAY_IN_SECONDS ) ) {
				$send[ $msg ] = $url;
			}
		}
		return $send;
	}

	public static function maybe_run() {
		if ( ! Settings::get( 'failure_alert_enabled' ) ) {
			return;
		}
		$now   = time();
		$wait  = max( 10, (int) Settings::get( 'failure_alert_wait' ) ) * MINUTE_IN_SECONDS;
		$seen  = (int) get_option( Share_Watch::SEEN );
		$found = self::waiting();
		if ( $seen && $now - $seen > $wait ) {
			$found += self::server_checks( $seen );
		}
		$old   = get_option( self::OPTION, array() );
		$state = is_array( $old ) ? $old : array();
		$send  = self::due( $state, $found, $now, $wait );
		if ( $send ) {
			$mail = self::email( $send, $seen );
			// Marked only after the email went out, so a failed send tries again at the next tick.
			if ( true === Mailer::send( self::recipient(), $mail['subject'], $mail['html'], self::mail_args() ) ) {
				foreach ( $send as $msg => $url ) {
					$state[ $msg ]['sent'] = $now;
				}
			}
		}
		if ( $state !== $old ) {
			update_option( self::OPTION, $state, false );
		}
	}

	public static function recipient() {
		$to = trim( (string) Settings::get( 'failure_alert_to' ) );
		return is_email( $to ) ? $to : (string) Settings::get( 'test_email' );
	}

	public static function mail_args() {
		return array( 'list_id' => 'Failure Alert <failure-alert.theepicstorm.com>' ) + Share_Watch::mail_args();
	}

	/** For the admin preview and test. */
	public static function sample() {
		return array( 'YouTube calendar sync failed 3 times in a row (exit code 1). This is a sample.' => 'https://calendar.google.com' );
	}

	/** A plain email on purpose: Bryant wants alerts to look generic, without the TES Mailer template. */
	public static function email( $items, $seen = 0 ) {
		$n       = count( $items );
		$subject = 1 === $n ? wp_html_excerpt( (string) array_key_first( $items ), 90, '...' ) : $n . ' problems need you';
		$html    = '<p>Your Mac did not pick up ' . ( 1 === $n ? 'this alert' : 'these alerts' ) . ', so it is probably off, asleep, or offline.</p><ul>';
		foreach ( $items as $msg => $url ) {
			$html .= '<li>' . esc_html( $msg ) . ( $url ? '<br><a href="' . esc_url( $url ) . '">' . esc_html( $url ) . '</a>' : '' ) . '</li>';
		}
		$html .= '</ul>';
		if ( $seen ) {
			$html .= '<p>The website last heard from your Mac on ' . esc_html( wp_date( 'l, F j \a\t g:i A', $seen ) ) . '.</p>';
		}
		return array(
			'subject' => $subject,
			'html'    => '<!DOCTYPE html><html lang="en"><head><meta charset="utf-8"><title>' . esc_html( $subject ) . '</title></head><body>' . $html . '</body></html>',
		);
	}
}
