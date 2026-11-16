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

if ( ! function_exists( 'tes_mailer_sale_window' ) ) {
	/**
	 * The yearly Black Friday & Holiday Sale window, in Eastern time:
	 * from 12:00am on Black Friday to 12:00am on January 1 (the sale runs through Dec 31).
	 * The theme banner uses this, so the dates move with Black Friday every year.
	 *
	 * @param int|null $year Sale year. Default: this year.
	 * @return array{start:DateTimeImmutable,end:DateTimeImmutable}
	 */
	function tes_mailer_sale_window( $year = null ) {
		$year = $year ? (int) $year : (int) wp_date( 'Y' );
		return array(
			'start' => TES_Mailer\Generator::black_friday( $year ),
			'end'   => new DateTimeImmutable( ( $year + 1 ) . '-01-01 00:00:00', new DateTimeZone( 'America/New_York' ) ),
		);
	}
}
