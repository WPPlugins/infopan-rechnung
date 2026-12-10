<?php
/**
 * Uninstall. Data is only deleted when the administrator chose this in the settings, and never while
 * Infopan Rechnung Pro (which uses the same invoices) is installed.
 *
 * @package Infopan_Rechnung
 */

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

delete_option( 'infopan_rechnung_version' );
delete_option( 'infopan_rechnung_hide_info_card' );
delete_option( 'infopan_rechnung_hide_more_plugins' );
delete_option( 'infopan_rechnung_flush_rewrite' );

$infopan_rechnung_delete = get_option( 'infopan_rechnung_delete_data', 'no' );
delete_option( 'infopan_rechnung_delete_data' );

if ( 'yes' !== $infopan_rechnung_delete || is_dir( WP_PLUGIN_DIR . '/infopan-muhasebe-fatura' ) ) {
	return;
}

global $wpdb;
// Archive folder (uploads/infopan-invoices-<key>).
$infopan_rechnung_key = (string) get_option( 'imf_storage_key', '' );
if ( preg_match( '/^[a-z0-9]{24}$/', $infopan_rechnung_key ) ) {
	require_once ABSPATH . 'wp-admin/includes/class-wp-filesystem-base.php';
	require_once ABSPATH . 'wp-admin/includes/class-wp-filesystem-direct.php';
	$infopan_rechnung_upload = wp_upload_dir( null, false );
	$infopan_rechnung_dir    = trailingslashit( $infopan_rechnung_upload['basedir'] ) . 'infopan-invoices-' . $infopan_rechnung_key;
	if ( is_dir( $infopan_rechnung_dir ) ) {
		$infopan_rechnung_fs = new WP_Filesystem_Direct( null );
		$infopan_rechnung_fs->rmdir( $infopan_rechnung_dir, true );
	}
}
// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange -- removes the plugin's own tables on request.
$wpdb->query( $wpdb->prepare( 'DROP TABLE IF EXISTS %i', $wpdb->prefix . 'imf_invoices' ) );
$wpdb->query( $wpdb->prepare( 'DROP TABLE IF EXISTS %i', $wpdb->prefix . 'imf_logs' ) );
// phpcs:enable
delete_option( 'imf_settings' );
delete_option( 'imf_storage_key' );
