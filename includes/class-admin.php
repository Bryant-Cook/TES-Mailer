<?php
/**
 * WP Admin screens: Dashboard, Campaigns, Subscribers, Carts, Settings.
 * Every form posts to admin-post.php with a nonce and a capability check.
 */

namespace TES_Mailer;

defined( 'ABSPATH' ) || exit;

class Admin {

	const CAP = 'manage_options';

	public static function hooks() {
		add_action( 'admin_menu', array( __CLASS__, 'menu' ) );
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'assets' ) );
		foreach ( array( 'save_campaign', 'preview', 'save_trigger', 'preview_trigger', 'sub_action', 'add_sub', 'import', 'export', 'settings', 'generate', 'generate_yearly', 'run', 'new_campaign', 'new_sale' ) as $a ) {
			add_action( 'admin_post_tes_mailer_' . $a, array( __CLASS__, 'handle_' . $a ) );
		}
	}

	public static function menu() {
		add_menu_page( 'TES Mailer', 'TES Mailer', self::CAP, 'tes-mailer', array( __CLASS__, 'page_dashboard' ), 'dashicons-email-alt', 56 );
		add_submenu_page( 'tes-mailer', 'Dashboard', 'Dashboard', self::CAP, 'tes-mailer', array( __CLASS__, 'page_dashboard' ) );
		add_submenu_page( 'tes-mailer', 'Campaigns', 'Campaigns', self::CAP, 'tes-mailer-campaigns', array( __CLASS__, 'page_campaigns' ) );
		add_submenu_page( 'tes-mailer', 'Subscribers', 'Subscribers', self::CAP, 'tes-mailer-subscribers', array( __CLASS__, 'page_subscribers' ) );
		add_submenu_page( 'tes-mailer', 'Abandoned Carts', 'Abandoned Carts', self::CAP, 'tes-mailer-carts', array( __CLASS__, 'page_carts' ) );
		add_submenu_page( 'tes-mailer', 'Settings', 'Settings', self::CAP, 'tes-mailer-settings', array( __CLASS__, 'page_settings' ) );
	}

	public static function assets( $hook ) {
		if ( false === strpos( $hook, 'tes-mailer' ) ) {
			return;
		}
		wp_enqueue_style( 'tes-mailer-admin', TES_MAILER_URL . 'assets/css/admin.css', array(), TES_MAILER_VERSION . '.' . filemtime( TES_MAILER_DIR . 'assets/css/admin.css' ) );
	}

	/* ------------------------------------------------------------------
	 * Helpers
	 * ------------------------------------------------------------------ */

	private static function guard( $action ) {
		if ( ! current_user_can( self::CAP ) ) {
			wp_die( 'Not allowed.' );
		}
		check_admin_referer( 'tes_mailer_' . $action );
	}

	private static function back( $page, $args = array() ) {
		wp_safe_redirect( add_query_arg( $args, admin_url( 'admin.php?page=' . $page ) ) );
		exit;
	}

	private static function post_url( $action ) {
		return esc_url( admin_url( 'admin-post.php' ) );
	}

	private static function hidden( $action ) {
		echo '<input type="hidden" name="action" value="tes_mailer_' . esc_attr( $action ) . '">';
		wp_nonce_field( 'tes_mailer_' . $action );
	}

	private static function notice() {
		$msg = sanitize_text_field( wp_unslash( $_GET['tes_msg'] ?? '' ) ); // phpcs:ignore WordPress.Security.NonceVerification
		$err = ! empty( $_GET['tes_err'] ); // phpcs:ignore WordPress.Security.NonceVerification
		if ( $msg ) {
			echo '<div class="notice notice-' . ( $err ? 'error' : 'success' ) . ' is-dismissible"><p>' . esc_html( $msg ) . '</p></div>';
		}
	}

	private static function status_badge( $status ) {
		return '<span class="tes-badge tes-badge--' . esc_attr( $status ) . '">' . esc_html( ucfirst( $status ) ) . '</span>';
	}

	/* ------------------------------------------------------------------
	 * Dashboard
	 * ------------------------------------------------------------------ */

	public static function page_dashboard() {
		$counts   = Subscribers::counts();
		$new30    = Subscribers::count_new_since( gmdate( 'Y-m-d H:i:s', time() - 30 * DAY_IN_SECONDS ) );
		$last_cli = (int) get_option( 'tes_mailer_last_cli_tick', 0 );
		$next     = Campaigns::get_by_period( Generator::next_period() );
		$dns      = Dkim::report();
		echo '<div class="wrap tes-admin"><h1>TES Mailer</h1>';
		self::notice();

		echo '<section class="tes-cards">';
		$cards = array(
			'Subscribed'             => number_format( $counts['subscribed'] ),
			'Inactive (no campaigns)' => number_format( $counts['inactive'] ),
			'New in 30 days'         => number_format( $new30 ),
			'Unsubscribed / cleaned' => number_format( $counts['unsubscribed'] + $counts['cleaned'] ),
			'Queued emails'          => number_format( Queue::pending_count() ),
			'Sent in last hour'      => Queue::sent_last_hour() . ' / ' . (int) Settings::get( 'per_hour' ),
		);
		foreach ( $cards as $label => $value ) {
			echo '<div class="tes-card"><p class="tes-card-value">' . esc_html( $value ) . '</p><p class="tes-card-label">' . esc_html( $label ) . '</p></div>';
		}
		echo '</section>';

		echo '<h2>Next newsletter</h2>';
		if ( $next ) {
			echo '<p>' . self::status_badge( $next->status ) . ' <strong>' . esc_html( $next->subject ) . '</strong> · sends ' . esc_html( Campaigns::utc_to_local( $next->scheduled_at ) ) . ' · <a href="' . esc_url( admin_url( 'admin.php?page=tes-mailer-campaigns&action=edit&id=' . $next->id ) ) . '">Review and edit</a></p>'; // phpcs:ignore WordPress.Security.EscapeOutput
		} else {
			echo '<p>The draft builds automatically on day ' . (int) Settings::get( 'newsletter_gen_day' ) . ' of the month. You can build it now.</p>';
		}
		echo '<form method="post" action="' . self::post_url( 'generate' ) . '" class="tes-inline">'; // phpcs:ignore WordPress.Security.EscapeOutput
		self::hidden( 'generate' );
		submit_button( $next ? 'Rebuild next newsletter from YouTube' : 'Build next newsletter now', 'secondary', 'submit', false );
		echo '</form> ';
		echo '<form method="post" action="' . self::post_url( 'run' ) . '" class="tes-inline">'; // phpcs:ignore WordPress.Security.EscapeOutput
		self::hidden( 'run' );
		submit_button( 'Run the send queue now', 'secondary', 'submit', false );
		echo '</form>';

		echo '<h2>Automated emails, last 30 days</h2><table class="widefat striped tes-table"><thead><tr><th>Email</th><th>Sent</th><th>Opened</th><th>Clicked</th><th>Orders</th><th>Revenue</th></tr></thead><tbody>';
		foreach ( array(
			'welcome'         => 'Welcome + 10% code',
			'coupon_reminder' => 'Welcome code reminder (Day 25)',
			'abandoned'       => 'Abandoned checkout',
			'post_purchase'   => 'Review request',
			'review_reward'   => 'Review thank-you code',
			'winback'         => 'Still want these?',
			'guide_update'    => 'Sideboard guide update',
		) as $kind => $label ) {
			$st = Tracking::stats( $kind );
			echo '<tr><td>' . esc_html( $label ) . '</td><td>' . (int) $st['sent'] . '</td><td>' . esc_html( $st['opens'] . ' (' . Tracking::pct( $st['opens'], $st['sent'] ) . ')' ) . '</td><td>' . esc_html( $st['clicks'] . ' (' . Tracking::pct( $st['clicks'], $st['sent'] ) . ')' ) . '</td><td>' . (int) $st['orders'] . '</td><td>' . esc_html( wp_strip_all_tags( wc_price( $st['revenue'] ) ) ) . '</td></tr>';
		}
		echo '</tbody></table><p class="description">Opens are approximate: Apple Mail loads images for privacy, so opens read high. Clicks and orders are reliable.</p>';

		echo '<h2>Sending health</h2><table class="widefat striped tes-table"><thead><tr><th>Check</th><th>Status</th><th>Record name</th><th>Value to set in Cloudflare DNS (TXT)</th></tr></thead><tbody>';
		foreach ( $dns as $key => $r ) {
			echo '<tr><td>' . esc_html( strtoupper( $key ) ) . '</td><td>' . ( $r['ok'] ? '<span class="tes-ok">✔ OK</span>' : '<span class="tes-bad">✖ Needs fix</span>' ) . '<br><small>' . esc_html( $r['note'] ) . '</small></td><td><code>' . esc_html( $r['name'] ) . '</code></td><td><textarea readonly rows="3" class="large-text code">' . esc_textarea( $r['suggest'] ) . '</textarea>' . ( $r['found'] ? '<small>Now: <code>' . esc_html( $r['found'] ) . '</code></small>' : '' ) . '</td></tr>';
		}
		echo '</tbody></table>';
		echo '<p>Server cron: ' . ( $last_cli && time() - $last_cli < 900 ? '<span class="tes-ok">✔ last run ' . esc_html( human_time_diff( $last_cli ) ) . ' ago</span>' : '<span class="tes-bad">✖ not running. WP-Cron is the backup.</span>' ) . ' · Bounce mailbox: ' . ( Bounces::enabled() ? '<span class="tes-ok">✔ on</span>' : 'off' ) . '</p>'; // phpcs:ignore WordPress.Security.EscapeOutput

		global $wpdb;
		$fails = $wpdb->get_results( 'SELECT kind, email, error, send_after FROM ' . DB::table( 'queue' ) . " WHERE status = 'failed' ORDER BY id DESC LIMIT 10" );
		if ( $fails ) {
			echo '<h2>Recent failures</h2><table class="widefat striped"><thead><tr><th>Kind</th><th>Email</th><th>Error</th></tr></thead><tbody>';
			foreach ( $fails as $f ) {
				echo '<tr><td>' . esc_html( $f->kind ) . '</td><td>' . esc_html( $f->email ) . '</td><td>' . esc_html( $f->error ) . '</td></tr>';
			}
			echo '</tbody></table>';
		}
		echo '</div>';
	}

	public static function handle_generate() {
		self::guard( 'generate' );
		$res = Generator::generate( Generator::next_period(), true );
		if ( is_wp_error( $res ) ) {
			self::back( 'tes-mailer', array( 'tes_msg' => $res->get_error_message(), 'tes_err' => 1 ) );
		}
		wp_safe_redirect( admin_url( 'admin.php?page=tes-mailer-campaigns&action=edit&id=' . $res . '&tes_msg=' . rawurlencode( 'Draft built from YouTube.' ) ) );
		exit;
	}

	public static function handle_run() {
		self::guard( 'run' );
		$res = Queue::tick( array( 'max_seconds' => 25 ) );
		self::back( 'tes-mailer', array( 'tes_msg' => false === $res ? 'A queue run is already in progress.' : sprintf( 'Queue run: %d sent, %d failed, %d skipped.', $res['sent'], $res['failed'], $res['skipped'] ) ) );
	}

	/** Stat cards plus top links for one campaign. */
	private static function stats_cards( $st ) {
		echo '<section class="tes-cards">';
		$cards = array(
			'Opened (approx.)' => $st['opens'] . ' · ' . Tracking::pct( $st['opens'], $st['sent'] ),
			'Clicked'          => $st['clicks'] . ' · ' . Tracking::pct( $st['clicks'], $st['sent'] ),
			'Orders'           => (string) $st['orders'],
			'Revenue'          => wp_strip_all_tags( wc_price( $st['revenue'] ) ),
		);
		foreach ( $cards as $label => $value ) {
			echo '<div class="tes-card"><p class="tes-card-value">' . esc_html( $value ) . '</p><p class="tes-card-label">' . esc_html( $label ) . '</p></div>';
		}
		echo '</section>';
		if ( $st['links'] ) {
			echo '<p><strong>Top links:</strong></p><ol>';
			foreach ( $st['links'] as $l ) {
				echo '<li>' . esc_html( remove_query_arg( array( 'utm_source', 'utm_medium', 'utm_campaign' ), $l->url ) ) . ' (' . (int) $l->n . ')</li>';
			}
			echo '</ol>';
		}
	}

	/* ------------------------------------------------------------------
	 * Campaigns
	 * ------------------------------------------------------------------ */

	/** "Off: Sales and deals, Checkout reminders" under a subscriber's status badge. */
	private static function optouts_note( $r ) {
		$off = Subscribers::optouts( $r );
		if ( ! $off || 'unsubscribed' === $r->status ) {
			return '';
		}
		$labels = array_map( static fn( $k ) => Subscribers::TOPICS[ $k ]['label'], $off );
		return '<br><small>Off: ' . esc_html( implode( ', ', $labels ) ) . '</small>';
	}

	/** Opt-in topics this person turned on, for the subscriber list. */
	private static function optins_note( $r ) {
		$on = Subscribers::optins( $r );
		if ( ! $on ) {
			return '';
		}
		$labels = array_map( static fn( $k ) => Subscribers::TOPICS[ $k ]['label'], $on );
		return '<br><small>On: ' . esc_html( implode( ', ', $labels ) ) . '</small>';
	}

	private static function type_label( $type ) {
		return Campaigns::type_label( $type );
	}

	public static function page_campaigns() {
		$action = sanitize_key( $_GET['action'] ?? '' ); // phpcs:ignore WordPress.Security.NonceVerification
		if ( 'edit' === $action ) {
			self::campaign_editor( Campaigns::get( absint( $_GET['id'] ?? 0 ) ) ); // phpcs:ignore WordPress.Security.NonceVerification
			return;
		}
		if ( 'trigger' === $action ) {
			self::trigger_editor( sanitize_key( $_GET['trigger'] ?? '' ) ); // phpcs:ignore WordPress.Security.NonceVerification
			return;
		}
		echo '<div class="wrap tes-admin"><h1 class="wp-heading-inline">Campaigns</h1> ';
		echo '<form method="post" action="' . self::post_url( 'new_campaign' ) . '" class="tes-inline">'; // phpcs:ignore WordPress.Security.EscapeOutput
		self::hidden( 'new_campaign' );
		echo '<button class="page-title-action">New announcement</button></form> ';
		echo '<form method="post" action="' . self::post_url( 'new_sale' ) . '" class="tes-inline">'; // phpcs:ignore WordPress.Security.EscapeOutput
		self::hidden( 'new_sale' );
		echo '<button class="page-title-action">New Black Friday / Sale</button></form> ';
		echo '<form method="post" action="' . self::post_url( 'generate_yearly' ) . '" class="tes-inline">'; // phpcs:ignore WordPress.Security.EscapeOutput
		self::hidden( 'generate_yearly' );
		echo '<button class="page-title-action">Build Year in Storm recap</button></form>';
		self::notice();
		echo '<table class="widefat striped tes-table"><thead><tr><th>Subject</th><th>Type</th><th>Status</th><th>Send time</th><th>Sent</th><th>Opened</th><th>Clicked</th><th>Orders</th><th>Revenue</th></tr></thead><tbody>';
		foreach ( Campaigns::all() as $c ) {
			$url = admin_url( 'admin.php?page=tes-mailer-campaigns&action=edit&id=' . $c->id );
			echo '<tr><td><a href="' . esc_url( $url ) . '"><strong>' . esc_html( Campaigns::subject( $c ) ?: '(no subject)' ) . '</strong></a></td><td>' . esc_html( self::type_label( $c->type ) ) . '</td><td>' . self::status_badge( $c->status ) . '</td><td>' . esc_html( Campaigns::utc_to_local( $c->started_at ?: $c->scheduled_at ) ) . '</td><td>' . esc_html( $c->total ? "{$c->sent} / {$c->total}" . ( $c->failed ? " ({$c->failed} failed)" : '' ) : '-' ) . '</td>'; // phpcs:ignore WordPress.Security.EscapeOutput
			if ( $c->total ) {
				// Same numbers as the Triggers table, for this one campaign.
				$st = Tracking::stats( 'campaign', (int) $c->id );
				echo '<td>' . esc_html( $st['opens'] . ' (' . Tracking::pct( $st['opens'], $st['sent'] ) . ')' ) . '</td>';
				echo '<td>' . esc_html( $st['clicks'] . ' (' . Tracking::pct( $st['clicks'], $st['sent'] ) . ')' ) . '</td>';
				echo '<td>' . (int) $st['orders'] . '</td>';
				echo '<td>' . esc_html( wp_strip_all_tags( wc_price( $st['revenue'] ) ) ) . '</td>';
			} else {
				echo '<td colspan="4"><em>Not sent yet</em></td>';
			}
			echo '</tr>';
		}
		echo '</tbody></table>';

		$all_triggers = self::triggers();
		$recurring    = array_filter( $all_triggers, static fn( $t ) => 'recurring' === ( $t['section'] ?? '' ) );
		echo '<h2 class="tes-section-head">Recurring emails</h2>';
		echo '<p class="tes-section-desc">Emails that build on a schedule. Click one to edit its subject lines, copy, and schedule, preview it, or send a test.</p>';
		echo '<table class="widefat striped tes-table"><thead><tr><th>Email</th><th>Subject</th><th>When it runs</th><th>Status</th></tr></thead><tbody>';
		foreach ( $recurring as $key => $t ) {
			$url = admin_url( 'admin.php?page=tes-mailer-campaigns&action=trigger&trigger=' . $key );
			echo '<tr><td><a href="' . esc_url( $url ) . '"><strong>' . esc_html( $t['title'] ) . '</strong></a></td><td><a href="' . esc_url( $url ) . '">' . esc_html( $t['subject'] ) . '</a></td><td>' . esc_html( $t['when'] ) . '</td><td>' . self::trigger_badge( $t ) . '</td></tr>'; // phpcs:ignore WordPress.Security.EscapeOutput
		}
		echo '</tbody></table>';

		echo '<h2 class="tes-section-head">Triggers</h2>';
		echo '<p class="tes-section-desc">Automated emails that send based on subscriber, checkout, or product activity. Click any trigger to edit its settings, preview the design, or send a test.</p>';
		echo '<table class="widefat striped tes-table"><thead><tr><th>Trigger</th><th>Subject</th><th>When it runs</th><th>Status</th><th>Sent (30d)</th><th>Opened</th><th>Clicked</th><th>Orders</th><th>Revenue</th></tr></thead><tbody>';
		foreach ( array_diff_key( $all_triggers, $recurring ) as $key => $t ) {
			$url    = admin_url( 'admin.php?page=tes-mailer-campaigns&action=trigger&trigger=' . $key );
			$badge  = self::trigger_badge( $t );
			$st     = $t['stats_kind'] ? Tracking::stats( $t['stats_kind'] ) : null;
			echo '<tr>';
			echo '<td><a href="' . esc_url( $url ) . '"><strong>' . esc_html( $t['title'] ) . '</strong></a></td>';
			echo '<td><a href="' . esc_url( $url ) . '">' . esc_html( $t['subject'] ) . '</a></td>';
			echo '<td>' . esc_html( $t['when'] ) . '</td>';
			echo '<td>' . $badge . '</td>'; // phpcs:ignore WordPress.Security.EscapeOutput
			if ( $st ) {
				echo '<td>' . (int) $st['sent'] . '</td>';
				echo '<td>' . esc_html( $st['opens'] . ' (' . Tracking::pct( $st['opens'], $st['sent'] ) . ')' ) . '</td>';
				echo '<td>' . esc_html( $st['clicks'] . ' (' . Tracking::pct( $st['clicks'], $st['sent'] ) . ')' ) . '</td>';
				echo '<td>' . (int) $st['orders'] . '</td>';
				echo '<td>' . esc_html( wp_strip_all_tags( wc_price( $st['revenue'] ) ) ) . '</td>';
			} else {
				echo '<td colspan="5"><em>' . esc_html( $t['note'] ?? 'Creates an Announcement draft in Campaigns above' ) . '</em></td>';
			}
			echo '</tr>';
		}
		echo '</tbody></table></div>';
	}

	public static function handle_new_campaign() {
		self::guard( 'new_campaign' );
		$id = Campaigns::create(
			array(
				'type'    => 'announcement',
				'status'  => 'draft',
				'subject' => 'News from The EPIC Storm',
				'data'    => array(
					'eyebrow'   => 'THE EPIC STORM',
					'headline'  => 'Big news',
					'intro'     => '',
					'body'      => '',
					'button'    => 'Check It Out',
					'guides'    => Products::best_sellers( Settings::get( 'guides_category' ), 3 ),
					'review_id' => Reviews::pick_quote_id(),
				),
			)
		);
		wp_safe_redirect( admin_url( 'admin.php?page=tes-mailer-campaigns&action=edit&id=' . $id ) );
		exit;
	}

	public static function handle_new_sale() {
		self::guard( 'new_sale' );
		$id = Generator::create_sale_draft();
		wp_safe_redirect( admin_url( 'admin.php?page=tes-mailer-campaigns&action=edit&id=' . $id . '&tes_msg=' . rawurlencode( 'Black Friday / Holiday Sale draft created.' ) ) );
		exit;
	}

	public static function handle_generate_yearly() {
		self::guard( 'generate_yearly' );
		$res = Generator::generate_yearly( wp_date( 'Y' ), true );
		if ( is_wp_error( $res ) ) {
			self::back( 'tes-mailer-campaigns', array( 'tes_msg' => $res->get_error_message(), 'tes_err' => 1 ) );
		}
		wp_safe_redirect( admin_url( 'admin.php?page=tes-mailer-campaigns&action=edit&id=' . $res . '&tes_msg=' . rawurlencode( 'Year in Storm draft built from YouTube.' ) ) );
		exit;
	}

	private static function field( $label, $name, $value, $type = 'text', $help = '' ) {
		$id = 'f-' . md5( $name );
		echo '<p class="tes-field"><label for="' . esc_attr( $id ) . '"><strong>' . esc_html( $label ) . '</strong></label>';
		if ( 'textarea' === $type ) {
			echo '<textarea id="' . esc_attr( $id ) . '" name="' . esc_attr( $name ) . '" rows="4" class="large-text">' . esc_textarea( (string) $value ) . '</textarea>';
		} else {
			echo '<input id="' . esc_attr( $id ) . '" type="' . esc_attr( $type ) . '" name="' . esc_attr( $name ) . '" value="' . esc_attr( (string) $value ) . '" class="large-text">';
		}
		if ( $help ) {
			echo '<span class="description">' . esc_html( $help ) . '</span>';
		}
		echo '</p>';
	}

	private static function product_select( $label, $name, $selected, $category = '' ) {
		$args = array( 'status' => 'publish', 'limit' => -1, 'orderby' => 'title', 'order' => 'ASC' );
		if ( $category ) {
			$args['category'] = array( $category );
		}
		$id = 'f-' . md5( $name );
		echo '<p class="tes-field"><label for="' . esc_attr( $id ) . '"><strong>' . esc_html( $label ) . '</strong></label><select id="' . esc_attr( $id ) . '" name="' . esc_attr( $name ) . '"><option value="0">None</option>';
		foreach ( wc_get_products( $args ) as $p ) {
			echo '<option value="' . (int) $p->get_id() . '"' . selected( (int) $selected, $p->get_id(), false ) . '>' . esc_html( $p->get_name() ) . '</option>';
		}
		echo '</select></p>';
	}

	private static function review_select( $selected ) {
		global $wpdb;
		$rows = $wpdb->get_results(
			"SELECT c.comment_ID, c.comment_author, c.comment_content FROM {$wpdb->comments} c
			INNER JOIN {$wpdb->commentmeta} m ON m.comment_id = c.comment_ID AND m.meta_key = 'rating' AND m.meta_value >= 4
			WHERE c.comment_type = 'review' AND c.comment_approved = '1'
			AND NOT EXISTS (SELECT 1 FROM {$wpdb->commentmeta} x WHERE x.comment_id = c.comment_ID AND x.meta_key = 'tes_review_reward') ORDER BY c.comment_date_gmt DESC LIMIT 40"
		);
		echo '<p class="tes-field"><label for="f-review"><strong>Review quote</strong></label><select id="f-review" name="d[review_id]"><option value="0">None</option>';
		foreach ( $rows as $r ) {
			$text = mb_substr( wp_strip_all_tags( str_ireplace( '<br/>', ' ', $r->comment_content ) ), 0, 90 );
			echo '<option value="' . (int) $r->comment_ID . '"' . selected( (int) $selected, (int) $r->comment_ID, false ) . '>' . esc_html( $r->comment_author . ': ' . $text ) . '</option>';
		}
		echo '</select></p>';
	}

	private static function campaign_editor( $c ) {
		if ( ! $c ) {
			echo '<div class="wrap"><p>Campaign not found.</p></div>';
			return;
		}
		$d       = $c->d;
		$locked  = in_array( $c->status, array( 'sending', 'sent', 'paused' ), true );
		$preview = wp_nonce_url( admin_url( 'admin-post.php?action=tes_mailer_preview&id=' . $c->id ), 'tes_mailer_preview' );
		$local   = $c->scheduled_at ? Campaigns::utc_to_local( $c->scheduled_at, 'Y-m-d\TH:i' ) : '';

		$is_video_digest = in_array( $c->type, array( 'newsletter', 'year_in_review', 'weekly' ), true );

		echo '<div class="wrap tes-admin"><h1>' . esc_html( self::type_label( $c->type ) ) . ' ' . self::status_badge( $c->status ) . '</h1>'; // phpcs:ignore WordPress.Security.EscapeOutput
		self::notice();
		echo '<p><a href="' . esc_url( admin_url( 'admin.php?page=tes-mailer-campaigns' ) ) . '">← All campaigns</a>';
		if ( isset( self::triggers()[ $c->type ] ) ) {
			echo ' &nbsp;|&nbsp; <a href="' . esc_url( admin_url( 'admin.php?page=tes-mailer-campaigns&action=trigger&trigger=' . $c->type ) ) . '">Subject lines and schedule for every ' . esc_html( self::type_label( $c->type ) ) . ' email</a>';
		}
		echo '</p>';
		if ( $c->total ) {
			echo '<p><strong>Progress:</strong> ' . (int) $c->sent . ' of ' . (int) $c->total . ' sent' . ( $c->failed ? ', ' . (int) $c->failed . ' failed' : '' ) . '.</p>';
			self::stats_cards( Tracking::stats( 'campaign', (int) $c->id ) );
		}

		echo '<div class="tes-editor"><form method="post" action="' . self::post_url( 'save_campaign' ) . '" class="tes-editor-form">'; // phpcs:ignore WordPress.Security.EscapeOutput
		self::hidden( 'save_campaign' );
		echo '<input type="hidden" name="id" value="' . (int) $c->id . '">';

		echo '<fieldset ' . disabled( $locked, true, false ) . '>';
		echo '<h2>Inbox</h2>';
		self::field( 'Subject line', 'subject', $c->subject, 'text', 'Use {first_name} to add their name.' );
		self::field( 'Preview text', 'preheader', $c->preheader, 'text', 'The grey line inboxes show after the subject.' );
		self::field( 'Send time (' . wp_timezone_string() . ')', 'send_at', $local, 'datetime-local' );

		echo '<h2>Top of email</h2>';
		self::field( 'Small label above the logo line', 'd[eyebrow]', $d['eyebrow'] ?? '' );
		self::field( 'Headline', 'd[headline]', $d['headline'] ?? '' );
		if ( $is_video_digest || in_array( $c->type, array( 'sale', 'sleeves', 'recording' ), true ) ) {
			self::field( 'Subheadline', 'd[subheadline]', $d['subheadline'] ?? '' );
		}
		self::field( 'Intro', 'd[intro]', $d['intro'] ?? '', 'textarea' );

		if ( $is_video_digest ) {
			foreach ( array_values( $d['videos'] ?? array() ) as $i => $v ) {
				$n = 'd[videos][' . $i . ']';
				echo '<h2>Video #' . ( $i + 1 ) . '</h2>';
				if ( ! empty( $v['thumb'] ) ) {
					echo '<img src="' . esc_url( $v['thumb'] ) . '" alt="" class="tes-thumb">';
				}
				self::field( 'Title', $n . '[title]', $v['title'] ?? '' );
				self::field( 'Blurb', $n . '[blurb]', $v['blurb'] ?? '', 'textarea' );
				self::field( 'Video URL', $n . '[url]', $v['url'] ?? '', 'url' );
				self::field( 'Thumbnail URL', $n . '[thumb]', $v['thumb'] ?? '', 'url' );
				self::field( 'Format', $n . '[format]', $v['format'] ?? '' );
				self::field( 'Views', $n . '[views]', $v['views'] ?? 0, 'number' );
				self::field( 'Length', $n . '[duration]', $v['duration'] ?? '' );
				echo '<input type="hidden" name="' . esc_attr( $n . '[id]' ) . '" value="' . esc_attr( $v['id'] ?? '' ) . '"><input type="hidden" name="' . esc_attr( $n . '[deck]' ) . '" value="' . esc_attr( $v['deck'] ?? '' ) . '"><input type="hidden" name="' . esc_attr( $n . '[published]' ) . '" value="' . esc_attr( $v['published'] ?? '' ) . '">';
				self::product_select( 'Sideboard guide button', $n . '[guide_id]', $v['guide_id'] ?? 0, Settings::get( 'guides_category' ) );
			}
		} elseif ( 'recording' === $c->type ) {
			echo '<p class="description">The deck list is read live from the Recording Queue when the email sends. At the proof copy and again just before the send, TES Mailer checks the Just recorded videos on YouTube and hides any that were deleted or made private. At the send, a Mac push lists the decks added, removed, or changed since the proof copy, and an empty queue stops the send. Subject tokens: {NEXT_DECK} = the first deck in line, {QUEUE_COUNT} = decks in the queue.</p>';
			echo '<h2>Donation box</h2>';
			self::field( 'Label', 'd[cta_label]', $d['cta_label'] ?? '' );
			self::field( 'Title', 'd[cta_title]', $d['cta_title'] ?? '' );
			self::field( 'Text', 'd[cta_text]', $d['cta_text'] ?? '', 'textarea' );
			self::field( 'Button label', 'd[cta_button]', $d['cta_button'] ?? '' );
		} elseif ( 'sleeves' === $c->type ) {
			echo '<p class="description">Tokens: {YEAR} = the send year. {MAX_SAVE} = the best current bulk discount. The bulk-savings charts read live prices when the email sends.</p>';
			echo '<h2>Products</h2>';
			self::product_select( 'Outer sleeve', 'd[outer_id]', $d['outer_id'] ?? Settings::get( 'sleeves_outer_id' ) );
			self::field( 'Outer sleeve text', 'd[outer_role]', $d['outer_role'] ?? '' );
			self::product_select( 'Inner sleeve', 'd[inner_id]', $d['inner_id'] ?? Settings::get( 'sleeves_inner_id' ) );
			self::field( 'Inner sleeve text', 'd[inner_role]', $d['inner_role'] ?? '' );
			echo '<h2>Your endorsement</h2>';
			self::field( 'Label', 'd[story_label]', $d['story_label'] ?? '' );
			self::field( 'Quote', 'd[story]', $d['story'] ?? '', 'textarea' );
			self::field( 'Checklist (one per line)', 'd[story_points]', $d['story_points'] ?? '', 'textarea' );
			echo '<h2>Closing</h2>';
			self::field( 'Closing text', 'd[closing]', $d['closing'] ?? '', 'textarea' );
		} elseif ( 'sale' === $c->type ) {
			echo '<h2>Promo Code Box</h2>';
			self::field( 'Promo code', 'd[coupon_code]', $d['coupon_code'] ?? Settings::get( 'sale_coupon_code' ) );
			self::field( 'Label above code', 'd[coupon_label]', $d['coupon_label'] ?? '' );
			self::field( 'Note below code', 'd[coupon_note]', $d['coupon_note'] ?? '', 'textarea' );
			self::field( 'Button label', 'd[button]', $d['button'] ?? 'Shop TES Merch — 25% Off' );
			self::field( 'Button URL', 'd[button_url]', $d['button_url'] ?? Coupons::shop_url(), 'url' );
			self::field( 'Extra body text (optional)', 'd[body]', $d['body'] ?? '', 'textarea' );
		} elseif ( 'review_catchup' === $c->type ) {
			$n = count( Reviews::catchup( (int) ( $d['days'] ?? 90 ) ) );
			echo '<p class="description">This goes only to recent buyers with something left to review, never to the subscriber list. Right now that is about ' . (int) $n . ' people. Each buyer sees the products from their own orders. The preview shows sample products, and its stars open a practice page.</p>';
			echo '<p class="description">While the review offer is on, the discount box replaces the headline. Subject tokens: {first_name}, {percent}.</p>';
			self::field( 'Orders from the last (days)', 'd[days]', $d['days'] ?? 90, 'number', 'Orders that still wait for their regular 7-day review email are left out.' );
		} else {
			if ( 'winback' === $c->type ) {
				echo '<p class="description">This goes only to customers with no opens or clicks, never to the whole list. Right now that is ' . count( Subscribers::quiet_customers() ) . ' people. Two weeks after it sends, everyone who did not click stops getting campaigns.</p>';
				self::field( 'Note below the list', 'd[body]', $d['body'] ?? '', 'textarea' );
				self::field( 'Button label', 'd[button]', $d['button'] ?? 'Keep Me on the List' );
			} elseif ( 'invite' === $c->type ) {
				echo '<p class="description">Separate the intro paragraphs with a blank line. The list of email types comes from the preferences page topics.</p>';
				self::field( 'Note below the list', 'd[body]', $d['body'] ?? '', 'textarea' );
				self::field( 'Button label', 'd[button]', $d['button'] ?? 'Choose My Emails' );
			} else {
				self::field( 'Body', 'd[body]', $d['body'] ?? '', 'textarea' );
				self::product_select( 'Featured product', 'd[product_id]', $d['product_id'] ?? 0 );
				self::field( 'Button label', 'd[button]', $d['button'] ?? 'Get It Now' );
			}
		}

		$no_guides = in_array( $c->type, array( 'sleeves', 'recording', 'invite', 'review_catchup', 'winback' ), true );
		if ( ! $no_guides ) {
			echo '<h2>Sideboard guides row</h2>';
		}
		if ( $is_video_digest || 'sale' === $c->type ) {
			self::field( 'Section title', 'd[guides_title]', $d['guides_title'] ?? '' );
			self::field( 'Section text', 'd[guides_text]', $d['guides_text'] ?? '' );
		}
		for ( $i = 0; ! $no_guides && $i < 3; $i++ ) {
			self::product_select( 'Guide ' . ( $i + 1 ), 'd[guides][' . $i . ']', $d['guides'][ $i ] ?? 0, Settings::get( 'guides_category' ) );
		}
		if ( ! in_array( $c->type, array( 'recording', 'invite', 'review_catchup', 'winback' ), true ) ) {
			self::review_select( $d['review_id'] ?? 0 );
		}
		if ( $is_video_digest || 'sale' === $c->type ) {
			echo '<h2>Featured product</h2>';
			self::field( 'Label', 'd[product_eyebrow]', $d['product_eyebrow'] ?? 'SHOP THE STORM' );
			self::product_select( 'Product', 'd[product_id]', $d['product_id'] ?? 0 );
			self::field( 'Product blurb (blank = default from Settings)', 'd[product_text]', $d['product_text'] ?? '', 'textarea' );
		}
		echo '</fieldset>';

		if ( 'review_catchup' === $c->type && 'sent' === $c->status ) {
			echo '<h2>Results so far</h2><p>' . esc_html( Reviews::catchup_summary( $c ) ) . '</p>';
		}

		echo '<div class="tes-actions">';
		if ( ! $locked ) {
			echo '<button class="button" name="do" value="save">Save</button> ';
			echo '<button class="button" name="do" value="test">Save and send test to ' . esc_html( Settings::get( 'test_email' ) ) . '</button> ';
			if ( 'scheduled' === $c->status ) {
				echo '<button class="button" name="do" value="unschedule">Unschedule</button> ';
			} else {
				echo '<button class="button button-primary" name="do" value="approve">Approve and schedule</button> ';
			}
			echo '<button class="button" name="do" value="send_now" data-confirm="' . ( 'review_catchup' === $c->type ? 'Send this to the recent buyers now?' : ( 'winback' === $c->type ? 'Send this to the quiet customers now?' : 'Send this to every subscriber now?' ) ) . '">Send now</button> ';
			if ( $is_video_digest ) {
				echo '<button class="button" name="do" value="regenerate" data-confirm="Replace this draft with fresh YouTube data?">Rebuild from YouTube</button> ';
			} elseif ( 'sleeves' === $c->type ) {
				echo '<button class="button" name="do" value="regenerate" data-confirm="Reset this email to the default copy for its quarter?">Reset to default copy</button> ';
			}
			echo '<button class="button button-link-delete" name="do" value="delete" data-confirm="Delete this campaign?">Delete</button>';
		} elseif ( 'sending' === $c->status ) {
			echo '<button class="button" name="do" value="pause">Pause sending</button>';
		} elseif ( 'paused' === $c->status ) {
			echo '<button class="button button-primary" name="do" value="resume">Resume sending</button>';
		}
		echo '</div></form>';

		echo '<aside class="tes-preview"><h2>Preview</h2><iframe title="Email preview" src="' . esc_url( $preview ) . '"></iframe><p><a href="' . esc_url( $preview ) . '" target="_blank" rel="noopener">Open preview in a new tab</a></p></aside></div>';
		echo '<script>document.querySelectorAll("[data-confirm]").forEach(function(b){b.addEventListener("click",function(e){if(!confirm(b.dataset.confirm)){e.preventDefault();}});});</script>';
		echo '</div>';
	}

	/** Clean the posted d[] array. */
	private static function clean_data( $in, $type ) {
		$in  = is_array( $in ) ? wp_unslash( $in ) : array();
		$out = array(
			'eyebrow'   => sanitize_text_field( $in['eyebrow'] ?? '' ),
			'headline'  => sanitize_text_field( $in['headline'] ?? '' ),
			'intro'     => sanitize_textarea_field( $in['intro'] ?? '' ),
			'guides'    => array_values( array_filter( array_map( 'absint', (array) ( $in['guides'] ?? array() ) ) ) ),
			'review_id' => absint( $in['review_id'] ?? 0 ),
			'product_id'=> absint( $in['product_id'] ?? 0 ),
		);
		if ( 'review_catchup' === $type ) {
			$out['days'] = max( 1, min( 365, absint( $in['days'] ?? 90 ) ) );
		}
		if ( in_array( $type, array( 'newsletter', 'year_in_review', 'weekly' ), true ) ) {
			$out['subheadline']     = sanitize_text_field( $in['subheadline'] ?? '' );
			$out['guides_title']    = sanitize_text_field( $in['guides_title'] ?? '' );
			$out['guides_text']     = sanitize_text_field( $in['guides_text'] ?? '' );
			$out['product_eyebrow'] = sanitize_text_field( $in['product_eyebrow'] ?? '' );
			$out['product_text']    = sanitize_textarea_field( $in['product_text'] ?? '' );
			$out['videos']          = array();
			foreach ( (array) ( $in['videos'] ?? array() ) as $v ) {
				$out['videos'][] = array(
					'id'       => sanitize_text_field( $v['id'] ?? '' ),
					'title'    => sanitize_text_field( $v['title'] ?? '' ),
					'blurb'    => sanitize_textarea_field( $v['blurb'] ?? '' ),
					'url'      => esc_url_raw( $v['url'] ?? '' ),
					'thumb'    => esc_url_raw( $v['thumb'] ?? '' ),
					'format'   => sanitize_text_field( $v['format'] ?? '' ),
					'views'    => absint( $v['views'] ?? 0 ),
					'duration' => sanitize_text_field( $v['duration'] ?? '' ),
					'deck'     => sanitize_text_field( $v['deck'] ?? '' ),
					'guide_id' => absint( $v['guide_id'] ?? 0 ),
					'published'=> sanitize_text_field( $v['published'] ?? '' ),
				);
			}
		} elseif ( 'recording' === $type ) {
			$out['subheadline'] = sanitize_text_field( $in['subheadline'] ?? '' );
			foreach ( array( 'cta_label', 'cta_title', 'cta_button' ) as $k ) {
				$out[ $k ] = sanitize_text_field( $in[ $k ] ?? '' );
			}
			$out['cta_text'] = sanitize_textarea_field( $in['cta_text'] ?? '' );
			unset( $out['guides'], $out['product_id'], $out['review_id'] );
		} elseif ( 'sleeves' === $type ) {
			$out['subheadline']  = sanitize_text_field( $in['subheadline'] ?? '' );
			$out['outer_id']     = absint( $in['outer_id'] ?? 0 );
			$out['inner_id']     = absint( $in['inner_id'] ?? 0 );
			$out['outer_role']   = sanitize_text_field( $in['outer_role'] ?? '' );
			$out['inner_role']   = sanitize_text_field( $in['inner_role'] ?? '' );
			$out['story_label']  = sanitize_text_field( $in['story_label'] ?? '' );
			$out['story']        = sanitize_textarea_field( $in['story'] ?? '' );
			$out['story_points'] = sanitize_textarea_field( $in['story_points'] ?? '' );
			$out['closing']      = sanitize_textarea_field( $in['closing'] ?? '' );
			unset( $out['guides'], $out['product_id'] );
		} elseif ( 'sale' === $type ) {
			$out['subheadline']     = sanitize_text_field( $in['subheadline'] ?? '' );
			$out['coupon_code']     = sanitize_text_field( $in['coupon_code'] ?? '' );
			$out['coupon_label']    = sanitize_text_field( $in['coupon_label'] ?? '' );
			$out['coupon_note']     = sanitize_textarea_field( $in['coupon_note'] ?? '' );
			$out['button']          = sanitize_text_field( $in['button'] ?? '' );
			$out['button_url']      = esc_url_raw( $in['button_url'] ?? '' );
			$out['body']            = sanitize_textarea_field( $in['body'] ?? '' );
			$out['guides_title']    = sanitize_text_field( $in['guides_title'] ?? '' );
			$out['guides_text']     = sanitize_text_field( $in['guides_text'] ?? '' );
			$out['product_eyebrow'] = sanitize_text_field( $in['product_eyebrow'] ?? '' );
			$out['product_text']    = sanitize_textarea_field( $in['product_text'] ?? '' );
		} else {
			$out['body']   = sanitize_textarea_field( $in['body'] ?? '' );
			$out['button'] = sanitize_text_field( $in['button'] ?? '' );
		}
		return $out;
	}

	public static function handle_save_campaign() {
		self::guard( 'save_campaign' );
		$id = absint( $_POST['id'] ?? 0 );
		$c  = Campaigns::get( $id );
		if ( ! $c ) {
			self::back( 'tes-mailer-campaigns', array( 'tes_msg' => 'Campaign not found.', 'tes_err' => 1 ) );
		}
		$do   = sanitize_key( $_POST['do'] ?? 'save' );
		$edit = admin_url( 'admin.php?page=tes-mailer-campaigns&action=edit&id=' . $id );
		$go   = static function ( $msg, $err = false ) use ( $edit ) {
			wp_safe_redirect( add_query_arg( array( 'tes_msg' => rawurlencode( $msg ), 'tes_err' => $err ? 1 : 0 ), $edit ) );
			exit;
		};

		if ( 'pause' === $do ) {
			Campaigns::pause( $id );
			$go( 'Sending paused.' );
		}
		if ( 'resume' === $do ) {
			Campaigns::resume( $id );
			$go( 'Sending resumed.' );
		}
		if ( in_array( $c->status, array( 'sending', 'sent', 'paused' ), true ) ) {
			$go( 'This campaign already went out and cannot be edited.', true );
		}
		if ( 'delete' === $do ) {
			Campaigns::delete( $id );
			self::back( 'tes-mailer-campaigns', array( 'tes_msg' => 'Campaign deleted.' ) );
		}
		if ( 'regenerate' === $do && $c->period ) {
			if ( 'sleeves' === $c->type && preg_match( '/^(\d{4})-Q([1-4])$/', $c->period, $pm ) ) {
				// Reset to defaults: remove the copy, then rebuild without copying last year's version.
				Campaigns::delete( $id );
				$res  = Generator::generate_sleeves( (int) $pm[1], (int) $pm[2], false, true, true );
				$edit = admin_url( 'admin.php?page=tes-mailer-campaigns&action=edit&id=' . (int) $res );
				wp_safe_redirect( add_query_arg( 'tes_msg', rawurlencode( 'Reset to the default copy.' ), $edit ) );
				exit;
			}
			if ( 'weekly' === $c->type ) {
				$res = Generator::generate_weekly( $c->period, true );
			} else {
				$res = 'year_in_review' === $c->type ? Generator::generate_yearly( $c->period, true ) : Generator::generate( $c->period, true );
			}
			$go( is_wp_error( $res ) ? $res->get_error_message() : 'Draft rebuilt from YouTube.', is_wp_error( $res ) );
		}

		$send_at = sanitize_text_field( wp_unslash( $_POST['send_at'] ?? '' ) );
		Campaigns::update(
			$id,
			array(
				'subject'      => sanitize_text_field( wp_unslash( $_POST['subject'] ?? '' ) ),
				'preheader'    => sanitize_text_field( wp_unslash( $_POST['preheader'] ?? '' ) ),
				'data'         => self::clean_data( $_POST['d'] ?? array(), $c->type ), // phpcs:ignore WordPress.Security.ValidatedSanitizedInput
				'scheduled_at' => $send_at ? Campaigns::local_to_utc( str_replace( 'T', ' ', $send_at ) ) : null,
				'status'       => 'scheduled' === $c->status ? 'scheduled' : ( in_array( $c->type, array( 'newsletter', 'year_in_review', 'sale', 'sleeves', 'recording', 'weekly' ), true ) ? 'review' : 'draft' ),
			)
		);
		$c = Campaigns::get( $id );
		if ( 'scheduled' === $c->status ) {
			Campaigns::update( $id, array( 'html' => Campaigns::render( $c ) ) ); // Keep the locked-in HTML current.
		}

		switch ( $do ) {
			case 'test':
				$res = Campaigns::send_test( $id, Settings::get( 'test_email' ) );
				$go( is_wp_error( $res ) ? 'Test failed: ' . $res->get_error_message() : 'Saved. Test sent to ' . Settings::get( 'test_email' ) . '.', is_wp_error( $res ) );
				break;
			case 'approve':
				if ( ! $c->scheduled_at ) {
					$go( 'Pick a send time first.', true );
				}
				Campaigns::schedule( $id, $c->scheduled_at );
				$go( 'Approved. It sends ' . Campaigns::utc_to_local( $c->scheduled_at ) . '.' );
				break;
			case 'unschedule':
				Campaigns::unschedule( $id );
				$go( 'Unscheduled. It will not send until you approve it again.' );
				break;
			case 'send_now':
				Campaigns::schedule( $id, DB::now() );
				$go( 'Sending starts within 5 minutes.' );
				break;
		}
		$go( 'Saved.' );
	}

	public static function handle_preview() {
		if ( ! current_user_can( self::CAP ) ) {
			wp_die( 'Not allowed.' );
		}
		check_admin_referer( 'tes_mailer_preview' );
		$c = Campaigns::get( absint( $_GET['id'] ?? 0 ) );
		if ( ! $c ) {
			wp_die( 'Not found.' );
		}
		$me = Subscribers::get_by_email( Settings::get( 'test_email' ) ) ?: (object) array( 'email' => Settings::get( 'test_email' ), 'first_name' => 'Bryant', 'token' => str_repeat( '0', 32 ) );
		header( 'Content-Type: text/html; charset=utf-8' );
		echo Templates::personalize( Campaigns::render( $c ), $me ); // phpcs:ignore WordPress.Security.EscapeOutput
		exit;
	}

	/* ------------------------------------------------------------------
	 * Triggers (automated flows under Campaigns)
	 * ------------------------------------------------------------------ */

	/** Active / Off badge for a trigger. A trigger with no enable_key is always on. */
	private static function trigger_badge( $t ) {
		if ( '' === $t['enable_key'] ) {
			return '<span class="tes-badge tes-badge--active">Always on</span>';
		}
		$active = (bool) Settings::get( $t['enable_key'] );
		return '<span class="tes-badge tes-badge--' . ( $active ? 'active' : 'off' ) . '">' . ( $active ? 'Active' : 'Off' ) . '</span>';
	}

	private static function triggers() {
		$pct       = (int) Settings::get( 'coupon_percent' );
		$exp_days  = (int) Settings::get( 'coupon_days' );
		$left_days = (int) Settings::get( 'coupon_reminder_days_left' );
		$day_num   = max( 1, $exp_days - $left_days );
		$d1        = (int) Settings::get( 'abandoned_delay1' );
		$d2_hrs    = (int) round( (int) Settings::get( 'abandoned_delay2' ) / 60 );
		$pp_days   = (int) Settings::get( 'post_purchase_days' );
		$groups    = self::setting_groups();
		$day_names = array( 'Sunday', 'Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday', 'Saturday' );
		$send_time = wp_date( 'g:ia', strtotime( 'today ' . Settings::get( 'newsletter_send_time' ) ) );
		$w_build   = $day_names[ (int) Settings::get( 'weekly_build_day' ) % 7 ] . ' at ' . wp_date( 'g:ia', strtotime( 'today ' . Settings::get( 'weekly_build_time' ) ) );
		$w_send    = $day_names[ (int) Settings::get( 'weekly_send_day' ) % 7 ] . ' at ' . $send_time;
		$w_appr    = Settings::get( 'weekly_auto_send' ) ? 'schedules itself' : 'waits in Campaigns above for your approval';
		$r_appr    = Settings::get( 'recording_auto_send' ) ? 'schedules itself' : 'waits in Campaigns above for your approval';

		return array(
			'welcome'         => array(
				'title'      => "Welcome + {$pct}% Code",
				'subject'    => (string) Settings::get( 'welcome_subject' ),
				'when'       => "Immediate on signup ({$pct}% code valid {$exp_days} days; no-code version for past buyers)",
				'enable_key' => 'welcome_enabled',
				'stats_kind' => 'welcome',
				'fields'     => array(
					'welcome_enabled'           => array( 'Enable welcome email', 'checkbox' ),
					'welcome_subject'           => array( 'Subject line (new customers with code)', 'text' ),
					'welcome_intro'             => array( 'Intro text (new customers with code)', 'textarea' ),
					'welcome_subject_nocode'    => array( 'Subject line (past customers, no code)', 'text' ),
					'welcome_intro_nocode'      => array( 'Intro text (past customers, no code)', 'textarea' ),
					'coupon_percent'            => array( 'Discount (%)', 'number' ),
					'coupon_days'               => array( 'Code expires after (days)', 'number' ),
					'coupon_first_order'        => array( 'Code works on a first order only', 'checkbox' ),
					'coupon_categories'         => array( 'Allowed category slugs (comma-separated)', 'text' ),
					'coupon_exclude_categories' => array( 'Excluded category slugs (comma-separated)', 'text' ),
				),
			),
			'coupon_reminder' => array(
				'title'      => "Welcome Code Reminder (Day {$day_num})",
				'subject'    => (string) Settings::get( 'coupon_reminder_subject' ),
				'when'       => "{$left_days} days before welcome code expires (Day {$day_num}) if unused & no order placed",
				'enable_key' => 'coupon_reminder_enabled',
				'stats_kind' => 'coupon_reminder',
				'fields'     => array(
					'coupon_reminder_enabled'   => array( 'Enable welcome code reminder', 'checkbox' ),
					'coupon_reminder_days_left' => array( 'Send when N days are left before expiration', 'number', 'Default: 5 (Day 25 on a 30-day welcome code).' ),
					'coupon_reminder_subject'   => array( 'Subject line', 'text', 'Use {first_name} to add their name.' ),
				),
			),
			'abandoned_1'     => array(
				'title'      => 'Abandoned Checkout — Reminder 1',
				'subject'    => (string) Settings::get( 'abandoned_subject1' ),
				'when'       => "{$d1} minutes after email entered at checkout without completing order",
				'enable_key' => 'abandoned_enabled',
				'stats_kind' => 'abandoned',
				'fields'     => array(
					'abandoned_enabled'  => array( 'Enable abandoned checkout reminders', 'checkbox' ),
					'abandoned_delay1'   => array( 'First reminder after (minutes)', 'number' ),
					'abandoned_subject1' => array( 'First reminder subject line', 'text', 'Use {first_name} to add their name.' ),
				),
			),
			'abandoned_2'     => array(
				'title'      => 'Abandoned Checkout — Reminder 2',
				'subject'    => (string) Settings::get( 'abandoned_subject2' ),
				'when'       => "{$d2_hrs} hours after checkout abandoned if cart is still open & unclicked",
				'enable_key' => 'abandoned_enabled',
				'stats_kind' => 'abandoned',
				'fields'     => array(
					'abandoned_enabled'  => array( 'Enable abandoned checkout reminders', 'checkbox' ),
					'abandoned_delay2'   => array( 'Second reminder after (minutes)', 'number', '1440 = 24 hours.' ),
					'abandoned_subject2' => array( 'Second reminder subject line', 'text', 'Use {first_name} to add their name.' ),
				),
			),
			'post_purchase'   => array(
				'title'      => "Post-Purchase Review Request (Day {$pp_days})",
				'subject'    => Reviews::request_subject( Settings::get( 'post_purchase_subject' ) ),
				'when'       => "{$pp_days} days after order is processing/completed (for unreviewed items)",
				'enable_key' => 'post_purchase_enabled',
				'stats_kind' => 'post_purchase',
				'fields'     => array(
					'post_purchase_enabled' => array( 'Enable post-purchase review request', 'checkbox' ),
					'post_purchase_days'    => array( 'Send after (days)', 'number' ),
					'post_purchase_subject' => array( 'Subject line', 'text', 'Use {first_name} to add their name and {percent} for the review discount.' ),
					'reviews_auto_approve'  => array( 'Auto-approve verified buyer reviews', 'checkbox' ),
				),
			),
			'review_reward'   => array(
				'title'      => 'Review Thank-You Code',
				'subject'    => (string) Settings::get( 'review_reward_subject' ),
				'when'       => 'Within minutes after a buyer leaves a review, whatever the star rating (one per order)',
				'enable_key' => 'review_reward_enabled',
				'stats_kind' => 'review_reward',
				'fields'     => array(
					'review_reward_enabled' => array( 'Offer a thank-you code for reviews', 'checkbox' ),
					'review_reward_percent' => array( 'Discount (%)', 'number', 'Works on TES merch or on one sideboard guide, whichever saves the buyer more.' ),
					'review_reward_bonus'   => array( 'Extra discount for a second review from the same order (%)', 'number', 'Raises the same code. 0 turns it off.' ),
					'review_reward_days'    => array( 'Code expires after (days)', 'number' ),
					'review_reward_subject' => array( 'Subject line', 'text', 'Use {first_name} to add their name.' ),
					'review_bonus_subject'  => array( 'Subject line when the code goes up', 'text', 'Tokens: {first_name}, {percent}.' ),
				),
			),
			'winback'         => array(
				'title'      => 'Still Want These? (180-Day Rule)',
				'subject'    => (string) Settings::get( 'winback_subject' ),
				'when'       => 'After ' . (int) Settings::get( 'sunset_days' ) . ' days with no opens or clicks, up to ' . Subscribers::WINBACK_PER_DAY . ' people each morning, at most once a year per person. No click within ' . (int) Settings::get( 'winback_wait_days' ) . ' days: campaigns stop.',
				'enable_key' => 'winback_enabled',
				'stats_kind' => 'winback',
				'fields'     => array(
					'winback_enabled'   => array( 'Ask before the rule stops campaigns', 'checkbox', 'Off: the rule stops campaigns without asking.' ),
					'winback_wait_days' => array( 'Days to wait for a click', 'number' ),
					'winback_subject'   => array( 'Subject line', 'text', 'Use {first_name} to add their name.' ),
				),
			),
			'guide_update'    => array(
				'title'      => 'Sideboard Guide Updated (Past Buyers)',
				'subject'    => (string) Settings::get( 'guide_update_subject' ),
				'when'       => 'When an existing Sideboard Guide is updated (batches over ' . (int) Settings::get( 'guide_update_delay' ) . ' min so buyers of multiple guides get 1 combined email)',
				'enable_key' => 'guide_update_enabled',
				'stats_kind' => 'guide_update',
				'fields'     => array(
					'guide_update_enabled'       => array( 'Email past buyers when an existing Sideboard Guide is updated', 'checkbox' ),
					'guide_update_delay'         => array( 'Batching window (minutes)', 'number', 'Waits this long so if you update several guides for the 1st of the month, a buyer who owns multiple guides gets 1 combined email. Default: 120 (2 hours).' ),
					'guide_update_subject'       => array( 'Subject line (single guide)', 'text', 'Tokens: {deck}, {first_name}' ),
					'guide_update_subject_multi' => array( 'Subject line (multiple guides)', 'text', 'Tokens: {count}, {decks}, {first_name}' ),
				),
			),
			'guide_announce'  => array(
				'title'      => 'New Sideboard Guide Published (Draft Builder)',
				'subject'    => 'NEW: The {deck} Sideboard Guide is here 🔥',
				'when'       => 'When a brand-new Sideboard Guide product is published (creates an Announcement draft + Mac push)',
				'enable_key' => 'guide_announce_enabled',
				'stats_kind' => '',
				'fields'     => array(
					'guide_announce_enabled' => array( 'Automatically create an Announcement draft when a new Sideboard Guide product is published', 'checkbox' ),
				),
			),
			'newsletter'      => array(
				'title'      => 'Monthly Newsletter',
				'subject'    => 'Rotates monthly: ' . strtok( (string) Settings::get( 'subjects' ), "\n" ),
				'when'       => 'Builds on day ' . (int) Settings::get( 'newsletter_gen_day' ) . ' and sends on day ' . (int) Settings::get( 'newsletter_send_day' ) . " of each month at {$send_time}. " . ( Settings::get( 'newsletter_auto_send' ) ? 'Sends automatically if you do not approve it in time.' : 'Waits in Campaigns above for your approval.' ),
				'enable_key' => '',
				'stats_kind' => '',
				'note'       => 'Each newsletter shows in Campaigns above once it builds',
				'section'    => 'recurring',
				'fields'     => $groups['Monthly newsletter'],
			),
			'year_in_review'  => array(
				'title'      => 'Year in Storm',
				'subject'    => (string) Settings::get( 'yearly_subject' ),
				'when'       => 'Builds December ' . (int) Settings::get( 'yearly_gen_day' ) . ' and sends December ' . (int) Settings::get( 'yearly_send_day' ) . " at {$send_time}, after your approval.",
				'enable_key' => 'yearly_enabled',
				'stats_kind' => '',
				'note'       => 'Each recap shows in Campaigns above once it builds',
				'section'    => 'recurring',
				'fields'     => $groups['Year in Storm'],
			),
			'sleeves'         => array(
				'title'      => 'Sleeve Report (Quarterly)',
				'subject'    => 'Each quarter has its own subject, set in its campaign',
				'when'       => 'Sends on day ' . (int) Settings::get( 'sleeves_send_day' ) . ' of months ' . Settings::get( 'sleeves_months' ) . " at {$send_time}. Next year's copy schedules " . (int) Settings::get( 'sleeves_lead_days' ) . ' days ahead.',
				'enable_key' => 'sleeves_enabled',
				'stats_kind' => '',
				'note'       => 'All four quarters show in Campaigns above',
				'section'    => 'recurring',
				'fields'     => $groups['Sleeve Report (quarterly)'],
			),
			'sale'            => array(
				'title'      => 'Black Friday Sale',
				'subject'    => ( $sale = self::sample_source( 'sale' ) ) ? Campaigns::subject( $sale ) : 'Set in the campaign once it builds',
				'when'       => 'Builds ' . (int) Settings::get( 'sale_lead_days' ) . " days before Black Friday and sends on Black Friday at {$send_time}. " . ( Settings::get( 'sale_auto_send' ) ? 'Schedules itself.' : 'Waits in Campaigns above for your approval.' ),
				'enable_key' => 'sale_enabled',
				'stats_kind' => '',
				'note'       => 'Each sale email shows in Campaigns above once it builds',
				'section'    => 'recurring',
				'fields'     => $groups['Black Friday sale'],
			),
			'weekly'          => array(
				'title'      => 'Weekly Video Recap (Opt-in)',
				'subject'    => 'Rotates weekly: ' . strtok( (string) Settings::get( 'weekly_subjects' ), "\n" ),
				'when'       => "Builds {$w_build} from that week's videos, then {$w_appr}. Sends {$w_send} to opted-in subscribers only.",
				'enable_key' => 'weekly_enabled',
				'stats_kind' => '',
				'note'       => 'Each recap shows in Campaigns above once it builds',
				'section'    => 'recurring',
				'fields'     => $groups['Weekly video recap'],
			),
			'recording'       => array(
				'title'      => 'Coming Up on the Channel',
				'subject'    => 'Rotates every send: ' . strtok( (string) Settings::get( 'recording_subjects' ), "\n" ),
				'when'       => 'Sends on days ' . Settings::get( 'recording_days' ) . " of each month at {$send_time}. Builds " . (int) Settings::get( 'recording_lead_days' ) . " days ahead, then {$r_appr}.",
				'enable_key' => 'recording_enabled',
				'stats_kind' => '',
				'note'       => 'Each email shows in Campaigns above once it builds',
				'section'    => 'recurring',
				'fields'     => $groups['Recording Queue email'],
			),
			'mentions'        => array(
				'title'      => 'Mention Alerts',
				'subject'    => '{count} new mentions 📣 the sites they came from, for example: 3 new mentions 📣 YouTube 2, X 1',
				'when'       => 'Checks Bluesky, YouTube, and Google Alerts every day at ' . wp_date( 'g:ia', strtotime( 'today ' . Settings::get( 'mentions_send_time' ) ) ) . ' and emails ' . Mentions::recipient() . ' only when it finds a new mention or a source fails.',
				'enable_key' => 'mentions_enabled',
				'stats_kind' => '',
				'note'       => 'Only you get it. Preview and test use the last 30 days.',
				'section'    => 'recurring',
				'fields'     => $groups['Mention Alerts'],
			),
			'report'          => array(
				'title'      => 'Weekly Business Report',
				'subject'    => 'Week of {dates} 📊 sales and views with the change from last week, for example: Week of Nov 23 – 29 📊 $412 sales ▲12% · 52.1K views ▼3%',
				'when'       => 'Every ' . $day_names[ (int) Settings::get( 'report_day' ) % 7 ] . ' at ' . wp_date( 'g:ia', strtotime( 'today ' . Settings::get( 'report_send_time' ) ) ) . ', emails ' . Report::recipient() . ' last week\'s store, YouTube, email, and review numbers, each against the week before and the same week last year, plus the month so far against the same days of last month.',
				'enable_key' => 'report_enabled',
				'stats_kind' => '',
				'note'       => 'Only you get it. Preview and test use last week.',
				'section'    => 'recurring',
				'fields'     => $groups['Weekly Business Report'],
			),
			'share_watch'     => array(
				'title'      => 'Podcast Share Alert',
				'subject'    => '{episode} was not shared',
				'when'       => 'When a scheduled Eternal Glory Podcast share has not started ' . (int) Settings::get( 'share_watch_grace' ) . ' minutes after its time, or the Mac goes quiet during it. Emails ' . Share_Watch::recipient() . ' once.',
				'enable_key' => 'share_watch_enabled',
				'stats_kind' => '',
				'note'       => 'Only you get it. Preview and test use a sample episode.',
				'fields'     => $groups['Podcast Share Alert'],
			),
			'failure_alert'   => array(
				'title'      => 'Failure Alert',
				'subject'    => 'The problem, or "{number} problems need you"',
				'when'       => 'When a failure on the website or the bots waits ' . (int) Settings::get( 'failure_alert_wait' ) . ' minutes for the Mac to show its red card, usually because the Mac is off. Emails ' . Failure_Alert::recipient() . ' once a day for each problem.',
				'enable_key' => 'failure_alert_enabled',
				'stats_kind' => '',
				'note'       => 'Only you get it. Preview and test use a sample problem.',
				'fields'     => $groups['Failure Alert'],
			),
			'prefs_link'      => array(
				'title'      => 'Email Preferences Link',
				'subject'    => 'Your email preferences link for The EPIC Storm',
				'when'       => 'When someone already on the list enters their address on the public /email-preferences/ page',
				'enable_key' => '',
				'stats_kind' => '',
				'note'       => 'Not tracked: it is a private sign-in style link',
				'fields'     => array(),
			),
		);
	}

	/** Build sample subject + HTML for a trigger preview or test email. */
	private static function render_trigger_sample( $key, $sub ) {
		switch ( $key ) {
			case 'welcome':
				return array(
					'subject' => Templates::personalize_text( (string) Settings::get( 'welcome_subject' ), $sub ),
					'html'    => Templates::personalize( Templates::welcome( $sub, 'STORM-TEST01' ), $sub ),
				);
			case 'coupon_reminder':
				$left = max( 1, (int) Settings::get( 'coupon_reminder_days_left' ) );
				return array(
					'subject' => Templates::personalize_text( (string) Settings::get( 'coupon_reminder_subject' ), $sub ),
					'html'    => Templates::personalize( Templates::coupon_reminder( $sub, 'STORM-TEST01', time() + $left * DAY_IN_SECONDS ), $sub ),
				);
			case 'abandoned_1':
			case 'abandoned_2':
				$step  = 'abandoned_2' === $key ? 2 : 1;
				$items = array();
				foreach ( Products::best_sellers( Settings::get( 'guides_category' ), 2 ) as $pid ) {
					$items[] = array( 'product_id' => $pid, 'variation_id' => 0, 'quantity' => 1, 'variation' => array() );
				}
				$cart = (object) array( 'items' => wp_json_encode( $items ), 'token' => str_repeat( '0', 32 ) );
				return array(
					'subject' => Templates::personalize_text( (string) Settings::get( 'abandoned_subject' . $step ), $sub ),
					'html'    => Templates::personalize( Templates::abandoned( $cart, $step ), $sub ),
				);
			case 'post_purchase':
				return array(
					'subject' => Templates::personalize_text( Reviews::request_subject( Settings::get( 'post_purchase_subject' ) ), $sub ),
					'html'    => Templates::personalize( Reviews::sample( array( Templates::class, 'post_purchase' ) ), $sub ),
				);
			case 'review_reward':
				return array(
					'subject' => Templates::personalize_text( (string) Settings::get( 'review_reward_subject' ), $sub ),
					'html'    => Templates::personalize( Templates::review_reward( array( 'code' => 'THANKS-TEST01', 'expires' => time() + (int) Settings::get( 'review_reward_days' ) * DAY_IN_SECONDS ) ), $sub ),
				);
			case 'winback':
				return array(
					'subject' => Templates::personalize_text( (string) Settings::get( 'winback_subject' ), $sub ),
					'html'    => Templates::personalize( Templates::winback_auto(), $sub ),
				);
			case 'guide_update':
			case 'guide_update_multi':
				$count = 'guide_update_multi' === $key ? 3 : 1;
				$pids  = Products::best_sellers( Settings::get( 'guides_category' ), $count );
				if ( ! $pids ) {
					$pids = array( 255182 );
				}
				$items = array();
				foreach ( $pids as $pid ) {
					$vers    = Products::guide_versions( $pid );
					$ver_str = ! empty( $vers[0]['version_name'] ) ? $vers[0]['version_name'] : wp_date( 'F Y' );
					$items[] = array( 'product_id' => (int) $pid, 'version' => $ver_str );
				}
				$subj = Templates::guide_update_subject( $items );
				return array(
					'subject' => Templates::personalize_text( $subj, $sub ),
					'html'    => Templates::personalize( Templates::guide_update( $items, $sub->email ), $sub ),
				);
			case 'guide_announce':
				$guides = Products::best_sellers( Settings::get( 'guides_category' ), 1 );
				$pid    = $guides ? $guides[0] : 255182;
				$deck   = Products::short_name( get_the_title( $pid ) );
				$subj   = 'NEW: The ' . $deck . ' Sideboard Guide is here 🔥';
				$d      = array(
					'eyebrow'    => 'NEW SIDEBOARD GUIDE',
					'headline'   => 'New Guide: ' . $deck,
					'intro'      => 'The ' . $deck . ' sideboard guide just went live.',
					'product_id' => $pid,
					'button'     => 'Get the Guide',
					'guides'     => Products::best_sellers( Settings::get( 'guides_category' ), 3, 90, array( $pid ) ),
					'review_id'  => Reviews::pick_quote_id( false ),
				);
				$c_obj  = (object) array( 'subject' => $subj, 'preheader' => 'Every matchup, card by card.' );
				return array(
					'subject' => $subj,
					'html'    => Templates::personalize( Templates::announcement( $d, $c_obj ), $sub ),
				);
			case 'weekly':
				// This week's recap so far; before Monday's video is live, last week's.
				$date   = Generator::next_weekly_date();
				$fields = Generator::weekly_fields( $date );
				if ( is_wp_error( $fields ) ) {
					$date   = wp_date( 'Y-m-d', Generator::weekly_send_ts( $date ) - WEEK_IN_SECONDS );
					$fields = Generator::weekly_fields( $date );
				}
				if ( is_wp_error( $fields ) ) {
					return array( 'subject' => 'No videos to preview', 'html' => '<p style="color:#fff;font-family:sans-serif;padding:24px;">' . esc_html( $fields->get_error_message() ) . '</p>' );
				}
				return self::sample_campaign( 'weekly', $date, $fields, $sub );
			case 'recording':
				$date = Generator::next_recording_date();
				return self::sample_campaign( 'recording', $date, Generator::recording_fields( $date ), $sub );
			case 'newsletter':
			case 'year_in_review':
			case 'sleeves':
			case 'sale':
				$c = self::sample_source( $key );
				if ( ! $c ) {
					return array( 'subject' => 'Nothing built yet', 'html' => '<p style="color:#fff;font-family:sans-serif;padding:24px;">This email has not been built yet. Its preview shows here once it is in Campaigns.</p>' );
				}
				return array(
					'subject' => Templates::personalize_text( Campaigns::subject( $c ), $sub ),
					'html'    => Templates::personalize( Campaigns::render( $c ), $sub ),
				);
			case 'mentions':
				$found = Mentions::sample();
				return Mentions::email( $found['items'], $found['errors'] );
			case 'report':
				return Report::email( Report::sample() );
			case 'share_watch':
				return Share_Watch::email( Share_Watch::sample(), 'missed', time() - 9 * HOUR_IN_SECONDS );
			case 'failure_alert':
				return Failure_Alert::email( Failure_Alert::sample(), time() - 9 * HOUR_IN_SECONDS );
			case 'prefs_link':
				return array(
					'subject' => 'Your email preferences link for The EPIC Storm',
					'html'    => Templates::personalize( Templates::prefs_link(), $sub ),
				);
		}
		return null;
	}

	/** The next unsent campaign of a type, or else the last one sent. Recurring email previews use it. */
	private static function sample_source( $type ) {
		global $wpdb;
		$t  = DB::table( 'campaigns' );
		$id = $wpdb->get_var( $wpdb->prepare( "SELECT id FROM {$t} WHERE type = %s AND status NOT IN ('sent','sending') ORDER BY scheduled_at IS NULL, scheduled_at ASC, id ASC LIMIT 1", $type ) ) // phpcs:ignore WordPress.DB.PreparedSQL
			?: $wpdb->get_var( $wpdb->prepare( "SELECT id FROM {$t} WHERE type = %s ORDER BY id DESC LIMIT 1", $type ) ); // phpcs:ignore WordPress.DB.PreparedSQL
		return $id ? Campaigns::get( (int) $id ) : null;
	}

	/** Subject and HTML for an unsaved campaign built from generator fields (trigger previews and tests). */
	private static function sample_campaign( $type, $date, $fields, $sub ) {
		$c = (object) array(
			'id'           => 0,
			'type'         => $type,
			'period'       => $date,
			'status'       => 'review',
			'subject'      => $fields['subject'],
			'preheader'    => $fields['preheader'],
			'scheduled_at' => $fields['scheduled_at'],
			'data'         => wp_json_encode( $fields['data'] ),
			'd'            => $fields['data'],
		);
		return array(
			'subject' => Templates::personalize_text( Campaigns::subject( $c ), $sub ),
			'html'    => Templates::personalize( Campaigns::render( $c ), $sub ),
		);
	}

	private static function trigger_editor( $key ) {
		$all = self::triggers();
		if ( ! isset( $all[ $key ] ) ) {
			echo '<div class="wrap"><p>Trigger not found.</p></div>';
			return;
		}
		$t       = $all[ $key ];
		$s       = Settings::all();
		$badge   = self::trigger_badge( $t );
		$mode    = ( 'guide_update' === $key && 'multi' === ( $_GET['mode'] ?? '' ) ) ? 'guide_update_multi' : $key; // phpcs:ignore WordPress.Security.NonceVerification
		$preview = wp_nonce_url( admin_url( 'admin-post.php?action=tes_mailer_preview_trigger&trigger=' . $mode ), 'tes_mailer_preview_trigger' );

		$is_recurring = 'recurring' === ( $t['section'] ?? '' );
		echo '<div class="wrap tes-admin"><h1>' . ( $is_recurring ? '' : 'Trigger: ' ) . esc_html( $t['title'] ) . ' ' . $badge . '</h1>'; // phpcs:ignore WordPress.Security.EscapeOutput
		self::notice();
		echo '<p><a href="' . esc_url( admin_url( 'admin.php?page=tes-mailer-campaigns' ) ) . '">← All campaigns & triggers</a></p>';
		echo '<p><strong>When it runs:</strong> ' . esc_html( $t['when'] ) . '</p>';
		if ( 'guide_update' === $key ) {
			$u1 = admin_url( 'admin.php?page=tes-mailer-campaigns&action=trigger&trigger=guide_update' );
			$u2 = add_query_arg( 'mode', 'multi', $u1 );
			echo '<p><strong>Preview mode:</strong> <a href="' . esc_url( $u1 ) . '">' . ( 'guide_update' === $mode ? '<strong>1 Guide</strong>' : '1 Guide' ) . '</a> &nbsp;|&nbsp; <a href="' . esc_url( $u2 ) . '">' . ( 'guide_update_multi' === $mode ? '<strong>Multiple Guides (Combined)</strong>' : 'Multiple Guides (Combined)' ) . '</a></p>';
		}

		if ( $t['stats_kind'] ) {
			$st = Tracking::stats( $t['stats_kind'] );
			echo '<p><strong>Last 30 days:</strong> ' . (int) $st['sent'] . ' sent.</p>';
			self::stats_cards( $st );
		}

		echo '<div class="tes-editor"><form method="post" action="' . self::post_url( 'save_trigger' ) . '" class="tes-editor-form">'; // phpcs:ignore WordPress.Security.EscapeOutput
		self::hidden( 'save_trigger' );
		echo '<input type="hidden" name="trigger" value="' . esc_attr( $key ) . '">';
		echo '<h2>' . ( $is_recurring ? 'Email Settings' : 'Trigger Settings' ) . '</h2>';
		if ( ! $t['fields'] ) {
			echo '<p class="description">This email has no settings. It sends only when someone asks for it.</p>';
		}
		foreach ( $t['fields'] as $fkey => $f ) {
			$val  = $s[ $fkey ] ?? '';
			$type = $f[1];
			$help = $f[2] ?? '';
			if ( 'checkbox' === $type ) {
				$id = 'f-' . md5( $fkey );
				echo '<p class="tes-field"><input type="hidden" name="s[' . esc_attr( $fkey ) . ']" value="0"><label for="' . esc_attr( $id ) . '"><input type="checkbox" id="' . esc_attr( $id ) . '" name="s[' . esc_attr( $fkey ) . ']" value="1"' . checked( (int) $val, 1, false ) . '> <strong>' . esc_html( $f[0] ) . '</strong></label>';
				if ( $help ) {
					echo '<span class="description">' . esc_html( $help ) . '</span>';
				}
				echo '</p>';
			} else {
				self::field( $f[0], 's[' . $fkey . ']', $val, $type, $help );
			}
		}

		if ( 'sleeves' === $key ) {
			self::sleeves_schedule_table();
		}
		echo '<div class="tes-actions">';
		echo '<button class="button button-primary" name="do" value="save">Save</button> ';
		echo '<button class="button" name="do" value="test">Save and send test to ' . esc_html( Settings::get( 'test_email' ) ) . '</button>';
		echo '</div></form>';

		echo '<aside class="tes-preview"><h2>Preview</h2><iframe title="Trigger email preview" src="' . esc_url( $preview ) . '"></iframe><p><a href="' . esc_url( $preview ) . '" target="_blank" rel="noopener">Open preview in a new tab</a></p></aside></div></div>';
	}

	public static function handle_preview_trigger() {
		if ( ! current_user_can( self::CAP ) ) {
			wp_die( 'Not allowed.' );
		}
		check_admin_referer( 'tes_mailer_preview_trigger' );
		$key = sanitize_key( $_GET['trigger'] ?? '' );
		$me  = Subscribers::get_by_email( Settings::get( 'test_email' ) ) ?: (object) array( 'email' => Settings::get( 'test_email' ), 'first_name' => 'Bryant', 'token' => str_repeat( '0', 32 ) );
		$out = self::render_trigger_sample( $key, $me );
		if ( ! $out ) {
			wp_die( 'Trigger not found.' );
		}
		header( 'Content-Type: text/html; charset=utf-8' );
		echo $out['html']; // phpcs:ignore WordPress.Security.EscapeOutput
		exit;
	}

	public static function handle_save_trigger() {
		self::guard( 'save_trigger' );
		$key = sanitize_key( $_POST['trigger'] ?? '' );
		$all = self::triggers();
		if ( ! isset( $all[ $key ] ) ) {
			self::back( 'tes-mailer-campaigns', array( 'tes_msg' => 'Trigger not found.', 'tes_err' => 1 ) );
		}
		$in  = wp_unslash( $_POST['s'] ?? array() ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput
		$out = array();
		foreach ( $all[ $key ]['fields'] as $fkey => $f ) {
			if ( ! array_key_exists( $fkey, $in ) ) {
				continue;
			}
			$v = $in[ $fkey ];
			switch ( $f[1] ) {
				case 'checkbox':
					$out[ $fkey ] = $v ? 1 : 0;
					break;
				case 'number':
					$out[ $fkey ] = absint( $v );
					break;
				case 'textarea':
					$out[ $fkey ] = sanitize_textarea_field( $v );
					break;
				default:
					$out[ $fkey ] = sanitize_text_field( $v );
			}
		}
		if ( $out ) {
			Settings::update( $out );
		}
		$synced = 'sleeves' === $key ? Generator::sync_sleeves() : array();
		$do     = sanitize_key( $_POST['do'] ?? 'save' );
		$edit = admin_url( 'admin.php?page=tes-mailer-campaigns&action=trigger&trigger=' . $key );

		if ( 'test' === $do ) {
			$to     = Settings::get( 'test_email' );
			$sub    = Subscribers::get_by_email( $to ) ?: (object) array( 'id' => 0, 'email' => $to, 'first_name' => 'Bryant', 'token' => str_repeat( '0', 32 ) );
			$sample = self::render_trigger_sample( $key, $sub );
			$res    = Mailer::send(
				$to,
				'[TEST] ' . $sample['subject'],
				Tracking::wrap( $sample['html'], 'test', 0, 0, 'test-' . $key ),
				// Mention Alerts and report tests carry the same sender name and List-Id as the real email, so Gmail filters match them.
				'mentions' === $key ? Mentions::mail_args() : ( 'report' === $key ? Report::mail_args() : ( 'share_watch' === $key ? Share_Watch::mail_args() : ( 'failure_alert' === $key ? Failure_Alert::mail_args() : array( 'one_click_url' => Subscribers::one_click_url( $sub ) ) ) ) )
			);
			$msg = is_wp_error( $res ) ? 'Test failed: ' . $res->get_error_message() : 'Saved. Test sent to ' . $to . '.';
			wp_safe_redirect( add_query_arg( array( 'tes_msg' => rawurlencode( $msg ), 'tes_err' => is_wp_error( $res ) ? 1 : 0 ), $edit ) );
			exit;
		}
		wp_safe_redirect( add_query_arg( 'tes_msg', rawurlencode( 'Settings saved.' . ( $synced ? ' Sleeve Report: ' . implode( '; ', $synced ) . '.' : '' ) ), $edit ) );
		exit;
	}

	/* ------------------------------------------------------------------
	 * Subscribers
	 * ------------------------------------------------------------------ */

	public static function page_subscribers() {
		$status = sanitize_key( $_GET['status'] ?? '' );                            // phpcs:ignore WordPress.Security.NonceVerification
		$search = sanitize_text_field( wp_unslash( $_GET['s'] ?? '' ) );            // phpcs:ignore WordPress.Security.NonceVerification
		$paged  = max( 1, absint( $_GET['paged'] ?? 1 ) );                           // phpcs:ignore WordPress.Security.NonceVerification
		$res    = Subscribers::query( array( 'status' => $status, 'search' => $search, 'paged' => $paged, 'per_page' => 50 ) );
		$counts = Subscribers::counts();
		$base   = admin_url( 'admin.php?page=tes-mailer-subscribers' );

		echo '<div class="wrap tes-admin"><h1>Subscribers</h1>';
		self::notice();
		echo '<ul class="subsubsub">';
		$links = array( '' => 'All' ) + array_combine( Subscribers::STATUSES, array_map( 'ucfirst', Subscribers::STATUSES ) ) + array( 'inactive' => 'Inactive (sunset)' );
		$parts = array();
		foreach ( $links as $key => $label ) {
			$n       = $key ? $counts[ $key ] : $counts['all'];
			$parts[] = '<li><a href="' . esc_url( $key ? add_query_arg( 'status', $key, $base ) : $base ) . '"' . ( $status === $key ? ' class="current" aria-current="page"' : '' ) . '>' . esc_html( $label ) . ' <span class="count">(' . number_format( $n ) . ')</span></a></li>';
		}
		echo implode( ' | ', $parts ) . '</ul>'; // phpcs:ignore WordPress.Security.EscapeOutput

		echo '<form method="get" class="search-form tes-search"><input type="hidden" name="page" value="tes-mailer-subscribers">';
		if ( $status ) {
			echo '<input type="hidden" name="status" value="' . esc_attr( $status ) . '">';
		}
		echo '<label class="screen-reader-text" for="tes-sub-search">Search subscribers</label><input type="search" id="tes-sub-search" name="s" value="' . esc_attr( $search ) . '"> <button class="button">Search</button></form>';

		echo '<table class="widefat striped tes-table"><thead><tr><th>Email</th><th>Name</th><th>Status</th><th>Source</th><th>Joined</th><th>Last email</th><th>Actions</th></tr></thead><tbody>';
		foreach ( $res['rows'] as $r ) {
			echo '<tr><td>' . esc_html( $r->email ) . '</td><td>' . esc_html( trim( $r->first_name . ' ' . $r->last_name ) ) . '</td><td>' . self::status_badge( $r->status ) . ( $r->inactive_at ? '<br><small>Inactive since ' . esc_html( Campaigns::utc_to_local( $r->inactive_at, 'M j, Y' ) ) . ': no campaigns</small>' : '' ) . self::optins_note( $r ) . self::optouts_note( $r ) . '</td><td>' . esc_html( $r->source ) . '</td><td>' . esc_html( Campaigns::utc_to_local( $r->created_at, 'M j, Y' ) ) . '</td><td>' . esc_html( Campaigns::utc_to_local( $r->last_sent_at, 'M j, Y' ) ) . '</td><td>'; // phpcs:ignore WordPress.Security.EscapeOutput
			echo '<form method="post" action="' . self::post_url( 'sub_action' ) . '" class="tes-inline">'; // phpcs:ignore WordPress.Security.EscapeOutput
			self::hidden( 'sub_action' );
			echo '<input type="hidden" name="id" value="' . (int) $r->id . '">';
			if ( 'subscribed' === $r->status && $r->inactive_at ) {
				echo '<button class="button button-small" name="do" value="reactivate">Reactivate</button> ';
			}
			if ( 'subscribed' === $r->status ) {
				echo '<button class="button button-small" name="do" value="unsubscribe">Unsubscribe</button> ';
			} else {
				echo '<button class="button button-small" name="do" value="subscribe">Subscribe</button> ';
			}
			echo '<button class="button button-small button-link-delete" name="do" value="delete" onclick="return confirm(\'Delete this contact for good?\')">Delete</button></form></td></tr>';
		}
		if ( ! $res['rows'] ) {
			echo '<tr><td colspan="7">No subscribers found.</td></tr>';
		}
		echo '</tbody></table>';

		$pages = (int) ceil( $res['total'] / 50 );
		if ( $pages > 1 ) {
			echo '<p class="tes-pages">' . paginate_links( array( 'base' => add_query_arg( 'paged', '%#%' ), 'format' => '', 'current' => $paged, 'total' => $pages ) ) . '</p>'; // phpcs:ignore WordPress.Security.EscapeOutput
		}

		echo '<div class="tes-columns"><section><h2>Add a subscriber</h2><form method="post" action="' . self::post_url( 'add_sub' ) . '">'; // phpcs:ignore WordPress.Security.EscapeOutput
		self::hidden( 'add_sub' );
		self::field( 'Email', 'email', '', 'email' );
		self::field( 'First name', 'first_name', '' );
		echo '<p><label><input type="checkbox" name="welcome" value="1"> Send the welcome email with a 10% code</label></p>';
		submit_button( 'Add subscriber', 'secondary', 'submit', false );
		echo '</form></section>';

		echo '<section><h2>Import a Mailchimp CSV</h2><form method="post" enctype="multipart/form-data" action="' . self::post_url( 'import' ) . '">'; // phpcs:ignore WordPress.Security.EscapeOutput
		self::hidden( 'import' );
		echo '<p class="tes-field"><label for="tes-import-file"><strong>CSV file</strong></label><input type="file" id="tes-import-file" name="csv" accept=".csv" required></p>';
		echo '<p class="tes-field"><label for="tes-import-status"><strong>Contacts in this file are</strong></label><select id="tes-import-status" name="status"><option value="">Guess from file name</option>';
		foreach ( Subscribers::STATUSES as $s ) {
			echo '<option value="' . esc_attr( $s ) . '">' . esc_html( ucfirst( $s ) ) . '</option>';
		}
		echo '</select></p>';
		submit_button( 'Import', 'secondary', 'submit', false );
		echo '</form>';
		echo '<h2>Export</h2><p>';
		foreach ( array( '' => 'Everyone', 'subscribed' => 'Subscribed only' ) as $s => $label ) {
			echo '<a class="button" href="' . esc_url( wp_nonce_url( admin_url( 'admin-post.php?action=tes_mailer_export&status=' . $s ), 'tes_mailer_export' ) ) . '">' . esc_html( $label ) . '</a> ';
		}
		echo '</p></section></div></div>';
	}

	public static function handle_sub_action() {
		self::guard( 'sub_action' );
		$id  = absint( $_POST['id'] ?? 0 );
		$sub = Subscribers::get( $id );
		$do  = sanitize_key( $_POST['do'] ?? '' );
		if ( $sub && 'unsubscribe' === $do ) {
			Subscribers::unsubscribe( $sub, 'admin' );
		} elseif ( $sub && 'reactivate' === $do ) {
			Subscribers::mark_active( $sub->id );
		} elseif ( $sub && 'subscribe' === $do ) {
			Subscribers::subscribe( $sub->email, array( 'welcome' => false ) );
		} elseif ( $sub && 'delete' === $do ) {
			Subscribers::delete( $id );
		}
		wp_safe_redirect( add_query_arg( 'tes_msg', rawurlencode( 'Updated ' . ( $sub ? $sub->email : '' ) ), wp_get_referer() ?: admin_url( 'admin.php?page=tes-mailer-subscribers' ) ) );
		exit;
	}

	public static function handle_add_sub() {
		self::guard( 'add_sub' );
		$res = Subscribers::subscribe(
			sanitize_email( wp_unslash( $_POST['email'] ?? '' ) ),
			array(
				'first_name' => sanitize_text_field( wp_unslash( $_POST['first_name'] ?? '' ) ),
				'source'     => 'admin',
				'welcome'    => ! empty( $_POST['welcome'] ),
			)
		);
		self::back( 'tes-mailer-subscribers', array( 'tes_msg' => 'invalid' === $res['result'] ? 'That email is not valid.' : 'Subscriber ' . $res['result'] . '.', 'tes_err' => 'invalid' === $res['result'] ? 1 : 0 ) );
	}

	public static function handle_import() {
		self::guard( 'import' );
		$file = $_FILES['csv'] ?? null; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput
		if ( ! $file || UPLOAD_ERR_OK !== $file['error'] || ! is_uploaded_file( $file['tmp_name'] ) ) {
			self::back( 'tes-mailer-subscribers', array( 'tes_msg' => 'Upload failed.', 'tes_err' => 1 ) );
		}
		$status = sanitize_key( $_POST['status'] ?? '' ) ?: Importer::status_from_filename( sanitize_file_name( $file['name'] ) );
		$res    = $status ? Importer::import( $file['tmp_name'], $status ) : new \WP_Error( 'status', 'Pick a status for this file.' );
		if ( is_wp_error( $res ) ) {
			self::back( 'tes-mailer-subscribers', array( 'tes_msg' => $res->get_error_message(), 'tes_err' => 1 ) );
		}
		self::back( 'tes-mailer-subscribers', array( 'tes_msg' => sprintf( 'Imported as %s: %d added, %d updated, %d skipped.', $status, $res['added'], $res['updated'], $res['skipped'] ) ) );
	}

	public static function handle_export() {
		if ( ! current_user_can( self::CAP ) ) {
			wp_die( 'Not allowed.' );
		}
		check_admin_referer( 'tes_mailer_export' );
		$status = sanitize_key( $_GET['status'] ?? '' );
		Importer::export( in_array( $status, Subscribers::STATUSES, true ) ? $status : '' );
	}

	/* ------------------------------------------------------------------
	 * Carts
	 * ------------------------------------------------------------------ */

	public static function page_carts() {
		global $wpdb;
		$rows = $wpdb->get_results( 'SELECT * FROM ' . DB::table( 'carts' ) . ' ORDER BY id DESC LIMIT 100' );
		echo '<div class="wrap tes-admin"><h1>Abandoned Carts</h1><p>Carts save when a shopper types an email at checkout. Reminders go out after ' . (int) Settings::get( 'abandoned_delay1' ) . ' minutes and ' . (int) round( Settings::get( 'abandoned_delay2' ) / 60 ) . ' hours if no order arrives.</p>';
		echo '<table class="widefat striped tes-table"><thead><tr><th>Email</th><th>Items</th><th>Total</th><th>Status</th><th>Reminders</th><th>Clicked</th><th>Last update</th></tr></thead><tbody>';
		foreach ( $rows as $r ) {
			$items = json_decode( (string) $r->items, true ) ?: array();
			$names = array_map( static fn( $i ) => get_the_title( $i['product_id'] ) . ' ×' . (int) $i['quantity'], $items );
			echo '<tr><td>' . esc_html( $r->email ) . '</td><td>' . esc_html( implode( ', ', $names ) ) . '</td><td>' . esc_html( wp_strip_all_tags( wc_price( $r->total ) ) ) . '</td><td>' . self::status_badge( $r->status ) . '</td><td>' . (int) $r->reminders . '</td><td>' . ( $r->clicked ? 'Yes' : 'No' ) . '</td><td>' . esc_html( Campaigns::utc_to_local( $r->updated_at ) ) . '</td></tr>'; // phpcs:ignore WordPress.Security.EscapeOutput
		}
		if ( ! $rows ) {
			echo '<tr><td colspan="7">No carts yet.</td></tr>';
		}
		echo '</tbody></table></div>';
	}

	/* ------------------------------------------------------------------
	 * Settings
	 * ------------------------------------------------------------------ */

	private static function setting_groups() {
		return array(
			'Sending'               => array(
				'sending_paused'   => array( 'Pause all sending (master switch)', 'checkbox', 'While checked, the queue sends nothing. Newsletters, welcome, cart, and review emails wait.' ),
				'from_name'        => array( 'From name', 'text' ),
				'from_email'       => array( 'From email', 'email' ),
				'reply_to'         => array( 'Reply-to (optional)', 'email' ),
				'test_email'       => array( 'Send test emails to', 'email' ),
				'proof_hours'      => array( 'Proof copy before each campaign (hours ahead)', 'number', 'Every campaign with a send time sends one "[PROOF]" copy to the test address this many hours before it goes out. A campaign built later than that gets its proof right away. A new send time sends a new proof. 0 turns proofs off. Welcome, cart, and other one-to-one emails do not send proofs.' ),
				'newsletter_send_time' => array( 'Send time for scheduled emails (24h, site time)', 'text', 'The newsletter, weekly recap, Coming Up, Sleeve Report, and sale all send at this time.' ),
				'yt_api_key'           => array( 'YouTube API key (blank = theme key)', 'password' ),
				'postal_address'   => array( 'Mailing address in the email footer', 'textarea', 'One line per address line. US law requires an address in marketing email.' ),
				'per_hour'         => array( 'Emails per hour, all kinds', 'number', 'DreamHost allows about 100 per hour.' ),
				'reserve_per_hour' => array( 'Kept free each hour for order emails', 'number', 'The newsletter never uses these.' ),
				'sunset_days'      => array( 'Stop campaigns after this many days with no opens or clicks', 'number', 'Inactive subscribers stay subscribed and still get order emails. A signup or preferences save brings them back. 0 = off.' ),
				'engaged_days'     => array( 'Send campaigns only to people active in this many days', 'number', 'Active means an open, a click, a signup, or a preferences save. Everyone else stays subscribed and still gets order emails. The weekly recap always goes to everyone who chose it. 0 = off.' ),
				'transport'        => array( 'Send through', 'select', '', array( 'mail' => 'This server (PHP mail)', 'smtp' => 'An SMTP mailbox' ) ),
				'smtp_host'        => array( 'SMTP host', 'text' ),
				'smtp_port'        => array( 'SMTP port', 'number' ),
				'smtp_secure'      => array( 'SMTP security', 'select', '', array( 'tls' => 'TLS (587)', 'ssl' => 'SSL (465)', '' => 'None' ) ),
				'smtp_user'        => array( 'SMTP username', 'text' ),
				'smtp_pass'        => array( 'SMTP password', 'password' ),
				'dkim_sign_all'    => array( 'Sign all site email with DKIM', 'checkbox' ),
				'style_wc_emails'  => array( 'Use the TES design for WooCommerce emails', 'checkbox' ),
			),
			'Monthly newsletter'    => array(
				'newsletter_gen_day'   => array( 'Build the draft on day', 'number' ),
				'newsletter_send_day'  => array( 'Send on day', 'number' ),
				'newsletter_auto_send' => array( 'Send automatically if I do not approve in time', 'checkbox' ),
				'newsletter_window_days' => array( 'Rank videos from the last N days', 'number' ),
				'min_video_seconds'    => array( 'Skip videos shorter than (seconds)', 'number', 'Keeps Shorts out.' ),
				'subjects'             => array( 'Subject lines (one per line, rotates monthly)', 'textarea', 'The email is a recap of last month. Tokens: {PrevMonth} or {PREVMONTH} = the month the videos are from (November on the December 1 email). {Month} or {MONTH} = the send month.' ),
				'headlines'            => array( 'Headlines (one per line, rotates monthly)', 'textarea', 'Same tokens as the subject lines. Use {PREVMONTH} to name the month the videos are from.' ),
				'intro'                => array( 'Intro text', 'textarea' ),
				'featured_product_id'  => array( 'Featured product ID', 'number', 'Default: Mini-Token Combo Pack.' ),
				'featured_product_text'=> array( 'Featured product blurb', 'textarea', 'Blank = the product short description.' ),
			),
			'Year in Storm'         => array(
				'yearly_enabled'       => array( 'Build the annual "Year in Storm" recap in December', 'checkbox' ),
				'yearly_gen_day'       => array( 'Build Year in Storm draft on December day', 'number', 'Default: 20 (December 20).' ),
				'yearly_send_day'      => array( 'Planned Year in Storm send on December day', 'number', 'Default: 28 (December 28).' ),
				'yearly_subject'       => array( 'Year in Storm subject line', 'text', 'Tokens: {YEAR}, {Year}' ),
				'yearly_headline'      => array( 'Year in Storm headline', 'text' ),
				'yearly_intro'         => array( 'Year in Storm intro text', 'textarea' ),
			),
			'Recording Queue email' => array(
				'recording_enabled'    => array( 'Send "Coming Up on the Channel" twice a month', 'checkbox' ),
				'recording_days'       => array( 'Send on these days of the month', 'text', 'Comma-separated. Default: 8,22. Sends at the newsletter send time.' ),
				'recording_auto_send'  => array( 'Schedule automatically (no approval)', 'checkbox', 'Off: each email waits in Campaigns for you to approve it. You get a Mac push either way.' ),
				'recording_skip_dates' => array( 'Skip these send dates', 'text', 'YYYY-MM-DD, comma-separated. Example: 2026-11-22.' ),
				'recording_subjects'   => array( 'Subject lines (one per line, rotates every send)', 'textarea', 'Tokens: {NEXT_DECK}, {QUEUE_COUNT}. Blank = reuse the last send\'s subject.' ),
				'recording_preheaders' => array( 'Preheaders (one per line, rotates every send)', 'textarea', 'Line 1 sends with subject line 1, and so on. Tokens: {NEXT_DECK}, {QUEUE_COUNT}. Blank = reuse the last send\'s preheader.' ),
				'recording_lead_days'  => array( 'Build each email this many days ahead', 'number', 'Default: 3.' ),
				'recording_count'      => array( 'Decks shown in the email', 'number', 'Default: 8. The rest are counted as "more in the queue".' ),
				'recording_capacity'   => array( 'Decks you record per month', 'number', 'Set this to show "Only X recording slots left this month." 0 hides that line.' ),
				'recording_product_id' => array( 'Donation deck product ID', 'number', 'Default: 256285 (YouTube Donation Decks). New orders add a "details pending" row to the queue.' ),
			),
			'Mention Alerts' => array(
				'mentions_enabled'         => array( 'Send Mention Alerts every day', 'checkbox', 'One email with new public mentions from Bluesky, YouTube, MTGGoldfish, and Google Alerts. Days with nothing new send no email.' ),
				'mentions_to'              => array( 'Send to', 'email', 'Blank = the test address in Settings.' ),
				'mentions_send_time'       => array( 'Send time (24h, site time)', 'text', 'Default: 07:00.' ),
				'mentions_lookback_days'   => array( 'Look back this many days', 'number', 'Default: 3. Mentions that were already emailed are skipped, so a longer window only catches late finds.' ),
				'mentions_terms'           => array( 'Names to find (one per line)', 'textarea', 'Not case-sensitive.' ),
				'mentions_exact'           => array( 'Spellings that always count (one per line)', 'textarea', 'Case-sensitive, so "Bryant Cook" counts but "Kobe Bryant cook" does not. A lowercase line (theepicstorm) matches any case.' ),
				'mentions_context'         => array( 'Magic words (comma-separated)', 'textarea', 'Any other match counts only when the post also has one of these words. This drops weather posts about "the epic storm".' ),
				'mentions_block'           => array( 'Blocked words (comma-separated)', 'textarea', 'A post with any of these words never shows, even with a Magic word. Example: water park.' ),
				'mentions_bluesky_queries' => array( 'Bluesky searches (one per line)', 'textarea', 'domain:theepicstorm.com finds link posts. mentions:<handle> finds @-tags.' ),
				'mentions_bluesky_skip'    => array( 'Muted Bluesky handles', 'textarea', 'One per line or comma-separated. Your own handle stays here.' ),
				'mentions_youtube_queries' => array( 'YouTube searches (one per line)', 'textarea', 'Each search costs 100 of the API key\'s 10,000 daily units.' ),
				'mentions_youtube_skip'    => array( 'Muted YouTube channels', 'textarea', 'Channel names or channel IDs (UC...), one per line. Your own channel stays here.' ),
				'mentions_feeds'           => array( 'Google Alerts RSS feeds (one per line)', 'textarea', 'At google.com/alerts, set "Deliver to" to "RSS feed", then copy the RSS icon link. These cover websites, Reddit, and the X and Facebook posts that Google finds.' ),
				'mentions_goldfish_pages'  => array( 'MTGGoldfish deck pages (one per line)', 'textarea', 'Every event on the page\'s "Similar Decks" list shows once, with each place and player. Google Alerts misses some of these pages.' ),
				'mentions_skip_domains'    => array( 'Skip these sites in Google Alerts results', 'text', 'Comma-separated. A site (youtube.com) or a site and path (reddit.com/r/theepicstorm skips only that subreddit). youtube.com pages name the channel in their sidebar, and YouTube is searched directly.' ),
			),
			'Weekly Business Report' => array(
				'report_enabled'   => array( 'Send the Weekly Business Report', 'checkbox', 'One email with last week\'s store, YouTube, email, and review numbers. Each number shows the change from the week before and from the same week last year. A month line under each number shows the month so far against the same days of last month and of last year.' ),
				'report_to'        => array( 'Send to', 'email', 'Blank = the test address in Settings.' ),
				'report_day'       => array( 'Send on day of the week', 'number', '0 = Sunday ... 6 = Saturday. Default: 1 (Monday). The report always covers the last full Monday-to-Sunday week.' ),
				'report_send_time' => array( 'Send time (24h, site time)', 'text', 'Default: 08:00.' ),
				'report_yt_config' => array( 'YouTube dashboard config folder', 'text', 'The report reads the YouTube sign-in of yt.theepicstorm.com from this folder (db.php and oauth.php). It never changes them.' ),
			),
			'Podcast Share Alert' => array(
				'share_watch_enabled' => array( 'Email me when a scheduled podcast share did not run', 'checkbox', 'The website sends this, so it works when the Mac is off.' ),
				'share_watch_to'      => array( 'Send to', 'email', 'Blank = the test address in Settings.' ),
				'share_watch_grace'   => array( 'Wait this many minutes after the scheduled time', 'number', 'Default: 20. The minimum is 5.' ),
			),
			'Failure Alert' => array(
				'failure_alert_enabled' => array( 'Email me when a failure waits for the Mac', 'checkbox', 'The website sends this, so it works when the Mac is off.' ),
				'failure_alert_to'      => array( 'Send to', 'email', 'Blank = the test address in Settings.' ),
				'failure_alert_wait'    => array( 'Wait this many minutes for the Mac', 'number', 'Default: 30. The minimum is 10.' ),
				'failure_alert_queue'   => array( 'Alert file of the bots', 'text', 'Full path. Default: tes-mailer/bots_queue.txt, a link to the notifications_queue.txt of the bots account.' ),
			),
			'Weekly video recap' => array(
				'weekly_enabled'    => array( 'Build the weekly video recap', 'checkbox', 'Opt-in only: it goes to subscribers who checked "Weekly video recap" on the preferences page.' ),
				'weekly_send_day'   => array( 'Send on day of the week', 'number', '0 = Sunday ... 6 = Saturday. Default: 6. Sends at the newsletter send time.' ),
				'weekly_build_day'  => array( 'Build the draft on day of the week', 'number', 'Default: 5 (Friday).' ),
				'weekly_build_time' => array( 'Build the draft at (HH:MM)', 'text', 'Default: 13:00, one hour after the Friday upload.' ),
				'weekly_auto_send'  => array( 'Schedule automatically (no approval)', 'checkbox', 'Off: each recap waits in Campaigns for you to approve it. You get a Mac push either way.' ),
				'weekly_skip_dates' => array( 'Skip these send dates', 'text', 'YYYY-MM-DD, comma-separated.' ),
				'weekly_min_views'  => array( 'Hide view counts under', 'number', 'Default: 1000. View counts refresh from YouTube when the send starts. A video below this number shows no view count. 0 shows every count.' ),
				'weekly_headline'   => array( 'Headline', 'text' ),
				'weekly_intro'      => array( 'Intro text', 'textarea' ),
				'weekly_subjects'   => array( 'Subject lines (one per line, rotates every week)', 'textarea', 'Tokens: {DECKS} = the week\'s decks, {FIRST_DECK}, {VIDEO_COUNT}.' ),
				'weekly_preheaders' => array( 'Preheaders (one per line, rotates every week)', 'textarea', 'Line 1 sends with subject line 1, and so on. Same tokens as the subject lines.' ),
			),
			'Sleeve Report (quarterly)' => array(
				'sleeves_enabled'   => array( 'Send the Sleeve Report every year', 'checkbox', 'Unchecking this unschedules every upcoming Sleeve Report. Checking it again puts them back.' ),
				'sleeves_q1'        => array( 'Q1 email (New Year, Fresh Sleeves)', 'checkbox' ),
				'sleeves_q2'        => array( 'Q2 email (Ready for Event Season)', 'checkbox' ),
				'sleeves_q3'        => array( 'Q3 email (Keep Your Foils Flat)', 'checkbox' ),
				'sleeves_q4'        => array( 'Q4 email (Stock Up and Save)', 'checkbox' ),
				'sleeves_months'    => array( 'Send months for Q1 to Q4', 'text', 'Month numbers, comma-separated. Default: 1,4,7,10 (January, April, July, October).' ),
				'sleeves_send_day'  => array( 'Send on this day of the month', 'number', 'Default: 15. Sends at the newsletter send time.' ),
				'sleeves_lead_days' => array( 'Schedule next year\'s copy this many days ahead', 'number', 'Default: 14. You get a Mac push when it is scheduled.' ),
				'sleeves_outer_id'  => array( 'Outer sleeve product ID', 'number', 'Default: 261662 (KMC Hyper Phoenix, Blue).' ),
				'sleeves_inner_id'  => array( 'Inner sleeve product ID', 'number', 'Default: 261660 (KMC Hard Perfect Fit).' ),
			),
			'Welcome email'         => array(
				'welcome_enabled'    => array( 'Send the welcome email', 'checkbox' ),
				'welcome_subject'    => array( 'Welcome subject', 'text' ),
				'welcome_intro'      => array( 'Welcome text', 'textarea' ),
				'welcome_subject_nocode' => array( 'Welcome subject for past customers (no code)', 'text' ),
				'welcome_intro_nocode'   => array( 'Welcome text for past customers (no code)', 'textarea' ),
				'coupon_percent'     => array( 'Discount (%)', 'number' ),
				'coupon_days'        => array( 'Code expires after (days)', 'number' ),
				'coupon_first_order' => array( 'Code works on a first order only', 'checkbox' ),
				'coupon_categories'  => array( 'Code works on these categories (slugs)', 'text', 'Comma-separated. Default: merchandise.' ),
				'coupon_exclude_categories' => array( 'Code never works on these categories (slugs)', 'text', 'Comma-separated. Default: sideboard-guides.' ),
				'coupon_reminder_enabled'   => array( 'Send a reminder before the welcome code expires', 'checkbox' ),
				'coupon_reminder_days_left' => array( 'Send reminder when N days are left', 'number', 'Default: 5 (Day 25 on a 30-day code).' ),
				'coupon_reminder_subject'   => array( 'Welcome code reminder subject', 'text' ),
			),
			'Store emails'          => array(
				'abandoned_enabled'      => array( 'Send abandoned checkout reminders', 'checkbox' ),
				'abandoned_delay1'       => array( 'First reminder after (minutes)', 'number' ),
				'abandoned_delay2'       => array( 'Second reminder after (minutes)', 'number' ),
				'abandoned_subject1'     => array( 'First reminder subject', 'text' ),
				'abandoned_subject2'     => array( 'Second reminder subject', 'text' ),
				'post_purchase_enabled'  => array( 'Send the review request email', 'checkbox' ),
				'post_purchase_days'     => array( 'Send after (days)', 'number' ),
				'post_purchase_subject'  => array( 'Review request subject', 'text' ),
				'reviews_auto_approve'   => array( 'Publish reviews right away (they come from verified buyers)', 'checkbox' ),
				'winback_enabled'        => array( 'Ask "Still Want These?" before the 180-day rule stops campaigns', 'checkbox' ),
				'winback_wait_days'      => array( 'Still Want These: days to wait for a click', 'number' ),
				'winback_subject'        => array( 'Still Want These: subject', 'text' ),
				'review_reward_enabled'  => array( 'Offer a thank-you code for reviews', 'checkbox' ),
				'review_reward_percent'  => array( 'Review reward: discount on TES merch or one sideboard guide (%)', 'number' ),
				'review_reward_bonus'    => array( 'Review reward: extra discount for a second review from the same order (%)', 'number' ),
				'review_bonus_subject'   => array( 'Review reward: subject when the code goes up', 'text' ),
				'review_reward_days'     => array( 'Review reward: code expires after (days)', 'number' ),
				'review_reward_subject'  => array( 'Review reward subject', 'text' ),
				'guide_announce_enabled'     => array( 'Draft an email when a new sideboard guide is published', 'checkbox' ),
				'guide_update_enabled'       => array( 'Email past buyers when an existing sideboard guide is updated', 'checkbox' ),
				'guide_update_delay'         => array( 'Sideboard guide update batching window (minutes)', 'number', 'Combines multiple updated guides into 1 email per buyer. Default: 120.' ),
				'guide_update_subject'       => array( 'Sideboard guide update subject (1 guide)', 'text', 'Tokens: {deck}, {first_name}' ),
				'guide_update_subject_multi' => array( 'Sideboard guide update subject (multiple guides)', 'text', 'Tokens: {count}, {decks}, {first_name}' ),
			),
			'Black Friday sale'     => array(
				'sale_enabled'           => array( 'Build the Black Friday sale email every year', 'checkbox', 'Built 2 weeks before Black Friday. The coupon dates are set to Black Friday through Dec 31 at the same time.' ),
				'sale_auto_send'         => array( 'Schedule it automatically for Black Friday', 'checkbox', 'Off: it waits in Campaigns for your approval. You get a Mac push either way.' ),
				'sale_lead_days'         => array( 'Build it this many days before Black Friday', 'number', 'Default: 14.' ),
				'sale_coupon_code'       => array( 'Black Friday / Holiday promo code', 'text', 'Default: STORM25SAVE.' ),
				'sale_coupon_percent'    => array( 'Black Friday / Holiday discount (%)', 'number', 'Default: 25.' ),
				'sale_end_label'         => array( 'Black Friday / Holiday sale end date label', 'text', 'Default: December 31.' ),
			),
			'Signup popup and checkout' => array(
				'popup_enabled'      => array( 'Show the popup to first-time visitors', 'checkbox' ),
				'popup_delay'        => array( 'Show after (seconds)', 'number' ),
				'popup_scroll'       => array( 'Or after scrolling (%)', 'number' ),
				'popup_days'         => array( 'Hide for (days) after closing', 'number' ),
				'popup_headline'     => array( 'Popup headline', 'text' ),
				'popup_text'         => array( 'Popup text', 'textarea' ),
				'checkout_optin_enabled' => array( 'Show the newsletter checkbox at checkout', 'checkbox' ),
				'checkout_optin_label'   => array( 'Checkbox text', 'text' ),
			),
			'Advanced'              => array(
				'bounce_email' => array( 'Bounce address (Return-Path)', 'email', 'A mailbox only for bounces, for example bounces@theepicstorm.com.' ),
				'imap_host'    => array( 'Bounce mailbox IMAP host', 'text', 'DreamHost: imap.dreamhost.com' ),
				'imap_port'    => array( 'IMAP port', 'number' ),
				'imap_user'    => array( 'IMAP username', 'text' ),
				'imap_pass'    => array( 'IMAP password', 'password' ),
				'cf_zone'      => array( 'Cloudflare zone ID (cache purge after reviews)', 'text' ),
				'cf_token'     => array( 'Cloudflare API token', 'password' ),
				'notify_file'  => array( 'Mac notification queue file', 'text' ),
			),
		);
	}

	public static function page_settings() {
		$s = Settings::all();
		echo '<div class="wrap tes-admin"><h1>TES Mailer Settings</h1>';
		self::notice();
		echo '<form method="post" action="' . self::post_url( 'settings' ) . '">'; // phpcs:ignore WordPress.Security.EscapeOutput
		self::hidden( 'settings' );
		echo '<p>Settings for each email (subject lines, copy, and schedule) are on that email\'s page under <a href="' . esc_url( admin_url( 'admin.php?page=tes-mailer-campaigns' ) ) . '">Campaigns</a>.</p>';
		$on_email_pages = array();
		foreach ( self::triggers() as $t ) {
			$on_email_pages += $t['fields'];
		}
		foreach ( self::setting_groups() as $group => $fields ) {
			$fields = array_diff_key( $fields, $on_email_pages );
			if ( ! $fields ) {
				continue;
			}
			echo '<h2>' . esc_html( $group ) . '</h2><table class="form-table" role="presentation"><tbody>';
			foreach ( $fields as $key => $f ) {
				$id   = 'tes-set-' . $key;
				$val  = $s[ $key ] ?? '';
				$type = $f[1];
				echo '<tr><th scope="row"><label for="' . esc_attr( $id ) . '">' . esc_html( $f[0] ) . '</label></th><td>';
				if ( 'checkbox' === $type ) {
					echo '<input type="hidden" name="s[' . esc_attr( $key ) . ']" value="0"><input type="checkbox" id="' . esc_attr( $id ) . '" name="s[' . esc_attr( $key ) . ']" value="1"' . checked( (int) $val, 1, false ) . '>';
				} elseif ( 'textarea' === $type ) {
					echo '<textarea id="' . esc_attr( $id ) . '" name="s[' . esc_attr( $key ) . ']" rows="4" class="large-text">' . esc_textarea( (string) $val ) . '</textarea>';
				} elseif ( 'select' === $type ) {
					echo '<select id="' . esc_attr( $id ) . '" name="s[' . esc_attr( $key ) . ']">';
					foreach ( $f[3] as $opt => $label ) {
						echo '<option value="' . esc_attr( $opt ) . '"' . selected( (string) $val, (string) $opt, false ) . '>' . esc_html( $label ) . '</option>';
					}
					echo '</select>';
				} elseif ( 'password' === $type ) {
					echo '<input type="password" id="' . esc_attr( $id ) . '" name="s[' . esc_attr( $key ) . ']" value="" class="regular-text" autocomplete="new-password" placeholder="' . ( $val ? 'Saved. Leave blank to keep.' : '' ) . '">';
				} else {
					echo '<input type="' . esc_attr( $type ) . '" id="' . esc_attr( $id ) . '" name="s[' . esc_attr( $key ) . ']" value="' . esc_attr( (string) $val ) . '" class="regular-text" autocomplete="off">';
				}
				if ( ! empty( $f[2] ) ) {
					echo '<p class="description">' . esc_html( $f[2] ) . '</p>';
				}
				echo '</td></tr>';
			}
			echo '</tbody></table>';
		}
		submit_button( 'Save settings' );
		echo '</form></div>';
	}

	/** Upcoming Sleeve Reports, one row per quarter. */
	private static function sleeves_schedule_table() {
		global $wpdb;
		echo '<h3>Upcoming Sleeve Reports</h3><table class="widefat striped tes-table"><thead><tr><th>Quarter</th><th>Next send</th><th>Status</th><th>Email</th></tr></thead><tbody>';
		for ( $q = 1; $q <= 4; $q++ ) {
			$id = $wpdb->get_var( $wpdb->prepare( 'SELECT id FROM ' . DB::table( 'campaigns' ) . " WHERE type = 'sleeves' AND period LIKE %s AND status IN ('scheduled','review','sending') ORDER BY scheduled_at ASC LIMIT 1", '%-Q' . $q ) );
			$c  = $id ? Campaigns::get( $id ) : null;
			$on = Settings::get( 'sleeves_enabled' ) && Settings::get( 'sleeves_q' . $q );
			echo '<tr><td>Q' . (int) $q . '</td>';
			if ( $c ) {
				echo '<td>' . esc_html( Campaigns::utc_to_local( $c->scheduled_at ) ) . '</td><td>' . self::status_badge( $on ? $c->status : 'off' ) . '</td>'; // phpcs:ignore WordPress.Security.EscapeOutput
				echo '<td><a href="' . esc_url( admin_url( 'admin.php?page=tes-mailer-campaigns&action=edit&id=' . $c->id ) ) . '">' . esc_html( Campaigns::subject( $c ) ) . '</a></td>';
			} else {
				echo '<td colspan="3">' . ( $on ? 'Next year\'s copy is built and scheduled automatically ' . (int) Settings::get( 'sleeves_lead_days' ) . ' days ahead.' : 'Off' ) . '</td>';
			}
			echo '</tr>';
		}
		echo '</tbody></table>';
	}

	public static function handle_settings() {
		self::guard( 'settings' );
		$in       = wp_unslash( $_POST['s'] ?? array() ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput
		$defaults = Settings::defaults();
		$out      = array();
		foreach ( self::setting_groups() as $fields ) {
			foreach ( $fields as $key => $f ) {
				if ( ! array_key_exists( $key, $in ) ) {
					continue;
				}
				$v = $in[ $key ];
				switch ( $f[1] ) {
					case 'checkbox':
						$out[ $key ] = $v ? 1 : 0;
						break;
					case 'number':
						$out[ $key ] = absint( $v );
						break;
					case 'email':
						$out[ $key ] = sanitize_email( $v );
						break;
					case 'textarea':
						$out[ $key ] = sanitize_textarea_field( $v );
						break;
					case 'password':
						if ( '' !== $v ) {
							$out[ $key ] = sanitize_text_field( $v );
						}
						break;
					case 'select':
						$out[ $key ] = array_key_exists( $v, $f[3] ) ? $v : $defaults[ $key ];
						break;
					default:
						$out[ $key ] = sanitize_text_field( $v );
				}
			}
		}
		// A browser can autofill its own saved login into the SMTP fields. Keep the old login unless the new one works.
		$smtp_keys = array_flip( array( 'transport', 'smtp_host', 'smtp_port', 'smtp_secure', 'smtp_user', 'smtp_pass' ) );
		$old       = array_intersect_key( Settings::all(), $smtp_keys );
		$new       = array_merge( $old, array_intersect_key( $out, $smtp_keys ) );
		$smtp_err  = array_map( 'strval', $new ) !== array_map( 'strval', $old ) ? Mailer::login_error( $new ) : '';
		if ( $smtp_err ) {
			$out = array_diff_key( $out, $smtp_keys );
		}
		Settings::update( $out );
		delete_transient( 'tes_mailer_dkim_ok' );
		$changes = Generator::sync_sleeves();
		if ( $smtp_err ) {
			self::back( 'tes-mailer-settings', array( 'tes_msg' => 'The new SMTP login did not work, so the old one was kept. Your other settings were saved. ' . $smtp_err, 'tes_err' => 1 ) );
		}
		self::back( 'tes-mailer-settings', array( 'tes_msg' => 'Settings saved.' . ( $changes ? ' Sleeve Report: ' . implode( '; ', $changes ) . '.' : '' ) ) );
	}
}
