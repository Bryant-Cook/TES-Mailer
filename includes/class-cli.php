<?php
/**
 * WP-CLI commands: wp tes-mailer <command>
 */

namespace TES_Mailer;

defined( 'ABSPATH' ) || exit;

class CLI {

	/**
	 * Run one queue tick. The server crontab calls this every 5 minutes.
	 *
	 * ## EXAMPLES
	 *     wp tes-mailer tick
	 */
	public function tick() {
		update_option( 'tes_mailer_last_cli_tick', time(), false );
		$res = Queue::tick( array( 'cli' => true ) );
		if ( false === $res ) {
			\WP_CLI::log( 'Another tick is running.' );
			return;
		}
		\WP_CLI::log( wp_json_encode( $res ) );
	}

	/**
	 * Build the Weekly Business Report for last week (or another week) and email it.
	 *
	 * ## OPTIONS
	 *
	 * [--dry-run]
	 * : Print the numbers. Send nothing.
	 *
	 * [--test]
	 * : Send with "[TEST]" in the subject. The weekly schedule does not change.
	 *
	 * [--week=<date>]
	 * : Any day (Y-m-d) of the Monday-to-Sunday week to report. Default: last week.
	 *
	 * ## EXAMPLES
	 *     wp tes-mailer report --dry-run
	 *     wp tes-mailer report --test --week=2026-11-23
	 */
	public function report( $args, $assoc ) {
		$o = array(
			'dry_run' => ! empty( $assoc['dry-run'] ),
			'test'    => ! empty( $assoc['test'] ),
			'week'    => $assoc['week'] ?? '',
		);
		$res = Report::run( $o );
		if ( is_wp_error( $res ) ) {
			\WP_CLI::error( $res->get_error_message() );
		}
		\WP_CLI::log( 'Week: ' . $res['start'] . ' to ' . $res['end'] );
		foreach ( array( 'store', 'youtube', 'email', 'site' ) as $sec ) {
			if ( empty( $res[ $sec ] ) ) {
				\WP_CLI::log( strtoupper( $sec ) . ': FAILED or off' );
				continue;
			}
			\WP_CLI::log( strtoupper( $sec ) . ( 'youtube' === $sec ? ' (' . $res[ $sec ]['from'] . ' to ' . $res[ $sec ]['to'] . ')' : '' ) );
			$this->report_rows( $res[ $sec ]['rows'], 'week' );
			$m = $res[ $sec ]['month'] ?? null;
			if ( $m ) {
				\WP_CLI::log( '  Month: ' . $m['now'][0] . ' to ' . $m['now'][1] . ' vs ' . $m['prev'][0] . ' to ' . $m['prev'][1] . ' and ' . $m['year'][0] . ' to ' . $m['year'][1] );
				$this->report_rows( $m['rows'], 'month' );
			}
		}
		foreach ( $res['errors'] as $e ) {
			\WP_CLI::warning( $e );
		}
		\WP_CLI::log( $res['emailed'] ? 'Emailed: ' . $res['emailed'] : 'No email sent.' );
	}

	/** One line per report row: value, change from the period before, change from last year. */
	private function report_rows( $rows, $prev ) {
		foreach ( $rows as $r ) {
			$p = Report::change( $r['now'], $r['prev'], $r['fmt'], $r['lower'] );
			$y = Report::change( $r['now'], $r['year'], $r['fmt'], $r['lower'] );
			\WP_CLI::log( sprintf( '  %-28s %12s | %-5s %-8s %-14s | year %-8s %s', $r['label'], Report::format( $r['now'], $r['fmt'] ), $prev, $p['text'], $p['was'], $y['text'], $y['was'] ) );
		}
	}

