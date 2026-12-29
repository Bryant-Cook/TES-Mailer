<?php
/**
 * YouTube Data API: recent uploads ranked by views, with blurbs taken from
 * the "///// DECK DESCRIPTION /////" part of each video description.
 */

namespace TES_Mailer;

defined( 'ABSPATH' ) || exit;

class YouTube {

	const API = 'https://www.googleapis.com/youtube/v3/';

	private static function get( $endpoint, $params ) {
		$params['key'] = Settings::yt_key();
		// The theme's key only accepts requests that name the website as the referrer.
		$res = wp_remote_get(
			add_query_arg( $params, self::API . $endpoint ),
			array(
				'timeout' => 20,
				'headers' => array( 'Referer' => home_url( '/' ) ),
			)
		);
		if ( is_wp_error( $res ) ) {
			return $res;
		}
		$body = json_decode( wp_remote_retrieve_body( $res ), true );
		if ( 200 !== wp_remote_retrieve_response_code( $res ) ) {
			return new \WP_Error( 'yt', $body['error']['message'] ?? 'YouTube API error' );
		}
		return $body;
	}

	/** Any Data API v3 call with the plugin key and the site referrer (Mentions uses search and videos). */
	public static function api( $endpoint, $params ) {
		return self::get( $endpoint, $params );
	}

	/** Video IDs uploaded since a Unix time (newest first). */
	public static function uploads_since( $since ) {
		$playlist = 'UU' . substr( Settings::get( 'yt_channel_id' ), 2 );
		$ids      = array();
		$token    = '';
		for ( $page = 0; $page < 15; $page++ ) {
			$params = array(
				'part'       => 'contentDetails',
				'playlistId' => $playlist,
				'maxResults' => 50,
			);
			if ( $token ) {
				$params['pageToken'] = $token;
			}
			$body = self::get( 'playlistItems', $params );
			if ( is_wp_error( $body ) ) {
				return $body;
			}
			$stop = false;
			foreach ( $body['items'] ?? array() as $item ) {
				$published = strtotime( $item['contentDetails']['videoPublishedAt'] ?? '' );
				if ( $published && $published < $since ) {
					$stop = true;
					continue;
				}
				$ids[] = $item['contentDetails']['videoId'];
			}
			$token = $body['nextPageToken'] ?? '';
			if ( $stop || ! $token ) {
				break;
			}
		}
		return $ids;
	}

	/** Full details for up to 50 IDs per call. */
	public static function details( $ids ) {
		$out = array();
		foreach ( array_chunk( $ids, 50 ) as $chunk ) {
			$body = self::get(
				'videos',
				array(
					'part' => 'snippet,statistics,contentDetails',
					'id'   => implode( ',', $chunk ),
				)
			);
			if ( is_wp_error( $body ) ) {
				return $body;
			}
			$out = array_merge( $out, $body['items'] ?? array() );
		}
		return $out;
	}

	/**
	 * Top long-form videos from the last N days by view count.
	 *
	 * @return array|\WP_Error List of video arrays ready for the template.
	 */
	public static function top_videos( $days, $count = 3 ) {
		$res = self::top_videos_api( $days, $count );
		if ( is_wp_error( $res ) || ! $res ) {
			$rss = self::top_videos_rss( $days, $count );
			if ( ! is_wp_error( $rss ) && $rss ) {
				return $rss;
			}
		}
		return $res;
	}

