<?php
/**
 * Plugin settings, stored in one option with defaults.
 */

namespace TES_Mailer;

defined( 'ABSPATH' ) || exit;

class Settings {

	const OPTION = 'tes_mailer_settings';

	private static $cache = null;

	public static function defaults() {
		return array(
			// Sending.
			'sending_paused'         => 1, // Master switch: nothing in the queue sends until Bryant turns this off.
			'from_name'              => 'The EPIC Storm',
			'from_email'             => 'info@theepicstorm.com',
			'reply_to'               => '',
			'bounce_email'           => '',
			'test_email'             => get_option( 'admin_email' ),
			'proof_hours'            => 24,   // Send a proof copy of each campaign to test_email this many hours before it goes out. 0 = off.
			'postal_address'         => "The EPIC Storm\nPO Box 843\n26 E Genesee St\nBaldwinsville, NY 13027\nUSA",
			'per_hour'               => 90, // Total emails per hour, all kinds (DreamHost allows about 100).
			'reserve_per_hour'       => 20, // Kept free each hour for order emails, welcome, and reminders.
			'per_tick'               => 40,
			// Sunset rule: subscribers with no open, click, signup, or preferences save in this many days
			// stop getting campaigns. 0 = off. Order emails and automations still send.
			'sunset_days'            => 180,
			'winback_enabled'        => 1, // Ask "Still Want These?" before the 180-day rule stops campaigns.
			'winback_wait_days'      => 14,
			'winback_subject'        => 'Still want our emails, {first_name}?',
			// Campaigns go only to people who opened, clicked, signed up, or saved preferences in this many
			// days. 0 = off. Added after Amazon SES put the account under review for spam complaints (2026-12-29).
			'engaged_days'           => 90,
			// Open and click tracking started on this date, so nobody counts as inactive before it plus sunset_days.
			'sunset_since'           => '2026-11-16',
			'style_wc_emails'        => 1,  // Use the TES design for WooCommerce order emails.
			'transport'              => 'mail',
			'smtp_host'              => '',
			'smtp_port'              => 587,
			'smtp_secure'            => 'tls',
			'smtp_user'              => '',
			'smtp_pass'              => '',
			'dkim_selector'          => 'tes1',
			'dkim_sign_all'          => 1,

			// Monthly newsletter.
			'yt_api_key'             => '',
			'yt_channel_id'          => 'UCajJn-d7ngRJwVh1YBmHzzw',
			'newsletter_gen_day'     => 27,
			'newsletter_send_day'    => 1,
			'newsletter_send_time'   => '10:00',
			'newsletter_auto_send'   => 0,
			'newsletter_window_days' => 31,
			'min_video_seconds'      => 180,
			'headlines'              => "BRINGING THE {PREVMONTH} HEAT\nYOUR {PREVMONTH} STORM REPORT\n{PREVMONTH}'S MOST-WATCHED STORM\nTHE {PREVMONTH} TOP 3",
			'subjects'               => "BRINGING THE {PREVMONTH} HEAT 🔥 Last month's HOTTEST decks!\nYour {PrevMonth} Storm Report: the 3 most-watched decks 🌪️\nThe 3 decks everyone watched in {PrevMonth} ⚡\n{Month} is here. These were last month's biggest videos 🔥",
			'intro'                  => "Here are the three most-watched videos on the channel from the past month. If you missed any of them, now is a great time to catch up.",
			// Recording Queue and the twice-a-month "Coming Up on the Channel" email.
			'recording_enabled'      => 1,
			'recording_days'         => '8,22',   // Days of the month the email sends, at the newsletter send time.
			'recording_auto_send'    => 0,        // 0 = each email waits for approval. 1 = schedule automatically.
			'recording_lead_days'    => 3,        // Build each email this many days ahead.
			'recording_count'        => 8,        // Decks shown in the email.
			'recording_product_id'   => 256285,   // YouTube Donation Decks product.
			'recording_capacity'     => 0,        // Decks per month. 0 = no "slots left" line.
			'recording_page_id'      => 0,        // Public "Recording Queue" page (created from the Recording Queue screen).
			'prefs_page_id'          => 0,        // Email Preferences page. 0 = the page with the slug "email-preferences".
			'recording_skip_dates'   => '',       // Send dates to skip, YYYY-MM-DD, comma-separated.
			// Subject lines, one per line. Each send uses the next line. Blank = reuse the last send's subject.
			'recording_subjects'     => "Coming up on the channel: {NEXT_DECK} and more!\nUP NEXT 🔥 {NEXT_DECK} hits the channel soon\n{QUEUE_COUNT} decks on the recording queue ⚡ Here is what is next\nThe next two weeks of storm 🌪️ {NEXT_DECK} leads the way\nFresh off the queue: {NEXT_DECK} and more decks on deck ⚡\nWhat I am playing next 🔥 Your donation decks are on the list",
			// Preheaders, one per line. Line N sends with subject line N. Blank = reuse the last send's preheader.
			'recording_preheaders'   => "{QUEUE_COUNT} decks on the recording queue, including donation decks from the community.\nSee the full lineup and grab the decklists before the videos go live.\n{NEXT_DECK} is first in line. Here is everything after it.\nCommunity donation decks and new brews, with every decklist linked.\nBrew along with me: every deck on the queue has its decklist linked.\n{NEXT_DECK} leads off {QUEUE_COUNT} decks waiting to hit the channel.",
			// Weekly video recap (opt-in topic "weekly"): the week's long-form videos, every Saturday.
			'weekly_enabled'         => 1,
			'weekly_send_day'        => 6,        // 0 = Sunday ... 6 = Saturday. Sends at the newsletter send time.
			'weekly_build_day'       => 5,        // Friday: build after the Friday video is live.
			'weekly_build_time'      => '13:00',  // One hour after the noon upload.
			'weekly_auto_send'       => 0,        // 0 = each recap waits for approval. 1 = schedule automatically.
			'weekly_skip_dates'      => '',       // Send dates to skip, YYYY-MM-DD, comma-separated.
			'weekly_min_views'       => 1000,     // Hide a video's view count below this. Counts refresh from YouTube when the send starts.
			'weekly_headline'        => 'This Week on the Channel',
			'weekly_intro'           => 'Here is every new video from this week, in the order they went live. If you missed one, now is a great time to catch up.',
			// Tokens: {DECKS} = "Doomsday, Cycle Storm, and Oops", {FIRST_DECK}, {VIDEO_COUNT}. Filled when the recap is built.
			'weekly_subjects'        => "This week on the channel: {DECKS} ⚡\nYour weekly storm recap 🌪️ {VIDEO_COUNT} new videos\nMissed a video this week? {FIRST_DECK} and more 🔥\n{VIDEO_COUNT} new videos this week ⚡ {DECKS}\nTHE WEEKLY STORM 🌪️ {DECKS}\nCatch up on the week: {FIRST_DECK} and more ⚡\nYour weekend watch list 🍿 {VIDEO_COUNT} new videos\nFresh from the channel 🔥 {DECKS}",
			'weekly_preheaders'      => "Every video from this week in one place.\nCatch up on the week: {DECKS}.\nThe full week on the channel, in the order the videos went live.\nMissed one? Here are all {VIDEO_COUNT} videos from this week.\nGrab a drink and catch up on this week's videos.\nStarting with {FIRST_DECK}, here is every video from this week.\nYour Saturday morning catch-up from The EPIC Storm.\nNew decks, new games, and every video from this week.",
			// Quarterly Sleeve Report (recurs every year).
			'sleeves_enabled'        => 1,
			'sleeves_q1'             => 1,
			'sleeves_q2'             => 1,
			'sleeves_q3'             => 1,
			'sleeves_q4'             => 1,
			'sleeves_months'         => '1,4,7,10',  // Jan, Apr, Jul, Oct.
			'sleeves_send_day'       => 15,          // 15th of each of those months, at the newsletter send time.
			'sleeves_lead_days'      => 14,          // Build and schedule each year's copy this many days ahead.
			'sleeves_outer_id'       => 261662,      // KMC Hyper Phoenix Sleeves — Blue.
			'sleeves_inner_id'       => 261660,      // KMC Hard Perfect Fit Sleeves.
			'featured_product_id'    => 265769,
			'featured_product_text'  => 'Double-sided tokens built for combo players: Storm Count, every color of mana, Lotus Field copies, Pass the Turn, and more.',
			'guides_category'        => 'sideboard-guides',

			// Welcome + coupon.
			'welcome_enabled'        => 1,
			'welcome_subject'        => 'Welcome to the Storm! Here is 10% off TES merch ⚡',
			'welcome_intro'          => "Thanks for joining The EPIC Storm newsletter! Once a month you will get the most-watched videos from the channel, new sideboard guides, and the occasional deal. To say thanks, here is 10% off TES merch: the Mini-Token Combo Pack, shirts, stickers, and more.",
			// Version for past customers, who get no code (it only works on a first order).
			'welcome_subject_nocode' => 'Welcome to The EPIC Storm newsletter ⚡',
			'welcome_intro_nocode'   => "Thanks for joining The EPIC Storm newsletter, and thanks for being a customer! Once a month you will get the most-watched videos from the channel, new sideboard guides, and the occasional deal.",
			'coupon_percent'         => 10,
			'coupon_days'            => 30,
			'coupon_first_order'     => 1,
			// Same scope as the store's other coupons: TES merch only. Never sideboard guides. Card singles are outside merchandise already, except the Goldsabertooth token set, which Bryant wants included. Tutoring is not merch either.
			'coupon_categories'      => 'merchandise',
			'coupon_exclude_categories' => 'sideboard-guides',
			'coupon_reminder_enabled'   => 1,
			'coupon_reminder_days_left' => 5, // 5 days before expiry = Day 25 on a 30-day welcome code.
			'coupon_reminder_subject'   => '5 days left on your 10% TES merch code, {first_name} ⚡',

			// Black Friday / Holiday sale defaults.
			'sale_enabled'           => 1,   // Build the Black Friday sale email every year.
			'sale_auto_send'         => 1,   // 1 = schedule it automatically for Black Friday at 10am. 0 = wait for approval.
			'sale_lead_days'         => 14,  // Build it this many days before Black Friday.
			'sale_coupon_code'       => 'STORM25SAVE',
			'sale_coupon_percent'    => 25,
			'sale_end_label'         => 'December 31',

			// Year in Storm (Annual wrap-up).
			'yearly_enabled'         => 1,
			'yearly_gen_day'         => 20, // December 20.
			'yearly_send_day'        => 28, // December 28.
			'yearly_subject'         => 'YOUR {YEAR} YEAR IN STORM 🔥 The 5 most-watched decks of the year!',
			'yearly_headline'        => '{YEAR} YEAR IN STORM',
			'yearly_intro'           => 'What a year for combo! Here are the five most-watched videos on The EPIC Storm channel from {Year}, along with the sideboard guides players grabbed the most.',

			// Popup.
			'popup_enabled'          => 1,
			'popup_delay'            => 15,
			'popup_scroll'           => 40,
			'popup_days'             => 30,
			'popup_headline'         => 'Take 10% Off TES Merch',
			'popup_text'             => 'Join the newsletter for the top storm videos every month, new sideboard guides, and a one-time 10% code for TES merch.',

			// Abandoned checkout.
			'abandoned_enabled'      => 1,
			'abandoned_delay1'       => 60,
			'abandoned_delay2'       => 1440,
			'abandoned_subject1'     => 'Did something go wrong at checkout?',
			'abandoned_subject2'     => 'Your cart is still waiting for you',

			// Post-purchase + reviews.
			'post_purchase_enabled'  => 1,
			'post_purchase_days'     => 7,
			'post_purchase_subject'  => 'Get {percent}% off for a quick review, {first_name}',
			'reviews_auto_approve'   => 1,
			// A thank-you code for an honest review (any star rating), one reward per order.
			'review_reward_enabled'  => 1,
			'review_reward_percent'  => 20,
			'review_reward_bonus'    => 5, // Added to the same code for a second review from the same order. 0 = off.
			'review_bonus_subject'   => 'Your code is now {percent}% off, {first_name}',
			'review_reward_days'     => 30,
			'review_reward_subject'  => 'Thanks for your review, {first_name}! Here is your code',

			// Checkout opt-in.
			'checkout_optin_enabled' => 1,
			'checkout_optin_label'   => 'Send me the monthly newsletter with top videos, new sideboard guides, and deals.',

			// New sideboard guide announcement drafts + guide updates.
			'guide_announce_enabled'     => 1,
			'guide_update_enabled'       => 1,
			'guide_update_delay'         => 120, // Minutes to wait so multiple guide updates batch into one email per buyer.
			'guide_update_subject'       => 'The {deck} Sideboard Guide was recently updated ⚡',
			'guide_update_subject_multi' => '{count} of your Sideboard Guides were recently updated ⚡',

			// Cache purge for new reviews (optional).
			'cf_zone'                => '',
			'cf_token'               => '',

			// Bounce mailbox (optional, IMAP).
			'imap_host'              => '',
			'imap_port'              => 993,
			'imap_user'              => '',
			'imap_pass'              => '',

			// Mention Alerts: one daily email to Bryant with new public mentions (Mentions class).
			'mentions_enabled'         => 1,
			'mentions_to'              => '',      // Blank = the test address.
			'mentions_send_time'       => '07:00', // Site time (24h).
			'mentions_lookback_days'   => 3,       // Each run looks this far back; already-sent mentions are skipped.
			'mentions_terms'           => "bryant cook\nthe epic storm\ntheepicstorm\nlegacy tes\nUCajJn-d7ngRJwVh1YBmHzzw", // Last line: the channel ID in youtube.com/channel/ links.
			'mentions_exact'           => "Bryant Cook\nBryant_Cook\nBryantCook\nThe EPIC Storm\ntheepicstorm\nUCajJn-d7ngRJwVh1YBmHzzw",
			'mentions_block'           => 'water park, waterpark, surge slide, fusion arena, fusionarenagame, epic storm set',
			'mentions_context'         => 'mtg, magic, gathering, legacy, vintage, pauper, modern, premodern, commander, cedh, mtgo, storm count, tendrils, combo, decklist, deck, sideboard, league, hogaak, storm deck',
			'mentions_bluesky_queries' => "\"the epic storm\"\n\"bryant cook\"\ntheepicstorm\ndomain:theepicstorm.com\nmentions:bryant-cook.theepicstorm.com\n\"legacy tes\"\nbryant_cook",
			'mentions_bluesky_skip'    => 'bryant-cook.theepicstorm.com',
			'mentions_youtube_queries' => "\"the epic storm\"\n\"bryant cook\"\ntheepicstorm\n\"legacy tes\"",
			'mentions_youtube_skip'    => "UCajJn-d7ngRJwVh1YBmHzzw\nPopUpPauperMTG\nUCx4gUqQQxZ57bdm3tYaUAbA\nFusion Arena",
			'mentions_feeds'           => "https://www.google.com/alerts/feeds/14894327345120598336/5000161258576420723\nhttps://www.google.com/alerts/feeds/14894327345120598336/8696134953447863891\nhttps://www.google.com/alerts/feeds/14894327345120598336/12310247214438130048\nhttps://www.google.com/alerts/feeds/14894327345120598336/16917081702939721202",
			'mentions_goldfish_pages'  => 'https://www.mtggoldfish.com/archetype/legacy-the-epic-storm',
			'mentions_skip_domains'    => 'youtube.com, theepicstorm.com, reddit.com/r/theepicstorm, tcgcontender.com, x.com/bryant_cook, twitter.com/bryant_cook, x.com/mtgtheepicstorm, twitter.com/mtgtheepicstorm, bsky.app/profile/bryant-cook.theepicstorm.com, facebook.com/groups/mtgtheepicstorm, facebook.com/mtgtheepicstorm, twitch.tv/mtgtheepicstorm, moxfield.com/users/theepicstorm, instagram.com/bryant_cook, instagram.com/mtgtheepicstorm, threads.net/@bryant_cook, threads.net/@mtgtheepicstorm, tiktok.com/@bryant_cook, tiktok.com/@mtgtheepicstorm',
			// Weekly Business Report: one weekly email to Bryant with last week's numbers (Report class).
			'report_enabled'           => 1,
			'report_to'                => '',      // Blank = the test address.
			'report_day'               => 1,       // 0 = Sunday ... 6 = Saturday.
			'report_send_time'         => '08:00', // Site time (24h).
			'report_yt_config'         => '/home/theepicstorm/TES-YouTube-Manager/config', // The YouTube dashboard's config folder (its sign-in).

			// Podcast Share Alert: an email to Bryant when the scheduled podcast share did not run (Share_Watch class).
			'share_watch_enabled'      => 1,
			'share_watch_to'           => '',      // Blank = the test address.
			'share_watch_grace'        => 20,      // Minutes after the scheduled time.
			// Failure Alert: an email to Bryant when a problem waits and the Mac does not show it.
			'failure_alert_enabled'    => 1,
			'failure_alert_to'         => '',      // Blank = the test address.
			'failure_alert_wait'       => 30,      // Minutes that a problem waits for the Mac.
			// A link on the server to the bots account's notifications_queue.txt.
			'failure_alert_queue'      => trailingslashit( dirname( ABSPATH ) ) . 'tes-mailer/bots_queue.txt',

			// Mac push notifications queue file (read by poll_yt_notifications.sh).
			'notify_file'            => trailingslashit( dirname( ABSPATH ) ) . 'tes-mailer/notifications_queue.txt',
		);
	}

