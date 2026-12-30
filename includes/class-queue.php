<?php
/**
 * Send queue with an hourly rate limit.
 *
 * The server crontab runs `wp tes-mailer tick` every 5 minutes. WP-Cron runs
 * the same tick as a backup when the crontab has not run for 10 minutes.
 * A lock option keeps two ticks from running at once.
 */

namespace TES_Mailer;

defined( 'ABSPATH' ) || exit;

class Queue {

	const CRON_HOOK = 'tes_mailer_cron';
	const LOCK      = 'tes_mailer_lock';

	public static function hooks() {
		add_filter( 'cron_schedules', array( __CLASS__, 'cron_schedules' ) ); // phpcs:ignore WordPress.WP.CronInterval
		add_action( self::CRON_HOOK, array( __CLASS__, 'wp_cron_tick' ) );
		add_action( 'wp_mail_succeeded', array( __CLASS__, 'log_site_mail' ) );
		if ( ! wp_next_scheduled( self::CRON_HOOK ) ) {
			self::schedule();
		}
	}

	public static function cron_schedules( $s ) {
		$s['tes_mailer_5min'] = array(
			'interval' => 300,
			'display'  => 'Every 5 minutes (TES Mailer)',
		);
		return $s;
	}

	public static function schedule() {
		if ( ! wp_next_scheduled( self::CRON_HOOK ) ) {
			wp_schedule_event( time() + 60, 'tes_mailer_5min', self::CRON_HOOK );
		}
	}

	public static function wp_cron_tick() {
		$last_cli = (int) get_option( 'tes_mailer_last_cli_tick', 0 );
		if ( time() - $last_cli < 600 ) {
			return; // The server crontab is running. Let it do the work.
		}
		self::tick( array( 'max_seconds' => 20, 'per_tick' => 15 ) );
	}

	/**
	 * One run: start due campaigns, run daily jobs, scan carts, send a batch.
	 *
	 * @return array|false Summary, or false if another tick holds the lock.
	 */
	public static function tick( $opts = array() ) {
		if ( ! self::lock() ) {
			return false;
		}
		$summary = array();
		try {
			Daily::maybe_run();
			Mentions::maybe_run();
			Report::maybe_run();
			Share_Watch::maybe_run();
			Failure_Alert::maybe_run();
			Generator::maybe_generate_weekly();
			Campaigns::send_proofs();
			Campaigns::approval_alerts();
			Campaigns::start_due();
			if ( class_exists( 'WooCommerce' ) ) {
				Carts::scan();
			}
			if ( ! empty( $opts['cli'] ) ) {
				Bounces::maybe_process();
			}
			$summary = self::process( $opts );
			Campaigns::finalize();
			Calendar::maybe_sync();
		} finally {
			self::unlock();
		}
		return $summary;
	}

	private static function lock() {
		$now = time();
		if ( add_option( self::LOCK, $now, '', false ) ) {
			return true;
		}
		$held = (int) get_option( self::LOCK );
		if ( $now - $held > 600 ) {
			update_option( self::LOCK, $now, false );
			return true;
		}
		return false;
	}

	private static function unlock() {
		delete_option( self::LOCK );
	}

	/**
	 * Add one email to the queue. Duplicate kind + ref + email rows are ignored.
	 *
	 * @param string $kind  campaign, welcome, abandoned, post_purchase.
	 * @param string $email Recipient.
	 * @param array  $args  ref_id, subscriber_id, priority, payload (array), send_after (UTC string).
	 * @return bool True when a new row was added.
	 */
	public static function enqueue( $kind, $email, $args = array() ) {
		global $wpdb;
		$email = Subscribers::normalize( $email );
		if ( ! $email ) {
			return false;
		}
		$sql = $wpdb->prepare(
			'INSERT IGNORE INTO ' . DB::table( 'queue' ) . ' (kind, ref_id, subscriber_id, email, priority, payload, status, send_after, created_at) VALUES (%s, %d, %d, %s, %d, %s, %s, %s, %s)',
			$kind,
			(int) ( $args['ref_id'] ?? 0 ),
			(int) ( $args['subscriber_id'] ?? 0 ),
			$email,
			(int) ( $args['priority'] ?? 5 ),
			wp_json_encode( $args['payload'] ?? array() ),
			'queued',
			$args['send_after'] ?? DB::now(),
			DB::now()
		);
		return (bool) $wpdb->query( $sql ); // phpcs:ignore WordPress.DB.PreparedSQL
	}

