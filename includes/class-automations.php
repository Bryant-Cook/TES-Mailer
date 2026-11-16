<?php
/**
 * WooCommerce automations: checkout opt-in, day-7 review email, and
 * "new sideboard guide" announcement drafts.
 */

namespace TES_Mailer;

defined( 'ABSPATH' ) || exit;

class Automations {

	public static function hooks() {
		if ( Settings::get( 'checkout_optin_enabled' ) ) {
			add_action( 'woocommerce_review_order_before_submit', array( __CLASS__, 'optin_field' ) );
			add_action( 'woocommerce_checkout_order_processed', array( __CLASS__, 'optin_save' ), 10, 3 );
		}
		add_action( 'woocommerce_order_status_completed', array( __CLASS__, 'queue_post_purchase' ) );
		add_action( 'woocommerce_order_status_processing', array( __CLASS__, 'queue_post_purchase' ) );
		add_action( 'transition_post_status', array( __CLASS__, 'guide_published' ), 10, 3 );

		if ( Settings::get( 'style_wc_emails' ) ) {
			WC_Emails::hooks();
		}
	}

	/* Checkout opt-in ---------------------------------------------------- */

	public static function optin_field() {
		if ( is_user_logged_in() ) {
			$sub = Subscribers::get_by_email( wp_get_current_user()->user_email );
			if ( $sub && 'subscribed' === $sub->status ) {
				return;
			}
		}
		echo '<p class="form-row tes-mailer-optin"><label class="woocommerce-form__label woocommerce-form__label-for-checkbox checkbox" for="tes_mailer_optin">'
			. '<input type="checkbox" class="woocommerce-form__input woocommerce-form__input-checkbox input-checkbox" name="tes_mailer_optin" id="tes_mailer_optin" value="1"> '
			. '<span>' . esc_html( Settings::get( 'checkout_optin_label' ) ) . '</span></label></p>';
	}

	public static function optin_save( $order_id, $posted, $order ) {
		if ( empty( $_POST['tes_mailer_optin'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification -- WooCommerce verified the checkout nonce.
			return;
		}
		$order = $order ? $order : wc_get_order( $order_id );
		Subscribers::subscribe(
			$order->get_billing_email(),
			array(
				'first_name' => $order->get_billing_first_name(),
				'last_name'  => $order->get_billing_last_name(),
				'source'     => 'checkout',
				'user_id'    => $order->get_customer_id(),
				'ip'         => Frontend::ip(),
			)
		);
		$order->update_meta_data( '_tes_mailer_optin', 1 );
		$order->save();
	}

	/* Day-7 review request ----------------------------------------------- */

	public static function queue_post_purchase( $order_id ) {
		if ( ! Settings::get( 'post_purchase_enabled' ) ) {
			return;
		}
		$order = wc_get_order( $order_id );
		if ( ! $order || ! $order->get_billing_email() || $order->get_meta( '_tes_mailer_pp_queued' ) ) {
			return;
		}
		$created = $order->get_date_created() ? $order->get_date_created()->getTimestamp() : time();
		$when    = max( time(), $created + (int) Settings::get( 'post_purchase_days' ) * DAY_IN_SECONDS );
		Queue::enqueue(
			'post_purchase',
			$order->get_billing_email(),
			array(
				'ref_id'     => $order->get_id(),
				'priority'   => 3,
				'send_after' => gmdate( 'Y-m-d H:i:s', $when ),
			)
		);
		$order->update_meta_data( '_tes_mailer_pp_queued', 1 );
		$order->save();
	}

	/* New sideboard guide -> announcement draft --------------------------- */

	public static function guide_published( $new, $old, $post ) {
		if ( 'publish' !== $new || 'publish' === $old || 'product' !== $post->post_type || ! Settings::get( 'guide_announce_enabled' ) ) {
			return;
		}
		if ( ! has_term( Settings::get( 'guides_category' ), 'product_cat', $post->ID ) ) {
			return;
		}
		$name = Products::short_name( $post->post_title );
		$id   = Campaigns::create(
			array(
				'type'    => 'announcement',
				'status'  => 'draft',
				'subject' => 'NEW: The ' . $name . ' Sideboard Guide is here 🔥',
				'preheader' => 'Every matchup, card by card.',
				'data'    => array(
					'eyebrow'    => 'NEW SIDEBOARD GUIDE',
					'headline'   => 'New Guide: ' . $name,
					'intro'      => 'The ' . $name . ' sideboard guide just went live. It covers every major matchup, what to bring in, what to take out, and why.',
					'product_id' => $post->ID,
					'button'     => 'Get the Guide',
					'guides'     => Products::best_sellers( Settings::get( 'guides_category' ), 3, 90, array( $post->ID ) ),
					'review_id'  => Reviews::pick_quote_id( false ),
				),
			)
		);
		Notify::push( sprintf( 'New sideboard guide published (%s). An announcement email draft is ready in TES Mailer.', $name ) );
		return $id;
	}
}
