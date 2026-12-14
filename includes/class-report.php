<?php
/**
 * Weekly Business Report: one email to Bryant every week with the last full week
 * (Monday to Sunday) of store, YouTube, email, and site numbers. Each number shows
 * the change from the week before and from the same week last year. A month line under
 * each number shows the month so far against the same days of the month before and
 * of the same month last year (the week that ends a month shows that full month).
 *
 * Sources:
 * - Store: WooCommerce Analytics tables (wc_order_stats, wc_order_product_lookup).
 * - YouTube: YouTube Analytics API with the sign-in of the TES YouTube dashboard
 *   (yt.theepicstorm.com). This class reads that dashboard's config files and token
 *   table, and never writes to them. YouTube counts views about 3 days late, so the
 *   YouTube part covers the latest 7 days that YouTube finished counting.
 * - Email: TES Mailer's own subscribers, events, carts, and campaigns tables.
 * - Site: product reviews and Mention Alerts.
 *
 * Queue::tick() calls maybe_run() every 5 minutes. Every setting is on
 * WP Admin > TES Mailer > Campaigns > Weekly Business Report.
 */

namespace TES_Mailer;

defined( 'ABSPATH' ) || exit;

class Report {

	const RUN_OPTION   = 'tes_mailer_report_run';    // array( 'week' => Y-m-d of the reported Monday, 'tries' => n, 'done' => 0|1 ).
	const SAMPLE_CACHE = 'tes_mailer_report_sample'; // Transient for the admin preview.
	const TOKEN_CACHE  = 'tes_mailer_report_yt_token';
	const MAX_TRIES    = 3;
	const PAID         = "'wc-completed','wc-processing','wc-on-hold','wc-refunded'"; // Order statuses that count as sales.
	const YT_METRICS   = 'views,estimatedMinutesWatched,subscribersGained,subscribersLost,likes,comments,shares';

	/* ------------------------------------------------------------------
	 * Schedule
	 * ------------------------------------------------------------------ */

	/** Called by Queue::tick(). Runs once per week, on or after the send day and time. */
	public static function maybe_run() {
		if ( ! Settings::get( 'report_enabled' ) ) {
			return;
		}
		$now    = current_datetime();
		$target = (int) Settings::get( 'report_day' ) % 7;        // 0 = Sunday ... 6 = Saturday.
		$target = 0 === $target ? 7 : $target;                    // ISO: 1 = Monday ... 7 = Sunday.
		$today  = (int) $now->format( 'N' );
		if ( $today < $target || ( $today === $target && $now->format( 'H:i' ) < self::send_time() ) ) {
			return;
		}
		$week = self::last_week_start()->format( 'Y-m-d' );
		$run  = get_option( self::RUN_OPTION, array() );
		$run  = is_array( $run ) && ( $run['week'] ?? '' ) === $week ? $run : array( 'week' => $week, 'tries' => 0, 'done' => 0 );
		if ( ! empty( $run['done'] ) || $run['tries'] >= self::MAX_TRIES ) {
			return;
		}
		++$run['tries'];
		update_option( self::RUN_OPTION, $run, false );
		try {
			$res = self::run();
		} catch ( \Throwable $e ) {
			$res = new \WP_Error( 'report', $e->getMessage() );
		}
		if ( is_wp_error( $res ) ) {
			// The next tick (5 minutes later) tries again, up to MAX_TRIES a week.
			if ( $run['tries'] >= self::MAX_TRIES ) {
				Notify::push( 'Weekly Business Report failed ' . self::MAX_TRIES . ' times: ' . $res->get_error_message(), admin_url( 'admin.php?page=tes-mailer-campaigns&action=trigger&trigger=report' ) );
			}
			return;
		}
		$run['done'] = 1;
		update_option( self::RUN_OPTION, $run, false );
	}

	private static function send_time() {
		$t = trim( (string) Settings::get( 'report_send_time' ) );
		return preg_match( '/^\d{1,2}:\d{2}$/', $t ) ? str_pad( $t, 5, '0', STR_PAD_LEFT ) : '08:00';
	}

	public static function recipient() {
		$to = trim( (string) Settings::get( 'report_to' ) );
		return is_email( $to ) ? $to : (string) Settings::get( 'test_email' );
	}

	/** Monday 00:00 (site time) of the last full Monday-to-Sunday week. */
	public static function last_week_start() {
		$today = new \DateTimeImmutable( 'today', wp_timezone() );
		return $today->modify( '-' . ( (int) $today->format( 'N' ) + 6 ) . ' days' );
	}

	/** Sender name and List-Id, so a Gmail filter can match these emails: list:report.theepicstorm.com */
	public static function mail_args() {
		return array(
			'from_name' => 'TES Weekly Report',
			'list_id'   => 'Weekly Report <report.theepicstorm.com>',
		);
	}

