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
			)
		);
		return $id;
	}

	public static function month( $period, $offset = 0 ) {
		$dt = new \DateTimeImmutable( $period . '-01', Settings::tz() );
		if ( $offset ) {
			$dt = $dt->modify( $offset . ' month' );
		}
		return wp_date( 'F', $dt->getTimestamp() + 43200, Settings::tz() );
	}

	/** Swap {MONTH}, {Month}, {PrevMonth} tokens. */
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
			'eyebrow'          => 'THE MONTHLY STORM REPORT · ' . strtoupper( self::month( $period ) ) . ' ' . substr( $period, 0, 4 ),
			'headline'         => self::rotate( 'headlines', $period ),
			'subheadline'      => "This month's hottest decks 🔥",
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
			'preheader'    => '#1 this month: ' . $videos[0]['title'],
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
			)
		);
		return $id;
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

		if ( null === $scheduled_utc ) {
			// Default: Black Friday (4th Friday of November) at 10:00am site time, or null if already past.
			$bf = new \DateTimeImmutable( sprintf( 'fourth thursday of november %s +1 day 10:00:00', $year ), Settings::tz() );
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
					'coupon_label'    => "Use code at checkout · Valid Nov 27 – {$end_lbl}",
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
					'review_id'       => Reviews::pick_quote_id( false ),
				),
			)
		);
	}
}
