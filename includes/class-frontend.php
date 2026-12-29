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
		add_shortcode( 'tes_email_signup', array( __CLASS__, 'prefs_page_html' ) );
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
				'topics'  => false, // True: topic checkboxes (the public preferences page).
			)
		);
		$id  = esc_attr( $a['id'] );
		$out = '<form class="tes-mailer-form tes-mailer-form--' . esc_attr( $a['context'] ) . '" data-tes-mailer="' . esc_attr( $a['context'] ) . '" novalidate>';
		if ( $a['topics'] ) {
			// Every news topic starts checked here: the person came to this page to choose.
			$out .= '<fieldset class="tes-mailer-prefs-group"><legend><h2 class="font-title-stack color-primary-1 text-uppercase mb-0">Choose Your Emails</h2></legend><ul class="tes-mailer-pref-list">';
			foreach ( Subscribers::TOPICS as $key => $t ) {
				if ( 'news' !== $t['group'] ) {
					continue;
				}
				$tid  = $id . '-' . str_replace( '_', '-', $key );
				$out .= '<li class="tes-mailer-pref"><input type="checkbox" class="tes-mailer-check" id="' . esc_attr( $tid ) . '" name="topics[]" value="' . esc_attr( $key ) . '" aria-describedby="' . esc_attr( $tid ) . '-desc" checked>';
				$out .= '<span class="tes-mailer-pref-text"><label for="' . esc_attr( $tid ) . '" class="tes-mailer-pref-label">' . esc_html( $t['label'] ) . '</label>';
				$out .= '<span id="' . esc_attr( $tid ) . '-desc" class="tes-mailer-pref-desc d-block color-secondary-1 reverse">' . esc_html( $t['desc'] ) . '</span></span></li>';
			}
			$out .= '</ul></fieldset>';
		}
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
			<p class="tes-mailer-popup-fine mb-0">Unsubscribe any time. The code works on TES merch, on your first order. <button type="button" class="tes-mailer-popup-skip mx-0" data-tes-mailer-close>No thanks</button></p>
		</dialog>
		<?php
	}

	/**
	 * Render content inside the theme's normal page chrome, then exit.
	 *
	 * @param string $title      Page title (h1 and browser tab).
	 * @param string $inner_html Escaped page body.
	 * @param string $layout     "card" = centered box (review page). "sidebar" = the theme's
	 *                           page layout with the sidebar on the right (like page-templates/recording-queue.php).
	 */
	public static function render_page( $title, $inner_html, $layout = 'card' ) {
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
		if ( 'sidebar' === $layout ) {
			self::render_sidebar_layout( $title, $inner_html );
		} else {
			echo '<main id="content-section" class="tes-mailer-page mt-0 mb-5" tabindex="-1">';
			echo '<div class="container"><div class="row justify-content-center"><div class="col-12 col-md-10 col-lg-7">';
			echo '<section class="tes-mailer-card">' . $inner_html . '</section>'; // phpcs:ignore WordPress.Security.EscapeOutput
			echo '</div></div></div></main>';
		}
		get_footer();
		exit;
	}

	/** Theme page layout: red banner, content column with breadcrumbs and h1, sidebar column. */
	private static function render_sidebar_layout( $title, $inner_html ) {
		?>
		<main id="content-section" class="tes-mailer-page tes-mailer-page--sidebar mt-0 mb-2 mb-xl-5" tabindex="-1">
			<div class="container-fluid">
				<div id="secondary-color-banner" class="row d-none d-lg-flex align-items-start justify-content-center position-relative bg-color-primary-1 mb-2">
					<div class="col-xxl-7"><br/></div>
					<div class="col-xxl-4"></div>
				</div>
				<div class="row d-flex align-items-start justify-content-center position-relative mx-0">
					<article id="top" class="col-xxl-7" aria-labelledby="tes-mailer-page-title">
						<nav aria-label="Breadcrumb" class="text-uppercase">
							<strong><a href="<?php echo esc_url( home_url( '/' ) ); ?>" class="color-primary-1">Home</a> <span aria-hidden="true">&rsaquo;</span> <span aria-current="page"><?php echo esc_html( $title ); ?></span></strong>
						</nav>
						<h1 id="tes-mailer-page-title" class="entry-title font-title-stack color-primary-1 text-uppercase mb-0"><?php echo esc_html( $title ); ?></h1>
						<div class="entry-content">
							<?php echo $inner_html; // phpcs:ignore WordPress.Security.EscapeOutput ?>
						</div>
					</article>
					<aside class="col-xxl-4 h-100 d-flex position-relative justify-content-center" aria-label="Sidebar">
						<div class="w-100 sidebar-standalone">
							<?php get_sidebar( '' ); ?>
						</div>
					</aside>
				</div>
			</div>
		</main>
		<?php
	}

	/* ------------------------------------------------------------------
	 * Email preferences page: /?tes_email=prefs&t=<token>[&do=unsubscribe]
	 * ------------------------------------------------------------------ */

	/** Preferences request state, filled in template_redirect and shown by the page shortcode. */
	private static $prefs = null;

	/**
	 * Email Preferences page (/email-preferences/). The page renders with the site's normal page
	 * template (breadcrumbs and all), and its [tes_email_signup] shortcode shows the view:
	 * the public signup form, or with ?t=<token> that person's preferences. This handler runs
	 * first: it turns off caching, saves a posted preferences form, and redirects old links.
	 */
	public static function maybe_prefs() {
		if ( 'keep' === ( $_GET['tes_email'] ?? '' ) ) { // phpcs:ignore WordPress.Security.NonceVerification
			// The button in the "Still Want These?" email. The tracked click is what keeps the person on the list.
			self::no_cache();
			self::render_page( 'You Are on the List', '<h1 class="tes-mailer-title font-header-stack color-primary-1">You Are on the List</h1><p role="status">Thanks! We will keep sending you the best videos of the month, new sideboard guides, and store sales.</p><p>To choose which emails you get, use the "Email preferences" link at the bottom of any email from us.</p><p><a href="' . esc_url( home_url( '/' ) ) . '">Go to The EPIC Storm</a></p>' );
			exit;
		}
		$page   = Subscribers::prefs_page_id();
		$legacy = ( $_GET['tes_email'] ?? '' ) === 'prefs'; // phpcs:ignore WordPress.Security.NonceVerification
		if ( ! $legacy && ! ( $page && is_page( $page ) ) ) {
			return;
		}
		self::no_cache();
		// Old links (/?tes_email=prefs&t=...) in emails already sent: move to the page, keeping t and do.
		if ( $legacy && $page && 'GET' === ( $_SERVER['REQUEST_METHOD'] ?? 'GET' ) ) {
			$keep = array_intersect_key( array_map( 'sanitize_text_field', wp_unslash( $_GET ) ), array_flip( array( 't', 'do' ) ) ); // phpcs:ignore WordPress.Security.NonceVerification
			wp_safe_redirect( add_query_arg( $keep, get_permalink( $page ) ), 301 );
			exit;
		}
		$sub    = Subscribers::get_by_token( sanitize_text_field( wp_unslash( $_GET['t'] ?? '' ) ) ); // phpcs:ignore WordPress.Security.NonceVerification
		$notice = '';
		if ( $sub && 'POST' === ( $_SERVER['REQUEST_METHOD'] ?? '' ) && wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['_tes_prefs'] ?? '' ) ), 'tes_prefs_' . $sub->id ) ) {
			$action = sanitize_key( $_POST['tes_action'] ?? '' );
			$reason = sanitize_text_field( wp_unslash( $_POST['reason'] ?? '' ) );
			if ( 'unsubscribe' === $action ) {
				Subscribers::save_prefs( $sub, array(), $reason );
				$notice = 'You are unsubscribed from all emails. You can turn any of them back on below.';
			} elseif ( 'save' === $action ) {
				$on = array_map( 'sanitize_key', (array) wp_unslash( $_POST['topics'] ?? array() ) );
				Subscribers::save_prefs( $sub, $on, $reason );
				$notice = $on ? 'Your email preferences are saved.' : 'You turned off every email, so you are unsubscribed from all emails.';
			}
			$sub = Subscribers::get( $sub->id );
		}
		self::$prefs = array( 'sub' => $sub, 'notice' => $notice );

		if ( ! $page ) {
			// No Email Preferences page yet: render inside the theme chrome as before.
			Frontend::render_page( 'Email Preferences', self::prefs_page_html(), 'sidebar' );
		}
	}

	/** Shortcode [tes_email_signup]: that person's preferences with a valid ?t=, else the public form. */
	public static function prefs_page_html() {
		$state = self::$prefs ?? array( 'sub' => null, 'notice' => '' );
		return $state['sub'] ? self::prefs_html( $state['sub'], $state['notice'] ) : self::public_prefs_html();
	}

	/**
	 * Public preferences page (shortcode [tes_email_signup], and the prefs URL without a token).
	 * New addresses sign up with the topics they check. An address already on the list
	 * gets its private preferences link by email, so nobody can change someone else's emails.
	 */
	public static function public_prefs_html() {
		$out  = '<p class="tes-mailer-prefs-intro mt-3">Get The EPIC Storm in your inbox. Choose the emails you want, then enter your email address.</p>';
		$out .= '<p>Already on the list? Enter your email address and select Save My Emails. We will email you a private link where you can change your emails or unsubscribe.</p>';
		$out .= self::form(
			array(
				'context' => 'prefs',
				'button'  => 'Save My Emails',
				'id'      => 'tes-mailer-prefs-form',
				'name'    => true,
				'topics'  => true,
			)
		);
		return '<div class="tes-mailer-prefs tes-mailer-prefs--public">' . $out . '</div>';
	}

	private static function prefs_html( $sub, $notice ) {
		if ( ! $sub ) {
			return '<p class="mt-3">This link is broken or expired. Use the "Email preferences" link at the bottom of any recent email from us.</p>';
		}
		$want_unsub = ( $_GET['do'] ?? '' ) === 'unsubscribe'; // phpcs:ignore WordPress.Security.NonceVerification
		$any_on     = false;
		foreach ( array_keys( Subscribers::TOPICS ) as $key ) {
			$any_on = $any_on || Subscribers::wants( $sub, $key );
		}

		$out = '<p class="tes-mailer-prefs-intro mt-3">Choose the emails you want from The EPIC Storm. Check a box to get that email. Uncheck a box to stop it.</p>';
		$out .= '<p>Your email address: <strong>' . esc_html( $sub->email ) . '</strong></p>';
		if ( $notice ) {
			$out .= '<p class="tes-mailer-notice" role="status">' . esc_html( $notice ) . '</p>';
		} elseif ( ! $any_on ) {
			$out .= '<p class="tes-mailer-notice">You are unsubscribed from all emails. Check the emails you want, then select Save Preferences.</p>';
		} elseif ( $want_unsub ) {
			$out .= '<p class="tes-mailer-notice">Sorry to see you go! To stop every email, use Unsubscribe from All below. To get fewer emails, uncheck only the ones you do not want and select Save Preferences.</p>';
		}

		$nonce = wp_nonce_field( 'tes_prefs_' . $sub->id, '_tes_prefs', false, false );

		// Unsubscribe-all form. People who came from an email's "Unsubscribe" link see it first.
		$unsub = '';
		if ( $any_on ) {
			$unsub .= '<section class="tes-mailer-prefs-unsub" aria-labelledby="tes-prefs-unsub-title">';
			$unsub .= '<h2 id="tes-prefs-unsub-title" class="font-title-stack color-primary-1 text-uppercase">Unsubscribe from All</h2>';
			$unsub .= '<p class="color-secondary-1 reverse">This stops every email on this page. Order receipts still arrive.</p>';
			$unsub .= '<form method="post" class="tes-mailer-prefs-form">' . $nonce;
			$unsub .= '<label for="tes-unsub-reason" class="tes-mailer-label">Why are you leaving? (optional)</label>';
			$unsub .= '<select id="tes-unsub-reason" name="reason" class="tes-mailer-input tes-select"><option value="">Choose a reason</option><option>Too many emails</option><option>Not interested anymore</option><option>I never signed up</option><option>Other</option></select>';
			$unsub .= '<button type="submit" name="tes_action" value="unsubscribe" class="btn tes-mailer-btn tes-mailer-btn--danger bg-color-primary-1 color-white font-header-stack text-uppercase mt-3">Unsubscribe from All</button>';
			$unsub .= '</form></section>';
		}

		// Topic checkboxes, one group per fieldset.
		$groups = array(
			'news'   => array( 'News from The EPIC Storm', '' ),
			'orders' => array( 'About Your Orders', 'Order receipts, download links, and account emails always arrive. You need them for your order.' ),
		);
		$form  = '<form method="post" class="tes-mailer-prefs-form tes-mailer-prefs" data-tes-prefs>' . $nonce;
		$form .= '<p class="tes-mailer-prefs-all" data-tes-prefs-all-wrap hidden><input type="checkbox" id="tes-prefs-all" class="tes-mailer-check" data-tes-prefs-all> <label for="tes-prefs-all" class="tes-mailer-pref-label">All emails</label></p>';
		foreach ( $groups as $group => $g ) {
			$form .= '<fieldset class="tes-mailer-prefs-group"><legend><h2 class="font-title-stack color-primary-1 text-uppercase mb-0">' . esc_html( $g[0] ) . '</h2></legend>';
			if ( $g[1] ) {
				$form .= '<p class="tes-mailer-pref-desc color-secondary-1 reverse">' . esc_html( $g[1] ) . '</p>';
			}
			$form .= '<ul class="tes-mailer-pref-list">';
			foreach ( Subscribers::TOPICS as $key => $t ) {
				if ( $group !== $t['group'] ) {
					continue;
				}
				$id    = 'tes-pref-' . str_replace( '_', '-', $key );
				$form .= '<li class="tes-mailer-pref">';
				$form .= '<input type="checkbox" class="tes-mailer-check" id="' . esc_attr( $id ) . '" name="topics[]" value="' . esc_attr( $key ) . '" aria-describedby="' . esc_attr( $id ) . '-desc"' . checked( Subscribers::wants( $sub, $key ), true, false ) . '>';
				$form .= '<span class="tes-mailer-pref-text"><label for="' . esc_attr( $id ) . '" class="tes-mailer-pref-label">' . esc_html( $t['label'] ) . '</label>';
				$form .= '<span id="' . esc_attr( $id ) . '-desc" class="tes-mailer-pref-desc d-block color-secondary-1 reverse">' . esc_html( $t['desc'] ) . '</span></span>';
				$form .= '</li>';
			}
			$form .= '</ul></fieldset>';
		}
		$form .= '<button type="submit" name="tes_action" value="save" class="btn tes-mailer-btn bg-color-tertiary-1 color-white font-header-stack text-uppercase">Save Preferences</button>';
		$form .= '</form>';

		return $out . ( $want_unsub ? $unsub . $form : $form . $unsub );
	}
}
