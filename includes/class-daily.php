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
		Waiting::run();
		Queue::prune();
		// Catch scanner bursts the live check missed, then copy real opens and clicks into last_active_at.
		$since = gmdate( 'Y-m-d H:i:s', time() - 3 * DAY_IN_SECONDS );
		Tracking::flag_bursts( $since );
		Subscribers::sync_activity( $since );
		$sunset = Subscribers::winback_close_due() + Subscribers::sunset();
		if ( $sunset > 0 ) {
			Notify::push( sprintf( '180-day rule: %d subscribers were quiet for %d days and did not ask to stay. They no longer get campaigns.', $sunset, (int) Settings::get( 'sunset_days' ) ), admin_url( 'admin.php?page=tes-mailer-subscribers' ) );
		}
		// Keep the server cron log (written by the crontab line) under 1 MB.
		$log = dirname( Notify::file() ) . '/cron.log';
		if ( file_exists( $log ) && filesize( $log ) > 1048576 ) {
			file_put_contents( $log, '' ); // phpcs:ignore WordPress.WP.AlternativeFunctions
		}
		Subscribers::winback_close();
		if ( class_exists( 'WooCommerce' ) ) {
			Carts::expire_old();
			Coupons::cleanup_expired();
			Coupons::scan_reminders();
			Reviews::catchup_report();
		}
	}

	/** Each morning: red card for every unapproved campaign that sends within 72 hours, or whose time passed. */
	public static function review_reminders() {
		foreach ( Campaigns::unapproved() as $c ) {
			$left = strtotime( $c->scheduled_at . ' UTC' ) - time();
			if ( $left <= 72 * HOUR_IN_SECONDS ) {
				Notify::push( Campaigns::approval_message( $c, $left ), Notify::edit_url( $c->id ), Notify::campaign_action( $c->id ) );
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
