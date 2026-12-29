<?php
/**
 * One-time welcome codes. Each code is locked to the subscriber's email,
 * works once, expires, and (optionally) only on a first order.
 */

namespace TES_Mailer;

defined( 'ABSPATH' ) || exit;

class Coupons {

	const META_FIRST = '_tes_mailer_first_order';
	const META_START = '_tes_mailer_start_ts';
	const META_REWARD = '_tes_mailer_review_reward'; // Review reward: works on merch or on one sideboard guide.

	public static function hooks() {
		add_filter( 'woocommerce_coupon_is_valid', array( __CLASS__, 'first_order_only' ), 10, 2 );
		add_filter( 'woocommerce_coupon_get_items_to_apply', array( __CLASS__, 'reward_items' ), 10, 2 );
		add_filter( 'woocommerce_coupon_get_apply_quantity', array( __CLASS__, 'reward_quantity' ), 10, 3 );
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

	/**
	 * The thank-you code for a review. It works on TES merch or on one sideboard guide
	 * (see reward_items()), and only for the buyer's email.
	 *
	 * @return array{code:string,expires:int,percent:int}|array Empty when the code could not be saved.
	 */
	public static function create_reward( $email, $order_id, $percent ) {
		$merch  = self::term_ids( Settings::get( 'coupon_categories' ) );
		$guides = self::term_ids( Settings::get( 'guides_category' ) );
		if ( ! $merch || ! $guides ) {
			return array(); // A code with no category limit would work on the whole store.
		}
		do {
			$code = 'THANKS-' . strtoupper( wp_generate_password( 6, false, false ) );
		} while ( wc_get_coupon_id_by_code( $code ) );
		$expires = time() + (int) Settings::get( 'review_reward_days' ) * DAY_IN_SECONDS;
		$c       = new \WC_Coupon();
		$c->set_code( $code );
		$c->set_description( sprintf( 'TES Mailer review reward for %s, order %d', $email, $order_id ) );
		$c->set_discount_type( 'percent' );
		$c->set_amount( (float) $percent );
		$c->set_individual_use( true );
		$c->set_usage_limit( 1 );
		$c->set_usage_limit_per_user( 1 );
		$c->set_email_restrictions( array( $email ) );
		$c->set_date_expires( $expires );
		$c->set_product_categories( array_merge( $merch, $guides ) );
		$c->update_meta_data( self::META_REWARD, 1 );
		return $c->save() ? array( 'code' => $code, 'expires' => $expires, 'percent' => (int) $percent ) : array();
	}

	/** Raise a review code to a higher discount. False when it was used, expired, or deleted. */
	public static function raise_reward( $code, $percent ) {
		if ( ! self::active_welcome_expires( $code ) ) {
			return false;
		}
		$c = new \WC_Coupon( $code );
		if ( ! $c->get_meta( self::META_REWARD ) ) {
			return false;
		}
		$c->set_amount( (float) $percent );
		return (bool) $c->save();
	}

	/**
	 * A review reward discounts the merch in the order, or one sideboard guide: whichever saves more.
	 * Other coupons pass through unchanged.
	 */
	public static function reward_items( $items, $coupon ) {
		if ( ! $coupon->get_meta( self::META_REWARD ) ) {
			return $items;
		}
		$merch = array();
		$guide = null;
		$total = 0;
		$best  = 0;
		foreach ( $items as $item ) {
			$pid = $item->product->get_parent_id() ? $item->product->get_parent_id() : $item->product->get_id();
			if ( ! has_term( Settings::get( 'guides_category' ), 'product_cat', $pid ) ) {
				$merch[] = $item;
				$total  += $item->price;
			} elseif ( $item->price / $item->quantity > $best ) {
				$guide = $item;
				$best  = $item->price / $item->quantity;
			}
		}
		if ( $guide && $best > $total ) {
			$guide->tes_one = true; // $item is WooCommerce's own copy, so this does not touch the cart.
			return array( $guide );
		}
		return $merch;
	}

	/** One copy of the guide that reward_items() picked. */
	public static function reward_quantity( $quantity, $item, $coupon ) {
		return ! empty( $item->tes_one ) && $coupon->get_meta( self::META_REWARD ) ? min( 1, $quantity ) : $quantity;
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
	 * Delete any coupon that expired more than 30 days ago.
	 * Subscribers keep their coupon_code value in the subscribers table, so they never get a second welcome code.
	 *
	 * @return int Number deleted.
	 */
	public static function cleanup_expired() {
		global $wpdb;
		$ids = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT p.ID FROM {$wpdb->posts} p
				INNER JOIN {$wpdb->postmeta} e ON e.post_id = p.ID AND e.meta_key = 'date_expires' AND e.meta_value <> '' AND CAST(e.meta_value AS UNSIGNED) > 0 AND CAST(e.meta_value AS UNSIGNED) < %d
				WHERE p.post_type = 'shop_coupon'
				LIMIT 200",
				time() - 30 * DAY_IN_SECONDS
			)
		);
		foreach ( $ids as $id ) {
			wp_delete_post( (int) $id, true );
		}
		return count( $ids );
	}

	/**
	 * Return the expiration timestamp of a welcome coupon if it is still valid and unused, or 0.
	 */
	public static function active_welcome_expires( $code ) {
		if ( ! $code || ! function_exists( 'wc_get_coupon_id_by_code' ) ) {
			return 0;
		}
		$id = wc_get_coupon_id_by_code( $code );
		if ( ! $id ) {
			return 0;
		}
		$c = new \WC_Coupon( $id );
		if ( ! $c->get_id() || (int) $c->get_usage_count() > 0 ) {
			return 0;
		}
		$dt = $c->get_date_expires();
		$ts = $dt ? $dt->getTimestamp() : 0;
		return ( $ts > time() ) ? $ts : 0;
	}