	/**
	 * Collect the numbers and email them.
	 *
	 * @param array $o week (Y-m-d, any day of the week to report; default: last week),
	 *                 dry_run (bool: no email), test (bool: "[TEST]" subject, no state).
	 * @return array|\WP_Error The report data plus 'emailed', or an error when the email did not send.
	 */
	public static function run( $o = array() ) {
		$start = self::last_week_start();
		if ( ! empty( $o['week'] ) ) {
			$day   = new \DateTimeImmutable( $o['week'], wp_timezone() );
			$start = $day->setTime( 0, 0 )->modify( '-' . ( (int) $day->format( 'N' ) - 1 ) . ' days' );
		}
		$d            = self::collect( $start );
		$d['emailed'] = '';
		if ( ! empty( $o['dry_run'] ) ) {
			return $d;
		}
		if ( Settings::get( 'sending_paused' ) && empty( $o['test'] ) ) {
			return new \WP_Error( 'report_paused', 'Sending is paused (TES Mailer > Settings), so the weekly report waits.' );
		}
		$mail    = self::email( $d );
		$subject = ( empty( $o['test'] ) ? '' : '[TEST] ' ) . $mail['subject'];
		$res     = Mailer::send( self::recipient(), $subject, $mail['html'], self::mail_args() );
		if ( is_wp_error( $res ) ) {
			return $res;
		}
		$d['emailed'] = $subject;
		return $d;
	}

	/** Subject + HTML. The subject leads with sales and views and their change from last week. */
	public static function email( $d ) {
		$bits  = array();
		$sales = self::find( $d, 'store', 'net' );
		$views = self::find( $d, 'youtube', 'views' );
		if ( $sales ) {
			$bits[] = self::format( $sales['now'], 'money0' ) . ' sales' . self::subject_change( $sales );
		}
		if ( $views ) {
			$bits[] = self::format( $views['now'], 'short' ) . ' views' . self::subject_change( $views );
		}
		$week = self::range_label( $d['start'], $d['end'] );
		return array(
			'subject' => 'Week of ' . $week . ( $bits ? ' 📊 ' . implode( ' · ', $bits ) : '' ),
			'html'    => Templates::report( $d ),
		);
	}

	/** Last week's report for the admin preview and test, cached for an hour. */
	public static function sample() {
		$cached = get_transient( self::SAMPLE_CACHE );
		if ( is_array( $cached ) ) {
			return $cached;
		}
		$d = self::collect( self::last_week_start() );
		set_transient( self::SAMPLE_CACHE, $d, $d['errors'] ? 15 * MINUTE_IN_SECONDS : HOUR_IN_SECONDS );
		return $d;
	}

	/* ------------------------------------------------------------------
	 * Collect
	 * ------------------------------------------------------------------ */

	/**
	 * Every section for the week that starts on $start (a Monday at 00:00, site time).
	 * A section that fails becomes null and adds a line to 'errors', so the rest still sends.
	 *
	 * @return array start, end (Y-m-d), store, youtube, email, site, errors.
	 */
	public static function collect( \DateTimeImmutable $start ) {
		$end = $start->modify( '+7 days' ); // Exclusive.
		$d   = array(
			'start'  => $start->format( 'Y-m-d' ),
			'end'    => $end->modify( '-1 day' )->format( 'Y-m-d' ),
			'errors' => array(),
		);
		$labels = array(
			'store'   => 'Store',
			'youtube' => 'YouTube',
			'email'   => 'Email',
			'site'    => 'Reviews and mentions',
		);
		foreach ( $labels as $key => $label ) {
			if ( 'store' === $key && ! class_exists( 'WooCommerce' ) ) {
				$d[ $key ] = null;
				continue;
			}
			try {
				$res = call_user_func( array( __CLASS__, 'from_' . $key ), $start, $end );
			} catch ( \Throwable $e ) {
				$res = new \WP_Error( 'report_' . $key, $e->getMessage() );
			}
			if ( is_wp_error( $res ) ) {
				$d['errors'][] = $label . ': ' . $res->get_error_message();
				$res           = null;
			}
			$d[ $key ] = $res;
		}
		return $d;
	}

	/**
	 * Run $fn for three ranges (this period, the period before, the same period last year) and
	 * pair the numbers by key. $fn gets two DateTimeImmutable bounds (end exclusive) and returns key => number.
	 */
	private static function compare( array $ranges, callable $fn ) {
		list( $now, $prev, $year ) = array_map( static fn( $r ) => $fn( $r[0], $r[1] ), $ranges );
		$out = array();
		foreach ( $now as $k => $v ) {
			$out[ $k ] = array( (float) $v, isset( $prev[ $k ] ) ? (float) $prev[ $k ] : null, isset( $year[ $k ] ) ? (float) $year[ $k ] : null );
		}
		return $out;
	}

	/** This week, the week before, and the same week last year (52 weeks back, so the weekdays line up). */
	private static function week_ranges( \DateTimeImmutable $start, \DateTimeImmutable $end ) {
		return array(
			array( $start, $end ),
			array( $start->modify( '-7 days' ), $end->modify( '-7 days' ) ),
			array( $start->modify( '-364 days' ), $end->modify( '-364 days' ) ),
		);
	}

