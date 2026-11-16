<?php
/**
 * Public side: script loading, the 10% popup, the email preferences page,
 * and shared page rendering inside the theme's header and footer.
 *
 * All visual styling lives in the theme (assets/scss/partials/_mailer.scss)
 * and uses the theme's color helper classes, so dark mode works.
 */

namespace TES_Mailer;

defined( 'ABSPATH' ) || exit;

class Frontend {

	public static function hooks() {
		add_action( 'wp_enqueue_scripts', array( __CLASS__, 'enqueue' ) );
		add_action( 'wp_footer', array( __CLASS__, 'popup' ) );
		add_action( 'template_redirect', array( __CLASS__, 'maybe_prefs' ), 5 );
	}

	public static function ip() {
		$ip = $_SERVER['HTTP_CF_CONNECTING_IP'] ?? ( $_SERVER['REMOTE_ADDR'] ?? '' ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput
		return filter_var( $ip, FILTER_VALIDATE_IP ) ? $ip : '';
	}

	public static function no_cache() {
		if ( ! defined( 'DONOTCACHEPAGE' ) ) {
			define( 'DONOTCACHEPAGE', true );
		}
		nocache_headers();
	}

	public static function turnstile_key() {
		return (string) get_option( 'cfturnstile_key', '' );
	}

	/** Server-side Turnstile check. Returns true when the token is valid (or Turnstile is not set up). */
	public static function verify_turnstile( $token ) {
		$secret = (string) get_option( 'cfturnstile_secret', '' );
		if ( ! $secret ) {
			return true;
		}
		if ( ! $token ) {
			return false;
		}
		$res = wp_remote_post(
			'https://challenges.cloudflare.com/turnstile/v0/siteverify',
			array(
				'timeout' => 10,
				'body'    => array(
					'secret'   => $secret,
					'response' => $token,
					'remoteip' => self::ip(),
				),
			)
		);
		if ( is_wp_error( $res ) ) {
			return false;
		}
		$body = json_decode( wp_remote_retrieve_body( $res ), true );
		return ! empty( $body['success'] );
	}

	private static function popup_allowed() {
		if ( ! Settings::get( 'popup_enabled' ) || is_admin() ) {
			return false;
		}
		if ( function_exists( 'is_cart' ) && ( is_cart() || is_checkout() || is_account_page() ) ) {
			return false;
		}
		if ( isset( $_GET['tes_review'] ) || isset( $_GET['tes_email'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification
			return false;
		}
		// Logged-in pages are never page-cached, so this per-user check is safe.
		if ( is_user_logged_in() && self::is_known_customer( wp_get_current_user() ) ) {
			return false;
		}
		return true;
	}

	/** A logged-in user who is already a subscriber or has a paid order. */
	private static function is_known_customer( $user ) {
		$sub = Subscribers::get_by_email( $user->user_email );
		if ( $sub && 'subscribed' === $sub->status ) {
			return true;
		}
		if ( function_exists( 'wc_get_customer_order_count' ) && wc_get_customer_order_count( $user->ID ) > 0 ) {
			return true;
		}
		return (bool) get_user_meta( $user->ID, 'paying_customer', true );
	}

	public static function enqueue() {
		$ver = TES_MAILER_VERSION . '.' . filemtime( TES_MAILER_DIR . 'assets/js/tes-mailer.js' );
		wp_enqueue_script( 'tes-mailer', TES_MAILER_URL . 'assets/js/tes-mailer.js', array(), $ver, array( 'strategy' => 'defer', 'in_footer' => true ) );

		$config = array(
			'rest'      => esc_url_raw( rest_url( 'tes-mailer/v1/subscribe' ) ),
			'sitekey'   => self::turnstile_key(),
			'popup'     => self::popup_allowed() ? array(
				'delay'  => (int) Settings::get( 'popup_delay' ),
				'scroll' => (int) Settings::get( 'popup_scroll' ),
				'days'   => (int) Settings::get( 'popup_days' ),
			) : null,
			'capture'   => null,
		);

		// Abandoned-checkout capture runs only on the checkout page (never cached).
		if ( function_exists( 'is_checkout' ) && is_checkout() && ! is_order_received_page() && Settings::get( 'abandoned_enabled' ) ) {
			$config['capture'] = array(
				'url'   => admin_url( 'admin-ajax.php' ),
				'nonce' => wp_create_nonce( 'tes_mailer_capture' ),
			);
		}
		wp_add_inline_script( 'tes-mailer', 'window.TESMailer = ' . wp_json_encode( $config ) . ';', 'before' );
	}

	/**
	 * Signup form markup. The theme footer calls tes_mailer_signup_form().
	 *
	 * @param array $a context (footer|popup|page), title, button, id.
	 */
	public static function form( $a = array() ) {
		$a   = wp_parse_args(
			$a,
			array(
				'context' => 'footer',
				'button'  => 'Subscribe',
				'id'      => 'tes-mailer-' . wp_rand( 1000, 9999 ),
				'name'    => false,
			)
		);
		$id  = esc_attr( $a['id'] );
		$out = '<form class="tes-mailer-form tes-mailer-form--' . esc_attr( $a['context'] ) . '" data-tes-mailer="' . esc_attr( $a['context'] ) . '" novalidate>';
		$out .= '<div class="tes-mailer-fields d-flex align-items-stretch">';
		if ( $a['name'] ) {
			$out .= '<label for="' . $id . '-name" class="visually-hidden">First name</label>';
			$out .= '<input type="text" id="' . $id . '-name" name="first_name" class="tes-mailer-input" placeholder="First name" autocomplete="given-name" maxlength="60">';
		}
		$out .= '<label for="' . $id . '-email" class="visually-hidden">Email address</label>';
		$out .= '<input type="email" id="' . $id . '-email" name="email" class="tes-mailer-input" placeholder="Email address" autocomplete="email" required>';
		$out .= '<button type="submit" class="btn tes-mailer-btn color-white bg-color-tertiary-1 font-header-stack text-uppercase">' . esc_html( $a['button'] ) . '</button>';
		$out .= '</div>';
		// Honeypot: hidden from people, filled by bots.
		$out .= '<div class="tes-mailer-hp" aria-hidden="true"><label for="' . $id . '-web">Website</label><input type="text" id="' . $id . '-web" name="website" tabindex="-1" autocomplete="off"></div>';
		$out .= '<div class="tes-mailer-turnstile"></div>';
		$out .= '<p class="tes-mailer-msg" role="status" aria-live="polite"></p>';
		$out .= '</form>';
		return $out;
	}

	/** First-visit popup. Native <dialog> gives focus trapping and Escape-to-close. */
	public static function popup() {
		if ( ! self::popup_allowed() ) {
			return;
		}
		?>
		<dialog id="tes-mailer-popup" class="tes-mailer-popup" aria-labelledby="tes-mailer-popup-title">
			<button type="button" class="tes-mailer-popup-close" data-tes-mailer-close aria-label="Close this offer">
				<span aria-hidden="true">&times;</span>
			</button>
			<p class="tes-mailer-popup-eyebrow font-header-stack text-uppercase mb-1">The EPIC Storm Newsletter</p>
			<h2 id="tes-mailer-popup-title" class="tes-mailer-popup-title font-header-stack text-uppercase"><?php echo esc_html( Settings::get( 'popup_headline' ) ); ?></h2>
			<p class="tes-mailer-popup-text"><?php echo esc_html( Settings::get( 'popup_text' ) ); ?></p>
			<?php echo self::form( array( 'context' => 'popup', 'button' => 'Get My Code', 'id' => 'tes-mailer-popup-form', 'name' => true ) ); // phpcs:ignore WordPress.Security.EscapeOutput ?>
			<p class="tes-mailer-popup-fine mb-0">One email a month. Unsubscribe any time. The code works on TES merch, on your first order. <button type="button" class="tes-mailer-popup-skip" data-tes-mailer-close>No thanks</button></p>
		</dialog>
		<?php
	}

	/** Render content inside the theme's normal page chrome, then exit. */
	public static function render_page( $title, $inner_html ) {
		add_filter(
			'pre_get_document_title',
			static function () use ( $title ) {
				return $title . ' | ' . get_bloginfo( 'name' );
			}
		);
		add_filter( 'wp_robots', 'wp_robots_no_robots' );
		status_header( 200 );

		do_action( 'nebula_preheaders' );
		get_header();
		if ( locate_template( 'inc/headercontent.php' ) ) {
			get_template_part( 'inc/headercontent' );
		}
		echo '<main id="content-section" class="tes-mailer-page mt-0 mb-5" tabindex="-1">';
		echo '<div class="container"><div class="row justify-content-center"><div class="col-12 col-md-10 col-lg-7">';
		echo '<section class="tes-mailer-card">' . $inner_html . '</section>'; // phpcs:ignore WordPress.Security.EscapeOutput
		echo '</div></div></div></main>';
		get_footer();
		exit;
	}

	/* ------------------------------------------------------------------
	 * Email preferences page: /?tes_email=prefs&t=<token>[&do=unsubscribe]
	 * ------------------------------------------------------------------ */

	public static function maybe_prefs() {
		if ( ( $_GET['tes_email'] ?? '' ) !== 'prefs' ) { // phpcs:ignore WordPress.Security.NonceVerification
			return;
		}
		self::no_cache();
		$sub    = Subscribers::get_by_token( sanitize_text_field( wp_unslash( $_GET['t'] ?? '' ) ) ); // phpcs:ignore WordPress.Security.NonceVerification
		$notice = '';

		if ( $sub && 'POST' === ( $_SERVER['REQUEST_METHOD'] ?? '' ) && wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['_tes_prefs'] ?? '' ) ), 'tes_prefs_' . $sub->id ) ) {
			$action = sanitize_key( $_POST['tes_action'] ?? '' );
			if ( 'unsubscribe' === $action ) {
				Subscribers::unsubscribe( $sub, sanitize_text_field( wp_unslash( $_POST['reason'] ?? '' ) ) );
				$notice = 'You are unsubscribed. You will not get any more marketing emails from us.';
			} elseif ( 'subscribe' === $action ) {
				Subscribers::subscribe( $sub->email, array( 'welcome' => false ) );
				$notice = 'You are subscribed again. Welcome back!';
			}
			$sub = Subscribers::get( $sub->id );
		}

		Frontend::render_page( 'Email Preferences', self::prefs_html( $sub, $notice ) );
	}

