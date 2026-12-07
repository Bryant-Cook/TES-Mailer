<?php
/**
 * Google Calendar sync: one event per campaign send on "The EPIC Storm" calendar.
 *
 * The queue tick calls maybe_sync() every 5 minutes. Each campaign that has a send
 * time (and is not a plain draft) gets an event at that time. When the campaign
 * changes (subject, time, status, final counts), the event is updated. When the
 * campaign is deleted, goes back to draft, or loses its send time, the event is removed.
 * Campaigns older than 30 days drop out of the sync, but their events stay.
 *
 * Credentials live outside the web root in tes-mailer/google-calendar.json
 * (an "authorized_user" token: client_id, client_secret, refresh_token, plus calendar_id).
 * Define TES_MAILER_GCAL_FILE in wp-config.php to use another path.
 */

namespace TES_Mailer;

defined( 'ABSPATH' ) || exit;

class Calendar {

	const MAP      = 'tes_mailer_gcal_map';    // campaign ID => array( event, hash ).
	const ACCESS   = 'tes_mailer_gcal_access'; // Transient: short-lived access token.
	const LAST     = 'tes_mailer_gcal_last';   // Time of the last sync run.
	const ERROR    = 'tes_mailer_gcal_error';  // Last error message (push once per new error).
	const DAYS     = 30;                       // Look-back window for sent campaigns.
	const API      = 'https://www.googleapis.com/calendar/v3/calendars/';
	const PROPERTY = 'tes_mailer_campaign_id';

	public static function file() {
		return defined( 'TES_MAILER_GCAL_FILE' ) ? (string) TES_MAILER_GCAL_FILE : trailingslashit( dirname( ABSPATH ) ) . 'tes-mailer/google-calendar.json';
	}

	/** Credentials array, or null when the file is missing or incomplete. */
	public static function creds() {
		$file = self::file();
		if ( ! is_readable( $file ) ) {
			return null;
		}
		$c = json_decode( (string) file_get_contents( $file ), true ); // phpcs:ignore WordPress.WP.AlternativeFunctions
		foreach ( array( 'client_id', 'client_secret', 'refresh_token', 'calendar_id' ) as $k ) {
			if ( empty( $c[ $k ] ) ) {
				return null;
			}
		}
		return $c;
	}

	/** Called from the queue tick. Never throws, so a Google outage cannot stop email sends. */
	public static function maybe_sync() {
		if ( ! self::creds() || time() - (int) get_option( self::LAST ) < 240 ) {
			return;
		}
		update_option( self::LAST, time(), false );
		try {
			self::sync();
		} catch ( \Throwable $e ) {
			self::fail( $e->getMessage() );
		}
	}