	/**
	 * Run Mention Alerts now (Bluesky, YouTube, Google Alerts).
	 *
	 * ## OPTIONS
	 *
	 * [--dry-run]
	 * : List new mentions. Send nothing and change nothing.
	 *
	 * [--days=<n>]
	 * : Look back this many days. Default: the mentions_lookback_days setting.
	 *
	 * [--all]
	 * : Include mentions that were already emailed.
	 *
	 * [--test]
	 * : Send with "[TEST]" in the subject and do not mark anything as sent.
	 *
	 * [--import-seen=<file>]
	 * : Add keys from a JSON file ({"seen": {"key": "time"}}) to the sent list, then stop.
	 *
	 * ## EXAMPLES
	 *     wp tes-mailer mentions --dry-run --days=30
	 *     wp tes-mailer mentions --test --all --days=60
	 */
	public function mentions( $args, $assoc ) {
		if ( ! empty( $assoc['import-seen'] ) ) {
			$data = json_decode( (string) file_get_contents( $assoc['import-seen'] ), true ); // phpcs:ignore WordPress.WP.AlternativeFunctions
			$seen = Mentions::seen();
			foreach ( array_keys( $data['seen'] ?? array() ) as $key ) {
				$seen[ $key ] = $seen[ $key ] ?? time();
			}
			Mentions::save_seen( $seen );
			\WP_CLI::success( count( $seen ) . ' keys in the sent list.' );
			return;
		}
		$o = array(
			'dry_run' => ! empty( $assoc['dry-run'] ),
			'all'     => ! empty( $assoc['all'] ),
			'test'    => ! empty( $assoc['test'] ),
		);
		if ( isset( $assoc['days'] ) ) {
			$o['days'] = (float) $assoc['days'];
		}
		$res = Mentions::run( $o );
		if ( is_wp_error( $res ) ) {
			\WP_CLI::error( $res->get_error_message() );
		}
		foreach ( $res['counts'] as $src => $n ) {
			\WP_CLI::log( sprintf( '%s: %s', Mentions::SOURCES[ $src ], $n < 0 ? 'FAILED' : $n . ' matching' ) );
		}
		foreach ( $res['errors'] as $e ) {
			\WP_CLI::warning( $e );
		}
		\WP_CLI::log( sprintf( 'New mentions: %d', $res['new'] ) );
		if ( $o['dry_run'] ) {
			foreach ( $res['items'] as $m ) {
				\WP_CLI::log( sprintf( '[%s] %s %s | %s | %s', Mentions::SOURCES[ $m['source'] ], wp_date( 'Y-m-d H:i', $m['time'] ), $m['author'], mb_substr( $m['title'] ?: $m['snippet'], 0, 80 ), $m['url'] ) );
			}
		}
		\WP_CLI::log( $res['emailed'] ? 'Emailed: ' . $res['emailed'] : 'No email sent.' );
	}