	public static function all() {
		if ( null === self::$cache ) {
			$saved       = get_option( self::OPTION, array() );
			self::$cache = wp_parse_args( is_array( $saved ) ? $saved : array(), self::defaults() );
		}
		return self::$cache;
	}

	public static function get( $key ) {
		$all = self::all();
		return $all[ $key ] ?? null;
	}

	/**
	 * Save changed values. Only values that differ from the defaults are stored,
	 * so later changes to a default in the code still reach the site.
	 */
	public static function update( array $values ) {
		$saved    = get_option( self::OPTION, array() );
		$saved    = is_array( $saved ) ? $saved : array();
		$defaults = self::defaults();
		foreach ( $values as $key => $value ) {
			if ( array_key_exists( $key, $defaults ) && (string) $defaults[ $key ] === (string) $value ) {
				unset( $saved[ $key ] );
			} else {
				$saved[ $key ] = $value;
			}
		}
		update_option( self::OPTION, $saved, true );
		self::$cache = null;
	}

	/** YouTube API key: plugin setting first, then the theme constant. */
	public static function yt_key() {
		$key = self::get( 'yt_api_key' );
		if ( ! $key && defined( 'TES_YT_API_KEY' ) ) {
			$key = TES_YT_API_KEY;
		}
		return $key;
	}

	/**
	 * Mailing address for the email footer. US law (CAN-SPAM) requires one in marketing email.
	 * Uses the "postal_address" setting, one line per address line, joined with " · ".
	 * Falls back to the WooCommerce store address.
	 */
	public static function postal_address( $for_maps = false ) {
		$lines = array_values( array_filter( array_map( 'trim', explode( "\n", (string) self::get( 'postal_address' ) ) ) ) );
		if ( $lines ) {
			// For a map search, drop the business name (first line).
			return $for_maps ? implode( ', ', array_slice( $lines, 1 ) ) : implode( ' · ', $lines );
		}
		$parts = array_filter(
			array(
				get_option( 'woocommerce_store_address' ),
				get_option( 'woocommerce_store_city' ),
				trim( str_replace( 'US:', '', (string) get_option( 'woocommerce_default_country' ) ) . ' ' . get_option( 'woocommerce_store_postcode' ) ),
			)
		);
		return implode( ', ', $parts );
	}

	/** Site timezone helpers. */
	public static function tz() {
		return wp_timezone();
	}
}
