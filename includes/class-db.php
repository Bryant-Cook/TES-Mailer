<?php
/**
 * Database schema. Four tables: subscribers, campaigns, queue, carts.
 */

namespace TES_Mailer;

defined( 'ABSPATH' ) || exit;

class DB {

	const VERSION = '1.6.1';

	public static function table( $name ) {
		global $wpdb;
		return $wpdb->prefix . 'tes_mailer_' . $name;
	}

	public static function maybe_upgrade() {
		if ( get_option( 'tes_mailer_db_version' ) !== self::VERSION ) {
			self::install();
		}
	}

	public static function install() {
		global $wpdb;
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';

		$c    = $wpdb->get_charset_collate();
		$subs = self::table( 'subscribers' );
		$camp = self::table( 'campaigns' );
		$q    = self::table( 'queue' );
		$cart = self::table( 'carts' );

		// Status values: subscribed, unsubscribed, cleaned, nonsubscribed.
		// "nonsubscribed" = a buyer who never opted in. They get order-related emails only.
		// optouts = comma-separated email topics the person turned off (see Subscribers::TOPICS).
		// optins = comma-separated opt-in topics the person turned on (topics with 'optin' => true start off).
		// last_active_at = last open, click, signup, or preferences save.
		// inactive_at = set by the sunset rule (no activity in "sunset_days"). Campaigns skip these rows.
		// winback_at = when the "Still Want These?" email was last queued. winback_due = when to check for a click.
		dbDelta(
			"CREATE TABLE {$subs} (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			email varchar(190) NOT NULL,
			first_name varchar(100) NOT NULL DEFAULT '',
			last_name varchar(100) NOT NULL DEFAULT '',
			status varchar(20) NOT NULL DEFAULT 'subscribed',
			source varchar(40) NOT NULL DEFAULT '',
			token char(32) NOT NULL,
			rating tinyint(3) unsigned NOT NULL DEFAULT 2,
			bounces tinyint(3) unsigned NOT NULL DEFAULT 0,
			coupon_code varchar(40) NOT NULL DEFAULT '',
			optouts varchar(255) NOT NULL DEFAULT '',
			optins varchar(255) NOT NULL DEFAULT '',
			user_id bigint(20) unsigned NOT NULL DEFAULT 0,
			signup_ip varchar(45) NOT NULL DEFAULT '',
			created_at datetime NOT NULL,
			updated_at datetime NOT NULL,
			unsubscribed_at datetime DEFAULT NULL,
			last_sent_at datetime DEFAULT NULL,
			last_active_at datetime DEFAULT NULL,
			inactive_at datetime DEFAULT NULL,
			winback_at datetime DEFAULT NULL,
			winback_due datetime DEFAULT NULL,
			PRIMARY KEY  (id),
			UNIQUE KEY email (email),
			UNIQUE KEY token (token),
			KEY status (status)
			) {$c};"
		);

