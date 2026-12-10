<?php
/**
 * Invoice archive on the own server.
 *
 * PDF files are kept in a folder with an unguessable name inside wp-content/uploads
 * (uploads/infopan-invoices-<random>), protected with deny-all files for Apache and IIS. Files are only sent through
 * permission-checked download handlers. The folder and its key are shared with Pro.
 *
 * @package Infopan_Rechnung
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Storage.
 */
class Infopan_Rechnung_Storage {

	const KEY_OPTION = 'imf_storage_key';
	const DIR_PREFIX = 'infopan-invoices';

	/**
	 * Filesystem (direct access to the own uploads folder).
	 *
	 * @return WP_Filesystem_Direct
	 */
	public static function fs() {
		static $fs = null;
		if ( null === $fs ) {
			require_once ABSPATH . 'wp-admin/includes/class-wp-filesystem-base.php';
			require_once ABSPATH . 'wp-admin/includes/class-wp-filesystem-direct.php';
			$fs = new WP_Filesystem_Direct( null );
		}
		return $fs;
	}

	/**
	 * File permissions for new files (WordPress default when FS_CHMOD_FILE is not set).
	 *
	 * @return int
	 */
	public static function mode() {
		return defined( 'FS_CHMOD_FILE' ) ? FS_CHMOD_FILE : ( fileperms( ABSPATH . 'index.php' ) & 0777 | 0644 );
	}

	/**
	 * Random folder key (created once).
	 *
	 * @return string
	 */
	public static function key() {
		$key = (string) get_option( self::KEY_OPTION, '' );
		if ( ! preg_match( '/^[a-z0-9]{24}$/', $key ) ) {
			$key = strtolower( wp_generate_password( 24, false, false ) );
			update_option( self::KEY_OPTION, $key, false );
		}
		return $key;
	}

	/**
	 * Archive folder.
	 *
	 * @return string
	 */
	public static function base_dir() {
		$upload = wp_upload_dir( null, false );
		return wp_normalize_path( trailingslashit( $upload['basedir'] ) . self::DIR_PREFIX . '-' . self::key() );
	}

	/**
	 * Create and protect the archive folder.
	 *
	 * @return string
	 */
	public static function ensure_base_dir() {
		$dir = self::base_dir();
		if ( ! is_dir( $dir ) ) {
			wp_mkdir_p( $dir );
		}
		self::protect_dir( $dir );
		return $dir;
	}

	/**
	 * Write deny-all files into a folder.
	 *
	 * @param string $dir Folder.
	 */
	public static function protect_dir( $dir ) {
		if ( ! is_dir( $dir ) ) {
			return;
		}
		$files = array(
			'.htaccess'  => "# Invoice archive - no direct access\n<IfModule mod_authz_core.c>\nRequire all denied\n</IfModule>\n<IfModule !mod_authz_core.c>\nOrder allow,deny\nDeny from all\n</IfModule>\n",
			'index.php'  => "<?php\n// Silence is golden.\n",
			'index.html' => '',
			'web.config' => "<?xml version=\"1.0\" encoding=\"UTF-8\"?>\n<configuration><system.webServer><authorization><deny users=\"*\" /></authorization></system.webServer></configuration>\n",
		);
		$fs = self::fs();
		foreach ( $files as $name => $content ) {
			$path = trailingslashit( $dir ) . $name;
			if ( ! $fs->exists( $path ) || $fs->get_contents( $path ) !== $content ) {
				$fs->put_contents( $path, $content, self::mode() );
			}
		}
	}

	/**
	 * Path for a new PDF (year/month subfolders).
	 *
	 * @param string $number   Invoice number.
	 * @param int    $order_id Order ID.
	 * @return string
	 */
	public static function pdf_path( $number, $order_id = 0 ) {
		$dir = self::ensure_base_dir() . '/' . current_time( 'Y' );
		if ( 'yes' === Infopan_Rechnung_Settings::get( 'pdf_archive_by_month', 'yes' ) ) {
			$dir .= '/' . current_time( 'm' );
		}
		if ( ! is_dir( $dir ) ) {
			wp_mkdir_p( $dir );
		}
		if ( ! file_exists( $dir . '/index.php' ) ) {
			self::fs()->put_contents( $dir . '/index.php', "<?php\n// Silence is golden.\n", self::mode() );
		}
		return trailingslashit( $dir ) . sanitize_file_name( $number . '-' . absint( $order_id ) . '.pdf' );
	}

	/**
	 * Is the path inside the archive (current folder or the older unprotected folder of early Pro versions)?
	 *
	 * @param string $path Path.
	 * @return bool
	 */
	public static function is_archive_path( $path ) {
		$path = wp_normalize_path( (string) $path );
		if ( '' === $path || false !== strpos( $path, '..' ) ) {
			return false;
		}
		$upload = wp_upload_dir( null, false );
		$legacy = wp_normalize_path( trailingslashit( $upload['basedir'] ) . self::DIR_PREFIX );
		foreach ( array( self::base_dir(), $legacy ) as $base ) {
			if ( 0 === strpos( $path, trailingslashit( $base ) ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Write a file atomically.
	 *
	 * @param string $path  Target.
	 * @param string $bytes Content.
	 * @return bool
	 */
	public static function write( $path, $bytes ) {
		$fs  = self::fs();
		$tmp = $path . '.' . strtolower( wp_generate_password( 8, false, false ) ) . '.tmp';
		if ( ! $fs->put_contents( $tmp, $bytes, self::mode() ) ) {
			return (bool) $fs->put_contents( $path, $bytes, self::mode() );
		}
		if ( ! $fs->move( $tmp, $path, true ) ) {
			$ok = $fs->copy( $tmp, $path, true, self::mode() );
			wp_delete_file( $tmp );
			return (bool) $ok;
		}
		return true;
	}

	/**
	 * Send a PDF from the archive to the browser and stop.
	 *
	 * @param string $path          Archive path.
	 * @param string $download_name File name for the browser.
	 */
	public static function send_pdf( $path, $download_name ) {
		if ( ! self::is_archive_path( $path ) || ! is_file( $path ) ) {
			wp_die( esc_html__( 'The PDF file was not found.', 'infopan-rechnung' ), '', array( 'response' => 404 ) );
		}
		nocache_headers();
		header( 'Content-Type: application/pdf' );
		header( 'X-Content-Type-Options: nosniff' );
		header( 'X-Robots-Tag: noindex, nofollow' );
		header( 'Content-Disposition: attachment; filename="' . sanitize_file_name( $download_name ) . '"' );
		header( 'Content-Length: ' . filesize( $path ) );
		readfile( $path ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_readfile -- streams a PDF from the protected archive after the permission check.
		exit;
	}
}
