<?php
/**
 * Email thumbnails: the YouTube thumbnail with a YouTube-style play button drawn on top,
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
		$file = $dir . '/' . sanitize_file_name( $video_id ) . '-yt.jpg';
		$url  = trailingslashit( $up['baseurl'] ) . 'tes-mailer/thumbs/' . sanitize_file_name( $video_id ) . '-yt.jpg';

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

		self::draw_youtube_play( $img );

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
	public static function email_image( $src_url, $width = 600, $square = false ) {
		if ( ! $src_url || ! function_exists( 'imagecreatefromstring' ) ) {
			return $src_url;
		}
		$up   = wp_upload_dir();
		$name = md5( $src_url . '|' . $width . ( $square ? '|sq2' : '' ) ) . '.jpg';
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
		$sw = imagesx( $src );
		$sh = imagesy( $src );
		$sx = 0;
		$sy = 0;
		if ( $square ) {
			// Center-crop to a square so every card in a row is the same size.
			$side = min( $sw, $sh );
			$sx   = (int) ( ( $sw - $side ) / 2 );
			$sy   = (int) ( ( $sh - $side ) / 2 );
			$sw   = $side;
			$sh   = $side;
		}
		// Squares always come out at exactly $width so every card matches. Others never upscale.
		$w   = $square ? $width : min( $width, $sw );
		$h   = (int) round( $sh * $w / $sw );
		$img = imagecreatetruecolor( $w, $h );
		imagefill( $img, 0, 0, imagecolorallocate( $img, 255, 255, 255 ) );
		imagecopyresampled( $img, $src, 0, 0, $sx, $sy, $w, $h, $sw, $sh );
		wp_mkdir_p( dirname( $file ) );
		imagejpeg( $img, $file, 85 );
		imagedestroy( $img );
		imagedestroy( $src );
		return $url;
	}

	/** YouTube-style play button: red rounded rectangle, white triangle. Drawn at 4x for smooth edges. */
	private static function draw_youtube_play( $img ) {
		$w  = 136;
		$h  = 96;
		$k  = 4;
		$bw = $w * $k;
		$bh = $h * $k;
		$r  = (int) ( $bh * 0.28 ); // Corner radius.
		$b  = imagecreatetruecolor( $bw, $bh );
		imagesavealpha( $b, true );
		imagealphablending( $b, false );
		imagefill( $b, 0, 0, imagecolorallocatealpha( $b, 0, 0, 0, 127 ) );
		imagealphablending( $b, true );

		$red = imagecolorallocate( $b, 255, 0, 0 );
		imagefilledrectangle( $b, $r, 0, $bw - $r - 1, $bh - 1, $red );
		imagefilledrectangle( $b, 0, $r, $bw - 1, $bh - $r - 1, $red );
		foreach ( array( array( $r, $r ), array( $bw - $r - 1, $r ), array( $r, $bh - $r - 1 ), array( $bw - $r - 1, $bh - $r - 1 ) ) as $c ) {
			imagefilledellipse( $b, $c[0], $c[1], $r * 2, $r * 2, $red );
		}
		$cx = $bw / 2 + $bw * 0.02;
		$cy = $bh / 2;
		$t  = $bh * 0.22;
		imagefilledpolygon(
			$b,
			array( (int) ( $cx - $t * 0.85 ), (int) ( $cy - $t ), (int) ( $cx - $t * 0.85 ), (int) ( $cy + $t ), (int) ( $cx + $t * 0.9 ), (int) $cy ),
			imagecolorallocate( $b, 255, 255, 255 )
		);

		$small = imagecreatetruecolor( $w, $h );
		imagesavealpha( $small, true );
		imagealphablending( $small, false );
		imagefill( $small, 0, 0, imagecolorallocatealpha( $small, 0, 0, 0, 127 ) );
		imagecopyresampled( $small, $b, 0, 0, 0, 0, $w, $h, $bw, $bh );

		imagealphablending( $img, true );
		imagecopy( $img, $small, (int) ( ( self::W - $w ) / 2 ), (int) ( ( self::H - $h ) / 2 ), 0, 0, $w, $h );
		imagedestroy( $b );
		imagedestroy( $small );
	}
}
