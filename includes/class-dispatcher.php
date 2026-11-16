<?php
/**
 * Turns one queue row into one sent email. Every kind re-checks its
 * conditions at send time, so stale rows are skipped instead of sent.
 */

namespace TES_Mailer;

defined( 'ABSPATH' ) || exit;

class Dispatcher {

	private static $campaigns = array();

	private static function skip( $why ) {
		return new \WP_Error( 'skip', $why );
	}

	/** @return true|\WP_Error */
	public static function send( $row ) {
		$payload = json_decode( (string) $row->payload, true ) ?: array();

		switch ( $row->kind ) {
			case 'campaign':
				return self::campaign( $row );
			case 'welcome':
				return self::welcome( $row );
			case 'abandoned':
				return self::abandoned( $row, $payload );
			case 'post_purchase':
				return self::post_purchase( $row );
		}
		return self::skip( 'unknown kind' );
	}

	private static function campaign( $row ) {
		if ( ! isset( self::$campaigns[ $row->ref_id ] ) ) {
			self::$campaigns[ $row->ref_id ] = Campaigns::get( $row->ref_id );
		}
		$c = self::$campaigns[ $row->ref_id ];
		if ( ! $c || 'sending' !== $c->status || ! $c->html ) {
			return self::skip( 'campaign not sending' );
		}
		$sub = Subscribers::get( $row->subscriber_id );
		if ( ! $sub || 'subscribed' !== $sub->status ) {
			return self::skip( 'not subscribed' );
		}
		return Mailer::send(
			$sub->email,
			Templates::personalize_text( $c->subject, $sub ),
			Tracking::wrap( Templates::personalize( $c->html, $sub ), 'campaign', $c->id, $sub->id, $c->period ? 'newsletter-' . $c->period : 'campaign-' . $c->id ),
			array(
				'one_click_url' => Subscribers::one_click_url( $sub ),
				'bulk'          => true,
			)
		);
	}

	private static function welcome( $row ) {
		$sub = Subscribers::get( $row->subscriber_id );
		if ( ! $sub || 'subscribed' !== $sub->status ) {
			return self::skip( 'not subscribed' );
		}
		$code = $sub->coupon_code;
		// Past customers get the welcome email without a code: it only works on a first order.
		if ( ! $code && class_exists( 'WooCommerce' ) && ! Coupons::is_past_customer( $sub->email ) ) {
			$code = Coupons::create_welcome( $sub->email );
			if ( $code ) {
				Subscribers::update( $sub->id, array( 'coupon_code' => $code ) );
			}
		}
		return Mailer::send(
			$sub->email,
			Templates::personalize_text( Settings::get( $code ? 'welcome_subject' : 'welcome_subject_nocode' ), $sub ),
			Tracking::wrap( Templates::personalize( Templates::welcome( $sub, $code ), $sub ), 'welcome', 0, $sub->id, 'welcome' ),
			array( 'one_click_url' => Subscribers::one_click_url( $sub ) )
		);
	}

	private static function abandoned( $row, $payload ) {
		$cart = Carts::get( (int) ( $payload['cart_id'] ?? 0 ) );
		if ( ! $cart || 'open' !== $cart->status || $cart->clicked ) {
			return self::skip( 'cart closed' );
		}
		if ( Carts::has_order_since( $cart->email, $cart->created_at ) ) {
			Carts::set_status( $cart->id, 'ordered' );
			return self::skip( 'already ordered' );
		}
		$sub = Subscribers::ensure_contact( $cart->email, $cart->first_name, '', $cart->user_id );
		if ( ! $sub || in_array( $sub->status, array( 'unsubscribed', 'cleaned' ), true ) ) {
			return self::skip( 'opted out' );
		}
		$step    = max( 1, min( 2, (int) ( $payload['step'] ?? 1 ) ) );
		$subject = Settings::get( 'abandoned_subject' . $step );
		return Mailer::send(
			$sub->email,
			Templates::personalize_text( $subject, $sub ),
			Tracking::wrap( Templates::personalize( Templates::abandoned( $cart, $step ), $sub ), 'abandoned', $cart->id, $sub->id, 'abandoned-checkout-' . $step ),
			array( 'one_click_url' => Subscribers::one_click_url( $sub ) )
		);
	}

	private static function post_purchase( $row ) {
		$order = function_exists( 'wc_get_order' ) ? wc_get_order( $row->ref_id ) : null;
		if ( ! $order || ! in_array( $order->get_status(), array( 'completed', 'processing' ), true ) ) {
			return self::skip( 'order not complete' );
		}
		$sub = Subscribers::ensure_contact( $order->get_billing_email(), $order->get_billing_first_name(), $order->get_billing_last_name(), $order->get_customer_id() );
		if ( ! $sub || in_array( $sub->status, array( 'unsubscribed', 'cleaned' ), true ) ) {
			return self::skip( 'opted out' );
		}
		$items = Reviews::unreviewed_items( $order );
		if ( ! $items ) {
			return self::skip( 'everything already reviewed' );
		}
		return Mailer::send(
			$sub->email,
			Templates::personalize_text( Settings::get( 'post_purchase_subject' ), $sub ),
			Tracking::wrap( Templates::personalize( Templates::post_purchase( $order, $items ), $sub ), 'post_purchase', $order->get_id(), $sub->id, 'review-request' ),
			array( 'one_click_url' => Subscribers::one_click_url( $sub ) )
		);
	}
}
