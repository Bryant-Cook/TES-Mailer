<?php
/**
 * Podcast Share Alert: one email to Bryant when the scheduled share of a new
 * Eternal Glory Podcast episode did not run, usually because his Mac is off.
 *
 * The Mac (Personal-Scripts/YouTube/tegp/share_watch.py) reports each scheduled share to
 * TES Social (POST /wp-json/tes-social/v1/share/watch), which keeps it in OPTION:
 *   status   scheduled | running
 *   ep, due (Unix time), url (the free episode), updated (Unix time of the last report)
 * The Mac deletes the record when the share is done, canceled, or failing with the Mac on
 * (then the Mac shows its own alert). Queue::tick() calls maybe_run() every 5 minutes.
 */

namespace TES_Mailer;

defined( 'ABSPATH' ) || exit;

class Share_Watch {

	const OPTION     = 'tes_share_watch';
	const SEEN       = 'tes_social_agent_seen'; // TES Social: Unix time of the Mac agent's last call.
	const QUIET_SECS = 1800; // A running share reports every 5 minutes. Quiet for longer: the Mac went off.

	/** What is wrong: 'missed', 'stopped', or ''. */
	public static function problem( $rec, $now, $grace ) {
		if ( ! is_array( $rec ) || empty( $rec['due'] ) || ! empty( $rec['alerted'] ) ) {
			return '';
		}
		if ( 'running' === ( $rec['status'] ?? '' ) ) {
			return $now - (int) ( $rec['updated'] ?? 0 ) > self::QUIET_SECS ? 'stopped' : '';
		}
		return $now > (int) $rec['due'] + $grace * 60 ? 'missed' : '';
	}

	public static function maybe_run() {
		if ( ! Settings::get( 'share_watch_enabled' ) || Settings::get( 'sending_paused' ) ) {
			return;
		}
		$rec  = get_option( self::OPTION );
		$kind = self::problem( $rec, time(), max( 5, (int) Settings::get( 'share_watch_grace' ) ) );
		if ( '' === $kind ) {
			return;
		}
		$mail = self::email( $rec, $kind, (int) get_option( self::SEEN ) );
		// Marked only after the email went out, so a failed send tries again at the next tick.
		if ( true === Mailer::send( self::recipient(), $mail['subject'], $mail['html'], self::mail_args() ) ) {
			$rec['alerted'] = time();
			update_option( self::OPTION, $rec, false );
		}
	}

	public static function recipient() {
		$to = trim( (string) Settings::get( 'share_watch_to' ) );
		return is_email( $to ) ? $to : (string) Settings::get( 'test_email' );
	}

	public static function mail_args() {
		return array(
			'from_name'  => "Bryant's Terminal Notifications", // Generic on purpose: not the shop's sender.
			'from_email' => 'notifications@theepicstorm.com',
			'list_id'    => 'Podcast Share Alert <share-alert.theepicstorm.com>',
		);
	}

	/** A record for the admin preview and test. */
	public static function sample() {
		return array(
			'status' => 'scheduled',
			'ep'     => 193,
			'due'    => time() - 20 * MINUTE_IN_SECONDS,
			'url'    => 'https://www.youtube.com/@TheEternalGloryPodcast',
		);
	}

	/** A plain email on purpose: Bryant wants alerts to look generic, without the TES Mailer template. */
	public static function email( $rec, $kind = 'missed', $seen = 0 ) {
		$ep     = empty( $rec['ep'] ) ? 'The new episode' : 'EP. ' . (int) $rec['ep'];
		$format = 'l, F j \\a\\t g:i A';
		$due    = wp_date( $format, (int) $rec['due'] );
		if ( 'missed' === $kind ) {
			$subject = $ep . ' was not shared';
			$lines   = array(
				"The share set for {$due} did not start, and nothing was posted. Your Mac is probably off, asleep, or logged out.",
				'To share it, turn on the Mac, log in, open Brave, and run this in Terminal: shareTEGP',
			);
		} else {
			$subject = $ep . ' is only partly shared';
			$lines   = array(
				"The share set for {$due} started, but your Mac stopped reporting before it finished. Some places may already have the post.",
				'Run this in Terminal: shareTEGP --status. Look at each place marked with "!", because it may have the post. Then run: shareTEGP',
			);
		}
		if ( $seen ) {
			$lines[] = 'The website last heard from your Mac on ' . wp_date( $format, $seen ) . '.';
		}
		$html = '';
		foreach ( $lines as $l ) {
			$html .= '<p>' . esc_html( $l ) . '</p>';
		}
		if ( ! empty( $rec['url'] ) ) {
			$html .= '<p>Episode link: <a href="' . esc_url( $rec['url'] ) . '">' . esc_html( $rec['url'] ) . '</a></p>';
		}
		return array(
			'subject' => $subject,
			'html'    => '<!DOCTYPE html><html lang="en"><head><meta charset="utf-8"><title>' . esc_html( $subject ) . '</title></head><body>' . $html . '</body></html>',
		);
	}
}