	/**
	 * The month of $start, from the 1st to $end (exclusive) or to the month's end, whichever is first.
	 * A month still going compares with the same days of the month before and of the same month
	 * last year (Dec 1 – 13 with Nov 1 – 13 and Dec 1 – 13 last year). A finished month compares
	 * with the whole month before and the whole month last year. So the week that ends a month
	 * shows that full month, and the weeks after it show the new month so far.
	 *
	 * @return array full (bool), ranges (three pairs of start and exclusive end).
	 */
	private static function month_ranges( \DateTimeImmutable $start, \DateTimeImmutable $end ) {
		$first = $start->modify( 'first day of this month' )->setTime( 0, 0 );
		$next  = $first->modify( '+1 month' );
		$full  = $end >= $next;
		$to    = $full ? $next : $end;
		$days  = (int) $to->format( 'j' ) - 1; // Days so far, when the month is still going.
		$span  = static function ( \DateTimeImmutable $a ) use ( $full, $days ) {
			$month_end = $a->modify( '+1 month' );
			$b         = $full ? $month_end : $a->modify( '+' . $days . ' days' );
			return array( $a, $b < $month_end ? $b : $month_end );
		};
		return array(
			'full'   => $full,
			'ranges' => array( array( $first, $to ), $span( $first->modify( '-1 month' ) ), $span( $first->modify( '-1 year' ) ) ),
		);
	}

	/** Month rows plus the month name and the three date ranges (Y-m-d, inclusive) for the template. */
	private static function month_data( array $m, array $rows ) {
		$ymd = static fn( $r ) => array( $r[0]->format( 'Y-m-d' ), $r[1]->modify( '-1 day' )->format( 'Y-m-d' ) );
		return array(
			'name' => $m['ranges'][0][0]->format( 'F' ),
			'full' => $m['full'],
			'now'  => $ymd( $m['ranges'][0] ),
			'prev' => $ymd( $m['ranges'][1] ),
			'year' => $ymd( $m['ranges'][2] ),
			'rows' => $rows,
		);
	}

	/** One table row: label, value now, the period before, last year, format, and whether lower is better. */
	private static function row( $key, $label, $vals, $fmt = 'int', $lower = false ) {
		return array(
			'key'   => $key,
			'label' => $label,
			'now'   => $vals[0],
			'prev'  => $vals[1],
			'year'  => $vals[2],
			'fmt'   => $fmt,
			'lower' => $lower,
		);
	}

	/** Site-time bounds as MySQL DATETIME strings, in site time or in UTC. */
	private static function sql_time( \DateTimeImmutable $t, $utc = false ) {
		return $utc ? $t->setTimezone( new \DateTimeZone( 'UTC' ) )->format( 'Y-m-d H:i:s' ) : $t->format( 'Y-m-d H:i:s' );
	}

	/* ---------- Store ---------- */