	/**
	 * Build a newsletter, Year in Storm, weekly recap, or Black Friday Sale draft now.
	 *
	 * ## OPTIONS
	 *
	 * [--period=<YYYY-MM>]
	 * : Month the newsletter is for (or year for --yearly). Default: next month.
	 *
	 * [--yearly]
	 * : Build the annual "Year in Storm" wrap-up (Top 5 videos of the year).
	 *
	 * [--sale]
	 * : Build a Black Friday / Holiday Sale draft (25% off with STORM25SAVE).
	 *
	 * [--sleeves]
	 * : Build the four quarterly Sleeve Report drafts for a year (--period=YYYY, default next year).
	 *
	 * [--invite]
	 * : Create the one-time "choose your emails" invite draft for every subscriber.
	 *
	 * [--weekly]
	 * : Build the weekly video recap (--period=YYYY-MM-DD send date, default the next one).
	 *
	 * [--force]
	 * : Rebuild the draft even if one exists.
	 */
	public function generate( $args, $assoc ) {
		if ( isset( $assoc['invite'] ) ) {
			$id = Generator::create_invite_draft();
			$c  = Campaigns::get( $id );
			\WP_CLI::success( sprintf( 'Invite Campaign %d (%s): %s', $id, $c->status, $c->subject ) );
			return;
		}
		if ( isset( $assoc['weekly'] ) ) {
			$date = $assoc['period'] ?? Generator::next_weekly_date();
			$res  = Generator::generate_weekly( $date, isset( $assoc['force'] ) );
			if ( is_wp_error( $res ) ) {
				\WP_CLI::error( $res->get_error_message() );
			}
			$c = Campaigns::get( $res );
			\WP_CLI::success( sprintf( 'Weekly recap Campaign %d (%s) sends %s: %s', $res, $c->status, Campaigns::utc_to_local( $c->scheduled_at ), $c->subject ) );
			\WP_CLI::log( 'Preheader: ' . $c->preheader );
			foreach ( $c->d['videos'] ?? array() as $v ) {
				\WP_CLI::log( sprintf( '%s | %s | deck: %s | guide: %s', $v['published'], $v['title'], $v['deck'] ?: '-', $v['guide_id'] ? get_the_title( $v['guide_id'] ) : '-' ) );
			}
			\WP_CLI::log( 'Review: ' . ( $c->d['review_id'] ? ( Reviews::quote( $c->d['review_id'] )['product'] ?? '-' ) : 'none' ) );
			return;
		}
		if ( isset( $assoc['sleeves'] ) ) {
			$year = (int) ( $assoc['period'] ?? ( (int) wp_date( 'Y' ) + 1 ) );
			for ( $q = 1; $q <= 4; $q++ ) {
				$res = Generator::generate_sleeves( $year, $q, false, isset( $assoc['force'] ) );
				if ( is_wp_error( $res ) ) {
					\WP_CLI::warning( "Q{$q}: " . $res->get_error_message() );
					continue;
				}
				$c = Campaigns::get( $res );
				\WP_CLI::log( sprintf( 'Q%d campaign %d (%s) sends %s: %s', $q, $res, $c->status, Campaigns::utc_to_local( $c->scheduled_at ), Campaigns::subject( $c ) ) );
			}
			return;
		}
		if ( isset( $assoc['sale'] ) ) {
			$id = Generator::create_sale_draft();
			$c  = Campaigns::get( $id );
			\WP_CLI::success( sprintf( 'Sale Campaign %d (%s): %s', $id, $c->status, $c->subject ) );
			return;
		}
		if ( isset( $assoc['yearly'] ) ) {
			$year = $assoc['period'] ?? wp_date( 'Y' );
			$res  = Generator::generate_yearly( $year, isset( $assoc['force'] ) );
			if ( is_wp_error( $res ) ) {
				\WP_CLI::error( $res->get_error_message() );
			}
			$c = Campaigns::get( $res );
			\WP_CLI::success( sprintf( 'Year in Storm Campaign %d (%s): %s', $res, $c->status, $c->subject ) );
			foreach ( $c->d['videos'] ?? array() as $i => $v ) {
				\WP_CLI::log( sprintf( '#%d %s | %s views | deck: %s | guide: %s', $i + 1, $v['title'], number_format( $v['views'] ), $v['deck'] ?: '-', $v['guide_id'] ? get_the_title( $v['guide_id'] ) : '-' ) );
			}
			return;
		}
		$period = $assoc['period'] ?? Generator::next_period();
		$res    = Generator::generate( $period, isset( $assoc['force'] ) );
		if ( is_wp_error( $res ) ) {
			\WP_CLI::error( $res->get_error_message() );
		}
		$c = Campaigns::get( $res );
		\WP_CLI::success( sprintf( 'Campaign %d (%s): %s', $res, $c->status, $c->subject ) );
		foreach ( $c->d['videos'] ?? array() as $i => $v ) {
			\WP_CLI::log( sprintf( '#%d %s | %s views | deck: %s | guide: %s', $i + 1, $v['title'], number_format( $v['views'] ), $v['deck'] ?: '-', $v['guide_id'] ? get_the_title( $v['guide_id'] ) : '-' ) );
		}
	}

	/**
	 * Import a Mailchimp export CSV.
	 *
	 * ## OPTIONS
	 *
	 * <file>
	 * : Path to the CSV.
	 *
	 * [--status=<status>]
	 * : subscribed, unsubscribed, cleaned, or nonsubscribed. Default: guessed from the file name.
	 */
	public function import( $args, $assoc ) {
		$status = $assoc['status'] ?? Importer::status_from_filename( $args[0] );
		if ( ! $status ) {
			\WP_CLI::error( 'Pass --status, the file name does not say.' );
		}
		$res = Importer::import( $args[0], $status );
		if ( is_wp_error( $res ) ) {
			\WP_CLI::error( $res->get_error_message() );
		}
		\WP_CLI::success( sprintf( '%s: %d added, %d updated, %d skipped.', $status, $res['added'], $res['updated'], $res['skipped'] ) );
	}

