<?php
/**
 * Public REST endpoints.
 *
 * These are public on purpose: signup forms sit on cached pages, so a nonce
 * would go stale. Turnstile, a honeypot, and a per-IP limit stop bots instead.
 */

namespace TES_Mailer;

defined( 'ABSPATH' ) || exit;

class Rest {

	public static function hooks() {
		add_action( 'rest_api_init', array( __CLASS__, 'routes' ) );
	}

	public static function routes() {
		register_rest_route(
			'tes-mailer/v1',
			'/subscribe',
			array(
				'methods'             => 'POST',
				'callback'            => array( __CLASS__, 'subscribe' ),
				'permission_callback' => '__return_true',
				'args'                => array(
					'email'      => array( 'type' => 'string', 'required' => true ),
					'first_name' => array( 'type' => 'string' ),
					'source'     => array( 'type' => 'string' ),
					'website'    => array( 'type' => 'string' ),
					'turnstile'  => array( 'type' => 'string' ),
					'topics'     => array( 'type' => array( 'array', 'null' ) ),
				),
			)
		);

		// RFC 8058 one-click unsubscribe. Gmail and Yahoo POST here from the inbox "Unsubscribe" button.
		register_rest_route(
			'tes-mailer/v1',
			'/unsubscribe',
			array(
				'methods'             => array( 'GET', 'POST' ),
				'callback'            => array( __CLASS__, 'unsubscribe' ),
				'permission_callback' => '__return_true',
			)
		);
	}

	private static function rate_limited() {
		$key  = 'tes_mailer_rl_' . md5( Frontend::ip() );
		$hits = (int) get_transient( $key );
		if ( $hits >= 6 ) {
			return true;
		}
		set_transient( $key, $hits + 1, HOUR_IN_SECONDS );
		return false;
	}

	public static function subscribe( \WP_REST_Request $req ) {
		$fail = static function ( $msg, $code = 400 ) {
			return new \WP_REST_Response( array( 'ok' => false, 'message' => $msg ), $code );
		};

		if ( '' !== trim( (string) $req['website'] ) ) {
			// Honeypot filled: pretend success so the bot moves on.
			return new \WP_REST_Response( array( 'ok' => true, 'message' => 'Thanks! Check your inbox.' ) );
		}
		$email = Subscribers::normalize( $req['email'] );
		if ( ! $email ) {
			return $fail( 'Please enter a valid email address.' );
		}
		if ( self::rate_limited() ) {
			return $fail( 'Too many attempts. Please try again in an hour.', 429 );
		}
		if ( ! Frontend::verify_turnstile( (string) $req['turnstile'] ) ) {
			return $fail( 'The spam check did not pass. Please try again.', 403 );
		}

		$source = in_array( $req['source'], array( 'footer', 'popup', 'page', 'prefs' ), true ) ? $req['source'] : 'footer';
		// Topics come only from the public preferences page. Only news topics can be picked there.
		$topics = null;
		if ( is_array( $req['topics'] ) ) {
			$news   = array_keys( array_filter( Subscribers::TOPICS, static fn( $t ) => 'news' === $t['group'] ) );
			$topics = array_values( array_intersect( array_map( 'sanitize_key', $req['topics'] ), $news ) );
			if ( ! $topics ) {
				return $fail( 'Check at least one email you want.' );
			}
		}
		$res    = Subscribers::subscribe(
			$email,
			array(
				'first_name' => sanitize_text_field( (string) $req['first_name'] ),
				'source'     => $source,
				'ip'         => Frontend::ip(),
				'user_id'    => get_current_user_id(),
			)
		);

		$sub = $res['subscriber'];
		if ( $sub && null !== $topics && 'exists' !== $res['result'] ) {
			// New or returning subscriber: save what they checked. Order emails they did not turn off stay on.
			$orders = array_filter( array_keys( Subscribers::TOPICS ), static fn( $k ) => 'orders' === Subscribers::TOPICS[ $k ]['group'] && Subscribers::wants( $sub, $k ) );
			Subscribers::save_prefs( $sub, array_merge( $topics, $orders ) );
		}

		switch ( $res['result'] ) {
			case 'exists':
				if ( null !== $topics ) {
					// Nobody proves they own an address by typing it, so mail the private link instead of saving.
					self::send_prefs_link( $sub );
					$msg = 'You are already on the list. We just emailed you a private link where you can change your emails.';
					break;
				}
				$msg = 'You are already on the list. Thanks for being here!';
				break;
			case 'resubscribed':
				$msg = 'Welcome back! You are subscribed again.';
				break;
			default:
				$msg = ( Settings::get( 'welcome_enabled' ) && ! Coupons::is_past_customer( $email ) ) ? 'You are in! Check your inbox for your 10% TES merch code.' : 'You are in! Thanks for subscribing.';
		}
		return new \WP_REST_Response( array( 'ok' => true, 'message' => $msg ) );
	}

	/** Queue the "your preferences link" email, at most once every 15 minutes per address. */
	private static function send_prefs_link( $sub ) {
		$key = 'tes_mailer_pl_' . md5( $sub->email );
		if ( get_transient( $key ) ) {
			return;
		}
		set_transient( $key, 1, 15 * MINUTE_IN_SECONDS );
		Queue::enqueue( 'prefs_link', $sub->email, array( 'subscriber_id' => $sub->id, 'priority' => 1 ) );
	}

	public static function unsubscribe( \WP_REST_Request $req ) {
		$sub = Subscribers::get_by_token( (string) $req['t'] );
		if ( 'GET' === $req->get_method() ) {
			// Link scanners open GET links, so GET never unsubscribes. Send people to the confirm page.
			$res = new \WP_REST_Response( null, 302 );
			$res->header( 'Location', $sub ? Subscribers::prefs_url( $sub, 'unsubscribe' ) : home_url( '/' ) );
			return $res;
		}
		if ( $sub && 'unsubscribed' !== $sub->status ) {
			Subscribers::unsubscribe( $sub, 'one-click' );
		}
		return new \WP_REST_Response( array( 'ok' => true ) );
	}
}
