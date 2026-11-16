<?php
/**
 * Email thumbnails: the YouTube thumbnail with a white chevron drawn on top,
 * saved to uploads/tes-mailer/thumbs/ so the email does not depend on YouTube.
 */

namespace TES_Mailer;

defined( 'ABSPATH' ) || exit;

class Thumbs {

	const W = 1200;
	const H = 675;

	public static function make( $video_id, $src_url ) {
		if ( ! $src_url || ! function_exists( 'imagecreatefromstring' ) ) {
			return $src_url;
		}
		$up   = wp_upload_dir();
		$dir  = trailingslashit( $up['basedir'] ) . 'tes-mailer/thumbs';
		$file = $dir . '/' . sanitize_file_name( $video_id ) . '-c.jpg';
		$url  = trailingslashit( $up['baseurl'] ) . 'tes-mailer/thumbs/' . sanitize_file_name( $video_id ) . '-c.jpg';

		if ( file_exists( $file ) && filemtime( $file ) > time() - 7 * DAY_IN_SECONDS ) {
			return $url;
		}
		$res = wp_remote_get( $src_url, array( 'timeout' => 20 ) );
		if ( is_wp_error( $res ) || 200 !== wp_remote_retrieve_response_code( $res ) ) {
			return $src_url;
		}
		$src = @imagecreatefromstring( wp_remote_retrieve_body( $res ) ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
		if ( ! $src ) {
			return $src_url;
		}

		// Cover-crop to 16:9.
		$sw    = imagesx( $src );
		$sh    = imagesy( $src );
		$scale = max( self::W / $sw, self::H / $sh );
		$cw    = (int) round( self::W / $scale );
		$ch    = (int) round( self::H / $scale );
		$img   = imagecreatetruecolor( self::W, self::H );
		imagecopyresampled( $img, $src, 0, 0, (int) ( ( $sw - $cw ) / 2 ), (int) ( ( $sh - $ch ) / 2 ), self::W, self::H, $cw, $ch );

		self::draw_chevron( $img );

		wp_mkdir_p( $dir );
		imagejpeg( $img, $file, 84 );
		imagedestroy( $img );
		imagedestroy( $src );
		return $url;
	}

	/**
	 * JPEG copy of a site image at a fixed width. Outlook cannot show WebP,
	 * and full-size product photos are too heavy for email.
	 */
	public static function email_image( $src_url, $width = 600 ) {
		if ( ! $src_url || ! function_exists( 'imagecreatefromstring' ) ) {
			return $src_url;
		}
		$up   = wp_upload_dir();
		$name = md5( $src_url . '|' . $width ) . '.jpg';
		$file = trailingslashit( $up['basedir'] ) . 'tes-mailer/img/' . $name;
		$url  = trailingslashit( $up['baseurl'] ) . 'tes-mailer/img/' . $name;
		if ( file_exists( $file ) ) {
			return $url;
		}

		// Read local uploads from disk; fetch anything else.
		$path = '';
		if ( 0 === strpos( $src_url, $up['baseurl'] ) ) {
			$path = $up['basedir'] . substr( $src_url, strlen( $up['baseurl'] ) );
		}
		$bytes = ( $path && is_readable( $path ) ) ? file_get_contents( $path ) : wp_remote_retrieve_body( wp_remote_get( $src_url, array( 'timeout' => 20 ) ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions
		$src   = $bytes ? @imagecreatefromstring( $bytes ) : false; // phpcs:ignore WordPress.PHP.NoSilencedErrors
		if ( ! $src ) {
			return $src_url;
		}
		$sw  = imagesx( $src );
		$sh  = imagesy( $src );
		$w   = min( $width, $sw );
		$h   = (int) round( $sh * $w / $sw );
		$img = imagecreatetruecolor( $w, $h );
		imagefill( $img, 0, 0, imagecolorallocate( $img, 255, 255, 255 ) );
		imagecopyresampled( $img, $src, 0, 0, 0, 0, $w, $h, $sw, $sh );
		wp_mkdir_p( dirname( $file ) );
		imagejpeg( $img, $file, 85 );
		imagedestroy( $img );
		imagedestroy( $src );
		return $url;
	}

	/** Soft dark circle with a plain white chevron, drawn at 4x and scaled down for smooth edges. */
	private static function draw_chevron( $img ) {
		$size = 132;
		$big  = $size * 4;
		$b    = imagecreatetruecolor( $big, $big );
		imagesavealpha( $b, true );
		imagealphablending( $b, false );
		imagefill( $b, 0, 0, imagecolorallocatealpha( $b, 0, 0, 0, 127 ) );
		imagealphablending( $b, true );

		imagefilledellipse( $b, $big / 2, $big / 2, $big - 4, $big - 4, imagecolorallocatealpha( $b, 0, 0, 0, 60 ) );

		// A ">" shape with flat ends. Units are relative to the circle center.
		$c = $big / 2 + $big * 0.03; // Nudge right so it looks centered.
		$u = $big * 0.20;
		$pts = array( array( -0.42, -1.0 ), array( -0.02, -1.0 ), array( 0.58, 0.0 ), array( -0.02, 1.0 ), array( -0.42, 1.0 ), array( 0.18, 0.0 ) );
		$poly = array();
		foreach ( $pts as $pt ) {
			$poly[] = (int) round( $c + $pt[0] * $u );
			$poly[] = (int) round( $big / 2 + $pt[1] * $u );
		}
		imagefilledpolygon( $b, $poly, imagecolorallocate( $b, 255, 255, 255 ) );

		$small = imagecreatetruecolor( $size, $size );
		imagesavealpha( $small, true );
		imagealphablending( $small, false );
		imagefill( $small, 0, 0, imagecolorallocatealpha( $small, 0, 0, 0, 127 ) );
		imagecopyresampled( $small, $b, 0, 0, 0, 0, $size, $size, $big, $big );

		imagealphablending( $img, true );
		imagecopy( $img, $small, (int) ( ( self::W - $size ) / 2 ), (int) ( ( self::H - $size ) / 2 ), 0, 0, $size, $size );
		imagedestroy( $b );
		imagedestroy( $small );
	}
}
