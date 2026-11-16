<?php
/**
 * WP Admin > TES Mailer > Recording Queue.
 *
 * Paste box (lines like Bryant's notes), add/edit form, the queue with
 * reorder arrows and quick status changes, and a button that creates the
 * public "Recording Queue" page.
 */

namespace TES_Mailer;

defined( 'ABSPATH' ) || exit;

class Admin_Recording {

	const CAP  = 'manage_options';
	const PAGE = 'tes-mailer-recording';

	public static function hooks() {
		add_action( 'admin_menu', array( __CLASS__, 'menu' ), 20 );
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'assets' ) );
		add_action( 'wp_ajax_tes_mailer_rec_order', array( __CLASS__, 'ajax_order' ) );
		foreach ( array( 'rec_save', 'rec_paste', 'rec_action', 'rec_page' ) as $a ) {
			add_action( 'admin_post_tes_mailer_' . $a, array( __CLASS__, 'handle_' . $a ) );
		}
	}

	public static function menu() {
		add_submenu_page( 'tes-mailer', 'Recording Queue', 'Recording Queue', self::CAP, self::PAGE, array( __CLASS__, 'page' ), 2 );
	}

	/** Drag-and-drop ordering (jQuery UI Sortable ships with WordPress). */
	public static function assets( $hook ) {
		if ( false === strpos( (string) $hook, self::PAGE ) ) {
			return;
		}
		wp_enqueue_script( 'jquery-ui-sortable' );
		$cfg = wp_json_encode(
			array(
				'url'   => admin_url( 'admin-ajax.php' ),
				'nonce' => wp_create_nonce( 'tes_mailer_rec_order' ),
			)
		);
		wp_add_inline_script(
			'jquery-ui-sortable',
			'jQuery(function($){var cfg=' . $cfg . ';$(".tes-rec-group").sortable({items:"> tr.tes-rec-row",handle:".tes-drag-handle",axis:"y",helper:function(e,tr){var c=tr.children(),h=tr.clone();h.children().each(function(i){$(this).width(c.eq(i).width());});return h;},update:function(){var g=$(this),ids=g.children("tr.tes-rec-row").map(function(){return $(this).data("id");}).get();g.addClass("is-saving");$.post(cfg.url,{action:"tes_mailer_rec_order",nonce:cfg.nonce,ids:ids}).always(function(){g.removeClass("is-saving");}).done(function(r){$("#tes-rec-saved").text(r&&r.success?"Order saved.":"Could not save the order. Refresh and try again.");});}});});'
		);
	}

	/** Save the order of one status group after a drag. */
	public static function ajax_order() {
		check_ajax_referer( 'tes_mailer_rec_order', 'nonce' );
		if ( ! current_user_can( self::CAP ) ) {
			wp_send_json_error( null, 403 );
		}
		$ids = array_values( array_filter( array_map( 'absint', (array) ( $_POST['ids'] ?? array() ) ) ) );
		Recording::reorder( $ids );
		wp_send_json_success();
	}

	private static function guard( $action ) {
		if ( ! current_user_can( self::CAP ) ) {
			wp_die( 'Not allowed.' );
		}
		check_admin_referer( 'tes_mailer_' . $action );
	}

	private static function back( $msg, $err = false, $extra = array() ) {
		wp_safe_redirect( add_query_arg( array_merge( array( 'page' => self::PAGE, 'tes_msg' => rawurlencode( $msg ), 'tes_err' => $err ? 1 : 0 ), $extra ), admin_url( 'admin.php' ) ) );
		exit;
	}

	private static function form_open( $action ) {
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		echo '<input type="hidden" name="action" value="tes_mailer_' . esc_attr( $action ) . '">';
		wp_nonce_field( 'tes_mailer_' . $action );
	}

	/* ------------------------------------------------------------------
	 * Page
	 * ------------------------------------------------------------------ */

	public static function page() {
		$edit = isset( $_GET['edit'] ) ? Recording::get( absint( $_GET['edit'] ) ) : null; // phpcs:ignore WordPress.Security.NonceVerification
		echo '<div class="wrap tes-admin"><h1>Recording Queue</h1>';
		$msg = sanitize_text_field( wp_unslash( $_GET['tes_msg'] ?? '' ) ); // phpcs:ignore WordPress.Security.NonceVerification
		if ( $msg ) {
			echo '<div class="notice notice-' . ( empty( $_GET['tes_err'] ) ? 'success' : 'error' ) . ' is-dismissible"><p>' . esc_html( $msg ) . '</p></div>'; // phpcs:ignore WordPress.Security.NonceVerification
		}

		$page_id = (int) Settings::get( 'recording_page_id' );
		if ( $page_id && get_post_status( $page_id ) ) {
			echo '<p>Public page: <a href="' . esc_url( get_permalink( $page_id ) ) . '" target="_blank" rel="noopener">' . esc_html( get_permalink( $page_id ) ) . '</a></p>';
		} else {
			self::form_open( 'rec_page' );
			echo '<p>No public page yet. ';
			submit_button( 'Create the public Recording Queue page', 'secondary', 'submit', false );
			echo '</p></form>';
		}

		self::queue_table();

		echo '<div class="tes-columns">';
		echo '<section><h2>' . ( $edit ? 'Edit deck' : 'Add a deck' ) . '</h2>';
		self::edit_form( $edit );
		echo '</section>';

		echo '<section><h2>Paste from your notes or Discord</h2>';
		echo '<p class="description">One deck per line, written like your notes. "from Name" marks a donation. "by Name" gives deck credit. A link on the next line becomes the decklist.</p>';
		self::form_open( 'rec_paste' );
		echo '<p class="tes-field"><label for="tes-rec-paste" class="screen-reader-text">Decks to add</label><textarea id="tes-rec-paste" name="lines" rows="9" class="large-text code" placeholder="Legacy Show &amp; Song from Velgrim&#10;https://moxfield.com/decks/...&#10;Legacy Anthropological Mission by Killabee"></textarea></p>';
		submit_button( 'Add these decks', 'secondary', 'submit', false );
		echo '</form></section></div></div>';
	}

	private static function queue_table() {
		$rows = Recording::rows();
		echo '<p class="description">Drag a deck by its ⠿ handle to reorder it within its group. The order saves when you drop it. The ↑ ↓ buttons do the same from the keyboard. <span id="tes-rec-saved" role="status" aria-live="polite"></span></p>';
		echo '<table class="widefat tes-table tes-rec-table"><thead><tr><th>Order</th><th>Deck</th><th>Credit</th><th>Status</th><th>Links</th><th>Actions</th></tr></thead>';
		if ( ! $rows ) {
			echo '<tbody><tr><td colspan="6">The queue is empty. Add a deck or paste a few lines below.</td></tr></tbody>';
		}
		$status = '';
		foreach ( $rows as $r ) {
			if ( $r->status !== $status ) {
				echo $status ? '</tbody>' : '';
				$status = $r->status;
				echo '<tbody class="' . ( 'published' === $status ? '' : 'tes-rec-group' ) . '" data-status="' . esc_attr( $status ) . '"><tr><th colspan="6" class="tes-group">' . esc_html( Recording::STATUSES[ $status ] ) . '</th></tr>';
			}
			$credit = array();
			if ( $r->credit ) {
				$credit[] = 'Deck by ' . $r->credit;
			}
			if ( $r->is_donation ) {
				$credit[] = 'Donation' . ( $r->donor ? ' from ' . $r->donor : '' ) . ( $r->show_donor ? '' : ' (name hidden)' );
			}
			echo '<tr class="tes-rec-row" data-id="' . (int) $r->id . '"><td class="tes-rec-order">';
			if ( 'published' !== $r->status ) {
				echo '<span class="tes-drag-handle" title="Drag to reorder" aria-hidden="true">⠿</span> ';
				foreach ( array( 'up' => '↑', 'down' => '↓' ) as $dir => $arrow ) {
					self::inline_action( $r->id, $dir, $arrow, 'Move ' . $r->deck . ' ' . $dir );
				}
			}
			echo '</td><td><strong>' . esc_html( trim( $r->format . ' ' . $r->deck ) ) . '</strong>' . ( $r->notes ? '<br><small>' . esc_html( $r->notes ) . '</small>' : '' ) . '</td>';
			echo '<td>' . esc_html( implode( ' · ', $credit ) ) . '</td>';
			echo '<td>';
			self::form_open( 'rec_action' );
			echo '<input type="hidden" name="id" value="' . (int) $r->id . '"><input type="hidden" name="do" value="status">';
			echo '<label class="screen-reader-text" for="tes-rec-status-' . (int) $r->id . '">Status</label><select id="tes-rec-status-' . (int) $r->id . '" name="status" onchange="this.form.submit()">';
			foreach ( Recording::STATUSES as $k => $label ) {
				echo '<option value="' . esc_attr( $k ) . '"' . selected( $r->status, $k, false ) . '>' . esc_html( $label ) . '</option>';
			}
			echo '</select></form></td>';
			echo '<td>' . ( $r->decklist_url ? '<a href="' . esc_url( $r->decklist_url ) . '" target="_blank" rel="noopener">Decklist</a>' : '' ) . ( $r->video_url ? ' · <a href="' . esc_url( $r->video_url ) . '" target="_blank" rel="noopener">Video</a>' : '' ) . '</td>';
			echo '<td><a class="button button-small" href="' . esc_url( add_query_arg( array( 'page' => self::PAGE, 'edit' => $r->id ), admin_url( 'admin.php' ) ) ) . '">Edit</a> ';
			self::inline_action( $r->id, 'delete', 'Delete', 'Delete ' . $r->deck, true );
			echo '</td></tr>';
		}
		echo ( $rows ? '</tbody>' : '' ) . '</table>';
	}

	private static function inline_action( $id, $do, $label, $aria, $danger = false ) {
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" class="tes-inline">';
		echo '<input type="hidden" name="action" value="tes_mailer_rec_action">';
		wp_nonce_field( 'tes_mailer_rec_action' );
		echo '<input type="hidden" name="id" value="' . (int) $id . '"><input type="hidden" name="do" value="' . esc_attr( $do ) . '">';
		echo '<button class="button button-small' . ( $danger ? ' button-link-delete' : '' ) . '" aria-label="' . esc_attr( $aria ) . '"' . ( $danger ? ' onclick="return confirm(\'Delete this deck from the queue?\')"' : '' ) . '>' . esc_html( $label ) . '</button></form>';
	}

	private static function edit_form( $r ) {
		self::form_open( 'rec_save' );
		echo '<input type="hidden" name="id" value="' . (int) ( $r->id ?? 0 ) . '">';
		$text = static function ( $label, $name, $val, $type = 'text', $help = '' ) {
			$id = 'tes-rec-' . $name;
			echo '<p class="tes-field"><label for="' . esc_attr( $id ) . '"><strong>' . esc_html( $label ) . '</strong></label>';
			if ( 'textarea' === $type ) {
				echo '<textarea id="' . esc_attr( $id ) . '" name="r[' . esc_attr( $name ) . ']" rows="3" class="large-text">' . esc_textarea( (string) $val ) . '</textarea>';
			} else {
				echo '<input type="' . esc_attr( $type ) . '" id="' . esc_attr( $id ) . '" name="r[' . esc_attr( $name ) . ']" value="' . esc_attr( (string) $val ) . '" class="large-text">';
			}
			if ( $help ) {
				echo '<span class="description">' . esc_html( $help ) . '</span>';
			}
			echo '</p>';
		};
		echo '<p class="tes-field"><label for="tes-rec-format"><strong>Format</strong></label><input list="tes-rec-formats" id="tes-rec-format" name="r[format]" value="' . esc_attr( $r->format ?? '' ) . '" class="regular-text"><datalist id="tes-rec-formats">';
		foreach ( Recording::FORMATS as $f ) {
			echo '<option value="' . esc_attr( $f ) . '">';
		}
		echo '</datalist></p>';
		$text( 'Deck name', 'deck', $r->deck ?? '' );
		$text( 'Deck by (credit)', 'credit', $r->credit ?? '', 'text', 'The player or creator behind the list, for example Killabee.' );
		$text( 'Credit link (optional)', 'credit_url', $r->credit_url ?? '', 'url' );
		echo '<p class="tes-field"><label><input type="hidden" name="r[is_donation]" value="0"><input type="checkbox" name="r[is_donation]" value="1"' . checked( ! empty( $r->is_donation ), true, false ) . '> <strong>Donation deck</strong></label></p>';
		$text( 'Donor name', 'donor', $r->donor ?? '' );
		echo '<p class="tes-field"><label><input type="hidden" name="r[show_donor]" value="0"><input type="checkbox" name="r[show_donor]" value="1"' . checked( ! isset( $r->show_donor ) || ! empty( $r->show_donor ), true, false ) . '> Show the donor name publicly</label></p>';
		$text( 'Decklist link', 'decklist_url', $r->decklist_url ?? '', 'url', 'Moxfield, MTGGoldfish, or any decklist page.' );
		$text( 'Video link (when published)', 'video_url', $r->video_url ?? '', 'url' );
		echo '<p class="tes-field"><label for="tes-rec-status"><strong>Status</strong></label><select id="tes-rec-status" name="r[status]">';
		foreach ( Recording::STATUSES as $k => $label ) {
			echo '<option value="' . esc_attr( $k ) . '"' . selected( $r->status ?? 'queued', $k, false ) . '>' . esc_html( $label ) . '</option>';
		}
		echo '</select></p>';
		$text( 'Private notes', 'notes', $r->notes ?? '', 'textarea', 'Never shown publicly.' );
		submit_button( $r ? 'Save deck' : 'Add deck', 'primary', 'submit', false );
		if ( $r ) {
			echo ' <a class="button" href="' . esc_url( add_query_arg( 'page', self::PAGE, admin_url( 'admin.php' ) ) ) . '">Cancel</a>';
		}
		echo '</form>';
	}

	/* ------------------------------------------------------------------
	 * Handlers
	 * ------------------------------------------------------------------ */

	public static function handle_rec_save() {
		self::guard( 'rec_save' );
		$id = absint( $_POST['id'] ?? 0 );
		$in = wp_unslash( (array) ( $_POST['r'] ?? array() ) ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- cleaned in Recording.
		if ( '' === trim( (string) ( $in['deck'] ?? '' ) ) ) {
			self::back( 'Add a deck name first.', true );
		}
		if ( $id ) {
			Recording::update( $id, $in );
			self::back( 'Deck saved.' );
		}
		Recording::insert( $in );
		self::back( 'Deck added to the queue.' );
	}

	public static function handle_rec_paste() {
		self::guard( 'rec_paste' );
		$rows = Recording::parse( wp_unslash( (string) ( $_POST['lines'] ?? '' ) ) ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- cleaned in Recording.
		foreach ( $rows as $r ) {
			Recording::insert( $r );
		}
		self::back( $rows ? sprintf( 'Added %d %s. Check the credits and donation flags below.', count( $rows ), 1 === count( $rows ) ? 'deck' : 'decks' ) : 'Nothing to add.', ! $rows );
	}

	public static function handle_rec_action() {
		self::guard( 'rec_action' );
		$id = absint( $_POST['id'] ?? 0 );
		switch ( sanitize_key( $_POST['do'] ?? '' ) ) {
			case 'up':
				Recording::move( $id, -1 );
				break;
			case 'down':
				Recording::move( $id, 1 );
				break;
			case 'status':
				Recording::update( $id, array( 'status' => sanitize_key( $_POST['status'] ?? '' ) ) );
				break;
			case 'delete':
				Recording::delete( $id );
				self::back( 'Deck deleted.' );
		}
		self::back( 'Queue updated.' );
	}

	/** Create the public page with the shortcode. */
	public static function handle_rec_page() {
		self::guard( 'rec_page' );
		$id = wp_insert_post(
			array(
				'post_type'    => 'page',
				'post_status'  => 'publish',
				'post_title'   => 'Recording Queue',
				'post_name'    => 'recording-queue',
				'post_content' => '<!-- wp:shortcode -->[tes_recording_queue]<!-- /wp:shortcode -->',
			)
		);
		if ( is_wp_error( $id ) || ! $id ) {
			self::back( 'Could not create the page.', true );
		}
		Settings::update( array( 'recording_page_id' => (int) $id ) );
		self::back( 'Public page created.' );
	}
}
