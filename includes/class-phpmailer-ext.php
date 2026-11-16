<?php
/**
 * PHPMailer with raw (unencoded) headers.
 *
 * With the "mail" transport, PHPMailer encodes any header longer than about
 * 47 characters (RFC 2047). Gmail and Yahoo then cannot read
 * List-Unsubscribe, and the inbox unsubscribe button disappears. Raw headers
 * here are written as-is, folded at commas to stay under 78 characters a line.
 */

namespace TES_Mailer;

defined( 'ABSPATH' ) || exit;

class PHPMailer_Ext extends \PHPMailer\PHPMailer\PHPMailer {

	/** @var array<int, array{0:string,1:string}> */
	protected $raw_headers = array();

	public function addRawHeader( $name, $value ) {
		// Reject anything that could inject extra headers.
		$name  = preg_replace( '/[^A-Za-z0-9-]/', '', $name );
		$value = str_replace( array( "\r", "\n" ), '', $value );
		$this->raw_headers[] = array( $name, $value );
	}

	public function createHeader() {
		$header = parent::createHeader();
		foreach ( $this->raw_headers as $h ) {
			$value   = implode( ',' . static::$LE . ' ', array_map( 'trim', explode( ',', $h[1] ) ) );
			$header .= $h[0] . ': ' . $value . static::$LE;
		}
		return $header;
	}

	/**
	 * PHPMailer signs an extra header only when it is in $CustomHeader.
	 * Add the raw headers there just for signing, then take them out again.
	 */
	public function DKIM_Add( $headers_line, $subject, $body ) { // phpcs:ignore WordPress.NamingConventions.ValidFunctionName
		$saved = $this->CustomHeader;
		foreach ( $this->raw_headers as $h ) {
			$this->CustomHeader[] = array( $h[0], $h[1] );
		}
		try {
			return parent::DKIM_Add( $headers_line, $subject, $body );
		} finally {
			$this->CustomHeader = $saved;
		}
	}
}