	/**
	 * Queue a campaign for every subscribed contact in one query. Returns the row count.
	 * Contacts who turned off the campaign's topic on the preferences page are left out,
	 * and so are contacts the sunset rule marked inactive (see Subscribers::sunset()).
	 * With "engaged_days" set, only people active in that many days get it. Mail to people who
	 * never open it brings spam complaints. Opt-in topics skip this rule: those people asked for them.
	 */
	public static function enqueue_campaign( $campaign_id ) {
		global $wpdb;
		$now   = DB::now();
		$c     = Campaigns::get( $campaign_id );
		if ( $c && 'review_catchup' === $c->type ) {
			return self::enqueue_catchup( $c ); // Recent buyers only, never the subscriber list.
		}
		if ( $c && 'winback' === $c->type ) {
			$n = 0; // Quiet customers only, never the whole subscriber list.
			foreach ( Subscribers::quiet_customers() as $sid ) {
				$sub = Subscribers::get( $sid );
				if ( $sub && self::enqueue( 'campaign', $sub->email, array( 'ref_id' => (int) $c->id, 'subscriber_id' => $sid ) ) ) {
					Subscribers::update( $sid, array( 'winback_at' => DB::now() ) );
					++$n;
				}
			}
			return $n;
		}
		$topic = $c ? Subscribers::topic_for( $c->type ) : '';
		// Opt-in topics (the weekly recap) go only to people who turned them on.
		$match = Subscribers::is_optin( $topic ) ? 'FIND_IN_SET(%s, optins) > 0' : 'FIND_IN_SET(%s, optouts) = 0';
		$days  = Subscribers::is_optin( $topic ) ? 0 : (int) Settings::get( 'engaged_days' );
		if ( $days > 0 ) {
			$cutoff = gmdate( 'Y-m-d H:i:s', time() - $days * DAY_IN_SECONDS );
			$match .= $wpdb->prepare( ' AND ( last_active_at >= %s OR created_at >= %s )', $cutoff, $cutoff );
		}
		$sql   = $wpdb->prepare(
			'INSERT IGNORE INTO ' . DB::table( 'queue' ) . " (kind, ref_id, subscriber_id, email, priority, payload, status, send_after, created_at)
			SELECT 'campaign', %d, id, email, 5, '', 'queued', %s, %s FROM " . DB::table( 'subscribers' ) . " WHERE status = 'subscribed' AND inactive_at IS NULL AND {$match}", // phpcs:ignore WordPress.DB.PreparedSQL -- $match is a fixed string plus a prepared date check.
			$campaign_id,
			$now,
			$now,
			$topic
		);
		$wpdb->query( $sql ); // phpcs:ignore WordPress.DB.PreparedSQL
		return (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM ' . DB::table( 'queue' ) . " WHERE kind = 'campaign' AND ref_id = %d", $campaign_id ) );
	}

	/** Queue the catch-up review request, one row per recent buyer who still gets review requests. */
	private static function enqueue_catchup( $c ) {
		$n = 0;
		foreach ( Reviews::catchup( (int) ( $c->d['days'] ?? 90 ) ) as $email => $who ) {
			$o   = $who['order'];
			$sub = Subscribers::ensure_contact( $email, $o->get_billing_first_name(), $o->get_billing_last_name(), $o->get_customer_id() );
			if ( Subscribers::wants( $sub, 'reviews' ) && self::enqueue( 'campaign', $email, array( 'ref_id' => (int) $c->id, 'subscriber_id' => (int) $sub->id ) ) ) {
				++$n;
			}
		}
		return $n;
	}

	public static function cancel_for_email( $email, $kinds ) {
		global $wpdb;
		$in = implode( ',', array_fill( 0, count( $kinds ), '%s' ) );
		$wpdb->query( $wpdb->prepare( 'UPDATE ' . DB::table( 'queue' ) . " SET status = 'skipped', error = 'unsubscribed' WHERE email = %s AND status = 'queued' AND kind IN ({$in})", array_merge( array( $email ), $kinds ) ) ); // phpcs:ignore WordPress.DB.PreparedSQL
	}

	public static function sent_last_hour() {
		global $wpdb;
		return (int) $wpdb->get_var( 'SELECT COUNT(*) FROM ' . DB::table( 'queue' ) . " WHERE status = 'sent' AND sent_at > UTC_TIMESTAMP() - INTERVAL 1 HOUR" );
	}

	public static function pending_count() {
		global $wpdb;
		return (int) $wpdb->get_var( 'SELECT COUNT(*) FROM ' . DB::table( 'queue' ) . " WHERE status = 'queued'" );
	}

	/**
	 * Log every email WordPress sends (WooCommerce orders, password resets)
	 * as a "site" row, so the hourly count includes them.
	 */
	public static function log_site_mail( $mail ) {
		global $wpdb;
		$to = is_array( $mail['to'] ?? null ) ? $mail['to'] : array( $mail['to'] ?? '' );
		foreach ( $to as $addr ) {
			$email = Subscribers::normalize( preg_replace( '/^.*<([^>]+)>.*$/', '$1', (string) $addr ) );
			if ( ! $email ) {
				continue;
			}
			$wpdb->insert(
				DB::table( 'queue' ),
				array(
					'kind'       => 'site',
					'ref_id'     => (int) floor( microtime( true ) * 1000 ) + wp_rand( 0, 999 ),
					'email'      => $email,
					'priority'   => 0,
					'payload'    => wp_json_encode( array( 'subject' => mb_substr( (string) ( $mail['subject'] ?? '' ), 0, 150 ) ) ),
					'status'     => 'sent',
					'send_after' => DB::now(),
					'sent_at'    => DB::now(),
					'created_at' => DB::now(),
				)
			);
		}
	}

	/** Delete old log rows so the table stays small. */
	public static function prune() {
		global $wpdb;
		$t = DB::table( 'queue' );
		$wpdb->query( "DELETE FROM {$t} WHERE kind = 'site' AND sent_at < UTC_TIMESTAMP() - INTERVAL 30 DAY" );
		$wpdb->query( "DELETE FROM {$t} WHERE kind = 'campaign' AND status IN ('sent','skipped') AND created_at < UTC_TIMESTAMP() - INTERVAL 180 DAY" );
	}

	/** Claim up to $limit due rows that match a priority filter. Returns the claim ID. */
	private static function claim( $limit, $priority_sql ) {
		global $wpdb;
		$t     = DB::table( 'queue' );
		$claim = bin2hex( random_bytes( 8 ) );
		if ( $limit > 0 ) {
			$wpdb->query(
				$wpdb->prepare(
					"UPDATE {$t} SET status = 'sending', claim = %s, attempts = attempts + 1 WHERE status = 'queued' AND send_after <= UTC_TIMESTAMP() AND {$priority_sql} ORDER BY priority ASC, id ASC LIMIT %d", // phpcs:ignore WordPress.DB.PreparedSQL
					$claim,
					$limit
				)
			);
		}
		return $claim;
	}

	/**
	 * Send a batch inside the hourly budget.
	 *
	 * Order emails, welcome, and reminders (priority below 5) may use the full
	 * hourly limit. Newsletter rows (priority 5) leave "reserve_per_hour" free.
	 */
	public static function process( $opts = array() ) {
		global $wpdb;
		$t        = DB::table( 'queue' );
		$start    = microtime( true );
		$max_secs = (int) ( $opts['max_seconds'] ?? 50 );
		$per_tick = (int) ( $opts['per_tick'] ?? Settings::get( 'per_tick' ) );
		$used     = self::sent_last_hour();
		$all_left = (int) Settings::get( 'per_hour' ) - $used;
		$camp_cap = (int) Settings::get( 'per_hour' ) - (int) Settings::get( 'reserve_per_hour' ) - $used;
		$result   = array(
			'sent'    => 0,
			'failed'  => 0,
			'skipped' => 0,
			'used'    => $used,
		);

		// Ticks never overlap (lock), so any row still "sending" here is from a crashed tick.
		// Retry once, then give up so nobody gets two copies.
		$wpdb->query( "UPDATE {$t} SET status = IF(attempts >= 2, 'failed', 'queued'), error = IF(attempts >= 2, 'stuck', error), claim = '' WHERE status = 'sending'" );

		// Master switch. While paused, nothing in the queue is sent. Rows wait until sending is turned on.
		if ( Settings::get( 'sending_paused' ) ) {
			$result['paused'] = true;
			return $result;
		}

		// Never claim more than one tick can send in its time limit (about 70 per 50 seconds),
		// so a crash can only strand a small batch.
		$budget = min( $per_tick, $all_left, 100 );
		if ( $budget <= 0 ) {
			return $result;
		}

		$claim_hi = self::claim( $budget, 'priority < 5' );
		$hi_count = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$t} WHERE claim = %s", $claim_hi ) );
		$claim_lo = self::claim( min( $budget - $hi_count, $camp_cap - $hi_count ), 'priority >= 5' );

		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$t} WHERE claim IN (%s, %s) AND status = 'sending' ORDER BY priority ASC, id ASC", $claim_hi, $claim_lo ) );

