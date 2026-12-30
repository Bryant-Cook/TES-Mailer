<?php
/**
 * Builds next month's newsletter draft automatically.
 *
 * On the generation day (default the 27th), it pulls the 3 most-watched
 * long-form videos from the last month, writes the subject and blurbs,
 * picks sideboard guides, a review quote, and the featured product, then
 * saves the campaign as "review" and sends a Mac push.
 */

namespace TES_Mailer;

defined( 'ABSPATH' ) || exit;

class Generator {

	/** "2026-12" for the month after today. */
	public static function next_period() {
		$now = new \DateTimeImmutable( 'first day of next month', Settings::tz() );
		return $now->format( 'Y-m' );
	}

	public static function maybe_generate() {
		if ( (int) wp_date( 'j' ) >= (int) Settings::get( 'newsletter_gen_day' ) ) {
			$period = self::next_period();
			if ( ! Campaigns::get_by_period( $period, 'newsletter' ) ) {
				self::generate( $period );
			}
		}
		if ( Settings::get( 'sleeves_enabled' ) ) {
			self::maybe_generate_sleeves();
		}
		if ( Settings::get( 'recording_enabled' ) ) {
			self::maybe_generate_recording();
		}
		if ( Settings::get( 'sale_enabled' ) ) {
			self::maybe_generate_sale();
		}
		if ( Settings::get( 'yearly_enabled' ) && 12 === (int) wp_date( 'n' ) && (int) wp_date( 'j' ) >= (int) Settings::get( 'yearly_gen_day' ) ) {
			$year = wp_date( 'Y' );
			if ( ! Campaigns::get_by_period( $year, 'year_in_review' ) ) {
				self::generate_yearly( $year );
			}
		}
	}

	/** @return int|\WP_Error Campaign ID. */
	public static function generate( $period, $force = false ) {
		$existing = Campaigns::get_by_period( $period );
		if ( $existing && ! $force ) {
			return (int) $existing->id;
		}
		if ( $existing && in_array( $existing->status, array( 'sending', 'sent' ), true ) ) {
			return new \WP_Error( 'sent', 'That newsletter already went out.' );
		}

		$videos = YouTube::top_videos( (int) Settings::get( 'newsletter_window_days' ), 3 );
		if ( is_wp_error( $videos ) ) {
			Notify::push( 'Newsletter draft failed: YouTube error. ' . $videos->get_error_message() );
			return $videos;
		}
		if ( count( $videos ) < 1 ) {
			Notify::push( 'Newsletter draft failed: no long-form videos found in the last month.' );
			return new \WP_Error( 'empty', 'No videos found.' );
		}

		$fields = self::build( $period, $videos );

		if ( $existing ) {
			Campaigns::update( $existing->id, $fields );
			$id = (int) $existing->id;
		} else {
			$id = Campaigns::create( array_merge( $fields, array( 'type' => 'newsletter', 'period' => $period ) ) );
		}

		Notify::push(
			sprintf(
				'%s newsletter draft is ready. Top video: %s. Review it in WP Admin > TES Mailer.',
				self::month( $period ),
				$videos[0]['title']
			),
			Notify::edit_url( $id ),
			Notify::campaign_action( $id )
		);
		return $id;
	}

	/**
	 * Month name for a period ("2026-12" -> "December"). $offset -1 gives the
	 * month before, and $format 'F Y' adds the year ("November 2026").
	 */
	public static function month( $period, $offset = 0, $format = 'F' ) {
		$dt = new \DateTimeImmutable( $period . '-01', Settings::tz() );
		if ( $offset ) {
			$dt = $dt->modify( $offset . ' month' );
		}
		return wp_date( $format, $dt->getTimestamp() + 43200, Settings::tz() );
	}

	/**
	 * Swap the month tokens. The period is the send month, but the newsletter
	 * is a recap of the month before. {PrevMonth} and {PREVMONTH} name the
	 * month the videos are from (November on the December 1 email).
	 * {Month} and {MONTH} name the send month.
	 */
	public static function fill( $text, $period ) {
		$m = self::month( $period );
		$p = self::month( $period, -1 );
		return strtr(
			$text,
			array(
				'{MONTH}'     => strtoupper( $m ),
				'{Month}'     => $m,
				'{month}'     => $m,
				'{PrevMonth}' => $p,
				'{PREVMONTH}' => strtoupper( $p ),
			)
		);
	}

	/** Pick a line from a multi-line setting, rotating by month. */
	private static function rotate( $setting, $period ) {
		$lines = array_values( array_filter( array_map( 'trim', explode( "\n", (string) Settings::get( $setting ) ) ) ) );
		if ( ! $lines ) {
			return '';
		}
		$i = ( (int) substr( $period, 5, 2 ) + (int) substr( $period, 0, 4 ) ) % count( $lines );
		return self::fill( $lines[ $i ], $period );
	}

	/**
	 * Intro text. Mentions sideboard guides only when a featured video has a
	 * matching guide, so the email never promises a guide that does not exist.
	 */
	private static function intro( $period, $videos ) {
		$text   = self::fill( (string) Settings::get( 'intro' ), $period );
		$guided = array_values( array_filter( $videos, static fn( $v ) => ! empty( $v['guide_id'] ) ) );
		if ( 1 === count( $guided ) ) {
			$text .= ' There is a sideboard guide for ' . Products::short_name( get_the_title( $guided[0]['guide_id'] ) ) . ' if you want the full matchup plan.';
		} elseif ( count( $guided ) > 1 ) {
			$text .= ' Look for the Sideboard Guide button on the decks that have a guide.';
		}
		return $text;
	}

