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

	const REWARD_COMMENT = 'tes_review_reward';  // Comment meta: the buyer was offered a discount for this review.
	const REWARD_ORDER   = '_tes_review_reward'; // Order meta: the codes that this order earned.

	/** True while a preview or test email renders: its stars open a practice page that saves nothing. */
	public static $preview = false;

	/** Set when the review that was just saved earned a code. */
	private static $rewarded = false;

	/** Set when the review that was just saved raised the code. */
	private static $raised = false;

	public static function hooks() {
		add_action( 'template_redirect', array( __CLASS__, 'maybe_render' ), 5 );
		add_action( 'comment_post', array( __CLASS__, 'product_page_review' ), 10, 2 );
		add_filter( 'comment_text', array( __CLASS__, 'disclosure' ), 99, 2 );
	}

	public static function review_url( $order, $product_id, $rating = 0 ) {
		$args = array(
			'tes_review' => self::$preview ? 'preview' : $order->get_id(),
			'k'          => self::$preview ? self::preview_token() : $order->get_order_key(),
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

	/** Sort product IDs so the one with the fewest reviews comes first. The main button opens that one. */
	private static function fewest_reviews( $a, $b ) {
		$n = static fn( $id ) => ( $p = wc_get_product( $id ) ) ? (int) $p->get_review_count() : 0;
		return $n( $a ) <=> $n( $b );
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
			if ( ! $p || 'publish' !== $p->get_status() || ! comments_open( $pid ) ) {
				// Not get_reviews_allowed(): the theme opens reviews on every product, whatever the saved setting is.
				continue;
			}
			if ( ! self::has_review( $email, $pid ) ) {
				$out[] = $pid;
			}
		}
		usort( $out, array( __CLASS__, 'fewest_reviews' ) );
		return $out;
	}

	/* ------------------------------------------------------------------
	 * Thank-you code. Any honest review earns it, whatever its star rating.
	 * ------------------------------------------------------------------ */

	/** True when a review of this order still earns a code. */
	public static function offers_reward( $order ) {
		return $order && Settings::get( 'review_reward_enabled' ) && ! $order->get_meta( self::REWARD_ORDER )
			&& in_array( $order->get_status(), array( 'completed', 'processing' ), true );
	}

	/** Products from this order that were reviewed for the offer. */
	public static function reviewed_count( $order ) {
		global $wpdb;
		return ! $order->get_id() ? 0 : (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COUNT(DISTINCT c.comment_post_ID) FROM {$wpdb->comments} c INNER JOIN {$wpdb->commentmeta} m ON m.comment_id = c.comment_ID AND m.meta_key = %s AND m.meta_value = %s WHERE c.comment_type = 'review' AND c.comment_approved IN ('0','1')",
				self::REWARD_COMMENT,
				(string) $order->get_id()
			)
		);
	}

	/** The discount this order has earned so far, in percent. */
	public static function earned_percent( $order ) {
		return (int) Settings::get( 'review_reward_percent' ) + ( self::reviewed_count( $order ) >= 2 ? (int) Settings::get( 'review_reward_bonus' ) : 0 );
	}

	/** The higher discount, or 0 when this order cannot reach it (one product, bonus off, or the code was used). */
	public static function bonus_percent( $order ) {
		$bonus = (int) Settings::get( 'review_reward_bonus' );
		if ( ! $order || $bonus <= 0 || ! Settings::get( 'review_reward_enabled' ) || ! in_array( $order->get_status(), array( 'completed', 'processing' ), true ) ) {
			return 0;
		}
		if ( ! self::$preview ) {
			$done = self::reviewed_count( $order );
			$code = $order->get_meta( self::REWARD_ORDER );
			if ( $done >= 2 || $done + count( self::unreviewed_items( $order ) ) < 2 || ( is_array( $code ) && ! Coupons::active_welcome_expires( $code['code'] ?? '' ) ) ) {
				return 0;
			}
		}
		return (int) Settings::get( 'review_reward_percent' ) + $bonus;
	}

	/** Mark the review for the disclosure note, and queue the code. The queue holds one reward row per order. */
	private static function reward( $order, $comment_id ) {
		if ( ! Settings::get( 'review_reward_enabled' ) ) {
			return false;
		}
		update_comment_meta( $comment_id, self::REWARD_COMMENT, $order->get_id() );
		if ( self::reviewed_count( $order ) >= 2 && (int) Settings::get( 'review_reward_bonus' ) > 0 ) {
			// The first review's row is always ahead of this one. If its code was not sent yet, it goes out at the
			// higher discount, and this row is skipped.
			self::$raised = Queue::enqueue(
				'review_bonus',
				$order->get_billing_email(),
				array(
					'ref_id'   => $order->get_id(),
					'priority' => 2,
				)
			);
		}
		return self::offers_reward( $order ) && Queue::enqueue(
			'review_reward',
			$order->get_billing_email(),
			array(
				'ref_id'   => $order->get_id(),
				'priority' => 2,
			)
		);
	}

	/** A review from the product page. Only signed-in buyers count, so nobody can claim a code for another person. */
	public static function product_page_review( $comment_id, $approved ) {
		$c = get_comment( $comment_id );
		if ( ! $c || 'review' !== $c->comment_type || ! (int) $c->user_id || 'spam' === $approved || 'trash' === $approved ) {
			return;
		}
		$orders = wc_get_orders(
			array(
				'customer_id' => (int) $c->user_id,
				'status'      => array( 'completed', 'processing' ),
				'limit'       => 50,
			)
		);
		foreach ( $orders as $order ) {
			foreach ( $order->get_items() as $item ) {
				if ( (int) $item->get_product_id() === (int) $c->comment_post_ID && ( self::offers_reward( $order ) || 1 === self::reviewed_count( $order ) ) ) {
					self::reward( $order, $comment_id );
					return;
				}
			}
		}
	}

	/** Show the note on every review that was left for a discount. */
	public static function disclosure( $text, $comment = null ) {
		if ( $comment instanceof \WP_Comment && 'review' === $comment->comment_type && get_comment_meta( $comment->comment_ID, self::REWARD_COMMENT, true ) ) {
			$text .= '<p class="small fst-italic mb-0">Received a discount code for leaving an honest review.</p>';
		}
		return $text;
	}

	/** Only links in preview and test emails carry this, so a stranger cannot make the site email Bryant. */
	private static function preview_token() {
		return substr( wp_hash( 'tes_review_preview' ), 0, 20 );
	}

	/** The two products in previews and tests: the best-selling guide and the featured product. */
	private static function sample_ids() {
		return array_values( array_filter( array_merge( Products::best_sellers( Settings::get( 'guides_category' ), 1 ), array( (int) Settings::get( 'featured_product_id' ) ) ) ) );
	}

	/** Render a review request for a preview or test, with best-selling products and practice links. */
	public static function sample( callable $render ) {
		$order         = new \WC_Order(); // Never saved, so no real customer is in a test.
		$order->set_status( 'completed' );
		self::$preview = true;
		try {
			return $render( $order, self::sample_ids() );
		} finally {
			self::$preview = false;
		}
	}

	/** Email a sample code to a test address. The code does not work at checkout. */
	public static function send_reward_test( $to, $prefix = '[TEST] ', $raised = false ) {
		$pct  = (int) Settings::get( 'review_reward_percent' ) + ( $raised ? (int) Settings::get( 'review_reward_bonus' ) : 0 );
		$sub  = Subscribers::get_by_email( $to ) ?: (object) array( 'id' => 0, 'email' => $to, 'first_name' => 'Bryant', 'token' => str_repeat( '0', 32 ) );
		$html = Templates::review_reward( array( 'code' => 'THANKS-TEST01', 'expires' => time() + (int) Settings::get( 'review_reward_days' ) * DAY_IN_SECONDS, 'percent' => $pct ), $raised );
		return Mailer::send(
			$to,
			$prefix . Templates::personalize_text( str_replace( '{percent}', (string) $pct, Settings::get( $raised ? 'review_bonus_subject' : 'review_reward_subject' ) ), $sub ),
			Tracking::wrap( Templates::personalize( $html, $sub ), 'test', 0, 0, 'test-review-reward' ),
			array( 'one_click_url' => Subscribers::one_click_url( $sub ) )
		);
	}

	/**
	 * Results of a catch-up review request: how many people who got it wrote a review, and what their codes sold.
	 *
	 * @return array{sent:int,people:int,reviews:int,orders:int,sales:float}
	 */
	public static function catchup_results( $c ) {
		global $wpdb;
		$out    = array( 'sent' => 0, 'people' => 0, 'reviews' => 0, 'orders' => 0, 'sales' => 0.0 );
		$emails = $wpdb->get_col( $wpdb->prepare( 'SELECT LOWER(email) FROM ' . DB::table( 'queue' ) . " WHERE kind = 'campaign' AND ref_id = %d AND status = 'sent'", $c->id ) );
		if ( ! $emails || ! $c->started_at ) {
			return $out;
		}
		$got     = array_flip( $emails );
		$authors = $wpdb->get_col( $wpdb->prepare( "SELECT LOWER(comment_author_email) FROM {$wpdb->comments} WHERE comment_type = 'review' AND comment_approved IN ('0','1') AND comment_date_gmt >= %s", $c->started_at ) );
		$authors = array_filter( $authors, static fn( $e ) => isset( $got[ $e ] ) );
		$orders  = $wpdb->get_col( $wpdb->prepare( "SELECT DISTINCT i.order_id FROM {$wpdb->prefix}woocommerce_order_items i INNER JOIN {$wpdb->posts} p ON p.ID = i.order_id WHERE i.order_item_type = 'coupon' AND i.order_item_name LIKE %s AND p.post_date_gmt >= %s", 'thanks-%', $c->started_at ) );
		foreach ( $orders as $id ) {
			$o = wc_get_order( $id );
			if ( $o && $o->is_paid() && isset( $got[ strtolower( $o->get_billing_email() ) ] ) ) {
				++$out['orders'];
				$out['sales'] += (float) $o->get_total() - (float) $o->get_total_refunded();
			}
		}
		$out['sent']    = count( $emails );
		$out['reviews'] = count( $authors );
		$out['people']  = count( array_unique( $authors ) );
		return $out;
	}

	/** The results in one line, for the Mac card and the campaign page. */
	public static function catchup_summary( $c ) {
		$r = self::catchup_results( $c );
		return sprintf(
			'%d of %d people wrote a review (%s%%), %d %s in total. %d %s used a code, for %s dollars in sales.',
			$r['people'],
			$r['sent'],
			number_format( $r['sent'] ? 100 * $r['people'] / $r['sent'] : 0, 1 ),
			$r['reviews'],
			1 === $r['reviews'] ? 'review' : 'reviews',
			$r['orders'],
			1 === $r['orders'] ? 'order' : 'orders',
			number_format( $r['sales'], 2 )
		);
	}

	/** Five mornings after a catch-up request went out: one Mac card with the results. */
	public static function catchup_report() {
		global $wpdb;
		$ids  = $wpdb->get_col( $wpdb->prepare( 'SELECT id FROM ' . DB::table( 'campaigns' ) . " WHERE type = 'review_catchup' AND status = 'sent' AND started_at <= %s", gmdate( 'Y-m-d H:i:s', time() - (int) ( 4.5 * DAY_IN_SECONDS ) ) ) );
		$done = array_map( 'intval', (array) get_option( 'tes_mailer_catchup_reported', array() ) );
		foreach ( array_diff( array_map( 'intval', $ids ), $done ) as $id ) {
			$done[] = $id;
			update_option( 'tes_mailer_catchup_reported', $done, false );
			Notify::push( 'Review email results: ' . self::catchup_summary( Campaigns::get( $id ) ), Notify::edit_url( $id ) );
		}
	}

	/** Subject line of a review request. A subject about the discount is replaced when there is no discount. */
	public static function request_subject( $subject, $offer = true ) {
		if ( ( ! $offer || ! Settings::get( 'review_reward_enabled' ) ) && false !== strpos( (string) $subject, '{percent}' ) ) {
			return 'How did we do, {first_name}?';
		}
		return str_replace( '{percent}', (string) (int) Settings::get( 'review_reward_percent' ), (string) $subject );
	}

	/** The offer in one sentence, for the emails and the review page. */
	public static function offer_text( $percent = 0 ) {
		return sprintf( '%d%% off TES merch or a sideboard guide', $percent ? (int) $percent : (int) Settings::get( 'review_reward_percent' ) );
	}

	/* ------------------------------------------------------------------
	 * Catch-up email: recent buyers who never got a review request
	 * ------------------------------------------------------------------ */

	/**
	 * Unreviewed items per buyer, from paid orders in the last $days days.
	 * Leaves out orders that already have a review request (sent or waiting) or a reward.
	 *
	 * @return array<string, array{order:\WC_Order, items:array}> Keyed by email. "order" is the newest one.
	 */
	public static function catchup( $days, $email = '' ) {
		global $wpdb;
		$args = array(
			'type'         => 'shop_order',
			'limit'        => -1,
			'status'       => array( 'completed', 'processing' ),
			'date_created' => '>' . ( time() - max( 1, (int) $days ) * DAY_IN_SECONDS ),
			'orderby'      => 'date',
			'order'        => 'DESC',
		);
		if ( $email ) {
			$args['billing_email'] = $email;
		}
		$asked = array_flip( $wpdb->get_col( 'SELECT ref_id FROM ' . DB::table( 'queue' ) . " WHERE kind = 'post_purchase' AND status IN ('sent','queued','sending')" ) ); // phpcs:ignore WordPress.DB.PreparedSQL
		$out   = array();
		foreach ( wc_get_orders( $args ) as $order ) {
			$to = Subscribers::normalize( $order->get_billing_email() );
			if ( ! $to || isset( $asked[ $order->get_id() ] ) || $order->get_meta( self::REWARD_ORDER ) ) {
				continue;
			}
			foreach ( self::unreviewed_items( $order ) as $pid ) {
				if ( ! isset( $out[ $to ] ) ) {
					$out[ $to ] = array( 'order' => $order, 'items' => array() );
				}
				if ( ! isset( $out[ $to ]['items'][ $pid ] ) && count( $out[ $to ]['items'] ) < 6 ) {
					$out[ $to ]['items'][ $pid ] = array( 'order' => $order, 'product_id' => $pid );
				}
			}
		}
		foreach ( $out as $to => $who ) {
			uksort( $out[ $to ]['items'], array( __CLASS__, 'fewest_reviews' ) );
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
				AND NOT EXISTS (SELECT 1 FROM {$wpdb->commentmeta} x WHERE x.comment_id = c.comment_ID AND x.meta_key = 'tes_review_reward')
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
			AND NOT EXISTS (SELECT 1 FROM {$wpdb->commentmeta} x WHERE x.comment_id = c.comment_ID AND x.meta_key = 'tes_review_reward')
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

		if ( 'preview' === ( $_GET['tes_review'] ?? '' ) ) { // phpcs:ignore WordPress.Security.NonceVerification
			// Stars in test emails open this practice page. It never saves a review. Submitting it
			// sends the code email to the test address, so a test walks through the whole customer flow.
			$p     = wc_get_product( $pid );
			$ok    = $p && 'publish' === $p->get_status() && hash_equals( self::preview_token(), $key );
			$state = ! $ok ? 'invalid' : ( 'POST' === ( $_SERVER['REQUEST_METHOD'] ?? '' ) ? 'thanks' : 'form' );
			$second = ! empty( $_GET['s'] ); // phpcs:ignore WordPress.Security.NonceVerification -- Practice page: the second product.
			$lock   = 'tes_review_preview_sent' . ( $second ? '_2' : '' );
			if ( 'thanks' === $state && ! get_transient( $lock ) ) {
				set_transient( $lock, 1, MINUTE_IN_SECONDS );
				self::send_reward_test( (string) Settings::get( 'test_email' ), '[TEST] ', $second );
			}
			self::$raised = $second;
			$html  = self::page_html( $state, null, $pid, $rating, '' );
			Frontend::render_page( 'Review Your Order', '<p class="tes-mailer-error color-primary-1" role="note">Test page from a preview email. Nothing you submit here is saved.</p>' . $html );
			return;
		}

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
		self::$rewarded = self::reward( $order, $comment_id );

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
			$approved ? get_permalink( $pid ) . '#reviews' : admin_url( 'edit.php?post_type=product&page=product-reviews&comment_status=moderated' ),
			$approved ? '' : 'review:' . (int) $comment_id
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
			if ( 'thanks' === $state && self::$raised ) {
				$out .= '<p>Your code is going up to ' . (int) ( (int) Settings::get( 'review_reward_percent' ) + (int) Settings::get( 'review_reward_bonus' ) ) . '% off, because you reviewed two products. We will email you when it is ready, within about 10 minutes.</p>';
			} elseif ( 'thanks' === $state && ( self::$rewarded || ! $order ) ) {
				$out .= '<p>Your code (' . esc_html( self::offer_text() ) . ') is on the way to the email address on your order. It arrives within about 10 minutes.</p>';
			}
			$left  = $order ? self::unreviewed_items( $order ) : array();
			$bonus = $order ? self::bonus_percent( $order ) : 0;
			if ( ! $order && 'thanks' === $state && ! self::$raised && (int) Settings::get( 'review_reward_bonus' ) > 0 ) {
				$left  = array_values( array_diff( self::sample_ids(), array( (int) $pid ) ) ); // Practice page.
				$bonus = (int) Settings::get( 'review_reward_percent' ) + (int) Settings::get( 'review_reward_bonus' );
			}
			if ( $left ) {
				$out .= '<h2 class="tes-mailer-subtitle font-header-stack mt-4">' . ( $bonus ? 'Review one more, get ' . (int) $bonus . '% off' : 'Review your other items' ) . '</h2>' . ( $bonus ? '<p>Review a second product from this order, and your code goes up to ' . (int) $bonus . '% off.</p>' : '' ) . '<ul class="tes-mailer-list">';
				foreach ( $left as $other ) {
					$out .= '<li><a class="color-tertiary-1" href="' . esc_url( $order ? self::review_url( $order, $other ) : add_query_arg( array( 'tes_review' => 'preview', 'k' => self::preview_token(), 'p' => $other, 's' => 1 ), home_url( '/' ) ) ) . '">' . esc_html( Products::short_name( get_the_title( $other ) ) ) . '</a></li>';
				}
				$out .= '</ul>';
			}
			return $out;
		}

		$default_name = $order ? trim( $order->get_billing_first_name() . ' ' . mb_substr( $order->get_billing_last_name(), 0, 1 ) ) : '';
		$review_text  = isset( $_POST['review'] ) ? sanitize_textarea_field( wp_unslash( $_POST['review'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification

		$out  = '<h1 class="tes-mailer-title font-header-stack color-primary-1">How did we do?</h1>' . $head;
		if ( $error ) {
			$out .= '<p class="tes-mailer-error color-primary-1" role="alert">' . esc_html( $error ) . '</p>';
		}
		if ( ! $order || self::offers_reward( $order ) ) {
			$out .= '<p>Leave an honest review, good or bad, and we will email you a code for ' . esc_html( self::offer_text() ) . '. Your review will show a short note that you received a discount.</p>';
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
		$out .= wp_nonce_field( 'tes_review_' . ( $order ? $order->get_id() : 0 ) . '_' . $pid, '_tes_review', false, false );
		$out .= '<button type="submit" class="btn tes-mailer-btn bg-color-primary-1 color-white font-header-stack text-uppercase mt-3">Submit Review</button>';
		$out .= '</form>';
		return $out;
	}
}
