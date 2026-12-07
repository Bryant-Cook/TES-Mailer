<?php
/**
 * Mac push notifications.
 *
 * Appends one line to a queue file outside the web root. The Mac script
 * ~/bin/YouTube/poll_yt_notifications.sh reads the file every 5 minutes
 * and shows each line under the title "TES Mailer". A click opens the line's link:
 * the line is "message<TAB>link". Lines without a link open the Campaigns page.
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

	/** WP Admin edit page of one campaign. */
	public static function edit_url( $id ) {
		return admin_url( 'admin.php?page=tes-mailer-campaigns&action=edit&id=' . (int) $id );
	}

	/**
	 * @param string $message Notification text.
	 * @param string $url     Optional link that a click on the notification opens.
	 */
	public static function push( $message, $url = '' ) {
		// The Mac side can fall back to an AppleScript string, so strip quotes and backslashes. Tabs separate the link.
		$line = trim( preg_replace( '/[\r\n\t"\\\\`$]+/', ' ', wp_strip_all_tags( (string) $message ) ) );
		if ( '' === $line ) {
			return;
		}
		$url = esc_url_raw( (string) $url );
		if ( '' !== $url ) {
			$line .= "\t" . $url;
		}
		self::ensure_dir();
		@file_put_contents( self::file(), $line . "\n", FILE_APPEND | LOCK_EX ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
	}
}