	public static function build( $period, $videos ) {
		$featured_guides = array_filter( wp_list_pluck( $videos, 'guide_id' ) );
		$guides          = Products::best_sellers( Settings::get( 'guides_category' ), 3, 90, $featured_guides );

		$data = array(
			// The eyebrow names the send month (the December email). The headline, subheading, and preheader name the recap month.
			'eyebrow'          => 'THE MONTHLY STORM REPORT · ' . strtoupper( self::month( $period ) ) . ' ' . substr( $period, 0, 4 ),
			'headline'         => self::rotate( 'headlines', $period ),
			'subheadline'      => self::month( $period, -1 ) . "'s hottest decks 🔥",
			'intro'            => self::intro( $period, $videos ),
			'videos'           => $videos,
			'guides_title'     => 'Best-Selling Sideboard Guides',
			'guides_text'      => 'Matchup-by-matchup sideboard plans for the decks we play the most.',
			'guides'           => $guides,
			'product_id'       => (int) Settings::get( 'featured_product_id' ),
			'product_eyebrow'  => 'SHOP THE STORM',
			'review_id'        => Reviews::pick_quote_id(),
		);

		return array(
			'subject'      => self::rotate( 'subjects', $period ),
			'preheader'    => '#1 in ' . self::month( $period, -1 ) . ': ' . $videos[0]['title'],
			'data'         => $data,
			'status'       => 'review',
			'scheduled_at' => Campaigns::planned_send_utc( $period ),
		);
	}

	/**
	 * Build the "Year in Storm" annual recap draft (Top 5 videos of the last 365 days).
	 *
	 * @param string|int|null $year  Four-digit year (e.g. "2026"). Defaults to current year.
	 * @param bool            $force Rebuild even if a draft exists.
	 * @return int|\WP_Error Campaign ID.
	 */
	public static function generate_yearly( $year = null, $force = false ) {
		$year     = $year ? (string) (int) $year : wp_date( 'Y' );
		$existing = Campaigns::get_by_period( $year, 'year_in_review' );
		if ( $existing && ! $force ) {
			return (int) $existing->id;
		}
		if ( $existing && in_array( $existing->status, array( 'sending', 'sent' ), true ) ) {
			return new \WP_Error( 'sent', 'That Year in Storm recap already went out.' );
		}

		$videos = YouTube::top_videos( 365, 5 );
		if ( is_wp_error( $videos ) ) {
			Notify::push( 'Year in Storm draft failed: YouTube error. ' . $videos->get_error_message() );
			return $videos;
		}
		if ( count( $videos ) < 1 ) {
			Notify::push( 'Year in Storm draft failed: no long-form videos found.' );
			return new \WP_Error( 'empty', 'No videos found.' );
		}

		$tokens = array(
			'{YEAR}' => $year,
			'{Year}' => $year,
			'{year}' => $year,
		);
		$intro  = strtr( (string) Settings::get( 'yearly_intro' ), $tokens );
		$guided = array_values( array_filter( $videos, static fn( $v ) => ! empty( $v['guide_id'] ) ) );
		if ( 1 === count( $guided ) ) {
			$intro .= ' There is a sideboard guide for ' . Products::short_name( get_the_title( $guided[0]['guide_id'] ) ) . ' if you want the full matchup plan.';
		} elseif ( count( $guided ) > 1 ) {
			$intro .= ' Look for the Sideboard Guide button on the decks that have a guide.';
		}

		$featured_guides = array_filter( wp_list_pluck( $videos, 'guide_id' ) );
		$guides          = Products::best_sellers( Settings::get( 'guides_category' ), 3, 365, $featured_guides );

		$data = array(
			'eyebrow'         => 'THE ANNUAL STORM REPORT · ' . $year . ' YEAR IN STORM',
			'headline'        => strtr( (string) Settings::get( 'yearly_headline' ), $tokens ),
			'subheadline'     => 'The ' . count( $videos ) . ' most-watched decks of ' . $year . ' 🔥',
			'intro'           => $intro,
			'videos'          => $videos,
			'guides_title'    => 'Top Sideboard Guides of ' . $year,
			'guides_text'     => 'The matchup-by-matchup sideboard guides players grabbed the most this year.',
			'guides'          => $guides,
			'product_id'      => (int) Settings::get( 'featured_product_id' ),
			'product_eyebrow' => 'SHOP THE STORM',
			'review_id'       => Reviews::pick_quote_id(),
		);

		$fields = array(
			'subject'      => strtr( (string) Settings::get( 'yearly_subject' ), $tokens ),
			'preheader'    => '#1 video of ' . $year . ': ' . $videos[0]['title'],
			'data'         => $data,
			'status'       => 'review',
			'scheduled_at' => Campaigns::planned_yearly_send_utc( $year ),
		);

		if ( $existing ) {
			Campaigns::update( $existing->id, $fields );
			$id = (int) $existing->id;
		} else {
			$id = Campaigns::create( array_merge( $fields, array( 'type' => 'year_in_review', 'period' => $year ) ) );
		}

		Notify::push(
			sprintf(
				'%s Year in Storm draft is ready. #1 video of the year: %s. Review it in WP Admin > TES Mailer.',
				$year,
				$videos[0]['title']
			),
			Notify::edit_url( $id ),
			Notify::campaign_action( $id )
		);
		return $id;
	}

	/* ------------------------------------------------------------------
	 * Quarterly Sleeve Report (recurs every year)
	 * ------------------------------------------------------------------ */

