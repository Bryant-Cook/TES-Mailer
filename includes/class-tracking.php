<?php
/**
 * Email tracking: UTM tags, click tracking, open pixel, and order attribution.
 *
 * - UTM tags go on every link to theepicstorm.com, so Google Analytics (Site Kit)
 *   credits email traffic.
 * - Each link in a real send goes through /wp-json/tes-mailer/v1/c, which logs
 *   the click and redirects. The link data is HMAC-signed (a keyed checksum),
 *   so the endpoint cannot be used to redirect to other sites.
 * - A 1x1 image logs opens. Apple Mail preloads images, so opens read high.
 * - Company link scanners "click" every link within seconds of delivery. Clicks on three
 *   different links within 5 seconds are a scanner burst: they become type "botclick",
 *   which the stats and the sunset rule ignore (see flag_bursts()).
 * - A click sets a 30-day cookie. An order placed with that cookie is credited
 *   to the email in the order meta "_tes_mailer_attr".
 *
 * Test sends (no subscriber ID) get UTM tags only and are not counted.
 */

namespace TES_Mailer;

defined( 'ABSPATH' ) || exit;

class Tracking {

	const COOKIE = 'tes_mailer_attr';

	public static function hooks() {
		add_action( 'rest_api_init', array( __CLASS__, 'routes' ) );
		add_action( 'woocommerce_checkout_order_processed', array( __CLASS__, 'attribute_order' ), 5, 3 );
	}

	public static function routes() {
		foreach ( array( 'c' => 'click', 'o' => 'open' ) as $path => $cb ) {
			register_rest_route(
				'tes-mailer/v1',
				'/' . $path,
				array(
					'methods'             => 'GET',
					'callback'            => array( __CLASS__, $cb ),
					'permission_callback' => '__return_true',
				)
			);
		}
	}

	/* ------------------------------------------------------------------
	 * Link rewriting
	 * ------------------------------------------------------------------ */

	private static function b64( $s ) {
		return rtrim( strtr( base64_encode( $s ), '+/', '-_' ), '=' );
	}

	private static function unb64( $s ) {
		return base64_decode( strtr( $s, '-_', '+/' ) . str_repeat( '=', ( 4 - strlen( $s ) % 4 ) % 4 ) );
	}

	private static function sign( $data ) {
		return substr( hash_hmac( 'sha256', $data, wp_salt( 'auth' ) . 'tes-mailer' ), 0, 20 );
	}

	/** Add UTM tags to links that point at this site. */
	public static function utm( $url, $campaign ) {
		$host = wp_parse_url( $url, PHP_URL_HOST );
		$home = wp_parse_url( home_url(), PHP_URL_HOST );
		if ( ! $host || preg_replace( '/^www\./', '', $host ) !== preg_replace( '/^www\./', '', $home ) ) {
			return $url;
		}
		if ( false !== strpos( $url, 'utm_source=' ) ) {
			return $url;
		}
		return add_query_arg(
			array(
				'utm_source'   => 'tes-mailer',
				'utm_medium'   => 'email',
				'utm_campaign' => rawurlencode( $campaign ),
			),
			$url
		);
	}

	/**
	 * Rewrite every link in a finished email and add the open pixel.
	 *
	 * @param string $html     Personalized HTML.
	 * @param string $kind     campaign, welcome, abandoned, post_purchase.
	 * @param int    $ref      Campaign ID, cart ID, or order ID.
	 * @param int    $sub_id   Subscriber ID. 0 = test send: UTM only, no tracking.
	 * @param string $campaign utm_campaign value.
	 */
	public static function wrap( $html, $kind, $ref, $sub_id, $campaign ) {
		$html = preg_replace_callback(
			'/href="([^"]+)"/',
			static function ( $m ) use ( $kind, $ref, $sub_id, $campaign ) {
				$url = html_entity_decode( $m[1], ENT_QUOTES, 'UTF-8' );
				// Leave mailto, preferences, and unsubscribe links alone.
				if ( ! preg_match( '#^https?://#i', $url ) || Subscribers::is_prefs_url( $url ) || false !== strpos( $url, '/tes-mailer/v1/' ) ) {
					return $m[0];
				}
				$url = self::utm( $url, $campaign );
				if ( ! $sub_id ) {
					return 'href="' . esc_url( $url ) . '"';
				}
				$d = self::b64( wp_json_encode( array( $kind, (int) $ref, (int) $sub_id, $url ) ) );
				return 'href="' . esc_url( add_query_arg( array( 'd' => $d, 'h' => self::sign( $d ) ), rest_url( 'tes-mailer/v1/c' ) ) ) . '"';
			},
			$html
		);
		if ( $sub_id ) {
			$d     = self::b64( wp_json_encode( array( $kind, (int) $ref, (int) $sub_id ) ) );
			$pixel = '<img src="' . esc_url( add_query_arg( array( 'd' => $d, 'h' => self::sign( $d ) ), rest_url( 'tes-mailer/v1/o' ) ) ) . '" width="1" height="1" alt="" style="display:block;width:1px;height:1px;border:0;">';
			$html  = str_replace( '</body>', $pixel . '</body>', $html );
		}
		return $html;
	}