	/**
	 * Fallback without an API key: the channel RSS feed (latest 15 uploads)
	 * includes view counts. Shorts are detected because youtube.com/shorts/<id>
	 * answers 200 for a Short and redirects for a normal video.
	 */
	public static function top_videos_rss( $days, $count = 3 ) {
		$res = wp_remote_get( 'https://www.youtube.com/feeds/videos.xml?channel_id=' . rawurlencode( Settings::get( 'yt_channel_id' ) ), array( 'timeout' => 20 ) );
		if ( is_wp_error( $res ) || 200 !== wp_remote_retrieve_response_code( $res ) ) {
			return new \WP_Error( 'rss', 'YouTube RSS feed unavailable.' );
		}
		$xml = @simplexml_load_string( wp_remote_retrieve_body( $res ) ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
		if ( ! $xml ) {
			return new \WP_Error( 'rss', 'YouTube RSS feed could not be read.' );
		}
		$since  = time() - $days * DAY_IN_SECONDS;
		$videos = array();
		foreach ( $xml->entry as $entry ) {
			$yt    = $entry->children( 'http://www.youtube.com/xml/schemas/2015' );
			$media = $entry->children( 'http://search.yahoo.com/mrss/' )->group;
			$id    = (string) $yt->videoId;
			$pub   = strtotime( (string) $entry->published );
			if ( ! $id || $pub < $since ) {
				continue;
			}
			$short = wp_remote_head( 'https://www.youtube.com/shorts/' . rawurlencode( $id ), array( 'redirection' => 0, 'timeout' => 10 ) );
			if ( ! is_wp_error( $short ) && 200 === wp_remote_retrieve_response_code( $short ) ) {
				continue;
			}
			$stats = $media->children( 'http://search.yahoo.com/mrss/' )->community->statistics;
			$desc  = self::parse_description( (string) $media->children( 'http://search.yahoo.com/mrss/' )->description );
			$title = (string) $entry->title;
			$thumb = 'https://i.ytimg.com/vi/' . $id . '/maxresdefault.jpg';
			$head  = wp_remote_head( $thumb, array( 'timeout' => 10 ) );
			if ( is_wp_error( $head ) || 200 !== wp_remote_retrieve_response_code( $head ) ) {
				$thumb = 'https://i.ytimg.com/vi/' . $id . '/hqdefault.jpg';
			}
			$videos[] = array(
				'id'        => $id,
				'title'     => self::clean_title( $title ),
				'url'       => 'https://www.youtube.com/watch?v=' . $id,
				'thumb'     => Thumbs::make( $id, $thumb ),
				'views'     => $stats ? (int) $stats->attributes()->views : 0,
				'duration'  => '',
				'deck'      => $desc['deck'],
				'format'    => $desc['format'],
				'blurb'     => $desc['blurb'],
				'guide_id'  => Products::match_guide( $desc['deck'] . ' ' . $title, $desc['format'] ),
				'published' => (string) $entry->published,
			);
		}
		usort(
			$videos,
			static function ( $a, $b ) {
				return $b['views'] <=> $a['views'];
			}
		);
		return array_slice( $videos, 0, $count );
	}

	public static function top_videos_api( $days, $count = 3 ) {
		if ( ! Settings::yt_key() ) {
			return new \WP_Error( 'yt', 'No YouTube API key.' );
		}
		$ids = self::uploads_since( time() - $days * DAY_IN_SECONDS );
		if ( is_wp_error( $ids ) ) {
			return $ids;
		}
		if ( ! $ids ) {
			return array();
		}
		$items = self::details( $ids );
		if ( is_wp_error( $items ) ) {
			return $items;
		}
		$min    = (int) Settings::get( 'min_video_seconds' );
		$videos = array();
		foreach ( $items as $it ) {
			$secs = self::duration_seconds( $it['contentDetails']['duration'] ?? '' );
			if ( $secs < $min || 'none' !== ( $it['snippet']['liveBroadcastContent'] ?? 'none' ) ) {
				continue; // Skip Shorts and upcoming premieres.
			}
			$videos[] = self::to_card( $it, $secs );
		}
		usort(
			$videos,
			static function ( $a, $b ) {
				return $b['views'] <=> $a['views'];
			}
		);
		return array_slice( $videos, 0, $count );
	}

	/**
	 * Long-form videos published between two Unix times, oldest first
	 * (Monday, Wednesday, Friday). Skips Shorts and premieres that are not live yet.
	 *
	 * @return array|\WP_Error Video cards for the template.
	 */
	public static function videos_between( $since, $until ) {
		if ( ! Settings::yt_key() ) {
			return new \WP_Error( 'yt', 'No YouTube API key.' );
		}
		$ids = self::uploads_since( $since );
		if ( is_wp_error( $ids ) || ! $ids ) {
			return $ids;
		}
		$items = self::details( $ids );
		if ( is_wp_error( $items ) ) {
			return $items;
		}
		$min    = (int) Settings::get( 'min_video_seconds' );
		$videos = array();
		foreach ( $items as $it ) {
			$secs = self::duration_seconds( $it['contentDetails']['duration'] ?? '' );
			$at   = strtotime( $it['snippet']['publishedAt'] ?? '' );
			if ( $secs < $min || 'none' !== ( $it['snippet']['liveBroadcastContent'] ?? 'none' ) || ! $at || $at < $since || $at > $until ) {
				continue;
			}
			$videos[] = self::to_card( $it, $secs );
		}
		usort( $videos, static fn( $a, $b ) => strtotime( $a['published'] ) <=> strtotime( $b['published'] ) );
		return $videos;
	}

	public static function to_card( $it, $secs ) {
		$sn     = $it['snippet'];
		$desc   = self::parse_description( $sn['description'] ?? '' );
		$thumbs = $sn['thumbnails'] ?? array();
		$thumb  = $thumbs['maxres']['url'] ?? ( $thumbs['standard']['url'] ?? ( $thumbs['high']['url'] ?? '' ) );
		return array(
			'id'       => $it['id'],
			'title'    => self::clean_title( $sn['title'] ?? '' ),
			'url'      => 'https://www.youtube.com/watch?v=' . $it['id'],
			'thumb'    => Thumbs::make( $it['id'], $thumb ),
			'views'    => (int) ( $it['statistics']['viewCount'] ?? 0 ),
			'duration' => self::format_duration( $secs ),
			'deck'     => $desc['deck'],
			'format'   => $desc['format'],
			'blurb'    => $desc['blurb'],
			'guide_id' => Products::match_guide( $desc['deck'] . ' ' . ( $sn['title'] ?? '' ), $desc['format'] ),
			'published'=> $sn['publishedAt'] ?? '',
		);
	}

	/** "| Magic: The Gathering" adds nothing in an email about Magic. */
	public static function clean_title( $title ) {
		$title = preg_replace( '/\s*\|\s*(MTG\s+)?Magic:?\s*The Gathering\s*$/i', '', $title );
		return trim( html_entity_decode( $title, ENT_QUOTES, 'UTF-8' ) );
	}

	/**
	 * Pull the deck, format, and first DECK DESCRIPTION (or VIDEO DESCRIPTION) paragraph from a description.
	 * Strips YouTube's _italic_ and *bold* markers.
	 */
	public static function parse_description( $desc ) {
		$deck   = '';
		$format = '';
		// "Bryant Cook plays *Deck*", "goes 🏆UNDEFEATED🏆 with *Deck*", "shows off his *Deck*", "reacts to the *... Announcement*".
		if ( preg_match( '/plays\s+\*([^*]+)\*/i', $desc, $m ) || preg_match( '/Bryant Cook\b[^\n*]*\*([^*\n]+)\*/iu', $desc, $m ) ) {
			$deck = trim( $m[1], " .,!" );
			$deck = preg_replace( '/\s*Banned\s*(&|and)\s*Restricted(\s+Announcement)?$/i', ' B&R', $deck );
			$deck = trim( $deck );
		}
		if ( preg_match( '/in an?\s+([A-Za-z]+)\s+League/i', $desc, $m ) ) {
			$format = ucfirst( strtolower( $m[1] ) );
		}

		$blurb = '';
		if ( preg_match( '#/{3,}\s*(?:DECK|VIDEO) DESCRIPTION\s*/{3,}\*?\s*\R(.+?)(\R\s*\R|\*?/{3,})#si', $desc, $m ) ) {
			$blurb = $m[1];
		} else {
			// Fallback: first paragraph that is not the "Bryant Cook plays" line or a link line.
			foreach ( preg_split( '/\R\s*\R/', $desc ) as $para ) {
				if ( strlen( $para ) > 80 && ! preg_match( '#https?://|Bryant Cook plays#i', $para ) ) {
					$blurb = $para;
					break;
				}
			}
		}
		return array(
			'deck'   => self::strip_marks( $deck ),
			'format' => $format,
			'blurb'  => self::trim_sentences( self::strip_marks( self::strip_headers( $blurb ) ), 320 ),
		);
	}

	/**
	 * Short name for a video with no deck in its description, for subject lines.
	 * "NO LEGACY CHANGES! Broodscale & Malevolent Rumble Banned — B&R Live Reaction" → "Broodscale & Malevolent Rumble Banned".
	 */
	public static function short_title( $title ) {
		$t = trim( preg_replace( '/[\x{1F000}-\x{1FFFF}\x{2600}-\x{27BF}\x{FE0F}]/u', '', (string) $title ) );
		$t = preg_replace( '/^[^a-z]*?[?!]+\s+(?=\S)/u', '', $t ); // All-caps hook ("IT PAID OFF!").
		$t = preg_replace( '/\s+[—–|]\s+.*$/u', '', $t );         // " — MTG Vintage", " | ...".
		$t = trim( $t );
		return '' !== $t ? $t : trim( (string) $title );
	}

	/** Remove section headers such as "///// VIDEO DESCRIPTION /////". They never belong in an email. */
	public static function strip_headers( $text ) {
		return trim( preg_replace( '#[*_]*/{3,}[^/\r\n]{0,80}/{3,}[*_]*\s*#u', '', (string) $text ) );
	}

	public static function strip_marks( $text ) {
		$text = preg_replace( '/(^|[\s(])[_*]+(?=\S)/u', '$1', $text );
		$text = preg_replace( '/(?<=\S)[_*]+(?=[\s).,!?:;]|$)/u', '', $text );
		return trim( preg_replace( '/\s+/', ' ', $text ) );
	}

	/** Cut at the last full sentence that fits. */
	public static function trim_sentences( $text, $max ) {
		if ( mb_strlen( $text ) <= $max ) {
			return $text;
		}
		$cut = mb_substr( $text, 0, $max );
		$end = max( mb_strrpos( $cut, '. ' ) ?: 0, mb_strrpos( $cut, '! ' ) ?: 0, mb_strrpos( $cut, '? ' ) ?: 0 );
		return $end > 80 ? mb_substr( $cut, 0, $end + 1 ) : rtrim( mb_substr( $cut, 0, mb_strrpos( $cut, ' ' ) ), ',;: ' ) . '…';
	}

	public static function duration_seconds( $iso ) {
		if ( ! preg_match( '/^P(?:(\d+)D)?T?(?:(\d+)H)?(?:(\d+)M)?(?:(\d+)S)?$/', $iso, $m ) ) {
			return 0;
		}
		return ( (int) ( $m[1] ?? 0 ) ) * 86400 + ( (int) ( $m[2] ?? 0 ) ) * 3600 + ( (int) ( $m[3] ?? 0 ) ) * 60 + (int) ( $m[4] ?? 0 );
	}

	public static function format_duration( $secs ) {
		$h = intdiv( $secs, 3600 );
		$m = intdiv( $secs % 3600, 60 );
		$s = $secs % 60;
		return $h ? sprintf( '%d:%02d:%02d', $h, $m, $s ) : sprintf( '%d:%02d', $m, $s );
	}

	public static function format_views( $n ) {
		if ( $n >= 1000000 ) {
			return round( $n / 1000000, 1 ) . 'M';
		}
		if ( $n >= 1000 ) {
			return round( $n / 1000, 1 ) . 'K';
		}
		return (string) $n;
	}
}
