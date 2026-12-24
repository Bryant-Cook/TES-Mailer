<?php
/**
 * Mention Alerts: one daily email to Bryant with new public mentions of
 * "Bryant Cook" and "The EPIC Storm".
 *
 * Sources:
 * - Bluesky: logged-out search on api.bsky.app.
 * - YouTube: Data API search (Settings::yt_key()), then videos.list for full descriptions.
 * - MTGGoldfish: deck pages (The EPIC Storm), read directly, because Google Alerts
 *   misses some tournament pages (Legacy Challenge 32 2026-12-06).
 * - Google Alerts: RSS feeds ("Deliver to: RSS feed"). They cover websites, Reddit,
 *   and the X and Facebook posts that Google indexes.
 *
 * Queue::tick() calls maybe_run() every 5 minutes. It runs once a day at the
 * mentions_send_time setting and sends only when something is new or a source failed.
 * Every setting is on WP Admin > TES Mailer > Campaigns > Mention Alerts.
 */

namespace TES_Mailer;

defined( 'ABSPATH' ) || exit;

class Mentions {

	const SEEN_OPTION   = 'tes_mailer_mentions_seen';   // key => Unix time first emailed.
	const RUN_OPTION    = 'tes_mailer_mentions_run';    // array( 'date' => Y-m-d, 'tries' => n ).
	const SAMPLE_CACHE  = 'tes_mailer_mentions_sample'; // Transient for the admin preview.
	const KEEP_DAYS     = 400; // The Weekly Business Report counts mentions by month and against last year from this list.
	const MAX_TRIES     = 3;
	const SOURCES       = array(
		'bluesky'  => 'Bluesky',
		'youtube'  => 'YouTube',
		'goldfish' => 'MTGGoldfish', // Before web: collect() keeps the first copy of a page.
		'web'      => 'Web',
	);

	/* ------------------------------------------------------------------
	 * Schedule
	 * ------------------------------------------------------------------ */

	/** Called by Queue::tick(). Runs once a day at or after the send time. */
	public static function maybe_run() {
		if ( ! Settings::get( 'mentions_enabled' ) ) {
			return;
		}
		$today = wp_date( 'Y-m-d' );
		$run   = get_option( self::RUN_OPTION, array() );
		$run   = is_array( $run ) && ( $run['date'] ?? '' ) === $today ? $run : array( 'date' => $today, 'tries' => 0, 'done' => 0 );
		if ( ! empty( $run['done'] ) || $run['tries'] >= self::MAX_TRIES ) {
			return;
		}
		if ( wp_date( 'H:i' ) < self::send_time() ) {
			return;
		}
		++$run['tries'];
		update_option( self::RUN_OPTION, $run, false );
		try {
			$res = self::run( array( 'defer_errors' => $run['tries'] < self::MAX_TRIES ) );
		} catch ( \Throwable $e ) {
			$res = new \WP_Error( 'mentions', $e->getMessage() );
		}
		if ( is_wp_error( $res ) ) {
			// The next tick (5 minutes later) tries again, up to MAX_TRIES a day.
			if ( $run['tries'] >= self::MAX_TRIES ) {
				Notify::push( 'Mention Alerts failed ' . self::MAX_TRIES . ' times today: ' . $res->get_error_message(), admin_url( 'admin.php?page=tes-mailer-campaigns&action=trigger&trigger=mentions' ) );
			}
			return;
		}
		$run['done'] = 1;
		update_option( self::RUN_OPTION, $run, false );
	}

	private static function send_time() {
		$t = trim( (string) Settings::get( 'mentions_send_time' ) );
		return preg_match( '/^\d{1,2}:\d{2}$/', $t ) ? str_pad( $t, 5, '0', STR_PAD_LEFT ) : '07:00';
	}

	public static function recipient() {
		$to = trim( (string) Settings::get( 'mentions_to' ) );
		return is_email( $to ) ? $to : (string) Settings::get( 'test_email' );
	}

