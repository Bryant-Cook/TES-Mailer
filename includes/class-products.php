<?php
/**
 * WooCommerce product helpers for email: sideboard guides, best sellers, product cards.
 */

namespace TES_Mailer;

defined( 'ABSPATH' ) || exit;

class Products {

	private static $guides = null;

	/** All published sideboard guides with a matching key. */
	public static function guides() {
		if ( null !== self::$guides ) {
			return self::$guides;
		}
		self::$guides = array();
		if ( ! function_exists( 'wc_get_products' ) ) {
			return self::$guides;
		}
		$products = wc_get_products(
			array(
				'status'   => 'publish',
				'limit'    => -1,
				'category' => array( Settings::get( 'guides_category' ) ),
			)
		);
		foreach ( $products as $p ) {
			$deck  = self::short_name( $p->get_name() );            // "Ruby Storm (Boros) — Modern"
			$paren = preg_match( '/\(([^)]+)\)/', $deck, $m ) ? strtolower( $m[1] ) : '';
			$core  = strtolower( trim( preg_replace( '/\([^)]*\)|\s+[—–-]\s+.*$/u', '', $deck ) ) );
			self::$guides[] = array(
				'id'    => $p->get_id(),
				'core'  => preg_replace( '/\s+/', ' ', $core ),
				'paren' => $paren,
				'sales' => (int) $p->get_total_sales(),
			);
		}
		return self::$guides;
	}

	/** "Cycle Storm | Sideboard Guide" -> "Cycle Storm". */
	public static function short_name( $name ) {
		return trim( preg_replace( '/\s*\|\s*Sideboard Guide\s*$/i', '', html_entity_decode( $name, ENT_QUOTES, 'UTF-8' ) ) );
	}

	/** "Ruby Storm (Temur) — Modern | Sideboard Guide" -> "Ruby Storm (Temur)". */
	public static function deck_name( $name ) {
		return trim( preg_replace( '/\s+[—–-]\s+\S.*$/u', '', self::short_name( $name ) ) );
	}

	/** Best sideboard guide for a deck name or video title, or 0. */
	public static function match_guide( $text ) {
		$hay  = ' ' . strtolower( preg_replace( '/[^a-z0-9 ]+/i', ' ', $text ) ) . ' ';
		$hay  = preg_replace( '/\s+/', ' ', $hay );
		$best = 0;
		$top  = 0;
		foreach ( self::guides() as $g ) {
			if ( ! $g['core'] || false === strpos( $hay, ' ' . $g['core'] . ' ' ) ) {
				continue;
			}
			$score = strlen( $g['core'] ) * 1000 + $g['sales'];
			if ( $g['paren'] && false !== strpos( $hay, ' ' . $g['paren'] . ' ' ) ) {
				$score += 1000000;
			}
			if ( $score > $top ) {
				$top  = $score;
				$best = $g['id'];
			}
		}
		return $best;
	}

