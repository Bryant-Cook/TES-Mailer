<?php
/**
 * Recording Queue: decks waiting to be played on the YouTube channel.
 *
 * - Bryant manages it in WP Admin > TES Mailer > Recording Queue.
 * - A paid "YouTube Donation Decks" order adds a "details pending" row.
 * - The public page (shortcode [tes_recording_queue]) and the twice-a-month
 *   "Coming Up on the Channel" email both read it live.
 *
 * Status values, in queue order: up_next, queued, recorded, published.
 */

namespace TES_Mailer;

defined( 'ABSPATH' ) || exit;

class Recording {

	const STATUSES = array(
		'up_next'   => 'Up next',
		'queued'    => 'Queued',
		'recorded'  => 'Recorded (coming soon)',
		'published' => 'Published',
	);

	const FORMATS = array( 'Legacy', 'Vintage', 'Pauper', 'Modern', 'Premodern', 'Pioneer', 'Standard', 'Commander', 'cEDH', 'Oathbreaker', 'Old School', 'Canadian Highlander', 'Duel Commander' );

	public static function hooks() {
		add_action( 'rest_api_init', array( __CLASS__, 'routes' ) );
		add_shortcode( 'tes_recording_queue', array( __CLASS__, 'shortcode' ) );
		add_action( 'woocommerce_order_status_processing', array( __CLASS__, 'donation_order' ) );
		add_action( 'woocommerce_order_status_completed', array( __CLASS__, 'donation_order' ) );
	}

	/* ------------------------------------------------------------------
	 * Storage
	 * ------------------------------------------------------------------ */

	private static function t() {
		return DB::table( 'recording' );
	}

