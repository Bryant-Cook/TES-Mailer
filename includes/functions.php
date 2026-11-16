<?php
/**
 * Template functions for the theme.
 */

defined( 'ABSPATH' ) || exit;

if ( ! function_exists( 'tes_mailer_signup_form' ) ) {
	/**
	 * Print the newsletter signup form.
	 *
	 * @param array $args context (footer|page), button, id, name (bool: show first-name field).
	 */
	function tes_mailer_signup_form( $args = array() ) {
		echo TES_Mailer\Frontend::form( $args ); // phpcs:ignore WordPress.Security.EscapeOutput
	}
}