	/**
	 * Send a test email.
	 *
	 * ## OPTIONS
	 *
	 * <what>
	 * : A campaign ID, or welcome, abandoned, post_purchase, review_reward, wc.
	 *
	 * [--to=<email>]
	 * : Recipient. Default: the test address in settings.
	 *
	 * [--email=<id>]
	 * : WooCommerce email for the wc test: new_order, customer_processing_order, customer_completed_order (default), customer_invoice, customer_refunded_order, customer_note.
	 *
	 * [--note=<text>]
	 * : Note text for the customer_note test. Default: a sample "Your order has shipped" note.
	 *
	 * [--order=<id>]
	 * : Order to use for the wc test.
	 *
	 * [--save=<file>]
	 * : Write the HTML to a file instead of sending.
	 */
	public function test( $args, $assoc ) {
		$to   = $assoc['to'] ?? Settings::get( 'test_email' );
		$what = $args[0];
		$sub  = Subscribers::get_by_email( $to ) ?: (object) array( 'id' => 0, 'email' => $to, 'first_name' => 'Bryant', 'token' => str_repeat( '0', 32 ), 'coupon_code' => '' );

		if ( is_numeric( $what ) ) {
			$c = Campaigns::get( (int) $what );
			if ( ! $c ) {
				\WP_CLI::error( 'No campaign with that ID.' );
			}
			$subject = '[TEST] ' . Templates::personalize_text( Campaigns::subject( $c ), $sub );
			$html    = Templates::personalize( Campaigns::render( $c ), $sub );
		} elseif ( 'welcome' === $what ) {
			$subject = '[TEST] ' . Settings::get( 'welcome_subject' );
			$html    = Templates::personalize( Templates::welcome( $sub, 'STORM-TEST01' ), $sub );
		} elseif ( 'prefs_link' === $what ) {
			$subject = '[TEST] Your email preferences link for The EPIC Storm';
			$html    = Templates::personalize( Templates::prefs_link(), $sub );
		} elseif ( 'coupon_reminder' === $what ) {
			$subject = '[TEST] ' . Templates::personalize_text( Settings::get( 'coupon_reminder_subject' ), $sub );
			$html    = Templates::personalize( Templates::coupon_reminder( $sub, 'STORM-TEST01', time() + 5 * DAY_IN_SECONDS ), $sub );
		} elseif ( 'guide_update' === $what ) {
			$guides  = Products::best_sellers( Settings::get( 'guides_category' ), 1 );
			$pid     = $guides ? $guides[0] : 255182;
			$items   = array( array( 'product_id' => $pid, 'version' => wp_date( 'F Y' ) ) );
			$subject = '[TEST] ' . Templates::personalize_text( Templates::guide_update_subject( $items ), $sub );
			$html    = Templates::personalize( Templates::guide_update( $items, $to ), $sub );
		} elseif ( 'abandoned' === $what ) {
			$items = array();
			foreach ( Products::best_sellers( Settings::get( 'guides_category' ), 2 ) as $pid ) {
				$items[] = array( 'product_id' => $pid, 'variation_id' => 0, 'quantity' => 1, 'variation' => array() );
			}
			$cart    = (object) array( 'items' => wp_json_encode( $items ), 'token' => str_repeat( '0', 32 ) );
			$subject = '[TEST] ' . Settings::get( 'abandoned_subject1' );
			$html    = Templates::personalize( Templates::abandoned( $cart, 1 ), $sub );
		} elseif ( 'review_reward' === $what ) {
			$subject = '[TEST] ' . Templates::personalize_text( Settings::get( 'review_reward_subject' ), $sub );
			$html    = Templates::personalize( Templates::review_reward( array( 'code' => 'THANKS-TEST01', 'expires' => time() + (int) Settings::get( 'review_reward_days' ) * DAY_IN_SECONDS ) ), $sub );
		} elseif ( 'winback' === $what ) {
			$subject = '[TEST] ' . Templates::personalize_text( Settings::get( 'winback_subject' ), $sub );
			$html    = Templates::personalize( Templates::winback_auto(), $sub );
		} elseif ( 'post_purchase' === $what ) {
			// Sample products and practice links, so a test can never post a review for a real customer.
			$subject = '[TEST] ' . Templates::personalize_text( Reviews::request_subject( Settings::get( 'post_purchase_subject' ) ), $sub );
			$html    = Templates::personalize( Reviews::sample( array( Templates::class, 'post_purchase' ) ), $sub );
		} elseif ( 'wc' === $what ) {
			$order = wc_get_order( (int) ( $assoc['order'] ?? 0 ) );
			if ( ! $order ) {
				$ids   = wc_get_orders( array( 'limit' => 1, 'status' => array( 'completed' ), 'return' => 'ids' ) );
				$order = $ids ? wc_get_order( $ids[0] ) : null;
			}
			if ( ! $order ) {
				\WP_CLI::error( 'No order found.' );
			}
			if ( 'wc' === $what ) {
				if ( ! has_filter( 'woocommerce_email_styles', array( WC_Emails::class, 'styles' ) ) ) {
					WC_Emails::hooks(); // Preview the TES design even while it is switched off.
				}
				// --email picks the WooCommerce email: new_order (the store owner's copy), customer_processing_order,
				// customer_completed_order (default), customer_invoice, customer_refunded_order, ...
				$id     = sanitize_key( $assoc['email'] ?? 'customer_completed_order' );
				$email  = null;
				foreach ( WC()->mailer()->get_emails() as $candidate ) {
					if ( $candidate->id === $id ) {
						$email = $candidate;
					}
				}
				if ( ! $email ) {
					\WP_CLI::error( 'Unknown WooCommerce email: ' . $id . '. Try new_order or customer_completed_order.' );
				}
				$email->object          = $order;
				$email->recipient       = $to;
				if ( 'customer_note' === $id ) {
					// A real send gets the note from the order screen. Use --note, or a sample shipping note.
					$email->customer_note = wp_kses_post( $assoc['note'] ?? 'Your order has shipped: 9400 1000 0000 0000 0000 00' );
				}
				$email->placeholders['{order_number}'] = $order->get_order_number();
				$email->placeholders['{order_date}']   = wc_format_datetime( $order->get_date_created() );
				$subject                = '[TEST] ' . $email->get_subject();
				// Same steps as a real send: WooCommerce inlines the CSS, then the woocommerce_mail_content
				// filter adds the dark-mode locks and Gmail fixes (Templates::color_modes).
				$html                   = apply_filters( 'woocommerce_mail_content', $email->style_inline( $email->get_content_html() ) );
			}
		} else {
			\WP_CLI::error( 'Unknown test type.' );
		}

		$html = Tracking::wrap( $html, 'test', 0, 0, 'test-' . $what ); // UTM tags only; tests are never counted.

		if ( isset( $assoc['save'] ) ) {
			file_put_contents( $assoc['save'], $html ); // phpcs:ignore WordPress.WP.AlternativeFunctions
			\WP_CLI::success( 'Saved ' . strlen( $html ) . ' bytes to ' . $assoc['save'] );
			return;
		}
		$res = Mailer::send( $to, $subject, $html, array( 'one_click_url' => Subscribers::one_click_url( $sub ) ) );
		if ( is_wp_error( $res ) ) {
			\WP_CLI::error( $res->get_error_message() );
		}
		\WP_CLI::success( 'Sent to ' . $to );
	}