	private static function from_store( \DateTimeImmutable $start, \DateTimeImmutable $end ) {
		global $wpdb;
		$stats = $wpdb->prefix . 'wc_order_stats';
		$items = $wpdb->prefix . 'wc_order_product_lookup';
		$cpn   = $wpdb->prefix . 'wc_order_coupon_lookup';
		$paid  = self::PAID;

		$totals = static function ( $from, $to ) use ( $wpdb, $stats, $cpn, $paid ) {
			// Refunds are separate rows (parent_id > 0) with negative totals, so SUM(net_total) is sales after refunds.
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$r = $wpdb->get_row( $wpdb->prepare( "SELECT SUM(parent_id = 0) orders, COALESCE(SUM(net_total), 0) net, COALESCE(SUM(CASE WHEN parent_id = 0 THEN num_items_sold ELSE 0 END), 0) items, SUM(parent_id = 0 AND returning_customer = 0) new_customers, COALESCE(-SUM(CASE WHEN parent_id > 0 THEN net_total ELSE 0 END), 0) refunds FROM {$stats} WHERE status IN ({$paid}) AND date_created >= %s AND date_created < %s", self::sql_time( $from ), self::sql_time( $to ) ), ARRAY_A );
			if ( $wpdb->last_error ) {
				throw new \RuntimeException( $wpdb->last_error );
			}
			$orders = (int) ( $r['orders'] ?? 0 );
			// Welcome codes are STORM-XXXXXX (Coupons class). STORM5 and STORM25SAVE have no hyphen.
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$codes = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(DISTINCT c.order_id) FROM {$cpn} c INNER JOIN {$wpdb->posts} p ON p.ID = c.coupon_id WHERE p.post_title LIKE %s AND c.date_created >= %s AND c.date_created < %s", 'storm-%', self::sql_time( $from ), self::sql_time( $to ) ) );
			return array(
				'net'           => (float) $r['net'],
				'orders'        => $orders,
				'aov'           => $orders ? (float) $r['net'] / $orders : 0,
				'items'         => (int) $r['items'],
				'new_customers' => (int) $r['new_customers'],
				'codes'         => $codes,
				'refunds'       => (float) $r['refunds'],
			);
		};
		$build = static fn( $c ) => array(
			self::row( 'net', 'Net sales', $c['net'], 'money' ), // After refunds, without tax and shipping.
			self::row( 'orders', 'Orders', $c['orders'] ),
			self::row( 'aov', 'Average order', $c['aov'], 'money' ),
			self::row( 'items', 'Items sold', $c['items'] ),
			self::row( 'new_customers', 'New customers', $c['new_customers'] ),
			self::row( 'codes', 'Welcome codes used', $c['codes'] ),
			self::row( 'refunds', 'Refunds', $c['refunds'], 'money', true ),
		);
		$rows  = $build( self::compare( self::week_ranges( $start, $end ), $totals ) );
		$m     = self::month_ranges( $start, $end );
		$month = self::month_data( $m, $build( self::compare( $m['ranges'], $totals ) ) );

		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$top = $wpdb->get_results( $wpdb->prepare( "SELECT l.product_id, SUM(l.product_qty) qty, SUM(l.product_net_revenue) rev FROM {$items} l INNER JOIN {$stats} s ON s.order_id = l.order_id WHERE s.status IN ({$paid}) AND s.parent_id = 0 AND l.date_created >= %s AND l.date_created < %s GROUP BY l.product_id ORDER BY rev DESC, qty DESC LIMIT 5", self::sql_time( $start ), self::sql_time( $end ) ), ARRAY_A );
		$products = array();
		foreach ( (array) $top as $t ) {
			$id         = (int) $t['product_id'];
			$products[] = array(
				'name' => html_entity_decode( get_the_title( $id ) ?: 'Product #' . $id, ENT_QUOTES, 'UTF-8' ),
				'url'  => get_permalink( $id ) ?: '',
				'qty'  => (int) $t['qty'],
				'rev'  => (float) $t['rev'],
			);
		}

		// Year to date: January 1 to the end of this week, against the same dates last year.
		$jan1  = new \DateTimeImmutable( $end->modify( '-1 day' )->format( 'Y' ) . '-01-01', wp_timezone() );
		$ytd   = $totals( $jan1, $end );
		$ytd_l = $totals( $jan1->modify( '-1 year' ), $end->modify( '-1 year' ) );

		return array(
			'rows'     => $rows,
			'month'    => $month,
			'products' => $products,
			'ytd'      => array( $ytd['net'], $ytd_l['net'], $end->modify( '-1 day' )->format( 'Y' ) ),
		);
	}

	/* ---------- YouTube ---------- */

