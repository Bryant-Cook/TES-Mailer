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
		if ( Settings::get( 'coupon_first_order' ) ) {
			$c->update_meta_data( self::META_FIRST, 1 );
		}
		$c->save();
		return $c->get_id() ? $code : '';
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