	/**
	 * Create, update, or remove events so the calendar matches the campaigns.
	 *
	 * @param bool $force Rewrite every event, even when nothing changed.
	 * @return array Counts: created, updated, removed, unchanged.
	 */
	public static function sync( $force = false ) {
		global $wpdb;
		$creds = self::creds();
		if ( ! $creds ) {
			throw new \RuntimeException( 'Google Calendar credentials missing or incomplete: ' . self::file() );
		}
		$cal  = rawurlencode( $creds['calendar_id'] );
		$map  = get_option( self::MAP, array() );
		$map  = is_array( $map ) ? $map : array();
		$out  = array( 'created' => 0, 'updated' => 0, 'removed' => 0, 'unchanged' => 0 );
		$seen = array();

		$ids = $wpdb->get_col(
			$wpdb->prepare(
				'SELECT id FROM ' . DB::table( 'campaigns' ) . " WHERE scheduled_at IS NOT NULL AND status <> 'draft' AND scheduled_at >= DATE_SUB(UTC_TIMESTAMP(), INTERVAL %d DAY) ORDER BY scheduled_at",
				self::DAYS
			)
		);

		foreach ( $ids as $id ) {
			$id          = (int) $id;
			$seen[ $id ] = true;
			$c           = Campaigns::get( $id );
			if ( ! $c ) {
				continue;
			}
			$body = self::event_body( $c );
			$hash = md5( (string) wp_json_encode( $body ) );
			if ( ! $force && isset( $map[ $id ] ) && $map[ $id ]['hash'] === $hash ) {
				++$out['unchanged'];
				continue;
			}

			// Known event: update it. Unknown: look for an event tagged with this campaign
			// (the map can be lost), and create one only if none exists.
			$event = $map[ $id ]['event'] ?? self::find_event( $cal, $id );
			$res   = $event ? self::request( 'PATCH', $cal . '/events/' . rawurlencode( $event ), $body ) : null;
			if ( $event && in_array( $res['code'], array( 404, 410 ), true ) ) {
				$event = null; // Deleted by hand in Google Calendar: make it again.
			}
			if ( $event ) {
				self::check( $res, $body, 'update event for campaign ' . $id );
				++$out['updated'];
			} else {
				$res = self::request( 'POST', $cal . '/events', $body );
				self::check( $res, $body, 'create event for campaign ' . $id );
				$event = $res['body']['id'];
				++$out['created'];
			}
			$map[ $id ] = array( 'event' => $event, 'hash' => $hash );
			update_option( self::MAP, $map, false ); // Save after each event, so a later error cannot cause duplicates.
		}

		// Campaigns no longer in the sync: remove the event if the send is gone.
		foreach ( array_diff_key( $map, $seen ) as $id => $row ) {
			$c = Campaigns::get( (int) $id );
			if ( ! $c || 'draft' === $c->status || empty( $c->scheduled_at ) ) {
				$res = self::request( 'DELETE', $cal . '/events/' . rawurlencode( $row['event'] ) );
				if ( ! in_array( $res['code'], array( 200, 204, 404, 410 ), true ) ) {
					throw new \RuntimeException( 'Could not remove event for campaign ' . $id . ': HTTP ' . $res['code'] );
				}
				++$out['removed'];
			}
			// Older than the window: keep the event, stop tracking it.
			unset( $map[ $id ] );
			update_option( self::MAP, $map, false );
		}

		if ( get_option( self::ERROR ) ) {
			delete_option( self::ERROR );
			Notify::push( 'Google Calendar sync works again.', 'https://calendar.google.com' );
		}
		return $out;
	}

	/** The event for one campaign. Times are UTC, so the calendar shows them in local time. */
	public static function event_body( $c ) {
		$start = strtotime( $c->scheduled_at . ' UTC' );
		$label = Campaigns::type_label( $c->type );
		$auto  = 'newsletter' === $c->type && Settings::get( 'newsletter_auto_send' );

		$status = array(
			'review'    => $auto ? 'Draft ready, sends automatically' : 'Waiting for your approval (it does not send until you schedule it)',
			'scheduled' => 'Scheduled',
			'sending'   => 'Sending to ' . (int) $c->total . ' subscribers',
			'paused'    => 'Paused',
			'sent'      => sprintf( 'Sent: %d delivered, %d failed', (int) $c->sent, (int) $c->failed ),
		);
		$lines = array( 'Status: ' . ( $status[ $c->status ] ?? ucfirst( (string) $c->status ) ) );
		if ( $c->preheader ) {
			$lines[] = 'Preview text: ' . Campaigns::fill( $c, $c->preheader );
		}
		$lines[] = 'Edit in TES Mailer: ' . admin_url( 'admin.php?page=tes-mailer-campaigns&action=edit&id=' . (int) $c->id );

		$title = '📧 ' . $label . ': ' . Campaigns::subject( $c );
		if ( 'review' === $c->status && ! $auto ) {
			$title = '📧 [NEEDS APPROVAL] ' . $label . ': ' . Campaigns::subject( $c );
		}

		return array(
			'summary'            => $title,
			'description'        => implode( "\n\n", $lines ),
			'start'              => array( 'dateTime' => gmdate( 'Y-m-d\TH:i:s\Z', $start ) ),
			'end'                => array( 'dateTime' => gmdate( 'Y-m-d\TH:i:s\Z', $start + 30 * MINUTE_IN_SECONDS ) ),
			'transparency'       => 'transparent', // Does not block time as busy.
			'extendedProperties' => array( 'private' => array( self::PROPERTY => (string) $c->id ) ),
		);
	}