	/**
	 * Collect, email what is new, and mark it as sent.
	 *
	 * @param array $o days (float), all (bool: include mentions already sent),
	 *                 dry_run (bool: no email, no state), test (bool: "[TEST]" subject, no state),
	 *                 defer_errors (bool: return WP_Error on source failure so maybe_run() retries).
	 * @return array|\WP_Error Summary, or an error when the email did not send.
	 */
	public static function run( $o = array() ) {
		$days  = isset( $o['days'] ) ? (float) $o['days'] : max( 1, (int) Settings::get( 'mentions_lookback_days' ) );
		$found = self::collect( time() - (int) ( $days * DAY_IN_SECONDS ) );
		$seen  = self::seen();
		$new   = empty( $o['all'] ) ? array_values( array_filter( $found['items'], static fn( $m ) => ! array_intersect_key( $seen, array_flip( self::keys( $m ) ) ) ) ) : $found['items'];
		$sum   = array(
			'found'   => count( $found['items'] ),
			'new'     => count( $new ),
			'errors'  => $found['errors'],
			'counts'  => $found['counts'],
			'emailed' => '',
			'items'   => $new,
		);
		if ( ! empty( $o['dry_run'] ) || ( ! $new && ! $found['errors'] ) ) {
			return $sum;
		}
		if ( ! empty( $o['defer_errors'] ) && $found['errors'] ) {
			return new \WP_Error( 'mentions_source', implode( '; ', $found['errors'] ) );
		}
		if ( Settings::get( 'sending_paused' ) && empty( $o['test'] ) ) {
			return new \WP_Error( 'mentions_paused', 'Sending is paused (TES Mailer > Settings), so the mention email waits.' );
		}
		$mail    = self::email( $new, $found['errors'] );
		$subject = ( empty( $o['test'] ) ? '' : '[TEST] ' ) . $mail['subject'];
		$res     = Mailer::send( self::recipient(), $subject, $mail['html'], self::mail_args() );
		if ( is_wp_error( $res ) ) {
			return $res;
		}
		$sum['emailed'] = $subject;
		if ( empty( $o['test'] ) ) {
			// Mark as sent only after the email went out, so a failed send retries.
			$now = time();
			foreach ( $new as $m ) {
				foreach ( self::keys( $m ) as $k ) {
					$seen[ $k ] = $seen[ $k ] ?? $now;
				}
			}
			self::save_seen( $seen );
		}
		return $sum;
	}

	/** Friendly site names for Google Alerts results. Others show their domain. */
	const SITES = array(
		'x.com'           => 'X',
		'twitter.com'     => 'X',
		'reddit.com'      => 'Reddit',
		'facebook.com'    => 'Facebook',
		'instagram.com'   => 'Instagram',
		'threads.net'     => 'Threads',
		'tiktok.com'      => 'TikTok',
		'bsky.app'        => 'Bluesky',
		'twitch.tv'       => 'Twitch',
		'patreon.com'     => 'Patreon',
		'moxfield.com'    => 'Moxfield',
		'mtggoldfish.com' => 'MTGGoldfish',
		'mtgtop8.com'     => 'MTGTop8',
		'starcitygames.com' => 'Star City Games',
		'cardboard.live'  => 'CardBoard Live',
		'liquipedia.net'  => 'Liquipedia',
		'mtg.wiki'        => 'MTG Wiki',
		'fandom.com'      => 'Fandom',
		'tcgplayer.com'   => 'TCGplayer',
		'cardtrader.com'  => 'CardTrader',
	);

	/** Where a mention came from: Bluesky, YouTube, or the site of a Google Alerts result (X, Reddit, MTGGoldfish). */
	public static function site( $m ) {
		if ( 'web' !== $m['source'] ) {
			return self::SOURCES[ $m['source'] ];
		}
		foreach ( self::SITES as $host => $name ) {
			if ( $m['author'] === $host || str_ends_with( $m['author'], '.' . $host ) ) {
				return $name;
			}
		}
		return $m['author'];
	}

	/** Email section for a mention: matches a named source (Bluesky, YouTube, MTGGoldfish) even when found via Google Alerts, else Web. */
	public static function section( $m ) {
		$key = array_search( self::site( $m ), self::SOURCES, true );
		return false !== $key ? $key : $m['source'];
	}

