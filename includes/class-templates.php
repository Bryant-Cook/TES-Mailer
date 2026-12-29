<?php
/**
 * Email HTML.
 *
 * Email clients ignore class-based CSS in many cases (Gmail strips most of
 * <head>, Outlook uses Word to render), so email markup uses inline styles
 * and tables. This is the one place in the project where inline styles are
 * required. The website itself never uses them.
 */

namespace TES_Mailer;

defined( 'ABSPATH' ) || exit;

class Templates {

	// Palette. Inline styles use the DARK values (the theme's dark-theme colors), so Gmail on
	// desktop, which ignores dark/light CSS, shows the dark design. color_modes() tags each color
	// with a class, and the LIGHT map swaps in the theme's light colors for mail apps in light mode.
	// Every dark value that changes must be unique to its role (so HEAD is #fefefe, not #ffffff).
	const BG        = '#0b0b0b'; // Outer frame behind the token collage. Same in both modes.
	const PANEL     = '#141414';
	const CARD      = '#1c1c1c';
	const LINE      = '#2a2a2a';
	const TEXT      = '#e8e8e8';
	const HEAD      = '#fefefe'; // Headings and strong text. White button labels stay #ffffff.
	const MUTED     = '#a3a3a3';
	const RED       = '#f34022';
	const RED_TXT   = '#f34022';
	const BLUE      = '#3d86c2';
	const GOLD      = '#f6b83f';
	const GREEN     = '#0dbe22'; // Prices, from the site's dark theme (.price). Light: #177e23.
	const HEAD_BG   = '#000000'; // Logo bar.
	const FOOT_BG   = '#010101';
	const FOOT_TXT  = '#8a8a8a';
	const FOOT_LINK = '#bdbdbd';
	const OUTLINE   = '#5a5a5a';

	/** Dark value => light value, per CSS property. Colors not listed stay the same in both modes. */
	const LIGHT = array(
		'color'      => array(
			'#e8e8e8' => '#444444',
			'#fefefe' => '#222222',
			'#a3a3a3' => '#666666',
			'#f34022' => '#eb0400',
			'#3d86c2' => '#0078ba',
			'#f6b83f' => '#956000',
			'#0dbe22' => '#177e23',
			'#8a8a8a' => '#676767',
			'#bdbdbd' => '#4a4a4a',
		),
		'background' => array(
			'#141414' => '#ffffff',
			'#1c1c1c' => '#f7f7f7',
			'#000000' => '#ffffff',
			'#010101' => '#f2f2f2',
			'#2a2a2a' => '#e2e2e2', // Lines and table header bands (backgrounds, because Gmail flips borders).
			'#f34022' => '#eb0400',
			'#3d86c2' => '#0078ba',
		),
		'border'     => array(
			'#2a2a2a' => '#d8d8d8',
			'#f34022' => '#eb0400',
			'#3d86c2' => '#0078ba',
			'#f6b83f' => '#956000',
			'#5a5a5a' => '#c4c4c4',
		),
	);

	// Alfa Slab One and Bebas Neue load from our server (assets/fonts) in clients that allow web
	// fonts (Apple Mail, iOS Mail). Gmail strips web fonts, so each stack falls back by weight:
	// headings to Arial Black / bold sans, labels to bold Arial.
	const F_HEAD  = "'Alfa Slab One', 'Arial Black', 'Helvetica Neue', Arial, sans-serif";
	const F_LABEL = "'Bebas Neue', 'Arial Narrow', Arial, sans-serif";
	const F_BODY  = "Roboto, 'Helvetica Neue', Helvetica, Arial, sans-serif";

	/* ------------------------------------------------------------------
	 * Personalization
	 * ------------------------------------------------------------------ */

	public static function personalize( $html, $sub ) {
		$first = trim( (string) ( $sub->first_name ?? '' ) );
		$email = (string) ( $sub->email ?? '' );
		return strtr(
			$html,
			array(
				'{{first_name}}' => esc_html( $first ? $first : 'there' ),
				'{{prefs_url}}'  => esc_url( Subscribers::prefs_url( $sub ) ),
				'{{unsub_url}}'  => esc_url( Subscribers::prefs_url( $sub, 'unsubscribe' ) ),
				// {{email}} is filled after color_modes() runs, so it cannot be pre-linked there.
				// Left as plain text, Gmail links it in its own blue. Every text link is red, so link it here.
				'{{email}}'      => $email ? self::red_link( 'mailto:' . $email, $email ) : '',
				// The address as a red link to the person's preferences page. The Gmail app paints
				// mailto links blue, but it keeps the color of normal web links.
				'{{email_prefs}}' => $email ? self::red_link( Subscribers::prefs_url( $sub ), $email ) : '',
				'{{email_raw}}'  => esc_html( $email ),
			)
		);
	}

	/**
	 * A text link in the TES style: dark-mode red #f34022, underlined (light mode #eb0400 via mc-f34022).
	 * Every text link in every email uses this color, including email addresses Gmail would link.
	 */
	public static function red_link( $url, $text ) {
		return '<a href="' . esc_url( $url ) . '" class="mc-' . substr( self::RED_TXT, 1 ) . '" style="color:' . self::RED_TXT . ';text-decoration:underline;">' . self::red_text( esc_html( $text ) ) . '</a>';
	}

	/**
	 * Escaped link text in red spans. Phone mail apps (Gmail, iOS Mail) detect email addresses
	 * even inside our own link and paint them blue. A zero-width non-joiner after "@" (invisible)
	 * means the text no longer reads as an address, and the spans keep the red if an app resets the link.
	 */
	private static function red_text( $escaped ) {
		$span  = '<span class="mc-' . substr( self::RED_TXT, 1 ) . '" style="color:' . self::RED_TXT . ';text-decoration:underline;">';
		$parts = explode( '@', $escaped, 2 );
		return 2 === count( $parts ) ? $span . $parts[0] . '</span>' . $span . '@&zwnj;' . $parts[1] . '</span>' : $span . $escaped . '</span>';
	}

	/** Subject lines: "{first_name}" is dropped cleanly when unknown. */
	public static function personalize_text( $text, $sub ) {
		$first = trim( (string) ( $sub->first_name ?? '' ) );
		if ( '' === $first ) {
			$text = preg_replace( '/,?\s*\{first_name\}/', '', $text );
		}
		return str_replace( '{first_name}', $first, $text );
	}

	/* ------------------------------------------------------------------
	 * Building blocks
	 * ------------------------------------------------------------------ */

	/** Plugin asset URL with a version from the file's change time (busts Gmail's image cache). */
	public static function asset( $path ) {
		$file = TES_MAILER_DIR . $path;
		return TES_MAILER_URL . $path . ( file_exists( $file ) ? '?v=' . filemtime( $file ) : '' );
	}

	private static function e( $s ) {
		return esc_html( (string) $s );
	}

	/**
	 * Bulletproof button (table-based, works in Outlook). Same look as the
	 * website's .btn: heading font, uppercase, white text.
	 *
	 * @param string $variant red, blue (website tertiary), outline, youtube, or discord.
	 * @param bool   $center  Center the button in its cell.
	 * @param bool   $small   Smaller text and padding for narrow columns.
	 * @param bool   $play    Add a rounded play triangle (video buttons only).
	 */
	public static function button( $url, $label, $variant = 'red', $center = false, $small = false, $play = false ) {
		$colors = array(
			'red'     => self::RED,
			'blue'    => self::BLUE,
			'youtube' => '#FF0000', // YouTube brand red.
			'discord' => '#5865F2', // Discord brand "blurple".
			'outline' => 'transparent',
		);
		$bg     = $colors[ $variant ] ?? self::RED;
		$icon   = '';
		if ( $play ) {
			$icon = '<img src="' . esc_url( self::asset( 'assets/img/play-white.png' ) ) . '" width="10" height="12" alt="" style="display:inline-block;width:10px;height:12px;border:0;margin:0 8px 0 0;vertical-align:-1px;">';
		} elseif ( in_array( $variant, array( 'youtube', 'discord' ), true ) ) {
			$icon = '<img src="' . esc_url( self::asset( 'assets/img/' . $variant . '-white.png' ) ) . '" width="27" height="20" alt="" style="display:inline-block;width:27px;height:20px;border:0;margin:0 8px 0 0;vertical-align:-4px;">';
			$small = false;
		}
		$border = 'outline' === $variant ? '2px solid ' . self::OUTLINE : '2px solid ' . $bg;
		$fg     = 'outline' === $variant ? self::HEAD : '#ffffff';
		$table  = $center
			? '<table role="presentation" align="center" cellpadding="0" cellspacing="0" border="0" style="border-collapse:separate;margin:0 auto 8px;">'
			: '<table role="presentation" cellpadding="0" cellspacing="0" border="0" style="border-collapse:separate;display:inline-table;margin:0 6px 8px 0;">';
		$size   = $small ? 'padding:11px 12px;font-size:13px;' : 'padding:13px 20px;font-size:15px;';
		if ( in_array( $variant, array( 'youtube', 'discord' ), true ) ) {
			$size = 'padding:12px 20px;font-size:19px;';
		}
		return $table . '<tr><td align="center" style="border-radius:6px;background:' . $bg . ';border:' . $border . ';">'
			. '<a href="' . esc_url( $url ) . '" style="display:block;' . $size . 'font-family:' . self::F_HEAD . ';font-weight:900;letter-spacing:.5px;line-height:18px;color:' . $fg . ';text-decoration:none;text-transform:uppercase;">' . $icon . self::e( $label ) . '</a>'
			. '</td></tr></table>';
	}

	public static function label( $text, $color = null ) {
		$color = $color ? $color : self::RED_TXT;
		return '<p style="margin:0 0 6px;font-family:' . self::F_LABEL . ';font-weight:700;font-size:18px;letter-spacing:3px;line-height:22px;color:' . $color . ';text-transform:uppercase;">' . self::e( $text ) . '</p>';
	}

	public static function h1( $text ) {
		return '<h1 style="margin:0 0 8px;font-family:' . self::F_HEAD . ';font-weight:900;font-size:34px;line-height:40px;color:' . self::RED_TXT . ';text-transform:uppercase;" class="h1">' . self::e( $text ) . '</h1>';
	}

	public static function h2( $text, $size = 24 ) {
		return '<h2 style="margin:0 0 10px;font-family:' . self::F_HEAD . ';font-weight:900;font-size:' . (int) $size . 'px;line-height:' . (int) ( $size * 1.25 ) . 'px;color:' . self::HEAD . ';">' . self::e( $text ) . '</h2>';
	}

	public static function p( $text, $muted = false, $size = 16 ) {
		return '<p style="margin:0 0 16px;font-family:' . self::F_BODY . ';font-size:' . (int) $size . 'px;line-height:' . (int) round( $size * 1.6 ) . 'px;color:' . ( $muted ? self::MUTED : self::TEXT ) . ';">' . nl2br( self::e( $text ) ) . '</p>';
	}

	/** A padded row inside the 600px container. */
	public static function row( $inner, $bg = null, $pad = '28px 32px' ) {
		$bg = $bg ? $bg : self::PANEL;
		return '<tr><td class="px" style="padding:' . $pad . ';background:' . $bg . ';">' . $inner . '</td></tr>';
	}

	public static function divider() {
		return '<tr><td style="padding:0 32px;background:' . self::PANEL . ';" class="px"><table role="presentation" width="100%" cellpadding="0" cellspacing="0"><tr><td style="background:' . self::LINE . ';font-size:0;line-height:0;height:1px;">&nbsp;</td></tr></table></td></tr>';
	}

	public static function img( $src, $alt, $width, $link = '', $class = 'fluid' ) {
		$tag = '<img src="' . esc_url( $src ) . '" width="' . (int) $width . '" alt="' . esc_attr( $alt ) . '" style="display:block;margin:0 auto;width:100%;max-width:' . (int) $width . 'px;height:auto;border:0;border-radius:8px;outline:none;text-decoration:none;" class="' . esc_attr( $class ) . '">';
		return $link ? '<a href="' . esc_url( $link ) . '" style="text-decoration:none;">' . $tag . '</a>' : $tag;
	}

	/* ------------------------------------------------------------------
	 * Layout
	 * ------------------------------------------------------------------ */

	/**
	 * @param string $inner Rows (<tr>) for the container.
	 * @param array  $o     title, preheader, eyebrow, reason (why they got it), marketing (bool).
	 */
	public static function layout( $inner, $o = array() ) {
		return self::color_modes( self::open( $o ) . $inner . self::close( $o ) );
	}

	/**
	 * Dark is the default. This adds three things to finished email HTML. Safe to run twice.
	 * 1. Light mode: tag each inline color from the LIGHT map with a class, and add a
	 *    prefers-color-scheme: light block (Apple Mail, iOS Mail, Outlook) that swaps it.
	 * 2. Gmail apps in dark mode flip a dark email to light. Gmail never recolors background
	 *    images, so each dark background also gets a one-color gradient image that stays put.
	 * 3. Gray and white text sits in two blend-mode layers (screen, then difference) that only
	 *    Gmail sees (u + .body). They undo Gmail's text flip and do nothing when it does not flip.
	 *    Colored text is left alone, because the undo would turn red into cyan.
	 */
	public static function color_modes( $html ) {
		if ( false !== strpos( $html, 'id="tes-modes"' ) ) {
			return $html;
		}
		$map  = self::LIGHT;
		$html = preg_replace_callback(
			'/<[a-z][a-z0-9]*\b[^>]*\bstyle="([^"]*)"[^>]*>/i',
			function ( $m ) use ( $map ) {
				$classes = array();
				$borders = array();
				$lock    = '';
				$has_img = false !== stripos( $m[1], 'background-image' );
				foreach ( explode( ';', html_entity_decode( $m[1] ) ) as $decl ) {
					$parts = explode( ':', $decl, 2 );
					if ( count( $parts ) < 2 ) {
						continue;
					}
					$prop = strtolower( trim( $parts[0] ) );
					$hex  = self::hex( $parts[1] );
					if ( ! $hex ) {
						continue;
					}
					if ( 'color' === $prop && isset( $map['color'][ $hex ] ) ) {
						$classes[] = 'mc-' . substr( $hex, 1 );
					} elseif ( in_array( $prop, array( 'background', 'background-color' ), true ) ) {
						if ( isset( $map['background'][ $hex ] ) ) {
							$classes[] = 'mb-' . substr( $hex, 1 );
						}
						if ( ! $has_img ) {
							$lock = 'background-image:linear-gradient(' . $hex . ',' . $hex . ');';
						}
					} elseif ( 0 === strpos( $prop, 'border' ) ) {
						$borders[ $hex ] = true;
					}
				}
				// Only when every border on the element is one mapped color (border-color sets all sides).
				if ( 1 === count( $borders ) && isset( $map['border'][ key( $borders ) ] ) ) {
					$classes[] = 'ml-' . substr( key( $borders ), 1 );
				}
				if ( $lock && false !== stripos( $m[1], 'border-radius' ) ) {
					$classes[] = 'gr';
				}
				$tag = $m[0];
				if ( $lock ) {
					$tag = str_replace( 'style="' . $m[1] . '"', 'style="' . rtrim( $m[1], '; ' ) . ';' . $lock . '"', $tag );
				}
				if ( ! $classes ) {
					return $tag;
				}
				if ( preg_match( '/\sclass="/i', $tag ) ) {
					return preg_replace( '/\sclass="/i', ' class="' . implode( ' ', $classes ) . ' ', $tag, 1 );
				}
				return preg_replace( '/^<([a-z][a-z0-9]*)/i', '<$1 class="' . implode( ' ', $classes ) . '"', $tag, 1 );
			},
			$html
		);

		$html = self::wrap_gray_text( $html );

		$html = preg_replace( '/<body\b(?![^>]*class=)/i', '<body class="body"', $html, 1 );
		return str_replace( '</head>', self::mode_css() . '</head>', $html );
	}