	/** The reminder subject, with "5 days left" changed to the time that is really left on this code. */
	public static function reminder_subject( $expires_ts ) {
		$subject = (string) Settings::get( 'coupon_reminder_subject' );
		if ( wp_date( 'Y-m-d', (int) $expires_ts ) === wp_date( 'Y-m-d' ) ) {
			$left = 'Last day';
		} else {
			$days = max( 1, (int) ceil( ( (int) $expires_ts - time() ) / DAY_IN_SECONDS ) );
			$left = 1 === $days ? '1 day left' : $days . ' days left';
		}
		return (string) preg_replace( '/\b\d+ days? left\b/i', $left, $subject );
	}

	/**
	 * Queue a Day-25 reminder (5 days before expiry) for subscribers whose welcome
	 * code has not been used yet and who still have not placed a first order.
	 */
	public static function scan_reminders() {
		if ( ! Settings::get( 'coupon_reminder_enabled' ) ) {
			return 0;
		}
		global $wpdb;
		$subs      = DB::table( 'subscribers' );
		$now       = time();
		$days_left = max( 1, (int) Settings::get( 'coupon_reminder_days_left' ) );
		$window    = $now + $days_left * DAY_IN_SECONDS;

		// The subscribers table and the WordPress tables can use different collations, and MySQL
		// refuses to compare such columns, so the join names one.
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT s.id, s.email, s.coupon_code, CAST(e.meta_value AS UNSIGNED) AS expires_ts
				FROM {$subs} s
				INNER JOIN {$wpdb->posts} p ON p.post_type = 'shop_coupon' AND p.post_status = 'publish' AND p.post_title = s.coupon_code COLLATE utf8mb4_unicode_ci
				INNER JOIN {$wpdb->postmeta} e ON e.post_id = p.ID AND e.meta_key = 'date_expires'
				LEFT JOIN {$wpdb->postmeta} u ON u.post_id = p.ID AND u.meta_key = 'usage_count'
				WHERE s.status = 'subscribed'
				  AND s.coupon_code <> ''
				  AND CAST(e.meta_value AS UNSIGNED) > %d
				  AND CAST(e.meta_value AS UNSIGNED) <= %d
				  AND COALESCE(CAST(u.meta_value AS UNSIGNED), 0) = 0
				LIMIT 100",
				$now,
				$window
			)
		);

		if ( $wpdb->last_error ) {
			Notify::push( 'The coupon reminder check failed, so no reminders go out. ' . mb_substr( $wpdb->last_error, 0, 120 ), admin_url( 'admin.php?page=tes-mailer-campaigns&action=trigger&trigger=coupon_reminder' ) );
			return 0;
		}

		$queued = 0;
		foreach ( $rows as $r ) {
			if ( self::is_past_customer( $r->email ) ) {
				continue;
			}
			$ok = Queue::enqueue(
				'coupon_reminder',
				$r->email,
				array(
					'ref_id'        => (int) $r->id,
					'subscriber_id' => (int) $r->id,
					'priority'      => 3,
					'payload'       => array(
						'code'    => $r->coupon_code,
						'expires' => (int) $r->expires_ts,
					),
				)
			);
			if ( $ok ) {
				++$queued;
			}
		}
		return $queued;
	}

	/**
	 * Point the sale coupon (STORM25SAVE) at this year's sale: it starts working
	 * at 12:00am on Black Friday and stops at 12:00am on January 1.
	 * Creates the coupon if it does not exist yet.
	 */
	public static function roll_sale_coupon( $year ) {
		$code  = (string) Settings::get( 'sale_coupon_code' );
		$start = Generator::black_friday( (int) $year );
		$end   = new \DateTimeImmutable( ( (int) $year + 1 ) . '-01-01 00:00:00', new \DateTimeZone( 'America/New_York' ) );
		$id    = wc_get_coupon_id_by_code( $code );
		$c     = $id ? new \WC_Coupon( $id ) : new \WC_Coupon();
		if ( ! $id ) {
			$c->set_code( $code );
			$c->set_description( 'TES Mailer: yearly Black Friday & Holiday Sale' );
			$c->set_discount_type( 'percent' );
			$c->set_amount( (float) Settings::get( 'sale_coupon_percent' ) );
			$c->set_product_categories( self::term_ids( Settings::get( 'coupon_categories' ) ) );
			$c->set_excluded_product_categories( self::term_ids( Settings::get( 'coupon_exclude_categories' ) ) );
		}
		$c->set_date_expires( $end->getTimestamp() );
		$c->update_meta_data( self::META_START, $start->getTimestamp() );
		$c->save();
		return $c->get_id();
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

	/** Reject the code before its scheduled start date, or for customers who already have a paid order. */
	public static function first_order_only( $valid, $coupon ) {
		if ( ! $valid ) {
			return $valid;
		}
		$start_ts = (int) $coupon->get_meta( self::META_START );
		if ( $start_ts > 0 && time() < $start_ts ) {
			throw new \Exception( sprintf( 'This promo code goes live on %s.', esc_html( wp_date( 'F j, Y', $start_ts ) ) ) );
		}
		if ( ! $coupon->get_meta( self::META_FIRST ) ) {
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
