<?php
/**
 * One-time welcome codes. Each code is locked to the subscriber's email,
 * works once, expires, and (optionally) only on a first order.
 */

namespace TES_Mailer;

defined( 'ABSPATH' ) || exit;

class Coupons {

	const META_FIRST = '_tes_mailer_first_order';

	public static function hooks() {
		add_filter( 'woocommerce_coupon_is_valid', array( __CLASS__, 'first_order_only' ), 10, 2 );
	}

	public static function create_welcome( $email ) {
		for ( $i = 0; $i < 5; $i++ ) {
			$code = 'STORM-' . strtoupper( wp_generate_password( 6, false, false ) );
			if ( ! wc_get_coupon_id_by_code( $code ) ) {
				break;
			}
		}
		$c = new \WC_Coupon();
		$c->set_code( $code );
		$c->set_description( 'TES Mailer welcome code for ' . $email );
		$c->set_discount_type( 'percent' );
		$c->set_amount( (float) Settings::get( 'coupon_percent' ) );
		$c->set_individual_use( true );
		$c->set_usage_limit( 1 );
		$c->set_usage_limit_per_user( 1 );
		$c->set_email_restrictions( array( $email ) );
		$c->set_date_expires( time() + (int) Settings::get( 'coupon_days' ) * DAY_IN_SECONDS );
		// Limit the code to the same categories as the store's other coupons.
		$c->set_product_categories( self::term_ids( Settings::get( 'coupon_categories' ) ) );
		$c->set_excluded_product_categories( self::term_ids( Settings::get( 'coupon_exclude_categories' ) ) );
		if ( Settings::get( 'coupon_first_order' ) ) {
			$c->update_meta_data( self::META_FIRST, 1 );
		}
		$c->save();
		return $c->get_id() ? $code : '';
	}

	/** True when this email already has a paid order (the welcome code would be rejected). */
	public static function is_past_customer( $email ) {
		if ( ! function_exists( 'wc_get_orders' ) ) {
			return false;
		}
		$ids = wc_get_orders(
			array(
				'billing_email' => $email,
				'status'        => array( 'completed', 'processing' ),
				'limit'         => 1,
				'return'        => 'ids',
			)
		);
		return ! empty( $ids );
	}

	/**
	 * Delete welcome codes that expired more than 30 days ago and were never used.
	 * The subscriber keeps their coupon_code value, so they never get a second code.
	 *
	 * @return int Number deleted.
	 */
	public static function cleanup_expired() {
		global $wpdb;
		$ids = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT p.ID FROM {$wpdb->posts} p
				INNER JOIN {$wpdb->postmeta} e ON e.post_id = p.ID AND e.meta_key = 'date_expires' AND e.meta_value <> '' AND e.meta_value < %d
				LEFT JOIN {$wpdb->postmeta} u ON u.post_id = p.ID AND u.meta_key = 'usage_count'
				WHERE p.post_type = 'shop_coupon' AND p.post_excerpt LIKE %s AND COALESCE(u.meta_value, '0') = '0'
				LIMIT 200",
				time() - 30 * DAY_IN_SECONDS,
				$wpdb->esc_like( 'TES Mailer welcome code' ) . '%'
			)
		);
		foreach ( $ids as $id ) {
			wp_delete_post( (int) $id, true );
		}
		return count( $ids );
	}

	/** Product category IDs from a comma-separated list of slugs. */
	public static function term_ids( $slugs ) {
		$ids = array();
		foreach ( array_filter( array_map( 'trim', explode( ',', (string) $slugs ) ) ) as $slug ) {
			$term = get_term_by( 'slug', $slug, 'product_cat' );
			if ( $term ) {
				$ids[] = (int) $term->term_id;
			}
		}
		return $ids;
	}

	/** Shop link for the code's categories (first category page, or the shop). */
	public static function shop_url() {
		$first = trim( explode( ',', (string) Settings::get( 'coupon_categories' ) )[0] );
		$link  = $first ? get_term_link( $first, 'product_cat' ) : '';
		return ( $link && ! is_wp_error( $link ) ) ? $link : home_url( '/shop/' );
	}

	/** Reject the code for customers who already have a paid order. */
	public static function first_order_only( $valid, $coupon ) {
		if ( ! $valid || ! $coupon->get_meta( self::META_FIRST ) ) {
			return $valid;
		}
		$email = '';
		if ( WC()->customer ) {
			$email = WC()->customer->get_billing_email();
		}
		if ( ! $email && is_user_logged_in() ) {
			$email = wp_get_current_user()->user_email;
		}
		if ( ! $email ) {
			return $valid; // Checked again at checkout once the email is known.
		}
		$orders = wc_get_orders(
			array(
				'billing_email' => $email,
				'status'        => array( 'completed', 'processing' ),
				'limit'         => 1,
				'return'        => 'ids',
			)
		);
		if ( $orders ) {
			throw new \Exception( esc_html__( 'This welcome code is for first orders only.', 'tes-mailer' ) );
		}
		return $valid;
	}
}
