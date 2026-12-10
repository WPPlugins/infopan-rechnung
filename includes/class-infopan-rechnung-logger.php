<?php
/**
 * Activity log (append-only; entries are never changed or deleted by the plugin).
 *
 * @package Infopan_Rechnung
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Logger.
 */
class Infopan_Rechnung_Logger {

	/**
	 * Write a log entry.
	 *
	 * @param string $object_type Object type (invoice, order, settings, system).
	 * @param int    $object_id   Object ID.
	 * @param string $action      Action key.
	 * @param string $message     Message (English, stored as written).
	 * @param array  $data        Extra data.
	 */
	public static function log( $object_type, $object_id, $action, $message = '', $data = array() ) {
		global $wpdb;
		$ip = isset( $_SERVER['REMOTE_ADDR'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) ) : '';
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- own log table, insert only.
		$wpdb->insert(
			$wpdb->prefix . 'imf_logs',
			array(
				'object_type' => sanitize_key( $object_type ),
				'object_id'   => $object_id ? absint( $object_id ) : null,
				'action'      => sanitize_key( $action ),
				'user_id'     => get_current_user_id(),
				'ip_address'  => $ip,
				'message'     => sanitize_textarea_field( (string) $message ),
				'data_json'   => wp_json_encode( $data ),
				'created_at'  => current_time( 'mysql' ),
			)
		);
	}
}