	/** "YouTube 2, X 1, MTGGoldfish 1": most mentions first, at most four sites, then "+N more". */
	public static function site_summary( $items ) {
		$counts = array();
		foreach ( $items as $m ) {
			$s            = self::site( $m );
			$counts[ $s ] = ( $counts[ $s ] ?? 0 ) + 1;
		}
		arsort( $counts );
		$parts = array();
		foreach ( array_slice( $counts, 0, 4, true ) as $s => $n ) {
			$parts[] = $s . ' ' . $n;
		}
		$more = count( $counts ) - 4;
		return implode( ', ', $parts ) . ( $more > 0 ? ' +' . $more . ' more' : '' );
	}

	/** Sender name and List-Id, so a Gmail filter can match these emails: list:mentions.theepicstorm.com */
	public static function mail_args() {
		return array(
			'from_name' => 'TES Mention Alerts',
			'list_id'   => 'Mention Alerts <mentions.theepicstorm.com>',
		);
	}

	/** Subject + HTML for a list of mentions. */
	public static function email( $items, $errors = array() ) {
		$n       = count( $items );
		$subject = $n
			? sprintf( '%d new %s 📣 %s', $n, 1 === $n ? 'mention' : 'mentions', self::site_summary( $items ) )
			: 'Mention Alerts: a source failed';
		return array(
			'subject' => $subject,
			'html'    => Templates::mentions( $items, $errors ),
		);
	}

	/** Mentions for the admin preview and test: the last 30 days, cached for six hours (YouTube search costs quota). */
	public static function sample() {
		$cached = get_transient( self::SAMPLE_CACHE );
		if ( is_array( $cached ) ) {
			return $cached;
		}
		$found = self::collect( time() - 30 * DAY_IN_SECONDS );
		// Six hours: every preview costs YouTube searches, and the daily search limit is small.
		set_transient( self::SAMPLE_CACHE, $found, $found['errors'] ? 15 * MINUTE_IN_SECONDS : 6 * HOUR_IN_SECONDS );
		return $found;
	}

	/* ------------------------------------------------------------------
	 * Seen list
	 * ------------------------------------------------------------------ */

	public static function seen() {
		$seen = get_option( self::SEEN_OPTION, array() );
		return is_array( $seen ) ? $seen : array();
	}

	public static function save_seen( $seen ) {
		$cut  = time() - self::KEEP_DAYS * DAY_IN_SECONDS;
		$seen = array_filter( $seen, static fn( $t ) => (int) $t >= $cut );
		update_option( self::SEEN_OPTION, $seen, false );
	}

	/* ------------------------------------------------------------------
	 * Collect
	 * ------------------------------------------------------------------ */

	/** @return array items (newest first), errors (strings), counts (source => n). */
	public static function collect( $since ) {
		$items  = array();
		$errors = array();
		$counts = array();
		$keys   = array();
		foreach ( array_keys( self::SOURCES ) as $src ) {
			$res = call_user_func( array( __CLASS__, 'from_' . $src ), $since );
			if ( is_wp_error( $res ) ) {
				$errors[]       = self::SOURCES[ $src ] . ': ' . $res->get_error_message();
				$counts[ $src ] = -1;
				continue;
			}
			$counts[ $src ] = count( $res );
			foreach ( $res as $m ) {
				// The same page from two sources (MTGGoldfish and a Google Alert) shows once.
				if ( array_intersect_key( $keys, array_flip( self::keys( $m ) ) ) ) {
					continue;
				}
				$keys   += array_fill_keys( self::keys( $m ), 1 );
				$items[] = $m;
			}
		}
		usort( $items, static fn( $a, $b ) => $b['time'] <=> $a['time'] );
		return array( 'items' => $items, 'errors' => $errors, 'counts' => $counts );
	}

	private static function lines( $key ) {
		return array_values( array_filter( array_map( 'trim', preg_split( '/[\r\n,]+/', (string) Settings::get( $key ) ) ), 'strlen' ) );
	}