	/**
	 * Best sellers in a category over the last N days (falls back to all-time sales).
	 *
	 * @return int[] Product IDs.
	 */
	public static function best_sellers( $category, $limit = 3, $days = 90, $exclude = array() ) {
		global $wpdb;
		$term = get_term_by( 'slug', $category, 'product_cat' );
		if ( ! $term ) {
			return array();
		}
		$lookup = $wpdb->prefix . 'wc_order_product_lookup';
		$ids    = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT l.product_id FROM {$lookup} l
				INNER JOIN {$wpdb->term_relationships} tr ON tr.object_id = l.product_id
				INNER JOIN {$wpdb->term_taxonomy} tt ON tt.term_taxonomy_id = tr.term_taxonomy_id AND tt.term_id = %d
				INNER JOIN {$wpdb->posts} p ON p.ID = l.product_id AND p.post_status = 'publish'
				WHERE l.date_created >= %s
				GROUP BY l.product_id ORDER BY SUM(l.product_qty) DESC LIMIT %d",
				$term->term_id,
				gmdate( 'Y-m-d H:i:s', time() - $days * DAY_IN_SECONDS ),
				$limit + count( $exclude ) + 3
			)
		);
		if ( count( $ids ) < $limit ) {
			$ids = array_merge(
				$ids,
				wc_get_products(
					array(
						'status'   => 'publish',
						'limit'    => $limit + count( $exclude ) + 3,
						'category' => array( $category ),
						'orderby'  => 'meta_value_num',
						'meta_key' => 'total_sales', // phpcs:ignore WordPress.DB.SlowDBQuery
						'order'    => 'DESC',
						'return'   => 'ids',
					)
				)
			);
		}
		$ids = array_values( array_diff( array_unique( array_map( 'intval', $ids ) ), array_map( 'intval', $exclude ) ) );
		return array_slice( $ids, 0, $limit );
	}

	/** Everything a template needs to show one product. */
	public static function card( $id, $img_width = 560, $square = false ) {
		$p = function_exists( 'wc_get_product' ) ? wc_get_product( $id ) : null;
		if ( ! $p || 'publish' !== $p->get_status() ) {
			return null;
		}
		$img  = wp_get_attachment_image_url( $p->get_image_id(), 'full' );
		$text = $p->get_short_description() ? $p->get_short_description() : $p->get_description();
		$text = preg_replace( '/\[[^\]]*\]/', '', strip_shortcodes( $text ) ); // Drop [youtube] and other shortcodes.
		return array(
			'id'    => $p->get_id(),
			'name'  => html_entity_decode( $p->get_name(), ENT_QUOTES, 'UTF-8' ),
			'short' => self::short_name( $p->get_name() ),
			// Deck name only: "Ruby Storm (Boros) — Modern" -> "Ruby Storm (Boros)", so grid names fit one line.
			'deck'  => trim( preg_replace( '/\s+[—–-]\s+\S.*$/u', '', self::short_name( $p->get_name() ) ) ),
			'url'   => $p->get_permalink(),
			'image' => $img ? Thumbs::email_image( $img, $img_width, $square ) : '',
			'price' => html_entity_decode( wp_strip_all_tags( wc_price( (float) $p->get_price() ) ), ENT_QUOTES, 'UTF-8' ),
			'desc'  => YouTube::trim_sentences( trim( preg_replace( '/\s+/', ' ', wp_strip_all_tags( $text ) ) ), 220 ),
			'guide' => has_term( Settings::get( 'guides_category' ), 'product_cat', $p->get_id() ),
		);
	}

	/** Guide product IDs a customer already bought (by billing email). */
	public static function owned_by( $email ) {
		$ids    = array();
		$orders = wc_get_orders(
			array(
				'billing_email' => $email,
				'status'        => array( 'completed', 'processing' ),
				'limit'         => 50,
			)
		);
		foreach ( $orders as $o ) {
			foreach ( $o->get_items() as $item ) {
				$ids[] = (int) $item->get_product_id();
			}
		}
		return array_unique( $ids );
	}

	/**
	 * Unique past buyers of a specific product (from completed/processing orders).
	 *
	 * @param int $product_id WooCommerce Product ID.
	 * @return array<string, array{email:string, first_name:string, last_name:string, user_id:int}>
	 */
	public static function buyers_of( $product_id ) {
		global $wpdb;
		$product_id = (int) $product_id;
		if ( $product_id <= 0 || ! function_exists( 'wc_get_order' ) ) {
			return array();
		}
		$lookup    = $wpdb->prefix . 'wc_order_product_lookup';
		$order_ids = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT DISTINCT order_id FROM {$lookup} WHERE product_id = %d ORDER BY order_id DESC",
				$product_id
			)
		);
		$buyers = array();
		foreach ( $order_ids as $oid ) {
			$order = wc_get_order( (int) $oid );
			if ( ! $order || ! in_array( $order->get_status(), array( 'completed', 'processing' ), true ) ) {
				continue;
			}
			$email = Subscribers::normalize( $order->get_billing_email() );
			if ( ! $email || isset( $buyers[ $email ] ) ) {
				continue;
			}
			$buyers[ $email ] = array(
				'email'      => $email,
				'first_name' => (string) $order->get_billing_first_name(),
				'last_name'  => (string) $order->get_billing_last_name(),
				'user_id'    => (int) $order->get_customer_id(),
			);
		}
		return $buyers;
	}

	/** True when an email has bought a specific product since a UTC datetime string. */
	public static function bought_since( $email, $product_id, $utc_since ) {
		if ( ! $email || ! $product_id || ! $utc_since || ! function_exists( 'wc_get_orders' ) ) {
			return false;
		}
		$orders = wc_get_orders(
			array(
				'billing_email' => $email,
				'date_created'  => '>=' . strtotime( $utc_since . ' UTC' ),
				'status'        => array( 'completed', 'processing', 'on-hold' ),
				'limit'         => 10,
			)
		);
		foreach ( $orders as $o ) {
			foreach ( $o->get_items() as $item ) {
				if ( (int) $item->get_product_id() === (int) $product_id ) {
					return true;
				}
			}
		}
		return false;
	}

	/**
	 * Normalized version rows for a Sideboard Guide product (newest first).
	 *
	 * @param int $product_id WooCommerce Product ID.
	 * @return array<int, array{version_name:string, date_updated:string, pdf_url:string}>
	 */
	public static function guide_versions( $product_id ) {
		$product_id = (int) $product_id;
		if ( $product_id <= 0 ) {
			return array();
		}
		if ( function_exists( 'tes_get_sideboard_guide_versions' ) ) {
			return tes_get_sideboard_guide_versions( $product_id );
		}
		$count = (int) get_post_meta( $product_id, 'sideboard_guide_versions', true );
		$out   = array();
		for ( $i = 0; $i < $count; $i++ ) {
			$vn = trim( (string) get_post_meta( $product_id, "sideboard_guide_versions_{$i}_version_name", true ) );
			if ( '' !== $vn ) {
				$out[] = array(
					'version_name' => $vn,
					'date_updated' => trim( (string) get_post_meta( $product_id, "sideboard_guide_versions_{$i}_date_updated", true ) ),
					'pdf_url'      => '',
				);
			}
		}
		return $out;
	}
}
