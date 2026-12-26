<?php
/**
 * Plugin Name: Sridhatrikrishna Staff Attendance Yantra – Lite
 * Description: Supervised shared-computer staff check-in, check-out and CSV reports using individual staff codes. No face, GPS or external service.
 * Version: 0.5.7
 * Author: Sridhatrikrishna Healthcare Private Limited
 * License: GPL-2.0-or-later
 * License URI: https://www.gnu.org/licenses/gpl-2.0.html
 * Requires at least: 6.4
 * Requires PHP: 7.4
 * Text Domain: sridhatrikrishna-staff-attendance-yantra-lite
 *
 * Copyright (c) 2026 Sridhatrikrishna Healthcare Private Limited.
 * Licensed under the GNU General Public License version 2 or later.
 */

if ( ! defined( 'ABSPATH' ) ) { exit; }

final class SKHAL_Plugin {

	const VERSION = '0.5.7';

	public static function table() {
		global $wpdb;
		return $wpdb->prefix . 'skhal_shifts';
	}

	public static function staff_table() {
		global $wpdb;
		return $wpdb->prefix . 'skhal_staff';
	}

	private static function normalise_code( $code ) {
		return strtoupper( trim( (string) $code ) );
	}

	private static function code_hash( $code ) {
		return hash_hmac( 'sha256', self::normalise_code( $code ), wp_salt( 'auth' ) );
	}

	private static function code_encryption_key() {
		return hash( 'sha256', wp_salt( 'secure_auth' ) . '|skhal-staff-code-v1', true );
	}

	private static function encrypt_code( $code ) {
		if ( ! function_exists( 'openssl_encrypt' ) ) { return new WP_Error( 'encryption_unavailable', __( 'Staff-code encryption is unavailable on this server. Ask the hosting provider to enable OpenSSL.', 'sridhatrikrishna-staff-attendance-yantra-lite' ) ); }
		try {
			$iv = random_bytes( 12 );
		} catch ( Exception $exception ) {
			return new WP_Error( 'random_unavailable', __( 'A secure staff code could not be created. Please try again or contact the hosting provider.', 'sridhatrikrishna-staff-attendance-yantra-lite' ) );
		}
		$tag = '';
		$ciphertext = openssl_encrypt( self::normalise_code( $code ), 'aes-256-gcm', self::code_encryption_key(), OPENSSL_RAW_DATA, $iv, $tag, 'skhal-code-v1' );
		if ( false === $ciphertext || 16 !== strlen( $tag ) ) { return new WP_Error( 'encryption_failed', __( 'The staff code could not be encrypted and was not saved.', 'sridhatrikrishna-staff-attendance-yantra-lite' ) ); }
		return 'v1:' . base64_encode( $iv . $tag . $ciphertext );
	}

	private static function decrypt_code( $secret ) {
		if ( ! is_string( $secret ) || 0 !== strpos( $secret, 'v1:' ) || ! function_exists( 'openssl_decrypt' ) ) { return null; }
		$payload = base64_decode( substr( $secret, 3 ), true );
		if ( false === $payload || strlen( $payload ) < 29 ) { return null; }
		$plain = openssl_decrypt( substr( $payload, 28 ), 'aes-256-gcm', self::code_encryption_key(), OPENSSL_RAW_DATA, substr( $payload, 0, 12 ), substr( $payload, 12, 16 ), 'skhal-code-v1' );
		return false === $plain ? null : self::normalise_code( $plain );
	}

	public static function staff_by_code( $code ) {
		global $wpdb;
		$normalised = self::normalise_code( $code );
		if ( ! preg_match( '/^[A-Z0-9_-]{4,32}$/', $normalised ) ) { return null; }
		return $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE code_hash=%s AND enabled=1', self::staff_table(), self::code_hash( $normalised ) ) );
	}

	public static function organisation_name() {
		return get_option( 'skhal_organisation_name', '' ) ?: get_bloginfo( 'name' );
	}

	public static function activate() {
		global $wpdb;
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		$table = self::table();
		$staff_table = self::staff_table();
		$collate = $wpdb->get_charset_collate();
		dbDelta( "CREATE TABLE {$staff_table} (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			name varchar(191) NOT NULL,
			code_hash char(64) NOT NULL,
			code_secret text NULL,
			enabled tinyint(1) unsigned NOT NULL DEFAULT 1,
			created_utc datetime NOT NULL,
			PRIMARY KEY  (id),
			UNIQUE KEY code_hash (code_hash),
			KEY enabled_name (enabled,name)
		) {$collate};" );
		// A unique nullable open_staff makes simultaneous check-ins atomic.
		dbDelta( "CREATE TABLE {$table} (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			staff_id bigint(20) unsigned NOT NULL,
			check_in_utc datetime NOT NULL,
			check_out_utc datetime DEFAULT NULL,
			open_staff bigint(20) unsigned DEFAULT NULL,
			PRIMARY KEY  (id),
			UNIQUE KEY open_staff (open_staff),
			KEY staff_check_in (staff_id,check_in_utc),
			KEY check_in_utc (check_in_utc)
		) {$collate};" );
		update_option( 'skhal_schema_version', self::VERSION, false );
	}

