<?php
/**
 * Red cards on the Mac for work that waits on Bryant.
 *
 * Runs once per day at 8 AM, from Daily. Each card opens the page where he finishes the work,
 * and the cards stop when the work is done. The words "needs you" make the Mac show a red card.
 *
 * TES Social repeats its own cards (Runner::warn_waiting), and the calendar sync on the bots
 * server checks for the next video (check_next_video).
 */

namespace TES_Mailer;

defined( 'ABSPATH' ) || exit;

class Waiting {

	const OPTION      = 'tes_mailer_waiting_alerts'; // Key of each alert => time of its last push.
	const DECK_DAYS   = 3;
	const REVIEW_DAYS = 2;

	public static function run() {
		// One failed check must not stop the others, or the rest of the daily jobs.
		foreach ( array( 'held_orders', 'donation_decks', 'reviews', 'mulligan' ) as $check ) {
			try {
				self::$check();
			} catch ( \Throwable $e ) {
				error_log( 'TES Mailer waiting check ' . $check . ': ' . $e->getMessage() ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions
			}
		}
	}

	/** True when this alert was never pushed, or its last push is at least $repeat_days old. Records the push. */
	private static function due( $key, $repeat_days ) {
		$told = (array) get_option( self::OPTION, array() );
		// One hour of slack: the daily run does not start at the same second each day.
		if ( isset( $told[ $key ] ) && time() - (int) $told[ $key ] < $repeat_days * DAY_IN_SECONDS - HOUR_IN_SECONDS ) {
			return false;
		}
		$told[ $key ] = time();
		$told         = array_filter( $told, static fn( $t ) => (int) $t > time() - 60 * DAY_IN_SECONDS );
		update_option( self::OPTION, $told, false );
		return true;
	}

	/** Every morning: orders that TES Shipping held, until the label is bought or the order is closed. */
	public static function held_orders() {
		if ( ! function_exists( 'wc_get_orders' ) ) {
			return;
		}
		$closed = array( 'wc-completed', 'wc-cancelled', 'wc-refunded', 'wc-failed', 'wc-checkout-draft' );
		$orders = wc_get_orders(
			array(
				'type'       => 'shop_order',
				'limit'      => 20,
				'status'     => array_values( array_diff( array_keys( wc_get_order_statuses() ), $closed ) ),
				// meta_key and meta_value work in both WooCommerce order storages. meta_query does not.
				'meta_key'   => '_tes_ship_status', // phpcs:ignore WordPress.DB.SlowDBQuery
				'meta_value' => 'held', // phpcs:ignore WordPress.DB.SlowDBQuery
			)
		);
		foreach ( $orders as $order ) {
			if ( 'held' !== (string) $order->get_meta( '_tes_ship_status', true ) ) {
				continue;
			}
			Notify::push( sprintf( 'Order #%s needs you. Its shipping is still held, and no label is bought.', $order->get_order_number() ), $order->get_edit_order_url() );
		}
	}

	/** Donation decks with no details after 3 days, then once a week. */
	public static function donation_decks() {
		global $wpdb;
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT id, donor, created_at FROM ' . DB::table( 'recording' ) . " WHERE is_donation = 1 AND deck = 'Details pending' AND status IN ('queued','up_next') AND created_at <= %s", // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
				gmdate( 'Y-m-d H:i:s', time() - self::DECK_DAYS * DAY_IN_SECONDS )
			)
		);
		foreach ( $rows as $r ) {
			if ( self::due( 'deck-' . $r->id, 7 ) ) {
				$days = (int) floor( ( time() - strtotime( $r->created_at . ' UTC' ) ) / DAY_IN_SECONDS );
				Notify::push( sprintf( 'The donation deck from %s needs you. It has no deck details after %d days.', $r->donor ? $r->donor : 'a donor', $days ), admin_url( 'admin.php?page=tes-mailer-recording' ) );
			}
		}
	}

	/** Product reviews that wait for approval for 2 days, then once a week. One card for all of them. */
	public static function reviews() {
		global $wpdb;
		$ids = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT c.comment_ID FROM {$wpdb->comments} c INNER JOIN {$wpdb->posts} p ON p.ID = c.comment_post_ID WHERE p.post_type = 'product' AND c.comment_type = 'review' AND c.comment_approved = '0' AND c.comment_date_gmt <= %s",
				gmdate( 'Y-m-d H:i:s', time() - self::REVIEW_DAYS * DAY_IN_SECONDS )
			)
		);
		$push = false;
		foreach ( $ids as $id ) {
			$push = self::due( 'review-' . $id, 7 ) || $push;
		}
		if ( $push ) {
			$n = count( $ids );
			Notify::push(
				sprintf( 'The review list needs you. %s for your approval for %d days or more.', 1 === $n ? '1 product review waits' : $n . ' product reviews wait', self::REVIEW_DAYS ),
				admin_url( 'edit.php?post_type=product&page=product-reviews&comment_status=moderated' ),
				1 === $n ? 'review:' . (int) $ids[0] : ''
			);
		}
	}

	/** The month's Matchup Mulligan date: the first Friday, or the second if the first is the 1st or 2nd. */
	public static function mulligan_date( \DateTimeImmutable $day ) {
		$friday = $day->modify( 'first friday of this month' )->setTime( 10, 0 );
		return (int) $friday->format( 'j' ) <= 2 ? $friday->modify( '+7 days' ) : $friday;
	}

	/** Three days before the Matchup Mulligan date and on that morning, when no article is scheduled or live. */
	public static function mulligan( $now = null ) {
		global $wpdb;
		$now  = $now ? $now : current_datetime();
		$due  = self::mulligan_date( $now );
		$left = (int) $now->setTime( 0, 0 )->diff( $due->setTime( 0, 0 ) )->format( '%r%a' );
		if ( $left < 0 || $left > 3 ) {
			return;
		}
		$found = $wpdb->get_var(
			$wpdb->prepare(
				"SELECT ID FROM {$wpdb->posts} WHERE post_type = 'post' AND post_status IN ('future','publish') AND post_title LIKE %s AND post_date >= %s AND post_date < %s LIMIT 1",
				$wpdb->esc_like( 'Matchup Mulligan' ) . '%',
				$due->format( 'Y-m-01 00:00:00' ),
				$due->modify( 'first day of next month' )->format( 'Y-m-d 00:00:00' )
			)
		);
		// "soon" goes out once, even if the run three days before was missed.
		if ( $found || ! self::due( 'mulligan-' . $due->format( 'Y-m' ) . ( $left ? '-soon' : '-today' ), 30 ) ) {
			return;
		}
		Notify::push(
			sprintf( 'The Matchup Mulligan for %s needs you. It is due %s, and no article is ready to publish.', $due->format( 'F' ), $left ? $due->format( 'l, F j' ) : 'today at 10 AM' ),
			admin_url( 'edit.php?post_type=post&s=Matchup+Mulligan' )
		);
	}
}