	/**
	 * Default copy for each quarter. {YEAR} and {MAX_SAVE} fill in when the
	 * email sends, so the year and the bulk discount are always current.
	 */
	public static function sleeves_variants() {
		$shared = array(
			'outer_role'   => 'The outer sleeve. Matte back with a smooth, non-sticky shuffle. 100 per pack.',
			'inner_role'   => 'The inner sleeve. Firmer than regular Perfect Fits, acid-free and PVC-free. 50 per pack.',
			'story_label'  => 'Why I swear by them',
			'story'        => "I've used KMC Hard Perfects for nearly a decade now, and I swear by them.",
			'story_points' => "They protect your cards from water damage.\nThey hold up against opponents who shuffle poorly or too hard.\nThey can even help flatten foils.",
		);
		return array(
			1 => array_merge(
				$shared,
				array(
					'subject'     => "New year, fresh sleeves 🛡️ The setup I've used for a decade",
					'preheader'   => 'KMC Hard Perfects inside, Hyper Phoenix outside, and how to save up to {MAX_SAVE}% in bulk.',
					'eyebrow'     => 'THE SLEEVE REPORT · WINTER {YEAR}',
					'headline'    => 'New Year, Fresh Sleeves',
					'subheadline' => 'The double-sleeve setup I trust at every event',
					'intro'       => 'A new year is a great excuse to resleeve your main deck. Here is the exact setup I play with: KMC Hard Perfect Fit sleeves on the inside and KMC Hyper Phoenix sleeves on the outside.',
					'closing'     => 'If your sleeves are scuffed, sticky, or splitting, start the year with a fresh set. Your cards will thank you.',
				)
			),
			2 => array_merge(
				$shared,
				array(
					'subject'     => 'Event season is here. Are your cards protected? 🛡️',
					'preheader'   => 'Spilled drinks and rough shufflers come with every event. Here is how I protect my decks.',
					'eyebrow'     => 'THE SLEEVE REPORT · SPRING {YEAR}',
					'headline'    => 'Ready for Event Season',
					'subheadline' => 'Long days, crowded tables, and drinks everywhere',
					'intro'       => 'Spring means more leagues, more tournaments, and more chances for a spilled drink or a rough shuffle. Double-sleeving is the cheapest insurance your deck can have.',
					'closing'     => 'Sleeve up before your next event, and keep a spare pack in your bag.',
				)
			),
			3 => array_merge(
				$shared,
				array(
					'subject'     => 'Curling foils? This sleeve setup helps ☀️',
					'preheader'   => 'Summer heat and humidity are rough on foils. A snug inner sleeve helps keep them flat.',
					'eyebrow'     => 'THE SLEEVE REPORT · SUMMER {YEAR}',
					'headline'    => 'Keep Your Foils Flat',
					'subheadline' => 'Summer heat is rough on your cards',
					'intro'       => 'Heat and humidity are when foils start to curl. A snug inner sleeve inside a sturdy outer sleeve helps keep them flat and protected all summer.',
					'closing'     => 'Pull out your foil-heavy decks and give them a fresh double sleeve.',
				)
			),
			4 => array_merge(
				$shared,
				array(
					'subject'     => 'Stock up on sleeves and save up to {MAX_SAVE}% 🎁',
					'preheader'   => 'Bulk packs and full cases bring the price per pack way down. Great for new decks and gifts.',
					'eyebrow'     => 'THE SLEEVE REPORT · FALL {YEAR}',
					'headline'    => 'Stock Up and Save',
					'subheadline' => 'New decks, holiday gifts, and the whole playgroup',
					'intro'       => 'Building new decks this winter, or shopping for the players on your list? Buying sleeves in bulk is the easiest way to save. A full case brings the price per pack down by up to {MAX_SAVE}%.',
					'closing'     => 'Grab a case for yourself and split it with your playgroup, or wrap a few packs as gifts.',
				)
			),
		);
	}

	/**
	 * Build one quarter's Sleeve Report. Copies last year's version of the same
	 * quarter when it exists, so Bryant's edits carry forward. Otherwise uses the defaults.
	 *
	 * @param int  $year     Send year.
	 * @param int  $quarter  1-4.
	 * @param bool $schedule True = schedule it (recurring years). False = leave it for review.
	 * @return int|\WP_Error Campaign ID.
	 */
	public static function generate_sleeves( $year, $quarter, $schedule = false, $force = false, $fresh = false ) {
		$period   = sprintf( '%d-Q%d', $year, $quarter );
		$existing = Campaigns::get_by_period( $period, 'sleeves' );
		if ( $existing && ! $force ) {
			return (int) $existing->id;
		}
		if ( $existing && in_array( $existing->status, array( 'sending', 'sent' ), true ) ) {
			return new \WP_Error( 'sent', 'That Sleeve Report already went out.' );
		}

		$prev = $fresh ? null : Campaigns::get_by_period( sprintf( '%d-Q%d', $year - 1, $quarter ), 'sleeves' );
		if ( $prev ) {
			$data      = $prev->d;
			$subject   = $prev->subject;
			$preheader = $prev->preheader;
		} else {
			$v         = self::sleeves_variants()[ $quarter ];
			$subject   = $v['subject'];
			$preheader = $v['preheader'];
			unset( $v['subject'], $v['preheader'] );
			$data = $v;
		}
		$data['outer_id']  = (int) Settings::get( 'sleeves_outer_id' );
		$data['inner_id']  = (int) Settings::get( 'sleeves_inner_id' );
		$data['review_id'] = Reviews::quote_for_products( array( 261660, 261662, 262436, 262435 ) );

		$fields = array(
			'subject'      => $subject,
			'preheader'    => $preheader,
			'data'         => $data,
			'status'       => 'review',
			'scheduled_at' => Campaigns::planned_sleeves_send_utc( $year, $quarter ),
		);
		if ( $existing ) {
			Campaigns::update( $existing->id, $fields );
			$id = (int) $existing->id;
		} else {
			$id = Campaigns::create( array_merge( $fields, array( 'type' => 'sleeves', 'period' => $period ) ) );
		}
		if ( $schedule ) {
			Campaigns::schedule( $id, $fields['scheduled_at'] );
		}
		return $id;
	}

