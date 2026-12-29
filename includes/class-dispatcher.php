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
			case 'coupon_reminder':
				return self::coupon_reminder( $row, $payload );
			case 'abandoned':
				return self::abandoned( $row, $payload );
			case 'post_purchase':
				return self::post_purchase( $row );
			case 'review_reward':
				return self::review_reward( $row );
			case 'review_bonus':
				return self::review_bonus( $row );
			case 'guide_update':
				return self::guide_update( $row, $payload );
			case 'winback':
				return self::winback( $row );
			case 'prefs_link':
				return self::prefs_link( $row );
		}
		return self::skip( 'unknown kind' );
	}

	/** Greet by the name on the order when the contact has no name. For this email only; nothing is saved. */
	private static function name_from_order( $sub, $order ) {
		if ( '' === trim( (string) $sub->first_name ) ) {
			$sub->first_name = $order->get_billing_first_name();
		}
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
		if ( ! Subscribers::wants( $sub, Subscribers::topic_for( $c->type ) ) ) {
			return self::skip( 'not subscribed' );
		}
		$html = $c->html;
		if ( 'review_catchup' === $c->type ) {
			// Each buyer gets the products from their own orders. Checked again now: they may have reviewed since.
			$mine = Reviews::catchup( (int) ( $c->d['days'] ?? 90 ), $sub->email )[ Subscribers::normalize( $sub->email ) ] ?? null;
			if ( ! $mine ) {
				return self::skip( 'nothing left to review' );
			}
			self::name_from_order( $sub, $mine['order'] );
			$html = Templates::review_catchup( $c->d, $c, $mine['items'] );
		}
		return Mailer::send(
			$sub->email,
			Templates::personalize_text( Campaigns::subject( $c ), $sub ),
			Tracking::wrap( Templates::personalize( $html, $sub ), 'campaign', $c->id, $sub->id, Campaigns::utm_campaign( $c ) ),
			array(
				'one_click_url' => Subscribers::one_click_url( $sub ),
				'bulk'          => true,
			)
		);
	}

	/** The 180-day rule asks before it stops campaigns. The wait starts when this email is sent. */
	private static function winback( $row ) {
		$sub = Subscribers::get( $row->subscriber_id );
		if ( ! $sub || 'subscribed' !== $sub->status || $sub->inactive_at ) {
			return self::skip( 'not subscribed' );
		}
		$res = Mailer::send(
			$sub->email,
			Templates::personalize_text( Settings::get( 'winback_subject' ), $sub ),
			Tracking::wrap( Templates::personalize( Templates::winback_auto(), $sub ), 'winback', 0, $sub->id, 'winback' ),
			array(
				'one_click_url' => Subscribers::one_click_url( $sub ),
				'bulk'          => true,
			)
		);
		if ( ! is_wp_error( $res ) ) {
			Subscribers::update( $sub->id, array( 'winback_due' => gmdate( 'Y-m-d H:i:s', time() + (int) Settings::get( 'winback_wait_days' ) * DAY_IN_SECONDS ) ) );
		}
		return $res;
	}

	/** Private preferences link, asked for on the public preferences page. Not tracked: it is a sign-in style email. */
	private static function prefs_link( $row ) {
		$sub = Subscribers::get( $row->subscriber_id );
		if ( ! $sub || 'cleaned' === $sub->status ) {
			return self::skip( 'no contact' );
		}
		return Mailer::send(
			$sub->email,
			'Your email preferences link for The EPIC Storm',
			Templates::personalize( Templates::prefs_link(), $sub )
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
		if ( ! Subscribers::wants( $sub, 'carts' ) ) {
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

	/** The code that a review earned. Saved on the order first, so a retry sends the same code. */
	private static function review_reward( $row ) {
		$order = function_exists( 'wc_get_order' ) ? wc_get_order( $row->ref_id ) : null;
		if ( ! $order || ! in_array( $order->get_status(), array( 'completed', 'processing' ), true ) ) {
			return self::skip( 'order not complete' );
		}
		$sub = Subscribers::ensure_contact( $order->get_billing_email(), $order->get_billing_first_name(), $order->get_billing_last_name(), $order->get_customer_id() );
		if ( ! $sub || 'cleaned' === $sub->status ) {
			return self::skip( 'address bounces' );
		}
		self::name_from_order( $sub, $order );
		$reward = $order->get_meta( Reviews::REWARD_ORDER );
		if ( ! is_array( $reward ) || empty( $reward['code'] ) ) {
			$reward = Coupons::create_reward( $order->get_billing_email(), $order->get_id(), Reviews::earned_percent( $order ) );
			if ( ! $reward ) {
				return new \WP_Error( 'coupon', 'Could not create the review code.' );
			}
			$order->update_meta_data( Reviews::REWARD_ORDER, $reward );
			$order->save();
		}
		return Mailer::send(
			$sub->email,
			Templates::personalize_text( Settings::get( 'review_reward_subject' ), $sub ),
			Tracking::wrap( Templates::personalize( Templates::review_reward( $reward ), $sub ), 'review_reward', $order->get_id(), $sub->id, 'review-reward' ),
			array( 'one_click_url' => Subscribers::one_click_url( $sub ) )
		);
	}

	/** A second review from the same order: raise the discount on the code they already have. */
	private static function review_bonus( $row ) {
		$order  = function_exists( 'wc_get_order' ) ? wc_get_order( $row->ref_id ) : null;
		$reward = $order ? $order->get_meta( Reviews::REWARD_ORDER ) : null;
		if ( ! is_array( $reward ) || empty( $reward['code'] ) ) {
			return $row->attempts < 3 ? new \WP_Error( 'wait', 'The first code is not ready yet.' ) : self::skip( 'no code to raise' );
		}
		$percent = Reviews::earned_percent( $order );
		$sub     = Subscribers::ensure_contact( $order->get_billing_email(), $order->get_billing_first_name(), $order->get_billing_last_name(), $order->get_customer_id() );
		if ( ! $sub || 'cleaned' === $sub->status ) {
			return self::skip( 'address bounces' );
		}
		// "raised" marks a raise whose email still has to go out, so a failed send tries the email again.
		if ( (int) ( $reward['percent'] ?? 0 ) >= $percent && empty( $reward['raised'] ) ) {
			return self::skip( 'already at the higher discount' );
		}
		if ( ! Coupons::raise_reward( $reward['code'], $percent ) ) {
			return self::skip( 'code used or expired' );
		}
		$reward['percent'] = $percent;
		$reward['raised']  = 1;
		$order->update_meta_data( Reviews::REWARD_ORDER, $reward );
		$order->save();
		self::name_from_order( $sub, $order );
		return Mailer::send(
			$sub->email,
			Templates::personalize_text( str_replace( '{percent}', (string) $percent, Settings::get( 'review_bonus_subject' ) ), $sub ),
			Tracking::wrap( Templates::personalize( Templates::review_reward( $reward, true ), $sub ), 'review_reward', $order->get_id(), $sub->id, 'review-bonus' ),
			array( 'one_click_url' => Subscribers::one_click_url( $sub ) )
		);
	}

	private static function post_purchase( $row ) {
		$order = function_exists( 'wc_get_order' ) ? wc_get_order( $row->ref_id ) : null;
		if ( ! $order || ! in_array( $order->get_status(), array( 'completed', 'processing' ), true ) ) {
			return self::skip( 'order not complete' );
		}
		$sub = Subscribers::ensure_contact( $order->get_billing_email(), $order->get_billing_first_name(), $order->get_billing_last_name(), $order->get_customer_id() );
		if ( ! Subscribers::wants( $sub, 'reviews' ) ) {
			return self::skip( 'opted out' );
		}
		self::name_from_order( $sub, $order );
		$items = Reviews::unreviewed_items( $order );
		if ( ! $items ) {
			return self::skip( 'everything already reviewed' );
		}
		return Mailer::send(
			$sub->email,
			Templates::personalize_text( Reviews::request_subject( Settings::get( 'post_purchase_subject' ), Reviews::offers_reward( $order ) ), $sub ),
			Tracking::wrap( Templates::personalize( Templates::post_purchase( $order, $items ), $sub ), 'post_purchase', $order->get_id(), $sub->id, 'review-request' ),
			array( 'one_click_url' => Subscribers::one_click_url( $sub ) )
		);
	}

	private static function coupon_reminder( $row, $payload ) {
		if ( ! Settings::get( 'coupon_reminder_enabled' ) ) {
			return self::skip( 'disabled' );
		}
		$sub = $row->subscriber_id ? Subscribers::get( $row->subscriber_id ) : Subscribers::get_by_email( $row->email );
		if ( ! Subscribers::wants( $sub, 'deals' ) ) {
			return self::skip( 'not subscribed' );
		}
		if ( class_exists( 'WooCommerce' ) && Coupons::is_past_customer( $sub->email ) ) {
			return self::skip( 'already ordered' );
		}
		$code       = trim( (string) ( $payload['code'] ?? $sub->coupon_code ) );
		$expires_ts = Coupons::active_welcome_expires( $code );
		if ( ! $expires_ts ) {
			return self::skip( 'coupon used or expired' );
		}
		return Mailer::send(
			$sub->email,
			Templates::personalize_text( Coupons::reminder_subject( $expires_ts ), $sub ),
			Tracking::wrap( Templates::personalize( Templates::coupon_reminder( $sub, $code, $expires_ts ), $sub ), 'coupon_reminder', $sub->id, $sub->id, 'welcome-coupon-reminder' ),
			array( 'one_click_url' => Subscribers::one_click_url( $sub ) )
		);
	}

	private static function guide_update( $row, $payload ) {
		if ( ! Settings::get( 'guide_update_enabled' ) ) {
			return self::skip( 'disabled' );
		}
		$sub = $row->subscriber_id ? Subscribers::get( $row->subscriber_id ) : Subscribers::get_by_email( $row->email );
		if ( ! Subscribers::wants( $sub, 'guide_updates' ) ) {
			return self::skip( 'opted out' );
		}
		$raw_guides = Automations::normalize_guide_list( $payload );
		$guides     = array();
		foreach ( $raw_guides as $g ) {
			$pid = (int) $g['product_id'];
			if ( 'publish' !== get_post_status( $pid ) ) {
				continue;
			}
			if ( ! empty( $payload['queued_at'] ) && Products::bought_since( $sub->email, $pid, $payload['queued_at'] ) ) {
				continue; // Buyer already purchased the updated version.
			}
			$guides[] = $g;
		}
		if ( ! $guides ) {
			return self::skip( 'missing or already bought' );
		}
		$subject  = Templates::guide_update_subject( $guides );
		$first_id = (int) $guides[0]['product_id'];
		return Mailer::send(
			$sub->email,
			Templates::personalize_text( $subject, $sub ),
			Tracking::wrap( Templates::personalize( Templates::guide_update( $guides, $sub->email ), $sub ), 'guide_update', $first_id, $sub->id, 'guide-update' ),
			array( 'one_click_url' => Subscribers::one_click_url( $sub ) )
		);
	}
}