	private static function from_youtube( \DateTimeImmutable $start, \DateTimeImmutable $end ) {
		$token = self::yt_token();
		if ( is_wp_error( $token ) ) {
			return $token;
		}
		$tz = wp_timezone();

		// YouTube finishes counting a day about 3 days later. Find the last finished day.
		$today = new \DateTimeImmutable( 'today', $tz );
		$days  = self::yt_report( $token, $today->modify( '-14 days' ), $today->modify( '-1 day' ), 'views', array( 'dimensions' => 'day' ) );
		if ( is_wp_error( $days ) ) {
			return $days;
		}
		$last = '';
		foreach ( $days as $r ) {
			$last = max( $last, (string) $r[0] );
		}
		if ( '' === $last ) {
			return new \WP_Error( 'yt_empty', 'YouTube returned no days with data in the last two weeks.' );
		}
		$last_day = new \DateTimeImmutable( $last, $tz );
		$week_end = $end->modify( '-1 day' );
		$to       = $last_day < $week_end ? $last_day : $week_end; // Inclusive.
		$from     = $to->modify( '-6 days' );

		$fetch = static function ( $a, $b ) use ( $token ) {
			// $b is exclusive here, like every compare() bound; the API wants the last day.
			$rows = self::yt_report( $token, $a, $b->modify( '-1 day' ), self::YT_METRICS );
			if ( is_wp_error( $rows ) ) {
				throw new \RuntimeException( $rows->get_error_message() );
			}
			$r = $rows[0] ?? array_fill( 0, 7, 0 );
			return array(
				'views'   => (int) $r[0],
				'hours'   => (float) $r[1] / 60,
				'subs'    => (int) $r[2] - (int) $r[3],
				'likes'   => (int) $r[4],
				'comments' => (int) $r[5],
				'shares'  => (int) $r[6],
			);
		};
		$build = static fn( $c ) => array(
			self::row( 'views', 'Views', $c['views'] ),
			self::row( 'hours', 'Watch hours', $c['hours'], 'hours' ),
			self::row( 'subs', 'Subscribers (net)', $c['subs'], 'signed' ),
			self::row( 'likes', 'Likes', $c['likes'] ),
			self::row( 'comments', 'Comments', $c['comments'] ),
			self::row( 'shares', 'Shares', $c['shares'] ),
		);
		$rows = $build( self::compare( self::week_ranges( $from, $to->modify( '+1 day' ) ), $fetch ) );

		// The month of the YouTube window, up to the last finished day. If it fails, only the month lines are missing.
		try {
			$m     = self::month_ranges( $from, $to->modify( '+1 day' ) );
			$month = self::month_data( $m, $build( self::compare( $m['ranges'], $fetch ) ) );
		} catch ( \Throwable $e ) {
			$month = null;
		}

		// Top 5 videos in the window, with titles from the Data API (same sign-in).
		$top    = self::yt_report( $token, $from, $to, 'views,estimatedMinutesWatched,subscribersGained', array( 'dimensions' => 'video', 'sort' => '-views', 'maxResults' => 5 ) );
		$videos = array();
		if ( ! is_wp_error( $top ) && $top ) {
			$ids    = array_column( $top, 0 );
			$titles = array();
			$info   = self::yt_get( $token, 'https://www.googleapis.com/youtube/v3/videos', array( 'part' => 'snippet', 'id' => implode( ',', $ids ) ) );
			if ( ! is_wp_error( $info ) ) {
				foreach ( $info['items'] ?? array() as $it ) {
					$titles[ $it['id'] ] = Youtube::clean_title( (string) ( $it['snippet']['title'] ?? '' ) );
				}
			}
			foreach ( $top as $r ) {
				$videos[] = array(
					'title' => $titles[ $r[0] ] ?? $r[0],
					'url'   => 'https://www.youtube.com/watch?v=' . rawurlencode( (string) $r[0] ),
					'views' => (int) $r[1],
					'hours' => (float) $r[2] / 60,
					'subs'  => (int) $r[3],
				);
			}
		}

		// Subscriber total right now, and views this year against the same dates last year.
		$total = null;
		$ch    = self::yt_get( $token, 'https://www.googleapis.com/youtube/v3/channels', array( 'part' => 'statistics', 'mine' => 'true' ) );
		if ( ! is_wp_error( $ch ) && isset( $ch['items'][0]['statistics']['subscriberCount'] ) ) {
			$total = (int) $ch['items'][0]['statistics']['subscriberCount'];
		}
		$jan1  = new \DateTimeImmutable( $to->format( 'Y' ) . '-01-01', $tz );
		$ytd   = self::yt_report( $token, $jan1, $to, 'views' );
		$ytd_l = self::yt_report( $token, $jan1->modify( '-1 year' ), $to->modify( '-1 year' ), 'views' );

		return array(
			'from'   => $from->format( 'Y-m-d' ),
			'to'     => $to->format( 'Y-m-d' ),
			'rows'   => $rows,
			'month'  => $month,
			'videos' => $videos,
			'total'  => $total,
			'ytd'    => ( is_wp_error( $ytd ) || is_wp_error( $ytd_l ) ) ? null : array( (int) ( $ytd[0][0] ?? 0 ), (int) ( $ytd_l[0][0] ?? 0 ), $to->format( 'Y' ) ),
		);
	}

	/** Rows of a YouTube Analytics report for the signed-in channel. Dates are inclusive. */
	private static function yt_report( $token, \DateTimeImmutable $from, \DateTimeImmutable $to, $metrics, $extra = array() ) {
		$res = self::yt_get(
			$token,
			'https://youtubeanalytics.googleapis.com/v2/reports',
			array_merge(
				array(
					'ids'       => 'channel==MINE',
					'startDate' => $from->format( 'Y-m-d' ),
					'endDate'   => $to->format( 'Y-m-d' ),
					'metrics'   => $metrics,
				),
				$extra
			)
		);
		return is_wp_error( $res ) ? $res : (array) ( $res['rows'] ?? array() );
	}

	private static function yt_get( $token, $url, $params ) {
		$res = wp_remote_get(
			add_query_arg( array_map( 'rawurlencode', $params ), $url ),
			array(
				'timeout' => 20,
				'headers' => array( 'Authorization' => 'Bearer ' . $token ),
			)
		);
		if ( is_wp_error( $res ) ) {
			return $res;
		}
		$body = json_decode( wp_remote_retrieve_body( $res ), true );
		$code = wp_remote_retrieve_response_code( $res );
		if ( 200 !== $code ) {
			return new \WP_Error( 'yt_http', 'YouTube answered ' . $code . ': ' . ( $body['error']['message'] ?? 'no details' ) );
		}
		return is_array( $body ) ? $body : array();
	}

