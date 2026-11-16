<?php
/**
 * Mac push notifications.
 *
 * Appends one line to a queue file outside the web root. The Mac script
 * ~/bin/YouTube/poll_yt_notifications.sh reads the file every 5 minutes
 * and shows each line with osascript under the title "TES Mailer".
 */

namespace TES_Mailer;

defined( 'ABSPATH' ) || exit;

class Notify {

	public static function file() {
		return (string) Settings::get( 'notify_file' );
	}

	public static function ensure_dir() {
		$dir = dirname( self::file() );
		if ( $dir && ! is_dir( $dir ) ) {
			wp_mkdir_p( $dir );
		}
	}

	public static function push( $message ) {
		// The Mac side puts each line inside an AppleScript string, so strip quotes and backslashes.
		$line = trim( preg_replace( '/[\r\n"\\\\`$]+/', ' ', wp_strip_all_tags( (string) $message ) ) );
		if ( '' === $line ) {
			return;
		}
		self::ensure_dir();
		@file_put_contents( self::file(), $line . "\n", FILE_APPEND | LOCK_EX ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
	}
}