	/**
	 * Recurring years: each quarter's Sleeve Report is built and scheduled
	 * "sleeves_lead_days" before it sends, from last year's approved version.
	 */
	public static function maybe_generate_sleeves() {
		$lead = max( 1, (int) Settings::get( 'sleeves_lead_days' ) );
		$now  = time();
		foreach ( array( (int) wp_date( 'Y' ), (int) wp_date( 'Y' ) + 1 ) as $year ) {
			for ( $q = 1; $q <= 4; $q++ ) {
				if ( ! Settings::get( 'sleeves_q' . $q ) ) {
					continue; // This quarter is switched off in Settings.
				}
				$send = strtotime( Campaigns::planned_sleeves_send_utc( $year, $q ) . ' UTC' );
				if ( $send <= $now || $send - $now > $lead * DAY_IN_SECONDS ) {
					continue;
				}
				if ( Campaigns::get_by_period( sprintf( '%d-Q%d', $year, $q ), 'sleeves' ) ) {
					continue;
				}
				// Recur only when last year's version was approved (sent or scheduled).
				$prev = Campaigns::get_by_period( sprintf( '%d-Q%d', $year - 1, $q ), 'sleeves' );
				if ( ! $prev || ! in_array( $prev->status, array( 'sent', 'scheduled', 'sending' ), true ) ) {
					continue;
				}
				$id = self::generate_sleeves( $year, $q, true );
				if ( ! is_wp_error( $id ) ) {
					Notify::push( sprintf( 'Sleeve Report Q%d is scheduled for %s. Edit or unschedule it in WP Admin > TES Mailer.', $q, Campaigns::utc_to_local( Campaigns::planned_sleeves_send_utc( $year, $q ) ) ), Notify::edit_url( $id ) );
				}
			}
		}
	}

	/* ------------------------------------------------------------------
	 * Coming Up on the Channel (Recording Queue, twice a month)
	 * ------------------------------------------------------------------ */

	/** Send time for a date ("2026-12-08") at the newsletter send time, as UTC. */
	public static function recording_send_utc( $date ) {
		$time = preg_match( '/^\d{1,2}:\d{2}$/', Settings::get( 'newsletter_send_time' ) ) ? Settings::get( 'newsletter_send_time' ) : '10:00';
		$dt   = new \DateTimeImmutable( $date . ' ' . $time . ':00', Settings::tz() );
		return $dt->setTimezone( new \DateTimeZone( 'UTC' ) )->format( 'Y-m-d H:i:s' );
	}

	/**
	 * Line for a send date from a multi-line setting ("recording_subjects" or
	 * "recording_preheaders"). Every send moves one line forward: each month
	 * has one slot per send day (8 and 22 = slots 0 and 1), so the lines cycle
	 * in order with no stored state. Subject line N and preheader line N send
	 * together when both lists have the same length.
	 * Tokens stay in place; Campaigns::fill() swaps them at send time.
	 *
	 * @return string Empty when the setting is blank.
	 */
	public static function recording_line( $setting, $date ) {
		$lines = array_values( array_filter( array_map( 'trim', explode( "\n", (string) Settings::get( $setting ) ) ) ) );
		if ( ! $lines ) {
			return '';
		}
		$days = array_values( array_unique( array_filter( array_map( 'intval', explode( ',', (string) Settings::get( 'recording_days' ) ) ) ) ) );
		$day  = (int) substr( $date, 8, 2 );
		$slot = count( array_filter( $days, static fn( $d ) => min( 28, $d ) < $day ) );
		$i    = ( ( (int) substr( $date, 0, 4 ) * 12 + (int) substr( $date, 5, 2 ) ) * max( 1, count( $days ) ) + $slot ) % count( $lines );
		return $lines[ $i ];
	}

	/**
	 * Build the email for one send date. Copy comes from the last one sent,
	 * so edits carry forward. The deck list itself is read live at send time.
	 *
	 * @return int|\WP_Error Campaign ID.
	 */
	public static function generate_recording( $date, $force = false ) {
		$existing = Campaigns::get_by_period( $date, 'recording' );
		if ( $existing && ! $force ) {
			return (int) $existing->id;
		}
		if ( $existing && in_array( $existing->status, array( 'sending', 'sent' ), true ) ) {
			return new \WP_Error( 'sent', 'That email already went out.' );
		}
		$fields = self::recording_fields( $date );
		if ( $existing ) {
			Campaigns::update( $existing->id, $fields );
			$id = (int) $existing->id;
		} else {
			$id = Campaigns::create( array_merge( $fields, array( 'type' => 'recording', 'period' => $date ) ) );
		}
		// The send check compares the queue against this, so Bryant learns what changed after the build.
		Recording::save_snapshot( $id, Recording::snapshot(), 'build' );
		return $id;
	}

	/** The next "Coming Up" send date ("Y-m-d") whose send time has not passed, skipped dates left out. */
	public static function next_recording_date() {
		$days = array_filter( array_map( 'intval', explode( ',', (string) Settings::get( 'recording_days' ) ) ) );
		$skip = array_filter( array_map( 'trim', explode( ',', (string) Settings::get( 'recording_skip_dates' ) ) ) );
		sort( $days );
		for ( $m = 0; $m < 3; $m++ ) {
			$month = new \DateTimeImmutable( 'first day of +' . $m . ' month', Settings::tz() );
			foreach ( $days as $day ) {
				$date = $month->format( 'Y-m-' ) . sprintf( '%02d', min( 28, max( 1, $day ) ) );
				if ( ! in_array( $date, $skip, true ) && strtotime( self::recording_send_utc( $date ) . ' UTC' ) > time() ) {
					return $date;
				}
			}
		}
		return wp_date( 'Y-m-d' );
	}

