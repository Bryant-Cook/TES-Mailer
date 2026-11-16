<?php
/**
 * Plugin Name: TES Mailer
 * Description: Self-hosted newsletter, subscriber manager, and WooCommerce email automations for The EPIC Storm. Sends from this server with DKIM signing. No third-party email service.
 * Version:     1.0.0
 * Author:      The EPIC Storm
 * Requires PHP: 8.1
 * Requires at least: 6.4
 * Text Domain: tes-mailer
 */

defined( 'ABSPATH' ) || exit;

define( 'TES_MAILER_VERSION', '1.0.0' );
define( 'TES_MAILER_FILE', __FILE__ );
define( 'TES_MAILER_DIR', plugin_dir_path( __FILE__ ) );
define( 'TES_MAILER_URL', plugin_dir_url( __FILE__ ) );

/**
 * Autoload TES_Mailer\Foo_Bar from includes/class-foo-bar.php.
 */
spl_autoload_register(
	static function ( $class ) {
		if ( 0 !== strpos( $class, 'TES_Mailer\\' ) ) {
			return;
		}
		$name = strtolower( str_replace( '_', '-', substr( $class, strlen( 'TES_Mailer\\' ) ) ) );
		$file = TES_MAILER_DIR . 'includes/class-' . $name . '.php';
		if ( is_readable( $file ) ) {
			require $file;
		}
	}
);

require_once TES_MAILER_DIR . 'includes/functions.php';

register_activation_hook( __FILE__, array( 'TES_Mailer\\Plugin', 'activate' ) );
register_deactivation_hook( __FILE__, array( 'TES_Mailer\\Plugin', 'deactivate' ) );
add_action( 'plugins_loaded', array( 'TES_Mailer\\Plugin', 'init' ) );
