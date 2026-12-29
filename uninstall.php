<?php
/**
 * Uninstall: remove settings, results, log, scheduled events and the quarantine folder,
 * unless the user chose to keep them.
 *
 * @package ExZaltedSiteRescuer
 */

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

$site_rescuer_settings = get_option( 'site_rescuer_settings', array() );
if ( ! empty( $site_rescuer_settings['keep_on_delete'] ) ) {
	return;
}

wp_clear_scheduled_hook( 'site_rescuer_scheduled_scan' );
wp_clear_scheduled_hook( 'site_rescuer_continue_scan' );

$site_rescuer_qdir = get_option( 'site_rescuer_qdir' );
if ( $site_rescuer_qdir && is_dir( $site_rescuer_qdir ) && false !== strpos( wp_normalize_path( $site_rescuer_qdir ), '/site-rescuer-' ) ) {
	require_once ABSPATH . 'wp-admin/includes/file.php';
	if ( 'direct' === get_filesystem_method() && WP_Filesystem() ) {
		global $wp_filesystem;
		$wp_filesystem->delete( $site_rescuer_qdir, true );
	}
}

foreach ( array( 'settings', 'results', 'log', 'ignored', 'quarantine', 'qdir', 'scan_state', 'clean_state' ) as $site_rescuer_key ) {
	delete_option( 'site_rescuer_' . $site_rescuer_key );
}