	/* ------------------------------------------------------------------
	 * Endpoints
	 * ------------------------------------------------------------------ */

	private static function decode( \WP_REST_Request $req ) {
		$d = (string) $req['d'];
		$h = (string) $req['h'];
		if ( '' === $d || ! hash_equals( self::sign( $d ), $h ) ) {
			return null;
		}
		$data = json_decode( (string) self::unb64( $d ), true );
		return is_array( $data ) ? $data : null;
	}

	private static function is_bot() {
		$ua = (string) ( $_SERVER['HTTP_USER_AGENT'] ?? '' ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput
		return '' === $ua || (bool) preg_match( '/bot|crawl|spider|slurp|scanner|barracuda|proofpoint|mimecast|python|curl|wget|headless/i', $ua );
	}

	private static function log( $type, $kind, $ref, $sub_id, $url = '' ) {
		global $wpdb;
		$wpdb->insert(
			DB::table( 'events' ),
			array(
				'type'          => $type,
				'kind'          => substr( (string) $kind, 0, 30 ),
				'ref_id'        => (int) $ref,
				'subscriber_id' => (int) $sub_id,
				'url'           => substr( (string) $url, 0, 500 ),
				'created_at'    => DB::now(),
			)
		);
		// No mark_active() here: a scanner burst is only clear after its second click.
		// Daily::maybe_run() copies real opens and clicks into last_active_at (Subscribers::sync_activity()).
	}

	/**
	 * Mark scanner bursts. A person does not click three different links in the same email within
	 * 5 seconds (they must return to the email each time). A scanner opens them all at once.
	 * Every scanner burst seen so far hit 5 or more links. Two quick clicks can be a person.
	 * Every click from that subscriber on that email from 5 seconds before each burst click
	 * to 2 minutes after it becomes "botclick". A scanner that comes back later starts a new burst.
	 *
	 * @param string   $since  UTC datetime. Only clicks after it are checked.
	 * @param int|null $sub_id Limit to one subscriber (the live check after each click).
	 * @return int Clicks marked.
	 */
	public static function flag_bursts( $since, $sub_id = null ) {
		global $wpdb;
		$e     = DB::table( 'events' );
		$extra = null !== $sub_id ? $wpdb->prepare( ' AND a.subscriber_id = %d', $sub_id ) : '';
		$hits  = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT a.subscriber_id, a.kind, a.ref_id, a.created_at start
				FROM {$e} a
				INNER JOIN {$e} b ON b.subscriber_id = a.subscriber_id AND b.kind = a.kind AND b.ref_id = a.ref_id
					AND b.type IN ('click','botclick') AND b.id <> a.id AND b.url <> a.url
					AND ABS(TIMESTAMPDIFF(SECOND, a.created_at, b.created_at)) <= 5
				WHERE a.type IN ('click','botclick') AND a.subscriber_id > 0 AND a.created_at >= %s{$extra}
				GROUP BY a.id
				HAVING COUNT(DISTINCT b.url) >= 2", // phpcs:ignore WordPress.DB.PreparedSQL
				$since
			)
		);
		$n = 0;
		foreach ( $hits as $h ) {
			$n += (int) $wpdb->query(
				$wpdb->prepare(
					"UPDATE {$e} SET type = 'botclick' WHERE type = 'click' AND subscriber_id = %d AND kind = %s AND ref_id = %d
					AND created_at BETWEEN %s - INTERVAL 5 SECOND AND %s + INTERVAL 120 SECOND", // phpcs:ignore WordPress.DB.PreparedSQL
					$h->subscriber_id,
					$h->kind,
					$h->ref_id,
					$h->start,
					$h->start
				)
			);
		}
		return $n;
	}

	public static function click( \WP_REST_Request $req ) {
		$data = self::decode( $req );
		$url  = $data[3] ?? '';
		if ( ! $data || ! preg_match( '#^https?://#i', $url ) ) {
			$res = new \WP_REST_Response( null, 302 );
			$res->header( 'Location', home_url( '/' ) );
			return $res;
		}
		if ( ! self::is_bot() ) {
			self::log( 'click', $data[0], $data[1], $data[2], $url );
			if ( (int) $data[2] > 0 ) {
				self::flag_bursts( gmdate( 'Y-m-d H:i:s', time() - 180 ), (int) $data[2] );
			}
			$value = $data[0] . ':' . (int) $data[1];
			setcookie( self::COOKIE, $value, array( 'expires' => time() + 30 * DAY_IN_SECONDS, 'path' => '/', 'secure' => is_ssl(), 'httponly' => true, 'samesite' => 'Lax' ) );
		}
		$res = new \WP_REST_Response( null, 302 );
		$res->header( 'Location', $url );
		$res->header( 'Cache-Control', 'no-store' );
		return $res;
	}

	public static function open( \WP_REST_Request $req ) {
		$data = self::decode( $req );
		if ( $data ) {
			self::log( 'open', $data[0], $data[1], $data[2] );
		}
		nocache_headers();
		header( 'Content-Type: image/gif' );
		echo base64_decode( 'R0lGODlhAQABAIAAAAAAAP///yH5BAEAAAAALAAAAAABAAEAAAIBRAA7' ); // phpcs:ignore WordPress.Security.EscapeOutput
		exit;
	}

	/** Credit an order to the last email clicked in the past 30 days. */
	public static function attribute_order( $order_id, $posted = array(), $order = null ) {
		$value = sanitize_text_field( wp_unslash( $_COOKIE[ self::COOKIE ] ?? '' ) );
		if ( ! preg_match( '/^[a-z_]+:\d+$/', $value ) ) {
			return;
		}
		$order = $order ? $order : wc_get_order( $order_id );
		if ( $order ) {
			$order->update_meta_data( '_tes_mailer_attr', $value );
			$order->save();
		}
	}

	/* ------------------------------------------------------------------
	 * Reports
	 * ------------------------------------------------------------------ */

	/**
	 * Stats for one campaign (kind "campaign", ref = campaign ID), or for a
	 * whole automation (kind only) over the last N days.
	 */
	public static function stats( $kind, $ref = null, $days = 30 ) {
		global $wpdb;
		$e     = DB::table( 'events' );
		$q     = DB::table( 'queue' );
		$where = $wpdb->prepare( 'kind = %s', $kind );
		$qwhere = $wpdb->prepare( "kind = %s AND status = 'sent'", $kind );
		if ( null !== $ref ) {
			$where  .= $wpdb->prepare( ' AND ref_id = %d', $ref );
			$qwhere .= $wpdb->prepare( ' AND ref_id = %d', $ref );
		} else {
			$since   = gmdate( 'Y-m-d H:i:s', time() - $days * DAY_IN_SECONDS );
			$where  .= $wpdb->prepare( ' AND created_at >= %s', $since );
			$qwhere .= $wpdb->prepare( ' AND sent_at >= %s', $since );
		}
		$sent   = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$q} WHERE {$qwhere}" ); // phpcs:ignore WordPress.DB.PreparedSQL
		$opens  = (int) $wpdb->get_var( "SELECT COUNT(DISTINCT subscriber_id, ref_id) FROM {$e} WHERE {$where} AND type = 'open'" ); // phpcs:ignore WordPress.DB.PreparedSQL
		$clicks = (int) $wpdb->get_var( "SELECT COUNT(DISTINCT subscriber_id, ref_id) FROM {$e} WHERE {$where} AND type = 'click'" ); // phpcs:ignore WordPress.DB.PreparedSQL
		$links  = $wpdb->get_results( "SELECT url, COUNT(DISTINCT subscriber_id) n FROM {$e} WHERE {$where} AND type = 'click' GROUP BY url ORDER BY n DESC LIMIT 5" ); // phpcs:ignore WordPress.DB.PreparedSQL

		$orders  = 0;
		$revenue = 0.0;
		if ( function_exists( 'wc_get_orders' ) ) {
			$args = array(
				'limit'    => -1,
				'status'   => array( 'completed', 'processing' ),
				'meta_key' => '_tes_mailer_attr', // phpcs:ignore WordPress.DB.SlowDBQuery
			);
			if ( null !== $ref ) {
				$args['meta_value'] = $kind . ':' . (int) $ref; // phpcs:ignore WordPress.DB.SlowDBQuery
			} else {
				$args['meta_compare'] = 'LIKE';
				$args['meta_value']   = $kind . ':'; // phpcs:ignore WordPress.DB.SlowDBQuery
				$args['date_created'] = '>=' . ( time() - $days * DAY_IN_SECONDS );
			}
			foreach ( wc_get_orders( $args ) as $o ) {
				++$orders;
				$revenue += (float) $o->get_total();
			}
		}
		return compact( 'sent', 'opens', 'clicks', 'links', 'orders', 'revenue' );
	}

	public static function pct( $n, $of ) {
		return $of ? round( 100 * $n / $of, 1 ) . '%' : '-';
	}
}
