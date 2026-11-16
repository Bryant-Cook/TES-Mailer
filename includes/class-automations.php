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
					'review_id'  => Reviews::pick_quote_id( false ),
				),
			)
		);
		Notify::push( sprintf( 'New sideboard guide published (%s). An announcement email draft is ready in TES Mailer.', $name ) );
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
	 *
	 * @param int    $product_id   Sideboard Guide product ID.
	 * @param string $version_name New version label (e.g. "November 2026 (v15.4)").
	 * @return int Number of buyers queued.
	 */
	public static function queue_guide_update( $product_id, $version_name ) {
		$product_id   = (int) $product_id;
		$version_name = trim( (string) $version_name );
		if ( $product_id <= 0 || '' === $version_name ) {
			return 0;
		}
		$buyers = Products::buyers_of( $product_id );
		if ( ! $buyers ) {
			return 0;
		}
		// Deterministic ref_id per (product_id, version_name) so a buyer never gets two emails for the same version.
		$ref_id = abs( crc32( $product_id . ':' . strtolower( $version_name ) ) );
		$now    = DB::now();
		$queued = 0;

		foreach ( $buyers as $b ) {
			$sub = Subscribers::ensure_contact( $b['email'], $b['first_name'], $b['last_name'], $b['user_id'] );
			if ( ! $sub || in_array( $sub->status, array( 'unsubscribed', 'cleaned' ), true ) ) {
				continue;
			}
			$ok = Queue::enqueue(
				'guide_update',
				$sub->email,
				array(
					'ref_id'        => $ref_id,
					'subscriber_id' => (int) $sub->id,
					'priority'      => 4,
					'payload'       => array(
						'product_id' => $product_id,
						'version'    => $version_name,
						'queued_at'  => $now,
					),
				)
			);
			if ( $ok ) {
				++$queued;
			}
		}

		if ( $queued > 0 ) {
			$deck = Products::short_name( get_the_title( $product_id ) );
			Notify::push( sprintf( 'Sideboard guide updated (%s — %s). Update email queued for %d past buyers.', $deck, $version_name, $queued ) );
		}
		return $queued;
	}
}