	/**
	 * Terms found in the text: not case-sensitive, whole words only, so "legacy tes"
	 * does not match "legacy testing". "theepicstorm" still matches theepicstorm.com and @handles.
	 * The words of a term can be joined by a space, "_", "-", ".", or nothing, so "bryant cook"
	 * also matches Bryant_Cook, bryant-cook, and BryantCook, and "the epic storm" matches #TheEpicStorm.
	 */
	public static function matched( $text ) {
		return array_values(
			array_filter(
				self::lines( 'mentions_terms' ),
				static function ( $t ) use ( $text ) {
					$words = array_map( static fn( $w ) => preg_quote( $w, '/' ), preg_split( '/\s+/', trim( $t ) ) );
					return (bool) preg_match( '/(?<![\p{L}\p{N}])' . implode( '[\s_.\-]?', $words ) . '(?![\p{L}\p{N}])/iu', $text );
				}
			)
		);
	}

	/**
	 * A match counts when the text also holds a Magic word, or an exact spelling.
	 * This drops "Kobe Bryant cook Chris Paul" and weather posts about "the epic storm".
	 * An exact spelling in lowercase (theepicstorm) matches any case.
	 */
	public static function passes( $text ) {
		// A blocked word drops the mention, whatever else matches ("EPIC Storm Surge Slide" at a water park).
		foreach ( self::lines( 'mentions_block' ) as $b ) {
			if ( false !== stripos( $text, $b ) ) {
				return false;
			}
		}
		foreach ( self::lines( 'mentions_exact' ) as $e ) {
			if ( strtolower( $e ) === $e ? false !== stripos( $text, $e ) : false !== strpos( $text, $e ) ) {
				return true;
			}
		}
		$low = strtolower( $text );
		foreach ( self::lines( 'mentions_context' ) as $c ) {
			if ( false !== strpos( $low, strtolower( $c ) ) ) {
				return true;
			}
		}
		return false;
	}

	/** @param array $alt Other keys for the same page, for example its other URL. */
	private static function item( $source, $key, $url, $author, $time, $title, $snippet, $terms, $alt = array() ) {
		$snippet = trim( preg_replace( '/\s+/u', ' ', (string) $snippet ) );
		if ( mb_strlen( $snippet ) > 280 ) {
			$snippet = rtrim( mb_substr( $snippet, 0, 279 ) ) . '…';
		}
		return compact( 'source', 'key', 'url', 'author', 'time', 'title', 'snippet', 'terms', 'alt' );
	}

	/** Every seen-list key of a mention: its key and its other keys. */
	private static function keys( $m ) {
		return array_values( array_unique( array_merge( array( $m['key'] ), $m['alt'] ?? array() ) ) );
	}

	/**
	 * GET with short retries for transient network errors, rate limits (429), and 5xx blips.
	 */
	private static function http_get( $url, $headers = array(), $tries = 3 ) {
		$args = array(
			'timeout' => 25,
			'headers' => array_merge( array( 'User-Agent' => 'TES-Mailer/' . TES_MAILER_VERSION ), $headers ),
		);
		$res = null;
		for ( $attempt = 1; $attempt <= $tries; $attempt++ ) {
			$res = wp_remote_get( $url, $args );
			if ( ! is_wp_error( $res ) ) {
				$code = wp_remote_retrieve_response_code( $res );
				if ( 429 !== $code && ( $code < 500 || $code >= 600 ) ) {
					return $res;
				}
			}
			if ( $attempt < $tries ) {
				sleep( $attempt );
			}
		}
		return $res;
	}

	private static function get_json( $url ) {
		$res = self::http_get( $url, array( 'Accept' => 'application/json' ) );
		if ( is_wp_error( $res ) ) {
			return $res;
		}
		$code = wp_remote_retrieve_response_code( $res );
		if ( 200 !== $code ) {
			return new \WP_Error( 'http', 'HTTP ' . $code . ' from ' . wp_parse_url( $url, PHP_URL_HOST ) );
		}
		$data = json_decode( wp_remote_retrieve_body( $res ), true );
		return is_array( $data ) ? $data : new \WP_Error( 'json', 'Bad JSON from ' . wp_parse_url( $url, PHP_URL_HOST ) );
	}

