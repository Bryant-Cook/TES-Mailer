<?php
/**
 * Subscriber storage and status changes.
 */

namespace TES_Mailer;

defined( 'ABSPATH' ) || exit;

class Subscribers {

	const STATUSES = array( 'subscribed', 'unsubscribed', 'cleaned', 'nonsubscribed' );

	/**
	 * Email topics a person can turn on or off on the preferences page.
	 *
	 * group "news" topics need status "subscribed" (marketing opt-in).
	 * group "orders" topics also reach buyers who never opted in ("nonsubscribed").
	 * campaigns = campaign types in the topic. kinds = queue kinds in the topic.
	 * optin = true: the topic starts off for everyone, and only people who check it get it
	 * (stored in the "optins" column). Other topics start on (turned off in "optouts").
	 * The welcome email is not a topic: it goes out once, right after signup.
	 */
	const TOPICS = array(
		'weekly'        => array(
			'group'     => 'news',
			'label'     => 'Weekly video recap',
			'desc'      => 'Every new video from the week in one email. It arrives Saturday morning.',
			'campaigns' => array( 'weekly' ),
			'kinds'     => array(),
			'optin'     => true,
		),
		'newsletter'    => array(
			'group'     => 'news',
			'label'     => 'Monthly best of',
			'desc'      => 'The 3 most-watched videos of the month, best-selling sideboard guides, and a featured deal. It arrives on the 1st of each month. In December, you also get the Year in Storm recap.',
			'campaigns' => array( 'newsletter', 'year_in_review' ),
			'kinds'     => array(),
		),
		'channel'       => array(
			'group'     => 'news',
			'label'     => 'Coming up on the channel',
			'desc'      => 'The decks I plan to record next, plus the newest videos.',
			'campaigns' => array( 'recording' ),
			'kinds'     => array(),
		),
		'guides'        => array(
			'group'     => 'news',
			'label'     => 'New sideboard guides',
			'desc'      => 'One email when a new sideboard guide comes out.',
			'campaigns' => array( 'announcement' ),
			'kinds'     => array(),
		),
		'deals'         => array(
			'group'     => 'news',
			'label'     => 'Sales and deals',
			'desc'      => 'Store sales such as Black Friday, sleeve deals, and a reminder before your welcome code expires.',
			'campaigns' => array( 'sale', 'sleeves' ),
			'kinds'     => array( 'coupon_reminder' ),
		),
		'guide_updates' => array(
			'group'     => 'orders',
			'label'     => 'Updates to guides you bought',
			'desc'      => 'An email when a sideboard guide you own gets a new version.',
			'campaigns' => array(),
			'kinds'     => array( 'guide_update' ),
		),
		'reviews'       => array(
			'group'     => 'orders',
			'label'     => 'Review requests',
			'desc'      => 'One email a week after an order that asks you to rate what you bought.',
			'campaigns' => array( 'review_catchup' ),
			'kinds'     => array( 'post_purchase' ),
		),
		'carts'         => array(
			'group'     => 'orders',
			'label'     => 'Checkout reminders',
			'desc'      => 'Up to two reminders if you start a checkout and do not finish it.',
			'campaigns' => array(),
			'kinds'     => array( 'abandoned' ),
		),
	);

	/** Topic key for a campaign type or a queue kind. Empty string when none matches. */
	public static function topic_for( $campaign_type = '', $kind = '' ) {
		foreach ( self::TOPICS as $key => $t ) {
			if ( ( $campaign_type && in_array( $campaign_type, $t['campaigns'], true ) ) || ( $kind && in_array( $kind, $t['kinds'], true ) ) ) {
				return $key;
			}
		}
		return '';
	}

	/** Topic keys this person turned off. */
	public static function optouts( $sub ) {
		$list = array_filter( explode( ',', (string) ( $sub->optouts ?? '' ) ) );
		return array_values( array_intersect( $list, array_keys( self::TOPICS ) ) );
	}

	/** Opt-in topic keys this person turned on. */
	public static function optins( $sub ) {
		$list = array_filter( explode( ',', (string) ( $sub->optins ?? '' ) ) );
		return array_values( array_intersect( $list, self::optin_topics() ) );
	}

	/** Topic keys that start off (see "optin" in TOPICS). */
	public static function optin_topics() {
		return array_keys( array_filter( self::TOPICS, static fn( $t ) => ! empty( $t['optin'] ) ) );
	}