	/**
	 * Wrap every gray or white text run in the body in the two Gmail blend layers.
	 *
	 * This walks the tags one by one, so it also reaches text that shares a block
	 * with a link, a badge, or a table (the tier names in the sleeve chart, the review
	 * credit line, WooCommerce addresses and buttons). The old block-by-block pass
	 * skipped those blocks, so Gmail's apps showed their text dark on dark.
	 * Skipped: colored text (the undo would turn red into cyan), links with no inline
	 * color (they inherit link blue), hidden elements, and text already wrapped.
	 * Emoji stay outside the layers, because the undo recolors them (a blue fire emoji).
	 */
	private static function wrap_gray_text( $html ) {
		$at = stripos( $html, '<body' );
		if ( false === $at ) {
			return $html;
		}
		$parts = preg_split( '/(<!--.*?-->|<[^>]+>)/s', substr( $html, $at ), -1, PREG_SPLIT_DELIM_CAPTURE );
		$void  = array( 'br', 'img', 'hr', 'meta', 'link', 'input', 'wbr', 'col', 'source', 'area' );
		$rows  = array( 'table', 'thead', 'tbody', 'tfoot', 'tr', 'ul', 'ol' );
		$stack = array();
		$out   = '';
		foreach ( $parts as $part ) {
			if ( '' === $part ) {
				continue;
			}
			if ( '<' === $part[0] ) {
				$out .= $part;
				if ( 0 === strpos( $part, '<!' ) ) {
					continue;
				}
				if ( preg_match( '/^<\/([a-z0-9]+)/i', $part, $m ) ) {
					$tag = strtolower( $m[1] );
					for ( $i = count( $stack ) - 1; $i >= 0; $i-- ) {
						if ( $stack[ $i ]['tag'] === $tag ) {
							array_splice( $stack, $i );
							break;
						}
					}
					continue;
				}
				if ( ! preg_match( '/^<([a-z0-9]+)/i', $part, $m ) ) {
					continue;
				}
				$tag = strtolower( $m[1] );
				if ( in_array( $tag, $void, true ) || '/>' === substr( $part, -2 ) ) {
					continue;
				}
				$parent = $stack ? end( $stack ) : array( 'gray' => true, 'skip' => false, 'color' => self::TEXT, 'link' => false, 'addr' => false );
				$gray   = $parent['gray'];
				$skip   = $parent['skip'];
				$color  = $parent['color'];
				if ( preg_match( '/[";\s]color:\s*(#[0-9a-f]{3,6})/i', $part, $cm ) ) {
					$color = self::hex( $cm[1] );
					$gray  = self::is_gray( $color );
				} elseif ( 'a' === $tag ) {
					$gray = false;
				}
				if ( preg_match( '/\bclass="[^"]*\bgb-s\b/', $part ) || preg_match( '/display:\s*none/i', $part ) || in_array( $tag, array( 'style', 'script', 'title' ), true ) ) {
					$skip = true;
				}
				$stack[] = array(
					'tag'   => $tag,
					'gray'  => $gray,
					'skip'  => $skip,
					'color' => $color,
					'link'  => $parent['link'] || 'a' === $tag,
					// The customer name line (WC_Emails::split_address_name) is not part of the Maps link.
					'addr'  => ( $parent['addr'] || 'address' === $tag ) && ! preg_match( '/\bclass="[^"]*\baddress-name\b/', $part ),
				);
				continue;
			}
			$top   = $stack ? end( $stack ) : null;
			$plain = trim( html_entity_decode( $part, ENT_QUOTES, 'UTF-8' ), " \t\n\r\0\x0B\u{00A0}" );
			if ( ! $top || $top['skip'] || ! $top['gray'] || in_array( $top['tag'], $rows, true ) || '' === $plain ) {
				$out .= $part;
				continue;
			}
			$out .= $top['link'] ? self::wrap_run( $part ) : self::link_run( $part, $top['color'], $top['addr'] );
		}
		return substr( $html, 0, $at ) . $out;
	}

	/**
	 * The Gmail apps turn plain email addresses, street addresses, dates, and order numbers
	 * into their own blue links. Inside the blend layers that blue comes out gold. So link them
	 * first, in the text's own color with no underline: Gmail leaves existing links alone.
	 * Email addresses and web addresses (even a bare "theepicstorm.com") become red underlined
	 * links, like every text link. Order numbers
	 * open My Account > Orders and dates go to the site, both in the text color.
	 * Every line of an <address> gets linked (to Maps), because Gmail reads the lines as one
	 * address and links any line left plain (the city and country turned gold).
	 */
	private static function link_run( $text, $color, $in_address ) {
		$color = $color ? $color : self::TEXT;
		$class = isset( self::LIGHT['color'][ $color ] ) ? ' class="mc-' . substr( $color, 1 ) . '"' : '';
		$style = ' style="color:' . $color . ';text-decoration:none;"';
		$plain = html_entity_decode( $text, ENT_QUOTES, 'UTF-8' );
		$email = '[A-Z0-9._%+\-]+@[A-Z0-9.\-]+\.[A-Z]{2,}';
		$month = '(?:Jan(?:uary)?|Feb(?:ruary)?|Mar(?:ch)?|Apr(?:il)?|May|June?|July?|Aug(?:ust)?|Sep(?:t(?:ember)?)?|Oct(?:ober)?|Nov(?:ember)?|Dec(?:ember)?)\.?';
		$date  = $month . '\s+\d{1,2},?\s+\d{4}|\d{1,2}\/\d{1,2}\/\d{2,4}';
		$order = '#\d{4,}';
		// Web addresses and bare domains ("theepicstorm.com"): Gmail links these in blue too.
		$web   = '(?:https?:\/\/)?(?:[A-Z0-9\-]+\.)+(?:com|net|org|gg|io|co|tv|me|us|app|shop|store)\b(?:\/[^\s<"]*[^\s<".,!?)])?';
		$any   = '/(' . $email . '|' . $web . '|' . $date . '|' . $order . ')/i';
		if ( preg_match( $any, $plain ) ) {
			$pieces = preg_split( $any, $text, -1, PREG_SPLIT_DELIM_CAPTURE );
			$out    = '';
			foreach ( $pieces as $i => $piece ) {
				if ( 1 !== $i % 2 ) {
					$out .= '' === $piece ? '' : self::wrap_run( $piece );
					continue;
				}
				if ( preg_match( '/^' . $email . '$/i', $piece ) ) {
					// Email addresses are real links, so they get the red text-link style like every other link.
					// Red stays outside the blend layers (the Gmail undo would turn it cyan).
					$out .= '<a href="' . esc_attr( 'mailto:' . html_entity_decode( $piece, ENT_QUOTES, 'UTF-8' ) ) . '" class="mc-' . substr( self::RED_TXT, 1 ) . '" style="color:' . self::RED_TXT . ';text-decoration:underline;">' . self::red_text( $piece ) . '</a>';
					continue;
				} elseif ( preg_match( '/^' . $web . '$/i', $piece ) ) {
					// Web addresses are real links too: red and underlined.
					$url  = html_entity_decode( $piece, ENT_QUOTES, 'UTF-8' );
					$url  = preg_match( '#^https?://#i', $url ) ? $url : 'https://' . $url;
					$out .= '<a href="' . esc_url( $url ) . '" class="mc-' . substr( self::RED_TXT, 1 ) . '" style="color:' . self::RED_TXT . ';text-decoration:underline;">' . $piece . '</a>';
					continue;
				} elseif ( '#' === $piece[0] ) {
					$href = function_exists( 'wc_get_account_endpoint_url' ) ? wc_get_account_endpoint_url( 'orders' ) : home_url( '/my-account/orders/' );
				} else {
					$href = home_url( '/' );
				}
				$out .= '<a href="' . esc_attr( $href ) . '"' . $class . $style . '>' . self::wrap_run( $piece ) . '</a>';
			}
			return $out;
		}
		if ( $in_address ) {
			$url = 'https://www.google.com/maps/search/?api=1&query=' . rawurlencode( trim( $plain ) );
			return '<a href="' . esc_url( $url ) . '"' . $class . $style . '>' . self::wrap_run( $text ) . '</a>';
		}
		return self::wrap_run( $text );
	}

	/** One text run in the blend layers, with any emoji left outside. */
	private static function wrap_run( $text ) {
		$open   = '<span class="gb-s"><span class="gb-d">';
		$close  = '</span></span>';
		// Emoji and link placeholders ({{email}}, {{email_prefs}}) stay outside the layers. The
		// placeholders become red links after this runs, and inside the layers red turns blue in Gmail.
		$pieces = preg_split( '/([\x{1F000}-\x{1FAFF}\x{2600}-\x{27BF}\x{2B00}-\x{2BFF}\x{FE0F}\x{200D}]+|\{\{email(?:_prefs)?\}\})/u', $text, -1, PREG_SPLIT_DELIM_CAPTURE );
		if ( false === $pieces ) {
			return $open . $text . $close;
		}
		$out = '';
		foreach ( $pieces as $i => $piece ) {
			$out .= ( 1 === $i % 2 || '' === trim( $piece ) ) ? $piece : $open . $piece . $close;
		}
		return $out;
	}

	/** First #rgb or #rrggbb in a CSS value, as lowercase #rrggbb. */
	private static function hex( $value ) {
		if ( ! preg_match( '/#([0-9a-f]{6}|[0-9a-f]{3})\b/i', (string) $value, $hm ) ) {
			return '';
		}
		$h = strtolower( $hm[1] );
		return '#' . ( 3 === strlen( $h ) ? $h[0] . $h[0] . $h[1] . $h[1] . $h[2] . $h[2] : $h );
	}

	/** True for white, gray, and black (no hue). */
	private static function is_gray( $hex ) {
		if ( ! $hex ) {
			return false;
		}
		$rgb = array( hexdec( substr( $hex, 1, 2 ) ), hexdec( substr( $hex, 3, 2 ) ), hexdec( substr( $hex, 5, 2 ) ) );
		return max( $rgb ) - min( $rgb ) <= 12;
	}

	/** Light-mode CSS and the Gmail blend layers, each in its own block so Gmail drops only what it cannot read. */
	private static function mode_css() {
		$rules = array();
		foreach ( self::LIGHT['color'] as $dark => $light ) {
			$rules[] = '.mc-' . substr( $dark, 1 ) . '{color:' . $light . '!important;}';
		}
		foreach ( self::LIGHT['background'] as $dark => $light ) {
			$rules[] = '.mb-' . substr( $dark, 1 ) . '{background-color:' . $light . '!important;background-image:none!important;}';
		}
		foreach ( self::LIGHT['border'] as $dark => $light ) {
			$rules[] = '.ml-' . substr( $dark, 1 ) . '{border-color:' . $light . '!important;}';
		}
		// WooCommerce table row lines are 1px gradients (Gmail flips borders); light lines in light mode.
		$rules[] = 'td.td,th.td,tr.has-note+tr td{background-image:linear-gradient(#e2e2e2,#e2e2e2)!important;}tr.has-note td{background-image:none!important;}';
		$logo  = '.tes-head{background-image:none!important;background-color:#ffffff!important;}.logo-dm{display:none!important;}.logo-lm{display:block!important;max-height:none!important;overflow:visible!important;}';
		$light = '<style id="tes-modes">:root{color-scheme:light dark;supported-color-schemes:light dark;}@media (prefers-color-scheme:light){' . implode( '', $rules ) . $logo . '}</style>';
		// On phones, Gmail lightens a rounded box's background color, and that color shows at the
		// curved corners under the locked gradient. Clear it there; the gradient alone colors the box.
		$gmail = '<style>u + .body .gb-s{background:#000000;mix-blend-mode:screen;}u + .body .gb-d{background:#000000;mix-blend-mode:difference;}@media only screen and (max-width:700px){u + .body .gr{background-color:transparent!important;}}</style>';
		return $light . $gmail;
	}

