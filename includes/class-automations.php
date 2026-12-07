<?php
/**
 * WooCommerce automations: checkout opt-in, day-7 review email, and
 * "new sideboard guide" announcement drafts.
 */

namespace TES_Mailer;

defined( 'ABSPATH' ) || exit;

class Automations {

	/** @var array<int, string[]> Pre-save version names keyed by product ID. */
	private static $version_snapshots = array();

	public static function hooks() {
		if ( Settings::get( 'checkout_optin_enabled' ) ) {
			add_action( 'woocommerce_review_order_before_submit', array( __CLASS__, 'optin_field' ) );
			add_action( 'woocommerce_checkout_order_processed', array( __CLASS__, 'optin_save' ), 10, 3 );
		}
		add_action( 'woocommerce_order_status_completed', array( __CLASS__, 'queue_post_purchase' ) );
		add_action( 'woocommerce_order_status_processing', array( __CLASS__, 'queue_post_purchase' ) );
		add_action( 'transition_post_status', array( __CLASS__, 'guide_published' ), 10, 3 );

		// Snapshot existing Sideboard Guide versions before ACF/WooCommerce save, then check for a newly added version row after.
		add_action( 'pre_post_update', array( __CLASS__, 'snapshot_guide_versions' ), 5 );
		add_action( 'acf/save_post', array( __CLASS__, 'snapshot_guide_versions' ), 5 );
		add_action( 'acf/save_post', array( __CLASS__, 'maybe_queue_guide_update' ), 30 );
		add_action( 'woocommerce_process_product_meta', array( __CLASS__, 'maybe_queue_guide_update' ), 105 );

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
					'intro'      => 'The ' . $name . ' sideboard guide just went live.',
					'product_id' => $post->ID,
					'button'     => 'Get the Guide',
					'guides'     => Products::best_sellers( Settings::get( 'guides_category' ), 3, 90, array( $post->ID ) ),
					'review_id'  => Reviews::pick_quote_id(),
				),
			)
		);
		Notify::push( sprintf( 'New sideboard guide published (%s). An announcement email draft is ready in TES Mailer.', $name ), Notify::edit_url( $id ) );
		return $id;
	}

	/* Sideboard guide version update -> email past buyers ----------------- */

	/** Capture version names on a Sideboard Guide before ACF overwrites postmeta. */
	public static function snapshot_guide_versions( $post_id ) {
		$post_id = is_numeric( $post_id ) ? (int) $post_id : 0;
		if ( $post_id <= 0 || isset( self::$version_snapshots[ $post_id ] ) || 'product' !== get_post_type( $post_id ) ) {
			return;
		}
		$saved = get_post_meta( $post_id, '_tes_mailer_guide_versions', true );
		$names = is_array( $saved ) ? $saved : array();
		foreach ( Products::guide_versions( $post_id ) as $v ) {
			if ( ! empty( $v['version_name'] ) ) {
				$names[] = strtolower( trim( $v['version_name'] ) );
			}
		}
		self::$version_snapshots[ $post_id ] = array_values( array_unique( array_filter( $names ) ) );
	}

	/** Detect when a new version row has been added to an existing Sideboard Guide. */
	public static function maybe_queue_guide_update( $post_id ) {
		$post_id = is_numeric( $post_id ) ? (int) $post_id : 0;
		if ( $post_id <= 0 || 'product' !== get_post_type( $post_id ) || 'publish' !== get_post_status( $post_id ) ) {
			return;
		}
		if ( ! has_term( Settings::get( 'guides_category' ), 'product_cat', $post_id ) ) {
			return;
		}
		$versions = Products::guide_versions( $post_id );
		if ( empty( $versions ) ) {
			return;
		}
		$current_names = array();
		foreach ( $versions as $v ) {
			if ( ! empty( $v['version_name'] ) ) {
				$current_names[] = strtolower( trim( $v['version_name'] ) );
			}
		}
		$current_names = array_values( array_unique( array_filter( $current_names ) ) );
		$before_names  = self::$version_snapshots[ $post_id ] ?? array();
		if ( empty( $before_names ) ) {
			$saved = get_post_meta( $post_id, '_tes_mailer_guide_versions', true );
			if ( is_array( $saved ) ) {
				$before_names = $saved;
			}
		}

		// Record the updated list of known versions on the product.
		$merged = array_values( array_unique( array_merge( $before_names, $current_names ) ) );
		update_post_meta( $post_id, '_tes_mailer_guide_versions', $merged );
		self::$version_snapshots[ $post_id ] = $merged;

		// Only trigger when the guide already had at least one prior version AND the newest version (row 0) is brand-new.
		$latest_version = trim( (string) ( $versions[0]['version_name'] ?? '' ) );
		if ( ! $latest_version || empty( $before_names ) || in_array( strtolower( $latest_version ), $before_names, true ) ) {
			return;
		}
		if ( ! Settings::get( 'guide_update_enabled' ) ) {
			return;
		}
		self::queue_guide_update( $post_id, $latest_version );
	}

	/**
	 * Queue a Sideboard Guide update email to every past buyer of that guide.
	 * If a buyer already has a pending queued guide_update email (for example,
	 * when several guides are updated for the 1st of the month), the new guide
	 * is merged into that same queued email so they receive 1 email with all of
	 * their updated guides.
	 *
	 * @param int    $product_id   Sideboard Guide product ID.
	 * @param string $version_name New version label (e.g. "December 2026 (v15.5)").
	 * @return int Number of buyers queued or merged.
	 */
	public static function queue_guide_update( $product_id, $version_name ) {
		global $wpdb;
		$product_id   = (int) $product_id;
		$version_name = trim( (string) $version_name );
		if ( $product_id <= 0 || '' === $version_name ) {
			return 0;
		}
		$buyers = Products::buyers_of( $product_id );
		if ( ! $buyers ) {
			return 0;
		}
		$q_table    = DB::table( 'queue' );
		$delay_mins = max( 5, (int) Settings::get( 'guide_update_delay' ) );
		$send_after = gmdate( 'Y-m-d H:i:s', time() + $delay_mins * MINUTE_IN_SECONDS );
		$now        = DB::now();
		$ver_lower  = strtolower( $version_name );
		$queued     = 0;

		foreach ( $buyers as $b ) {
			$sub = Subscribers::ensure_contact( $b['email'], $b['first_name'], $b['last_name'], $b['user_id'] );
			if ( ! $sub || in_array( $sub->status, array( 'unsubscribed', 'cleaned' ), true ) ) {
				continue;
			}

			// Skip if this buyer was already queued or sent this exact (product_id, version_name).
			$recent = $wpdb->get_results(
				$wpdb->prepare(
					"SELECT id, status, payload FROM {$q_table} WHERE kind = 'guide_update' AND email = %s AND status IN ('queued','sending','sent') ORDER BY id DESC LIMIT 25",
					$sub->email
				)
			);
			$already_has = false;
			$open_row    = null;
			foreach ( $recent as $r ) {
				$pl   = json_decode( (string) $r->payload, true ) ?: array();
				$list = self::normalize_guide_list( $pl );
				foreach ( $list as $g_item ) {
					if ( (int) $g_item['product_id'] === $product_id && strtolower( trim( $g_item['version'] ) ) === $ver_lower ) {
						$already_has = true;
						break 2;
					}
				}
				if ( 'queued' === $r->status && null === $open_row ) {
					$open_row = $r;
				}
			}
			if ( $already_has ) {
				continue;
			}

			if ( $open_row ) {
				// Merge this guide into the buyer's existing pending queue row so they get 1 combined email.
				$pl     = json_decode( (string) $open_row->payload, true ) ?: array();
				$list   = self::normalize_guide_list( $pl );
				$merged = array();
				foreach ( $list as $g_item ) {
					if ( (int) $g_item['product_id'] !== $product_id ) {
						$merged[] = $g_item;
					}
				}
				$merged[]       = array( 'product_id' => $product_id, 'version' => $version_name );
				$pl['guides']   = $merged;
				unset( $pl['product_id'], $pl['version'] );
				$new_ref = abs( crc32( wp_json_encode( $merged ) ) );
				$wpdb->update(
					$q_table,
					array(
						'ref_id'     => $new_ref,
						'payload'    => wp_json_encode( $pl ),
						'send_after' => $send_after,
					),
					array( 'id' => (int) $open_row->id )
				);
				++$queued;
			} else {
				$ref_id = abs( crc32( $product_id . ':' . $ver_lower ) );
				$ok     = Queue::enqueue(
					'guide_update',
					$sub->email,
					array(
						'ref_id'        => $ref_id,
						'subscriber_id' => (int) $sub->id,
						'priority'      => 4,
						'send_after'    => $send_after,
						'payload'       => array(
							'guides'    => array(
								array(
									'product_id' => $product_id,
									'version'    => $version_name,
								),
							),
							'queued_at' => $now,
						),
					)
				);
				if ( $ok ) {
					++$queued;
				}
			}
		}

		if ( $queued > 0 ) {
			$deck = Products::short_name( get_the_title( $product_id ) );
			Notify::push( sprintf( 'Sideboard guide updated (%s — %s). Update email queued for %d past buyers.', $deck, $version_name, $queued ), admin_url( 'admin.php?page=tes-mailer-campaigns&action=trigger&trigger=guide_update' ) );
		}
		return $queued;
	}

	/** Normalize a guide_update payload into an array of {product_id, version} items. */
	public static function normalize_guide_list( array $payload ) {
		if ( ! empty( $payload['guides'] ) && is_array( $payload['guides'] ) ) {
			$out = array();
			foreach ( $payload['guides'] as $g ) {
				$pid = (int) ( $g['product_id'] ?? 0 );
				$ver = trim( (string) ( $g['version'] ?? '' ) );
				if ( $pid > 0 && '' !== $ver ) {
					$out[] = array( 'product_id' => $pid, 'version' => $ver );
				}
			}
			return $out;
		}
		if ( ! empty( $payload['product_id'] ) && ! empty( $payload['version'] ) ) {
			return array(
				array(
					'product_id' => (int) $payload['product_id'],
					'version'    => trim( (string) $payload['version'] ),
				),
			);
		}
		return array();
	}
}