	/**
	 * Logged-out Bluesky search returns only the first page (a cursor request gets 403),
	 * and it rejects "since" together with domain: or mentions:. So it reads the newest
	 * 100 posts for each query and filters the dates here.
	 */
	public static function from_bluesky( $since ) {
		$skip  = array_map( 'strtolower', self::lines( 'mentions_bluesky_skip' ) );
		$found = array();
		foreach ( self::lines_nl( 'mentions_bluesky_queries' ) as $q ) {
			$data = self::get_json( 'https://api.bsky.app/xrpc/app.bsky.feed.searchPosts?' . http_build_query( array( 'q' => $q, 'sort' => 'latest', 'limit' => 100 ) ) );
			if ( is_wp_error( $data ) ) {
				return $data;
			}
			foreach ( $data['posts'] ?? array() as $post ) {
				$handle = (string) ( $post['author']['handle'] ?? '' );
				$rec    = $post['record'] ?? array();
				$time   = strtotime( (string) ( $rec['createdAt'] ?? '' ) );
				if ( in_array( strtolower( $handle ), $skip, true ) || ! $time || $time < $since ) {
					continue;
				}
				// Link cards and link facets count too: a post can share a theepicstorm.com link without the name.
				$embed = $rec['embed'] ?? array();
				$ext   = $embed['external'] ?? ( $embed['media']['external'] ?? array() );
				$extra = array( $ext['uri'] ?? '', $ext['title'] ?? '', $ext['description'] ?? '' );
				foreach ( $rec['facets'] ?? array() as $f ) {
					foreach ( $f['features'] ?? array() as $feat ) {
						$extra[] = $feat['uri'] ?? '';
					}
				}
				$text = (string) ( $rec['text'] ?? '' );
				$hay  = $text . ' ' . implode( ' ', $extra );
				$hits = self::matched( $hay );
				if ( ! $hits || ! self::passes( $hay ) ) {
					continue;
				}
				$rkey                  = substr( strrchr( $post['uri'], '/' ), 1 );
				$name                  = ( $post['author']['displayName'] ?? '' ) ?: $handle;
				$found[ $post['uri'] ] = self::item( 'bluesky', 'bsky:' . $post['uri'], 'https://bsky.app/profile/' . $handle . '/post/' . $rkey, $name . ' (@' . $handle . ')', $time, '', $text ?: ( $ext['title'] ?? '' ), $hits );
			}
		}
		return array_values( $found );
	}

	/**
	 * YouTube search is loose, so each video must name a term in its title, full description, or tags.
	 * The skip list (muted channels) takes channel IDs (UC...) or channel names, in any case.
	 */
	public static function from_youtube( $since ) {
		$skip = array_map( 'strtolower', self::lines( 'mentions_youtube_skip' ) );
		$ids  = array();
		foreach ( self::lines_nl( 'mentions_youtube_queries' ) as $q ) {
			$data = YouTube::api( 'search', array( 'part' => 'snippet', 'type' => 'video', 'order' => 'date', 'maxResults' => 50, 'q' => $q, 'publishedAfter' => gmdate( 'Y-m-d\TH:i:s\Z', $since ) ) );
			if ( is_wp_error( $data ) ) {
				if ( false !== stripos( $data->get_error_message(), 'quota' ) ) {
					// Each search costs 100 of the key's 10,000 daily units; the key is shared with TES-Video-Bot.
					return new \WP_Error( 'yt_quota', 'The YouTube API key used up its daily search limit. It resets at midnight Pacific time. Each run looks back ' . max( 1, (int) Settings::get( 'mentions_lookback_days' ) ) . ' days, so the next run catches any videos missed today.' );
				}
				return $data;
			}
			foreach ( $data['items'] ?? array() as $it ) {
				$channel = array( strtolower( $it['snippet']['channelId'] ?? '' ), strtolower( trim( $it['snippet']['channelTitle'] ?? '' ) ) );
				if ( ! array_intersect( $channel, $skip ) ) {
					$ids[ $it['id']['videoId'] ] = true;
				}
			}
		}
		$found = array();
		foreach ( array_chunk( array_keys( $ids ), 50 ) as $chunk ) {
			$data = YouTube::api( 'videos', array( 'part' => 'snippet', 'id' => implode( ',', $chunk ) ) );
			if ( is_wp_error( $data ) ) {
				return $data;
			}
			foreach ( $data['items'] ?? array() as $it ) {
				$sn   = $it['snippet'];
				$desc = (string) ( $sn['description'] ?? '' );
				$hay  = ( $sn['title'] ?? '' ) . ' ' . $desc . ' ' . implode( ' ', $sn['tags'] ?? array() );
				$hits = self::matched( $hay );
				if ( ! $hits || ! self::passes( $hay ) ) {
					continue;
				}
				// Show the part of the description around the first match.
				$pos = 0;
				foreach ( $hits as $h ) {
					$p = stripos( $desc, $h );
					if ( false !== $p ) {
						$pos = $p;
						break;
					}
				}
				$start   = max( 0, $pos - 100 );
				$snippet = substr( $desc, $start, 300 );
				if ( $start > 0 ) {
					// Start at a whole word, not in the middle of one.
					$snippet = '…' . ltrim( (string) preg_replace( '/^\S*\s/u', '', $snippet ) );
				}
				$found[] = self::item( 'youtube', 'yt:' . $it['id'], 'https://www.youtube.com/watch?v=' . $it['id'], (string) ( $sn['channelTitle'] ?? '' ), strtotime( (string) $sn['publishedAt'] ), (string) $sn['title'], $snippet, $hits );
			}
		}
		return $found;
	}