	/**
	 * Campaign fields for one "Coming Up" send date, without saving anything.
	 * The trigger preview uses this too.
	 */
	public static function recording_fields( $date ) {
		global $wpdb;
		$last_id = $wpdb->get_var( 'SELECT id FROM ' . DB::table( 'campaigns' ) . " WHERE type = 'recording' AND status IN ('sent','scheduled','sending') ORDER BY scheduled_at DESC LIMIT 1" );
		$last    = $last_id ? Campaigns::get( $last_id ) : null;

		$label = strtoupper( wp_date( 'F j', strtotime( $date . ' 12:00:00' ) ) );
		$data  = $last ? $last->d : array(
			'headline'    => 'On the Recording Queue',
			'subheadline' => 'Here is what I am playing next',
			'intro'       => 'Here is what is coming up on the channel. Some of these are donation decks from the community, and some are lists from players I wanted to try. If you want to brew along, the decklists are linked.',
			'cta_label'   => 'Donation decks',
			'cta_title'   => 'Want your deck on the channel?',
			'cta_text'    => 'Donate a deck and I will play it on the channel. It is the best way to see your brew in action, and it supports the channel too.',
			'cta_button'  => 'Submit a Deck',
		);
		$data['eyebrow'] = 'COMING UP ON THE CHANNEL · ' . $label;
		// The last email's queue check does not carry over. The proof and send checks fill these again.
		unset( $data['hidden_videos'], $data['queue_checked_at'] );

		$subject = self::recording_line( 'recording_subjects', $date );
		if ( '' === $subject ) {
			$subject = $last ? $last->subject : 'Coming up on the channel: {NEXT_DECK} and more!';
		}
		$preheader = self::recording_line( 'recording_preheaders', $date );
		if ( '' === $preheader ) {
			$preheader = $last ? $last->preheader : '{QUEUE_COUNT} decks on the recording queue, including donation decks from the community.';
		}

		return array(
			'subject'      => $subject,
			'preheader'    => $preheader,
			'data'         => $data,
			'status'       => 'review',
			'scheduled_at' => self::recording_send_utc( $date ),
		);
	}

	/** Build each email "recording_lead_days" ahead; schedule it when auto-send is on. */
	public static function maybe_generate_recording() {
		$days = array_filter( array_map( 'intval', explode( ',', (string) Settings::get( 'recording_days' ) ) ) );
		$skip = array_filter( array_map( 'trim', explode( ',', (string) Settings::get( 'recording_skip_dates' ) ) ) );
		$lead = max( 1, (int) Settings::get( 'recording_lead_days' ) );
		$now  = time();
		foreach ( array( 'first day of this month', 'first day of next month' ) as $rel ) {
			$month = new \DateTimeImmutable( $rel, Settings::tz() );
			foreach ( $days as $day ) {
				$date = $month->format( 'Y-m-' ) . sprintf( '%02d', min( 28, max( 1, $day ) ) );
				if ( in_array( $date, $skip, true ) ) {
					continue; // Skipped in Settings.
				}
				$send = strtotime( self::recording_send_utc( $date ) . ' UTC' );
				if ( $send <= $now || $send - $now > $lead * DAY_IN_SECONDS || Campaigns::get_by_period( $date, 'recording' ) ) {
					continue;
				}
				$q = Recording::public_data();
				if ( ! $q['upcoming'] ) {
					Notify::push( sprintf( 'Coming Up on the Channel for %s was skipped: the recording queue is empty.', wp_date( 'M j', $send ) ), admin_url( 'admin.php?page=tes-mailer-recording' ) );
					continue;
				}
				$id = self::generate_recording( $date );
				if ( is_wp_error( $id ) ) {
					continue;
				}
				if ( Settings::get( 'recording_auto_send' ) ) {
					Campaigns::schedule( $id, self::recording_send_utc( $date ) );
					Notify::push( sprintf( 'Coming Up on the Channel is scheduled for %s.', Campaigns::utc_to_local( self::recording_send_utc( $date ) ) ), Notify::edit_url( $id ) );
				} else {
					Notify::push( sprintf( 'Coming Up on the Channel for %s is ready to review in WP Admin > TES Mailer.', wp_date( 'M j', $send ) ), Notify::edit_url( $id ), Notify::campaign_action( $id ) );
				}
			}
		}
	}

	/**
	 * One-time "choose your emails" invite draft for every subscriber. It waits as a draft
	 * until Bryant sets a send time and approves it.
	 *
	 * @return int Campaign ID.
	 */
	public static function create_invite_draft() {
		return Campaigns::create(
			array(
				'type'      => 'invite',
				'period'    => wp_date( 'Y-m-d' ),
				'status'    => 'draft',
				'subject'   => 'More Storm is coming to your inbox — choose your emails ⛈️',
				'preheader' => 'A new weekly video recap is here. Pick the emails you want, or unsubscribe.',
				'data'      => array(
					'eyebrow'  => 'THE EPIC STORM · EMAIL PREFERENCES',
					'headline' => 'Choose Your Emails',
					'intro'    => "The EPIC Storm is about to get a lot more active in your inbox! New campaigns are on the way, starting with a brand-new weekly recap of every video from the channel.\n\nBefore that starts, this is your chance to get exactly what you want. Turn on the emails you like, turn off the ones you do not, or unsubscribe from everything. It takes about 30 seconds.",
					'body'     => 'Happy with what you get now? You do not need to do anything. The weekly recap is off until you turn it on, and everything else stays the same.',
					'button'   => 'Choose My Emails',
				),
			)
		);
	}