	/**
	 * Print the raw signed message (headers and body) for a test, without sending.
	 *
	 * ## OPTIONS
	 *
	 * [--to=<email>]
	 * : Recipient address in the headers.
	 *
	 * [--force-dkim]
	 * : Sign even before the DNS record is live (for testing the signature).
	 */
	public function raw( $args, $assoc ) {
		$m = Mailer::build( $assoc['to'] ?? Settings::get( 'test_email' ), 'DKIM check', '<p>DKIM check</p>', array( 'one_click_url' => home_url( '/' ) ) );
		if ( isset( $assoc['force-dkim'] ) ) {
			Dkim::sign( $m, true );
		}
		$m->preSend();
		echo $m->getSentMIMEMessage(); // phpcs:ignore WordPress.Security.EscapeOutput
	}

	/** Show counts, queue status, and DNS checks. */
	public function status() {
		\WP_CLI::log( 'Subscribers: ' . wp_json_encode( Subscribers::counts() ) );
		\WP_CLI::log( 'Queued: ' . Queue::pending_count() . ' | Sent last hour: ' . Queue::sent_last_hour() . ' / ' . Settings::get( 'per_hour' ) );
		foreach ( Dkim::report() as $k => $r ) {
			\WP_CLI::log( strtoupper( $k ) . ': ' . ( $r['ok'] ? 'OK' : 'NEEDS FIX' ) . ' | ' . $r['name'] );
		}
	}

