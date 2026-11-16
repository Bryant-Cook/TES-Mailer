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

		$source = in_array( $req['source'], array( 'footer', 'popup', 'page' ), true ) ? $req['source'] : 'footer';
		$res    = Subscribers::subscribe(
			$email,
			array(
				'first_name' => sanitize_text_field( (string) $req['first_name'] ),
				'source'     => $source,
				'ip'         => Frontend::ip(),
				'user_id'    => get_current_user_id(),
			)
		);

		switch ( $res['result'] ) {
			case 'exists':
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