	/**
	 * MTGGoldfish deck pages: the "Similar Decks" list names each recent event, its date,
	 * and every place, deck, and player. One mention per event, with all of the deck's finishes.
	 * The key is the web: key of the event URL, so a Google Alert for the same page is a
	 * duplicate. Google links the page by number (/tournament/68629) or by name
	 * (/tournament/legacy-challenge-32-2026-12-05), so both URLs are keys.
	 */
	public static function from_goldfish( $since ) {
		$found = array();
		foreach ( self::lines_nl( 'mentions_goldfish_pages' ) as $page ) {
			$res = self::http_get( $page );
			if ( is_wp_error( $res ) ) {
				return $res;
			}
			if ( 200 !== wp_remote_retrieve_response_code( $res ) ) {
				return new \WP_Error( 'http', 'HTTP ' . wp_remote_retrieve_response_code( $res ) . ' from ' . $page );
			}
			$html   = wp_remote_retrieve_body( $res );
			$events = preg_split( '/<h4>/i', $html );
			array_shift( $events );
			$parsed = 0;
			foreach ( $events as $ev ) {
				if ( ! preg_match( '#<a href="/tournament/(\d+)">([^<]+)</a>\s*<nobr>on (\d{4}-\d{2}-\d{2})</nobr>#', $ev, $t ) ) {
					continue;
				}
				++$parsed;
				$time = strtotime( $t[3] . ' 12:00:00 ' . wp_timezone_string() );
				if ( $time < $since ) {
					continue;
				}
				preg_match_all( "#<td class='column-place'>\s*(.*?)\s*</td>.*?<span class='deck-price-online'>\s*<a href=\"(/deck/\d+)\#online\">([^<]+)</a>.*?<td class='column-player'>\s*(?:<a [^>]*>)?([^<]+)#s", $ev, $rows, PREG_SET_ORDER );
				if ( ! $rows ) {
					continue;
				}
				$name    = html_entity_decode( trim( $t[2] ), ENT_QUOTES, 'UTF-8' );
				$deck    = html_entity_decode( trim( $rows[0][3] ), ENT_QUOTES, 'UTF-8' );
				$places  = array_map( static fn( $r ) => preg_replace( '/\s*-\s*/', '-', wp_strip_all_tags( $r[1] ) ) . ' ' . html_entity_decode( trim( $r[4] ), ENT_QUOTES, 'UTF-8' ), $rows );
				$url     = 'https://www.mtggoldfish.com/tournament/' . $t[1];
				$snippet = $deck . ': ' . implode( ', ', $places ) . '.';
				$found[] = self::item( 'goldfish', 'web:' . $url, $url, 'mtggoldfish.com', $time, $name, $snippet, self::matched( $deck ) ?: array( $deck ), array( 'web:https://www.mtggoldfish.com/tournament/' . sanitize_title( $name ) ) );
			}
			if ( ! $parsed ) {
				// A page with no events means MTGGoldfish changed its layout: report it, do not go quiet.
				return new \WP_Error( 'layout', 'No events found on ' . $page . '. The page layout may have changed.' );
			}
		}
		return $found;
	}

