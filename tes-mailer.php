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

/**
 * Write every PHP crash on the site to php_fatal.log beside the notification queue. PHP's own error
 * log is off here, so a crash left no record. ~/bin/failwatch on the Mac reads the file and shows a red card.
 */
register_shutdown_function(
	static function () {
		$e = error_get_last();
		if ( ! $e || ! in_array( $e['type'], array( E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR, E_USER_ERROR ), true ) ) {
			return;
		}
		try {
			$log  = dirname( TES_Mailer\Notify::file() ) . '/php_fatal.log';
			$page = PHP_SAPI === 'cli' ? 'a server job' : strtok( (string) ( $_SERVER['REQUEST_URI'] ?? '' ), '?' );
			$text = strtok( (string) $e['message'], "\n" ) . ' in ' . basename( $e['file'] ) . ':' . $e['line'] . ' on ' . $page;
			$flag = is_file( $log ) && filesize( $log ) > 1000000 ? LOCK_EX : FILE_APPEND | LOCK_EX;
			@file_put_contents( $log, '[' . gmdate( 'Y-m-d H:i:s' ) . '] PHP Fatal: ' . str_replace( ABSPATH, '', $text ) . "\n", $flag ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
		} catch ( \Throwable $t ) {
			return; // A logging problem must never add a second crash.
		}
	}
);

register_activation_hook( __FILE__, array( 'TES_Mailer\\Plugin', 'activate' ) );
register_deactivation_hook( __FILE__, array( 'TES_Mailer\\Plugin', 'deactivate' ) );
add_action( 'plugins_loaded', array( 'TES_Mailer\\Plugin', 'init' ) );