	/** The event ID already tagged with this campaign, if any. */
	private static function find_event( $cal, $id ) {
		$res = self::request( 'GET', $cal . '/events?showDeleted=false&privateExtendedProperty=' . rawurlencode( self::PROPERTY . '=' . $id ) );
		if ( 200 !== $res['code'] ) {
			throw new \RuntimeException( 'Could not search the calendar: HTTP ' . $res['code'] );
		}
		return $res['body']['items'][0]['id'] ?? null;
	}

	/** Make sure that Google saved what was sent: same title and start time. */
	private static function check( $res, $body, $what ) {
		$saved = $res['body'];
		$ok    = in_array( $res['code'], array( 200, 201 ), true )
			&& ! empty( $saved['id'] )
			&& ( $saved['summary'] ?? '' ) === $body['summary']
			&& strtotime( $saved['start']['dateTime'] ?? '' ) === strtotime( $body['start']['dateTime'] );
		if ( ! $ok ) {
			$msg = $saved['error']['message'] ?? 'the saved event does not match';
			throw new \RuntimeException( sprintf( 'Could not %s: HTTP %d, %s', $what, $res['code'], $msg ) );
		}
	}

	/** One Calendar API call. Gets a new access token once if Google answers 401. */
	private static function request( $method, $path, $body = null, $retry = true ) {
		$args = array(
			'method'  => $method,
			'timeout' => 15,
			'headers' => array(
				'Authorization' => 'Bearer ' . self::access_token(),
				'Content-Type'  => 'application/json',
			),
		);
		if ( null !== $body ) {
			$args['body'] = wp_json_encode( $body );
		}
		$r = wp_remote_request( self::API . $path, $args );
		if ( is_wp_error( $r ) ) {
			throw new \RuntimeException( 'Google Calendar request failed: ' . $r->get_error_message() );
		}
		$code = (int) wp_remote_retrieve_response_code( $r );
		if ( 401 === $code && $retry ) {
			delete_transient( self::ACCESS );
			return self::request( $method, $path, $body, false );
		}
		return array(
			'code' => $code,
			'body' => json_decode( (string) wp_remote_retrieve_body( $r ), true ) ?: array(),
		);
	}

	/** Access token from the refresh token, kept until a minute before it expires. */
	private static function access_token() {
		$token = get_transient( self::ACCESS );
		if ( $token ) {
			return $token;
		}
		$creds = self::creds();
		$r     = wp_remote_post(
			'https://oauth2.googleapis.com/token',
			array(
				'timeout' => 15,
				'body'    => array(
					'client_id'     => $creds['client_id'],
					'client_secret' => $creds['client_secret'],
					'refresh_token' => $creds['refresh_token'],
					'grant_type'    => 'refresh_token',
				),
			)
		);
		$data = is_wp_error( $r ) ? array() : json_decode( (string) wp_remote_retrieve_body( $r ), true );
		if ( empty( $data['access_token'] ) ) {
			$why = is_wp_error( $r ) ? $r->get_error_message() : ( $data['error_description'] ?? $data['error'] ?? 'no token returned' );
			throw new \RuntimeException( 'Google sign-in failed: ' . $why . '. Copy a fresh token_calendar.json into ' . self::file() );
		}
		set_transient( self::ACCESS, $data['access_token'], max( 60, (int) ( $data['expires_in'] ?? 3600 ) - 60 ) );
		return $data['access_token'];
	}

	/** Log the error, and push it to the Mac once until it changes or clears. */
	private static function fail( $msg ) {
		error_log( 'TES Mailer Google Calendar: ' . $msg ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions
		if ( get_option( self::ERROR ) !== $msg ) {
			update_option( self::ERROR, $msg, false );
			Notify::push( 'Google Calendar sync failed: ' . $msg . ' Fix and test with: wp tes-mailer calendar', admin_url( 'admin.php?page=tes-mailer-settings' ) );
		}
	}
}
