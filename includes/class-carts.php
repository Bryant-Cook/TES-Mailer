<?php
/**
 * Abandoned checkout.
 *
 * When a shopper types their email at checkout, the cart is saved. If no
 * order arrives, reminder 1 goes out after "abandoned_delay1" minutes and
 * reminder 2 after "abandoned_delay2" minutes. Clicking the email link
 * rebuilds the cart and opens checkout.
 */

namespace TES_Mailer;

defined( 'ABSPATH' ) || exit;

class Carts {

	public static function hooks() {
		add_action( 'wp_ajax_tes_mailer_capture', array( __CLASS__, 'capture' ) );
		add_action( 'wp_ajax_nopriv_tes_mailer_capture', array( __CLASS__, 'capture' ) );
		add_action( 'woocommerce_checkout_order_processed', array( __CLASS__, 'order_placed' ), 20, 3 );
		add_action( 'woocommerce_store_api_checkout_order_processed', array( __CLASS__, 'order_placed_block' ) );
		add_action( 'template_redirect', array( __CLASS__, 'maybe_recover' ), 5 );
	}

	public static function get( $id ) {
		global $wpdb;
		return $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . DB::table( 'carts' ) . ' WHERE id = %d', $id ) );
	}

	public static function set_status( $id, $status ) {
		global $wpdb;
		return $wpdb->update( DB::table( 'carts' ), array( 'status' => $status, 'updated_at' => DB::now() ), array( 'id' => (int) $id ) );
	}

	public static function recover_url( $cart ) {
		return add_query_arg( 'tes_recover', $cart->token, home_url( '/' ) );
	}

	/** AJAX: save the current cart under the email typed at checkout. */
	public static function capture() {
		check_ajax_referer( 'tes_mailer_capture', 'nonce' );
		$email = Subscribers::normalize( wp_unslash( $_POST['email'] ?? '' ) ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput
		if ( ! $email || ! WC()->cart || WC()->cart->is_empty() ) {
			wp_send_json_success( array( 'saved' => false ) );
		}

		$items = array();
		foreach ( WC()->cart->get_cart() as $line ) {
			$items[] = array(
				'product_id'   => (int) $line['product_id'],
				'variation_id' => (int) $line['variation_id'],
				'quantity'     => (int) $line['quantity'],
				'variation'    => (array) ( $line['variation'] ?? array() ),
			);
		}

		global $wpdb;
		$t     = DB::table( 'carts' );
		$now   = DB::now();
		$first = sanitize_text_field( wp_unslash( $_POST['first_name'] ?? '' ) );
		$open  = $wpdb->get_row( $wpdb->prepare( "SELECT id FROM {$t} WHERE email = %s AND status = 'open' ORDER BY id DESC LIMIT 1", $email ) );
		$row   = array(
			'items'      => wp_json_encode( $items ),
			'total'      => (float) WC()->cart->get_total( 'edit' ),
			'updated_at' => $now,
		);
		if ( $first ) {
			$row['first_name'] = $first;
		}
		if ( $open ) {
			$wpdb->update( $t, $row, array( 'id' => $open->id ) );
		} else {
			$wpdb->insert(
				$t,
				array_merge(
					$row,
					array(
						'email'      => $email,
						'user_id'    => get_current_user_id(),
						'token'      => Subscribers::token(),
						'status'     => 'open',
						'created_at' => $now,
					)
				)
			);
		}
		wp_send_json_success( array( 'saved' => true ) );
	}

	/** An order closes every open cart for that email and cancels pending reminders. */
	public static function order_placed( $order_id, $posted = array(), $order = null ) {
		$order = $order ? $order : wc_get_order( $order_id );
		if ( ! $order ) {
			return;
		}
		self::close_for_email( $order->get_billing_email() );
	}

	public static function order_placed_block( $order ) {
		self::close_for_email( $order->get_billing_email() );
	}

	public static function close_for_email( $email ) {
		global $wpdb;
		$email = Subscribers::normalize( $email );
		if ( ! $email ) {
			return;
		}
		$wpdb->query( $wpdb->prepare( 'UPDATE ' . DB::table( 'carts' ) . " SET status = 'ordered', updated_at = %s WHERE email = %s AND status = 'open'", DB::now(), $email ) );
		$wpdb->query( $wpdb->prepare( 'UPDATE ' . DB::table( 'queue' ) . " SET status = 'skipped', error = 'ordered' WHERE email = %s AND kind = 'abandoned' AND status = 'queued'", $email ) );
	}

	public static function has_order_since( $email, $utc ) {
		$orders = wc_get_orders(
			array(
				'billing_email' => $email,
				'date_created'  => '>=' . strtotime( $utc . ' UTC' ),
				'status'        => array( 'completed', 'processing', 'on-hold' ),
				'limit'         => 1,
				'return'        => 'ids',
			)
		);
		return ! empty( $orders );
	}

	/** Queue due reminders. Runs every tick. */
	public static function scan() {
		if ( ! Settings::get( 'abandoned_enabled' ) ) {
			return;
		}
		global $wpdb;
		$t  = DB::table( 'carts' );
		$d1 = max( 15, (int) Settings::get( 'abandoned_delay1' ) );
		$d2 = max( $d1 + 60, (int) Settings::get( 'abandoned_delay2' ) );

		$due = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT * FROM {$t} WHERE status = 'open' AND clicked = 0 AND (
					(reminders = 0 AND updated_at <= UTC_TIMESTAMP() - INTERVAL %d MINUTE)
					OR (reminders = 1 AND created_at <= UTC_TIMESTAMP() - INTERVAL %d MINUTE AND last_reminder_at <= UTC_TIMESTAMP() - INTERVAL 6 HOUR)
				) LIMIT 50",
				$d1,
				$d2
			)
		);
		foreach ( $due as $cart ) {
			if ( self::has_order_since( $cart->email, $cart->created_at ) ) {
				self::set_status( $cart->id, 'ordered' );
				continue;
			}
			$step = (int) $cart->reminders + 1;
			Queue::enqueue(
				'abandoned',
				$cart->email,
				array(
					'ref_id'   => $cart->id * 10 + $step, // One row per cart per step.
					'priority' => 2,
					'payload'  => array( 'step' => $step, 'cart_id' => (int) $cart->id ),
				)
			);
			$wpdb->update(
				$t,
				array(
					'reminders'        => $step,
					'last_reminder_at' => DB::now(),
				),
				array( 'id' => $cart->id )
			);
		}
	}

	public static function expire_old() {
		global $wpdb;
		$wpdb->query( 'UPDATE ' . DB::table( 'carts' ) . " SET status = 'expired' WHERE status = 'open' AND updated_at < UTC_TIMESTAMP() - INTERVAL 14 DAY" );
	}

	/** /?tes_recover=<token>: rebuild the cart and go to checkout. */
	public static function maybe_recover() {
		$token = sanitize_text_field( wp_unslash( $_GET['tes_recover'] ?? '' ) ); // phpcs:ignore WordPress.Security.NonceVerification
		if ( ! $token || ! preg_match( '/^[a-f0-9]{32}$/', $token ) ) {
			return;
		}
		Frontend::no_cache();
		global $wpdb;
		$cart = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . DB::table( 'carts' ) . ' WHERE token = %s', $token ) );
		if ( ! $cart || ! WC()->cart ) {
			wp_safe_redirect( wc_get_cart_url() );
			exit;
		}
		if ( WC()->session && ! WC()->session->has_session() ) {
			WC()->session->set_customer_session_cookie( true );
		}
		WC()->cart->empty_cart();
		foreach ( json_decode( (string) $cart->items, true ) ?: array() as $it ) {
			WC()->cart->add_to_cart( $it['product_id'], max( 1, (int) $it['quantity'] ), (int) $it['variation_id'], (array) $it['variation'] );
		}
		if ( WC()->customer ) {
			WC()->customer->set_billing_email( $cart->email );
			if ( $cart->first_name ) {
				WC()->customer->set_billing_first_name( $cart->first_name );
			}
		}
		$wpdb->update( DB::table( 'carts' ), array( 'clicked' => 1 ), array( 'id' => $cart->id ) );
		wp_safe_redirect( wc_get_checkout_url() );
		exit;
	}
}
