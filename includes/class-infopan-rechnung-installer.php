<?php
/**
 * Database tables and default settings.
 *
 * The table and option names are shared with Infopan Rechnung Pro (a separate plugin), so that a shop can switch
 * between the two plugins without losing invoices, invoice numbers or settings.
 *
 * @package Infopan_Rechnung
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Installer.
 */
class Infopan_Rechnung_Installer {

	/** Option holding the installed version of this plugin (Pro uses its own option). */
	const VERSION_OPTION = 'infopan_rechnung_version';

	/**
	 * Create or update the tables and add the default settings (existing settings are never overwritten).
	 */
	public static function install() {
		global $wpdb;
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		$charset       = $wpdb->get_charset_collate();
		$invoice_table = $wpdb->prefix . 'imf_invoices';
		$log_table     = $wpdb->prefix . 'imf_logs';

		// Same schema as Pro: every column exists, even if the free plugin does not use it.
		$sql_invoices = "CREATE TABLE $invoice_table (
			id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
			invoice_number VARCHAR(80) NOT NULL,
			order_id BIGINT UNSIGNED NULL,
			customer_id BIGINT UNSIGNED NULL,
			customer_name VARCHAR(255) NULL,
			customer_email VARCHAR(255) NULL,
			invoice_type VARCHAR(40) NOT NULL DEFAULT 'rechnung',
			status VARCHAR(40) NOT NULL DEFAULT 'created',
			currency VARCHAR(10) NULL,
			net_total DECIMAL(18,4) NOT NULL DEFAULT 0,
			tax_total DECIMAL(18,4) NOT NULL DEFAULT 0,
			gross_total DECIMAL(18,4) NOT NULL DEFAULT 0,
			pdf_path TEXT NULL,
			pdf_hash VARCHAR(128) NULL,
			data_json LONGTEXT NULL,
			created_by BIGINT UNSIGNED NULL,
			created_at DATETIME NOT NULL,
			cancelled_at DATETIME NULL,
			cancellation_reason TEXT NULL,
			parent_invoice_id BIGINT UNSIGNED NULL,
			paid_status VARCHAR(40) NOT NULL DEFAULT 'paid',
			paid_at DATETIME NULL,
			payment_method VARCHAR(120) NULL,
			due_date DATE NULL,
			reminder_level TINYINT UNSIGNED NOT NULL DEFAULT 0,
			last_reminder_at DATETIME NULL,
			storno_pdf_path TEXT NULL,
			storno_pdf_hash VARCHAR(128) NULL,
			PRIMARY KEY  (id),
			UNIQUE KEY invoice_number (invoice_number),
			KEY order_id (order_id),
			KEY status (status)
		) $charset;";

		$sql_logs = "CREATE TABLE $log_table (
			id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
			object_type VARCHAR(60) NOT NULL,
			object_id BIGINT UNSIGNED NULL,
			action VARCHAR(100) NOT NULL,
			user_id BIGINT UNSIGNED NULL,
			ip_address VARCHAR(80) NULL,
			message TEXT NULL,
			data_json LONGTEXT NULL,
			created_at DATETIME NOT NULL,
			PRIMARY KEY  (id),
			KEY object_type (object_type),
			KEY object_id (object_id),
			KEY action (action)
		) $charset;";

		dbDelta( $sql_invoices );
		dbDelta( $sql_logs );

		if ( false === get_option( Infopan_Rechnung_Settings::OPTION ) ) {
			add_option( Infopan_Rechnung_Settings::OPTION, Infopan_Rechnung_Settings::defaults() );
		}
		Infopan_Rechnung_Storage::ensure_base_dir();
		update_option( self::VERSION_OPTION, INFOPAN_RECHNUNG_VERSION, false );
	}

	/**
	 * Run the installer once after an update of this plugin, and refresh rewrite rules after activation.
	 */
	public static function maybe_upgrade() {
		if ( get_option( self::VERSION_OPTION ) !== INFOPAN_RECHNUNG_VERSION ) {
			self::install();
			update_option( 'infopan_rechnung_flush_rewrite', 1, false ); // 1.0.1: the customer account endpoint was removed.
		}
		if ( get_option( 'infopan_rechnung_flush_rewrite' ) ) {
			delete_option( 'infopan_rechnung_flush_rewrite' );
			add_action( 'init', 'flush_rewrite_rules', 99, 0 );
		}
	}
}
