<?php
/**
 * Gives WooCommerce emails (order receipts, shipping, refunds, account
 * emails) the same look as the newsletter: our header and footer
 * templates, plus our stylesheet in place of WooCommerce's.
 *
 * WooCommerce still writes the order details. Its CSS is inlined by
 * WooCommerce at send time, so these styles reach every email client.
 */

namespace TES_Mailer;

defined( 'ABSPATH' ) || exit;

class WC_Emails {

	const TEMPLATES = array( 'emails/email-header.php', 'emails/email-footer.php' );

	public static function hooks() {
		add_filter( 'woocommerce_locate_template', array( __CLASS__, 'locate' ), 20, 2 );
		add_filter( 'woocommerce_email_styles', array( __CLASS__, 'styles' ), 99 );
	}

	public static function locate( $template, $name ) {
		if ( in_array( $name, self::TEMPLATES, true ) ) {
			$ours = TES_MAILER_DIR . 'templates/woocommerce/' . $name;
			if ( file_exists( $ours ) ) {
				return $ours;
			}
		}
		return $template;
	}

	public static function styles() {
		$t = Templates::class;
		return '
		body { margin:0; padding:0; background:' . $t::BG . '; }
		#body_content, #body_content td, #body_content p, #body_content div, #body_content li, #body_content span, #body_content th {
			font-family:' . $t::F_BODY . '; font-size:15px; line-height:24px; color:' . $t::TEXT . ';
		}
		#body_content p { margin:0 0 16px; }
		#body_content a, a { color:' . $t::BLUE . '; text-decoration:underline; }
		#body_content h1 { font-family:' . $t::F_HEAD . '; font-weight:900; font-size:30px; line-height:36px; color:' . $t::RED_TXT . '; text-transform:uppercase; margin:0 0 16px; }
		#body_content h2, #body_content h2 a { font-family:' . $t::F_HEAD . '; font-weight:900; font-size:20px; line-height:26px; color:#ffffff; margin:24px 0 12px; text-decoration:none; }
		#body_content h3 { font-family:' . $t::F_LABEL . '; font-weight:700; font-size:19px; letter-spacing:2px; color:' . $t::RED_TXT . '; margin:20px 0 8px; text-transform:uppercase; }
		#body_content h3.wc-product-name { font-family:' . $t::F_BODY . '; font-size:15px; font-weight:bold; letter-spacing:0; line-height:22px; color:#ffffff; text-transform:none; margin:0; }
		#body_content table.td, #body_content .email-order-details { width:100%; background:' . $t::CARD . '; border:1px solid ' . $t::LINE . '; border-collapse:collapse; border-radius:8px; }
		#body_content .td, #body_content th.td, #body_content td.td { color:' . $t::TEXT . '; border:1px solid ' . $t::LINE . '; padding:12px; vertical-align:middle; }
		#body_content th, #body_content tfoot th { color:#ffffff; font-weight:bold; text-align:left; }
		#body_content .order-totals-total th, #body_content .order-totals-total td, #body_content .order-totals-total .woocommerce-Price-amount { font-size:18px; color:#ffffff; font-weight:bold; }
		#body_content .wc-item-meta, #body_content .wc-item-meta p, #body_content .order-item-data, #body_content small { color:' . $t::MUTED . '; font-size:13px; line-height:20px; }
		#body_content .address, #body_content address { color:' . $t::TEXT . '; background:' . $t::CARD . '; border:1px solid ' . $t::LINE . '; border-radius:8px; padding:14px; font-style:normal; }
		#body_content .address-title, #body_content .email-order-detail-heading { color:#ffffff; }
		#body_content .text, #body_content .email-introduction, #body_content .email-additional-content { color:' . $t::TEXT . '; }
		#body_content .email-order-item-meta, #body_content .order-item-meta { color:' . $t::MUTED . '; }
		#body_content img { border:none; border-radius:6px; height:auto; max-width:100%; }
		#body_content .button, #body_content a.button, #body_content .email-button { display:inline-block; background:' . $t::RED . '; color:#ffffff; border-radius:6px; padding:12px 22px; font-family:' . $t::F_HEAD . '; font-weight:900; font-size:14px; letter-spacing:.5px; text-decoration:none; text-transform:uppercase; }
		#body_content .woocommerce-Price-amount { color:' . $t::TEXT . '; }
		#body_content hr { border:0; border-top:1px solid ' . $t::LINE . '; }
		';
	}
}