		foreach ( $rows as $i => $row ) {
			if ( microtime( true ) - $start > $max_secs ) {
				// Out of time: release the rest for the next tick.
				$ids = wp_list_pluck( array_slice( $rows, $i ), 'id' );
				$wpdb->query( "UPDATE {$t} SET status = 'queued', claim = '', attempts = GREATEST(attempts - 1, 0) WHERE id IN (" . implode( ',', array_map( 'intval', $ids ) ) . ')' ); // phpcs:ignore WordPress.DB.PreparedSQL
				break;
			}

			$out = Dispatcher::send( $row );

			if ( true === $out ) {
				$wpdb->update( $t, array( 'status' => 'sent', 'sent_at' => DB::now(), 'claim' => '', 'error' => '' ), array( 'id' => $row->id ) );
				if ( $row->subscriber_id ) {
					$wpdb->update( DB::table( 'subscribers' ), array( 'last_sent_at' => DB::now() ), array( 'id' => $row->subscriber_id ) );
				}
				++$result['sent'];
			} elseif ( is_wp_error( $out ) && 'skip' === $out->get_error_code() ) {
				$wpdb->update( $t, array( 'status' => 'skipped', 'claim' => '', 'error' => substr( $out->get_error_message(), 0, 250 ) ), array( 'id' => $row->id ) );
				++$result['skipped'];
			} else {
				$msg   = is_wp_error( $out ) ? $out->get_error_message() : 'unknown error';
				$retry = $row->attempts < 3;
				$wpdb->update(
					$t,
					array(
						'status'     => $retry ? 'queued' : 'failed',
						'claim'      => '',
						'error'      => substr( $msg, 0, 250 ),
						'send_after' => gmdate( 'Y-m-d H:i:s', time() + 900 ),
					),
					array( 'id' => $row->id )
				);
				++$result['failed'];
			}
		}

		if ( $result['failed'] >= 5 ) {
			Notify::push( sprintf( 'TES Mailer: %d emails failed in the last batch. Check the queue.', $result['failed'] ) );
		}
		return $result;
	}
}