	/* ------------------------------------------------------------------
	 * Weekly video recap (opt-in, every Saturday)
	 * ------------------------------------------------------------------ */

	/** "HH:MM" from a setting, or the fallback. */
	private static function hhmm( $setting, $fallback ) {
		$v = (string) Settings::get( $setting );
		return preg_match( '/^\d{1,2}:\d{2}$/', $v ) ? $v : $fallback;
	}

	/** Send time for a recap date ("2026-11-21") at the newsletter send time, as a Unix time. */
	public static function weekly_send_ts( $date ) {
		return ( new \DateTimeImmutable( $date . ' ' . self::hhmm( 'newsletter_send_time', '10:00' ) . ':00', Settings::tz() ) )->getTimestamp();
	}

	/**
	 * Build time for a recap date: the last "weekly_build_day" before the send
	 * day, at "weekly_build_time" (Friday 1pm for a Saturday send).
	 */
	public static function weekly_build_ts( $date ) {
		$send  = new \DateTimeImmutable( $date . ' 00:00:00', Settings::tz() );
		$back  = ( (int) $send->format( 'w' ) - (int) Settings::get( 'weekly_build_day' ) + 7 ) % 7;
		$build = $send->modify( '-' . $back . ' days' )->setTime( ...array_map( 'intval', explode( ':', self::hhmm( 'weekly_build_time', '13:00' ) ) ) );
		return min( $build->getTimestamp(), self::weekly_send_ts( $date ) - HOUR_IN_SECONDS );
	}

	/** The next recap date ("Y-m-d") whose send time has not passed. */
	public static function next_weekly_date() {
		$day = (int) Settings::get( 'weekly_send_day' );
		$d   = new \DateTimeImmutable( 'today', Settings::tz() );
		for ( $i = 0; $i < 8; $i++ ) {
			$date = $d->modify( '+' . $i . ' days' );
			if ( (int) $date->format( 'w' ) === $day && self::weekly_send_ts( $date->format( 'Y-m-d' ) ) > time() ) {
				return $date->format( 'Y-m-d' );
			}
		}
		return $d->modify( '+7 days' )->format( 'Y-m-d' );
	}

	/** Line for a recap date from a multi-line setting. Moves one line forward every week. */
	private static function weekly_line( $setting, $date ) {
		$lines = array_values( array_filter( array_map( 'trim', explode( "\n", (string) Settings::get( $setting ) ) ) ) );
		if ( ! $lines ) {
			return '';
		}
		$week = (int) floor( strtotime( $date . ' 12:00:00 UTC' ) / WEEK_IN_SECONDS );
		return $lines[ $week % count( $lines ) ];
	}

	/** Fill {DECKS}, {FIRST_DECK}, and {VIDEO_COUNT} from the week's videos. */
	private static function weekly_fill( $text, $videos ) {
		$decks = array_values( array_unique( array_map( static fn( $v ) => $v['deck'] ? $v['deck'] : YouTube::short_title( $v['title'] ), $videos ) ) );
		$n     = count( $decks );
		if ( $n < 2 ) {
			$list = $decks[0] ?? 'new decks';
		} elseif ( 2 === $n ) {
			$list = $decks[0] . ' and ' . $decks[1];
		} else {
			$list = implode( ', ', array_slice( $decks, 0, -1 ) ) . ', and ' . $decks[ $n - 1 ];
		}
		return strtr(
			(string) $text,
			array(
				'{DECKS}'       => $list,
				'{FIRST_DECK}'  => $decks[0] ?? 'new decks',
				'{VIDEO_COUNT}' => (string) count( $videos ),
			)
		);
	}

	/**
	 * Build the recap for one send date from the videos published since the
	 * last recap was built (one week before this build time).
	 *
	 * @return int|\WP_Error Campaign ID.
	 */
	public static function generate_weekly( $date, $force = false ) {
		$existing = Campaigns::get_by_period( $date, 'weekly' );
		if ( $existing && ! $force ) {
			return (int) $existing->id;
		}
		if ( $existing && in_array( $existing->status, array( 'sending', 'sent' ), true ) ) {
			return new \WP_Error( 'sent', 'That recap already went out.' );
		}
		$fields = self::weekly_fields( $date );
		if ( is_wp_error( $fields ) ) {
			return $fields;
		}
		if ( $existing ) {
			Campaigns::update( $existing->id, $fields );
			return (int) $existing->id;
		}
		$id = Campaigns::create( array_merge( $fields, array( 'type' => 'weekly', 'period' => $date ) ) );
		if ( ! $id ) {
			return new \WP_Error( 'db', 'Could not save the weekly recap campaign.' );
		}
		return $id;
	}