	public static function get( $id ) {
		global $wpdb;
		return $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . self::t() . ' WHERE id = %d', $id ) );
	}

	/** Rows in queue order: up next, queued, recorded, then published (newest first). */
	public static function rows( $statuses = null, $limit = 0 ) {
		global $wpdb;
		$statuses = $statuses ? (array) $statuses : array_keys( self::STATUSES );
		$statuses = array_values( array_intersect( $statuses, array_keys( self::STATUSES ) ) );
		if ( ! $statuses ) {
			return array();
		}
		$in  = implode( ',', array_map( static fn( $s ) => "'" . esc_sql( $s ) . "'", $statuses ) );
		$sql = 'SELECT * FROM ' . self::t() . " WHERE status IN ({$in}) ORDER BY FIELD(status,'up_next','queued','recorded','published'), CASE WHEN status = 'published' THEN -UNIX_TIMESTAMP(COALESCE(published_at, updated_at)) ELSE position END, id";
		if ( $limit ) {
			$sql .= ' LIMIT ' . (int) $limit;
		}
		return $wpdb->get_results( $sql ); // phpcs:ignore WordPress.DB.PreparedSQL -- statuses are whitelisted and escaped above.
	}

	private static function clean( array $in ) {
		$out = array();
		$map = array(
			'format'       => 'text',
			'deck'         => 'text',
			'credit'       => 'text',
			'credit_url'   => 'url',
			'donor'        => 'text',
			'decklist_url' => 'url',
			'video_url'    => 'url',
			'notes'        => 'textarea',
		);
		foreach ( $map as $k => $type ) {
			if ( array_key_exists( $k, $in ) ) {
				$v         = (string) $in[ $k ];
				$out[ $k ] = 'url' === $type ? esc_url_raw( trim( $v ) ) : ( 'textarea' === $type ? sanitize_textarea_field( $v ) : sanitize_text_field( $v ) );
			}
		}
		foreach ( array( 'is_donation', 'show_donor' ) as $k ) {
			if ( array_key_exists( $k, $in ) ) {
				$out[ $k ] = empty( $in[ $k ] ) ? 0 : 1;
			}
		}
		if ( isset( $in['status'] ) && isset( self::STATUSES[ $in['status'] ] ) ) {
			$out['status'] = $in['status'];
		}
		if ( isset( $in['order_id'] ) ) {
			$out['order_id'] = absint( $in['order_id'] );
		}
		return $out;
	}

	public static function insert( array $in ) {
		global $wpdb;
		$row = array_merge(
			array(
				'status'     => 'queued',
				'show_donor' => 1,
			),
			self::clean( $in )
		);
		$row['position']   = (int) $wpdb->get_var( 'SELECT COALESCE(MAX(position), 0) + 1 FROM ' . self::t() );
		$row['created_at'] = DB::now();
		$row['updated_at'] = DB::now();
		if ( 'published' === $row['status'] ) {
			$row['published_at'] = DB::now();
		}
		$wpdb->insert( self::t(), $row );
		return (int) $wpdb->insert_id;
	}

	public static function update( $id, array $in ) {
		global $wpdb;
		$row = self::clean( $in );
		$old = self::get( $id );
		if ( isset( $row['status'] ) && 'published' === $row['status'] && $old && 'published' !== $old->status ) {
			$row['published_at'] = DB::now();
		}
		$row['updated_at'] = DB::now();
		return $wpdb->update( self::t(), $row, array( 'id' => (int) $id ) );
	}

	public static function delete( $id ) {
		global $wpdb;
		return $wpdb->delete( self::t(), array( 'id' => (int) $id ) );
	}

	/** Swap a row with its neighbour above (-1) or below (+1) in the same status group. */
	public static function move( $id, $dir ) {
		global $wpdb;
		$row = self::get( $id );
		if ( ! $row ) {
			return;
		}
		$cmp   = $dir < 0 ? '<' : '>';
		$order = $dir < 0 ? 'DESC' : 'ASC';
		$other = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . self::t() . " WHERE status = %s AND position {$cmp} %d ORDER BY position {$order} LIMIT 1", $row->status, $row->position ) ); // phpcs:ignore WordPress.DB.PreparedSQL
		if ( $other ) {
			$wpdb->update( self::t(), array( 'position' => $other->position ), array( 'id' => $row->id ) );
			$wpdb->update( self::t(), array( 'position' => $row->position ), array( 'id' => $other->id ) );
		}
	}

	/** Save a new order: positions follow the order of the IDs given (one status group). */
	public static function reorder( array $ids ) {
		global $wpdb;
		$ids = array_values( array_unique( array_filter( array_map( 'intval', $ids ) ) ) );
		if ( ! $ids ) {
			return;
		}
		// Keep the group's existing position range, so other groups are untouched.
		$in        = implode( ',', $ids );
		$positions = $wpdb->get_col( 'SELECT position FROM ' . self::t() . " WHERE id IN ({$in}) ORDER BY position ASC" ); // phpcs:ignore WordPress.DB.PreparedSQL -- IDs cast to int.
		foreach ( $ids as $i => $id ) {
			$wpdb->update( self::t(), array( 'position' => (int) ( $positions[ $i ] ?? $i ) ), array( 'id' => $id ) );
		}
	}

	/* ------------------------------------------------------------------
	 * Paste box: turn lines like Bryant's notes into rows
	 * ------------------------------------------------------------------ */

	/**
	 * Read lines such as:
	 *   Legacy Show & Song from Velgrim      -> donation, donor Velgrim
	 *   Legacy Anthropological Mission by Killabee -> credit Killabee
	 *   https://moxfield.com/decks/...       -> decklist for the line above
	 *
	 * @return array[] Parsed rows (not saved).
	 */
	public static function parse( $text ) {
		$rows    = array();
		$formats = implode( '|', array_map( 'preg_quote', self::FORMATS ) );
		foreach ( preg_split( '/\R/', (string) $text ) as $line ) {
			$line = trim( preg_replace( '/^[\s\-\*•○◯◦·]+/u', '', $line ) );
			if ( '' === $line ) {
				continue;
			}
			$url = '';
			if ( preg_match( '#https?://\S+#i', $line, $m ) ) {
				$url  = rtrim( $m[0], '.,)' );
				$line = trim( str_replace( $m[0], '', $line ) );
			}
			if ( '' === $line && $url ) {
				// A link on its own line belongs to the deck above.
				if ( $rows ) {
					$rows[ count( $rows ) - 1 ]['decklist_url'] = $url;
				}
				continue;
			}
			$row = array(
				'format'       => '',
				'deck'         => $line,
				'credit'       => '',
				'donor'        => '',
				'is_donation'  => 0,
				'decklist_url' => $url,
			);
			if ( preg_match( '/^(' . $formats . ')\b\s*(.*)$/i', $row['deck'], $m ) ) {
				foreach ( self::FORMATS as $f ) {
					if ( 0 === strcasecmp( $f, $m[1] ) ) {
						$row['format'] = $f;
					}
				}
				$row['deck'] = trim( $m[2] );
			}
			if ( preg_match( '/^(.*?)\s+from\s+(.+)$/i', $row['deck'], $m ) ) {
				$row['deck']        = trim( $m[1] );
				$row['donor']       = trim( $m[2] );
				$row['is_donation'] = 1;
			} elseif ( preg_match( '/^(.*?)\s+(?:by|bu)\s+(.+)$/i', $row['deck'], $m ) ) {
				$row['deck']   = trim( $m[1] );
				$row['credit'] = trim( $m[2] );
			}
			$rows[] = $row;
		}
		return $rows;
	}

	/* ------------------------------------------------------------------
	 * Donation orders
	 * ------------------------------------------------------------------ */

	public static function donation_order( $order_id ) {
		global $wpdb;
		$order = wc_get_order( $order_id );
		$pid   = (int) Settings::get( 'recording_product_id' );
		if ( ! $order || ! $pid ) {
			return;
		}
		foreach ( $order->get_items() as $item ) {
			if ( (int) $item->get_product_id() !== $pid ) {
				continue;
			}
			if ( $wpdb->get_var( $wpdb->prepare( 'SELECT id FROM ' . self::t() . ' WHERE order_id = %d', $order->get_id() ) ) ) {
				return; // Already added.
			}
			$donor = trim( $order->get_billing_first_name() . ' ' . mb_substr( $order->get_billing_last_name(), 0, 1 ) );
			$tier  = wp_strip_all_tags( (string) $item->get_meta( 'options', true ) );
			self::insert(
				array(
					'status'      => 'queued',
					'deck'        => 'Details pending',
					'is_donation' => 1,
					'donor'       => $donor,
					'notes'       => sprintf( 'Order #%s%s. Ask the donor for the format, deck name, and decklist.', $order->get_order_number(), $tier ? ' · ' . $tier : '' ),
					'order_id'    => $order->get_id(),
				)
			);
			Notify::push( sprintf( 'New donation deck from %s. It is in the Recording Queue with details pending.', $donor ), admin_url( 'admin.php?page=tes-mailer-recording' ) );
			return;
		}
	}

	/* ------------------------------------------------------------------
	 * Public data (page + email)
	 * ------------------------------------------------------------------ */

	public static function video_id( $url ) {
		return preg_match( '~(?:youtu\.be/|v=|/shorts/|/live/)([A-Za-z0-9_-]{11})~', (string) $url, $m ) ? $m[1] : '';
	}

	/** What the public may see about one row. */
	public static function public_row( $r ) {
		$vid = self::video_id( $r->video_url );
		return array(
			'status'    => $r->status,
			'format'    => $r->format,
			'deck'      => $r->deck,
			'credit'    => $r->credit,
			'creditUrl' => $r->credit_url,
			'donation'  => (bool) $r->is_donation,
			'donor'     => ( $r->is_donation && $r->show_donor ) ? $r->donor : '',
			'decklist'  => $r->decklist_url,
			'video'     => $r->video_url,
			'thumb'     => $vid ? 'https://i.ytimg.com/vi/' . $vid . '/hqdefault.jpg' : '',
		);
	}

	public static function public_data() {
		$upcoming = array_map( array( __CLASS__, 'public_row' ), self::rows( array( 'up_next', 'queued', 'recorded' ) ) );
		$recent   = array_map( array( __CLASS__, 'public_row' ), self::rows( array( 'published' ), 6 ) );
		$product  = (int) Settings::get( 'recording_product_id' );
		$tiers    = array();
		$p        = $product && function_exists( 'wc_get_product' ) ? wc_get_product( $product ) : null;
		if ( $p && $p->is_type( 'variable' ) ) {
			foreach ( $p->get_available_variations() as $v ) {
				$tiers[] = array(
					'name'  => implode( ' ', $v['attributes'] ),
					'price' => (float) $v['display_price'],
				);
			}
		}
		$capacity = (int) Settings::get( 'recording_capacity' );
		return array(
			'upcoming'   => array_values( array_filter( $upcoming, static fn( $r ) => 'Details pending' !== $r['deck'] ) ),
			'recent'     => $recent,
			'pending'    => count( $upcoming ) - count( array_filter( $upcoming, static fn( $r ) => 'Details pending' !== $r['deck'] ) ),
			'tiers'      => $tiers,
			'donateUrl'  => $p ? $p->get_permalink() : '',
			'slotsLeft'  => $capacity ? max( 0, $capacity - count( $upcoming ) ) : null,
		);
	}

	/* ------------------------------------------------------------------
	 * Send-time check for "Coming Up on the Channel"
	 * ------------------------------------------------------------------ */

	const SNAP_OPTION = 'tes_mailer_recording_snaps';

	/**
	 * The "Just recorded" videos that the email shows: published rows with a
	 * video link, without the videos that YouTube no longer has, at most 2.
	 */
	public static function shown_recent( array $recent, array $hidden = array() ) {
		$recent = array_filter( $recent, static fn( $r ) => $r['video'] && ! in_array( self::video_id( $r['video'] ), $hidden, true ) );
		return array_slice( array_values( $recent ), 0, 2 );
	}

	/**
	 * Published rows whose video YouTube no longer returns, because it was
	 * deleted or made private. An unlisted video still counts as live.
	 *
	 * @return array|\WP_Error Video ID => "Format Deck". A WP_Error when YouTube does not answer.
	 */
	public static function missing_videos() {
		$names = array();
		foreach ( self::public_data()['recent'] as $r ) {
			$vid = self::video_id( $r['video'] );
			if ( $vid ) {
				$names[ $vid ] = trim( $r['format'] . ' ' . $r['deck'] );
			}
		}
		if ( ! $names ) {
			return array();
		}
		$items = YouTube::details( array_keys( $names ) );
		if ( is_wp_error( $items ) ) {
			return $items;
		}
		foreach ( (array) $items as $it ) {
			unset( $names[ $it['id'] ?? '' ] );
		}
		return $names;
	}

	/**
	 * What the email shows from the queue, one line per item. The keys stay
	 * the same when only the status changes, so a deck that moves from
	 * "Queued" to "Recorded" reads as changed, not as removed and added.
	 */
	public static function snapshot( array $hidden = array() ) {
		$q   = self::public_data();
		$out = array();
		foreach ( $q['upcoming'] as $r ) {
			$name                                 = trim( $r['format'] . ' ' . $r['deck'] );
			$out[ 'deck:' . strtolower( $name ) ] = $name . ' (' . ucfirst( str_replace( '_', ' ', $r['status'] ) ) . ')';
		}
		if ( $q['pending'] ) {
			$out['pending'] = sprintf( '%d donation %s with details pending', $q['pending'], 1 === $q['pending'] ? 'deck' : 'decks' );
		}
		foreach ( self::shown_recent( $q['recent'], $hidden ) as $r ) {
			$out[ 'video:' . self::video_id( $r['video'] ) ] = 'Just recorded video: ' . trim( $r['format'] . ' ' . $r['deck'] );
		}
		return $out;
	}

	/** Keep the last snapshot for a campaign. Its own option, because saving a campaign in the editor replaces the campaign's data. */
	public static function save_snapshot( $campaign_id, array $items, $source ) {
		$all                         = (array) get_option( self::SNAP_OPTION, array() );
		$all[ (int) $campaign_id ] = array(
			'at'     => DB::now(),
			'source' => $source,
			'items'  => $items,
		);
		update_option( self::SNAP_OPTION, array_slice( $all, -20, null, true ), false );
	}

	public static function get_snapshot( $campaign_id ) {
		$all = (array) get_option( self::SNAP_OPTION, array() );
		return $all[ (int) $campaign_id ] ?? null;
	}

	/**
	 * Differences between two snapshots, as short sentences for a push.
	 *
	 * @return string[] Empty when nothing changed.
	 */
	public static function diff( array $old, array $new ) {
		$out     = array();
		$added   = array_values( array_diff_key( $new, $old ) );
		$removed = array_values( array_diff_key( $old, $new ) );
		$changed = array();
		foreach ( array_intersect_key( $new, $old ) as $k => $v ) {
			if ( $old[ $k ] !== $v ) {
				$changed[] = $old[ $k ] . ' is now ' . $v;
			}
		}
		if ( $added ) {
			$out[] = 'Added: ' . implode( ', ', $added ) . '.';
		}
		if ( $removed ) {
			$out[] = 'Removed: ' . implode( ', ', $removed ) . '.';
		}
		if ( $changed ) {
			$out[] = 'Changed: ' . implode( ', ', $changed ) . '.';
		}
		return $out;
	}

	public static function routes() {
		register_rest_route(
			'tes-mailer/v1',
			'/recording-queue',
			array(
				'methods'             => 'GET',
				'callback'            => static function () {
					$res = new \WP_REST_Response( self::public_data() );
					$res->header( 'Cache-Control', 'no-store, max-age=0' );
					return $res;
				},
				'permission_callback' => '__return_true',
			)
		);
	}

	/**
	 * [tes_recording_queue] — the page holds an empty container, and the
	 * plugin script fills it from the REST feed. The page itself can stay in
	 * the page cache, while the queue is always current.
	 */
	public static function shortcode() {
		wp_enqueue_script( 'tes-mailer' );
		return '<section class="tes-queue" data-tes-queue="' . esc_url( rest_url( 'tes-mailer/v1/recording-queue' ) ) . '" aria-live="polite" aria-busy="true">'
			. '<p class="tes-queue-loading">Loading the recording queue…</p>'
			. '<noscript><p>Turn on JavaScript to see the recording queue, or watch the latest videos on <a href="https://www.youtube.com/c/theepicstorm/videos">YouTube</a>.</p></noscript>'
			. '</section>';
	}
}