	private static function prefs_html( $sub, $notice ) {
		if ( ! $sub ) {
			return '<h1 class="tes-mailer-title font-header-stack color-primary-1">Link not valid</h1><p>This link is broken or expired. Use the link at the bottom of any recent email from us.</p>';
		}
		$subscribed = 'subscribed' === $sub->status;
		$want_unsub = ( $_GET['do'] ?? '' ) === 'unsubscribe'; // phpcs:ignore WordPress.Security.NonceVerification

		$out  = '<h1 class="tes-mailer-title font-header-stack color-primary-1">Email Preferences</h1>';
		$out .= '<p>Email: <strong>' . esc_html( $sub->email ) . '</strong></p>';
		if ( $notice ) {
			$out .= '<p class="tes-mailer-notice" role="status">' . esc_html( $notice ) . '</p>';
		}
		$out .= '<p>Status: <strong>' . ( $subscribed ? 'Subscribed to the monthly newsletter' : 'Not subscribed' ) . '</strong></p>';
		$out .= '<form method="post" class="tes-mailer-prefs-form">';
		$out .= wp_nonce_field( 'tes_prefs_' . $sub->id, '_tes_prefs', false, false );
		if ( $subscribed ) {
			$out .= '<p>' . ( $want_unsub ? 'Sorry to see you go! Confirm below and you will not get any more marketing emails.' : 'You get one newsletter a month with the top videos, new sideboard guides, and the occasional deal.' ) . '</p>';
			$out .= '<label for="tes-unsub-reason" class="tes-mailer-label">Why are you leaving? (optional)</label>';
			$out .= '<select id="tes-unsub-reason" name="reason" class="tes-mailer-input"><option value="">Choose a reason</option><option>Too many emails</option><option>Not interested anymore</option><option>I never signed up</option><option>Other</option></select>';
			$out .= '<button type="submit" name="tes_action" value="unsubscribe" class="btn tes-mailer-btn bg-color-primary-1 color-white font-header-stack text-uppercase mt-3">Unsubscribe</button>';
		} else {
			$out .= '<button type="submit" name="tes_action" value="subscribe" class="btn tes-mailer-btn bg-color-tertiary-1 color-white font-header-stack text-uppercase">Subscribe to the Newsletter</button>';
		}
		$out .= '</form>';
		return $out;
	}
}