	/**
	 * A fresh access token from the YouTube dashboard's sign-in. The dashboard's config files
	 * define the same constant names as WordPress (DB_HOST, DB_NAME, ...), so they are read as
	 * text, never included. The token is cached for 50 minutes and never written back.
	 */
	private static function yt_token() {
		$cached = get_transient( self::TOKEN_CACHE );
		if ( is_string( $cached ) && '' !== $cached ) {
			return $cached;
		}
		$dir  = rtrim( (string) Settings::get( 'report_yt_config' ), '/' );
		$conf = array();
		foreach ( array( 'db.php', 'oauth.php' ) as $file ) {
			$src = is_readable( "{$dir}/{$file}" ) ? file_get_contents( "{$dir}/{$file}" ) : false; // phpcs:ignore WordPress.WP.AlternativeFunctions
			if ( false === $src ) {
				return new \WP_Error( 'yt_config', "Cannot read {$dir}/{$file}. Check the dashboard folder on this email's Campaigns page." );
			}
			preg_match_all( "/define\(\s*'([A-Z_]+)'\s*,\s*'((?:[^'\\\\]|\\\\.)*)'\s*\)/", $src, $m, PREG_SET_ORDER );
			foreach ( $m as $x ) {
				$conf[ $x[1] ] = str_replace( array( "\\'", '\\\\' ), array( "'", '\\' ), $x[2] );
			}
		}
		foreach ( array( 'DB_HOST', 'DB_NAME', 'DB_USER', 'DB_PASS', 'GOOGLE_CLIENT_ID', 'GOOGLE_CLIENT_SECRET' ) as $k ) {
			if ( ! isset( $conf[ $k ] ) ) {
				return new \WP_Error( 'yt_config', "The dashboard config has no {$k}." );
			}
		}
		try {
			$dsn = sprintf( 'mysql:host=%s;port=%s;dbname=%s;charset=utf8mb4', $conf['DB_HOST'], $conf['DB_PORT'] ?? '3306', $conf['DB_NAME'] );
			$pdo = new \PDO( $dsn, $conf['DB_USER'], $conf['DB_PASS'], array( \PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION, \PDO::ATTR_TIMEOUT => 10 ) );
			$row = $pdo->query( 'SELECT refresh_token FROM channels ORDER BY created_at DESC LIMIT 1' )->fetch( \PDO::FETCH_ASSOC );
		} catch ( \Throwable $e ) {
			return new \WP_Error( 'yt_db', 'Cannot read the YouTube dashboard database: ' . $e->getMessage() );
		}
		if ( empty( $row['refresh_token'] ) ) {
			return new \WP_Error( 'yt_signin', 'The YouTube dashboard has no sign-in. Sign in at https://yt.theepicstorm.com.' );
		}
		$res  = wp_remote_post(
			'https://oauth2.googleapis.com/token',
			array(
				'timeout' => 20,
				'body'    => array(
					'client_id'     => $conf['GOOGLE_CLIENT_ID'],
					'client_secret' => $conf['GOOGLE_CLIENT_SECRET'],
					'refresh_token' => $row['refresh_token'],
					'grant_type'    => 'refresh_token',
				),
			)
		);
		$body = is_wp_error( $res ) ? array() : json_decode( wp_remote_retrieve_body( $res ), true );
		if ( empty( $body['access_token'] ) ) {
			if ( 'invalid_grant' === ( $body['error'] ?? '' ) ) {
				return new \WP_Error( 'yt_signin', 'The YouTube sign-in expired. Sign in again at https://yt.theepicstorm.com, and the next report works again.' );
			}
			return new \WP_Error( 'yt_token', 'Could not get a YouTube token: ' . ( is_wp_error( $res ) ? $res->get_error_message() : ( $body['error_description'] ?? $body['error'] ?? 'no details' ) ) );
		}
		set_transient( self::TOKEN_CACHE, $body['access_token'], 50 * MINUTE_IN_SECONDS );
		return $body['access_token'];
	}

	/* ---------- Email ---------- */

