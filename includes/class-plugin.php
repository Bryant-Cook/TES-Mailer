<?php
/**
 * Bootstrap: wires every component to WordPress.
 */

namespace TES_Mailer;

defined( 'ABSPATH' ) || exit;

class Plugin {

	public static function init() {
		DB::maybe_upgrade();

		Mailer::hooks();
		Queue::hooks();
		Rest::hooks();
		Frontend::hooks();
		Reviews::hooks();
		Tracking::hooks();
		Recording::hooks();

		if ( class_exists( 'WooCommerce' ) ) {
			Coupons::hooks();
			Carts::hooks();
			Automations::hooks();
		}

		if ( is_admin() ) {
			Admin::hooks();
			Admin_Recording::hooks();
		}

		if ( defined( 'WP_CLI' ) && WP_CLI ) {
			\WP_CLI::add_command( 'tes-mailer', CLI::class );
		}
	}

	public static function activate() {
		DB::install();
		Dkim::ensure_key();
		Queue::schedule();
		Notify::ensure_dir();
	}

	public static function deactivate() {
		wp_clear_scheduled_hook( Queue::CRON_HOOK );
	}
}