	/**
	 * Campaign fields for one recap date, without saving anything. The trigger
	 * preview uses this too. Includes only Monday, Wednesday, and Friday videos.
	 *
	 * @return array|\WP_Error
	 */
	public static function weekly_fields( $date ) {
		$build  = self::weekly_build_ts( $date );
		$videos = YouTube::videos_between( $build - WEEK_IN_SECONDS, min( time(), self::weekly_send_ts( $date ) ) );
		if ( is_wp_error( $videos ) ) {
			return $videos;
		}
		// Only include regular Monday, Wednesday, and Friday uploads (site time).
		$videos = array_values(
			array_filter(
				$videos,
				static function ( $v ) {
					$ts = strtotime( $v['published'] ?? '' );
					return $ts && in_array( (int) wp_date( 'N', $ts ), array( 1, 3, 5 ), true );
				}
			)
		);
		if ( ! $videos ) {
			return new \WP_Error( 'empty', 'No new Monday, Wednesday, or Friday videos this week.' );
		}
		$videos = array_slice( $videos, 0, 6 );
		$guides = array_values( array_unique( array_filter( array_map( 'intval', wp_list_pluck( $videos, 'guide_id' ) ) ) ) );

		$data = array(
			'eyebrow'         => 'THE WEEKLY STORM RECAP · ' . strtoupper( wp_date( 'F j', self::weekly_send_ts( $date ) ) ),
			'headline'        => (string) Settings::get( 'weekly_headline' ),
			'subheadline'     => 'New videos every Monday, Wednesday, and Friday 🔥',
			'intro'           => (string) Settings::get( 'weekly_intro' ),
			'videos'          => $videos,
			'guides'          => array(),
			'guides_title'    => '',
			'guides_text'     => '',
			'product_id'      => (int) Settings::get( 'featured_product_id' ),
			'product_eyebrow' => 'SHOP THE STORM',
			'review_id'       => Reviews::pick_weekly_quote_id( $guides ),
		);
		$fields = array(
			'subject'      => self::weekly_fill( self::weekly_line( 'weekly_subjects', $date ), $videos ),
			'preheader'    => self::weekly_fill( self::weekly_line( 'weekly_preheaders', $date ), $videos ),
			'data'         => $data,
			'status'       => 'review',
			'scheduled_at' => gmdate( 'Y-m-d H:i:s', self::weekly_send_ts( $date ) ),
		);
		if ( '' === $fields['subject'] ) {
			$fields['subject'] = self::weekly_fill( 'This week on the channel: {DECKS} ⚡', $videos );
		}
		return $fields;
	}

	/**
	 * Runs on every queue tick (every 5 minutes). Between the build time and
	 * the send time, it builds the recap once. A YouTube error or an empty
	 * week retries once an hour, with one Mac push per send date.
	 */
	public static function maybe_generate_weekly() {
		if ( ! Settings::get( 'weekly_enabled' ) ) {
			return;
		}
		$date = self::next_weekly_date();
		$now  = time();
		if ( $now < self::weekly_build_ts( $date ) || $now >= self::weekly_send_ts( $date ) ) {
			return;
		}
		$skip = array_filter( array_map( 'trim', explode( ',', (string) Settings::get( 'weekly_skip_dates' ) ) ) );
		if ( in_array( $date, $skip, true ) || Campaigns::get_by_period( $date, 'weekly' ) ) {
			return;
		}
		$tried = (array) get_option( 'tes_mailer_weekly_tried', array() );
		if ( ( $tried['date'] ?? '' ) === $date && $now - (int) ( $tried['at'] ?? 0 ) < HOUR_IN_SECONDS ) {
			return;
		}
		$first = ( $tried['date'] ?? '' ) !== $date;
		update_option( 'tes_mailer_weekly_tried', array( 'date' => $date, 'at' => $now ), false );

		$label = wp_date( 'M j', self::weekly_send_ts( $date ) );
		$id    = self::generate_weekly( $date );
		if ( is_wp_error( $id ) ) {
			if ( $first ) {
				Notify::push( sprintf( 'Weekly recap for %s is not built yet: %s. It tries again every hour until the send time.', $label, rtrim( $id->get_error_message(), '.' ) ) );
			}
			return;
		}
		$c = Campaigns::get( $id );
		if ( Settings::get( 'weekly_auto_send' ) ) {
			Campaigns::schedule( $id, $c->scheduled_at );
			Notify::push( sprintf( 'Weekly recap is scheduled for %s: %s', Campaigns::utc_to_local( $c->scheduled_at ), Campaigns::subject( $c ) ), Notify::edit_url( $id ) );
		} else {
			Notify::push( sprintf( 'Weekly recap for %s is ready to review in WP Admin > TES Mailer: %s', $label, Campaigns::subject( $c ) ), Notify::edit_url( $id ), Notify::campaign_action( $id ) );
		}
	}

	/**
	 * Apply the Settings switches to upcoming Sleeve Reports: unschedule the ones
	 * that are switched off, put back the ones switched on again, and move send
	 * times when the months or day change.
	 *
	 * @return string[] One line per change, for the admin notice.
	 */
	public static function sync_sleeves() {
		global $wpdb;
		$rows = $wpdb->get_results( 'SELECT id FROM ' . DB::table( 'campaigns' ) . " WHERE type = 'sleeves' AND status IN ('scheduled','review') AND scheduled_at > UTC_TIMESTAMP()" );
		$log  = array();
		foreach ( $rows as $r ) {
			$c = Campaigns::get( $r->id );
			if ( ! $c || ! preg_match( '/^(\d{4})-Q([1-4])$/', $c->period, $m ) ) {
				continue;
			}
			$q    = (int) $m[2];
			$on   = Settings::get( 'sleeves_enabled' ) && Settings::get( 'sleeves_q' . $q );
			$when = Campaigns::planned_sleeves_send_utc( (int) $m[1], $q );
			if ( ! $on && 'scheduled' === $c->status ) {
				Campaigns::unschedule( $c->id );
				$d                       = $c->d;
				$d['paused_by_settings'] = 1;
				Campaigns::update( $c->id, array( 'data' => $d ) );
				$log[] = sprintf( 'Q%d %s unscheduled', $q, $m[1] );
			} elseif ( $on && 'review' === $c->status && ! empty( $c->d['paused_by_settings'] ) ) {
				$d = $c->d;
				unset( $d['paused_by_settings'] );
				Campaigns::update( $c->id, array( 'data' => $d, 'scheduled_at' => $when ) );
				Campaigns::schedule( $c->id, $when );
				$log[] = sprintf( 'Q%d %s scheduled again for %s', $q, $m[1], Campaigns::utc_to_local( $when ) );
			} elseif ( $on && 'scheduled' === $c->status && $c->scheduled_at !== $when ) {
				Campaigns::update( $c->id, array( 'scheduled_at' => $when ) );
				$log[] = sprintf( 'Q%d %s moved to %s', $q, $m[1], Campaigns::utc_to_local( $when ) );
			}
		}
		return $log;
	}