	/** Everything before the content rows (also used by the WooCommerce header template). */
	public static function open( $o = array() ) {
		$title     = self::e( $o['title'] ?? 'The EPIC Storm' );
		$preheader = self::e( $o['preheader'] ?? '' );
		$pad       = str_repeat( '&#8199;&#65279;&#847; ', 40 );

		$html  = '<!doctype html><html lang="en"><head><meta charset="utf-8">';
		$html .= '<meta name="viewport" content="width=device-width,initial-scale=1"><meta name="x-apple-disable-message-reformatting">';
		$html .= '<meta name="color-scheme" content="light dark"><meta name="supported-color-schemes" content="light dark">';
		$html .= '<title>' . $title . '</title>';
		
		$html .= '<style>
			@font-face{font-family:\'Alfa Slab One\';font-style:normal;font-weight:400 900;src:url(' . esc_url( self::asset( 'assets/fonts/alfa-slab-one.woff2' ) ) . ') format(\'woff2\');}
			@font-face{font-family:\'Bebas Neue\';font-style:normal;font-weight:400 700;src:url(' . esc_url( self::asset( 'assets/fonts/bebas-neue.woff2' ) ) . ') format(\'woff2\');}
			body{margin:0!important;padding:0!important;background:' . self::BG . ';}
			a{color:' . self::RED_TXT . ';}
			a[x-apple-data-detectors]{color:inherit!important;text-decoration:inherit!important;font-size:inherit!important;font-family:inherit!important;font-weight:inherit!important;line-height:inherit!important;}
			@media only screen and (max-width:620px){
				.container{width:100%!important;}
				.px{padding-left:18px!important;padding-right:18px!important;}
				.col{display:block!important;width:100%!important;max-width:100%!important;padding:0 0 22px 0!important;}
				.h1{font-size:28px!important;line-height:34px!important;}
				.fluid{width:100%!important;max-width:100%!important;}
				.gimg{width:200px!important;height:200px!important;}
				.hide-sm{display:none!important;}
				.eb-dot{display:none!important;}
				.eb-part{display:block!important;}
				.card1{padding:18px 18px 0!important;box-sizing:border-box!important;}
				.card2{padding:16px 18px 18px!important;box-sizing:border-box!important;}
				.star{font-size:26px!important;line-height:32px!important;padding:0 2px!important;}
			}
		</style>';
		// Apple Mail data-detector links: own block, because Gmail drops any block with selectors it does not support.
		$html .= '<style>a[x-apple-data-detectors]{color:inherit!important;text-decoration:none!important;font-size:inherit!important;font-family:inherit!important;font-weight:inherit!important;line-height:inherit!important;}</style></head>';
		$html .= '<body style="margin:0;padding:0;background:' . self::BG . ';">';
		$html .= '<div class="preheader" style="display:none;max-height:0;overflow:hidden;mso-hide:all;font-size:1px;line-height:1px;color:' . self::BG . ';opacity:0;">' . $preheader . $pad . '</div>';
		// Token-collage background from links.theepicstorm.com/bryant, pre-darkened (60-80% black) because
		// email apps cannot layer an overlay. Outlook ignores background images and shows the solid color.
		$bg    = esc_url( self::asset( 'assets/img/email-bg.jpg' ) );
		$html .= '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="background-color:' . self::BG . ';"><tr><td align="center" background="' . $bg . '" bgcolor="' . self::BG . '" style="padding:24px 10px;background-color:' . self::BG . ';background-image:url(' . $bg . ');background-size:cover;background-position:center top;background-repeat:no-repeat;">';
		$html .= '<table role="presentation" class="container" width="600" cellpadding="0" cellspacing="0" border="0" style="width:600px;max-width:600px;border-radius:12px;overflow:hidden;background:' . self::PANEL . ';">';
		$html .= self::header( $o['eyebrow'] ?? '' );
		return $html;
	}

	/** Footer row and closing tags. */
	public static function close( $o = array() ) {
		return self::footer( $o ) . '</table></td></tr></table></body></html>';
	}

	public static function header( $eyebrow = '' ) {
		$home  = esc_url( home_url( '/' ) );
		$light = esc_url( self::asset( 'assets/img/logo-email-light.png' ) );
		$dark  = esc_url( self::asset( 'assets/img/logo-email.png' ) );
		$black = esc_url( self::asset( 'assets/img/black-1px.png' ) );
		$img   = 'display:block;width:230px;max-width:100%;height:auto;border:0;';
		// The black background image keeps the bar black when Gmail's apps recolor the email,
		// so the white-text logo stays readable. Light-mode CSS removes it and swaps the logo.
		$out  = '<tr><td align="center" class="tes-head" background="' . $black . '" bgcolor="' . self::HEAD_BG . '" style="background-color:' . self::HEAD_BG . ';background-image:url(' . $black . ');padding:26px 24px 22px;border-bottom:4px solid ' . self::RED . ';">';
		$out .= '<a href="' . $home . '" style="text-decoration:none;"><img class="logo-dm" src="' . $dark . '" width="230" alt="The EPIC Storm" style="' . $img . '"></a>';
		$out .= '<!--[if !mso]><!--><div class="logo-lm -emogrifier-keep" style="display:none;max-height:0;overflow:hidden;"><a href="' . $home . '" style="text-decoration:none;"><img src="' . $light . '" width="230" alt="The EPIC Storm" style="' . $img . '"></a></div><!--<![endif]-->';
		if ( $eyebrow ) {
			// "Coming up on the channel · November 16": each part stays on one line. On phones the
			// dot hides (.eb-dot) and the date always starts its own line (.eb-part).
			$parts = array_map( 'trim', explode( '·', (string) $eyebrow ) );
			$nw    = array();
			foreach ( array_values( array_filter( $parts, 'strlen' ) ) as $i => $part ) {
				// On phones the dot hides and each later part (the date) drops to its own line.
				$nw[] = '<span' . ( $i > 0 ? ' class="eb-part"' : '' ) . ' style="white-space:nowrap;">' . self::e( $part ) . '</span>';
			}
			$out .= '<p style="margin:14px 0 0;font-family:' . self::F_LABEL . ';font-weight:700;font-size:16px;letter-spacing:3px;color:' . self::MUTED . ';text-transform:uppercase;">' . implode( '<span class="eb-dot">&nbsp;·</span> ', $nw ) . '</p>';
		}
		return $out . '</td></tr>';
	}

	/** Icon class from the site footer (ACF) -> PNG file in assets/img/social. */
	private static function icon_for( $code ) {
		$map = array(
			'fa-youtube'    => 'youtube',
			'fa-discord'    => 'discord',
			'fa-moxfield'   => 'moxfield',
			'fa-x-twitter'  => 'x',
			'fa-twitter'    => 'x',
			'fa-bluesky'    => 'bluesky',
			'fa-facebook'   => 'facebook',
			'fa-twitch'     => 'twitch',
			'fa-reddit'     => 'reddit',
			'fa-paypal'     => 'paypal',
			'fa-podcast'    => 'podcast',
			'fa-square-rss' => 'rss',
			'fa-rss'        => 'rss',
		);
		foreach ( $map as $class => $file ) {
			if ( preg_match( '/\b' . preg_quote( $class, '/' ) . '(?:-f|-alien)?\b/', $code ) ) {
				return $file;
			}
		}
		return '';
	}

	/** Social links from the site footer, so the email always matches the website. */
	public static function socials() {
		$rows = function_exists( 'get_field' ) ? get_field( 'footer_social_icons', 5546 ) : null;
		if ( ! is_array( $rows ) || ! $rows ) {
			$rows = array(
				array( 'footer_social_icon_name' => 'YouTube', 'footer_social_icon_link' => 'https://www.youtube.com/c/theepicstorm', 'footer_social_icon_code' => 'fa-youtube' ),
				array( 'footer_social_icon_name' => 'Discord', 'footer_social_icon_link' => 'https://discord.com/invite/ARxKtQX', 'footer_social_icon_code' => 'fa-discord' ),
			);
		}
		$out = '';
		foreach ( $rows as $r ) {
			$icon = self::icon_for( (string) ( $r['footer_social_icon_code'] ?? '' ) );
			if ( ! $icon || empty( $r['footer_social_icon_link'] ) ) {
				continue;
			}
			$name = (string) ( $r['footer_social_icon_name'] ?? $icon );
			$out .= '<a href="' . esc_url( $r['footer_social_icon_link'] ) . '" style="display:inline-block;margin:0 4px 8px;text-decoration:none;"><img src="' . esc_url( self::asset( 'assets/img/social/' . $icon . '.png' ) ) . '" width="36" height="36" alt="' . esc_attr( $name ) . '" style="display:block;width:36px;height:36px;border:0;"></a>';
		}
		return $out;
	}

	/** A grey, underlined link (matches the footer text), so Gmail and Apple Mail do not add their own blue links. */
	private static function grey_link( $url, $text ) {
		return '<a href="' . esc_url( $url ) . '" style="color:' . self::FOOT_TXT . ';text-decoration:underline;">' . self::e( $text ) . '</a>';
	}

	public static function footer( $o = array() ) {
		$reason = $o['reason'] ?? 'You are getting this email because you joined The EPIC Storm newsletter at theepicstorm.com.';
		$small  = 'font-family:' . self::F_BODY . ';font-size:12px;line-height:19px;color:' . self::FOOT_TXT . ';';
		$link   = 'color:' . self::FOOT_LINK . ';text-decoration:underline;';

		$out  = '<tr><td align="center" class="px" style="background:' . self::FOOT_BG . ';padding:30px 32px 34px;border-top:4px solid ' . self::RED . ';">';
		$out .= '<p style="margin:0 0 14px;font-family:' . self::F_LABEL . ';font-weight:700;font-size:18px;letter-spacing:3px;color:' . self::HEAD . ';">KEEP STORMING!</p>';
		$out .= '<div>' . self::socials() . '</div>';
		if ( ! empty( $o['transactional'] ) ) {
			$reason = $o['reason'] ?? 'You are getting this email about your order at The EPIC Storm. Questions? Reply to this email.';
		}
		$out .= '<p style="margin:18px 0 8px;' . $small . '">' . str_replace( 'theepicstorm.com', self::grey_link( home_url( '/' ), 'theepicstorm.com' ), self::e( $reason ) ) . '</p>';
		if ( empty( $o['transactional'] ) ) {
			$out .= '<p style="margin:0 0 8px;' . $small . '"><a href="{{prefs_url}}" style="' . $link . '">Email preferences</a> &nbsp;·&nbsp; <a href="{{unsub_url}}" style="' . $link . '">Unsubscribe</a></p>';
		}
		$out .= '<p style="margin:0 0 8px;' . $small . '">' . self::grey_link( 'https://www.google.com/maps/search/?api=1&query=' . rawurlencode( Settings::postal_address( true ) ), Settings::postal_address() ) . '</p>';
		$out .= '<p style="margin:0;' . $small . 'color:#6f6f6f;">&copy; ' . gmdate( 'Y' ) . ' The EPIC Storm. Magic: The Gathering is a trademark of Wizards of the Coast LLC. The EPIC Storm is not affiliated with or sponsored by Wizards of the Coast.</p>';
		return $out . '</td></tr>';
	}

	/* ------------------------------------------------------------------
	 * Sections
	 * ------------------------------------------------------------------ */

	public static function video_meta( $v ) {
		$bits = array_filter(
			array(
				$v['format'] ?? '',
				! empty( $v['views'] ) ? YouTube::format_views( (int) $v['views'] ) . ' views' : '',
				$v['duration'] ?? '',
			)
		);
		return '<p style="margin:0 0 10px;font-family:' . self::F_LABEL . ';font-weight:700;font-size:16px;letter-spacing:1.5px;color:' . self::MUTED . ';">' . self::e( implode( '  ·  ', $bits ) ) . '</p>';
	}

	public static function rank_pill( $rank ) {
		$text = 1 === $rank ? '#1 MOST WATCHED' : '#' . $rank;
		// Dark-mode grey from the site ($quaternary_color_extra_dark_theme), so it does not look like a button.
		return '<table role="presentation" cellpadding="0" cellspacing="0" style="margin:0 0 10px;"><tr><td style="background:#333333;border-radius:4px;padding:3px 10px;font-family:' . self::F_LABEL . ';font-weight:700;font-size:16px;letter-spacing:2px;color:#ffffff;">' . self::e( $text ) . '</td></tr></table>';
	}

	public static function guide_button( $v ) {
		if ( empty( $v['guide_id'] ) ) {
			return '';
		}
		$card = Products::card( (int) $v['guide_id'] );
		return $card ? self::button( $card['url'], 'Sideboard Guide', 'blue' ) : '';
	}

	/** Grey label pill with any text (the day a video went live, for example). */
	public static function text_pill( $text ) {
		return '<table role="presentation" cellpadding="0" cellspacing="0" style="margin:0 0 10px;"><tr><td style="background:#333333;border-radius:4px;padding:3px 10px;font-family:' . self::F_LABEL . ';font-weight:700;font-size:16px;letter-spacing:2px;color:#ffffff;">' . self::e( $text ) . '</td></tr></table>';
	}

	/** "★★★★★ Guide rated 5.0 out of 5 from 2 reviews", from real WooCommerce ratings. Empty when the guide has no reviews. */
	public static function guide_rating( $v ) {
		$p = ! empty( $v['guide_id'] ) && function_exists( 'wc_get_product' ) ? wc_get_product( (int) $v['guide_id'] ) : null;
		if ( ! $p || $p->get_review_count() < 1 ) {
			return '';
		}
		$avg   = (float) $p->get_average_rating();
		$n     = (int) $p->get_review_count();
		$full  = (int) round( $avg );
		$stars = str_repeat( '★', $full ) . str_repeat( '☆', 5 - $full );
		$text  = sprintf( 'Guide rated %s out of 5 from %d %s', number_format( $avg, 1 ), $n, 1 === $n ? 'review' : 'reviews' );
		return '<p style="margin:12px 0 0;font-family:' . self::F_BODY . ';font-size:14px;color:' . self::MUTED . ';"><span style="color:' . self::GOLD . ';letter-spacing:2px;" aria-hidden="true">' . $stars . '</span> ' . self::e( $text ) . '</p>';
	}

	/** #1 video: full width. $pill replaces the "#1 MOST WATCHED" label (the weekly recap uses the day). */
	public static function video_hero( $v, $pill = '' ) {
		$out  = self::img( $v['thumb'], 'Watch: ' . $v['title'], 536, $v['url'] );
		$out .= '<div style="height:18px;line-height:18px;font-size:0;">&nbsp;</div>';
		$out .= $pill ? self::text_pill( $pill ) : self::rank_pill( 1 );
		$out .= self::h2( $v['title'], 24 );
		$out .= self::video_meta( $v );
		if ( ! empty( $v['blurb'] ) ) {
			$out .= self::p( YouTube::strip_headers( $v['blurb'] ) );
		}
		$out .= self::button( $v['url'], 'Watch Now', 'red', false, false, true ) . self::guide_button( $v );
		if ( $pill ) {
			$out .= self::guide_rating( $v );
		}
		return self::row( $out );
	}

	/** #2 and #3 side by side (stacked on phones). */
	public static function video_pair( $videos, $start_rank = 2 ) {
		$cells = '';
		foreach ( array_values( $videos ) as $i => $v ) {
			$pad    = 0 === $i ? 'padding:0 12px 0 0;' : 'padding:0 0 0 12px;';
			$inner  = self::img( $v['thumb'], 'Watch: ' . $v['title'], 256, $v['url'] );
			$inner .= '<div style="height:14px;line-height:14px;font-size:0;">&nbsp;</div>';
			$inner .= self::rank_pill( $start_rank + $i );
			$inner .= '<h2 style="margin:0 0 6px;font-family:' . self::F_HEAD . ';font-weight:900;font-size:17px;line-height:23px;color:' . self::HEAD . ';">' . self::e( $v['title'] ) . '</h2>';
			$inner .= self::video_meta( $v );
			if ( ! empty( $v['blurb'] ) ) {
				$inner .= self::p( YouTube::trim_sentences( YouTube::strip_headers( $v['blurb'] ), 150 ), true, 14 );
			}
			$inner .= self::button( $v['url'], 'Watch', 'red', false, false, true );
			$cells .= '<td class="col" width="50%" valign="top" style="' . $pad . '">' . $inner . '</td>';
		}
		if ( 1 === count( $videos ) ) {
			$cells .= '<td class="col" width="50%">&nbsp;</td>';
		}
		return self::row( '<table role="presentation" width="100%" cellpadding="0" cellspacing="0"><tr>' . $cells . '</tr></table>', null, '6px 32px 24px' );
	}

	/** Up to 3 product cards in a row. */
	public static function product_grid( $ids, $title = '', $text = '', $button = 'Get the Guide' ) {
		$cards = array_filter( array_map( static fn( $id ) => Products::card( $id, 340, true ), (array) $ids ) );
		if ( ! $cards ) {
			return '';
		}
		$cells = '';
		$n     = count( $cards );
		foreach ( array_values( $cards ) as $i => $c ) {
			$inner  = $c['image'] ? '<a href="' . esc_url( $c['url'] ) . '" style="text-decoration:none;"><img src="' . esc_url( $c['image'] ) . '" width="170" height="170" alt="' . esc_attr( $c['name'] ) . '" class="gimg" style="display:block;margin:0 auto;width:170px;height:170px;border:0;border-radius:8px;"></a>' : '';
			$inner .= '<p style="margin:12px 0 4px;font-family:' . self::F_HEAD . ';font-weight:900;font-size:14px;line-height:19px;color:' . self::HEAD . ';text-align:center;">' . self::e( $c['deck'] ) . '</p>';
			$inner .= '<p style="margin:0 0 12px;font-family:' . self::F_BODY . ';font-size:14px;color:' . self::MUTED . ';text-align:center;">' . self::e( $c['price'] ) . '</p>';
			$inner .= self::button( $c['url'], $button, 'blue', true, true );
			$pad    = 'padding:0 ' . ( $i < $n - 1 ? '8px' : '0' ) . ' 0 ' . ( $i > 0 ? '8px' : '0' ) . ';';
			// Fixed pixel widths (536px content / columns) so a long name cannot widen its column.
			$cw     = (int) floor( 536 / $n );
			$cells .= '<td class="col" width="' . $cw . '" valign="top" align="center" style="width:' . $cw . 'px;' . $pad . 'text-align:center;">' . $inner . '</td>';
		}
		$head = '';
		if ( $title ) {
			$head .= self::label( 'Sideboard Guides' ) . self::h2( $title, 22 );
		}
		if ( $text ) {
			$head .= self::p( $text, true, 15 );
		}
		$head = $head ? '<div style="text-align:center;">' . $head . '</div>' : '';
		return self::row( $head . '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="table-layout:fixed;"><tr>' . $cells . '</tr></table>' );
	}

	/** Image left, text right (stacked on phones). */
	public static function product_feature( $id, $eyebrow = 'Shop the Storm', $button = 'Shop Now', $blurb = '' ) {
		$c = Products::card( (int) $id, 480 );
		if ( ! $c ) {
			return '';
		}
		if ( ! $blurb && (int) $id === (int) Settings::get( 'featured_product_id' ) ) {
			$blurb = (string) Settings::get( 'featured_product_text' );
		}
		$blurb = $blurb ? $blurb : $c['desc'];
		$text  = self::label( $eyebrow ) . self::h2( $c['name'], 22 );
		$text .= $blurb ? self::p( $blurb, true, 15 ) : '';
		$text .= '<p style="margin:0 0 14px;font-family:' . self::F_HEAD . ';font-weight:900;font-size:20px;color:' . self::GREEN . ';">' . self::e( $c['price'] ) . '</p>';
		$text .= self::button( $c['url'], $button, 'blue' );
		$table = '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="background:' . self::CARD . ';border-radius:10px;"><tr>'
			. '<td class="col card1" width="45%" valign="middle" style="padding:18px 9px 18px 18px;">' . self::img( $c['image'], $c['name'], 230, $c['url'] ) . '</td>'
			. '<td class="col card2" width="55%" valign="middle" style="padding:18px 18px 18px 9px;">' . $text . '</td>'
			. '</tr></table>';
		return self::row( $table );
	}

	public static function quote( $review_id ) {
		$r = $review_id ? Reviews::quote( (int) $review_id ) : null;
		if ( ! $r ) {
			return '';
		}
		$stars = str_repeat( '★', $r['rating'] ) . str_repeat( '☆', 5 - $r['rating'] );
		$out   = '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="background:' . self::CARD . ';border-left:4px solid ' . self::GOLD . ';border-radius:6px;"><tr><td style="padding:22px 24px;">';
		$out  .= self::label( 'What players are saying', self::GOLD );
		$out  .= '<p style="margin:0 0 10px;font-size:22px;letter-spacing:3px;color:' . self::GOLD . ';" aria-label="' . (int) $r['rating'] . ' out of 5 stars">' . $stars . '</p>';
		$out  .= '<p style="margin:0 0 12px;font-family:Georgia,serif;font-style:italic;font-size:17px;line-height:27px;color:' . self::TEXT . ';">“' . self::e( $r['text'] ) . '”</p>';
		$prod_url = $r['product_url'] ?? $r['url'];
		$out     .= '<p style="margin:0;font-family:' . self::F_BODY . ';font-size:14px;color:' . self::MUTED . ';">— ' . self::e( $r['author'] ) . ', on <a href="' . esc_url( $prod_url ) . '" style="color:' . self::MUTED . ';text-decoration:underline;">' . self::e( $r['product'] ) . '</a>'
			. ' · <a href="' . esc_url( $r['url'] ) . '" style="color:' . self::MUTED . ';text-decoration:underline;">See more reviews</a></p>';
		$out  .= '</td></tr></table>';
		return self::row( $out );
	}

	/* ------------------------------------------------------------------
	 * Emails
	 * ------------------------------------------------------------------ */

	/** Monthly newsletter. */
	public static function newsletter( $d, $c = null ) {
		$videos = array_values( $d['videos'] ?? array() );
		$rows   = '';

		$intro  = self::h1( $d['headline'] ?? '' );
		$intro .= ! empty( $d['subheadline'] ) ? '<p style="margin:0 0 18px;font-family:' . self::F_LABEL . ';font-weight:700;font-size:22px;letter-spacing:1.5px;color:' . self::HEAD . ';">' . self::e( $d['subheadline'] ) . '</p>' : '';
		$intro .= ! empty( $d['intro'] ) ? self::p( $d['intro'] ) : '';
		$rows  .= self::row( $intro, null, '32px 32px 8px' );

		if ( $videos ) {
			$rows .= self::video_hero( $videos[0] );
		}
		for ( $offset = 1; $offset < count( $videos ); $offset += 2 ) {
			$rows .= self::video_pair( array_slice( $videos, $offset, 2 ), $offset + 1 );
		}
		$rows .= self::row( '<p style="margin:0;text-align:center;">' . self::button( 'https://www.youtube.com/c/theepicstorm/videos', 'See Every Video on YouTube', 'outline', true ) . '</p>', null, '0 32px 28px' );

		$rows .= self::divider();
		$rows .= self::product_grid( $d['guides'] ?? array(), $d['guides_title'] ?? '', $d['guides_text'] ?? '' );
		$rows .= self::quote( $d['review_id'] ?? 0 );
		if ( ! empty( $d['product_id'] ) ) {
			$rows .= self::product_feature( $d['product_id'], $d['product_eyebrow'] ?? 'Shop the Storm', 'Shop Now', $d['product_text'] ?? '' );
		}
		$rows .= self::row( '', null, '8px 32px' );

		return self::layout(
			$rows,
			array(
				'title'     => $c->subject ?? 'The EPIC Storm',
				'preheader' => $c->preheader ?? '',
				'eyebrow'   => $d['eyebrow'] ?? '',
			)
		);
	}

	/**
	 * Weekly video recap: every long-form video from the week, full width and
	 * in upload order, each with its day, Watch button, and sideboard guide.
	 * Then the review quote and the featured product (the token pack).
	 */
	public static function weekly( $d, $c = null ) {
		$rows   = '';
		$intro  = self::h1( $d['headline'] ?? '' );
		$intro .= ! empty( $d['subheadline'] ) ? '<p style="margin:0 0 18px;font-family:' . self::F_LABEL . ';font-weight:700;font-size:22px;letter-spacing:1.5px;color:' . self::HEAD . ';">' . self::e( $d['subheadline'] ) . '</p>' : '';
		$intro .= ! empty( $d['intro'] ) ? self::p( $d['intro'] ) : '';
		$rows  .= self::row( $intro, null, '32px 32px 8px' );

		$min_views = (int) Settings::get( 'weekly_min_views' );
		foreach ( array_values( $d['videos'] ?? array() ) as $i => $v ) {
			if ( $i > 0 ) {
				$rows .= self::divider();
			}
			// A brand-new video with a low count looks bad, so show no count under the minimum.
			if ( (int) ( $v['views'] ?? 0 ) < $min_views ) {
				$v['views'] = 0;
			}
			$at    = ! empty( $v['published'] ) ? strtotime( $v['published'] ) : 0;
			$rows .= self::video_hero( $v, $at ? strtoupper( wp_date( 'l', $at ) ) : 'NEW VIDEO' );
		}
		$rows .= self::row( '<p style="margin:0;text-align:center;">' . self::button( 'https://www.youtube.com/c/theepicstorm/videos', 'See Every Video on YouTube', 'outline', true ) . '</p>', null, '0 32px 28px' );

		$rows .= self::divider();
		$rows .= self::product_grid( $d['guides'] ?? array(), $d['guides_title'] ?? '', $d['guides_text'] ?? '' );
		$rows .= self::quote( $d['review_id'] ?? 0 );
		if ( ! empty( $d['product_id'] ) ) {
			$rows .= self::product_feature( $d['product_id'], $d['product_eyebrow'] ?? 'Shop the Storm', 'Shop Now', $d['product_text'] ?? '' );
		}
		$rows .= self::row( '', null, '8px 32px' );

		return self::layout(
			$rows,
			array(
				'title'     => $c->subject ?? 'The EPIC Storm',
				'preheader' => $c->preheader ?? '',
				'eyebrow'   => $d['eyebrow'] ?? '',
			)
		);
	}

	/** One-off announcement (for example, a new sideboard guide). */
	public static function announcement( $d, $c = null ) {
		$rows  = '';
		$inner = self::h1( $d['headline'] ?? '' );
		$inner .= ! empty( $d['intro'] ) ? self::p( $d['intro'] ) : '';
		$rows .= self::row( $inner, null, '32px 32px 8px' );

		$card = ! empty( $d['product_id'] ) ? Products::card( (int) $d['product_id'], 1072 ) : null;
		if ( $card ) {
			$p  = $card['image'] ? self::img( $card['image'], $card['name'], 536, $card['url'] ) : '';
			$p .= '<div style="height:18px;line-height:18px;font-size:0;">&nbsp;</div>';
			$p .= self::h2( $card['name'], 22 );
			$p .= ! empty( $d['body'] ) ? self::p( $d['body'] ) : ( $card['desc'] ? self::p( $card['desc'] ) : '' );
			$p .= self::button( $card['url'], $d['button'] ?? 'Get It Now', 'blue' );
			$rows .= self::row( $p );
		} elseif ( ! empty( $d['body'] ) ) {
			$rows .= self::row( self::p( $d['body'] ) );
		}
		if ( ! empty( $d['guides'] ) ) {
			$rows .= self::divider() . self::product_grid( $d['guides'], 'More Sideboard Guides' );
		}
		$rows .= self::quote( $d['review_id'] ?? 0 );

		return self::layout(
			$rows,
			array(
				'title'     => $c->subject ?? '',
				'preheader' => $c->preheader ?? '',
				'eyebrow'   => $d['eyebrow'] ?? '',
			)
		);
	}

	/** Promotional sale campaign (Black Friday, Cyber Monday, Holiday Sale). */
	public static function sale( $d, $c = null ) {
		$rows  = '';
		$inner = self::h1( $d['headline'] ?? '25% OFF ALL TES MERCH' );
		if ( ! empty( $d['subheadline'] ) ) {
			$inner .= '<p style="margin:0 0 18px;font-family:' . self::F_LABEL . ';font-weight:700;font-size:22px;letter-spacing:1.5px;color:' . self::HEAD . ';">' . self::e( $d['subheadline'] ) . '</p>';
		}
		if ( ! empty( $d['intro'] ) ) {
			$inner .= self::p( $d['intro'] );
		}
		$rows .= self::row( $inner, null, '32px 32px 8px' );

		$code       = trim( (string) ( $d['coupon_code'] ?? Settings::get( 'sale_coupon_code' ) ) );
		$code_label = trim( (string) ( $d['coupon_label'] ?? 'Use code at checkout · Valid Black Friday – Dec 31' ) );
		$code_note  = trim( (string) ( $d['coupon_note'] ?? 'Save 25% on all TES Merch: the Mini-Token Combo Pack, Goldsabertooth tokens, shirts, stickers, and more. Valid through December 31 at midnight EST.' ) );
		$btn_label  = trim( (string) ( $d['button'] ?? 'Shop TES Merch — 25% Off' ) );
		$btn_url    = ! empty( $d['button_url'] ) ? $d['button_url'] : Coupons::shop_url();

		if ( $code ) {
			$box   = '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="border:2px dashed ' . self::RED . ';border-radius:10px;background:' . self::CARD . ';"><tr><td align="center" style="padding:26px 20px;">';
			$box  .= self::label( $code_label );
			$box  .= '<p style="margin:8px 0 12px;font-family:' . self::F_HEAD . ';font-weight:900;font-size:36px;letter-spacing:3px;color:' . self::HEAD . ';">' . self::e( $code ) . '</p>';
			$box  .= $code_note ? self::p( $code_note, true, 14 ) : '';
			$box  .= self::button( $btn_url, $btn_label, 'red', true );
			$box  .= '</td></tr></table>';
			$rows .= self::row( $box, null, '8px 32px 24px' );
		}

		if ( ! empty( $d['body'] ) ) {
			$rows .= self::row( self::p( $d['body'] ), null, '0 32px 20px' );
		}
		if ( ! empty( $d['product_id'] ) ) {
			$rows .= self::product_feature( (int) $d['product_id'], $d['product_eyebrow'] ?? 'HOLIDAY FAVORITE', 'Grab the Token Pack', $d['product_text'] ?? '' );
		}
		if ( ! empty( $d['guides'] ) ) {
			$rows .= self::divider() . self::product_grid( $d['guides'], $d['guides_title'] ?? 'Best-Selling Sideboard Guides', $d['guides_text'] ?? 'Level up your matchup plans for your next league or tournament.' );
		}
		$rows .= self::quote( $d['review_id'] ?? 0 );

		return self::layout(
			$rows,
			array(
				'title'     => $c->subject ?? 'The EPIC Storm Holiday Sale',
				'preheader' => $c->preheader ?? ( $code ? 'Use code ' . $code . ' for 25% off all TES Merch!' : '' ),
				'eyebrow'   => $d['eyebrow'] ?? 'BLACK FRIDAY & HOLIDAY SALE',
			)
		);
	}

	/* ------------------------------------------------------------------
	 * Sleeve Report (quarterly)
	 * ------------------------------------------------------------------ */

	private static function money( $n ) {
		return html_entity_decode( wp_strip_all_tags( wc_price( $n ) ), ENT_QUOTES, 'UTF-8' );
	}

	/**
	 * Bulk-savings chart: one bar per tier, sized by price per pack, so the
	 * bars get shorter as the price drops. Plain tables, so it works in every
	 * email app. Every value is also written out as text.
	 */
	public static function bulk_chart( $t, $title ) {
		if ( ! $t || count( $t['tiers'] ) < 2 ) {
			return '';
		}
		$max  = max( wp_list_pluck( $t['tiers'], 'per_pack' ) );
		$best = $t['max_save'];
		$rows = '';
		foreach ( $t['tiers'] as $tier ) {
			$is_best = $best > 0 && $tier['save'] === $best;
			$pct     = max( 6, (int) round( 100 * $tier['per_pack'] / $max ) );
			$color   = $is_best ? self::RED : self::BLUE;
			$unit    = self::money( $tier['per_pack'] ) . ' / pack' . ( $tier['per_sleeve'] ? ' · ' . number_format( $tier['per_sleeve'] * 100, 1 ) . '¢ per sleeve' : '' );
			$pill    = $tier['save'] > 0
				? '<span style="display:inline-block;margin-left:6px;padding:2px 7px;border-radius:4px;background:' . ( $is_best ? self::RED : '#333333' ) . ';font-family:' . self::F_LABEL . ';font-weight:700;font-size:13px;letter-spacing:1px;color:#ffffff;white-space:nowrap;">' . ( $is_best ? 'BEST VALUE · ' : '' ) . 'SAVE ' . (int) $tier['save'] . '%</span>'
				: '';
			$rows .= '<tr><td style="padding:12px 16px 5px;font-family:' . self::F_BODY . ';">'
				. '<a href="' . esc_url( $tier['url'] ) . '" style="font-size:15px;font-weight:700;color:' . self::HEAD . ';text-decoration:none;">' . self::e( $tier['label'] ) . '</a>'
				. '<span style="font-size:14px;color:' . self::MUTED . ';"> &nbsp;' . self::e( self::money( $tier['price'] ) ) . '</span>' . $pill
				. '</td></tr>';
			$rows .= '<tr><td style="padding:0 16px 4px;">'
				. '<table role="presentation" width="' . $pct . '%" cellpadding="0" cellspacing="0" style="width:' . $pct . '%;"><tr><td style="height:14px;background:' . $color . ';border-radius:4px;font-size:0;line-height:0;">&nbsp;</td></tr></table>'
				. '</td></tr>';
			$rows .= '<tr><td style="padding:0 16px 10px;font-family:' . self::F_BODY . ';font-size:13px;color:' . self::MUTED . ';">' . self::e( $unit ) . '</td></tr>';
		}
		$out  = self::label( 'Buy in bulk, save up to ' . (int) $t['max_save'] . '%' );
		$out .= self::h2( $title, 20 );
		$out .= '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="background:' . self::CARD . ';border-radius:10px;">' . $rows . '</table>';
		$out .= '<p style="margin:8px 0 0;font-family:' . self::F_BODY . ';font-size:12px;color:' . self::MUTED . ';">Bars show the price per pack. A shorter bar means you pay less per pack. Tap any option to shop it.</p>';
		return self::row( $out, null, '20px 32px 12px' );
	}

	/** Two product cards side by side (stacked on phones). */
	private static function sleeve_pair( $outer, $inner, $d ) {
		$cards = array(
			array( $outer, $d['outer_role'] ?? '', 'Shop Hyper Phoenix' ),
			array( $inner, $d['inner_role'] ?? '', 'Shop Hard Perfects' ),
		);
		$cells = '';
		foreach ( $cards as $i => $card ) {
			list( $t, $role, $btn ) = $card;
			if ( ! $t ) {
				continue;
			}
			$from   = min( wp_list_pluck( $t['tiers'], 'per_pack' ) );
			$inner  = $t['image'] ? '<a href="' . esc_url( $t['url'] ) . '" style="text-decoration:none;"><img src="' . esc_url( $t['image'] ) . '" width="230" alt="' . esc_attr( $t['name'] ) . '" class="fluid" style="display:block;margin:0 auto;width:100%;max-width:230px;height:auto;border:0;border-radius:8px;"></a>' : '';
			$inner .= '<p style="margin:14px 0 4px;font-family:' . self::F_HEAD . ';font-weight:900;font-size:17px;line-height:22px;color:' . self::HEAD . ';text-align:center;">' . self::e( $t['name'] ) . '</p>';
			if ( $role ) {
				$inner .= '<p style="margin:0 0 8px;font-family:' . self::F_BODY . ';font-size:14px;line-height:21px;color:' . self::MUTED . ';text-align:center;">' . self::e( $role ) . '</p>';
			}
			$inner .= '<p style="margin:0 0 12px;font-family:' . self::F_BODY . ';font-size:14px;color:' . self::HEAD . ';text-align:center;">From <strong>' . self::e( self::money( $from ) ) . '</strong> a pack in bulk</p>';
			$inner .= self::button( $t['url'], $btn, 'blue', true, true );
			$pad    = 0 === $i ? 'padding:0 10px 0 0;' : 'padding:0 0 0 10px;';
			$cells .= '<td class="col" width="268" valign="top" style="width:268px;' . $pad . '">' . $inner . '</td>';
		}
		return self::row( '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="table-layout:fixed;"><tr>' . $cells . '</tr></table>', null, '8px 32px 20px' );
	}

	/** Bryant's endorsement with a checklist. */
	private static function sleeve_story( $d ) {
		$items = array_filter( array_map( 'trim', explode( "\n", (string) ( $d['story_points'] ?? '' ) ) ) );
		$out   = '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="background:' . self::CARD . ';border-left:4px solid ' . self::RED . ';border-radius:6px;"><tr><td style="padding:22px 24px;">';
		$out  .= self::label( $d['story_label'] ?? 'Why I swear by them' );
		$out  .= '<p style="margin:0 0 14px;font-family:Georgia,serif;font-style:italic;font-size:18px;line-height:28px;color:' . self::TEXT . ';">“' . self::e( $d['story'] ?? '' ) . '”</p>';
		if ( $items ) {
			$out .= '<table role="presentation" cellpadding="0" cellspacing="0">';
			foreach ( $items as $item ) {
				$out .= '<tr><td valign="top" style="padding:0 10px 8px 0;font-family:' . self::F_BODY . ';font-size:16px;font-weight:700;color:' . self::RED . ';">✓</td><td style="padding:0 0 8px;font-family:' . self::F_BODY . ';font-size:15px;line-height:22px;color:' . self::TEXT . ';">' . self::e( $item ) . '</td></tr>';
			}
			$out .= '</table>';
		}
		$out .= '<p style="margin:6px 0 0;font-family:' . self::F_BODY . ';font-size:14px;color:' . self::MUTED . ';">— Bryant Cook, The EPIC Storm</p>';
		$out .= '</td></tr></table>';
		return self::row( $out, null, '8px 32px 20px' );
	}

	/** "One deck, double-sleeved" tip, with pack counts worked out from the pack sizes. */
	private static function sleeve_tip( $outer, $inner ) {
		if ( ! $outer || ! $inner || ! $outer['pack_size'] || ! $inner['pack_size'] ) {
			return '';
		}
		$cards = 75;
		$in_n  = (int) ceil( $cards / $inner['pack_size'] );
		$out_n = (int) ceil( $cards / $outer['pack_size'] );
		$text  = sprintf(
			'A 75-card deck (60 cards plus a 15-card sideboard) takes %d %s of Hard Perfects (%d sleeves each) for the inside and %d %s of Hyper Phoenix (%d sleeves each) for the outside.',
			$in_n,
			1 === $in_n ? 'pack' : 'packs',
			$inner['pack_size'],
			$out_n,
			1 === $out_n ? 'pack' : 'packs',
			$outer['pack_size']
		);
		$box  = '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="border:2px dashed ' . self::BLUE . ';border-radius:10px;"><tr><td style="padding:18px 20px;">';
		$box .= self::label( 'One deck, double-sleeved', '#3d86c2' );
		$box .= self::p( $text, false, 15 );
		$box .= '<p style="margin:0;font-family:' . self::F_BODY . ';font-size:14px;color:' . self::MUTED . ';">Sleeving more than one deck? The bulk options below bring the price per pack down.</p>';
		$box .= '</td></tr></table>';
		return self::row( $box, null, '0 32px 16px' );
	}

	/** Quarterly Sleeve Report: Hyper Phoenix (outer) + KMC Hard Perfect Fit (inner). */
	public static function sleeves( $d, $c = null ) {
		foreach ( $d as $k => $v ) {
			if ( is_string( $v ) ) {
				$d[ $k ] = Campaigns::fill( $c, $v );
			}
		}
		$outer = Products::tiers( (int) ( $d['outer_id'] ?? Settings::get( 'sleeves_outer_id' ) ) );
		$inner = Products::tiers( (int) ( $d['inner_id'] ?? Settings::get( 'sleeves_inner_id' ) ) );

		$rows  = '';
		$top   = self::h1( $d['headline'] ?? 'The Sleeve Report' );
		$top  .= ! empty( $d['subheadline'] ) ? '<p style="margin:0 0 18px;font-family:' . self::F_LABEL . ';font-weight:700;font-size:22px;letter-spacing:1.5px;color:' . self::HEAD . ';">' . self::e( $d['subheadline'] ) . '</p>' : '';
		$top  .= ! empty( $d['intro'] ) ? self::p( $d['intro'] ) : '';
		$rows .= self::row( $top, null, '32px 32px 8px' );
		$rows .= self::sleeve_pair( $outer, $inner, $d );
		$rows .= self::sleeve_story( $d );
		$rows .= self::sleeve_tip( $outer, $inner );
		$rows .= self::divider();
		$rows .= self::bulk_chart( $outer, ( $outer['name'] ?? 'Hyper Phoenix' ) . ' (100 per pack)' );
		$rows .= self::bulk_chart( $inner, ( $inner['name'] ?? 'Hard Perfect Fit' ) . ' (50 per pack)' );
		if ( ! empty( $d['closing'] ) ) {
			$end   = self::p( $d['closing'] );
			$end  .= ( $outer ? self::button( $outer['url'], 'Shop Hyper Phoenix', 'blue' ) : '' ) . ( $inner ? self::button( $inner['url'], 'Shop Hard Perfects', 'blue' ) : '' );
			$rows .= self::row( $end, null, '16px 32px 20px' );
		}
		$rows .= self::quote( $d['review_id'] ?? 0 );

		return self::layout(
			$rows,
			array(
				'title'     => $c ? Campaigns::fill( $c, $c->subject ) : 'The Sleeve Report',
				'preheader' => $c ? Campaigns::fill( $c, $c->preheader ) : '',
				'eyebrow'   => $d['eyebrow'] ?? 'THE SLEEVE REPORT',
			)
		);
	}

	/* ------------------------------------------------------------------
	 * Coming Up on the Channel (Recording Queue, twice a month)
	 * ------------------------------------------------------------------ */

	private static function pill( $text, $bg = '#333333' ) {
		return '<span style="display:inline-block;margin:0 6px 4px 0;padding:2px 8px;border-radius:4px;background:' . $bg . ';font-family:' . self::F_LABEL . ';font-weight:700;font-size:13px;letter-spacing:1px;color:#ffffff;white-space:nowrap;">' . self::e( $text ) . '</span>';
	}

	/** One deck in the queue. */
	private static function queue_item( $r ) {
		$pills = $r['format'] ? self::pill( strtoupper( $r['format'] ) ) : '';
		if ( 'up_next' === $r['status'] ) {
			$pills .= self::pill( 'RECORDING NEXT', self::BLUE );
		} elseif ( 'recorded' === $r['status'] ) {
			$pills .= self::pill( 'RECORDED · COMING SOON', self::BLUE );
		}
		if ( $r['donation'] ) {
			$pills .= self::pill( 'DONATION DECK', self::RED );
		}
		$meta = array();
		if ( $r['credit'] ) {
			$meta[] = 'Deck by ' . $r['credit'];
		}
		if ( $r['donor'] ) {
			$meta[] = 'Donated by ' . $r['donor'];
		}
		$out  = '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="background:' . self::CARD . ';border-radius:10px;margin:0 0 12px;"><tr><td style="padding:16px 18px;">';
		$out .= '<p style="margin:0 0 6px;">' . $pills . '</p>';
		$out .= '<p style="margin:0 0 4px;font-family:' . self::F_HEAD . ';font-weight:900;font-size:19px;line-height:25px;color:' . self::HEAD . ';">' . self::e( $r['deck'] ) . '</p>';
		if ( $meta ) {
			$out .= '<p style="margin:0 0 10px;font-family:' . self::F_BODY . ';font-size:14px;font-style:italic;color:' . self::MUTED . ';">' . self::e( implode( ' · ', $meta ) ) . '</p>';
		}
		if ( $r['decklist'] ) {
			$out .= self::button( $r['decklist'], 'View Decklist', 'blue', false, true );
		}
		$out .= '</td></tr></table>';
		return $out;
	}

	/** Twice-a-month email built live from the Recording Queue. */
	public static function recording( $d, $c = null ) {
		$q     = Recording::public_data();
		$count = max( 1, (int) Settings::get( 'recording_count' ) );
		$rows  = '';

		$top  = self::h1( $d['headline'] ?? 'Coming Up on the Channel' );
		$top .= ! empty( $d['subheadline'] ) ? '<p style="margin:0 0 18px;font-family:' . self::F_LABEL . ';font-weight:700;font-size:22px;letter-spacing:1.5px;color:' . self::HEAD . ';">' . self::e( $d['subheadline'] ) . '</p>' : '';
		$top .= ! empty( $d['intro'] ) ? self::p( $d['intro'] ) : '';
		$rows .= self::row( $top, null, '32px 32px 8px' );

		$list = '';
		foreach ( array_slice( $q['upcoming'], 0, $count ) as $r ) {
			$list .= self::queue_item( $r );
		}
		$more = count( $q['upcoming'] ) - $count + (int) $q['pending'];
		if ( $list ) {
			$head  = self::label( 'Up next' );
			$foot  = $more > 0 ? self::p( sprintf( 'Plus %d more %s in the queue.', $more, 1 === $more ? 'deck' : 'decks' ), true, 14 ) : '';
			$page  = (int) Settings::get( 'recording_page_id' );
			$foot .= $page ? '<p style="margin:0;">' . self::button( get_permalink( $page ), 'See the Full Queue', 'outline' ) . '</p>' : '';
			$rows .= self::row( $head . $list . $foot, null, '12px 32px 20px' );
		}

		// Videos that YouTube no longer had at the proof or send check stay out.
		$recent = Recording::shown_recent( $q['recent'], (array) ( $d['hidden_videos'] ?? array() ) );
		if ( $recent ) {
			$cells = '';
			foreach ( $recent as $i => $r ) {
				$vid    = Recording::video_id( $r['video'] );
				$thumb  = $vid ? Thumbs::make( $vid, 'https://i.ytimg.com/vi/' . $vid . '/hqdefault.jpg' ) : '';
				$inner  = $thumb ? self::img( $thumb, 'Watch: ' . $r['deck'], 256, $r['video'] ) : '';
				$inner .= '<p style="margin:12px 0 4px;font-family:' . self::F_HEAD . ';font-weight:900;font-size:16px;line-height:21px;color:' . self::HEAD . ';">' . self::e( trim( $r['format'] . ' ' . $r['deck'] ) ) . '</p>';
				$inner .= ( $r['donor'] || $r['credit'] ) ? self::p( $r['donor'] ? 'Donated by ' . $r['donor'] : 'Deck by ' . $r['credit'], true, 14 ) : '';
				$inner .= self::button( $r['video'], 'Watch', 'red', false, false, true );
				$cells .= '<td class="col" width="50%" valign="top" style="' . ( 0 === $i ? 'padding:0 12px 0 0;' : 'padding:0 0 0 12px;' ) . '">' . $inner . '</td>';
			}
			if ( 1 === count( $recent ) ) {
				$cells .= '<td class="col" width="50%">&nbsp;</td>';
			}
			$rows .= self::divider() . self::row( self::label( 'Just recorded' ) . self::h2( 'Fresh on the channel', 22 ) . '<table role="presentation" width="100%" cellpadding="0" cellspacing="0"><tr>' . $cells . '</tr></table>' );
		}

		if ( $q['donateUrl'] ) {
			$tiers = array();
			foreach ( $q['tiers'] as $t ) {
				// Bold tier name, then the price (free tiers show the name only).
				$tiers[] = '<strong style="color:' . self::HEAD . ';">' . self::e( $t['name'] ) . '</strong>: ' . ( $t['price'] > 0 ? self::e( self::money( $t['price'] ) ) : 'Free!' );
			}
			$box  = '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="border:2px dashed ' . self::BLUE . ';border-radius:10px;"><tr><td style="padding:22px 22px;">';
			$box .= self::label( $d['cta_label'] ?? 'Donation decks', self::HEAD ); // Not blue: the blue was hard to read on the dark card.
			$box .= '<h2 style="margin:0 0 10px;font-family:' . self::F_HEAD . ';font-weight:900;font-size:22px;line-height:28px;color:' . self::RED_TXT . ';text-transform:uppercase;">' . self::e( $d['cta_title'] ?? 'Want your deck on the channel?' ) . '</h2>';
			$box .= ! empty( $d['cta_text'] ) ? self::p( $d['cta_text'], false, 15 ) : '';
			if ( null !== $q['slotsLeft'] ) {
				$box .= self::p( sprintf( 'Only %d recording %s left this month.', $q['slotsLeft'], 1 === $q['slotsLeft'] ? 'slot' : 'slots' ), false, 15 );
			}
			if ( $tiers ) {
				$box .= '<p style="margin:0 0 14px;font-family:' . self::F_BODY . ';font-size:14px;line-height:22px;color:' . self::MUTED . ';">' . implode( '<br>', $tiers ) . '</p>';
			}
			$box .= self::button( $q['donateUrl'], $d['cta_button'] ?? 'Submit a Deck', 'blue' );
			$box .= '</td></tr></table>';
			$rows .= self::row( $box, null, '8px 32px 28px' );
		}

		return self::layout(
			$rows,
			array(
				'title'     => $c ? Campaigns::fill( $c, $c->subject ) : 'Coming Up on the Channel',
				'preheader' => $c ? Campaigns::fill( $c, $c->preheader ) : '', // Fill {QUEUE_COUNT} and {NEXT_DECK} here too.
				'eyebrow'   => $d['eyebrow'] ?? 'COMING UP ON THE CHANNEL',
			)
		);
	}

	/** Social icon file for a mention: the source, or the site of a Google Alerts result. */
	private static function mention_icon( $m ) {
		if ( 'goldfish' === $m['source'] ) {
			return 'rss';
		}
		if ( 'web' !== $m['source'] ) {
			return $m['source'];
		}
		$sites = array( 'x.com' => 'x', 'twitter.com' => 'x', 'reddit.com' => 'reddit', 'facebook.com' => 'facebook', 'bsky.app' => 'bluesky', 'twitch.tv' => 'twitch', 'moxfield.com' => 'moxfield' );
		foreach ( $sites as $host => $icon ) {
			if ( $m['author'] === $host || str_ends_with( $m['author'], '.' . $host ) ) {
				return $icon;
			}
		}
		return 'rss';
	}

	/** One mention: icon, who and when, matched terms, title, snippet, and a button to the post. */
	private static function mention_card( $m ) {
		$icon  = '<img src="' . esc_url( self::asset( 'assets/img/social/' . self::mention_icon( $m ) . '.png' ) ) . '" width="24" height="24" alt="" aria-hidden="true" style="display:block;width:24px;height:24px;border:0;">';
		$who   = '<table role="presentation" cellpadding="0" cellspacing="0" border="0" style="margin:0 0 8px;"><tr>'
			. '<td valign="middle" style="padding:0 10px 0 0;">' . $icon . '</td>'
			. '<td valign="middle" style="font-family:' . self::F_BODY . ';font-size:14px;line-height:19px;color:' . self::MUTED . ';"><strong style="color:' . self::HEAD . ';">' . self::e( $m['author'] ) . '</strong> · ' . self::e( wp_date( 'M j, g:i a', (int) $m['time'] ) ) . '</td>'
			. '</tr></table>';
		$pills = '';
		foreach ( $m['terms'] as $t ) {
			$pills .= self::pill( strtoupper( $t ) );
		}
		$text  = $who . ( $pills ? '<p style="margin:0 0 6px;">' . $pills . '</p>' : '' );
		$text .= $m['title'] ? '<p style="margin:0 0 6px;font-family:' . self::F_HEAD . ';font-weight:900;font-size:17px;line-height:23px;color:' . self::HEAD . ';">' . self::e( $m['title'] ) . '</p>' : '';
		$text .= $m['snippet'] ? self::p( $m['snippet'], false, 15 ) : '';
		$text  .= self::button( $m['url'], ( 'youtube' === $m['source'] ? 'Watch on ' : 'Open on ' ) . Mentions::site( $m ), 'youtube' === $m['source'] ? 'red' : 'blue', false, true, 'youtube' === $m['source'] );

		$out = '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="background:' . self::CARD . ';border-radius:10px;margin:0 0 12px;"><tr>';
		if ( 'youtube' === $m['source'] ) {
			// Thumbnail beside the text; on phones .col stacks them.
			$vid   = substr( $m['key'], 3 );
			$thumb = Thumbs::make( $vid, 'https://i.ytimg.com/vi/' . $vid . '/mqdefault.jpg' );
			$out  .= '<td class="col card1" width="180" valign="top" style="padding:16px 0 16px 18px;">' . self::img( $thumb, 'Video thumbnail: ' . $m['title'], 180, $m['url'] ) . '</td>';
			$out  .= '<td class="col card2" valign="top" style="padding:16px 18px;">' . $text . '</td>';
		} else {
			$out .= '<td style="padding:16px 18px;">' . $text . '</td>';
		}
		return $out . '</tr></table>';
	}

	/** Mention Alerts: Bryant's daily list of new public mentions (Mentions class). */
	public static function mentions( $items, $errors = array() ) {
		$by = array();
		foreach ( $items as $m ) {
			$by[ Mentions::section( $m ) ][] = $m;
		}
		$n       = count( $items );
		$summary = $n ? Mentions::site_summary( $items ) : '';
		$top     = self::h1( $n ? sprintf( '%d new %s', $n, 1 === $n ? 'mention' : 'mentions' ) : 'No new mentions' );
		$top    .= self::p( $n ? str_replace( ', ', ' · ', $summary ) . '. Each one shows only once.' : 'A source failed, so this run could not check everything.', true, 15 );
		$rows = self::row( $top, null, '32px 32px 8px' );

		foreach ( Mentions::SOURCES as $src => $label ) {
			if ( empty( $by[ $src ] ) ) {
				continue;
			}
			$list = '';
			foreach ( $by[ $src ] as $m ) {
				$list .= self::mention_card( $m );
			}
			$rows .= self::row( self::label( $label ) . $list, null, '12px 32px 12px' );
		}

		$rows .= self::failed_box( $errors, 'These sources were not checked today. The next run tries them again.' );

		return self::layout(
			$rows,
			array(
				'title'         => 'Mention Alerts',
				'preheader'     => $n ? $summary : 'A source failed.',
				'eyebrow'       => 'Mention Alerts · ' . wp_date( 'F j' ),
				'transactional' => true,
				'reason'        => 'You are getting this email because Mention Alerts is on in TES Mailer (WP Admin > TES Mailer > Campaigns). Only you get it.',
			)
		);
	}

	/** A gold dashed box that lists sources that failed. Empty when nothing failed. */
	private static function failed_box( $errors, $text ) {
		if ( ! $errors ) {
			return '';
		}
		$box  = '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="border:2px dashed ' . self::GOLD . ';border-radius:10px;"><tr><td style="padding:18px 20px;">';
		$box .= self::label( 'Sources that failed', self::GOLD );
		$box .= self::p( $text, true, 14 );
		foreach ( $errors as $e ) {
			$box .= self::p( $e, false, 14 );
		}
		return self::row( $box . '</td></tr></table>', null, '12px 32px 20px' );
	}

	/** Weekly Business Report: Bryant's weekly numbers with comparisons (Report class). */
	public static function report( $d ) {
		$day   = static fn( $ymd, $days, $f = 'M j' ) => gmdate( $f, strtotime( $ymd . ' ' . $days . ' days' ) );
		$week  = Report::range_label( $d['start'], $d['end'] );
		$top   = self::h1( 'Week of ' . $week );
		$top  .= self::p(
			sprintf(
				'Each number compares with the week before (%s) and the same week last year (%s, %s). ▲ and ▼ show the change.',
				Report::range_label( $day( $d['start'], -7, 'Y-m-d' ), $day( $d['end'], -7, 'Y-m-d' ) ),
				Report::range_label( $day( $d['start'], -364, 'Y-m-d' ), $day( $d['end'], -364, 'Y-m-d' ) ),
				$day( $d['end'], -364, 'Y' )
			),
			true,
			15
		);
		$mon  = $d['store']['month'] ?? $d['email']['month'] ?? $d['site']['month'] ?? null;
		$top .= $mon ? self::p( Report::month_sentence( $mon ), true, 15 ) : '';
		$rows = self::row( $top, null, '32px 32px 8px' );

		if ( ! empty( $d['store'] ) ) {
			$s     = $d['store'];
			$inner = self::label( 'Store' ) . self::stat_table( $s['rows'], $s['month'] ?? null );
			if ( $s['products'] ) {
				$list = array();
				foreach ( $s['products'] as $pr ) {
					$list[] = array( $pr['name'], $pr['url'], number_format( $pr['qty'] ), Report::format( $pr['rev'], 'money' ) );
				}
				$inner .= self::rank_table( 'Top products', array( 'Sold', 'Sales' ), $list );
			}
			$inner .= self::ytd_line( 'Sales', $s['ytd'], 'money0' );
			$rows  .= self::row( $inner, null, '16px 32px 8px' );
		}

		if ( ! empty( $d['youtube'] ) ) {
			$y     = $d['youtube'];
			$inner = self::label( 'YouTube' );
			if ( $y['to'] !== $d['end'] ) {
				$inner .= self::p( 'YouTube counts views about 3 days late, so this part covers ' . Report::range_label( $y['from'], $y['to'] ) . ', the latest 7 days it finished counting.', true, 14 );
			}
			$inner .= self::stat_table( $y['rows'], $y['month'] ?? null );
			if ( $y['videos'] ) {
				$list = array();
				foreach ( $y['videos'] as $v ) {
					$list[] = array( $v['title'], $v['url'], number_format( $v['views'] ), Report::format( $v['hours'], 'hours' ) );
				}
				$inner .= self::rank_table( 'Top videos', array( 'Views', 'Hours' ), $list );
			}
			if ( null !== $y['total'] ) {
				$inner .= self::p( 'Subscribers now: ' . number_format( $y['total'] ) . '.', false, 14 );
			}
			$inner .= $y['ytd'] ? self::ytd_line( 'Views', $y['ytd'], 'int' ) : '';
			$rows  .= self::row( $inner, null, '16px 32px 8px' );
		}

		if ( ! empty( $d['email'] ) ) {
			$e     = $d['email'];
			$inner = self::label( 'Email' ) . self::stat_table( $e['rows'], $e['month'] ?? null );
			if ( $e['campaigns'] ) {
				$list = array();
				foreach ( $e['campaigns'] as $c ) {
					$list[] = array( $c['subject'], '', Report::format( $c['open'], 'pct' ), Report::format( $c['click'], 'pct' ) );
				}
				$inner .= self::rank_table( 'Campaigns sent', array( 'Opened', 'Clicked' ), $list, false );
			}
			$inner .= self::p( number_format( $e['list'] ) . ' people get your campaigns now.', false, 14 );
			$rows  .= self::row( $inner, null, '16px 32px 8px' );
		}

		if ( ! empty( $d['site'] ) ) {
			$rows .= self::row( self::label( 'Reviews and mentions' ) . self::stat_table( $d['site']['rows'], $d['site']['month'] ?? null ), null, '16px 32px 8px' );
		}

		$rows .= self::failed_box( $d['errors'], 'These numbers are missing this week. The next report tries again.' );

		$sales = Report::find( $d, 'store', 'net' );
		return self::layout(
			$rows,
			array(
				'title'         => 'Weekly Business Report',
				'preheader'     => $sales ? 'Sales ' . Report::format( $sales['now'], 'money' ) . ', ' . Report::change( $sales['now'], $sales['prev'], 'money' )['text'] . ' from last week.' : 'Your weekly numbers.',
				'eyebrow'       => 'Weekly Report · ' . $week,
				'transactional' => true,
				'reason'        => 'You are getting this email because the Weekly Business Report is on in TES Mailer (WP Admin > TES Mailer > Campaigns). Only you get it.',
			)
		);
	}

	/**
	 * One metric table for a section. Each metric has a week line and, under it, a month line
	 * (Report::month_data): value, change from the period before, change from last year.
	 * The small text under each value names the period, so four columns still fit on a phone.
	 */
	private static function stat_table( $rows, $month = null ) {
		$th    = 'font-family:' . self::F_LABEL . ';font-weight:700;font-size:14px;letter-spacing:1.5px;line-height:18px;color:' . self::MUTED . ';text-transform:uppercase;padding:10px 12px;background:' . self::LINE . ';';
		$small = '<br><span style="font-weight:400;font-size:12px;line-height:16px;color:' . self::MUTED . ';">%s</span>';
		$mrows = array();
		foreach ( $month['rows'] ?? array() as $r ) {
			$mrows[ $r['key'] ] = $r;
		}
		$mname = $month ? ( $month['full'] ? 'all of ' . $month['name'] : 'month so far' ) : '';

		// Pair each week row with its month row. A row that only the month has (average stars) goes last.
		$pairs = array();
		foreach ( $rows as $r ) {
			$pairs[] = array( $r['label'], $r, $mrows[ $r['key'] ] ?? null );
			unset( $mrows[ $r['key'] ] );
		}
		foreach ( $mrows as $r ) {
			$pairs[] = array( $r['label'], null, $r );
		}

		$out = '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="background:' . self::CARD . ';border-radius:10px;margin:0 0 14px;border-collapse:separate;overflow:hidden;">'
			. '<tr><th scope="col" align="left" style="' . $th . 'border-radius:10px 0 0 0;">Metric</th><th scope="col" align="right" style="' . $th . '">Total</th><th scope="col" align="right" style="' . $th . '">Vs previous</th><th scope="col" align="right" style="' . $th . 'border-radius:0 10px 0 0;">Vs last year</th></tr>';
		foreach ( $pairs as $i => $pair ) {
			list( $label, $w, $m ) = $pair;
			$lines = array_values( array_filter( array( $w ? array( $w, 'this week' ) : null, $m ? array( $m, $mname ) : null ) ) );
			foreach ( $lines as $j => $ln ) {
				list( $r, $period ) = $ln;
				// A line between metrics, none between a metric's week and month lines.
				$line = ( $i && ! $j ) ? 'border-top:1px solid ' . self::LINE . ';' : '';
				$pad  = $j ? '2px 12px 10px' : ( count( $lines ) > 1 ? '10px 12px 4px' : '10px 12px' );
				$out .= '<tr>';
				if ( ! $j ) {
					$out .= '<th scope="row" rowspan="' . count( $lines ) . '" align="left" valign="top" style="' . $line . 'padding:10px 12px;font-family:' . self::F_BODY . ';font-weight:400;font-size:14px;line-height:19px;color:' . self::TEXT . ';">' . self::e( $label ) . '</th>';
				}
				$out .= '<td align="right" valign="top" style="' . $line . 'padding:' . $pad . ';font-family:' . self::F_BODY . ';font-weight:700;font-size:15px;line-height:19px;color:' . self::HEAD . ';white-space:nowrap;">' . self::e( Report::format( $r['now'], $r['fmt'] ) ) . sprintf( $small, self::e( $period ) ) . '</td>'
					. self::change_cell( $r, 'prev', $line, $pad )
					. self::change_cell( $r, 'year', $line, $pad )
					. '</tr>';
			}
		}
		return $out . '</table>';
	}

	/** Arrow and percent in green (better) or red (worse), with the old value under it. */
	private static function change_cell( $r, $which, $line, $pad = '10px 12px' ) {
		$c     = Report::change( $r['now'], $r[ $which ], $r['fmt'], $r['lower'] );
		$color = array(
			'good' => self::GREEN,
			'bad'  => self::RED_TXT,
			'flat' => self::MUTED,
		)[ $c['tone'] ];
		$was = $c['was'] ? '<br><span style="font-weight:400;font-size:12px;line-height:16px;color:' . self::MUTED . ';">' . self::e( $c['was'] ) . '</span>' : '';
		return '<td align="right" valign="top" style="' . $line . 'padding:' . str_replace( ' 12px', ' 8px', $pad ) . ';font-family:' . self::F_BODY . ';font-weight:700;font-size:14px;line-height:19px;color:' . $color . ';">' . self::e( $c['text'] ) . $was . '</td>';
	}

	/**
	 * A short ranked list: name (a red link when there is a URL) and two number columns.
	 *
	 * @param array $list Rows of array( name, url, col1, col2 ).
	 */
	private static function rank_table( $title, $cols, $list, $ranked = true ) {
		$th  = 'font-family:' . self::F_LABEL . ';font-weight:700;font-size:14px;letter-spacing:1.5px;line-height:18px;color:' . self::MUTED . ';text-transform:uppercase;padding:10px 12px;background:' . self::LINE . ';';
		$td  = 'padding:9px 12px;font-family:' . self::F_BODY . ';font-size:14px;line-height:19px;color:' . self::TEXT . ';';
		$out = '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="background:' . self::CARD . ';border-radius:10px;margin:0 0 14px;border-collapse:separate;overflow:hidden;">'
			. '<tr><th scope="col" align="left" style="' . $th . 'border-radius:10px 0 0 0;">' . self::e( $title ) . '</th><th scope="col" align="right" style="' . $th . '">' . self::e( $cols[0] ) . '</th><th scope="col" align="right" style="' . $th . 'border-radius:0 10px 0 0;">' . self::e( $cols[1] ) . '</th></tr>';
		foreach ( $list as $i => $it ) {
			$line = $i ? 'border-top:1px solid ' . self::LINE . ';' : '';
			$name = ( $ranked ? ( $i + 1 ) . '. ' : '' );
			$name = $it[1] ? self::e( $name ) . self::red_link( $it[1], $it[0] ) : self::e( $name . $it[0] );
			$out .= '<tr><td style="' . $line . $td . '">' . $name . '</td>'
				. '<td align="right" style="' . $line . $td . 'white-space:nowrap;">' . self::e( $it[2] ) . '</td>'
				. '<td align="right" style="' . $line . $td . 'white-space:nowrap;">' . self::e( $it[3] ) . '</td></tr>';
		}
		return $out . '</table>';
	}

	/** "Sales in 2026 so far: $X, ▲ 8% from the same dates in 2025." */
	private static function ytd_line( $what, $ytd, $fmt ) {
		list( $now, $old, $year ) = $ytd;
		$c = Report::change( $now, $old, $fmt );
		$change = 'Same' === $c['text'] ? 'the same as' : $c['text'] . ' from';
		return self::p( sprintf( '%s in %s so far: %s, %s the same dates in %d (%s).', $what, $year, Report::format( $now, $fmt ), $change, (int) $year - 1, Report::format( $old, $fmt ) ), false, 14 );
	}

	/**
	 * One-time invite to every subscriber: more emails are coming, here is every email type
	 * (the weekly recap marked NEW), choose yours or unsubscribe. Goes to everyone subscribed,
	 * because the campaign type "invite" belongs to no topic.
	 */
	/** The "Still Want These?" email of the 180-day rule. Not everyone on the list is a customer, so it does not mention an order. */
	public static function winback_auto() {
		$days = (int) Settings::get( 'winback_wait_days' );
		return self::winback(
			array(
				'intro' => "You joined The EPIC Storm email list, but we have not heard from you in a while. We want to check before we send you more.\n\nIf you still want our emails, click the button. That is all you need to do.",
				'body'  => 'If you do not click, no problem. After ' . ( 14 === $days ? 'two weeks' : $days . ' days' ) . ', we will stop sending you these, and you will still get emails about any orders.',
			),
			(object) array( 'preheader' => 'One click keeps you on the list.' )
		);
	}

	/** "Still Want These?": asks quiet customers to click once to stay on the list. */
	public static function winback( $d, $c = null ) {
		$intro  = self::h1( $d['headline'] ?? 'Still Want These?' );
		$intro .= self::p( 'Hey {{first_name}},' );
		foreach ( array_filter( array_map( 'trim', explode( "\n\n", (string) ( $d['intro'] ?? '' ) ) ) ) as $para ) {
			$intro .= self::p( $para );
		}
		$intro .= '<div style="padding:8px 0 0;">' . self::button( add_query_arg( 'tes_email', 'keep', home_url( '/' ) ), $d['button'] ?? 'Keep Me on the List', 'red', true ) . '</div>';
		$rows   = self::row( $intro, null, '32px 32px 24px' );
		$list   = self::label( 'What you get' );
		foreach ( array( 'newsletter', 'guides', 'deals' ) as $key ) {
			$t     = Subscribers::TOPICS[ $key ];
			$list .= '<div style="padding:14px 0;border-top:1px solid ' . self::LINE . ';"><p style="margin:0 0 4px;font-family:' . self::F_HEAD . ';font-weight:900;font-size:17px;line-height:23px;color:' . self::HEAD . ';">' . self::e( $t['label'] ) . '</p>';
			$list .= self::p( $t['desc'], true, 15 ) . '</div>';
		}
		$rows  .= self::row( '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="background:' . self::CARD . ';border-radius:10px;"><tr><td style="padding:22px 24px 8px;">' . $list . '</td></tr></table>', null, '0 32px 24px' );
		$outro  = ! empty( $d['body'] ) ? self::p( $d['body'], true, 15 ) : '';
		$outro .= '<p style="margin:0;font-family:' . self::F_BODY . ';font-size:15px;line-height:24px;color:' . self::MUTED . ';">Want only some of them? <a href="{{prefs_url}}" style="color:' . self::RED_TXT . ';text-decoration:underline;">Choose your emails</a>.</p>';
		$rows  .= self::row( $outro, null, '0 32px 32px' );
		return self::layout(
			$rows,
			array(
				'title'     => 'Still want our emails?',
				'preheader' => $c->preheader ?? '',
				'eyebrow'   => $d['eyebrow'] ?? '',
			)
		);
	}

	public static function invite( $d, $c = null ) {
		$tmp    = 'https://prefs.placeholder.invalid/';
		$intro  = self::h1( $d['headline'] ?? 'Choose Your Emails' );
		$intro .= self::p( 'Hey {{first_name}},' );
		foreach ( array_filter( array_map( 'trim', explode( "\n\n", (string) ( $d['intro'] ?? '' ) ) ) ) as $para ) {
			$intro .= self::p( $para );
		}
		// button() escapes its URL, which would strip the {{prefs_url}} placeholder, so swap it in after.
		$intro .= '<p style="margin:8px 0 0;">' . str_replace( esc_url( $tmp ), '{{prefs_url}}', self::button( $tmp, $d['button'] ?? 'Choose My Emails', 'red' ) ) . '</p>';
		$rows   = self::row( $intro, null, '32px 32px 24px' );

		$list = self::label( 'The emails you can get' );
		foreach ( Subscribers::TOPICS as $key => $t ) {
			if ( 'news' !== $t['group'] ) {
				continue;
			}
			$list .= '<div style="padding:14px 0;border-top:1px solid ' . self::LINE . ';">';
			$list .= ! empty( $t['optin'] ) ? self::text_pill( 'NEW' ) : '';
			$list .= '<p style="margin:0 0 4px;font-family:' . self::F_HEAD . ';font-weight:900;font-size:17px;line-height:23px;color:' . self::HEAD . ';">' . self::e( $t['label'] ) . '</p>';
			$list .= self::p( $t['desc'] . ( ! empty( $t['optin'] ) ? ' It is off until you turn it on.' : '' ), true, 15 );
			$list .= '</div>';
		}
		$rows .= self::row( '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="background:' . self::CARD . ';border-radius:10px;"><tr><td style="padding:22px 24px 8px;">' . $list . '</td></tr></table>', null, '0 32px 24px' );

		$outro  = ! empty( $d['body'] ) ? self::p( $d['body'], true, 15 ) : '';
		$outro .= '<p style="margin:0;font-family:' . self::F_BODY . ';font-size:15px;line-height:24px;color:' . self::MUTED . ';">Not for you anymore? <a href="{{unsub_url}}" style="color:' . self::RED_TXT . ';text-decoration:underline;">Unsubscribe from everything</a>.</p>';
		$rows  .= self::row( $outro, null, '0 32px 32px' );

		return self::layout(
			$rows,
			array(
				'title'     => $c->subject ?? 'Choose your emails',
				'preheader' => $c->preheader ?? '',
				'eyebrow'   => $d['eyebrow'] ?? '',
			)
		);
	}

	/** The private preferences link, sent when someone on the list uses the public preferences page. */
	public static function prefs_link() {
		$inner  = self::h1( 'Your Email Preferences' );
		$inner .= self::p( 'Hey {{first_name}},' );
		$inner .= self::p( 'Here is your private link to choose which emails you get from The EPIC Storm. You can turn emails on or off, or unsubscribe from everything.' );
		// button() escapes its URL, which would strip the {{prefs_url}} placeholder, so swap it in after.
		$tmp    = 'https://prefs.placeholder.invalid/';
		$inner .= '<p style="margin:8px 0 20px;">' . str_replace( esc_url( $tmp ), '{{prefs_url}}', self::button( $tmp, 'Choose My Emails', 'red' ) ) . '</p>';
		$inner .= self::p( 'You asked for this link on theepicstorm.com for {{email_prefs}}. The link is private to you, so please do not forward this email. If you did not ask for it, you can ignore this email.', true, 14 );
		return self::layout(
			self::row( $inner, null, '32px 32px 28px' ),
			array(
				'title'     => 'Your email preferences link for The EPIC Storm',
				'preheader' => 'Choose which emails you get, or unsubscribe.',
			)
		);
	}

	/** Welcome email with the one-time code. */
	public static function welcome( $sub, $code ) {
		$rows   = '';
		$intro  = self::h1( 'Welcome to the Storm' );
		$intro .= self::p( 'Hey {{first_name}},' );
		$intro .= self::p( (string) Settings::get( $code ? 'welcome_intro' : 'welcome_intro_nocode' ) );
		$rows  .= self::row( $intro, null, '32px 32px 8px' );

		if ( $code ) {
			$expires = wp_date( 'F j, Y', time() + (int) Settings::get( 'coupon_days' ) * DAY_IN_SECONDS );
			$box     = '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="border:2px dashed ' . self::RED . ';border-radius:10px;background:' . self::CARD . ';"><tr><td align="center" style="padding:24px 18px;">';
			$box    .= self::label( 'Your ' . (int) Settings::get( 'coupon_percent' ) . '% off code' );
			$box    .= '<p style="margin:6px 0 10px;font-family:' . self::F_HEAD . ';font-weight:900;font-size:34px;letter-spacing:3px;color:' . self::HEAD . ';">' . self::e( $code ) . '</p>';
			$box    .= self::p( 'Good on TES merch: the Mini-Token Combo Pack, shirts, stickers, and more. Enter it at checkout by ' . $expires . '. One use, on your first order.', true, 14 );
			$box    .= self::button( Coupons::shop_url(), 'Shop TES Merch', 'red', true );
			$box    .= '</td></tr></table>';
			$rows   .= self::row( $box, null, '8px 32px 28px' );
		}

		// The weekly recap is opt-in, so new signups start without it. Offer it here.
		$tmp     = 'https://prefs.placeholder.invalid/';
		// Compact: a short heading, one line of text, and a small button.
		$weekly  = self::h2( 'New: want every video?', 18 );
		$weekly .= self::p( 'Get every new video from the week in one email, every Saturday morning. It is off until you turn it on.', true, 14 );
		// button() escapes its URL, which would strip the {{prefs_url}} placeholder, so swap it in after.
		$weekly .= str_replace( esc_url( $tmp ), '{{prefs_url}}', self::button( $tmp, 'Turn It On', 'blue', false, true ) );
		$rows   .= self::row( '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="background:' . self::CARD . ';border-radius:10px;"><tr><td style="padding:16px 20px;">' . $weekly . '</td></tr></table>', null, '0 32px 24px' );

		$guides = Products::best_sellers( Settings::get( 'guides_category' ), 3 );
		$rows  .= self::divider();
		$rows  .= self::product_grid( $guides, 'Where Most Players Start', 'Our best-selling sideboard guides right now.' );
		$rows  .= self::quote( Reviews::pick_quote_id( false ) );
		$rows  .= self::product_feature( (int) Settings::get( 'featured_product_id' ) );

		$community  = self::label( 'Join the community' ) . self::h2( 'Come hang out', 22 );
		$community .= self::p( 'New videos land on YouTube every week, and the Discord is where the Stormtroopers talk lists, matchups, and everything else.', true, 15 );
		$community .= self::button( 'https://www.youtube.com/c/theepicstorm?sub_confirmation=1', 'YouTube', 'youtube' ) . self::button( 'https://discord.com/invite/ARxKtQX', 'Discord', 'discord' );
		$rows      .= self::row( $community );

		return self::layout(
			$rows,
			array(
				'title'     => Settings::get( $code ? 'welcome_subject' : 'welcome_subject_nocode' ),
				'preheader' => $code ? 'Your 10% TES merch code is inside: ' . $code : 'Thanks for joining The EPIC Storm newsletter.',
			)
		);
	}

	/** Cart item list used by abandoned-checkout emails. */
	private static function cart_items( $items ) {
		$out = '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="background:' . self::CARD . ';border-radius:10px;">';
		foreach ( $items as $it ) {
			$p = wc_get_product( $it['variation_id'] ? $it['variation_id'] : $it['product_id'] );
			if ( ! $p ) {
				continue;
			}
			$img  = wp_get_attachment_image_url( $p->get_image_id() ? $p->get_image_id() : wc_get_product( $it['product_id'] )->get_image_id(), 'woocommerce_thumbnail' );
			$out .= '<tr><td width="90" valign="middle" style="padding:14px 0 14px 16px;">' . ( $img ? self::img( Thumbs::email_image( $img, 160 ), $p->get_name(), 76, $p->get_permalink() ) : '' ) . '</td>';
			$out .= '<td valign="middle" style="padding:14px 16px;font-family:' . self::F_BODY . ';font-size:15px;line-height:22px;color:' . self::TEXT . ';"><strong>' . self::e( html_entity_decode( $p->get_name(), ENT_QUOTES, 'UTF-8' ) ) . '</strong><br><span style="color:' . self::MUTED . ';">Qty ' . (int) $it['quantity'] . ' · ' . self::e( html_entity_decode( wp_strip_all_tags( wc_price( (float) $p->get_price() ) ), ENT_QUOTES, 'UTF-8' ) ) . '</span></td></tr>';
		}
		return $out . '</table>';
	}

	public static function abandoned( $cart, $step ) {
		$items = json_decode( (string) $cart->items, true ) ?: array();
		$url   = Carts::recover_url( $cart );
		$rows  = '';

		if ( 1 === $step ) {
			$inner  = self::h1( 'You left something behind' );
			$inner .= self::p( 'Hey {{first_name}}, it looks like checkout did not finish. Your cart is saved, so you can pick up right where you left off.' );
		} else {
			$inner  = self::h1( 'Still thinking it over?' );
			$inner .= self::p( 'Your cart is still saved, {{first_name}}. If something went wrong at checkout, reply to this email and we will sort it out.' );
		}
		$rows .= self::row( $inner, null, '32px 32px 8px' );
		$rows .= self::row( self::cart_items( $items ) . '<div style="height:20px;line-height:20px;font-size:0;">&nbsp;</div>' . self::button( $url, 'Return to Checkout', 'blue' ), null, '8px 32px 28px' );
		$rows .= self::quote( Reviews::pick_quote_id( false ) );

		return self::layout(
			$rows,
			array(
				'title'     => Settings::get( 'abandoned_subject' . $step ),
				'preheader' => 'Your cart at The EPIC Storm is saved.',
				'reason'    => 'You are getting this email because you started a checkout at theepicstorm.com.',
			)
		);
	}

	/** Star links: each star opens the review page with that rating picked. */
	private static function star_links( $order, $product_id ) {
		$out = '';
		for ( $i = 1; $i <= 5; $i++ ) {
			$out .= '<a href="' . esc_url( Reviews::review_url( $order, $product_id, $i ) ) . '" class="star" style="display:inline-block;padding:0 3px;font-size:34px;line-height:40px;color:' . self::GOLD . ';text-decoration:none;" aria-label="Rate ' . $i . ' out of 5 stars">★</a>';
		}
		return $out;
	}

	/** One card with stars per item. $items: array( 'order' => WC_Order, 'product_id' => int ). */
	private static function review_cards( array $items ) {
		$list = '';
		foreach ( $items as $it ) {
			$c = Products::card( $it['product_id'], 200, true );
			if ( ! $c ) {
				continue;
			}
			$list .= '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="background:' . self::CARD . ';border-radius:10px;margin:0 0 14px;"><tr>';
			$list .= '<td width="100" valign="middle" style="padding:16px 0 16px 16px;">' . ( $c['image'] ? self::img( $c['image'], $c['name'], 84, $c['url'] ) : '' ) . '</td>';
			$list .= '<td valign="middle" style="padding:16px;">';
			$list .= '<p style="margin:0 0 4px;font-family:' . self::F_HEAD . ';font-weight:900;font-size:16px;line-height:21px;color:' . self::HEAD . ';">' . self::e( $c['name'] ) . '</p>';
			$list .= '<p style="margin:0 0 6px;">' . self::star_links( $it['order'], $it['product_id'] ) . '</p>';
			$list .= self::button( Reviews::review_url( $it['order'], $it['product_id'] ), 'Write a Review', 'blue', false, true );
			$list .= '</td></tr></table>';
		}
		return self::row( $list, null, '8px 32px 20px' );
	}

	/** Top of a review request: the discount and one big button. $first = the item the button opens. */
	private static function review_hero( array $first, $bonus = 0, $same_order = true ) {
		$box  = '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="border:2px dashed ' . self::RED . ';border-radius:10px;background:' . self::CARD . ';"><tr><td align="center" style="padding:28px 20px 20px;">';
		$box .= self::label( 'Review your order' );
		$box .= '<h1 style="margin:0 0 6px;font-family:' . self::F_HEAD . ';font-weight:900;font-size:60px;line-height:66px;color:' . self::RED_TXT . ';text-transform:uppercase;">Get ' . (int) Settings::get( 'review_reward_percent' ) . '% Off</h1>';
		$box .= self::h2( 'TES merch or a sideboard guide', 20 );
		$box .= self::p( 'Leave an honest review, good or bad, and we will email you the code in minutes. No login needed.' );
		if ( $bonus ) {
			$box .= '<div style="padding:14px 0 0;">' . self::h2( 'Review two, get ' . (int) $bonus . '% off', 20 ) . self::p( 'Review a second product' . ( $same_order ? '' : ' from the same order' ) . ', and your code goes up to ' . (int) $bonus . '%.', true, 15 ) . '</div>';
		}
		$box .= self::button( Reviews::review_url( $first['order'], $first['product_id'] ), 'Write My Review', 'red', true );
		$box .= '</td></tr></table>';
		return self::row( $box, null, '32px 32px 20px' );
	}

	/** Rules of the offer, in small print. */
	private static function review_terms() {
		return self::row( self::p( 'One code per order. It works with this email address, and your review will show a short note that you received a discount.', true, 14 ), null, '0 32px 20px' );
	}

	/** Day-7 email: review request for each unreviewed item, plus guides they do not own yet. */
	public static function post_purchase( $order, $product_ids ) {
		$items = array_map( static fn( $pid ) => array( 'order' => $order, 'product_id' => $pid ), array_values( $product_ids ) );
		$offer = Reviews::offers_reward( $order );
		$rows  = $offer ? self::review_hero( $items[0], Reviews::bonus_percent( $order ) ) : self::row( self::h1( 'How did we do?' ), null, '32px 32px 0' );
		$rows .= self::row( self::p( 'Thanks for your order, {{first_name}}! Your review helps other players pick the right guides and gear.' ), null, '0 32px 4px' );
		$rows .= self::review_cards( $items );
		$rows .= $offer ? self::review_terms() : '';

		$owned = Products::owned_by( $order->get_billing_email() );
		$recs  = Products::best_sellers( Settings::get( 'guides_category' ), 3, 90, $owned );
		if ( $recs ) {
			$rows .= self::divider() . self::product_grid( $recs, 'Players Also Grab', 'Matchup plans for the other decks we play the most.' );
		}

		return self::layout(
			$rows,
			array(
				'title'     => 'Review your order',
				'preheader' => $offer ? 'Good on TES merch or a sideboard guide. It takes about a minute.' : 'Tell us what you think of your order. It takes about a minute.',
				'reason'    => 'You are getting this email because you ordered from The EPIC Storm.',
			)
		);
	}

	/** One-time catch-up review request for recent buyers. $items as in review_cards(). */
	public static function review_catchup( $d, $c, array $items ) {
		$items = array_values( $items );
		$offer = (bool) Settings::get( 'review_reward_enabled' );
		$bonus = 0;
		$ids   = array();
		foreach ( $items as $it ) {
			$bonus = max( $bonus, Reviews::bonus_percent( $it['order'] ) );
			$ids[] = $it['order']->get_id();
		}
		$rows  = $offer ? self::review_hero( $items[0], $bonus, 1 === count( array_unique( $ids ) ) ) : self::row( self::h1( $d['headline'] ?? 'How did we do?' ), null, '32px 32px 0' );
		$intro = '';
		foreach ( array_filter( array_map( 'trim', explode( "\n\n", (string) ( $d['intro'] ?? '' ) ) ) ) as $para ) {
			$intro .= self::p( str_replace( '{first_name}', '{{first_name}}', $para ) );
		}
		$rows .= self::row( $intro, null, '0 32px 4px' );
		$rows .= self::review_cards( $items );
		$rows .= $offer ? self::review_terms() : '';
		return self::layout(
			$rows,
			array(
				'title'     => 'Review your order',
				'preheader' => $c->preheader ?? '',
				'eyebrow'   => $d['eyebrow'] ?? '',
				'reason'    => 'You are getting this email because you ordered from The EPIC Storm.',
			)
		);
	}

	/** The thank-you code for a review. $reward from Coupons::create_reward(). */
	public static function review_reward( array $reward, $raised = false ) {
		$percent = (int) ( $reward['percent'] ?? Settings::get( 'review_reward_percent' ) );
		$expires = wp_date( 'F j, Y', (int) $reward['expires'] );
		$guides  = get_term_link( (string) Settings::get( 'guides_category' ), 'product_cat' );
		$guides  = is_wp_error( $guides ) ? home_url( '/shop/' ) : $guides;
		$intro   = self::h1( $raised ? 'Now ' . $percent . '% Off!' : 'Here Is Your Code' );
		$intro  .= self::p( 'Hey {{first_name}},' );
		$intro  .= self::p( $raised ? 'Thanks for the second review! The code you already have now takes ' . Reviews::offer_text( $percent ) . '.' : 'Your review helps other players pick the right guides and gear. Here is ' . Reviews::offer_text( $percent ) . ' to say thanks.' );
		$rows    = self::row( $intro, null, '32px 32px 8px' );
		$box     = '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="border:2px dashed ' . self::RED . ';border-radius:10px;background:' . self::CARD . ';"><tr><td align="center" style="padding:24px 18px;">';
		$box    .= self::label( 'Your ' . $percent . '% off code' );
		$box    .= '<p style="margin:6px 0 10px;font-family:' . self::F_HEAD . ';font-weight:900;font-size:34px;letter-spacing:3px;color:' . self::HEAD . ';">' . self::e( $reward['code'] ) . '</p>';
		$box    .= self::p( 'Good on TES merch (the Mini-Token Combo Pack, shirts, stickers, and more) or on any one sideboard guide. If your order has both, it takes off whichever saves you more.', true, 14 );
		$box    .= self::button( Coupons::shop_url(), 'Shop TES Merch', 'red', true ) . self::button( $guides, 'Shop Sideboard Guides', 'blue', true );
		$box    .= '</td></tr></table>';
		$rows   .= self::row( $box, null, '8px 32px 12px' );
		$rows   .= self::row( self::p( 'Enter it at checkout by ' . $expires . ', and use this email address for your order. One use.', true, 14 ), null, '4px 32px 28px' );
		return self::layout(
			$rows,
			array(
				'title'     => $raised ? 'Your code is now ' . $percent . '% off' : 'Thanks for your review',
				'preheader' => Reviews::offer_text( $percent ) . '. Good through ' . $expires . '.',
				'eyebrow'   => 'YOUR THANK-YOU CODE',
				'reason'    => 'You are getting this email because you reviewed an order from The EPIC Storm.',
			)
		);
	}

	/** Day-25 reminder before the subscriber's welcome coupon expires. */
	public static function coupon_reminder( $sub, $code, $expires_ts = 0 ) {
		$expires_ts = $expires_ts ? (int) $expires_ts : ( time() + (int) Settings::get( 'coupon_reminder_days_left' ) * DAY_IN_SECONDS );
		$expires    = wp_date( 'F j, Y', $expires_ts );
		$pct        = (int) Settings::get( 'coupon_percent' );

		$rows   = '';
		$intro  = self::h1( "Don't Miss Your {$pct}% Off" );
		$intro .= self::p( 'Hey {{first_name}},' );
		$intro .= self::p( "Just a quick heads-up that your one-time {$pct}% welcome code for TES merch expires on {$expires}. If you had your eye on the Mini-Token Combo Pack, Goldsabertooth tokens, or a TES shirt, you can still use your code at checkout." );
		$rows  .= self::row( $intro, null, '32px 32px 8px' );

		$box   = '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="border:2px dashed ' . self::RED . ';border-radius:10px;background:' . self::CARD . ';"><tr><td align="center" style="padding:24px 18px;">';
		$box  .= self::label( 'Expires ' . $expires . ' · ' . $pct . '% off TES merch' );
		$box  .= '<p style="margin:6px 0 10px;font-family:' . self::F_HEAD . ';font-weight:900;font-size:34px;letter-spacing:3px;color:' . self::HEAD . ';">' . self::e( $code ) . '</p>';
		$box  .= self::p( 'Valid on TES merch: the Mini-Token Combo Pack, shirts, stickers, and more. Enter it at checkout by ' . $expires . '. One use, on your first order.', true, 14 );
		$box  .= self::button( Coupons::shop_url(), 'Use My ' . $pct . '% Code', 'red', true );
		$box  .= '</td></tr></table>';
		$rows .= self::row( $box, null, '8px 32px 24px' );

		$rows .= self::product_feature( (int) Settings::get( 'featured_product_id' ) );
		$rows .= self::quote( Reviews::pick_quote_id( false ) );

		return self::layout(
			$rows,
			array(
				'title'     => self::personalize_text( Coupons::reminder_subject( $expires_ts ), $sub ),
				'preheader' => 'Your ' . $pct . '% TES merch code (' . $code . ') expires ' . $expires . '.',
				'eyebrow'   => 'WELCOME CODE REMINDER',
			)
		);
	}

	/** Build the subject line for a 1-guide or multi-guide update email. */
	public static function guide_update_subject( $guides ) {
		if ( 1 === count( $guides ) ) {
			$g    = $guides[0];
			$deck = Products::deck_name( get_the_title( (int) $g['product_id'] ) );
			$subj = strtr(
				(string) Settings::get( 'guide_update_subject' ),
				array(
					'{deck}' => $deck,
				)
			);
			// Avoid "The The EPIC Storm" when the deck name already starts with "The ".
			return preg_replace( '/\bThe\s+The\b/i', 'The', $subj );
		}
		$decks = array_map( static fn( $g ) => Products::deck_name( get_the_title( (int) $g['product_id'] ) ), $guides );
		return strtr(
			(string) Settings::get( 'guide_update_subject_multi' ),
			array(
				'{count}' => (string) count( $guides ),
				'{decks}' => implode( ', ', $decks ),
			)
		);
	}

	/**
	 * Sideboard Guide update alert sent to past buyers.
	 * Accepts either an array of {product_id, version} items (1 or many guides)
	 * or a single ($product_id, $version_name, $email) call.
	 */
	public static function guide_update( $guides_or_id, $version_or_email = '', $email = '' ) {
		if ( is_array( $guides_or_id ) ) {
			$guides = array_values( $guides_or_id );
			$email  = (string) $version_or_email;
		} else {
			$guides = array(
				array(
					'product_id' => (int) $guides_or_id,
					'version'    => (string) $version_or_email,
				),
			);
		}

		$rows    = '';
		$subject = self::guide_update_subject( $guides );
		$pids    = array_map( static fn( $g ) => (int) $g['product_id'], $guides );

		if ( 1 === count( $guides ) ) {
			$product_id = (int) $guides[0]['product_id'];
			$card       = Products::card( $product_id, 1072 );
			$deck       = $card ? $card['deck'] : Products::deck_name( get_the_title( $product_id ) );
			$the_deck   = 0 === stripos( $deck, 'The ' ) ? $deck : 'the ' . $deck;

			$intro  = self::h1( $deck . ' Updated' );
			$intro .= '<p style="margin:0 0 18px;font-family:' . self::F_LABEL . ';font-weight:700;font-size:22px;letter-spacing:1.5px;color:' . self::HEAD . ';">RECENTLY UPDATED · NEW DECKLIST &amp; MATCHUP PLANS 🔥</p>';
			$intro .= self::p( 'Hey {{first_name}},' );
			$intro .= self::p( 'Since you previously picked up ' . $the_deck . ' Sideboard Guide, we wanted to let you know that it was recently updated with the latest decklist changes and matchup-by-matchup plans.' );
			$rows  .= self::row( $intro, null, '32px 32px 8px' );

			if ( $card ) {
				$p  = $card['image'] ? self::img( $card['image'], $card['name'], 536, $card['url'] ) : '';
				$p .= '<div style="height:18px;line-height:18px;font-size:0;">&nbsp;</div>';
				$p .= self::h2( $card['name'], 22 );
				if ( $card['desc'] ) {
					$p .= self::p( $card['desc'] );
				}
				$p .= '<p style="margin:0 0 14px;font-family:' . self::F_HEAD . ';font-weight:900;font-size:20px;color:' . self::HEAD . ';">' . self::e( $card['price'] ) . '</p>';
				$p .= self::button( $card['url'], 'Get the Updated Guide', 'blue' );
				$rows .= self::row( $p );
			}
			$preheader = ucfirst( $the_deck ) . ' Sideboard Guide was recently updated with the latest decklist and matchup plans.';
			$reason    = 'You are getting this email because you previously purchased ' . $the_deck . ' Sideboard Guide at theepicstorm.com.';
		} else {
			$count  = count( $guides );
			$intro  = self::h1( 'Your Guides Were Updated' );
			$intro .= '<p style="margin:0 0 18px;font-family:' . self::F_LABEL . ';font-weight:700;font-size:22px;letter-spacing:1.5px;color:' . self::HEAD . ';">RECENTLY UPDATED · ' . (int) $count . ' SIDEBOARD GUIDES 🔥</p>';
			$intro .= self::p( 'Hey {{first_name}},' );
			$intro .= self::p( 'Since you previously picked up these Sideboard Guides, we wanted to let you know that they were recently updated with the latest decklist changes and matchup-by-matchup plans.' );
			$rows  .= self::row( $intro, null, '32px 32px 8px' );

			$list_html = '';
			foreach ( $guides as $g ) {
				$card = Products::card( (int) $g['product_id'], 440, true );
				if ( ! $card ) {
					continue;
				}
				$ver_label  = self::label( 'RECENTLY UPDATED' );
				$right_col  = $ver_label . self::h2( $card['short'], 20 );
				$right_col .= $card['desc'] ? self::p( YouTube::trim_sentences( $card['desc'], 140 ), true, 14 ) : '';
				$right_col .= '<p style="margin:0 0 12px;font-family:' . self::F_HEAD . ';font-weight:900;font-size:18px;color:' . self::HEAD . ';">' . self::e( $card['price'] ) . '</p>';
				$right_col .= self::button( $card['url'], 'Get the Updated Guide', 'blue', false, true );

				$list_html .= '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="background:' . self::CARD . ';border-radius:10px;margin:0 0 16px;"><tr>'
					. '<td class="col card1" width="38%" valign="middle" style="padding:18px 9px 18px 18px;">' . ( $card['image'] ? self::img( $card['image'], $card['name'], 180, $card['url'] ) : '' ) . '</td>'
					. '<td class="col card2" width="62%" valign="middle" style="padding:18px 18px 18px 9px;">' . $right_col . '</td>'
					. '</tr></table>';
			}
			$rows     .= self::row( $list_html, null, '8px 32px 16px' );
			$preheader = $count . ' of your Sideboard Guides were recently updated at The EPIC Storm.';
			$reason    = 'You are getting this email because you previously purchased these Sideboard Guides at theepicstorm.com.';
		}

		$owned   = $email ? Products::owned_by( $email ) : array();
		$exclude = array_unique( array_merge( $pids, $owned ) );
		$recs    = Products::best_sellers( Settings::get( 'guides_category' ), 3, 90, $exclude );
		if ( $recs ) {
			$rows .= self::divider() . self::product_grid( $recs, 'More Sideboard Guides', 'Matchup plans for the other decks we play the most.' );
		}
		$rows .= self::quote( Reviews::pick_quote_id( false ) );

		return self::layout(
			$rows,
			array(
				'title'     => $subject,
				'preheader' => $preheader,
				'eyebrow'   => 'SIDEBOARD GUIDE UPDATE',
				'reason'    => $reason,
			)
		);
	}
}