	public static function boot() {
		if ( self::VERSION !== get_option( 'skhal_schema_version' ) ) { self::activate(); }
		add_shortcode( 'skh_attendance', array( __CLASS__, 'shortcode' ) );
		add_action( 'template_redirect', array( __CLASS__, 'no_cache' ) );
		add_action( 'wp_enqueue_scripts', array( __CLASS__, 'front_assets' ) );
		add_action( 'admin_menu', array( __CLASS__, 'menu' ) );
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'admin_assets' ) );
		add_action( 'admin_post_skhal_punch', array( __CLASS__, 'handle_punch' ) );
		add_action( 'admin_post_skhal_staff', array( __CLASS__, 'handle_staff' ) );
		add_action( 'admin_post_skhal_csv', array( __CLASS__, 'csv' ) );
		add_action( 'admin_post_skhal_settings', array( __CLASS__, 'handle_settings' ) );
		add_action( 'admin_init', array( __CLASS__, 'privacy_notice' ) );
	}

	public static function is_portal() {
		$post = get_post();
		return is_singular() && $post && has_shortcode( $post->post_content, 'skh_attendance' );
	}

	public static function no_cache() {
		if ( self::is_portal() ) {
			if ( ! defined( 'DONOTCACHEPAGE' ) ) { define( 'DONOTCACHEPAGE', true ); }
			nocache_headers();
		}
	}

	private static function enqueue_style() {
		wp_enqueue_style( 'skhal', plugins_url( 'assets/attendance.css', __FILE__ ), array(), self::VERSION );
	}

	public static function front_assets() {
		if ( self::is_portal() ) { self::enqueue_style(); }
	}

	public static function admin_assets( $hook ) {
		if ( false !== strpos( $hook, 'skhal' ) ) { self::enqueue_style(); }
		if ( false !== strpos( $hook, 'skhal-staff' ) ) { wp_enqueue_script( 'skhal-admin', plugins_url( 'assets/attendance-admin.js', __FILE__ ), array(), self::VERSION, true ); }
	}

	public static function format_time( $utc ) {
		if ( ! $utc ) { return '—'; }
		$time = DateTimeImmutable::createFromFormat( '!Y-m-d H:i:s', $utc, new DateTimeZone( 'UTC' ) );
		return $time ? wp_date( 'd/m/Y g:i:s a T', $time->getTimestamp(), wp_timezone() ) : '—';
	}

	public static function duration( $start, $end ) {
		if ( ! $end ) { return '—'; }
		$a = strtotime( $start . ' UTC' );
		$b = strtotime( $end . ' UTC' );
		if ( false === $a || false === $b ) { return '—'; }
		$minutes = (int) floor( max( 0, $b - $a ) / 60 );
		return sprintf( '%d:%02d', (int) floor( $minutes / 60 ), $minutes % 60 );
	}

	public static function open_shift( $staff_id ) {
		global $wpdb;
		return $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE open_staff=%d', self::table(), $staff_id ) );
	}

	public static function punch( $staff_id, $action ) {
		global $wpdb;
		$now = gmdate( 'Y-m-d H:i:s' );
		if ( 'check_in' === $action ) {
			if ( self::open_shift( $staff_id ) ) { return new WP_Error( 'already_in', __( 'This staff member is already checked in. Check out before starting another shift.', 'sridhatrikrishna-staff-attendance-yantra-lite' ) ); }
			$previous = $wpdb->suppress_errors( true );
			$result = $wpdb->insert( self::table(), array( 'staff_id' => $staff_id, 'check_in_utc' => $now, 'open_staff' => $staff_id ), array( '%d', '%s', '%d' ) );
			$wpdb->suppress_errors( $previous );
			if ( 1 !== $result ) { return new WP_Error( 'not_saved', __( 'Check-in was not saved. Refresh the page and check the current status before trying again.', 'sridhatrikrishna-staff-attendance-yantra-lite' ) ); }
		} elseif ( 'check_out' === $action ) {
			$result = $wpdb->query( $wpdb->prepare( 'UPDATE %i SET check_out_utc=%s, open_staff=NULL WHERE staff_id=%d AND open_staff=%d AND check_out_utc IS NULL AND check_in_utc<=%s', self::table(), $now, $staff_id, $staff_id, $now ) );
			if ( 1 !== $result ) { return new WP_Error( 'not_saved', __( 'Check-out was not saved. There may be no open shift, or another request already checked this person out.', 'sridhatrikrishna-staff-attendance-yantra-lite' ) ); }
		} else {
			return new WP_Error( 'invalid_action', __( 'Invalid attendance action.', 'sridhatrikrishna-staff-attendance-yantra-lite' ) );
		}
		$label = 'check_in' === $action ? __( 'Check-in successful', 'sridhatrikrishna-staff-attendance-yantra-lite' ) : __( 'Check-out successful', 'sridhatrikrishna-staff-attendance-yantra-lite' );
		return $label . ' — ' . self::format_time( $now );
	}

	public static function handle_punch() {
		self::require_admin();
		check_admin_referer( 'skhal_punch' );
		$staff = self::staff_by_code( sanitize_text_field( wp_unslash( $_POST['staff_code'] ?? '' ) ) );
		if ( ! $staff ) { wp_die( esc_html__( 'The staff code is invalid or disabled.', 'sridhatrikrishna-staff-attendance-yantra-lite' ), '', array( 'response' => 403, 'back_link' => true ) ); }
		$action = sanitize_key( wp_unslash( $_POST['attendance_action'] ?? '' ) );
		$result = self::punch( (int) $staff->id, $action );
		$token = bin2hex( random_bytes( 16 ) );
		$message = is_wp_error( $result ) ? $result->get_error_message() : $staff->name . ': ' . $result;
		set_transient( 'skhal_notice_' . get_current_user_id() . '_' . $token, array( 'ok' => ! is_wp_error( $result ), 'message' => $message ), 5 * MINUTE_IN_SECONDS );
		$redirect = wp_validate_redirect( wp_get_referer(), home_url( '/' ) );
		$redirect = remove_query_arg( 'skhal_notice', $redirect );
		wp_safe_redirect( add_query_arg( 'skhal_notice', $token, $redirect ) );
		exit;
	}

	public static function shortcode() {
		self::enqueue_style();
		if ( ! is_user_logged_in() || ! current_user_can( 'manage_options' ) ) {
			return '<section class="skhal-app"><span class="skhal-kicker">' . esc_html( self::organisation_name() ) . ' · ' . esc_html__( 'SUPERVISED STAFF ATTENDANCE', 'sridhatrikrishna-staff-attendance-yantra-lite' ) . '</span><h2>' . esc_html__( 'Administrator sign-in required', 'sridhatrikrishna-staff-attendance-yantra-lite' ) . '</h2><p>' . esc_html__( 'This private shared-computer attendance page works only while an administrator is signed in and present.', 'sridhatrikrishna-staff-attendance-yantra-lite' ) . '</p><a class="skhal-button" href="' . esc_url( wp_login_url( get_permalink() ) ) . '">' . esc_html__( 'Administrator sign in', 'sridhatrikrishna-staff-attendance-yantra-lite' ) . '</a></section>';
		}
		$token = sanitize_text_field( wp_unslash( $_GET['skhal_notice'] ?? '' ) );
		$notice = null;
		if ( preg_match( '/^[a-f0-9]{32}$/', $token ) ) {
			$key = 'skhal_notice_' . get_current_user_id() . '_' . $token;
			$notice = get_transient( $key );
			// Consume the administrator-bound token once; it was created only after a nonce-protected POST.
			delete_transient( $key );
		}
		/* translators: %s is the WordPress site timezone. */
		$timezone_note = sprintf( __( 'Times shown in %s. The administrator supervises this shared computer. No face, GPS, camera or device data is collected.', 'sridhatrikrishna-staff-attendance-yantra-lite' ), wp_timezone_string() );
		ob_start(); ?>
		<section class="skhal-app" aria-label="<?php esc_attr_e( 'Staff attendance', 'sridhatrikrishna-staff-attendance-yantra-lite' ); ?>">
			<span class="skhal-kicker"><?php echo esc_html( self::organisation_name() ); ?> · <?php esc_html_e( 'SUPERVISED STAFF ATTENDANCE', 'sridhatrikrishna-staff-attendance-yantra-lite' ); ?></span>
			<h2><?php esc_html_e( 'Enter your staff code', 'sridhatrikrishna-staff-attendance-yantra-lite' ); ?></h2>
			<?php if ( is_array( $notice ) && isset( $notice['message'] ) ) : ?><div class="skhal-notice <?php echo ! empty( $notice['ok'] ) ? 'skhal-success' : 'skhal-error'; ?>" role="status"><?php echo esc_html( $notice['message'] ); ?></div><?php endif; ?>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
				<input type="hidden" name="action" value="skhal_punch"><?php wp_nonce_field( 'skhal_punch' ); ?>
				<p><label><?php esc_html_e( 'Staff code', 'sridhatrikrishna-staff-attendance-yantra-lite' ); ?> <input type="password" name="staff_code" inputmode="text" autocomplete="off" minlength="4" maxlength="32" pattern="[A-Za-z0-9_-]{4,32}" required></label></p>
				<div class="skhal-actions"><button class="skhal-button" name="attendance_action" value="check_in"><?php esc_html_e( 'Check in', 'sridhatrikrishna-staff-attendance-yantra-lite' ); ?></button><button class="skhal-button skhal-outline" name="attendance_action" value="check_out"><?php esc_html_e( 'Check out', 'sridhatrikrishna-staff-attendance-yantra-lite' ); ?></button></div>
			</form>
			<p class="skhal-muted"><?php echo esc_html( $timezone_note ); ?></p>
		</section>
		<?php return ob_get_clean();
	}

	public static function menu() {
		add_menu_page( __( 'Sridhatrikrishna Staff Attendance Yantra – Lite', 'sridhatrikrishna-staff-attendance-yantra-lite' ), __( 'Sridhatrikrishna Attendance', 'sridhatrikrishna-staff-attendance-yantra-lite' ), 'manage_options', 'skhal-reports', array( __CLASS__, 'reports' ), 'dashicons-clock', 58 );
		add_submenu_page( 'skhal-reports', __( 'Reports', 'sridhatrikrishna-staff-attendance-yantra-lite' ), __( 'Reports', 'sridhatrikrishna-staff-attendance-yantra-lite' ), 'manage_options', 'skhal-reports', array( __CLASS__, 'reports' ) );
		add_submenu_page( 'skhal-reports', __( 'Staff', 'sridhatrikrishna-staff-attendance-yantra-lite' ), __( 'Staff', 'sridhatrikrishna-staff-attendance-yantra-lite' ), 'manage_options', 'skhal-staff', array( __CLASS__, 'staff' ) );
		add_submenu_page( 'skhal-reports', __( 'Setup', 'sridhatrikrishna-staff-attendance-yantra-lite' ), __( 'Setup', 'sridhatrikrishna-staff-attendance-yantra-lite' ), 'manage_options', 'skhal-setup', array( __CLASS__, 'setup' ) );
	}

	private static function require_admin() {
		if ( ! current_user_can( 'manage_options' ) ) { wp_die( esc_html__( 'Administrator access is required.', 'sridhatrikrishna-staff-attendance-yantra-lite' ), '', array( 'response' => 403 ) ); }
	}

	public static function staff() {
		self::require_admin();
		global $wpdb;
		$page = max( 1, absint( $_GET['staff_page'] ?? 1 ) );
		$search = sanitize_text_field( wp_unslash( $_GET['staff_search'] ?? '' ) );
		$table = self::staff_table();
		if ( $search ) {
			$like = '%' . $wpdb->esc_like( $search ) . '%';
			$total = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE name LIKE %s', $table, $like ) );
			$staff_rows = $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i WHERE name LIKE %s ORDER BY name LIMIT 20 OFFSET %d', $table, $like, ( $page - 1 ) * 20 ) );
		} else {
			$total = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i', $table ) );
			$staff_rows = $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i ORDER BY name LIMIT 20 OFFSET %d', $table, ( $page - 1 ) * 20 ) );
		}
		$enabled_count = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE enabled=1', $table ) );
		$reveal_token = sanitize_text_field( wp_unslash( $_GET['skhal_reveal'] ?? '' ) );
		$revealed = null;
		if ( preg_match( '/^[a-f0-9]{32}$/', $reveal_token ) ) {
			$reveal_key = 'skhal_reveal_' . get_current_user_id() . '_' . $reveal_token;
			$reveal_request = get_transient( $reveal_key );
			// Consume the reveal token once; it was created only after a nonce-protected administrator POST.
			delete_transient( $reveal_key );
			if ( is_array( $reveal_request ) && ! empty( $reveal_request['staff_id'] ) ) {
				$revealed_code = self::decrypt_code( $wpdb->get_var( $wpdb->prepare( 'SELECT code_secret FROM %i WHERE id=%d', self::staff_table(), (int) $reveal_request['staff_id'] ) ) );
				if ( null !== $revealed_code ) { $revealed = array( 'staff_id' => (int) $reveal_request['staff_id'], 'code' => $revealed_code ); }
			}
		}
		/* translators: %d is the number of enabled staff members. */
		$enabled_summary = sprintf( _n( '%d staff member enabled', '%d staff members enabled', $enabled_count, 'sridhatrikrishna-staff-attendance-yantra-lite' ), $enabled_count );
		?>
		<div class="wrap skhal-admin"><h1><?php esc_html_e( 'Sridhatrikrishna Staff Attendance Yantra – Lite — Staff', 'sridhatrikrishna-staff-attendance-yantra-lite' ); ?></h1>
		<p><?php esc_html_e( 'Add each staff member with a unique code. Codes are encrypted at rest and remain masked until an administrator deliberately reveals one.', 'sridhatrikrishna-staff-attendance-yantra-lite' ); ?></p>
		<?php if ( is_array( $revealed ) && isset( $revealed['staff_id'], $revealed['code'] ) ) : ?><div class="notice notice-warning inline"><p><strong><?php esc_html_e( 'Staff code revealed below.', 'sridhatrikrishna-staff-attendance-yantra-lite' ); ?></strong> <?php esc_html_e( 'It will be hidden again when this page is refreshed or left.', 'sridhatrikrishna-staff-attendance-yantra-lite' ); ?></p></div><?php endif; ?>
		<p><strong><?php echo esc_html( $enabled_summary ); ?></strong> — <?php esc_html_e( 'There is no plugin-imposed staff limit. Disabling a person preserves shift history.', 'sridhatrikrishna-staff-attendance-yantra-lite' ); ?></p>
		<h2><?php esc_html_e( 'Add staff member', 'sridhatrikrishna-staff-attendance-yantra-lite' ); ?></h2>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>"><input type="hidden" name="action" value="skhal_staff"><input type="hidden" name="staff_operation" value="add"><?php wp_nonce_field( 'skhal_staff_add' ); ?><label><?php esc_html_e( 'Name', 'sridhatrikrishna-staff-attendance-yantra-lite' ); ?> <input type="text" name="staff_name" maxlength="100" required></label> <label><?php esc_html_e( 'Code', 'sridhatrikrishna-staff-attendance-yantra-lite' ); ?> <input type="text" id="skhal-new-code" name="staff_code" minlength="4" maxlength="32" pattern="[A-Za-z0-9_-]{4,32}" autocomplete="off" required></label> <button type="button" class="button skhal-generate-code" data-target="skhal-new-code"><?php esc_html_e( 'Generate code', 'sridhatrikrishna-staff-attendance-yantra-lite' ); ?></button> <button class="button button-primary"><?php esc_html_e( 'Add staff', 'sridhatrikrishna-staff-attendance-yantra-lite' ); ?></button></form>
		<h2><?php esc_html_e( 'Existing staff', 'sridhatrikrishna-staff-attendance-yantra-lite' ); ?></h2>
		<form method="get"><input type="hidden" name="page" value="skhal-staff"><label><?php esc_html_e( 'Search staff', 'sridhatrikrishna-staff-attendance-yantra-lite' ); ?> <input name="staff_search" value="<?php echo esc_attr( $search ); ?>"></label> <button class="button"><?php esc_html_e( 'Search', 'sridhatrikrishna-staff-attendance-yantra-lite' ); ?></button></form>
		<table class="widefat striped skhal-table"><thead><tr><th><?php esc_html_e( 'Name', 'sridhatrikrishna-staff-attendance-yantra-lite' ); ?></th><th><?php esc_html_e( 'Staff ID', 'sridhatrikrishna-staff-attendance-yantra-lite' ); ?></th><th><?php esc_html_e( 'Status', 'sridhatrikrishna-staff-attendance-yantra-lite' ); ?></th><th><?php esc_html_e( 'Staff code', 'sridhatrikrishna-staff-attendance-yantra-lite' ); ?></th><th><?php esc_html_e( 'Access', 'sridhatrikrishna-staff-attendance-yantra-lite' ); ?></th><th><?php esc_html_e( 'Replace code', 'sridhatrikrishna-staff-attendance-yantra-lite' ); ?></th></tr></thead><tbody>
		<?php if ( ! $staff_rows ) : ?><tr><td colspan="6"><?php esc_html_e( 'No staff members found.', 'sridhatrikrishna-staff-attendance-yantra-lite' ); ?></td></tr><?php endif; ?>
		<?php foreach ( $staff_rows as $staff ) : ?>
		<tr><td><?php echo esc_html( $staff->name ); ?></td><td><?php echo (int) $staff->id; ?></td><td><?php echo $staff->enabled ? esc_html__( 'Enabled', 'sridhatrikrishna-staff-attendance-yantra-lite' ) : esc_html__( 'Disabled', 'sridhatrikrishna-staff-attendance-yantra-lite' ); ?></td><td><?php if ( is_array( $revealed ) && (int) $revealed['staff_id'] === (int) $staff->id ) : ?><code><?php echo esc_html( $revealed['code'] ); ?></code><?php elseif ( ! empty( $staff->code_secret ) ) : ?><form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>"><input type="hidden" name="action" value="skhal_staff"><input type="hidden" name="staff_operation" value="reveal"><input type="hidden" name="staff_id" value="<?php echo (int) $staff->id; ?>"><?php wp_nonce_field( 'skhal_staff_' . $staff->id ); ?><span aria-hidden="true">••••••••</span> <button class="button"><?php esc_html_e( 'Reveal code', 'sridhatrikrishna-staff-attendance-yantra-lite' ); ?></button></form><?php else : ?><span class="description"><?php esc_html_e( 'Unavailable — replace once', 'sridhatrikrishna-staff-attendance-yantra-lite' ); ?></span><?php endif; ?></td><td><form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>"><input type="hidden" name="action" value="skhal_staff"><input type="hidden" name="staff_operation" value="toggle"><input type="hidden" name="staff_id" value="<?php echo (int) $staff->id; ?>"><input type="hidden" name="enable" value="<?php echo $staff->enabled ? '0' : '1'; ?>"><?php wp_nonce_field( 'skhal_staff_' . $staff->id ); ?><button class="button"><?php echo $staff->enabled ? esc_html__( 'Disable', 'sridhatrikrishna-staff-attendance-yantra-lite' ) : esc_html__( 'Enable', 'sridhatrikrishna-staff-attendance-yantra-lite' ); ?></button></form></td><td><form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>"><input type="hidden" name="action" value="skhal_staff"><input type="hidden" name="staff_operation" value="reset"><input type="hidden" name="staff_id" value="<?php echo (int) $staff->id; ?>"><?php wp_nonce_field( 'skhal_staff_' . $staff->id ); ?><input type="text" id="skhal-code-<?php echo (int) $staff->id; ?>" name="staff_code" minlength="4" maxlength="32" pattern="[A-Za-z0-9_-]{4,32}" autocomplete="off" required> <button type="button" class="button skhal-generate-code" data-target="skhal-code-<?php echo (int) $staff->id; ?>"><?php esc_html_e( 'Generate', 'sridhatrikrishna-staff-attendance-yantra-lite' ); ?></button> <button class="button"><?php esc_html_e( 'Save new code', 'sridhatrikrishna-staff-attendance-yantra-lite' ); ?></button></form></td></tr>
		<?php endforeach; ?>
		</tbody></table>
		<?php self::pagination( $page, (int) ceil( $total / 20 ), 'staff_page' ); ?></div>
		<?php
	}

	public static function handle_staff() {
		self::require_admin();
		global $wpdb;
		$operation = sanitize_key( wp_unslash( $_POST['staff_operation'] ?? '' ) );
		if ( 'add' === $operation ) {
			check_admin_referer( 'skhal_staff_add' );
			$name = sanitize_text_field( wp_unslash( $_POST['staff_name'] ?? '' ) );
			$code = self::normalise_code( sanitize_text_field( wp_unslash( $_POST['staff_code'] ?? '' ) ) );
			if ( '' === $name || ( function_exists( 'mb_strlen' ) ? mb_strlen( $name ) : strlen( $name ) ) > 100 ) { wp_die( esc_html__( 'Enter a staff name of 1–100 characters.', 'sridhatrikrishna-staff-attendance-yantra-lite' ), '', array( 'response' => 400, 'back_link' => true ) ); }
			if ( ! preg_match( '/^[A-Z0-9_-]{4,32}$/', $code ) ) { wp_die( esc_html__( 'Use a 4–32 character code containing only letters, numbers, underscores or hyphens.', 'sridhatrikrishna-staff-attendance-yantra-lite' ), '', array( 'response' => 400, 'back_link' => true ) ); }
			$secret = self::encrypt_code( $code );
			if ( is_wp_error( $secret ) ) { wp_die( esc_html( $secret->get_error_message() ), '', array( 'response' => 500, 'back_link' => true ) ); }
			$result = $wpdb->insert( self::staff_table(), array( 'name' => $name, 'code_hash' => self::code_hash( $code ), 'code_secret' => $secret, 'enabled' => 1, 'created_utc' => gmdate( 'Y-m-d H:i:s' ) ), array( '%s', '%s', '%s', '%d', '%s' ) );
			if ( 1 !== $result ) { wp_die( esc_html__( 'Staff was not added. The code may already be assigned.', 'sridhatrikrishna-staff-attendance-yantra-lite' ), '', array( 'response' => 400, 'back_link' => true ) ); }
		} else {
			$id = absint( $_POST['staff_id'] ?? 0 );
			check_admin_referer( 'skhal_staff_' . $id );
			if ( ! $wpdb->get_var( $wpdb->prepare( 'SELECT id FROM %i WHERE id=%d', self::staff_table(), $id ) ) ) { wp_die( esc_html__( 'Staff member not found.', 'sridhatrikrishna-staff-attendance-yantra-lite' ), '', array( 'response' => 404, 'back_link' => true ) ); }
			if ( 'toggle' === $operation ) {
				$wpdb->update( self::staff_table(), array( 'enabled' => '1' === sanitize_text_field( wp_unslash( $_POST['enable'] ?? '' ) ) ? 1 : 0 ), array( 'id' => $id ), array( '%d' ), array( '%d' ) );
			} elseif ( 'reveal' === $operation ) {
				$secret = $wpdb->get_var( $wpdb->prepare( 'SELECT code_secret FROM %i WHERE id=%d', self::staff_table(), $id ) );
				$code = self::decrypt_code( $secret );
				if ( null === $code ) { wp_die( esc_html__( 'This code cannot be recovered. Replace it once to enable administrator reveal.', 'sridhatrikrishna-staff-attendance-yantra-lite' ), '', array( 'response' => 400, 'back_link' => true ) ); }
				$token = bin2hex( random_bytes( 16 ) );
				set_transient( 'skhal_reveal_' . get_current_user_id() . '_' . $token, array( 'staff_id' => $id ), MINUTE_IN_SECONDS );
				wp_safe_redirect( add_query_arg( 'skhal_reveal', $token, admin_url( 'admin.php?page=skhal-staff' ) ) );
				exit;
			} elseif ( 'reset' === $operation ) {
				$code = self::normalise_code( sanitize_text_field( wp_unslash( $_POST['staff_code'] ?? '' ) ) );
				if ( ! preg_match( '/^[A-Z0-9_-]{4,32}$/', $code ) ) { wp_die( esc_html__( 'Use a 4–32 character code containing only letters, numbers, underscores or hyphens.', 'sridhatrikrishna-staff-attendance-yantra-lite' ), '', array( 'response' => 400, 'back_link' => true ) ); }
				$secret = self::encrypt_code( $code );
				if ( is_wp_error( $secret ) ) { wp_die( esc_html( $secret->get_error_message() ), '', array( 'response' => 500, 'back_link' => true ) ); }
				$result = $wpdb->update( self::staff_table(), array( 'code_hash' => self::code_hash( $code ), 'code_secret' => $secret ), array( 'id' => $id ), array( '%s', '%s' ), array( '%d' ) );
				if ( false === $result ) { wp_die( esc_html__( 'The new code was not saved. It may already be assigned.', 'sridhatrikrishna-staff-attendance-yantra-lite' ), '', array( 'response' => 400, 'back_link' => true ) ); }
			} else {
				wp_die( esc_html__( 'Invalid staff action.', 'sridhatrikrishna-staff-attendance-yantra-lite' ), '', array( 'response' => 400, 'back_link' => true ) );
			}
		}
		wp_safe_redirect( admin_url( 'admin.php?page=skhal-staff' ) );
		exit;
	}

	public static function date_range( $from, $to ) {
		$tz = wp_timezone();
		$a = DateTimeImmutable::createFromFormat( '!Y-m-d', $from, $tz );
		$b = DateTimeImmutable::createFromFormat( '!Y-m-d', $to, $tz );
		if ( ! $a || ! $b || $a->format( 'Y-m-d' ) !== $from || $b->format( 'Y-m-d' ) !== $to || $a > $b ) { return new WP_Error( 'dates', __( 'Choose valid dates, with the end date on or after the start date.', 'sridhatrikrishna-staff-attendance-yantra-lite' ) ); }
		$utc = new DateTimeZone( 'UTC' );
		return array( $a->setTimezone( $utc )->format( 'Y-m-d H:i:s' ), $b->modify( '+1 day' )->setTimezone( $utc )->format( 'Y-m-d H:i:s' ) );
	}

	private static function filters() {
		return array( sanitize_text_field( wp_unslash( $_GET['from'] ?? wp_date( 'Y-m-01' ) ) ), sanitize_text_field( wp_unslash( $_GET['to'] ?? wp_date( 'Y-m-d' ) ) ) );
	}

	public static function reports() {
		self::require_admin();
		global $wpdb;
		list( $from, $to ) = self::filters();
		$range = self::date_range( $from, $to );
		/* translators: %s is the WordPress site timezone. */
		$timezone_description = sprintf( __( 'Times: %s. Shifts are grouped by their check-in date; overnight check-outs retain their actual date. Working hours include the whole shift, with no break deductions.', 'sridhatrikrishna-staff-attendance-yantra-lite' ), wp_timezone_string() );
		?>
		<div class="wrap skhal-admin"><h1><?php esc_html_e( 'Sridhatrikrishna Staff Attendance Yantra – Lite — Reports', 'sridhatrikrishna-staff-attendance-yantra-lite' ); ?></h1>
		<p><?php echo esc_html( $timezone_description ); ?></p>
		<form method="get" class="skhal-filter"><input type="hidden" name="page" value="skhal-reports"><label><?php esc_html_e( 'From', 'sridhatrikrishna-staff-attendance-yantra-lite' ); ?> <input type="date" name="from" value="<?php echo esc_attr( $from ); ?>" required></label><label><?php esc_html_e( 'To', 'sridhatrikrishna-staff-attendance-yantra-lite' ); ?> <input type="date" name="to" value="<?php echo esc_attr( $to ); ?>" required></label><button class="button button-primary"><?php esc_html_e( 'Show shifts', 'sridhatrikrishna-staff-attendance-yantra-lite' ); ?></button></form>
		<?php if ( is_wp_error( $range ) ) : ?><p role="alert"><?php echo esc_html( $range->get_error_message() ); ?></p></div><?php return; endif;
		$page = max( 1, absint( $_GET['report_page'] ?? 1 ) );
		$table = self::table();
		$count = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE check_in_utc >= %s AND check_in_utc < %s', $table, $range[0], $range[1] ) );
		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i WHERE check_in_utc >= %s AND check_in_utc < %s ORDER BY id DESC LIMIT 50 OFFSET %d', $table, $range[0], $range[1], ( $page - 1 ) * 50 ) );
		/* translators: %d is the number of shifts in the selected date range. */
		$shift_count_label = sprintf( __( '%d shifts in this date range', 'sridhatrikrishna-staff-attendance-yantra-lite' ), $count );
		$csv = wp_nonce_url( add_query_arg( array( 'action' => 'skhal_csv', 'from' => $from, 'to' => $to ), admin_url( 'admin-post.php' ) ), 'skhal_csv' ); ?>
		<p><strong><?php echo esc_html( $shift_count_label ); ?></strong> <a class="button" href="<?php echo esc_url( $csv ); ?>"><?php esc_html_e( 'Download CSV', 'sridhatrikrishna-staff-attendance-yantra-lite' ); ?></a></p>
		<?php self::render_table( $rows, true ); self::pagination( $page, (int) ceil( $count / 50 ), 'report_page' ); ?>
		<p class="description"><?php esc_html_e( 'This Free edition records supervised staff-code attendance, not biometric or location-verified presence. No Pro purchase is required to keep using Free.', 'sridhatrikrishna-staff-attendance-yantra-lite' ); ?></p></div>
		<?php
	}

	private static function staff_name( $id ) {
		global $wpdb;
		$name = $wpdb->get_var( $wpdb->prepare( 'SELECT name FROM %i WHERE id=%d', self::staff_table(), $id ) );
		/* translators: %d is the database ID of a former staff member. */
		return $name ?: sprintf( __( 'Former staff #%d', 'sridhatrikrishna-staff-attendance-yantra-lite' ), $id );
	}

	private static function render_table( $rows, $names ) {
		?>
		<div class="skhal-scroll"><table class="skhal-table <?php echo $names ? 'widefat striped' : ''; ?>"><thead><tr><?php if ( $names ) : ?><th><?php esc_html_e( 'Employee', 'sridhatrikrishna-staff-attendance-yantra-lite' ); ?></th><?php endif; ?><th><?php esc_html_e( 'Check-in', 'sridhatrikrishna-staff-attendance-yantra-lite' ); ?></th><th><?php esc_html_e( 'Check-out', 'sridhatrikrishna-staff-attendance-yantra-lite' ); ?></th><th><?php esc_html_e( 'Hours (h:mm)', 'sridhatrikrishna-staff-attendance-yantra-lite' ); ?></th><th><?php esc_html_e( 'Status', 'sridhatrikrishna-staff-attendance-yantra-lite' ); ?></th></tr></thead><tbody>
		<?php if ( ! $rows ) : ?><tr><td colspan="<?php echo $names ? 5 : 4; ?>"><?php esc_html_e( 'No shifts recorded yet.', 'sridhatrikrishna-staff-attendance-yantra-lite' ); ?></td></tr><?php endif; ?>
		<?php foreach ( $rows as $row ) : ?><tr><?php if ( $names ) : ?><td><?php echo esc_html( self::staff_name( $row->staff_id ) ); ?></td><?php endif; ?><td><?php echo esc_html( self::format_time( $row->check_in_utc ) ); ?></td><td><?php echo esc_html( self::format_time( $row->check_out_utc ) ); ?></td><td><?php echo esc_html( self::duration( $row->check_in_utc, $row->check_out_utc ) ); ?></td><td><?php echo $row->check_out_utc ? esc_html__( 'Completed', 'sridhatrikrishna-staff-attendance-yantra-lite' ) : esc_html__( 'Open — not checked out', 'sridhatrikrishna-staff-attendance-yantra-lite' ); ?></td></tr><?php endforeach; ?>
		</tbody></table></div>
		<?php
	}

	private static function pagination( $current, $pages, $key ) {
		if ( $pages < 2 ) { return; }
		echo '<nav class="skhal-pages" aria-label="' . esc_attr__( 'Pagination', 'sridhatrikrishna-staff-attendance-yantra-lite' ) . '">';
		if ( $current > 1 ) { echo '<a class="button" href="' . esc_url( add_query_arg( $key, $current - 1 ) ) . '">' . esc_html__( 'Previous', 'sridhatrikrishna-staff-attendance-yantra-lite' ) . '</a> '; }
		/* translators: 1: current page number, 2: total number of pages. */
		echo esc_html( sprintf( __( 'Page %1$d of %2$d', 'sridhatrikrishna-staff-attendance-yantra-lite' ), $current, $pages ) );
		if ( $current < $pages ) { echo ' <a class="button" href="' . esc_url( add_query_arg( $key, $current + 1 ) ) . '">' . esc_html__( 'Next', 'sridhatrikrishna-staff-attendance-yantra-lite' ) . '</a>'; }
		echo '</nav>';
	}

	public static function safe_csv_cell( $value ) {
		$value = (string) $value;
		return preg_match( '/^[\x00-\x20]*[=+@-]/', $value ) ? "'" . $value : $value;
	}

	public static function csv() {
		self::require_admin();
		check_admin_referer( 'skhal_csv' );
		list( $from, $to ) = self::filters();
		$range = self::date_range( $from, $to );
		if ( is_wp_error( $range ) ) { wp_die( esc_html( $range->get_error_message() ) ); }
		nocache_headers();
		header( 'Content-Type: text/csv; charset=utf-8' );
		header( 'Content-Disposition: attachment; filename="attendance-lite-' . $from . '-to-' . $to . '.csv"' );
		$stream = fopen( 'php://output', 'w' );
		if ( false === $stream ) { exit; }
		echo "\xEF\xBB\xBF";
		fputcsv( $stream, array( 'Staff ID', 'Employee', 'Check-in (' . wp_timezone_string() . ')', 'Check-out (' . wp_timezone_string() . ')', 'Hours (h:mm)', 'Status' ) );
		global $wpdb;
		$last_id = 0;
		do {
			$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i WHERE check_in_utc >= %s AND check_in_utc < %s AND id > %d ORDER BY id LIMIT 500', self::table(), $range[0], $range[1], $last_id ) );
			foreach ( $rows as $row ) {
				fputcsv( $stream, array_map( array( __CLASS__, 'safe_csv_cell' ), array( $row->staff_id, self::staff_name( $row->staff_id ), self::format_time( $row->check_in_utc ), self::format_time( $row->check_out_utc ), self::duration( $row->check_in_utc, $row->check_out_utc ), $row->check_out_utc ? 'Completed' : 'Open' ) ) );
				$last_id = (int) $row->id;
			}
		} while ( count( $rows ) === 500 );
		exit;
	}

	public static function setup() {
		self::require_admin(); ?>
		<div class="wrap skhal-admin"><h1><?php esc_html_e( 'Set up Sridhatrikrishna Staff Attendance Yantra – Lite', 'sridhatrikrishna-staff-attendance-yantra-lite' ); ?></h1>
		<h2><?php esc_html_e( 'Your hospital or company name', 'sridhatrikrishna-staff-attendance-yantra-lite' ); ?></h2>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>"><input type="hidden" name="action" value="skhal_settings"><?php wp_nonce_field( 'skhal_settings' ); ?><label><?php esc_html_e( 'Organisation name', 'sridhatrikrishna-staff-attendance-yantra-lite' ); ?> <input type="text" class="regular-text" name="organisation_name" maxlength="100" required value="<?php echo esc_attr( self::organisation_name() ); ?>"></label> <button class="button button-primary"><?php esc_html_e( 'Save name', 'sridhatrikrishna-staff-attendance-yantra-lite' ); ?></button></form>
		<ol><li><?php esc_html_e( 'Test on a separate WordPress staging installation with sample staff data before using the plugin on a production site.', 'sridhatrikrishna-staff-attendance-yantra-lite' ); ?></li><li><?php esc_html_e( 'In WordPress Settings → General, select your timezone. For India use Kolkata. Records are stored in UTC and displayed in this timezone.', 'sridhatrikrishna-staff-attendance-yantra-lite' ); ?></li><li><?php esc_html_e( 'Under Sridhatrikrishna Staff Attendance Yantra – Lite → Staff, add each person and either type a unique code or generate one. Administrators can reveal each encrypted code when needed.', 'sridhatrikrishna-staff-attendance-yantra-lite' ); ?></li><li><?php esc_html_e( 'Create a private page containing the [skh_attendance] shortcode. Exclude it from host, CDN and page caches.', 'sridhatrikrishna-staff-attendance-yantra-lite' ); ?></li><li><?php esc_html_e( 'Keep an administrator signed in and physically present at the shared computer. Test check-in and check-out with a staff code, then review Reports and CSV.', 'sridhatrikrishna-staff-attendance-yantra-lite' ); ?></li></ol>
		<h2><?php esc_html_e( 'Free with no staff limit', 'sridhatrikrishna-staff-attendance-yantra-lite' ); ?></h2><p><?php esc_html_e( 'There is no expiry, payment requirement, external API or plugin-imposed limit on enabled workers. This edition has no biometric enrollment, video capture, GPS, device binding, payroll or scheduled email.', 'sridhatrikrishna-staff-attendance-yantra-lite' ); ?></p>
		<h2><?php esc_html_e( 'Pro and Advanced Pro editions', 'sridhatrikrishna-staff-attendance-yantra-lite' ); ?></h2><p><?php esc_html_e( 'Pro is being prepared for verified attendance with administrator-approved enrollment, attendance-event face checks, location rules and expanded auditing. Advanced Pro is planned to add explicit-permission work-hours location visibility through a companion app. These are separate products and are not included or locked inside this plugin.', 'sridhatrikrishna-staff-attendance-yantra-lite' ); ?></p>
		<h2><?php esc_html_e( 'Privacy and retention', 'sridhatrikrishna-staff-attendance-yantra-lite' ); ?></h2><p><?php esc_html_e( 'The plugin stores staff names, keyed one-way code hashes, encrypted staff codes and shift timestamps in its own tables. Only administrators can deliberately reveal a code. Protect administrator accounts, WordPress salts and backups. Disabling a staff member or deactivating/removing the plugin does not erase records. Apply your retention policy and handle access or erasure requests deliberately; this release does not supply automated erasure.', 'sridhatrikrishna-staff-attendance-yantra-lite' ); ?></p>
		<p><strong><?php esc_html_e( 'Version 0.5.6. Test on a staging site, maintain backups, and review the privacy and security documentation before production use.', 'sridhatrikrishna-staff-attendance-yantra-lite' ); ?></strong></p></div>
		<?php
	}

	public static function handle_settings() {
		self::require_admin();
		check_admin_referer( 'skhal_settings' );
		$name = sanitize_text_field( wp_unslash( $_POST['organisation_name'] ?? '' ) );
		if ( '' === $name || strlen( $name ) > 400 || ( function_exists( 'mb_strlen' ) ? mb_strlen( $name ) : strlen( $name ) ) > 100 ) { wp_die( esc_html__( 'Enter an organisation name of 1–100 characters.', 'sridhatrikrishna-staff-attendance-yantra-lite' ) ); }
		update_option( 'skhal_organisation_name', $name, false );
		wp_safe_redirect( admin_url( 'admin.php?page=skhal-setup' ) );
		exit;
	}

	public static function privacy_notice() {
		if ( function_exists( 'wp_add_privacy_policy_content' ) ) {
			wp_add_privacy_policy_content( 'Sridhatrikrishna Staff Attendance Yantra – Lite', '<p>' . esc_html__( 'Sridhatrikrishna Staff Attendance Yantra – Lite records staff names, keyed one-way code hashes, encrypted staff codes and check-in/check-out timestamps. Administrators can deliberately reveal codes, view reports and export CSV. Protect administrator accounts, WordPress salts and backups. The shared-computer page requires an administrator session. It does not collect faces, video, precise location, device fingerprints or IP addresses, or transmit attendance data to an external service. Records remain when staff access is disabled or the plugin is removed. Specify your workplace purpose, access controls, retention period and rights-request process here.', 'sridhatrikrishna-staff-attendance-yantra-lite' ) . '</p>' );
		}
	}
}

register_activation_hook( __FILE__, array( 'SKHAL_Plugin', 'activate' ) );
add_action( 'plugins_loaded', array( 'SKHAL_Plugin', 'boot' ) );