	public static function is_optin( $topic ) {
		return ! empty( self::TOPICS[ $topic ]['optin'] );
	}

	/** True when this person should get emails in a topic. Unknown topics follow the status alone. */
	public static function wants( $sub, $topic ) {
		if ( ! $sub ) {
			return false;
		}
		$group   = self::TOPICS[ $topic ]['group'] ?? 'news';
		$allowed = 'orders' === $group ? array( 'subscribed', 'nonsubscribed' ) : array( 'subscribed' );
		if ( ! in_array( $sub->status, $allowed, true ) ) {
			return false;
		}
		if ( self::is_optin( $topic ) ) {
			return in_array( $topic, self::optins( $sub ), true );
		}
		return ! in_array( $topic, self::optouts( $sub ), true );
	}

	/**
	 * Save the preferences page. $on = topic keys the person checked.
	 * No topics: unsubscribe from everything. Any "news" topic: subscribed.
	 * Only "orders" topics: nonsubscribed (order emails only).
	 */
	public static function save_prefs( $sub, array $on, $reason = '' ) {
		$on = array_values( array_intersect( $on, array_keys( self::TOPICS ) ) );
		if ( ! $on ) {
			self::update( $sub->id, array( 'optouts' => '', 'optins' => '' ) );
			return self::unsubscribe( $sub, $reason );
		}
		$news   = array_filter( $on, static fn( $k ) => 'news' === self::TOPICS[ $k ]['group'] );
		$optin  = self::optin_topics();
		$fields = array(
			'optouts' => implode( ',', array_diff( array_keys( self::TOPICS ), $optin, $on ) ),
			'optins'  => implode( ',', array_intersect( $optin, $on ) ),
			'status'         => $news ? 'subscribed' : 'nonsubscribed',
			'last_active_at' => DB::now(),
			'inactive_at'    => null,
		);
		if ( $sub->status !== $fields['status'] ) {
			$fields['unsubscribed_at'] = null;
			$fields['bounces']         = 0;
		}
		self::update( $sub->id, $fields );
		do_action( 'tes_mailer_prefs_saved', $sub, $on );
		return true;
	}

	public static function normalize( $email ) {
		$email = strtolower( trim( (string) $email ) );
		return is_email( $email ) ? $email : '';
	}

	public static function token() {
		return bin2hex( random_bytes( 16 ) );
	}

