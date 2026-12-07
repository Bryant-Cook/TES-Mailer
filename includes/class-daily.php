<?php
/**
 * Jobs that run once per day: build next month's newsletter draft and
 * remind Bryant when a draft is waiting for review.
 */

namespace TES_Mailer;

defined( 'ABSPATH' ) || exit;

class Daily {

	public static function maybe_run() {
		$today = wp_date( 'Y-m-d' );
		self::maybe_purge_banner_cache( $today );
		if ( get_option( 'tes_mailer_daily' ) === $today || (int) wp_date( 'G' ) < 8 ) {
			return; // Already ran today, or too early in the morning for a push.
		}
		update_option( 'tes_mailer_daily', $today, false );
		Generator::maybe_generate();
		self::review_reminders();
		Queue::prune();
		// Catch scanner bursts the live check missed, then copy real opens and clicks into last_active_at.
		$since = gmdate( 'Y-m-d H:i:s', time() - 3 * DAY_IN_SECONDS );
		Tracking::flag_bursts( $since );
		Subscribers::sync_activity( $since );
		$sunset = Subscribers::sunset();
		if ( $sunset > 0 ) {
			Notify::push( sprintf( 'Sunset rule: %d subscribers had no opens or clicks in %d days. They no longer get campaigns.', $sunset, (int) Settings::get( 'sunset_days' ) ), admin_url( 'admin.php?page=tes-mailer-subscribers' ) );
		}
		// Keep the server cron log (written by the crontab line) under 1 MB.
		$log = dirname( Notify::file() ) . '/cron.log';
		if ( file_exists( $log ) && filesize( $log ) > 1048576 ) {
			file_put_contents( $log, '' ); // phpcs:ignore WordPress.WP.AlternativeFunctions
		}
		if ( class_exists( 'WooCommerce' ) ) {
			Carts::expire_old();
			Coupons::cleanup_expired();
			Coupons::scan_reminders();
		}
	}

	public static function review_reminders() {
		global $wpdb;
		$rows = $wpdb->get_results( 'SELECT id, subject, scheduled_at FROM ' . DB::table( 'campaigns' ) . " WHERE status = 'review' AND type IN ('newsletter','year_in_review','sale','sleeves','recording')" );
		foreach ( $rows as $r ) {
			if ( ! $r->scheduled_at ) {
				continue;
			}
			$hours = ( strtotime( $r->scheduled_at . ' UTC' ) - time() ) / HOUR_IN_SECONDS;
			if ( $hours <= 0 && ! Settings::get( 'newsletter_auto_send' ) ) {
				Notify::push( 'Newsletter send time passed and the draft is still not approved. Open TES Mailer to send it.', Notify::edit_url( $r->id ) );
			} elseif ( $hours > 0 && $hours <= 72 ) {
				Notify::push( sprintf( 'Reminder: the newsletter draft sends %s once you approve it. Review it in WP Admin > TES Mailer.', Campaigns::utc_to_local( $r->scheduled_at ) ), Notify::edit_url( $r->id ) );
			}
		}
	}

	/** Purge page caches at midnight on Black Friday (it moves each year) and New Year's Day (Jan 1) so the top holiday banner appears and disappears across cached pages. */
	private static function maybe_purge_banner_cache( $today ) {
		$md = substr( (string) $today, 5 );
		// The sale banner turns on at Black Friday and off on January 1, so clear page caches on those days.
		$bf = Generator::black_friday( (int) substr( (string) $today, 0, 4 ) )->format( 'm-d' );
		if ( ! in_array( $md, array( $bf, '01-01' ), true ) || get_option( 'tes_mailer_banner_purged' ) === $today ) {
			return;
		}
		update_option( 'tes_mailer_banner_purged', $today, false );
		if ( function_exists( 'wp_cache_clear_cache' ) ) {
			wp_cache_clear_cache();
		}
		if ( class_exists( '\autoptimizeCache' ) ) {
			\autoptimizeCache::clearall();
		}
		if ( class_exists( '\CF\WordPress\Hooks' ) ) {
			$hooks = new \CF\WordPress\Hooks();
			if ( method_exists( $hooks, 'purgeCacheEverything' ) ) {
				$hooks->purgeCacheEverything();
			}
		}
	}
}
