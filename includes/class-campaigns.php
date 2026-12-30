<?php
/**
 * Campaigns: the monthly newsletter and one-off announcements.
 *
 * Status flow: review (draft waiting for Bryant) -> scheduled -> sending -> sent.
 * "paused" stops a send in progress. "draft" is a manual campaign not yet ready.
 */

namespace TES_Mailer;

defined( 'ABSPATH' ) || exit;

class Campaigns {

	public static function get( $id ) {
		global $wpdb;
		$c = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . DB::table( 'campaigns' ) . ' WHERE id = %d', $id ) );
		if ( $c ) {
			$c->d = json_decode( (string) $c->data, true ) ?: array();
		}
		return $c;
	}

	public static function get_by_period( $period, $type = 'newsletter' ) {
		global $wpdb;
		$id = $wpdb->get_var( $wpdb->prepare( 'SELECT id FROM ' . DB::table( 'campaigns' ) . ' WHERE period = %s AND type = %s ORDER BY id DESC LIMIT 1', $period, $type ) );
		return $id ? self::get( $id ) : null;
	}

	public static function all( $limit = 50 ) {
		global $wpdb;
		return $wpdb->get_results( $wpdb->prepare( 'SELECT id, type, status, period, subject, scheduled_at, started_at, finished_at, total, sent, failed, created_at FROM ' . DB::table( 'campaigns' ) . ' ORDER BY id DESC LIMIT %d', $limit ) );
	}

	private static function fit_varchar( $value, $max = 255 ) {
		$value = (string) $value;
		if ( mb_strlen( $value, 'UTF-8' ) <= $max ) {
			return $value;
		}
		return rtrim( mb_substr( $value, 0, $max - 3, 'UTF-8' ) ) . '...';
	}

	public static function create( array $f ) {
		global $wpdb;
		$now = DB::now();
		$wpdb->insert(
			DB::table( 'campaigns' ),
			array(
				'type'         => $f['type'] ?? 'newsletter',
				'status'       => $f['status'] ?? 'draft',
				'period'       => $f['period'] ?? '',
				'subject'      => self::fit_varchar( $f['subject'] ?? '' ),
				'preheader'    => self::fit_varchar( $f['preheader'] ?? '' ),
				'data'         => wp_json_encode( $f['data'] ?? array() ),
				'scheduled_at' => $f['scheduled_at'] ?? null,
				'created_at'   => $now,
				'updated_at'   => $now,
			)
		);
		return (int) $wpdb->insert_id;
	}

	public static function update( $id, array $f ) {
		global $wpdb;
		if ( isset( $f['subject'] ) ) {
			$f['subject'] = self::fit_varchar( $f['subject'] );
		}
		if ( isset( $f['preheader'] ) ) {
			$f['preheader'] = self::fit_varchar( $f['preheader'] );
		}
		if ( isset( $f['data'] ) && is_array( $f['data'] ) ) {
			$f['data'] = wp_json_encode( $f['data'] );
		}
		$f['updated_at'] = DB::now();
		return $wpdb->update( DB::table( 'campaigns' ), $f, array( 'id' => (int) $id ) );
	}

	public static function delete( $id ) {
		global $wpdb;
		$wpdb->delete( DB::table( 'queue' ), array( 'kind' => 'campaign', 'ref_id' => (int) $id, 'status' => 'queued' ) );
		return $wpdb->delete( DB::table( 'campaigns' ), array( 'id' => (int) $id ) );
	}

	/**
	 * Live tokens for a campaign's copy, filled when the email renders or sends:
	 * {YEAR} = the send year, {MAX_SAVE} = the best current bulk discount on the sleeves.
	 */
	public static function fill( $c, $text ) {
		if ( ! $c || false === strpos( (string) $text, '{' ) ) {
			return (string) $text;
		}
		if ( 'recording' === $c->type ) {
			// {NEXT_DECK} = first deck in the queue when the email sends. {QUEUE_COUNT} = decks queued.
			$q    = Recording::public_data();
			$next = $q['upcoming'][0] ?? null;
			return strtr(
				(string) $text,
				array(
					'{NEXT_DECK}'   => $next ? trim( $next['format'] . ' ' . $next['deck'] ) : 'new decks',
					'{QUEUE_COUNT}' => (string) ( count( $q['upcoming'] ) + (int) $q['pending'] ),
				)
			);
		}
		if ( 'review_catchup' === $c->type ) {
			return Reviews::request_subject( $text );
		}
		if ( 'sleeves' !== $c->type ) {
			return (string) $text;
		}
		static $max = null;
		if ( null === $max ) {
			$max = 0;
			foreach ( array( Settings::get( 'sleeves_outer_id' ), Settings::get( 'sleeves_inner_id' ) ) as $pid ) {
				$t   = Products::tiers( (int) $pid );
				$max = max( $max, $t ? (int) $t['max_save'] : 0 );
			}
		}
		$year = $c->scheduled_at ? wp_date( 'Y', strtotime( $c->scheduled_at . ' UTC' ) ) : wp_date( 'Y' );
		return strtr( (string) $text, array( '{YEAR}' => $year, '{MAX_SAVE}' => (string) $max ) );
	}

	/**
	 * utm_campaign label for Google Analytics: type plus period, so each email
	 * type reports separately ("newsletter-2026-12", "recording-2026-11-16", "sleeves-2027-Q1").
	 */
	public static function utm_campaign( $c ) {
		$type = 'year_in_review' === $c->type ? 'year-in-storm' : str_replace( '_', '-', (string) $c->type );
		return $c->period ? $type . '-' . $c->period : $type . '-' . $c->id;
	}

	/** Subject line with tokens filled. */
	public static function subject( $c ) {
		return self::fill( $c, $c->subject );
	}

	/** Full HTML for a campaign (with placeholders for per-recipient links). */
	public static function render( $c ) {
		if ( 'announcement' === $c->type ) {
			return Templates::announcement( $c->d, $c );
		}
		if ( 'sale' === $c->type ) {
			return Templates::sale( $c->d, $c );
		}
		if ( 'sleeves' === $c->type ) {
			return Templates::sleeves( $c->d, $c );
		}
		if ( 'recording' === $c->type ) {
			return Templates::recording( $c->d, $c );
		}
		if ( 'weekly' === $c->type ) {
			return Templates::weekly( $c->d, $c );
		}
		if ( 'invite' === $c->type ) {
			return Templates::invite( $c->d, $c );
		}
		if ( 'winback' === $c->type ) {
			return Templates::winback( $c->d, $c );
		}
		if ( 'review_catchup' === $c->type ) {
			// A sample for the preview and tests. Each buyer's own products are filled in at send time.
			return Reviews::sample( static fn( $order, $ids ) => Templates::review_catchup( $c->d, $c, array_map( static fn( $pid ) => array( 'order' => $order, 'product_id' => $pid ), $ids ) ) );
		}
		return Templates::newsletter( $c->d, $c );
	}

	/** The local send time for a newsletter period ("2026-12"), as a UTC DATETIME string. */
	public static function planned_send_utc( $period ) {
		$day  = max( 1, min( 28, (int) Settings::get( 'newsletter_send_day' ) ) );
		$time = preg_match( '/^\d{1,2}:\d{2}$/', Settings::get( 'newsletter_send_time' ) ) ? Settings::get( 'newsletter_send_time' ) : '10:00';
		$dt   = new \DateTimeImmutable( sprintf( '%s-%02d %s:00', $period, $day, $time ), Settings::tz() );
		return $dt->setTimezone( new \DateTimeZone( 'UTC' ) )->format( 'Y-m-d H:i:s' );
	}

	/** The local send time for a Year in Storm recap ("2026" -> Dec 28 at 10:00am), as a UTC DATETIME string. */
	public static function planned_yearly_send_utc( $year ) {
		$day  = max( 1, min( 31, (int) Settings::get( 'yearly_send_day' ) ) );
		$time = preg_match( '/^\d{1,2}:\d{2}$/', Settings::get( 'newsletter_send_time' ) ) ? Settings::get( 'newsletter_send_time' ) : '10:00';
		$dt   = new \DateTimeImmutable( sprintf( '%d-12-%02d %s:00', (int) $year, $day, $time ), Settings::tz() );
		return $dt->setTimezone( new \DateTimeZone( 'UTC' ) )->format( 'Y-m-d H:i:s' );
	}

	/** Send time for a quarterly Sleeve Report: quarter 1-4 maps to the configured months. */
	public static function planned_sleeves_send_utc( $year, $quarter ) {
		$months = array_values( array_filter( array_map( 'intval', explode( ',', (string) Settings::get( 'sleeves_months' ) ) ) ) );
		$month  = $months[ $quarter - 1 ] ?? ( 1 + 3 * ( $quarter - 1 ) );
		$day    = max( 1, min( 28, (int) Settings::get( 'sleeves_send_day' ) ) );
		$time   = preg_match( '/^\d{1,2}:\d{2}$/', Settings::get( 'newsletter_send_time' ) ) ? Settings::get( 'newsletter_send_time' ) : '10:00';
		$dt     = new \DateTimeImmutable( sprintf( '%d-%02d-%02d %s:00', (int) $year, $month, $day, $time ), Settings::tz() );
		return $dt->setTimezone( new \DateTimeZone( 'UTC' ) )->format( 'Y-m-d H:i:s' );
	}

	/** Human name of a campaign type, used in the admin and in push notifications. */
	public static function type_label( $type ) {
		$labels = array(
			'newsletter'     => 'Newsletter',
			'year_in_review' => 'Year in Storm',
			'sale'           => 'Sale',
			'sleeves'        => 'Sleeve Report',
			'recording'      => 'Coming Up on the Channel',
			'weekly'         => 'Weekly Video Recap',
			'invite'         => 'Email Preferences Invite',
			'announcement'   => 'Announcement',
			'review_catchup' => 'Review Catch-Up',
			'winback'        => 'Still Want These?',
		);
		return $labels[ $type ] ?? ucfirst( str_replace( '_', ' ', (string) $type ) );
	}

	/**
	 * Real campaign throughput per hour. The cron tick runs every 5 minutes, and one
	 * tick sends at most about 70 emails in its 50-second limit, so the per_hour
	 * setting alone overstates the speed.
	 */
	public static function per_hour_real() {
		$per_tick = min( (int) Settings::get( 'per_tick' ), 70 );
		$hourly   = (int) Settings::get( 'per_hour' ) - (int) Settings::get( 'reserve_per_hour' );
		return max( 1, min( $per_tick * 12, $hourly ) );
	}

	public static function utc_to_local( $utc, $format = 'M j, Y g:ia' ) {
		if ( ! $utc ) {
			return '';
		}
		return wp_date( $format, strtotime( $utc . ' UTC' ) );
	}

	public static function local_to_utc( $local ) {
		$dt = date_create_immutable( $local, Settings::tz() );
		return $dt ? $dt->setTimezone( new \DateTimeZone( 'UTC' ) )->format( 'Y-m-d H:i:s' ) : null;
	}

	/** Approve: lock in the HTML and the send time. */
	public static function schedule( $id, $utc ) {
		$c = self::get( $id );
		if ( ! $c || in_array( $c->status, array( 'sending', 'sent' ), true ) ) {
			return false;
		}
		self::update(
			$id,
			array(
				'status'       => 'scheduled',
				'scheduled_at' => $utc,
				'html'         => self::render( $c ),
			)
		);
		Notify::push( sprintf( '%s scheduled for %s: %s', self::type_label( $c->type ), self::utc_to_local( $utc ), self::subject( $c ) ), Notify::edit_url( $id ) );
		return true;
	}

	public static function unschedule( $id ) {
		$c = self::get( $id );
		if ( ! $c || 'scheduled' !== $c->status ) {
			return false;
		}
		return self::update( $id, array( 'status' => 'review' ) );
	}

	/** Start every scheduled campaign whose time has come. */
	public static function start_due() {
		global $wpdb;
		$t    = DB::table( 'campaigns' );
		$sql  = "SELECT id FROM {$t} WHERE status = 'scheduled' AND scheduled_at <= UTC_TIMESTAMP()";
		if ( Settings::get( 'newsletter_auto_send' ) ) {
			$sql .= " OR (status = 'review' AND type = 'newsletter' AND scheduled_at <= UTC_TIMESTAMP())";
		}
		foreach ( $wpdb->get_col( $sql ) as $id ) { // phpcs:ignore WordPress.DB.PreparedSQL
			self::start( (int) $id );
		}
	}

	public static function start( $id ) {
		$c = self::get( $id );
		if ( ! $c || in_array( $c->status, array( 'sending', 'sent' ), true ) ) {
			return false;
		}
		if ( in_array( $c->type, array( 'weekly', 'newsletter', 'year_in_review' ), true ) ) {
			$c = self::refresh_views( $c );
		}
		if ( 'recording' === $c->type ) {
			$c = self::refresh_queue( $c, 'send' );
			if ( ! $c ) {
				return false;
			}
		}
		// Re-render so the latest product prices and links are used.
		self::update(
			$id,
			array(
				'html'       => self::render( $c ),
				'status'     => 'sending',
				'started_at' => DB::now(),
			)
		);
		$total = Queue::enqueue_campaign( $id );
		self::update( $id, array( 'total' => $total ) );
		$done = gmdate( 'Y-m-d H:i:s', time() + (int) ceil( $total / self::per_hour_real() * 3600 ) );
		Notify::push( sprintf( '%s started sending to %d subscribers. Last emails go out around %s: %s', self::type_label( $c->type ), $total, self::utc_to_local( $done, 'g:ia' ), self::subject( $c ) ), Notify::edit_url( $id ) );
		return $total;
	}

	/**
	 * Weekly recap, monthly newsletter, and Year in Storm: get fresh view counts from YouTube just before the send.
	 * The recap draft is built Friday afternoon, when Friday's video has only a few hours of views.
	 * The newsletter draft is built on the 27th, four or more days before the 1st.
	 * The Year in Storm draft is built on December 20, eight days before the 28th.
	 * If YouTube does not answer, the counts from the draft stay.
	 */
	public static function refresh_views( $c ) {
		$videos = $c->d['videos'] ?? array();
		$ids    = array_values( array_filter( wp_list_pluck( $videos, 'id' ) ) );
		if ( ! $ids ) {
			return $c;
		}
		$items = YouTube::details( $ids );
		if ( is_wp_error( $items ) || ! $items ) {
			return $c;
		}
		$views = array();
		foreach ( $items as $it ) {
			$views[ $it['id'] ] = (int) ( $it['statistics']['viewCount'] ?? 0 );
		}
		foreach ( $videos as $i => $v ) {
			if ( isset( $views[ $v['id'] ?? '' ] ) ) {
				$videos[ $i ]['views'] = $views[ $v['id'] ];
			}
		}
		$fields = array();
		if ( in_array( $c->type, array( 'newsletter', 'year_in_review' ), true ) ) {
			// Both label their first video "#1 MOST WATCHED" and number the rest, so keep the order true to the fresh counts.
			usort( $videos, static fn( $a, $b ) => (int) ( $b['views'] ?? 0 ) <=> (int) ( $a['views'] ?? 0 ) );
			// Keep the generated preheader in step with the new #1. A hand-written preheader stays.
			// Newsletter drafts use "#1 this month: " or "#1 in November: ". Year in Storm uses "#1 video of 2026: ".
			if ( preg_match( '/^#1 (?:this month|in [A-Za-z]+|video of \d{4}): /', (string) $c->preheader, $m ) && ! empty( $videos[0]['title'] ) ) {
				$fields['preheader'] = $m[0] . $videos[0]['title'];
			}
		}
		$d                     = $c->d;
		$d['videos']           = $videos;
		$d['views_checked_at'] = DB::now();
		self::update( $c->id, array_merge( $fields, array( 'data' => $d ) ) );
		return self::get( $c->id );
	}

	/**
	 * Coming Up on the Channel: check the Recording Queue at the proof copy and
	 * again just before the send. The email builds two days early, and the deck
	 * list renders live, so decks added or removed since then are in the email.
	 * This check also:
	 * - asks YouTube for the "Just recorded" videos and hides any that were deleted or made private,
	 * - pushes a list of what changed since the last check (build, proof copy),
	 * - stops the send when the queue is empty (the campaign goes back to review).
	 *
	 * @param string $stage "proof" or "send".
	 * @return object|false The fresh campaign, or false when the send stops.
	 */
	public static function refresh_queue( $c, $stage = 'send' ) {
		$when    = wp_date( 'M j', strtotime( $c->scheduled_at . ' UTC' ) );
		$d       = $c->d;
		$missing = Recording::missing_videos();
		if ( is_wp_error( $missing ) ) {
			// Keep the last result. The videos were live at the last check, or no check ran yet.
			$hidden = (array) ( $d['hidden_videos'] ?? array() );
			Notify::push( sprintf( 'Coming Up on the Channel for %s: YouTube did not answer (%s), so the Just recorded videos were not checked.', $when, $missing->get_error_message() ), Notify::edit_url( $c->id ) );
		} else {
			$hidden = array_keys( $missing );
			if ( $missing ) {
				Notify::push( sprintf( 'Coming Up on the Channel for %s hides %d Just recorded %s that YouTube no longer shows (deleted or private): %s. Fix the video link in the Recording Queue.', $when, count( $missing ), 1 === count( $missing ) ? 'video' : 'videos', implode( ', ', $missing ) ), admin_url( 'admin.php?page=tes-mailer-recording' ) );
			}
		}

		$now = Recording::snapshot( $hidden );
		if ( 'send' === $stage ) {
			$old  = Recording::get_snapshot( $c->id );
			$diff = $old ? Recording::diff( (array) $old['items'], $now ) : array();
			if ( $diff ) {
				Notify::push( sprintf( 'Coming Up on the Channel for %s: the queue changed since the %s. %s The email sends with the current queue.', $when, $old['source'], implode( ' ', $diff ) ), Notify::edit_url( $c->id ) );
			}
			if ( ! Recording::public_data()['upcoming'] ) {
				self::update( $c->id, array( 'status' => 'review' ) );
				Notify::push( sprintf( 'Coming Up on the Channel for %s did not send: the recording queue is empty. Add decks, then approve it again in TES Mailer.', $when ), admin_url( 'admin.php?page=tes-mailer-recording' ) );
				return false;
			}
		}

		$d['hidden_videos']    = $hidden;
		$d['queue_checked_at'] = DB::now();
		self::update( $c->id, array( 'data' => $d ) );
		Recording::save_snapshot( $c->id, $now, 'proof' === $stage ? 'proof copy' : 'send check' );
		return self::get( $c->id );
	}

	public static function pause( $id ) {
		global $wpdb;
		$wpdb->update( DB::table( 'queue' ), array( 'status' => 'paused' ), array( 'kind' => 'campaign', 'ref_id' => (int) $id, 'status' => 'queued' ) );
		return self::update( $id, array( 'status' => 'paused' ) );
	}

	public static function resume( $id ) {
		global $wpdb;
		$wpdb->update( DB::table( 'queue' ), array( 'status' => 'queued' ), array( 'kind' => 'campaign', 'ref_id' => (int) $id, 'status' => 'paused' ) );
		return self::update( $id, array( 'status' => 'sending' ) );
	}

	/** Update counts and close finished sends. */
	public static function finalize() {
		global $wpdb;
		$q = DB::table( 'queue' );
		foreach ( $wpdb->get_col( 'SELECT id FROM ' . DB::table( 'campaigns' ) . " WHERE status = 'sending'" ) as $id ) {
			$counts = $wpdb->get_results( $wpdb->prepare( "SELECT status, COUNT(*) n FROM {$q} WHERE kind = 'campaign' AND ref_id = %d GROUP BY status", $id ), OBJECT_K );
			$n      = static function ( $s ) use ( $counts ) {
				return isset( $counts[ $s ] ) ? (int) $counts[ $s ]->n : 0;
			};
			$fields = array(
				'sent'   => $n( 'sent' ),
				'failed' => $n( 'failed' ),
			);
			if ( 0 === $n( 'queued' ) + $n( 'sending' ) + $n( 'paused' ) ) {
				$fields['status']      = 'sent';
				$fields['finished_at'] = DB::now();
				$c = self::get( (int) $id );
				Notify::push( sprintf( '%s finished: %d sent, %d failed, %d skipped.', self::type_label( $c ? $c->type : '' ), $fields['sent'], $fields['failed'], $n( 'skipped' ) ), Notify::edit_url( (int) $id ) );
			}
			self::update( (int) $id, $fields );
		}
	}

	/** Campaigns with a send time that still wait for approval. */
	public static function unapproved() {
		global $wpdb;
		$out = array();
		foreach ( $wpdb->get_col( 'SELECT id FROM ' . DB::table( 'campaigns' ) . " WHERE status = 'review' AND scheduled_at IS NOT NULL" ) as $id ) {
			$c = self::get( (int) $id );
			// Skip a newsletter that sends by itself, and drafts that a setting paused.
			if ( $c && ! ( 'newsletter' === $c->type && Settings::get( 'newsletter_auto_send' ) ) && empty( $c->d['paused_by_settings'] ) ) {
				$out[] = $c;
			}
		}
		return $out;
	}

	/**
	 * Mac pushes for a campaign that nobody approved: one an hour before its send time, and one
	 * as soon as the time passes. Runs on every 5-minute tick. The words "once you approve" and
	 * "did not send" make the Mac show a red card that stays until it is clicked (~/bin/notify).
	 */
	public static function approval_alerts() {
		$log = (array) get_option( 'tes_mailer_approval_alerts', array() );
		$new = $log;
		foreach ( self::unapproved() as $c ) {
			$left = strtotime( $c->scheduled_at . ' UTC' ) - time();
			if ( $left > HOUR_IN_SECONDS || $left < -DAY_IN_SECONDS ) {
				continue; // The daily reminder covers the days before and after.
			}
			$key = $c->id . '|' . $c->scheduled_at . '|' . ( $left > 0 ? 'soon' : 'missed' );
			if ( in_array( $key, $log, true ) ) {
				continue;
			}
			Notify::push( self::approval_message( $c, $left ), Notify::edit_url( $c->id ), Notify::campaign_action( $c->id ) );
			$new[] = $key;
		}
		if ( $new !== $log ) {
			update_option( 'tes_mailer_approval_alerts', array_slice( $new, -100 ), false );
		}
	}

	/** @param int $left Seconds until the send time. Negative when it passed. */
	public static function approval_message( $c, $left ) {
		$when = self::utc_to_local( $c->scheduled_at, 'M j g:ia' );
		return $left > 0
			? sprintf( '%s is not approved. It sends %s once you approve it.', self::type_label( $c->type ), $when )
			: sprintf( '%s did not send at %s, because it is not approved. Open it to send it now or pick a new time.', self::type_label( $c->type ), $when );
	}

	/**
	 * Proof copies: each campaign with a send time gets one copy at the test
	 * address "proof_hours" before it goes out, so Bryant reads the real email
	 * in his inbox first. A campaign built later than that (the weekly recap
	 * builds 21 hours ahead) gets its proof on the next tick. A new send time
	 * gets a new proof. The record lives in its own option, because saving a
	 * campaign in the editor replaces the campaign's data.
	 */
	public static function send_proofs() {
		$hours = (int) Settings::get( 'proof_hours' );
		$to    = (string) Settings::get( 'test_email' );
		if ( $hours <= 0 || ! is_email( $to ) ) {
			return;
		}
		global $wpdb;
		$ids = $wpdb->get_col(
			$wpdb->prepare(
				'SELECT id FROM ' . DB::table( 'campaigns' ) . " WHERE status IN ('review','scheduled') AND scheduled_at > UTC_TIMESTAMP() AND scheduled_at <= %s",
				gmdate( 'Y-m-d H:i:s', time() + $hours * HOUR_IN_SECONDS )
			)
		);
		if ( ! $ids ) {
			return;
		}
		$sent = (array) get_option( 'tes_mailer_proofs', array() );
		foreach ( $ids as $id ) {
			$c = self::get( (int) $id );
			if ( ! $c || ( $sent[ $c->id ] ?? '' ) === $c->scheduled_at ) {
				continue;
			}
			if ( 'recording' === $c->type ) {
				// Check the "Just recorded" videos first, so the proof matches the email that sends.
				$c = self::refresh_queue( $c, 'proof' );
			}
			$when  = self::utc_to_local( $c->scheduled_at, 'M j g:ia' );
			$auto  = 'scheduled' === $c->status || ( 'newsletter' === $c->type && Settings::get( 'newsletter_auto_send' ) );
			$label = $auto ? "sends {$when}" : "needs approval · {$when}";
			$res   = self::send_test( $c->id, $to, "[PROOF · {$label}] " );
			if ( is_wp_error( $res ) ) {
				Notify::push( sprintf( 'Proof copy failed for %s: %s', self::type_label( $c->type ), $res->get_error_message() ), Notify::edit_url( $c->id ) );
			}
			// Mark it either way, so a mail error does not repeat every 5 minutes.
			$sent[ $c->id ] = $c->scheduled_at;
		}
		update_option( 'tes_mailer_proofs', array_slice( $sent, -100, null, true ), false );
	}

	/** Send one copy to an address right now (no queue, no rate limit). */
	public static function send_test( $id, $to, $prefix = '[TEST] ' ) {
		$c = self::get( $id );
		if ( ! $c ) {
			return new \WP_Error( 'missing', 'Campaign not found.' );
		}
		$sub = Subscribers::get_by_email( $to );
		if ( ! $sub ) {
			$sub = (object) array(
				'email'      => $to,
				'first_name' => '',
				'token'      => str_repeat( '0', 32 ),
			);
		}
		return Mailer::send(
			$to,
			$prefix . Templates::personalize_text( self::subject( $c ), $sub ),
			Tracking::wrap( Templates::personalize( self::render( $c ), $sub ), 'campaign', $c->id, 0, self::utm_campaign( $c ) ),
			array( 'one_click_url' => Subscribers::one_click_url( $sub ) )
		);
	}
}