	public static function get( $id ) {
		global $wpdb;
		return $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . DB::table( 'subscribers' ) . ' WHERE id = %d', $id ) );
	}

	public static function get_by_email( $email ) {
		global $wpdb;
		$email = self::normalize( $email );
		if ( ! $email ) {
			return null;
		}
		return $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . DB::table( 'subscribers' ) . ' WHERE email = %s', $email ) );
	}

	public static function get_by_token( $token ) {
		global $wpdb;
		if ( ! preg_match( '/^[a-f0-9]{32}$/', (string) $token ) ) {
			return null;
		}
		return $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . DB::table( 'subscribers' ) . ' WHERE token = %s', $token ) );
	}

	/** Insert a new row. Returns the row object or null. */
	public static function insert( $email, $data = array() ) {
		global $wpdb;
		$email = self::normalize( $email );
		if ( ! $email ) {
			return null;
		}
		$now = DB::now();
		$row = array(
			'email'      => $email,
			'first_name' => sanitize_text_field( $data['first_name'] ?? '' ),
			'last_name'  => sanitize_text_field( $data['last_name'] ?? '' ),
			'status'     => in_array( $data['status'] ?? '', self::STATUSES, true ) ? $data['status'] : 'subscribed',
			'source'     => sanitize_key( $data['source'] ?? '' ),
			'token'      => self::token(),
			'rating'     => (int) ( $data['rating'] ?? 2 ),
			'user_id'    => (int) ( $data['user_id'] ?? 0 ),
			'signup_ip'  => sanitize_text_field( $data['ip'] ?? '' ),
			'created_at' => $data['created_at'] ?? $now,
			'updated_at' => $now,
		);
		if ( 'unsubscribed' === $row['status'] ) {
			$row['unsubscribed_at'] = $now;
		}
		$ok = $wpdb->insert( DB::table( 'subscribers' ), $row );
		return $ok ? self::get( $wpdb->insert_id ) : null;
	}

	public static function update( $id, array $fields ) {
		global $wpdb;
		$fields['updated_at'] = DB::now();
		return $wpdb->update( DB::table( 'subscribers' ), $fields, array( 'id' => (int) $id ) );
	}

	/**
	 * Opt someone in. Used by every signup form and the checkout checkbox.
	 *
	 * @return array{result:string, subscriber:?object}
	 *               result is created, resubscribed, exists, or invalid.
	 */
	public static function subscribe( $email, $args = array() ) {
		$email = self::normalize( $email );
		if ( ! $email ) {
			return array( 'result' => 'invalid', 'subscriber' => null );
		}
		$sub = self::get_by_email( $email );

		if ( $sub && 'subscribed' === $sub->status ) {
			self::mark_active( $sub->id ); // Signing up again shows they still want the emails.
			return array( 'result' => 'exists', 'subscriber' => $sub );
		}

		if ( $sub ) {
			// Unsubscribed, cleaned, or a past buyer: they asked to join, so opt them in.
			$fields = array(
				'status'          => 'subscribed',
				'unsubscribed_at' => null,
				'bounces'         => 0,
				'last_active_at'  => DB::now(),
				'inactive_at'     => null,
				'source'          => $sub->source ? $sub->source : sanitize_key( $args['source'] ?? '' ),
				// They asked to join, so turn every news topic back on. Order topics they turned off stay off.
				'optouts'         => implode( ',', array_filter( self::optouts( $sub ), static fn( $k ) => 'orders' === self::TOPICS[ $k ]['group'] ) ),
			);
			if ( ! empty( $args['first_name'] ) && ! $sub->first_name ) {
				$fields['first_name'] = sanitize_text_field( $args['first_name'] );
			}
			self::update( $sub->id, $fields );
			$sub    = self::get( $sub->id );
			$result = 'resubscribed';
		} else {
			$sub    = self::insert( $email, array_merge( $args, array( 'status' => 'subscribed' ) ) );
			$result = 'created';
		}

		if ( $sub && ( $args['welcome'] ?? true ) && Settings::get( 'welcome_enabled' ) ) {
			Queue::enqueue( 'welcome', $sub->email, array( 'subscriber_id' => $sub->id, 'priority' => 1 ) );
		}

		do_action( 'tes_mailer_subscribed', $sub, $result );
		return array( 'result' => $result, 'subscriber' => $sub );
	}

	/** Contact row for order emails. Creates a "nonsubscribed" row when needed. */
	public static function ensure_contact( $email, $first = '', $last = '', $user_id = 0 ) {
		$sub = self::get_by_email( $email );
		if ( $sub ) {
			return $sub;
		}
		return self::insert(
			$email,
			array(
				'first_name' => $first,
				'last_name'  => $last,
				'status'     => 'nonsubscribed',
				'source'     => 'order',
				'user_id'    => $user_id,
			)
		);
	}

	public static function unsubscribe( $sub, $reason = '' ) {
		if ( ! $sub ) {
			return false;
		}
		self::update(
			$sub->id,
			array(
				'status'          => 'unsubscribed',
				'unsubscribed_at' => DB::now(),
			)
		);
		Queue::cancel_for_email( $sub->email, array( 'campaign', 'post_purchase', 'abandoned', 'welcome', 'coupon_reminder', 'guide_update' ) );
		do_action( 'tes_mailer_unsubscribed', $sub, $reason );
		return true;
	}

	public static function set_status( $id, $status ) {
		if ( ! in_array( $status, self::STATUSES, true ) ) {
			return false;
		}
		$fields = array( 'status' => $status );
		if ( 'unsubscribed' === $status ) {
			$fields['unsubscribed_at'] = DB::now();
		}
		return self::update( $id, $fields );
	}

	public static function delete( $id ) {
		global $wpdb;
		return $wpdb->delete( DB::table( 'subscribers' ), array( 'id' => (int) $id ) );
	}

	/** Count by status. */
	public static function counts() {
		global $wpdb;
		$rows = $wpdb->get_results( 'SELECT status, COUNT(*) AS n FROM ' . DB::table( 'subscribers' ) . ' GROUP BY status', OBJECT_K );
		$out  = array_fill_keys( self::STATUSES, 0 );
		foreach ( $rows as $status => $r ) {
			$out[ $status ] = (int) $r->n;
		}
		$out['all']      = array_sum( $out );
		$out['inactive'] = (int) $wpdb->get_var( 'SELECT COUNT(*) FROM ' . DB::table( 'subscribers' ) . " WHERE status = 'subscribed' AND inactive_at IS NOT NULL" );
		return $out;
	}

	/**
	 * Copy real opens and clicks (not scanner "botclick" rows) since $since into last_active_at.
	 * Activity after a subscriber went inactive brings them back.
	 */
	public static function sync_activity( $since ) {
		global $wpdb;
		$s = DB::table( 'subscribers' );
		$e = DB::table( 'events' );
		return (int) $wpdb->query(
			$wpdb->prepare(
				"UPDATE {$s} s INNER JOIN (SELECT subscriber_id, MAX(created_at) m FROM {$e} WHERE type IN ('open','click') AND subscriber_id > 0 AND created_at >= %s GROUP BY subscriber_id) x ON x.subscriber_id = s.id
				SET s.last_active_at = x.m, s.inactive_at = NULL
				WHERE s.last_active_at IS NULL OR s.last_active_at < x.m", // phpcs:ignore WordPress.DB.PreparedSQL
				$since
			)
		);
	}

	/**
	 * Subscribers who bought from the store but show no opens or clicks. The "Still Want These?" email goes only to them.
	 *
	 * @return int[] Subscriber IDs.
	 */
	public static function quiet_customers() {
		global $wpdb;
		return array_map(
			'intval',
			$wpdb->get_col(
				$wpdb->prepare(
					'SELECT s.id FROM ' . DB::table( 'subscribers' ) . " s WHERE s.status = 'subscribed' AND s.inactive_at IS NULL AND s.last_active_at IS NULL AND s.created_at < %s
					AND EXISTS (SELECT 1 FROM {$wpdb->postmeta} m WHERE m.meta_key = '_billing_email' AND m.meta_value = s.email COLLATE utf8mb4_unicode_ci)",
					gmdate( 'Y-m-d H:i:s', time() - 90 * DAY_IN_SECONDS )
				)
			)
		);
	}

	/**
	 * The "Still Want These?" email says that campaigns stop without a click. Two weeks after it went out,
	 * keep that promise: people who got it and did not click anything or save their preferences since then
	 * become inactive. An open alone does not count.
	 */
	public static function winback_close() {
		global $wpdb;
		$done = array_map( 'intval', (array) get_option( 'tes_mailer_winback_closed', array() ) );
		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT id, started_at FROM ' . DB::table( 'campaigns' ) . " WHERE type = 'winback' AND status = 'sent' AND started_at <= %s", gmdate( 'Y-m-d H:i:s', time() - 14 * DAY_IN_SECONDS ) ) );
		foreach ( $rows as $c ) {
			if ( in_array( (int) $c->id, $done, true ) ) {
				continue;
			}
			$e     = DB::table( 'events' );
			$sent  = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM ' . DB::table( 'queue' ) . " WHERE kind = 'campaign' AND ref_id = %d AND status = 'sent'", $c->id ) );
			$ended = (int) $wpdb->query(
				$wpdb->prepare(
					'UPDATE ' . DB::table( 'subscribers' ) . ' s INNER JOIN ' . DB::table( 'queue' ) . " q ON q.subscriber_id = s.id AND q.kind = 'campaign' AND q.ref_id = %d AND q.status = 'sent'
					SET s.inactive_at = %s
					WHERE s.status = 'subscribed' AND s.inactive_at IS NULL
					AND NOT EXISTS (SELECT 1 FROM {$e} k WHERE k.subscriber_id = s.id AND k.type = 'click' AND k.created_at >= %s)
					AND (s.last_active_at IS NULL OR s.last_active_at < %s OR EXISTS (SELECT 1 FROM {$e} o WHERE o.subscriber_id = s.id AND o.type = 'open' AND o.created_at = s.last_active_at))", // phpcs:ignore WordPress.DB.PreparedSQL
					$c->id,
					DB::now(),
					$c->started_at,
					$c->started_at
				)
			);
			$done[] = (int) $c->id;
			update_option( 'tes_mailer_winback_closed', $done, false );
			Notify::push( sprintf( 'Still Want These results: %d of %d people got the email and did not click, so they no longer get campaigns.', $ended, $sent ), Notify::edit_url( $c->id ) );
		}
	}

	/** Most "Still Want These?" emails that the 180-day rule sends in one morning. */
	const WINBACK_PER_DAY = 50;

	/**
	 * People whose wait after the "Still Want These?" email is over. No click and no preferences save since then:
	 * they become inactive. An open alone does not count. Each person is checked once per email.
	 *
	 * @return int Rows marked inactive.
	 */
	public static function winback_close_due() {
		global $wpdb;
		$t   = DB::table( 'subscribers' );
		$e   = DB::table( 'events' );
		$now = DB::now();
		$n   = (int) $wpdb->query(
			$wpdb->prepare(
				"UPDATE {$t} s SET s.inactive_at = %s WHERE s.status = 'subscribed' AND s.inactive_at IS NULL AND s.winback_due <= %s
				AND NOT EXISTS (SELECT 1 FROM {$e} k WHERE k.subscriber_id = s.id AND k.type = 'click' AND k.created_at >= s.winback_at)
				AND (s.last_active_at IS NULL OR s.last_active_at < s.winback_at OR EXISTS (SELECT 1 FROM {$e} o WHERE o.subscriber_id = s.id AND o.type = 'open' AND o.created_at = s.last_active_at))", // phpcs:ignore WordPress.DB.PreparedSQL
				$now,
				$now
			)
		);
		$wpdb->query( $wpdb->prepare( "UPDATE {$t} SET winback_due = NULL WHERE winback_due <= %s", $now ) ); // phpcs:ignore WordPress.DB.PreparedSQL
		return $n;
	}

	/** Record activity (signup, preferences save). Clears the sunset flag. */
	public static function mark_active( $id ) {
		global $wpdb;
		if ( (int) $id > 0 ) {
			$wpdb->query( $wpdb->prepare( 'UPDATE ' . DB::table( 'subscribers' ) . ' SET last_active_at = %s, inactive_at = NULL WHERE id = %d', DB::now(), (int) $id ) );
		}
	}

	/**
	 * Sunset rule. Inbox providers judge a sender by engagement, so subscribers with no
	 * open, click, signup, or preferences save in "sunset_days" stop getting campaigns.
	 * They stay subscribed: order emails and automations still send, and any activity
	 * (a signup, a preferences save) brings them back.
	 *
	 * @return int Rows marked inactive.
	 */
	public static function sunset() {
		global $wpdb;
		$days = (int) Settings::get( 'sunset_days' );
		if ( $days <= 0 ) {
			return 0;
		}
		$cutoff = gmdate( 'Y-m-d H:i:s', time() - $days * DAY_IN_SECONDS );
		// Tracking started on "sunset_since". Before that date plus sunset_days, nobody has a full record.
		if ( strtotime( Settings::get( 'sunset_since' ) . ' UTC' ) > strtotime( $cutoff . ' UTC' ) ) {
			return 0;
		}
		$t     = DB::table( 'subscribers' );
		$quiet = $wpdb->prepare( "status = 'subscribed' AND inactive_at IS NULL AND created_at < %s AND last_sent_at >= %s AND ( last_active_at IS NULL OR last_active_at < %s )", $cutoff, $cutoff, $cutoff );
		if ( Settings::get( 'winback_enabled' ) ) {
			$year = gmdate( 'Y-m-d H:i:s', time() - YEAR_IN_SECONDS );
			$wait = gmdate( 'Y-m-d H:i:s', time() - (int) Settings::get( 'winback_wait_days' ) * DAY_IN_SECONDS );
			// Ask first, a few people per morning. winback_close_due() finishes the job after the wait.
			$rows = $wpdb->get_results( $wpdb->prepare( "SELECT id, email FROM {$t} WHERE {$quiet} AND ( winback_at IS NULL OR winback_at < %s ) ORDER BY id LIMIT %d", $year, self::WINBACK_PER_DAY ) ); // phpcs:ignore WordPress.DB.PreparedSQL
			foreach ( $rows as $r ) {
				if ( Queue::enqueue( 'winback', $r->email, array( 'ref_id' => (int) gmdate( 'Ymd' ), 'subscriber_id' => (int) $r->id ) ) ) {
					self::update( $r->id, array( 'winback_at' => DB::now() ) );
				}
			}
			// Asked within the last year and quiet for the full period again: stop without a second email.
			$quiet .= $wpdb->prepare( ' AND winback_due IS NULL AND winback_at >= %s AND winback_at < %s', $year, $wait );
		}
		return (int) $wpdb->query( $wpdb->prepare( "UPDATE {$t} SET inactive_at = %s WHERE {$quiet}", DB::now() ) ); // phpcs:ignore WordPress.DB.PreparedSQL
	}

	/** New subscribers since a UTC date. */
	public static function count_new_since( $utc ) {
		global $wpdb;
		return (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM ' . DB::table( 'subscribers' ) . " WHERE status = 'subscribed' AND created_at >= %s AND source NOT IN ('mailchimp','order')", $utc ) );
	}

	/** Paged list for the admin table. */
	public static function query( $args ) {
		global $wpdb;
		$t      = DB::table( 'subscribers' );
		$where  = array( '1=1' );
		$params = array();
		if ( 'inactive' === ( $args['status'] ?? '' ) ) {
			$where[] = "status = 'subscribed' AND inactive_at IS NOT NULL";
		} elseif ( ! empty( $args['status'] ) && in_array( $args['status'], self::STATUSES, true ) ) {
			$where[]  = 'status = %s';
			$params[] = $args['status'];
		}
		if ( ! empty( $args['search'] ) ) {
			$like     = '%' . $wpdb->esc_like( $args['search'] ) . '%';
			$where[]  = '(email LIKE %s OR first_name LIKE %s OR last_name LIKE %s)';
			$params[] = $like;
			$params[] = $like;
			$params[] = $like;
		}
		$orderby = in_array( $args['orderby'] ?? '', array( 'email', 'created_at', 'status', 'source', 'last_sent_at' ), true ) ? $args['orderby'] : 'created_at';
		$order   = 'asc' === strtolower( $args['order'] ?? '' ) ? 'ASC' : 'DESC';
		$per     = max( 1, (int) ( $args['per_page'] ?? 50 ) );
		$offset  = max( 0, ( (int) ( $args['paged'] ?? 1 ) - 1 ) * $per );
		$w       = implode( ' AND ', $where );

		$total_sql = "SELECT COUNT(*) FROM {$t} WHERE {$w}";
		$rows_sql  = "SELECT * FROM {$t} WHERE {$w} ORDER BY {$orderby} {$order} LIMIT {$per} OFFSET {$offset}";
		if ( $params ) {
			$total_sql = $wpdb->prepare( $total_sql, $params ); // phpcs:ignore WordPress.DB.PreparedSQL
			$rows_sql  = $wpdb->prepare( $rows_sql, $params ); // phpcs:ignore WordPress.DB.PreparedSQL
		}
		return array(
			'total' => (int) $wpdb->get_var( $total_sql ), // phpcs:ignore WordPress.DB.PreparedSQL
			'rows'  => $wpdb->get_results( $rows_sql ), // phpcs:ignore WordPress.DB.PreparedSQL
		);
	}

	/**
	 * The Email Preferences page (/email-preferences/). One page serves both views:
	 * without a token it is the public signup page, with ?t=<token> it is that person's preferences.
	 */
	public static function prefs_page_id() {
		static $id = null;
		if ( null === $id ) {
			$id = (int) Settings::get( 'prefs_page_id' );
			if ( ! $id || 'publish' !== get_post_status( $id ) ) {
				$page = get_page_by_path( 'email-preferences' );
				$id   = $page && 'publish' === $page->post_status ? (int) $page->ID : 0;
			}
		}
		return $id;
	}

	/** Public preferences page URL. Falls back to the old /?tes_email=prefs address when the page is missing. */
	public static function prefs_base_url() {
		$id = self::prefs_page_id();
		return $id ? get_permalink( $id ) : add_query_arg( 'tes_email', 'prefs', home_url( '/' ) );
	}

	/** True for a preferences link (new page or old address). Tracking leaves these alone. */
	public static function is_prefs_url( $url ) {
		if ( false !== strpos( $url, 'tes_email=prefs' ) ) {
			return true;
		}
		$id = self::prefs_page_id();
		return $id && false !== strpos( $url, (string) wp_parse_url( get_permalink( $id ), PHP_URL_PATH ) );
	}

	/** Recipient-specific links: the preferences page plus the person's token. */
	public static function prefs_url( $sub, $action = '' ) {
		$args = array( 't' => $sub->token );
		if ( $action ) {
			$args['do'] = $action;
		}
		return add_query_arg( $args, self::prefs_base_url() );
	}

	public static function one_click_url( $sub ) {
		return add_query_arg( 't', $sub->token, rest_url( 'tes-mailer/v1/unsubscribe' ) );
	}
}
