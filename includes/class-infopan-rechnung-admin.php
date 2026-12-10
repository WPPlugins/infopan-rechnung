<?php
/**
 * Admin pages: invoice list, settings and activity log (WooCommerce → Invoices).
 *
 * @package Infopan_Rechnung
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Admin.
 */
class Infopan_Rechnung_Admin {

	const PAGE = 'infopan-rechnung';

	/** Link to the Pro product page (opens only when clicked; no data is sent). */
	const PRO_URL = 'https://infopan.de/programme/rechnung/';

	/**
	 * Our plugins on WordPress.org (author profile).
	 */
	const MORE_PLUGINS_URL = 'https://profiles.wordpress.org/ozkaya32/#content-plugins';

	/**
	 * Register hooks.
	 */
	public static function init() {
		add_action( 'admin_menu', array( __CLASS__, 'menu' ), 60 );
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'assets' ) );
		add_action( 'admin_notices', array( __CLASS__, 'flash_notice' ) );
		add_action( 'admin_post_infopan_rechnung_save_settings', array( __CLASS__, 'save_settings' ) );
		add_action( 'admin_post_infopan_rechnung_pdf', array( __CLASS__, 'download' ) );
		add_action( 'admin_post_infopan_rechnung_preview', array( __CLASS__, 'preview' ) );
		add_action( 'admin_post_infopan_rechnung_info_card', array( __CLASS__, 'toggle_info_card' ) );
		add_action( 'admin_post_infopan_rechnung_more_plugins', array( __CLASS__, 'hide_more_plugins' ) );
		add_filter( 'plugin_action_links_' . plugin_basename( INFOPAN_RECHNUNG_FILE ), array( __CLASS__, 'action_links' ) );
	}

	/**
	 * Submenu under WooCommerce.
	 */
	public static function menu() {
		add_submenu_page( 'woocommerce', __( 'Invoices', 'infopan-rechnung' ), __( 'Invoices', 'infopan-rechnung' ), 'manage_woocommerce', self::PAGE, array( __CLASS__, 'render' ) );
	}

	/**
	 * "Settings" link in the plugin list.
	 *
	 * @param array $links Links.
	 * @return array
	 */
	public static function action_links( $links ) {
		array_unshift( $links, '<a href="' . esc_url( self::url( 'settings' ) ) . '">' . esc_html__( 'Settings', 'infopan-rechnung' ) . '</a>' );
		return $links;
	}

	/**
	 * Page URL.
	 *
	 * @param string $tab  Tab.
	 * @param array  $args Extra args.
	 * @return string
	 */
	public static function url( $tab = 'invoices', $args = array() ) {
		return add_query_arg( array_merge( array( 'page' => self::PAGE, 'tab' => $tab ), $args ), admin_url( 'admin.php' ) );
	}

	/**
	 * Download URL of a document.
	 *
	 * @param int $id Invoice ID.
	 * @return string
	 */
	public static function download_url( $id ) {
		return wp_nonce_url( admin_url( 'admin-post.php?action=infopan_rechnung_pdf&id=' . absint( $id ) ), 'infopan_rechnung_pdf_' . absint( $id ) );
	}

	/**
	 * Styles and scripts (only on the plugin page and order screens).
	 *
	 * @param string $hook Hook suffix.
	 */
	public static function assets( $hook ) {
		$screen   = get_current_screen();
		$is_page  = 'woocommerce_page_' . self::PAGE === $hook;
		$is_order = $screen && ( 'shop_order' === $screen->id || 'edit-shop_order' === $screen->id || 'woocommerce_page_wc-orders' === $screen->id );
		if ( ! $is_page && ! $is_order ) {
			return;
		}
		wp_enqueue_style( 'infopan-rechnung-admin', INFOPAN_RECHNUNG_URL . 'assets/admin.css', array(), INFOPAN_RECHNUNG_VERSION );
		if ( $is_page ) {
			wp_enqueue_media();
			wp_enqueue_style( 'wp-color-picker' );
			wp_enqueue_script( 'infopan-rechnung-admin', INFOPAN_RECHNUNG_URL . 'assets/admin.js', array( 'jquery', 'wp-color-picker' ), INFOPAN_RECHNUNG_VERSION, true );
			wp_localize_script(
				'infopan-rechnung-admin',
				'infopanRechnung',
				array(
					'chooseLogo' => __( 'Choose logo', 'infopan-rechnung' ),
					'useLogo'    => __( 'Use this image', 'infopan-rechnung' ),
				)
			);
		}
	}

	/**
	 * One-time admin message (per user, survives the redirect).
	 *
	 * @param string $type    success|warning|error.
	 * @param string $message Message.
	 */
	public static function flash( $type, $message ) {
		set_transient( 'infopan_rechnung_flash_' . get_current_user_id(), array( $type, (string) $message ), 120 );
	}

	/**
	 * Show the flash message.
	 */
	public static function flash_notice() {
		$key   = 'infopan_rechnung_flash_' . get_current_user_id();
		$flash = get_transient( $key );
		if ( ! is_array( $flash ) ) {
			return;
		}
		delete_transient( $key );
		$type = in_array( $flash[0], array( 'success', 'warning', 'error' ), true ) ? $flash[0] : 'info';
		echo '<div class="notice notice-' . esc_attr( $type ) . ' is-dismissible"><p>' . esc_html( $flash[1] ) . '</p></div>';
	}

	/**
	 * Document type label (documents created with Pro are shown read-only).
	 *
	 * @param string $type Type.
	 * @return string
	 */
	public static function type_label( $type ) {
		$labels = array(
			'rechnung'     => __( 'Invoice', 'infopan-rechnung' ),
			'storno'       => __( 'Cancellation', 'infopan-rechnung' ),
			'gutschrift'   => __( 'Credit note', 'infopan-rechnung' ),
			'angebot'      => __( 'Quote', 'infopan-rechnung' ),
			'lieferschein' => __( 'Delivery note', 'infopan-rechnung' ),
			'mahnung'      => __( 'Payment reminder', 'infopan-rechnung' ),
		);
		return $labels[ $type ] ?? ucfirst( (string) $type );
	}

	/**
	 * Other documents of an order (cancelled invoices, documents created with Pro).
	 *
	 * @param int $order_id   Order ID.
	 * @param int $exclude_id Invoice to skip.
	 * @return array
	 */
	public static function other_documents( $order_id, $exclude_id ) {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- own table.
		return (array) $wpdb->get_results( $wpdb->prepare( 'SELECT id, invoice_number, invoice_type, status FROM %i WHERE order_id = %d AND id != %d ORDER BY id ASC', Infopan_Rechnung_Invoice::table(), absint( $order_id ), absint( $exclude_id ) ) );
	}

	/**
	 * Admin download of any archived document.
	 */
	public static function download() {
		$id = isset( $_GET['id'] ) ? absint( $_GET['id'] ) : 0;
		check_admin_referer( 'infopan_rechnung_pdf_' . $id );
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_die( esc_html__( 'You are not allowed to do this.', 'infopan-rechnung' ), '', array( 'response' => 403 ) );
		}
		$ready = Infopan_Rechnung_Invoice::ensure_pdf( $id );
		if ( true !== $ready ) {
			wp_die( esc_html( $ready->get_error_message() ), '', array( 'response' => 404 ) );
		}
		$invoice = Infopan_Rechnung_Invoice::get( $id );
		Infopan_Rechnung_Logger::log( 'invoice', $id, 'invoice_downloaded', 'Invoice downloaded in the admin.', array() );
		Infopan_Rechnung_Storage::send_pdf( $invoice->pdf_path, $invoice->invoice_number . '.pdf' );
	}

	/**
	 * Sample PDF with the current settings (not saved, no number used).
	 */
	public static function preview() {
		check_admin_referer( 'infopan_rechnung_preview' );
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_die( esc_html__( 'You are not allowed to do this.', 'infopan-rechnung' ), '', array( 'response' => 403 ) );
		}
		$s        = Infopan_Rechnung_Settings::get();
		$lang     = 'de';
		$s['pdf_template'] = 'modern';
		$items    = array(
			array( 'line_type' => 'product', 'name' => 'Musterartikel', 'sku' => 'A-100', 'qty' => 2, 'tax_rate' => 19, 'subtotal' => '84.03', 'subtotal_tax' => '15.97', 'tax' => '15.97', 'total_net' => '84.03', 'total' => '100.00' ),
			array( 'line_type' => 'product', 'name' => 'Musterbuch', 'sku' => 'B-200', 'qty' => 1, 'tax_rate' => 7, 'subtotal' => '18.69', 'subtotal_tax' => '1.31', 'tax' => '1.31', 'total_net' => '18.69', 'total' => '20.00' ),
		);
		$data     = array(
			'invoice_number'     => Infopan_Rechnung_Invoice::format_number( $s['invoice_number_pattern'], $s['invoice_prefix'], max( 1, absint( $s['invoice_next_number'] ) ), max( 3, absint( $s['invoice_digits'] ) ) ),
			'invoice_type'       => 'rechnung',
			'invoice_date'       => current_time( 'Y-m-d' ),
			'delivery_date'      => current_time( 'Y-m-d' ),
			'due_date'           => gmdate( 'Y-m-d', time() + absint( $s['payment_terms_days'] ) * DAY_IN_SECONDS ),
			'order_number'       => '1001',
			'order_date'         => current_time( 'Y-m-d' ),
			'payment_method'     => 'Überweisung',
			'currency'           => get_woocommerce_currency(),
			'prices_include_tax' => 1,
			'invoice_language'   => $lang,
			'company'            => array_merge( $s, array( 'seller_country' => Infopan_Rechnung_Invoice::seller_country() ) ),
			'customer'           => array( 'name' => 'Erika Mustermann', 'address_1' => 'Musterstraße 1', 'postcode' => '12345', 'city' => 'Musterstadt', 'country' => Infopan_Rechnung_Invoice::seller_country() ),
			'items'              => $items,
			'tax_breakdown'      => Infopan_Rechnung_Invoice::tax_breakdown( $items ),
			'tax_notes'          => array(),
			'totals'             => array( 'net' => '102.72', 'tax' => '17.28', 'gross' => '120.00', 'discount' => '0', 'discount_tax' => '0' ),
		);
		$bytes = Infopan_Rechnung_Invoice::render_pdf( $data );
		nocache_headers();
		header( 'Content-Type: application/pdf' );
		header( 'Content-Disposition: inline; filename="preview.pdf"' );
		echo $bytes; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- binary PDF built by the plugin.
		exit;
	}

	/**
	 * Save the settings form.
	 */
	public static function save_settings() {
		check_admin_referer( 'infopan_rechnung_save_settings' );
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_die( esc_html__( 'You are not allowed to do this.', 'infopan-rechnung' ), '', array( 'response' => 403 ) );
		}
		$input = isset( $_POST['infopan_rechnung'] ) && is_array( $_POST['infopan_rechnung'] ) ? wp_unslash( $_POST['infopan_rechnung'] ) : array(); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- every field is sanitized in Infopan_Rechnung_Settings::sanitize().
		Infopan_Rechnung_Settings::update( Infopan_Rechnung_Settings::sanitize( (array) $input ) );
		update_option( 'infopan_rechnung_delete_data', ! empty( $_POST['infopan_rechnung_delete_data'] ) ? 'yes' : 'no', false );
		update_option( 'infopan_rechnung_hide_info_card', ! empty( $_POST['infopan_rechnung_show_info_card'] ) ? 'no' : 'yes', false );
		self::flash( 'success', __( 'Settings saved.', 'infopan-rechnung' ) );
		wp_safe_redirect( self::url( 'settings' ) );
		exit;
	}

	/**
	 * Hide (or show) the information card.
	 */
	public static function toggle_info_card() {
		check_admin_referer( 'infopan_rechnung_info_card' );
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_die( esc_html__( 'You are not allowed to do this.', 'infopan-rechnung' ), '', array( 'response' => 403 ) );
		}
		update_option( 'infopan_rechnung_hide_info_card', 'yes', false );
		wp_safe_redirect( self::url( 'invoices' ) );
		exit;
	}

	/**
	 * Hide the "More plugins by Infopan" line on the settings page.
	 */
	public static function hide_more_plugins() {
		check_admin_referer( 'infopan_rechnung_more_plugins' );
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_die( esc_html__( 'You are not allowed to do this.', 'infopan-rechnung' ), '', array( 'response' => 403 ) );
		}
		update_option( 'infopan_rechnung_hide_more_plugins', 'yes', false );
		wp_safe_redirect( self::url( 'settings' ) );
		exit;
	}

	/**
	 * Page.
	 */
	public static function render() {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			return;
		}
		$tab  = isset( $_GET['tab'] ) ? sanitize_key( wp_unslash( $_GET['tab'] ) ) : 'invoices'; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- tab switch only.
		$tabs = array(
			'invoices' => __( 'Invoices', 'infopan-rechnung' ),
			'settings' => __( 'Settings', 'infopan-rechnung' ),
		);
		$tab  = isset( $tabs[ $tab ] ) ? $tab : 'invoices';
		echo '<div class="wrap infopan-rechnung">';
		echo '<h1>' . esc_html__( 'Invoices', 'infopan-rechnung' ) . '</h1>';
		echo '<nav class="nav-tab-wrapper">';
		foreach ( $tabs as $key => $label ) {
			echo '<a class="nav-tab' . ( $key === $tab ? ' nav-tab-active' : '' ) . '" href="' . esc_url( self::url( $key ) ) . '">' . esc_html( $label ) . '</a>';
		}
		echo '</nav>';
		if ( 'settings' === $tab ) {
			self::render_settings();
		} else {
			self::render_invoices();
		}
		echo '</div>';
	}

	/**
	 * Invoice list.
	 */
	private static function render_invoices() {
		$paged = isset( $_GET['paged'] ) ? max( 1, absint( $_GET['paged'] ) ) : 1; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- paging only.
		list( $rows, $total ) = Infopan_Rechnung_Invoice::query( $paged, 20 );

		if ( 'yes' !== get_option( 'infopan_rechnung_hide_info_card', 'no' ) ) {
			echo '<div class="infopan-rechnung-card infopan-rechnung-info">';
			echo '<p>' . esc_html__( 'Need more? Pro is available as a separate plugin.', 'infopan-rechnung' ) . ' <a href="' . esc_url( self::pro_link( 'info-card' ) ) . '" target="_blank" rel="noopener">' . esc_html__( 'Compare free and Pro', 'infopan-rechnung' ) . '</a></p>';
			echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '"><input type="hidden" name="action" value="infopan_rechnung_info_card">';
			wp_nonce_field( 'infopan_rechnung_info_card' );
			echo '<button type="submit" class="button-link">' . esc_html__( 'Hide', 'infopan-rechnung' ) . '</button></form>';
			echo '</div>';
		}

		if ( ! $rows ) {
			echo '<div class="infopan-rechnung-empty"><p>' . esc_html__( 'No invoices yet. Invoices are created automatically for new orders, or with “+ Invoice” in the order list.', 'infopan-rechnung' ) . '</p></div>';
			return;
		}
		echo '<table class="widefat striped infopan-rechnung-table"><thead><tr>';
		foreach ( array( __( 'Number', 'infopan-rechnung' ), __( 'Type', 'infopan-rechnung' ), __( 'Date', 'infopan-rechnung' ), __( 'Order', 'infopan-rechnung' ), __( 'Customer', 'infopan-rechnung' ), __( 'Total', 'infopan-rechnung' ), __( 'Status', 'infopan-rechnung' ), '' ) as $head ) {
			echo '<th>' . esc_html( $head ) . '</th>';
		}
		echo '</tr></thead><tbody>';
		foreach ( $rows as $row ) {
			$order_link = '';
			if ( $row->order_id ) {
				$order      = wc_get_order( $row->order_id );
				$order_link = $order ? '<a href="' . esc_url( $order->get_edit_order_url() ) . '">#' . esc_html( $order->get_order_number() ) . '</a>' : '#' . esc_html( (string) $row->order_id );
			}
			if ( 'cancelled' === $row->status ) {
				$status = __( 'Cancelled', 'infopan-rechnung' );
			} elseif ( 'rechnung' === $row->invoice_type ) {
				$status = 'paid' === $row->paid_status ? __( 'Paid', 'infopan-rechnung' ) : __( 'Open', 'infopan-rechnung' );
			} else {
				$status = '';
			}
			echo '<tr>';
			echo '<td data-label="' . esc_attr__( 'Number', 'infopan-rechnung' ) . '"><strong>' . esc_html( $row->invoice_number ) . '</strong></td>';
			echo '<td data-label="' . esc_attr__( 'Type', 'infopan-rechnung' ) . '">' . esc_html( self::type_label( $row->invoice_type ) ) . '</td>';
			echo '<td data-label="' . esc_attr__( 'Date', 'infopan-rechnung' ) . '">' . esc_html( mysql2date( get_option( 'date_format' ), $row->created_at ) ) . '</td>';
			echo '<td data-label="' . esc_attr__( 'Order', 'infopan-rechnung' ) . '">' . wp_kses_post( $order_link ) . '</td>';
			echo '<td data-label="' . esc_attr__( 'Customer', 'infopan-rechnung' ) . '">' . esc_html( $row->customer_name ) . '<br><small>' . esc_html( $row->customer_email ) . '</small></td>';
			echo '<td data-label="' . esc_attr__( 'Total', 'infopan-rechnung' ) . '">' . wp_kses_post( wc_price( (float) $row->gross_total, array( 'currency' => $row->currency ) ) ) . '</td>';
			echo '<td data-label="' . esc_attr__( 'Status', 'infopan-rechnung' ) . '">' . esc_html( $status ) . '</td>';
			echo '<td><a class="button" href="' . esc_url( self::download_url( $row->id ) ) . '">PDF</a></td>';
			echo '</tr>';
		}
		echo '</tbody></table>';
		$pages = (int) ceil( $total / 20 );
		if ( $pages > 1 ) {
			echo '<div class="tablenav"><div class="tablenav-pages">';
			echo wp_kses_post(
				paginate_links(
					array(
						'base'    => add_query_arg( 'paged', '%#%', self::url( 'invoices' ) ),
						'format'  => '',
						'current' => $paged,
						'total'   => $pages,
					)
				)
			);
			echo '</div></div>';
		}
	}

	/**
	 * Link to Pro with tracking parameters (only the click opens the page).
	 *
	 * @param string $content utm_content.
	 * @return string
	 */
	private static function pro_link( $content ) {
		return add_query_arg(
			array(
				'utm_source'   => 'wporg',
				'utm_medium'   => 'plugin',
				'utm_campaign' => 'infopan-rechnung',
				'utm_content'  => $content,
			),
			self::PRO_URL
		);
	}

	/**
	 * Text field row.
	 *
	 * @param string $key   Setting key.
	 * @param string $label Label.
	 * @param array  $s     Settings.
	 * @param string $type  Input type.
	 * @param string $help  Help text.
	 */
	private static function field( $key, $label, $s, $type = 'text', $help = '' ) {
		$id = 'infopan-rechnung-' . $key;
		echo '<tr><th scope="row"><label for="' . esc_attr( $id ) . '">' . esc_html( $label ) . '</label></th><td>';
		if ( 'textarea' === $type ) {
			echo '<textarea class="large-text" rows="4" id="' . esc_attr( $id ) . '" name="infopan_rechnung[' . esc_attr( $key ) . ']">' . esc_textarea( (string) $s[ $key ] ) . '</textarea>';
		} else {
			echo '<input class="' . ( 'number' === $type ? 'small-text' : 'regular-text' ) . '" type="' . esc_attr( $type ) . '" id="' . esc_attr( $id ) . '" name="infopan_rechnung[' . esc_attr( $key ) . ']" value="' . esc_attr( (string) $s[ $key ] ) . '">';
		}
		if ( '' !== $help ) {
			echo '<p class="description">' . esc_html( $help ) . '</p>';
		}
		echo '</td></tr>';
	}

	/**
	 * Checkbox row.
	 *
	 * @param string $key   Setting key.
	 * @param string $label Label.
	 * @param string $text  Text next to the box.
	 * @param array  $s     Settings.
	 */
	private static function checkbox( $key, $label, $text, $s ) {
		echo '<tr><th scope="row">' . esc_html( $label ) . '</th><td><label><input type="checkbox" name="infopan_rechnung[' . esc_attr( $key ) . ']" value="1"' . checked( 'yes', $s[ $key ], false ) . '> ' . esc_html( $text ) . '</label></td></tr>';
	}

	/**
	 * Settings form.
	 */
	private static function render_settings() {
		$s       = Infopan_Rechnung_Settings::get();
		$logo_id = absint( $s['company_logo_id'] );
		$logo    = $logo_id ? wp_get_attachment_image_url( $logo_id, 'medium' ) : '';

		echo '<div class="infopan-rechnung-layout"><div class="infopan-rechnung-main">';
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		echo '<input type="hidden" name="action" value="infopan_rechnung_save_settings">';
		wp_nonce_field( 'infopan_rechnung_save_settings' );

		echo '<h2>' . esc_html__( 'Company', 'infopan-rechnung' ) . '</h2><table class="form-table" role="presentation">';
		self::field( 'company_name', __( 'Company name', 'infopan-rechnung' ), $s );
		self::field( 'company_owner', __( 'Owner / managing director', 'infopan-rechnung' ), $s, 'text', __( 'Optional, printed below the logo.', 'infopan-rechnung' ) );
		self::field( 'company_address', __( 'Address', 'infopan-rechnung' ), $s, 'textarea', __( 'Street, postcode and city. Empty: the WooCommerce store address is used.', 'infopan-rechnung' ) );
		self::field( 'company_email', __( 'E-mail', 'infopan-rechnung' ), $s, 'email' );
		self::field( 'company_phone', __( 'Phone', 'infopan-rechnung' ), $s );
		self::field( 'company_website', __( 'Website', 'infopan-rechnung' ), $s, 'url' );
		echo '<tr><th scope="row">' . esc_html__( 'Logo', 'infopan-rechnung' ) . '</th><td>';
		echo '<div class="infopan-rechnung-logo-preview">' . ( $logo ? '<img src="' . esc_url( $logo ) . '" alt="">' : '' ) . '</div>';
		echo '<input type="hidden" id="infopan-rechnung-logo-id" name="infopan_rechnung[company_logo_id]" value="' . esc_attr( (string) $logo_id ) . '">';
		echo '<button type="button" class="button" id="infopan-rechnung-logo-choose">' . esc_html__( 'Choose logo', 'infopan-rechnung' ) . '</button> ';
		echo '<button type="button" class="button-link" id="infopan-rechnung-logo-remove"' . ( $logo_id ? '' : ' hidden' ) . '>' . esc_html__( 'Remove', 'infopan-rechnung' ) . '</button>';
		echo '<p class="description">' . esc_html__( 'JPEG or PNG from the media library.', 'infopan-rechnung' ) . '</p></td></tr>';
		self::checkbox( 'pdf_show_logo', __( 'Show logo', 'infopan-rechnung' ), __( 'Print the logo on the invoice', 'infopan-rechnung' ), $s );
		self::field( 'pdf_logo_width', __( 'Logo width', 'infopan-rechnung' ), $s, 'number', __( 'In pixels (80–400).', 'infopan-rechnung' ) );
		echo '</table>';

		echo '<h2>' . esc_html__( 'Tax', 'infopan-rechnung' ) . '</h2><table class="form-table" role="presentation">';
		self::field( 'vat_id', __( 'VAT ID', 'infopan-rechnung' ), $s, 'text', __( 'German invoices need the VAT ID or the tax number of the seller.', 'infopan-rechnung' ) );
		self::field( 'tax_number', __( 'Tax number', 'infopan-rechnung' ), $s );
		self::checkbox( 'small_business', __( 'Small business', 'infopan-rechnung' ), __( 'No VAT is shown on the invoice (§ 19 UStG).', 'infopan-rechnung' ), $s );
		self::field( 'note_small_business', __( 'Small business note', 'infopan-rechnung' ), $s, 'textarea', __( 'Empty: standard text.', 'infopan-rechnung' ) );
		self::field( 'note_reverse_charge', __( 'Reverse charge note', 'infopan-rechnung' ), $s, 'textarea', __( 'Printed for EU business customers with a VAT ID and no VAT. Empty: standard text.', 'infopan-rechnung' ) );
		self::field( 'note_export', __( 'Export note', 'infopan-rechnung' ), $s, 'textarea', __( 'Printed for customers outside the EU without VAT. Empty: standard text.', 'infopan-rechnung' ) );
		self::checkbox( 'enable_customer_vat_id', __( 'VAT ID at checkout', 'infopan-rechnung' ), __( 'Show an optional VAT ID field for business customers', 'infopan-rechnung' ), $s );
		echo '</table>';

		echo '<h2>' . esc_html__( 'Payment', 'infopan-rechnung' ) . '</h2><table class="form-table" role="presentation">';
		self::field( 'bank_name', __( 'Bank', 'infopan-rechnung' ), $s );
		self::field( 'iban', 'IBAN', $s );
		self::field( 'bic', 'BIC', $s );
		self::field( 'payment_terms_days', __( 'Payment term (days)', 'infopan-rechnung' ), $s, 'number' );
		echo '</table>';

		echo '<h2>' . esc_html__( 'Invoice numbers', 'infopan-rechnung' ) . '</h2><table class="form-table" role="presentation">';
		self::field( 'invoice_prefix', __( 'Prefix', 'infopan-rechnung' ), $s );
		self::field( 'invoice_number_pattern', __( 'Format', 'infopan-rechnung' ), $s, 'text', __( 'Placeholders: {prefix} {year} {y} {month} {day} {number} {raw_number}', 'infopan-rechnung' ) );
		self::field( 'invoice_digits', __( 'Digits', 'infopan-rechnung' ), $s, 'number' );
		echo '<tr><th scope="row"><label for="infopan-rechnung-invoice_start_number">' . esc_html__( 'Next number', 'infopan-rechnung' ) . '</label></th><td>';
		echo '<input class="small-text" type="number" min="1" id="infopan-rechnung-invoice_start_number" name="infopan_rechnung[invoice_start_number]" value="' . esc_attr( (string) max( 1, absint( $s['invoice_next_number'] ) ) ) . '">';
		/* translators: %s: next invoice number */
		echo '<p class="description">' . esc_html( sprintf( __( 'Next invoice: %s. You can continue an existing number range; numbers that were already used are skipped and the counter never goes back.', 'infopan-rechnung' ), Infopan_Rechnung_Invoice::format_number( $s['invoice_number_pattern'], $s['invoice_prefix'], max( 1, absint( $s['invoice_next_number'] ) ), max( 3, absint( $s['invoice_digits'] ) ) ) ) ) . '</p>';
		echo '</td></tr></table>';

		echo '<h2>' . esc_html__( 'Delivery notes', 'infopan-rechnung' ) . '</h2><table class="form-table" role="presentation">';
		self::field( 'lieferschein_prefix', __( 'Prefix', 'infopan-rechnung' ), $s, 'text', __( 'Delivery notes have their own number range in the same format as invoices.', 'infopan-rechnung' ) );
		echo '<tr><th scope="row"><label for="infopan-rechnung-lieferschein_start_number">' . esc_html__( 'Next number', 'infopan-rechnung' ) . '</label></th><td>';
		echo '<input class="small-text" type="number" min="1" id="infopan-rechnung-lieferschein_start_number" name="infopan_rechnung[lieferschein_start_number]" value="' . esc_attr( (string) max( 1, absint( $s['lieferschein_next_number'] ) ) ) . '">';
		/* translators: %s: next delivery note number */
		echo '<p class="description">' . esc_html( sprintf( __( 'Next delivery note: %s. Delivery notes are created in the order screen and show no prices.', 'infopan-rechnung' ), Infopan_Rechnung_Invoice::format_number( $s['invoice_number_pattern'], $s['lieferschein_prefix'], max( 1, absint( $s['lieferschein_next_number'] ) ), max( 3, absint( $s['invoice_digits'] ) ) ) ) ) . '</p>';
		echo '</td></tr></table>';

		echo '<h2>' . esc_html__( 'Layout', 'infopan-rechnung' ) . '</h2><table class="form-table" role="presentation">';
		echo '<tr><th scope="row"><label for="infopan-rechnung-accent">' . esc_html__( 'Accent color', 'infopan-rechnung' ) . '</label></th><td><input type="text" class="infopan-rechnung-color" id="infopan-rechnung-accent" name="infopan_rechnung[pdf_accent_color]" value="' . esc_attr( $s['pdf_accent_color'] ) . '"></td></tr>';
		echo '<tr><th scope="row"><label for="infopan-rechnung-secondary">' . esc_html__( 'Text color of headings', 'infopan-rechnung' ) . '</label></th><td><input type="text" class="infopan-rechnung-color" id="infopan-rechnung-secondary" name="infopan_rechnung[pdf_secondary_color]" value="' . esc_attr( $s['pdf_secondary_color'] ) . '"></td></tr>';
		self::field( 'footer_note', __( 'Note in the footer', 'infopan-rechnung' ), $s, 'textarea', __( 'Empty: a short thank-you text.', 'infopan-rechnung' ) );
		echo '<tr><th scope="row">' . esc_html__( 'Preview', 'infopan-rechnung' ) . '</th><td><a class="button" target="_blank" rel="noopener" href="' . esc_url( wp_nonce_url( admin_url( 'admin-post.php?action=infopan_rechnung_preview' ), 'infopan_rechnung_preview' ) ) . '">' . esc_html__( 'Open sample PDF', 'infopan-rechnung' ) . '</a><p class="description">' . esc_html__( 'Uses the saved settings. No number is used.', 'infopan-rechnung' ) . '</p></td></tr>';
		echo '</table>';

		echo '<h2>' . esc_html__( 'Automation and e-mail', 'infopan-rechnung' ) . '</h2><table class="form-table" role="presentation">';
		$events  = array(
			'flow_payment_complete' => __( 'Payment received', 'infopan-rechnung' ),
			'flow_processing'       => __( 'Order status “Processing”', 'infopan-rechnung' ),
			'flow_completed'        => __( 'Order status “Completed”', 'infopan-rechnung' ),
		);
		$actions = array(
			'none'            => __( 'Do nothing', 'infopan-rechnung' ),
			'rechnung_create' => __( 'Create invoice', 'infopan-rechnung' ),
			'rechnung_send'   => __( 'Create invoice and send it', 'infopan-rechnung' ),
		);
		foreach ( $events as $key => $label ) {
			echo '<tr><th scope="row"><label for="infopan-rechnung-' . esc_attr( $key ) . '">' . esc_html( $label ) . '</label></th><td><select id="infopan-rechnung-' . esc_attr( $key ) . '" name="infopan_rechnung[' . esc_attr( $key ) . ']">';
			foreach ( $actions as $value => $text ) {
				echo '<option value="' . esc_attr( $value ) . '"' . selected( $s[ $key ], $value, false ) . '>' . esc_html( $text ) . '</option>';
			}
			echo '</select></td></tr>';
		}
		echo '<tr><td colspan="2" class="description">' . esc_html__( 'Each order gets only one invoice. When WooCommerce sends its order e-mail at the same moment, the invoice is attached to it; otherwise it is sent in its own e-mail.', 'infopan-rechnung' ) . '</td></tr>';
		self::checkbox( 'send_invoice_email', __( 'Send invoices', 'infopan-rechnung' ), __( 'Send invoices to customers by e-mail', 'infopan-rechnung' ), $s );
		self::field( 'email_subject_rechnung', __( 'Subject', 'infopan-rechnung' ), $s, 'text', __( 'Empty: standard text in the invoice language.', 'infopan-rechnung' ) );
		self::field( 'email_body_rechnung', __( 'Text', 'infopan-rechnung' ), $s, 'textarea', __( 'Placeholders: {customer_name} {invoice_number} {order_number} {order_date} {total} {payment_method} {company_name}', 'infopan-rechnung' ) );
		self::field( 'email_from_name', __( 'Sender name', 'infopan-rechnung' ), $s );
		self::field( 'email_from_address', __( 'Sender address', 'infopan-rechnung' ), $s, 'email' );
		self::field( 'email_reply_to', __( 'Reply-to address', 'infopan-rechnung' ), $s, 'email' );
		echo '</table>';

		echo '<h2>' . esc_html__( 'Plugin', 'infopan-rechnung' ) . '</h2><table class="form-table" role="presentation">';
		echo '<tr><th scope="row">' . esc_html__( 'Information card', 'infopan-rechnung' ) . '</th><td><label><input type="checkbox" name="infopan_rechnung_show_info_card" value="1"' . checked( 'yes' !== get_option( 'infopan_rechnung_hide_info_card', 'no' ), true, false ) . '> ' . esc_html__( 'Show the information card about Pro above the invoice list', 'infopan-rechnung' ) . '</label></td></tr>';
		echo '<tr><th scope="row">' . esc_html__( 'Uninstall', 'infopan-rechnung' ) . '</th><td><label><input type="checkbox" name="infopan_rechnung_delete_data" value="1"' . checked( 'yes', get_option( 'infopan_rechnung_delete_data', 'no' ), false ) . '> ' . esc_html__( 'Delete all invoices, PDF files and settings when the plugin is deleted', 'infopan-rechnung' ) . '</label>';
		echo '<p class="description">' . esc_html__( 'Off by default. Invoices usually have to be kept for several years. Nothing is deleted while Infopan Rechnung Pro is installed.', 'infopan-rechnung' ) . '</p></td></tr>';
		echo '</table>';

		submit_button( __( 'Save settings', 'infopan-rechnung' ) );
		echo '</form></div>';

		echo '<aside class="infopan-rechnung-side"><div class="infopan-rechnung-card infopan-rechnung-pro">';
		echo '<h3>Infopan Rechnung Pro</h3>';
		echo '<p>' . esc_html__( 'A separate plugin that adds credit notes and cancellations, e-invoices (XRechnung, ZUGFeRD), DATEV export, bulk download and exports, payment reminders, quotes, prepayment invoices, invoices in more languages and invoices in the customer account.', 'infopan-rechnung' ) . '</p>';
		echo '<p><em>' . esc_html__( 'Your invoices, numbers and settings stay as they are.', 'infopan-rechnung' ) . '</em></p>';
		echo '<p><a class="button" href="' . esc_url( self::pro_link( 'pro-box' ) ) . '" target="_blank" rel="noopener">' . esc_html__( 'Learn more about Pro', 'infopan-rechnung' ) . '</a></p>';
		if ( 'yes' !== get_option( 'infopan_rechnung_hide_more_plugins', 'no' ) ) {
			$hide = wp_nonce_url( admin_url( 'admin-post.php?action=infopan_rechnung_more_plugins' ), 'infopan_rechnung_more_plugins' );
			echo '<p class="infopan-rechnung-more"><a href="' . esc_url( self::MORE_PLUGINS_URL ) . '" target="_blank" rel="noopener">' . esc_html__( 'More plugins by Infopan', 'infopan-rechnung' ) . ' &rarr;</a> &middot; <a href="' . esc_url( $hide ) . '">' . esc_html__( 'Hide', 'infopan-rechnung' ) . '</a></p>';
		}
		echo '</div></aside></div>';
	}
}
