<?php
/**
 * WooCommerce email header, replaced by TES Mailer so order emails match the newsletter.
 *
 * Keeps WooCommerce's #body_content and #body_content_inner IDs, because
 * WooCommerce's content templates and our stylesheet target them.
 *
 * @var string $email_heading
 */

defined( 'ABSPATH' ) || exit;

use TES_Mailer\Templates;

echo Templates::open( array( 'title' => $email_heading ?? get_bloginfo( 'name' ) ) ); // phpcs:ignore WordPress.Security.EscapeOutput
?>
<tr>
	<td id="body_content" class="px" valign="top" style="padding:32px 32px 16px;background:<?php echo esc_attr( Templates::PANEL ); ?>;">
		<h1><?php echo esc_html( $email_heading ?? '' ); ?></h1>
		<div id="body_content_inner">
