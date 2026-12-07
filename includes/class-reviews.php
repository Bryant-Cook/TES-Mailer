<?php
/**
 * Reviews.
 *
 * The store only accepts reviews from verified owners, and WooCommerce's
 * product-page form only works for logged-in buyers. Most buyers check out
 * as guests, so they could not leave a review. This page fixes that: the
 * link in the day-7 email carries the order ID and the order's secret key,
 * which proves ownership without a login.
 *
 * URL: /?tes_review=<order_id>&k=<order_key>&p=<product_id>&r=<1-5>
 */

namespace TES_Mailer;

defined( 'ABSPATH' ) || exit;

class Reviews {

	public static function hooks() {
		add_action( 'template_redirect', array( __CLASS__, 'maybe_render' ), 5 );
	}

	public static function review_url( $order, $product_id, $rating = 0 ) {
		$args = array(
			'tes_review' => $order->get_id(),
			'k'          => $order->get_order_key(),
			'p'          => (int) $product_id,
		);
		if ( $rating ) {
			$args['r'] = (int) $rating;
		}
		return add_query_arg( $args, home_url( '/' ) );
	}

	public static function has_review( $email, $product_id ) {
		global $wpdb;
		return (bool) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT comment_ID FROM {$wpdb->comments} WHERE comment_post_ID = %d AND comment_author_email = %s AND comment_type = 'review' AND comment_approved IN ('0','1') LIMIT 1",
				$product_id,
				$email
			)
		);
	}

	/** Parent product IDs in an order that this buyer has not reviewed yet. */
	public static function unreviewed_items( $order ) {
		$email = $order->get_billing_email();
		$out   = array();
		foreach ( $order->get_items() as $item ) {
			$pid = (int) $item->get_product_id();
			if ( ! $pid || in_array( $pid, $out, true ) ) {
				continue;
			}
			$p = wc_get_product( $pid );
			if ( ! $p || 'publish' !== $p->get_status() || ! $p->get_reviews_allowed() ) {
				continue;
			}
			if ( ! self::has_review( $email, $pid ) ) {
				$out[] = $pid;
			}
		}
		return $out;
	}

	/* ------------------------------------------------------------------
	 * Review quotes for emails
	 * ------------------------------------------------------------------ */

	private static function candidates( $limit = 25 ) {
		global $wpdb;
		return $wpdb->get_col(
			$wpdb->prepare(
				"SELECT c.comment_ID FROM {$wpdb->comments} c
				INNER JOIN {$wpdb->commentmeta} m ON m.comment_id = c.comment_ID AND m.meta_key = 'rating' AND m.meta_value = '5'
				WHERE c.comment_type = 'review' AND c.comment_approved = '1' AND CHAR_LENGTH(c.comment_content) BETWEEN 40 AND 1500
				ORDER BY c.comment_date_gmt DESC LIMIT %d",
				(int) $limit
			)
		);
	}

	/**
	 * Newest 5-star review on any of these products (4-star if none), or 0.
	 * Used by product emails, so the quote is about the product being shown.
	 */
	public static function quote_for_products( array $product_ids, $min_length = 20 ) {
		global $wpdb;
		$ids = array_filter( array_map( 'intval', $product_ids ) );
		if ( ! $ids ) {
			return 0;
		}
		$in = implode( ',', $ids );
		return (int) $wpdb->get_var(
			"SELECT c.comment_ID FROM {$wpdb->comments} c
			INNER JOIN {$wpdb->commentmeta} m ON m.comment_id = c.comment_ID AND m.meta_key = 'rating' AND m.meta_value >= 4
			WHERE c.comment_type = 'review' AND c.comment_approved = '1' AND c.comment_post_ID IN ({$in}) AND CHAR_LENGTH(c.comment_content) BETWEEN " . max( 1, (int) $min_length ) . " AND 1500
			ORDER BY m.meta_value DESC, c.comment_date_gmt DESC LIMIT 1" // phpcs:ignore WordPress.DB.PreparedSQL -- IDs and the length are cast to int.
		);
	}

	/** Days before and after today in which a campaign's quote counts as taken. */
	const BUSY_DAYS = 60;

	/**
	 * Review IDs on campaigns that sent in the last BUSY_DAYS days, are due in
	 * the next BUSY_DAYS days, or are drafts with no date yet. Hand-picked
	 * quotes count too, because this reads the campaigns themselves.
	 *
	 * @return int[]
	 */
	public static function busy_quote_ids() {
		global $wpdb;
		$rows = $wpdb->get_col(
			$wpdb->prepare(
				'SELECT data FROM ' . DB::table( 'campaigns' ) . '
				WHERE COALESCE( finished_at, scheduled_at, created_at ) BETWEEN %s AND %s',
				gmdate( 'Y-m-d H:i:s', time() - self::BUSY_DAYS * DAY_IN_SECONDS ),
				gmdate( 'Y-m-d H:i:s', time() + self::BUSY_DAYS * DAY_IN_SECONDS )
			)
		);
		$ids = array();
		foreach ( $rows as $json ) {
			$d = json_decode( (string) $json, true );
			if ( ! empty( $d['review_id'] ) ) {
				$ids[] = (int) $d['review_id'];
			}
		}
		return array_values( array_unique( $ids ) );
	}

	/**
	 * When each review was last used in any email, as [review ID => Unix time].
	 * The first call seeds it from the campaigns and the old per-email lists.
	 */
	private static function quote_log() {
		$log = get_option( 'tes_mailer_quote_log', null );
		if ( is_array( $log ) ) {
			return $log;
		}
		global $wpdb;
		$log = array();
		// The old lists hold no times, so they sort as older than any campaign.
		foreach ( array( 'tes_mailer_used_quotes', 'tes_mailer_used_quotes_weekly' ) as $opt ) {
			foreach ( array_reverse( array_map( 'intval', (array) get_option( $opt, array() ) ) ) as $i => $id ) {
				$log[ $id ] = max( $log[ $id ] ?? 0, 1 + $i );
			}
		}
		foreach ( $wpdb->get_results( 'SELECT data, COALESCE( finished_at, scheduled_at, created_at ) AS at FROM ' . DB::table( 'campaigns' ) ) as $r ) {
			$d = json_decode( (string) $r->data, true );
			if ( ! empty( $d['review_id'] ) ) {
				$id         = (int) $d['review_id'];
				$log[ $id ] = max( $log[ $id ] ?? 0, (int) strtotime( $r->at . ' UTC' ) );
			}
		}
		update_option( 'tes_mailer_quote_log', $log, false );
		return $log;
	}

	private static function log_quote( $id ) {
		$log        = self::quote_log();
		$log[ $id ] = time();
		update_option( 'tes_mailer_quote_log', $log, false );
	}

	/**
	 * A 5-star review ID from one rotation that every email shares. It skips
	 * quotes that another campaign uses (see busy_quote_ids), then takes the
	 * quote used longest ago, newest review first on a tie.
	 *
	 * @param bool $record True for a campaign, so later picks skip it. False
	 *                     for one-to-one emails (welcome, cart, coupon, guide
	 *                     update) and previews: they still avoid the
	 *                     campaigns' quotes but do not use up the rotation.
	 */
	public static function pick_quote_id( $record = true ) {
		$ids = array_map( 'intval', self::candidates( 200 ) );
		if ( ! $ids ) {
			return 0;
		}
		$free = array_values( array_diff( $ids, self::busy_quote_ids() ) );
		$pool = $free ? $free : $ids;
		$log  = self::quote_log();
		$pick = 0;
		foreach ( $pool as $id ) {
			if ( ! $pick || ( $log[ $id ] ?? 0 ) < ( $log[ $pick ] ?? 0 ) ) {
				$pick = $id;
			}
		}
		if ( $record ) {
			self::log_quote( $pick );
		}
		return $pick;
	}

	/**
	 * Review for the weekly recap. First choice: a review of a guide shown in
	 * that email (short reviews like "Very helpful" count, because the quote
	 * sits next to its own video), unless another campaign uses it.
	 * Otherwise: the shared rotation.
	 */
	public static function pick_weekly_quote_id( array $guide_ids ) {
		$id = self::quote_for_products( $guide_ids, 10 );
		if ( $id && ! in_array( $id, self::busy_quote_ids(), true ) ) {
			self::log_quote( $id );
			return $id;
		}
		return self::pick_quote_id();
	}

	public static function quote( $id ) {
		$c = get_comment( $id );
		if ( ! $c || '1' !== (string) $c->comment_approved ) {
			return null;
		}
		$text  = trim( preg_replace( '/\s+/', ' ', wp_strip_all_tags( str_ireplace( array( '<br/>', '<br>', '<br />' ), ' ', $c->comment_content ) ) ) );
		$parts = preg_split( '/\s+/', trim( $c->comment_author ) );
		$name  = $parts[0] . ( isset( $parts[1] ) ? ' ' . mb_substr( $parts[1], 0, 1 ) . '.' : '' );
		$permalink = get_permalink( $c->comment_post_ID );
		return array(
			'rating'      => max( 1, min( 5, (int) get_comment_meta( $id, 'rating', true ) ) ),
			'text'        => YouTube::trim_sentences( $text, 600 ), // Full quote unless very long.
			'cut'         => mb_strlen( $text ) > 600,
			'author'      => $name,
			'product'     => Products::short_name( get_the_title( $c->comment_post_ID ) ),
			'product_url' => $permalink,
			'url'         => $permalink . '#reviews',
		);
	}

	/* ------------------------------------------------------------------
	 * Review page
	 * ------------------------------------------------------------------ */

	public static function maybe_render() {
		if ( ! isset( $_GET['tes_review'] ) || ! function_exists( 'wc_get_order' ) ) { // phpcs:ignore WordPress.Security.NonceVerification
			return;
		}
		Frontend::no_cache();

		$order_id = absint( $_GET['tes_review'] );                         // phpcs:ignore WordPress.Security.NonceVerification
		$key      = sanitize_text_field( wp_unslash( $_GET['k'] ?? '' ) ); // phpcs:ignore WordPress.Security.NonceVerification
		$pid      = absint( $_GET['p'] ?? 0 );                             // phpcs:ignore WordPress.Security.NonceVerification
		$rating   = min( 5, absint( $_GET['r'] ?? 0 ) );                   // phpcs:ignore WordPress.Security.NonceVerification
		$order    = wc_get_order( $order_id );

		$state = 'form';
		$error = '';
		if ( ! $order || ! $key || ! hash_equals( $order->get_order_key(), $key ) ) {
			$state = 'invalid';
		} elseif ( ! in_array( $pid, array_map( static fn( $i ) => (int) $i->get_product_id(), array_values( $order->get_items() ) ), true ) ) {
			$state = 'invalid';
		} elseif ( self::has_review( $order->get_billing_email(), $pid ) ) {
			$state = 'done';
		} elseif ( 'POST' === ( $_SERVER['REQUEST_METHOD'] ?? '' ) ) {
			$result = self::handle_post( $order, $pid );
			if ( is_wp_error( $result ) ) {
				$error  = $result->get_error_message();
				$rating = absint( $_POST['rating'] ?? 0 ); // phpcs:ignore WordPress.Security.NonceVerification
			} else {
				$state = 'thanks';
			}
		}

		Frontend::render_page( 'Review Your Order', self::page_html( $state, $order, $pid, $rating, $error ) );
	}

	private static function handle_post( $order, $pid ) {
		if ( ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['_tes_review'] ?? '' ) ), 'tes_review_' . $order->get_id() . '_' . $pid ) ) {
			return new \WP_Error( 'nonce', 'Your session expired. Please submit the form again.' );
		}
		$rating = absint( $_POST['rating'] ?? 0 );
		$text   = trim( sanitize_textarea_field( wp_unslash( $_POST['review'] ?? '' ) ) );
		$name   = trim( sanitize_text_field( wp_unslash( $_POST['author'] ?? '' ) ) );
		if ( $rating < 1 || $rating > 5 ) {
			return new \WP_Error( 'rating', 'Pick a star rating from 1 to 5.' );
		}
		if ( mb_strlen( $text ) < 10 ) {
			return new \WP_Error( 'text', 'Write at least a sentence about the product.' );
		}
		if ( ! $name ) {
			$name = trim( $order->get_billing_first_name() . ' ' . mb_substr( $order->get_billing_last_name(), 0, 1 ) );
		}

		// WooCommerce strips newlines in reviews, so paragraphs need <br/> tags.
		$content  = str_replace( array( "\r\n", "\r" ), "\n", mb_substr( $text, 0, 3000 ) );
		$content  = str_replace( "\n", '<br/>', preg_replace( "/\n{3,}/", "\n\n", $content ) );
		$approved = Settings::get( 'reviews_auto_approve' ) ? 1 : 0;

		$comment_id = wp_insert_comment(
			array(
				'comment_post_ID'      => $pid,
				'comment_author'       => $name,
				'comment_author_email' => $order->get_billing_email(),
				'comment_author_url'   => '',
				'comment_content'      => $content,
				'comment_type'         => 'review',
				'comment_parent'       => 0,
				'user_id'              => (int) $order->get_customer_id(),
				'comment_author_IP'    => Frontend::ip(),
				'comment_agent'        => 'TES Mailer review page',
				'comment_date'         => current_time( 'mysql' ),
				'comment_date_gmt'     => current_time( 'mysql', true ),
				'comment_approved'     => $approved,
			)
		);
		if ( ! $comment_id ) {
			return new \WP_Error( 'save', 'Something went wrong saving your review. Please try again.' );
		}
		update_comment_meta( $comment_id, 'rating', $rating );
		update_comment_meta( $comment_id, 'verified', 1 );

		if ( class_exists( '\WC_Comments' ) ) {
			\WC_Comments::clear_transients( $pid );
		}
		if ( $approved ) {
			self::purge_product( $pid );
		}
		Notify::push(
			sprintf(
				'New %d-star review on %s from %s%s',
				$rating,
				Products::short_name( get_the_title( $pid ) ),
				$name,
				$approved ? '' : ' (waiting for approval)'
			),
			// Approved: the review on the product page. Waiting: the moderation list.
			$approved ? get_permalink( $pid ) . '#reviews' : admin_url( 'edit.php?post_type=product&page=product-reviews&comment_status=moderated' )
		);
		return $comment_id;
	}

	/** Clear page caches for a product so the new review shows. */
	public static function purge_product( $pid ) {
		if ( function_exists( 'wpsc_delete_post_cache' ) ) {
			wpsc_delete_post_cache( $pid );
		}
		$zone  = Settings::get( 'cf_zone' );
		$token = Settings::get( 'cf_token' );
		if ( $zone && $token ) {
			$url = get_permalink( $pid );
			wp_remote_post(
				'https://api.cloudflare.com/client/v4/zones/' . rawurlencode( $zone ) . '/purge_cache',
				array(
					'headers'  => array(
						'Authorization' => 'Bearer ' . $token,
						'Content-Type'  => 'application/json',
					),
					'body'     => wp_json_encode( array( 'files' => array( $url, untrailingslashit( $url ) ) ) ),
					'timeout'  => 10,
					'blocking' => false,
				)
			);
		}
	}

	private static function page_html( $state, $order, $pid, $rating, $error ) {
		if ( 'invalid' === $state ) {
			return '<h1 class="tes-mailer-title font-header-stack color-primary-1">Review link not valid</h1>'
				. '<p>This review link is broken or expired. If you want to review a product, reply to any of our emails and we will send a fresh link.</p>';
		}

		$p     = wc_get_product( $pid );
		$name  = $p ? Products::short_name( $p->get_name() ) : '';
		$image = $p ? wp_get_attachment_image( $p->get_image_id(), 'woocommerce_thumbnail', false, array( 'class' => 'tes-mailer-product-img', 'alt' => $name ) ) : '';
		$head  = '<div class="tes-mailer-product d-flex align-items-center mb-4">' . $image . '<p class="tes-mailer-product-name font-header-stack mb-0">' . esc_html( $name ) . '</p></div>';

		if ( 'done' === $state || 'thanks' === $state ) {
			$out  = '<h1 class="tes-mailer-title font-header-stack color-primary-1">' . ( 'thanks' === $state ? 'Thank you!' : 'Already reviewed' ) . '</h1>';
			$out .= $head;
			$out .= '<p role="status">' . ( 'thanks' === $state ? 'Your review is saved. It helps other players more than you know. Keep storming!' : 'You already reviewed this product. Thank you!' ) . '</p>';
			$left = self::unreviewed_items( $order );
			if ( $left ) {
				$out .= '<h2 class="tes-mailer-subtitle font-header-stack mt-4">Review your other items</h2><ul class="tes-mailer-list">';
				foreach ( $left as $other ) {
					$out .= '<li><a class="color-tertiary-1" href="' . esc_url( self::review_url( $order, $other ) ) . '">' . esc_html( Products::short_name( get_the_title( $other ) ) ) . '</a></li>';
				}
				$out .= '</ul>';
			}
			return $out;
		}

		$default_name = trim( $order->get_billing_first_name() . ' ' . mb_substr( $order->get_billing_last_name(), 0, 1 ) );
		$review_text  = isset( $_POST['review'] ) ? sanitize_textarea_field( wp_unslash( $_POST['review'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification

		$out  = '<h1 class="tes-mailer-title font-header-stack color-primary-1">How did we do?</h1>' . $head;
		if ( $error ) {
			$out .= '<p class="tes-mailer-error color-primary-1" role="alert">' . esc_html( $error ) . '</p>';
		}
		$out .= '<form method="post" class="tes-mailer-review-form" novalidate>';
		$out .= '<fieldset class="tes-mailer-stars"><legend>Your rating</legend><div class="tes-mailer-stars-row">';
		for ( $i = 5; $i >= 1; $i-- ) {
			$out .= '<input type="radio" id="tes-star-' . $i . '" name="rating" value="' . $i . '"' . checked( $rating, $i, false ) . ' required>';
			$out .= '<label for="tes-star-' . $i . '"><span class="visually-hidden">' . $i . ' out of 5 stars</span><span aria-hidden="true">★</span></label>';
		}
		$out .= '</div></fieldset>';
		$out .= '<label for="tes-review-text" class="tes-mailer-label">Your review</label>';
		$out .= '<textarea id="tes-review-text" name="review" rows="6" maxlength="3000" required class="tes-mailer-input" placeholder="What did you like? How did it help your games?">' . esc_textarea( $review_text ) . '</textarea>';
		$out .= '<label for="tes-review-author" class="tes-mailer-label">Name shown with your review</label>';
		$out .= '<input type="text" id="tes-review-author" name="author" maxlength="60" class="tes-mailer-input" value="' . esc_attr( $default_name ) . '" autocomplete="name">';
		$out .= wp_nonce_field( 'tes_review_' . $order->get_id() . '_' . $pid, '_tes_review', false, false );
		$out .= '<button type="submit" class="btn tes-mailer-btn bg-color-primary-1 color-white font-header-stack text-uppercase mt-3">Submit Review</button>';
		$out .= '</form>';
		return $out;
	}
}