	/**
	 * Sync campaign sends to "The EPIC Storm" Google Calendar now.
	 * The 5-minute tick does this by itself. Use this command to test the credentials.
	 *
	 * ## OPTIONS
	 *
	 * [--force]
	 * : Rewrite every event, even when nothing changed.
	 *
	 * ## EXAMPLES
	 *     wp tes-mailer calendar
	 *     wp tes-mailer calendar --force
	 */
	public function calendar( $args, $assoc ) {
		try {
			$res = Calendar::sync( ! empty( $assoc['force'] ) );
		} catch ( \Throwable $e ) {
			\WP_CLI::error( $e->getMessage() );
		}
		update_option( Calendar::LAST, time(), false );
		\WP_CLI::success( wp_json_encode( $res ) );
	}

	/**
	 * Approve or deny one item. The Mac's red card buttons run this (~/bin/alert_action).
	 *
	 * A denied campaign loses its send time and keeps its draft. A denied review goes to the trash.
	 *
	 * ## OPTIONS
	 *
	 * <type>
	 * : campaign or review.
	 *
	 * <id>
	 * : Campaign ID or comment ID.
	 *
	 * <choice>
	 * : approve or deny.
	 *
	 * ## EXAMPLES
	 *     wp tes-mailer decide campaign 25 approve
	 *     wp tes-mailer decide review 812 deny
	 */
	public function decide( $args ) {
		list( $type, $id, $choice ) = $args;
		$id = (int) $id;
		if ( ! in_array( $choice, array( 'approve', 'deny' ), true ) || ! in_array( $type, array( 'campaign', 'review' ), true ) ) {
			\WP_CLI::error( 'Use: decide campaign|review <id> approve|deny' );
		}
		if ( 'campaign' === $type ) {
			$c = Campaigns::get( $id );
			if ( ! $c ) {
				\WP_CLI::error( 'That campaign no longer exists.' );
			}
			if ( 'review' !== $c->status ) {
				$already = 'approve' === $choice && in_array( $c->status, array( 'scheduled', 'sending', 'sent' ), true );
				$already ? \WP_CLI::success( 'It was already approved.' ) : \WP_CLI::error( 'Its status is "' . $c->status . '" now. Open it to change it.' );
				return;
			}
			if ( 'deny' === $choice ) {
				if ( ! Campaigns::update( $id, array( 'scheduled_at' => null ) ) ) {
					\WP_CLI::error( 'The website did not save it. Try again.' );
				}
				\WP_CLI::success( 'Denied. It will not send. The draft is still in TES Mailer.' );
				return;
			}
			if ( ! $c->scheduled_at || strtotime( $c->scheduled_at . ' UTC' ) <= time() ) {
				\WP_CLI::error( 'Its send time passed. Open it to pick a new time.' );
			}
			Campaigns::schedule( $id, $c->scheduled_at );
			$c = Campaigns::get( $id );
			'scheduled' === $c->status ? \WP_CLI::success( 'Approved. It sends ' . Campaigns::utc_to_local( $c->scheduled_at ) . '.' ) : \WP_CLI::error( 'The website did not save it. Try again.' );
			return;
		}
		$r = get_comment( $id );
		if ( ! $r || 'review' !== $r->comment_type ) {
			\WP_CLI::error( 'That review no longer exists.' );
		}
		if ( '0' !== (string) $r->comment_approved ) {
			$same = ( 'approve' === $choice ) === ( '1' === (string) $r->comment_approved );
			$same ? \WP_CLI::success( 'It was already done.' ) : \WP_CLI::error( 'Someone already handled this review. Open it to change it.' );
			return;
		}
		$ok = 'approve' === $choice ? wp_set_comment_status( $id, 'approve' ) : wp_trash_comment( $id );
		if ( ! $ok ) {
			\WP_CLI::error( 'The website did not save it. Try again.' );
		}
		if ( 'approve' === $choice ) {
			Reviews::purge_product( (int) $r->comment_post_ID );
		}
		\WP_CLI::success( 'approve' === $choice ? 'The review is published.' : 'The review is in the trash.' );
	}

	/** Print the DNS records to add in Cloudflare. */
	public function dns() {
		foreach ( Dkim::report() as $k => $r ) {
			\WP_CLI::log( strtoupper( $k ) . ' (TXT) ' . $r['name'] );
			\WP_CLI::log( '  ' . $r['suggest'] );
		}
	}
}