	/** Google Alerts Atom feeds. The alert queries already hold the Magic words. */
	public static function from_web( $since ) {
		$skip  = array_map( 'strtolower', self::lines( 'mentions_skip_domains' ) );
		$found = array();
		foreach ( self::lines_nl( 'mentions_feeds' ) as $feed ) {
			$res = self::http_get( $feed );
			if ( is_wp_error( $res ) ) {
				return $res;
			}
			if ( 200 !== wp_remote_retrieve_response_code( $res ) ) {
				return new \WP_Error( 'http', 'HTTP ' . wp_remote_retrieve_response_code( $res ) . ' from a Google Alerts feed' );
			}
			$prev = libxml_use_internal_errors( true );
			$xml  = simplexml_load_string( wp_remote_retrieve_body( $res ) );
			libxml_use_internal_errors( $prev );
			if ( ! $xml ) {
				return new \WP_Error( 'xml', 'A Google Alerts feed did not parse' );
			}
			$alert = trim( str_replace( 'Google Alert - ', '', wp_strip_all_tags( (string) $xml->title ) ) );
			foreach ( $xml->entry as $e ) {
				$time = strtotime( (string) ( $e->published ?: $e->updated ) );
				if ( $time && $time < $since ) {
					continue;
				}
				// Google wraps the target in a redirect: .../url?...&url=<real>&...
				$link = (string) $e->link['href'];
				parse_str( (string) wp_parse_url( $link, PHP_URL_QUERY ), $q );
				$real = ! empty( $q['url'] ) ? $q['url'] : $link;
				$host = preg_replace( '/^www\./', '', strtolower( (string) wp_parse_url( $real, PHP_URL_HOST ) ) );
				if ( self::skipped_url( $host, (string) wp_parse_url( $real, PHP_URL_PATH ), $skip ) ) {
					continue;
				}
				$title   = html_entity_decode( wp_strip_all_tags( (string) $e->title ), ENT_QUOTES, 'UTF-8' );
				$content = html_entity_decode( wp_strip_all_tags( (string) $e->content ), ENT_QUOTES, 'UTF-8' );
				foreach ( self::lines( 'mentions_block' ) as $b ) {
					if ( false !== stripos( $title . ' ' . $content, $b ) ) {
						continue 2;
					}
				}
				$hits    = self::matched( $title . ' ' . $content ) ?: array( $alert );
				$found[] = self::item( 'web', 'web:' . $real, $real, $host, $time ?: time(), $title, $content, $hits );
			}
		}
		return $found;
	}

	/**
	 * True when a page is on a skipped site. An entry is a domain (youtube.com: youtube.com pages
	 * name the channel in their sidebar, and the YouTube source covers videos) or a domain and path
	 * (reddit.com/r/theepicstorm: the channel's own subreddit, but other subreddits still count).
	 * Subdomains match (old.reddit.com), and paths match whole segments in any case (/r/TheEPICStorm/...).
	 */
	public static function skipped_url( $host, $path, $skip ) {
		$path = strtolower( rtrim( $path, '/' ) );
		foreach ( $skip as $entry ) {
			$parts = explode( '/', preg_replace( '#^https?://(www\.)?#', '', strtolower( trim( $entry ) ) ), 2 );
			$d     = $parts[0];
			$p     = isset( $parts[1] ) ? '/' . trim( $parts[1], '/' ) : '';
			if ( '' === $d || ( $host !== $d && ! str_ends_with( $host, '.' . $d ) ) ) {
				continue;
			}
			if ( '' === $p || '/' === $p || $path === $p || str_starts_with( $path, $p . '/' ) ) {
				return true;
			}
		}
		return false;
	}

	/** Queries and feed URLs: one per line (they can hold commas). */
	private static function lines_nl( $key ) {
		return array_values( array_filter( array_map( 'trim', preg_split( '/\r?\n/', (string) Settings::get( $key ) ) ), 'strlen' ) );
	}
}
