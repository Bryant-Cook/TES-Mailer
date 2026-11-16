<?php
/**
 * Mailchimp CSV import and subscriber CSV export.
 *
 * Mailchimp exports one CSV per status. Import rules:
 * - subscribed / nonsubscribed: add new addresses; never overwrite a local status.
 * - unsubscribed / cleaned: always win, so nobody who left gets mail again.
 */

namespace TES_Mailer;

defined( 'ABSPATH' ) || exit;

class Importer {

	/** Guess the status from a Mailchimp export file name. */
	public static function status_from_filename( $name ) {
		foreach ( array( 'unsubscribed', 'nonsubscribed', 'subscribed', 'cleaned' ) as $s ) {
			if ( false !== stripos( basename( $name ), $s . '_' ) || 0 === stripos( basename( $name ), $s ) ) {
				return $s;
			}
		}
		return '';
	}

	/** @return array{added:int, updated:int, skipped:int}|\WP_Error */
	public static function import( $path, $status ) {
		if ( ! in_array( $status, Subscribers::STATUSES, true ) ) {
			return new \WP_Error( 'status', 'Unknown status.' );
		}
		$fh = fopen( $path, 'r' ); // phpcs:ignore WordPress.WP.AlternativeFunctions
		if ( ! $fh ) {
			return new \WP_Error( 'file', 'Cannot read the file.' );
		}
		$head = fgetcsv( $fh, 0, ',', '"', '\\' );
		if ( ! $head ) {
			return new \WP_Error( 'file', 'The file is empty.' );
		}
		$head = array_map( static fn( $h ) => trim( preg_replace( '/^\xEF\xBB\xBF/', '', (string) $h ) ), $head );
		$col  = array_flip( $head );
		$get  = static function ( $row, $name ) use ( $col ) {
			return isset( $col[ $name ], $row[ $col[ $name ] ] ) ? trim( (string) $row[ $col[ $name ] ] ) : '';
		};
		if ( ! isset( $col['Email Address'] ) && ! isset( $col['email'] ) ) {
			return new \WP_Error( 'columns', 'No "Email Address" column found.' );
		}

		$wins = in_array( $status, array( 'unsubscribed', 'cleaned' ), true );
		$out  = array( 'added' => 0, 'updated' => 0, 'skipped' => 0 );
		while ( ( $row = fgetcsv( $fh, 0, ',', '"', '\\' ) ) !== false ) {
			$email = Subscribers::normalize( $get( $row, 'Email Address' ) ?: $get( $row, 'email' ) );
			if ( ! $email ) {
				++$out['skipped'];
				continue;
			}
			$optin = $get( $row, 'OPTIN_TIME' ) ?: $get( $row, 'CONFIRM_TIME' );
			$sub   = Subscribers::get_by_email( $email );
			if ( ! $sub ) {
				Subscribers::insert(
					$email,
					array(
						'first_name' => $get( $row, 'First Name' ),
						'last_name'  => $get( $row, 'Last Name' ),
						'status'     => $status,
						'source'     => 'mailchimp',
						'rating'     => (int) ( $get( $row, 'MEMBER_RATING' ) ?: 2 ),
						'created_at' => $optin && strtotime( $optin ) ? gmdate( 'Y-m-d H:i:s', strtotime( $optin . ' UTC' ) ) : DB::now(),
					)
				);
				++$out['added'];
			} elseif ( $wins && $sub->status !== $status ) {
				Subscribers::set_status( $sub->id, $status );
				++$out['updated'];
			} else {
				++$out['skipped'];
			}
		}
		fclose( $fh ); // phpcs:ignore WordPress.WP.AlternativeFunctions
		return $out;
	}

	/** Stream a CSV of subscribers to the browser. */
	public static function export( $status = '' ) {
		global $wpdb;
		$t    = DB::table( 'subscribers' );
		$rows = $status
			? $wpdb->get_results( $wpdb->prepare( "SELECT email, first_name, last_name, status, source, created_at, unsubscribed_at FROM {$t} WHERE status = %s ORDER BY id", $status ), ARRAY_A )
			: $wpdb->get_results( "SELECT email, first_name, last_name, status, source, created_at, unsubscribed_at FROM {$t} ORDER BY id", ARRAY_A );

		nocache_headers();
		header( 'Content-Type: text/csv; charset=utf-8' );
		header( 'Content-Disposition: attachment; filename=tes-subscribers-' . ( $status ? $status . '-' : '' ) . gmdate( 'Y-m-d' ) . '.csv' );
		$out = fopen( 'php://output', 'w' ); // phpcs:ignore WordPress.WP.AlternativeFunctions
		fputcsv( $out, array( 'email', 'first_name', 'last_name', 'status', 'source', 'created_at_utc', 'unsubscribed_at_utc' ), ',', '"', '\\' );
		foreach ( $rows as $r ) {
			fputcsv( $out, $r, ',', '"', '\\' );
		}
		fclose( $out ); // phpcs:ignore WordPress.WP.AlternativeFunctions
		exit;
	}
}
