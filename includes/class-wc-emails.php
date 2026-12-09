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

	/** @var bool True while rendering order details inside an admin email ($sent_to_admin = true). */
	private static $in_admin_email = false;

	/** @var array<string, array{fee:float, net:float}> PayPal fee breakdown keyed by PayPal order ID from the live capture HTTP response. */
	private static $paypal_captures = array();

	/** @var array<string, array{fee:float, net:float}> WooPayments fee breakdown keyed by payment intent ID from the live intent HTTP response. */
	private static $wcpay_captures = array();

	public static function hooks() {
		add_filter( 'woocommerce_locate_template', array( __CLASS__, 'locate' ), 20, 2 );
		add_filter( 'woocommerce_email_styles', array( __CLASS__, 'styles' ), 99 );
		// After WooCommerce inlines the CSS: add the light-mode classes and Gmail fixes (dark is the default).
		add_filter( 'woocommerce_mail_content', array( __CLASS__, 'finish' ), 99 );
		add_filter( 'http_response', array( __CLASS__, 'capture_paypal_breakdown' ), 10, 3 );
		add_filter( 'http_response', array( __CLASS__, 'capture_wcpay_breakdown' ), 10, 3 );
		add_action( 'woocommerce_email_order_details', array( __CLASS__, 'before_order_details' ), 5, 2 );
		add_action( 'woocommerce_email_order_details', array( __CLASS__, 'after_order_details' ), 15 );
		add_filter( 'woocommerce_get_order_item_totals', array( __CLASS__, 'admin_order_totals' ), 20, 2 );
		add_filter( 'woocommerce_order_item_class', array( __CLASS__, 'note_row_class' ), 10, 3 );
	}

	/**
	 * Tag an item row whose purchase note prints below it (same test as WooCommerce's
	 * email-order-items.php), so the row line sits under the note, not between the two.
	 */
	public static function note_row_class( $class, $item, $order ) {
		if ( self::$in_admin_email || ! $order instanceof \WC_Order || ! $order->is_paid() || ! is_callable( array( $item, 'get_product' ) ) ) {
			return $class;
		}
		$product = $item->get_product();
		return ( $product && $product->get_purchase_note() ) ? $class . ' has-note' : $class;
	}

	/**
	 * PayPal calls $wc_order->payment_complete() (which sends the admin New Order email)
	 * one line before saving _ppcp_paypal_fees to postmeta. Sniff the PayPal order HTTP
	 * response (capture, order fetch, or vaulted create-and-capture) so the exact fee and
	 * net payout are already in memory when the admin email renders.
	 */
	public static function capture_paypal_breakdown( $response, $parsed_args, $url ) {
		if ( ! is_string( $url ) || ! preg_match( '#/v2/checkout/orders(?:/([A-Z0-9]+)(?:/capture)?)?(?:\?|$)#i', $url, $m ) ) {
			return $response;
		}
		$code = (int) wp_remote_retrieve_response_code( $response );
		if ( $code < 200 || $code >= 300 ) {
			return $response;
		}
		$body = json_decode( (string) wp_remote_retrieve_body( $response ), true );
		if ( ! is_array( $body ) ) {
			return $response;
		}
		$order_id = ! empty( $m[1] ) ? $m[1] : (string) ( $body['id'] ?? '' );
		$bd       = $body['purchase_units'][0]['payments']['captures'][0]['seller_receivable_breakdown'] ?? null;
		if ( $order_id && is_array( $bd ) && isset( $bd['paypal_fee']['value'], $bd['net_amount']['value'] ) ) {
			self::$paypal_captures[ $order_id ] = array(
				'fee' => (float) $bd['paypal_fee']['value'],
				'net' => (float) $bd['net_amount']['value'],
			);
		}
		return $response;
	}

	/**
	 * WooPayments (credit and debit cards) has the same timing problem: it calls
	 * update_order_status_from_intent() (which sends the admin New Order email) one line
	 * before attach_transaction_fee_to_order() saves _wcpay_transaction_fee and _wcpay_net.
	 * The intent response from the WooPayments server already holds the charge and its fee,
	 * so keep the fee and net payout in memory for the admin email.
	 */
	public static function capture_wcpay_breakdown( $response, $parsed_args, $url ) {
		if ( ! is_string( $url ) || false === strpos( $url, '/wcpay/intentions' ) ) {
			return $response;
		}
		$code = (int) wp_remote_retrieve_response_code( $response );
		if ( $code < 200 || $code >= 300 ) {
			return $response;
		}
		$body = json_decode( (string) wp_remote_retrieve_body( $response ), true );
		if ( ! is_array( $body ) || ! isset( $body['id'] ) || 0 !== strpos( (string) $body['id'], 'pi_' ) || empty( $body['charges']['data'] ) || ! is_array( $body['charges']['data'] ) ) {
			return $response;
		}
		$charge = end( $body['charges']['data'] );
		if ( ! is_array( $charge ) || empty( $charge['captured'] ) ) {
			return $response;
		}
		$currency = (string) ( $charge['currency'] ?? $body['currency'] ?? 'usd' );
		$totals   = $charge['fee_breakdown_v1']['totals'] ?? null;
		if ( isset( $totals['fee']['amount'] ) ) {
			$fee = self::stripe_amount( $totals['fee']['amount'], $totals['fee']['currency'] ?? $currency );
			$net = isset( $totals['net']['amount'] ) ? self::stripe_amount( $totals['net']['amount'], $totals['net']['currency'] ?? $currency ) : null;
		} elseif ( isset( $charge['application_fee_amount'] ) ) {
			$fee = self::stripe_amount( $charge['application_fee_amount'], $currency );
			$net = null;
		} else {
			return $response;
		}
		if ( null === $net && isset( $charge['amount'] ) ) {
			$net = round( self::stripe_amount( $charge['amount'], $currency ) - $fee, 2 );
		}
		if ( null !== $net ) {
			self::$wcpay_captures[ (string) $body['id'] ] = array( 'fee' => $fee, 'net' => $net );
		}
		return $response;
	}

	/** Stripe amounts are in the smallest currency unit (cents). WooPayments knows the zero-decimal currencies. */
	private static function stripe_amount( $amount, $currency ) {
		if ( class_exists( '\WC_Payments_Utils' ) && is_callable( array( '\WC_Payments_Utils', 'interpret_stripe_amount' ) ) ) {
			return (float) \WC_Payments_Utils::interpret_stripe_amount( (int) $amount, strtolower( (string) $currency ) );
		}
		return round( (int) $amount / 100, 2 );
	}

	public static function before_order_details( $order, $sent_to_admin ) {
		self::$in_admin_email = (bool) $sent_to_admin;
	}

	public static function after_order_details() {
		self::$in_admin_email = false;
	}

	/**
	 * Return array( 'fee' => float, 'net' => float ) for a PayPal or Credit Card order, or null.
	 */
	public static function fee_and_net( $order ) {
		if ( ! $order instanceof \WC_Order ) {
			return null;
		}
		$total = (float) $order->get_total();

		// 1. PayPal (woocommerce-paypal-payments).
		$pp_fees = $order->get_meta( '_ppcp_paypal_fees', true );
		if ( is_array( $pp_fees ) && isset( $pp_fees['paypal_fee']['value'] ) ) {
			$fee = (float) $pp_fees['paypal_fee']['value'];
			$net = isset( $pp_fees['net_amount']['value'] ) ? (float) $pp_fees['net_amount']['value'] : round( $total - $fee, 2 );
			return array( 'fee' => $fee, 'net' => $net );
		}
		$pp_fee_str = $order->get_meta( 'PayPal Transaction Fee', true );
		if ( '' !== (string) $pp_fee_str && is_numeric( $pp_fee_str ) ) {
			$fee = (float) $pp_fee_str;
			return array( 'fee' => $fee, 'net' => round( $total - $fee, 2 ) );
		}
		$pp_order_id = (string) $order->get_meta( '_ppcp_paypal_order_id', true );
		if ( $pp_order_id && isset( self::$paypal_captures[ $pp_order_id ] ) ) {
			return self::$paypal_captures[ $pp_order_id ];
		}

		// 2. WooPayments / Stripe credit & debit cards.
		$wcpay_fee = $order->get_meta( '_wcpay_transaction_fee', true );
		$wcpay_net = $order->get_meta( '_wcpay_net', true );
		if ( '' !== (string) $wcpay_fee && is_numeric( $wcpay_fee ) ) {
			$fee = (float) $wcpay_fee;
			$net = ( '' !== (string) $wcpay_net && is_numeric( $wcpay_net ) ) ? (float) $wcpay_net : round( $total - $fee, 2 );
			return array( 'fee' => $fee, 'net' => $net );
		}
		$intent_id = (string) $order->get_meta( '_intent_id', true );
		if ( $intent_id && isset( self::$wcpay_captures[ $intent_id ] ) ) {
			return self::$wcpay_captures[ $intent_id ];
		}
		$stripe_fee = $order->get_meta( '_stripe_fee', true );
		$stripe_net = $order->get_meta( '_stripe_net', true );
		if ( '' !== (string) $stripe_fee && is_numeric( $stripe_fee ) ) {
			$fee = (float) $stripe_fee;
			$net = ( '' !== (string) $stripe_net && is_numeric( $stripe_net ) ) ? (float) $stripe_net : round( $total - $fee, 2 );
			return array( 'fee' => $fee, 'net' => $net );
		}

		return null;
	}

	/** Add Processing fee, Shipping label cost, and Net payout rows to the order totals table in admin emails only. */
	public static function admin_order_totals( $total_rows, $order ) {
		if ( ! self::$in_admin_email || ! is_array( $total_rows ) || ! $order instanceof \WC_Order ) {
			return $total_rows;
		}
		$fn        = self::fee_and_net( $order );
		$ship_cost = ( 'purchased' === (string) $order->get_meta( '_tes_ship_status', true ) )
			? (float) $order->get_meta( '_tes_ship_cost', true )
			: 0.0;
		$ship_drop = (string) $order->get_meta( '_tes_ship_dropoff', true );

		if ( ! $fn && $ship_cost <= 0 ) {
			return $total_rows;
		}

		$currency = array( 'currency' => $order->get_currency() );
		$net      = $fn ? (float) $fn['net'] : (float) $order->get_total();

		if ( $fn ) {
			$total_rows['tes_processing_fee'] = array(
				'label' => 'Processing fee:',
				'value' => '-' . wc_price( $fn['fee'], $currency ),
			);
		}
		if ( $ship_cost > 0 ) {
			$net = round( $net - $ship_cost, 2 );
			$total_rows['tes_shipping_label'] = array(
				'label' => 'Shipping label' . ( $ship_drop ? ' (' . esc_html( $ship_drop ) . ')' : '' ) . ':',
				'value' => '-' . wc_price( $ship_cost, $currency ),
			);
		}
		$total_rows['tes_net_payout'] = array(
			'label' => $ship_cost > 0 ? 'Net after fees &amp; shipping:' : 'Net payout:',
			'value' => '<strong>' . wc_price( $net, $currency ) . '</strong>',
		);
		return $total_rows;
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

	/** Last step on the inlined order email: one link color, then the light-mode and Gmail fixes. */
	public static function finish( $html ) {
		return Templates::color_modes( self::link_color( self::split_address_name( $html ) ) );
	}

	/**
	 * Gmail turns a postal address into a Google Maps link. WooCommerce prints the
	 * customer name as the first line of the same <address> block, so Gmail puts the
	 * name inside that link too. Move the name into its own block above the street
	 * lines, so only the address can be linked.
	 */
	private static function split_address_name( $html ) {
		return preg_replace_callback(
			'/(<address\b[^>]*>)\s*([^<]+?)\s*<br\s*\/?>\s*/i',
			function ( $m ) {
				return $m[1] . '<div class="address-name" style="font-weight:bold;color:' . Templates::HEAD . ';margin:0 0 4px;">' . $m[2] . '</div>';
			},
			$html
		);
	}

	/**
	 * Text links are red and underlined, like the other emails. Red text stays outside the
	 * Gmail blend layers, so the Gmail app keeps it red.
	 * Buttons (block links or class "button") keep their own colors.
	 */
	private static function link_color( $html ) {
		return preg_replace_callback(
			'/<a\b[^>]*>/i',
			function ( $m ) {
				$tag = $m[0];
				if ( preg_match( '/display:\s*block|class="[^"]*\bbutton\b/i', $tag ) ) {
					return $tag;
				}
				// Gray links (the footer address, email addresses) already work in every app.
				if ( preg_match( '/[";\s]color:\s*#([0-9a-f]{6}|[0-9a-f]{3})\b/i', $tag, $cm ) ) {
					$h   = strlen( $cm[1] ) === 3 ? preg_replace( '/(.)/', '$1$1', $cm[1] ) : $cm[1];
					$rgb = array( hexdec( substr( $h, 0, 2 ) ), hexdec( substr( $h, 2, 2 ) ), hexdec( substr( $h, 4, 2 ) ) );
					if ( max( $rgb ) - min( $rgb ) <= 12 ) {
						return $tag;
					}
				}
				$want = 'color:' . Templates::RED_TXT . ';text-decoration:underline;';
				if ( preg_match( '/\sstyle="([^"]*)"/i', $tag, $sm ) ) {
					$style = preg_replace( '/(^|;)\s*(color|text-decoration)\s*:[^;]*/i', '$1', $sm[1] );
					$style = trim( preg_replace( '/;{2,}/', ';', $style ), '; ' );
					return str_replace( $sm[0], ' style="' . ( $style ? $style . ';' : '' ) . $want . '"', $tag );
				}
				return preg_replace( '/^<a\b/i', '<a style="' . $want . '"', $tag );
			},
			$html
		);
	}

	public static function styles() {
		$t = Templates::class;
		return '
		body { margin:0; padding:0; background:' . $t::BG . '; }
		#body_content, #body_content td, #body_content p, #body_content div, #body_content li, #body_content span, #body_content th {
			font-family:' . $t::F_BODY . '; font-size:15px; line-height:24px; color:' . $t::TEXT . ';
		}
		#body_content p { margin:0 0 16px; }
		#body_content a, a { color:' . $t::RED_TXT . '; text-decoration:underline; }
		#body_content h1 { font-family:' . $t::F_HEAD . '; font-weight:900; font-size:30px; line-height:36px; color:' . $t::RED_TXT . '; text-transform:uppercase; margin:0 0 16px; }
		#body_content h2, #body_content h2 a { font-family:' . $t::F_HEAD . '; font-weight:900; font-size:20px; line-height:26px; color:' . $t::HEAD . '; margin:24px 0 12px; text-decoration:none; }
		#body_content h3 { font-family:' . $t::F_LABEL . '; font-weight:700; font-size:19px; letter-spacing:2px; color:' . $t::RED_TXT . '; margin:20px 0 8px; text-transform:uppercase; }
		#body_content h3.wc-product-name { font-family:' . $t::F_BODY . '; font-size:15px; font-weight:bold; letter-spacing:0; line-height:22px; color:' . $t::HEAD . '; text-transform:none; margin:0; }
		/* No gray borders: the Gmail apps flip them to white in dark mode. A locked background
		   (Templates::color_modes) stays dark, so the header band and lines are backgrounds. */
		#body_content table.td, #body_content .email-order-details { width:100%; background:' . $t::CARD . '; border:0 !important; border-collapse:collapse; border-radius:8px; }
		#body_content .td, #body_content th.td, #body_content td.td { color:' . $t::TEXT . '; border:0 !important; padding:12px; vertical-align:middle; }
		#body_content th.td, #body_content td.td { background-image:linear-gradient(' . $t::LINE . ',' . $t::LINE . '); background-size:100% 1px; background-position:0 100%; background-repeat:no-repeat; }
		#body_content tr.has-note td, #body_content tr.has-note td.td { background-image:none; }
		#body_content tr.has-note + tr td { padding:0 12px 14px; background-image:linear-gradient(' . $t::LINE . ',' . $t::LINE . '); background-size:100% 1px; background-position:0 100%; background-repeat:no-repeat; }
		#body_content thead th.td, #body_content thead td.td { background:' . $t::LINE . '; background-image:linear-gradient(' . $t::LINE . ',' . $t::LINE . '); background-size:auto; }
		#body_content th, #body_content tfoot th { color:' . $t::HEAD . '; font-weight:bold; text-align:left; }
		#body_content .order-totals-total th, #body_content .order-totals-total td, #body_content .order-totals-total .woocommerce-Price-amount { font-size:18px; color:' . $t::HEAD . '; font-weight:bold; }
		#body_content .wc-item-meta, #body_content .wc-item-meta p, #body_content .order-item-data, #body_content small { color:' . $t::MUTED . '; font-size:13px; line-height:20px; }
		#body_content .address, #body_content address { color:' . $t::TEXT . '; background:' . $t::CARD . '; border:0 !important; border-radius:8px; padding:14px; font-style:normal; }
		#body_content .address-title, #body_content .email-order-detail-heading { color:' . $t::HEAD . '; }
		#body_content .text, #body_content .email-introduction, #body_content .email-additional-content { color:' . $t::TEXT . '; }
		#body_content .email-order-item-meta, #body_content .order-item-meta { color:' . $t::MUTED . '; }
		#body_content img { border:none; border-radius:6px; height:auto; max-width:100%; }
		#body_content .button, #body_content a.button, #body_content .email-button { display:inline-block; background:' . $t::BLUE . '; color:#ffffff; border-radius:6px; padding:12px 22px; font-family:' . $t::F_HEAD . '; font-weight:900; font-size:14px; letter-spacing:.5px; text-decoration:none; text-transform:uppercase; }
		#body_content .woocommerce-Price-amount { color:' . $t::TEXT . '; }
		#body_content hr { border:0 !important; height:1px; background:' . $t::LINE . '; }
		@media only screen and (max-width:620px) {
			.td { padding:8px 6px !important; font-size:14px !important; }
			.button, .email-button { padding:10px 10px !important; font-size:12px !important; }
		}
		';
	}
}