		// Status values: draft, review, scheduled, sending, paused, sent.
		dbDelta(
			"CREATE TABLE {$camp} (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			type varchar(30) NOT NULL DEFAULT 'newsletter',
			status varchar(20) NOT NULL DEFAULT 'draft',
			period varchar(20) NOT NULL DEFAULT '',
			subject varchar(255) NOT NULL DEFAULT '',
			preheader varchar(255) NOT NULL DEFAULT '',
			data longtext NULL,
			html longtext NULL,
			scheduled_at datetime DEFAULT NULL,
			started_at datetime DEFAULT NULL,
			finished_at datetime DEFAULT NULL,
			total int(10) unsigned NOT NULL DEFAULT 0,
			sent int(10) unsigned NOT NULL DEFAULT 0,
			failed int(10) unsigned NOT NULL DEFAULT 0,
			created_at datetime NOT NULL,
			updated_at datetime NOT NULL,
			PRIMARY KEY  (id),
			KEY status (status),
			KEY period (period)
			) {$c};"
		);

		// One row per email to send. ref_id = campaign ID, cart ID, or order ID, by kind.
		dbDelta(
			"CREATE TABLE {$q} (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			kind varchar(30) NOT NULL,
			ref_id bigint(20) unsigned NOT NULL DEFAULT 0,
			subscriber_id bigint(20) unsigned NOT NULL DEFAULT 0,
			email varchar(190) NOT NULL,
			priority tinyint(3) unsigned NOT NULL DEFAULT 5,
			payload longtext NULL,
			status varchar(20) NOT NULL DEFAULT 'queued',
			attempts tinyint(3) unsigned NOT NULL DEFAULT 0,
			error varchar(255) NOT NULL DEFAULT '',
			claim varchar(32) NOT NULL DEFAULT '',
			send_after datetime NOT NULL,
			sent_at datetime DEFAULT NULL,
			created_at datetime NOT NULL,
			PRIMARY KEY  (id),
			UNIQUE KEY kind_ref_email (kind,ref_id,email),
			KEY pick (status,priority,send_after),
			KEY sent_at (sent_at),
			KEY email (email)
			) {$c};"
		);

		// Status values: open, ordered, expired.
		dbDelta(
			"CREATE TABLE {$cart} (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			email varchar(190) NOT NULL,
			first_name varchar(100) NOT NULL DEFAULT '',
			user_id bigint(20) unsigned NOT NULL DEFAULT 0,
			token char(32) NOT NULL,
			items longtext NULL,
			total decimal(10,2) NOT NULL DEFAULT 0,
			status varchar(20) NOT NULL DEFAULT 'open',
			reminders tinyint(3) unsigned NOT NULL DEFAULT 0,
			clicked tinyint(1) unsigned NOT NULL DEFAULT 0,
			created_at datetime NOT NULL,
			updated_at datetime NOT NULL,
			last_reminder_at datetime DEFAULT NULL,
			PRIMARY KEY  (id),
			UNIQUE KEY token (token),
			KEY email_status (email,status),
			KEY status_updated (status,updated_at)
			) {$c};"
		);

		// Opens and clicks from tracked emails (see class-tracking.php). Type: open, click, or botclick (scanner burst).
		$events = self::table( 'events' );
		dbDelta(
			"CREATE TABLE {$events} (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			type varchar(10) NOT NULL,
			kind varchar(30) NOT NULL,
			ref_id bigint(20) unsigned NOT NULL DEFAULT 0,
			subscriber_id bigint(20) unsigned NOT NULL DEFAULT 0,
			url varchar(500) NOT NULL DEFAULT '',
			created_at datetime NOT NULL,
			PRIMARY KEY  (id),
			KEY kind_ref_type (kind,ref_id,type),
			KEY created_at (created_at)
			) {$c};"
		);

		// Recording queue: decks waiting to be played on the channel (see class-recording.php).
		// Status values: up_next, queued, recorded, published.
		$rec = self::table( 'recording' );
		dbDelta(
			"CREATE TABLE {$rec} (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			position int(10) unsigned NOT NULL DEFAULT 0,
			status varchar(20) NOT NULL DEFAULT 'queued',
			format varchar(30) NOT NULL DEFAULT '',
			deck varchar(150) NOT NULL DEFAULT '',
			credit varchar(100) NOT NULL DEFAULT '',
			credit_url varchar(255) NOT NULL DEFAULT '',
			is_donation tinyint(1) unsigned NOT NULL DEFAULT 0,
			donor varchar(100) NOT NULL DEFAULT '',
			show_donor tinyint(1) unsigned NOT NULL DEFAULT 1,
			decklist_url varchar(500) NOT NULL DEFAULT '',
			video_url varchar(255) NOT NULL DEFAULT '',
			notes text NULL,
			order_id bigint(20) unsigned NOT NULL DEFAULT 0,
			created_at datetime NOT NULL,
			updated_at datetime NOT NULL,
			published_at datetime DEFAULT NULL,
			PRIMARY KEY  (id),
			KEY status_position (status,position),
			KEY order_id (order_id)
			) {$c};"
		);

		// Fill last_active_at from the opens and clicks logged before the column existed.
		$wpdb->query( "UPDATE {$subs} s INNER JOIN (SELECT subscriber_id, MAX(created_at) m FROM {$events} WHERE subscriber_id > 0 AND type IN ('open','click') GROUP BY subscriber_id) e ON e.subscriber_id = s.id SET s.last_active_at = e.m WHERE s.last_active_at IS NULL OR s.last_active_at < e.m" ); // phpcs:ignore WordPress.DB.PreparedSQL

		update_option( 'tes_mailer_db_version', self::VERSION, false );
	}

	/** Current UTC time as a MySQL DATETIME string. */
	public static function now() {
		return gmdate( 'Y-m-d H:i:s' );
	}
}