	private static function from_email( \DateTimeImmutable $start, \DateTimeImmutable $end ) {
		global $wpdb;
		$subs  = DB::table( 'subscribers' );
		$ev    = DB::table( 'events' );
		$carts = DB::table( 'carts' );
		$camp  = DB::table( 'campaigns' );

		// TES Mailer stores UTC times. A week before its first tracked open has no numbers (n/a, not zero).
		$first = (string) $wpdb->get_var( "SELECT MIN(created_at) FROM {$ev}" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$fn    = static function ( $from, $to ) use ( $wpdb, $subs, $ev, $carts, $first ) {
			$a = self::sql_time( $from, true );
			$b = self::sql_time( $to, true );
			if ( '' === $first || $b <= $first ) {
				return array();
			}
			// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$cart = $wpdb->get_row( $wpdb->prepare( "SELECT COUNT(*) n, COALESCE(SUM(total), 0) total FROM {$carts} WHERE status = 'ordered' AND reminders > 0 AND updated_at >= %s AND updated_at < %s", $a, $b ), ARRAY_A );
			$out  = array(
				'new'      => (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$subs} WHERE status <> 'nonsubscribed' AND created_at >= %s AND created_at < %s", $a, $b ) ),
				'unsubs'   => (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$subs} WHERE unsubscribed_at >= %s AND unsubscribed_at < %s", $a, $b ) ),
				'openers'  => (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(DISTINCT subscriber_id) FROM {$ev} WHERE type = 'open' AND subscriber_id > 0 AND kind <> 'test' AND created_at >= %s AND created_at < %s", $a, $b ) ),
				'clickers' => (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(DISTINCT subscriber_id) FROM {$ev} WHERE type = 'click' AND subscriber_id > 0 AND kind <> 'test' AND created_at >= %s AND created_at < %s", $a, $b ) ),
				'carts'    => (int) $cart['n'],
				'cart_rev' => (float) $cart['total'],
			);
			// phpcs:enable
			if ( $wpdb->last_error ) {
				throw new \RuntimeException( $wpdb->last_error );
			}
			return $out;
		};
		$c = self::compare( self::week_ranges( $start, $end ), $fn );
		if ( ! $c ) {
			return new \WP_Error( 'report_email', 'TES Mailer has no email tracking before ' . $first . ' UTC.' );
		}
		$build = static fn( $c ) => array(
			self::row( 'new', 'New subscribers', $c['new'] ),
			self::row( 'unsubs', 'Unsubscribes', $c['unsubs'], 'int', true ),
			self::row( 'openers', 'People who opened an email', $c['openers'] ),
			self::row( 'clickers', 'People who clicked a link', $c['clickers'] ),
			self::row( 'carts', 'Carts saved by reminders', $c['carts'] ),
			self::row( 'cart_rev', 'Sales from saved carts', $c['cart_rev'], 'money' ),
		);
		$rows  = $build( $c );
		$m     = self::month_ranges( $start, $end );
		$mc    = self::compare( $m['ranges'], $fn );
		$month = $mc ? self::month_data( $m, $build( $mc ) ) : null;

		// Campaigns that started sending this week, with unique open and click rates.
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$sent = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT c.id, c.subject, c.sent,
					(SELECT COUNT(DISTINCT e.subscriber_id) FROM {$ev} e WHERE e.kind = 'campaign' AND e.ref_id = c.id AND e.type = 'open') opens,
					(SELECT COUNT(DISTINCT e.subscriber_id) FROM {$ev} e WHERE e.kind = 'campaign' AND e.ref_id = c.id AND e.type = 'click') clicks
				FROM {$camp} c WHERE c.status = 'sent' AND c.started_at >= %s AND c.started_at < %s ORDER BY c.started_at",
				self::sql_time( $start, true ),
				self::sql_time( $end, true )
			),
			ARRAY_A
		);
		$list = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$subs} WHERE status = 'subscribed' AND inactive_at IS NULL" );
		// phpcs:enable
		$campaigns = array();
		foreach ( (array) $sent as $s ) {
			$n           = max( 1, (int) $s['sent'] );
			$campaigns[] = array(
				'subject' => (string) $s['subject'],
				'sent'    => (int) $s['sent'],
				'open'    => (int) $s['opens'] / $n,
				'click'   => (int) $s['clicks'] / $n,
			);
		}
		return array(
			'rows'      => $rows,
			'month'     => $month,
			'campaigns' => $campaigns,
			'list'      => $list,
		);
	}

	/* ---------- Reviews and mentions ---------- */

	private static function from_site( \DateTimeImmutable $start, \DateTimeImmutable $end ) {
		global $wpdb;
		$seen = Settings::get( 'mentions_enabled' ) ? Mentions::seen() : array();
		// Mention Alerts keeps KEEP_DAYS of history and started on the day of its oldest entry.
		// A range that starts before either has no mention number (n/a), not a false zero.
		$kept = time() - Mentions::KEEP_DAYS * DAY_IN_SECONDS;
		if ( $seen ) {
			$oldest = ( new \DateTimeImmutable( '@' . min( array_map( 'intval', $seen ) ) ) )->setTimezone( wp_timezone() )->setTime( 0, 0 );
			$kept   = max( $kept, $oldest->getTimestamp() );
		}
		$fn    = static function ( $from, $to ) use ( $wpdb, $seen, $kept ) {
			$r   = $wpdb->get_row(
				$wpdb->prepare(
					"SELECT COUNT(*) n, AVG(CAST(m.meta_value AS UNSIGNED)) stars FROM {$wpdb->comments} c LEFT JOIN {$wpdb->commentmeta} m ON m.comment_id = c.comment_ID AND m.meta_key = 'rating' WHERE c.comment_type = 'review' AND c.comment_approved = '1' AND c.comment_date >= %s AND c.comment_date < %s",
					self::sql_time( $from ),
					self::sql_time( $to )
				),
				ARRAY_A
			);
			$out = array(
				'reviews' => (int) $r['n'],
				'stars'   => (float) $r['stars'],
			);
			if ( $seen && $from->getTimestamp() >= $kept ) {
				$a               = $from->getTimestamp();
				$b               = $to->getTimestamp();
				$out['mentions'] = count( array_filter( $seen, static fn( $t ) => (int) $t >= $a && (int) $t < $b ) );
			}
			return $out;
		};
		$build = static function ( $c ) {
			$rows = array( self::row( 'reviews', 'Product reviews', $c['reviews'] ) );
			if ( $c['reviews'][0] > 0 ) {
				$rows[] = self::row( 'stars', 'Average stars', array( $c['stars'][0], $c['reviews'][1] ? $c['stars'][1] : null, $c['reviews'][2] ? $c['stars'][2] : null ), 'stars' );
			}
			if ( isset( $c['mentions'] ) ) {
				$rows[] = self::row( 'mentions', 'Public mentions', $c['mentions'] );
			}
			return $rows;
		};
		$m = self::month_ranges( $start, $end );
		return array(
			'rows'  => $build( self::compare( self::week_ranges( $start, $end ), $fn ) ),
			'month' => self::month_data( $m, $build( self::compare( $m['ranges'], $fn ) ) ),
		);
	}