	/* ------------------------------------------------------------------
	 * Black Friday & Holiday Sale (every year)
	 * ------------------------------------------------------------------ */

	/** Black Friday (the day after the fourth Thursday of November), 12:00am Eastern. */
	public static function black_friday( $year ) {
		$tz = new \DateTimeZone( 'America/New_York' );
		return ( new \DateTimeImmutable( sprintf( 'fourth thursday of november %d', (int) $year ), $tz ) )->setTime( 0, 0 )->modify( '+1 day' );
	}

	/**
	 * "sale_lead_days" before Black Friday: point the coupon at this year's dates,
	 * build the sale email, and schedule it for Black Friday at the newsletter send time.
	 */
	public static function maybe_generate_sale() {
		$year = (int) wp_date( 'Y' );
		$bf   = self::black_friday( $year );
		$lead = max( 1, (int) Settings::get( 'sale_lead_days' ) );
		$now  = time();
		if ( $now < $bf->getTimestamp() - $lead * DAY_IN_SECONDS || $now >= $bf->getTimestamp() || Campaigns::get_by_period( $year . '-BF', 'sale' ) ) {
			return;
		}
		Coupons::roll_sale_coupon( $year );
		$time = preg_match( '/^\d{1,2}:\d{2}$/', Settings::get( 'newsletter_send_time' ) ) ? Settings::get( 'newsletter_send_time' ) : '10:00';
		list( $h, $m ) = array_map( 'intval', explode( ':', $time ) );
		$send = $bf->setTime( $h, $m )->setTimezone( new \DateTimeZone( 'UTC' ) )->format( 'Y-m-d H:i:s' );
		$id   = self::create_sale_draft( $send );
		if ( Settings::get( 'sale_auto_send' ) ) {
			Campaigns::schedule( $id, $send );
			Notify::push( sprintf( 'Black Friday sale email is scheduled for %s, and %s is set for Black Friday through Dec 31. Edit it in TES Mailer > Campaigns.', Campaigns::utc_to_local( $send ), Settings::get( 'sale_coupon_code' ) ), Notify::edit_url( $id ) );
		} else {
			Notify::push( sprintf( 'Black Friday sale email for %s is ready to review in TES Mailer > Campaigns.', Campaigns::utc_to_local( $send ) ), Notify::edit_url( $id ), Notify::campaign_action( $id ) );
		}
	}

	/**
	 * Create a Black Friday & Holiday Sale campaign draft (25% off all TES Merch with STORM25SAVE).
	 *
	 * @param string|null $scheduled_utc Optional UTC send datetime.
	 * @return int Campaign ID.
	 */
	public static function create_sale_draft( $scheduled_utc = null ) {
		$code    = (string) Settings::get( 'sale_coupon_code' );
		$pct     = (int) Settings::get( 'sale_coupon_percent' );
		$end_lbl = (string) Settings::get( 'sale_end_label' );
		$year    = wp_date( 'Y' );

		$bf_day  = self::black_friday( (int) $year );
		$bf_lbl  = wp_date( 'M j', $bf_day->getTimestamp() + 43200 ); // "Nov 26"
		if ( null === $scheduled_utc ) {
			// Default: Black Friday at 10:00am Eastern, or null if already past.
			$bf = $bf_day->setTime( 10, 0 );
			if ( $bf->getTimestamp() > time() ) {
				$scheduled_utc = $bf->setTimezone( new \DateTimeZone( 'UTC' ) )->format( 'Y-m-d H:i:s' );
			}
		}

		return Campaigns::create(
			array(
				'type'         => 'sale',
				'status'       => 'review',
				'period'       => $year . '-BF',
				'subject'      => "BLACK FRIDAY SALE 🔥 Take {$pct}% OFF all TES Merch with code {$code}!",
				'preheader'    => "Save {$pct}% on the Mini-Token Combo Pack, Goldsabertooth tokens, shirts, and more through {$end_lbl}.",
				'scheduled_at' => $scheduled_utc,
				'data'         => array(
					'eyebrow'         => 'BLACK FRIDAY & HOLIDAY SALE',
					'headline'        => "{$pct}% OFF ALL TES MERCH",
					'subheadline'     => "BLACK FRIDAY THROUGH NEW YEAR'S EVE 🔥",
					'intro'           => "Our biggest sale of the year is here! From Black Friday through {$end_lbl}, take {$pct}% off all TES Merch in the shop — including the Mini-Token Combo Pack, Goldsabertooth token sets, shirts, stickers, and more.",
					'coupon_code'     => $code,
					'coupon_label'    => "Use code at checkout · Valid {$bf_lbl} – {$end_lbl}",
					'coupon_note'     => "Save {$pct}% on all TES Merch: the Mini-Token Combo Pack, Goldsabertooth tokens, shirts, stickers, and more. Enter {$code} at checkout before {$end_lbl} at midnight EST.",
					'button'          => "Shop TES Merch — {$pct}% Off",
					'button_url'      => Coupons::shop_url(),
					'body'            => '',
					'product_id'      => (int) Settings::get( 'featured_product_id' ),
					'product_eyebrow' => 'HOLIDAY FAVORITE',
					'product_text'    => '',
					'guides_title'    => 'Best-Selling Sideboard Guides',
					'guides_text'     => 'Matchup-by-matchup sideboard plans for your next league or tournament.',
					'guides'          => Products::best_sellers( Settings::get( 'guides_category' ), 3 ),
					'review_id'       => Reviews::pick_quote_id(),
				),
			)
		);
	}
}