	/* ------------------------------------------------------------------
	 * Formatting (used by Templates::report)
	 * ------------------------------------------------------------------ */

	/** A row by section and key, or null. */
	public static function find( $d, $section, $key ) {
		foreach ( $d[ $section ]['rows'] ?? array() as $r ) {
			if ( $r['key'] === $key ) {
				return $r;
			}
		}
		return null;
	}

	public static function format( $v, $fmt ) {
		switch ( $fmt ) {
			case 'money':
				return ( $v < 0 ? '-$' : '$' ) . number_format( abs( $v ), 2 );
			case 'money0':
				return ( $v < 0 ? '-$' : '$' ) . number_format( abs( $v ) );
			case 'hours':
				return number_format( $v, $v < 100 ? 1 : 0 );
			case 'signed':
				return ( $v > 0 ? '+' : '' ) . number_format( $v );
			case 'stars':
				return number_format( $v, 1 ) . ' ★';
			case 'pct':
				return number_format( $v * 100, 1 ) . '%';
			case 'short':
				return $v >= 10000 ? number_format( $v / 1000, 1 ) . 'K' : number_format( $v );
			default:
				return number_format( $v );
		}
	}

	/**
	 * The change from $old to $now: arrow text, tone (good, bad, flat), and the old value.
	 * The arrow and the sign carry the meaning, so the color is never the only signal.
	 */
	public static function change( $now, $old, $fmt, $lower = false ) {
		if ( null === $old ) {
			return array( 'text' => 'n/a', 'tone' => 'flat', 'was' => '' );
		}
		$was = 'from ' . self::format( $old, $fmt );
		if ( 'signed' === $fmt || 'stars' === $fmt ) {
			// Net subscribers can be negative and stars are already an average: show the difference, not a percent.
			$diff = $now - $old;
			$text = abs( $diff ) < ( 'stars' === $fmt ? 0.05 : 0.5 ) ? 'Same' : ( $diff > 0 ? '▲ ' : '▼ ' ) . ( 'stars' === $fmt ? number_format( abs( $diff ), 1 ) : number_format( abs( $diff ) ) );
		} elseif ( 0.0 === (float) $old ) {
			$text = $now > 0 ? '▲ New' : 'Same';
			$diff = $now;
		} else {
			$diff = ( $now - $old ) / abs( $old );
			$pct  = (int) round( abs( $diff ) * 100 );
			$text = 0 === $pct ? 'Same' : ( $diff > 0 ? '▲ ' : '▼ ' ) . $pct . '%';
		}
		$tone = 'Same' === $text ? 'flat' : ( ( ( $diff > 0 ) !== $lower ) ? 'good' : 'bad' );
		return array( 'text' => $text, 'tone' => $tone, 'was' => $was );
	}

	private static function subject_change( $r ) {
		$c = self::change( $r['now'], $r['prev'], $r['fmt'], $r['lower'] );
		return 'n/a' === $c['text'] || 'Same' === $c['text'] ? '' : ' ' . str_replace( ' ', '', $c['text'] );
	}

	/** The intro line for the month lines (month_data). */
	public static function month_sentence( $m ) {
		$year = gmdate( 'Y', strtotime( $m['year'][0] ) );
		if ( $m['full'] ) {
			return sprintf( 'Each month line compares all of %s with all of %s and %s %s.', $m['name'], gmdate( 'F', strtotime( $m['prev'][0] ) ), $m['name'], $year );
		}
		return sprintf( 'Each month line compares %s so far (%s) with the same days of %s (%s) and of %s %s.', $m['name'], self::range_label( $m['now'][0], $m['now'][1] ), gmdate( 'F', strtotime( $m['prev'][0] ) ), self::range_label( $m['prev'][0], $m['prev'][1] ), $m['name'], $year );
	}

	/** "Nov 23 – 29" or "Nov 30 – Dec 6". */
	public static function range_label( $from, $to ) {
		$a = strtotime( $from );
		$b = strtotime( $to );
		return gmdate( 'M j', $a ) . ' – ' . ( gmdate( 'm', $a ) === gmdate( 'm', $b ) ? gmdate( 'j', $b ) : gmdate( 'M j', $b ) );
	}
}
