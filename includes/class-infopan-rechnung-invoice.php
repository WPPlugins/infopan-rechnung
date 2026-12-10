<?php
/**
 * Invoices: numbering, stored invoice data and the PDF layout.
 *
 * An issued invoice is never changed. Its data is stored when it is created (data_json) and the PDF is archived with
 * its SHA-256 hash. If the PDF file is lost, it is rebuilt from the stored data, not from the current settings.
 *
 * @package Infopan_Rechnung
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Invoice.
 */
class Infopan_Rechnung_Invoice {

	/** EU member states (for the VAT notes). */
	const EU_COUNTRIES = array( 'AT', 'BE', 'BG', 'CY', 'CZ', 'DE', 'DK', 'EE', 'ES', 'FI', 'FR', 'GR', 'HR', 'HU', 'IE', 'IT', 'LT', 'LU', 'LV', 'MT', 'NL', 'PL', 'PT', 'RO', 'SE', 'SI', 'SK' );

	/** Setting keys that never belong into the stored invoice data. */
	const SNAPSHOT_EXCLUDED_KEYS = array(
		'license_key', 'license_email', 'license_status', 'license_expires', 'license_plan', 'license_server_url',
		'datev_api_enabled', 'datev_api_url', 'datev_api_key', 'update_email_enabled', 'update_email_to', 'email_test_recipient',
		'invoice_next_number', 'storno_next_number', 'gutschrift_next_number', 'angebot_next_number', 'lieferschein_next_number', 'mahnung_next_number',
		'custom_designs_json', 'template_designs_json', 'custom_text_blocks_json', 'pdf_layout_json',
	);

	/**
	 * Table name.
	 *
	 * @return string
	 */
	public static function table() {
		global $wpdb;
		return $wpdb->prefix . 'imf_invoices';
	}

	/**
	 * One invoice row.
	 *
	 * @param int $id ID.
	 * @return object|null
	 */
	public static function get( $id ) {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- own table; invoices must always be read fresh.
		return $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE id = %d', self::table(), absint( $id ) ) );
	}

	/**
	 * Active (not cancelled) invoice of an order.
	 *
	 * @param int $order_id Order ID.
	 * @return int Invoice ID or 0.
	 */
	public static function active_invoice_id( $order_id ) {
		return self::active_document_id( $order_id, 'rechnung' );
	}

	/**
	 * Active (not cancelled) document of a type for an order.
	 *
	 * @param int    $order_id Order ID.
	 * @param string $type     rechnung|lieferschein.
	 * @return int Document ID or 0.
	 */
	public static function active_document_id( $order_id, $type ) {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- own table.
		return absint( $wpdb->get_var( $wpdb->prepare( "SELECT id FROM %i WHERE order_id = %d AND invoice_type = %s AND status != 'cancelled' ORDER BY id DESC LIMIT 1", self::table(), absint( $order_id ), self::doc_type( $type ) ) ) );
	}

	/**
	 * Document types of this plugin (same keys as Pro).
	 *
	 * @param string $type Type.
	 * @return string
	 */
	public static function doc_type( $type ) {
		return 'lieferschein' === $type ? 'lieferschein' : 'rechnung';
	}

	/**
	 * Page of invoices for the admin list (newest first, all pages available).
	 *
	 * @param int $page     Page (1-based).
	 * @param int $per_page Rows per page.
	 * @return array [rows, total]
	 */
	public static function query( $page, $per_page = 20 ) {
		global $wpdb;
		$offset = max( 0, ( max( 1, (int) $page ) - 1 ) * $per_page );
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- own table, admin list.
		$rows  = $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i ORDER BY id DESC LIMIT %d OFFSET %d', self::table(), $per_page, $offset ) );
		$total = $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i', self::table() ) );
		// phpcs:enable
		return array( (array) $rows, absint( $total ) );
	}

	/**
	 * Create the invoice of an order (or return the existing one).
	 *
	 * @param int $order_id Order ID.
	 * @return int|WP_Error Invoice ID.
	 */
	public static function create_for_order( $order_id ) {
		return self::create_document( $order_id, 'rechnung' );
	}

	/**
	 * Create the delivery note of an order (or return the existing one).
	 *
	 * @param int $order_id Order ID.
	 * @return int|WP_Error Document ID.
	 */
	public static function create_delivery_note( $order_id ) {
		return self::create_document( $order_id, 'lieferschein' );
	}

	/**
	 * Create a document with the numbering lock.
	 *
	 * @param int    $order_id Order ID.
	 * @param string $type     rechnung|lieferschein.
	 * @return int|WP_Error
	 */
	private static function create_document( $order_id, $type ) {
		$locked = self::lock();
		try {
			return self::create_unlocked( absint( $order_id ), self::doc_type( $type ) );
		} finally {
			if ( $locked ) {
				self::unlock();
			}
		}
	}

	/**
	 * Create without lock handling.
	 *
	 * @param int    $order_id Order ID.
	 * @param string $type     rechnung|lieferschein.
	 * @return int|WP_Error
	 */
	private static function create_unlocked( $order_id, $type = 'rechnung' ) {
		global $wpdb;
		$order = wc_get_order( $order_id );
		if ( ! $order ) {
			return new WP_Error( 'order_missing', __( 'The order was not found.', 'infopan-rechnung' ) );
		}
		$existing = self::active_document_id( $order_id, $type );
		if ( $existing ) {
			self::link_order( $order, $existing, '', $type );
			return $existing;
		}

		$number = self::next_number( $type );
		$data   = self::snapshot( $order, $number, $type );
		if ( 'rechnung' === $type ) {
			// A corrected invoice after a cancellation (created in Pro) refers to the cancelled one.
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- own table.
			$prev = $wpdb->get_row( $wpdb->prepare( "SELECT invoice_number, created_at FROM %i WHERE order_id = %d AND invoice_type = 'rechnung' AND status = 'cancelled' ORDER BY id DESC LIMIT 1", self::table(), $order_id ) );
			if ( $prev ) {
				$data['replaces_invoice']      = (string) $prev->invoice_number;
				$data['replaces_invoice_date'] = substr( (string) $prev->created_at, 0, 10 );
			}
		}

		$path = Infopan_Rechnung_Storage::pdf_path( $number, $order_id );
		if ( ! self::write_pdf( $data, $path ) ) {
			Infopan_Rechnung_Logger::log( 'order', $order_id, 'invoice_pdf_failed', 'The invoice PDF could not be written.', array( 'invoice_number' => $number, 'type' => $type ) );
			return new WP_Error( 'pdf_failed', __( 'The invoice PDF could not be saved. Please check that wp-content/uploads is writable.', 'infopan-rechnung' ) );
		}
		$hash = hash_file( 'sha256', $path );

		$row = array(
			'invoice_number' => $number,
			'order_id'       => $order_id,
			'customer_id'    => $order->get_customer_id(),
			'customer_name'  => trim( $order->get_billing_first_name() . ' ' . $order->get_billing_last_name() ),
			'customer_email' => $order->get_billing_email(),
			'invoice_type'   => $type,
			'status'         => 'created',
			'paid_status'    => $order->is_paid() ? 'paid' : 'open',
			'paid_at'        => $order->get_date_paid() ? $order->get_date_paid()->date( 'Y-m-d H:i:s' ) : null,
			'payment_method' => $order->get_payment_method_title(),
			'due_date'       => $data['due_date'],
			'currency'       => $order->get_currency(),
			'net_total'      => (float) $order->get_total() - (float) $order->get_total_tax(),
			'tax_total'      => (float) $order->get_total_tax(),
			'gross_total'    => (float) $order->get_total(),
			'pdf_path'       => $path,
			'pdf_hash'       => $hash,
			'data_json'      => wp_json_encode( $data, JSON_UNESCAPED_UNICODE ),
			'created_by'     => get_current_user_id(),
			'created_at'     => current_time( 'mysql' ),
		);
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- own table.
		if ( ! $wpdb->insert( self::table(), $row ) ) {
			$error = (string) $wpdb->last_error;
			wp_delete_file( $path );
			Infopan_Rechnung_Logger::log( 'order', $order_id, 'invoice_db_insert_failed', 'The invoice could not be saved in the database.', array( 'invoice_number' => $number, 'db_error' => $error ) );
			return new WP_Error( 'db_error', $error ? $error : __( 'The invoice could not be saved.', 'infopan-rechnung' ) );
		}
		$id = absint( $wpdb->insert_id );
		if ( 'lieferschein' === $type ) {
			Infopan_Rechnung_Logger::log( 'invoice', $id, 'lieferschein_created', 'Delivery note created.', array( 'invoice_number' => $number, 'order_id' => $order_id, 'type' => $type, 'pdf_hash' => $hash ) );
		} else {
			Infopan_Rechnung_Logger::log( 'invoice', $id, 'invoice_created', 'Invoice created.', array( 'invoice_number' => $number, 'order_id' => $order_id, 'type' => $type, 'pdf_hash' => $hash ) );
		}
		self::link_order( $order, $id, $number, $type );
		return $id;
	}

	/**
	 * Store the invoice reference on the order (same meta keys as Pro).
	 *
	 * @param WC_Order $order  Order.
	 * @param int      $id     Invoice ID.
	 * @param string   $number Invoice number (looked up if empty).
	 * @param string   $type   rechnung|lieferschein.
	 */
	public static function link_order( $order, $id, $number = '', $type = 'rechnung' ) {
		if ( '' === $number ) {
			$row    = self::get( $id );
			$number = $row ? (string) $row->invoice_number : '';
		}
		$changed = false;
		$keys    = 'lieferschein' === $type
			? array( '_imf_lieferschein_id' => $id, '_imf_lieferschein_number' => $number )
			: array( '_imf_invoice_id' => $id, '_imf_rechnung_id' => $id, '_imf_invoice_number' => $number, '_imf_rechnung_number' => $number );
		foreach ( $keys as $key => $value ) {
			if ( (string) $order->get_meta( $key ) !== (string) $value ) {
				$order->update_meta_data( $key, $value );
				$changed = true;
			}
		}
		if ( $changed ) {
			$order->save();
		}
	}

	/**
	 * Update the paid state of an invoice from its order.
	 *
	 * @param int      $invoice_id Invoice ID.
	 * @param WC_Order $order      Order.
	 */
	public static function sync_payment_state( $invoice_id, $order ) {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- own table.
		$wpdb->update(
			self::table(),
			array(
				'paid_status'    => $order->is_paid() ? 'paid' : 'open',
				'paid_at'        => $order->get_date_paid() ? $order->get_date_paid()->date( 'Y-m-d H:i:s' ) : null,
				'payment_method' => $order->get_payment_method_title(),
			),
			array( 'id' => absint( $invoice_id ) )
		);
	}

	/**
	 * MySQL lock: number and record are created by one request at a time.
	 *
	 * @return bool
	 */
	public static function lock() {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- named lock, shared with Pro.
		return '1' === (string) $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, %d)', 'imf_numbering_' . $wpdb->prefix, 15 ) );
	}

	/**
	 * Release the lock.
	 */
	public static function unlock() {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- named lock.
		$wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', 'imf_numbering_' . $wpdb->prefix ) );
	}

	/**
	 * Does an invoice number exist (any type)?
	 *
	 * @param string $number Number.
	 * @return bool
	 */
	private static function number_exists( $number ) {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- own table, must be exact.
		return (bool) $wpdb->get_var( $wpdb->prepare( 'SELECT id FROM %i WHERE invoice_number = %s LIMIT 1', self::table(), (string) $number ) );
	}

	/**
	 * Next number of a document type. Used numbers are skipped, the counter only moves forward.
	 * Invoices and delivery notes have their own counters and prefixes (same setting keys as Pro).
	 *
	 * @param string $type rechnung|lieferschein.
	 * @return string
	 */
	private static function next_number( $type = 'rechnung' ) {
		$s           = Infopan_Rechnung_Settings::get();
		$counter_key = 'lieferschein' === $type ? 'lieferschein_next_number' : 'invoice_next_number';
		$prefix      = 'lieferschein' === $type ? (string) $s['lieferschein_prefix'] : (string) $s['invoice_prefix'];
		$digits      = max( 3, absint( $s['invoice_digits'] ) );
		$next        = max( 1, absint( $s[ $counter_key ] ) );
		$pattern     = (string) $s['invoice_number_pattern'];
		$tries       = 0;
		do {
			$number = self::format_number( $pattern, $prefix, $next, $digits );
			++$next;
			++$tries;
		} while ( self::number_exists( $number ) && $tries < 10000 );
		Infopan_Rechnung_Settings::update( array( $counter_key => $next ) );
		return $number;
	}

	/**
	 * Format a number from the pattern.
	 *
	 * @param string $pattern Pattern with {prefix}, {year}, {y}, {month}, {day}, {number}, {raw_number}.
	 * @param string $prefix  Prefix.
	 * @param int    $next    Counter.
	 * @param int    $digits  Minimum digits.
	 * @return string
	 */
	public static function format_number( $pattern, $prefix, $next, $digits ) {
		$sequence  = str_pad( (string) $next, $digits, '0', STR_PAD_LEFT );
		$formatted = strtr(
			(string) $pattern,
			array(
				'{prefix}'     => $prefix,
				'{number}'     => $sequence,
				'{raw_number}' => (string) $next,
				'{year}'       => current_time( 'Y' ),
				'{y}'          => current_time( 'y' ),
				'{month}'      => current_time( 'm' ),
				'{day}'        => current_time( 'd' ),
			)
		);
		if ( false === strpos( $formatted, $sequence ) && false === strpos( (string) $pattern, '{raw_number}' ) ) {
			$formatted .= $sequence;
		}
		return '' === sanitize_file_name( $formatted ) ? ( $prefix . $sequence ) : $formatted;
	}

	/**
	 * VAT rate of an order item in percent.
	 *
	 * @param WC_Order_Item $item Item.
	 * @param float         $net  Net.
	 * @param float         $tax  Tax.
	 * @return float
	 */
	private static function item_tax_rate( $item, $net, $tax ) {
		if ( is_object( $item ) && method_exists( $item, 'get_taxes' ) && class_exists( 'WC_Tax' ) ) {
			$taxes = $item->get_taxes();
			foreach ( array( 'total', 'subtotal' ) as $k ) {
				foreach ( (array) ( $taxes[ $k ] ?? array() ) as $rate_id => $amount ) {
					if ( '' === $amount || null === $amount ) {
						continue;
					}
					$pct = WC_Tax::get_rate_percent_value( (int) $rate_id );
					if ( '' !== $pct && null !== $pct ) {
						return round( (float) $pct, 2 );
					}
				}
			}
		}
		return self::derive_rate( $net, $tax );
	}

	/**
	 * Rate from net and tax (rounded to common rates).
	 *
	 * @param float $net Net.
	 * @param float $tax Tax.
	 * @return float
	 */
	public static function derive_rate( $net, $tax ) {
		$net = (float) $net;
		$tax = (float) $tax;
		if ( abs( $net ) < 0.005 || abs( $tax ) < 0.005 ) {
			return 0.0;
		}
		$r = abs( $tax / $net ) * 100;
		foreach ( array( 0, 5, 7, 10, 13, 16, 19, 20, 21, 22, 23, 25 ) as $common ) {
			if ( abs( $r - $common ) < 0.6 ) {
				return (float) $common;
			}
		}
		return round( $r, 1 );
	}

	/**
	 * Seller country (WooCommerce store address).
	 *
	 * @return string
	 */
	public static function seller_country() {
		$cc = strtoupper( substr( (string) get_option( 'woocommerce_default_country', 'DE' ), 0, 2 ) );
		return '' !== $cc ? $cc : 'DE';
	}

	/**
	 * Store address from WooCommerce (used when no company address is set).
	 *
	 * @return string[]
	 */
	private static function store_address_lines() {
		$lines = array();
		foreach ( array( 'woocommerce_store_address', 'woocommerce_store_address_2' ) as $k ) {
			$v = trim( (string) get_option( $k, '' ) );
			if ( '' !== $v ) {
				$lines[] = $v;
			}
		}
		$pc_city = trim( get_option( 'woocommerce_store_postcode', '' ) . ' ' . get_option( 'woocommerce_store_city', '' ) );
		if ( '' !== $pc_city ) {
			$lines[] = $pc_city;
		}
		return $lines;
	}

	/**
	 * Country name.
	 *
	 * @param string $code Country code.
	 * @return string
	 */
	private static function country_name( $code ) {
		$code = strtoupper( (string) $code );
		if ( '' === $code ) {
			return '';
		}
		if ( function_exists( 'WC' ) && WC() && isset( WC()->countries ) ) {
			$list = WC()->countries->get_countries();
			if ( ! empty( $list[ $code ] ) ) {
				return html_entity_decode( wp_strip_all_tags( (string) $list[ $code ] ), ENT_QUOTES, 'UTF-8' );
			}
		}
		return $code;
	}

	/**
	 * VAT notes (small business, reverse charge, export), decided when the invoice is created.
	 *
	 * @param array  $customer  Customer data.
	 * @param float  $order_tax Order tax.
	 * @param string $lang      Invoice language.
	 * @return string[]
	 */
	private static function tax_notes( array $customer, $order_tax, $lang ) {
		$s     = Infopan_Rechnung_Settings::get();
		$notes = array();
		if ( 'yes' === $s['small_business'] ) {
			$notes[] = trim( (string) $s['note_small_business'] ) ? trim( (string) $s['note_small_business'] ) : self::label( 'note_small_business', $lang );
			return $notes;
		}
		if ( abs( (float) $order_tax ) >= 0.005 ) {
			return $notes;
		}
		$buyer  = strtoupper( (string) ( $customer['country'] ?? '' ) );
		$seller = self::seller_country();
		if ( '' === $buyer || $buyer === $seller ) {
			return $notes;
		}
		if ( in_array( $buyer, self::EU_COUNTRIES, true ) && in_array( $seller, self::EU_COUNTRIES, true ) ) {
			if ( '' !== trim( (string) ( $customer['vat_id'] ?? '' ) ) ) {
				$notes[] = trim( (string) $s['note_reverse_charge'] ) ? trim( (string) $s['note_reverse_charge'] ) : self::label( 'note_reverse_charge', $lang );
			}
		} elseif ( ! in_array( $buyer, self::EU_COUNTRIES, true ) ) {
			$notes[] = trim( (string) $s['note_export'] ) ? trim( (string) $s['note_export'] ) : self::label( 'note_export', $lang );
		}
		return $notes;
	}

	/**
	 * Net and VAT per rate.
	 *
	 * @param array $items Items.
	 * @return array
	 */
	public static function tax_breakdown( array $items ) {
		$by = array();
		foreach ( $items as $it ) {
			$rate = isset( $it['tax_rate'] ) ? (float) $it['tax_rate'] : self::derive_rate( $it['total_net'] ?? 0, $it['tax'] ?? 0 );
			$key  = rtrim( rtrim( number_format( $rate, 2, '.', '' ), '0' ), '.' );
			if ( ! isset( $by[ $key ] ) ) {
				$by[ $key ] = array( 'rate' => $rate, 'net' => 0.0, 'tax' => 0.0 );
			}
			$by[ $key ]['net'] += (float) ( $it['total_net'] ?? 0 );
			$by[ $key ]['tax'] += (float) ( $it['tax'] ?? 0 );
		}
		uasort(
			$by,
			function ( $a, $b ) {
				return $b['rate'] <=> $a['rate'];
			}
		);
		foreach ( $by as &$row ) {
			$row['net'] = wc_format_decimal( $row['net'], 2 );
			$row['tax'] = wc_format_decimal( $row['tax'], 2 );
		}
		unset( $row );
		return array_values( $by );
	}

	/**
	 * Invoice data stored with the invoice (same structure as Pro, snapshot_version 2).
	 *
	 * @param WC_Order $order  Order.
	 * @param string   $number Number.
	 * @param string   $type   rechnung|lieferschein.
	 * @return array
	 */
	private static function snapshot( $order, $number, $type = 'rechnung' ) {
		$lang         = 'de'; // Invoices of this plugin are German; other invoice languages are part of Pro.
		$items        = array();
		$discount_net = 0.0;
		$discount_tax = 0.0;
		foreach ( $order->get_items() as $item ) {
			$sub           = (float) $item->get_subtotal();
			$sub_tax       = (float) $item->get_subtotal_tax();
			$net           = (float) $item->get_total();
			$tax           = (float) $item->get_total_tax();
			$discount_net += $sub - $net;
			$discount_tax += $sub_tax - $tax;
			$product       = $item->get_product();
			$items[]       = array(
				'line_type'    => 'product',
				'name'         => $item->get_name(),
				'sku'          => $product ? $product->get_sku() : '',
				'qty'          => $item->get_quantity(),
				'tax_rate'     => self::item_tax_rate( $item, $net, $tax ),
				'subtotal'     => wc_format_decimal( $sub, 2 ),
				'subtotal_tax' => wc_format_decimal( $sub_tax, 2 ),
				'tax'          => wc_format_decimal( $tax, 2 ),
				'total_net'    => wc_format_decimal( $net, 2 ),
				'total'        => wc_format_decimal( $net + $tax, 2 ),
			);
		}
		foreach ( array( 'shipping', 'fee' ) as $line_type ) {
			foreach ( $order->get_items( $line_type ) as $item ) {
				$net = (float) $item->get_total();
				$tax = (float) $item->get_total_tax();
				if ( 'fee' === $line_type && abs( $net ) < 0.005 && abs( $tax ) < 0.005 ) {
					continue;
				}
				$name    = trim( (string) $item->get_name() );
				$items[] = array(
					'line_type'    => $line_type,
					'name'         => '' !== $name ? $name : self::label( $line_type, $lang ),
					'sku'          => '',
					'qty'          => 1,
					'tax_rate'     => self::item_tax_rate( $item, $net, $tax ),
					'subtotal'     => wc_format_decimal( $net, 2 ),
					'subtotal_tax' => wc_format_decimal( $tax, 2 ),
					'tax'          => wc_format_decimal( $tax, 2 ),
					'total_net'    => wc_format_decimal( $net, 2 ),
					'total'        => wc_format_decimal( $net + $tax, 2 ),
				);
			}
		}

		$customer = array(
			'name'         => trim( $order->get_billing_first_name() . ' ' . $order->get_billing_last_name() ),
			'company'      => $order->get_billing_company(),
			'address_1'    => $order->get_billing_address_1(),
			'address_2'    => $order->get_billing_address_2(),
			'postcode'     => $order->get_billing_postcode(),
			'city'         => $order->get_billing_city(),
			'country'      => $order->get_billing_country(),
			'country_name' => self::country_name( $order->get_billing_country() ),
			'email'        => $order->get_billing_email(),
			'vat_id'       => (string) ( $order->get_meta( '_imf_customer_vat_id' ) ? $order->get_meta( '_imf_customer_vat_id' ) : $order->get_meta( '_wc_other/' . Infopan_Rechnung_WooCommerce::BLOCK_VAT_FIELD ) ),
		);
		$shipping = array();
		if ( $order->has_shipping_address() ) {
			$shipping = array(
				'name'         => trim( $order->get_shipping_first_name() . ' ' . $order->get_shipping_last_name() ),
				'company'      => $order->get_shipping_company(),
				'address_1'    => $order->get_shipping_address_1(),
				'address_2'    => $order->get_shipping_address_2(),
				'postcode'     => $order->get_shipping_postcode(),
				'city'         => $order->get_shipping_city(),
				'country'      => $order->get_shipping_country(),
				'country_name' => self::country_name( $order->get_shipping_country() ),
			);
		}

		$created  = $order->get_date_created();
		$delivery = $order->get_date_completed() ? $order->get_date_completed() : ( $order->get_date_paid() ? $order->get_date_paid() : $created );
		$company  = array_diff_key( Infopan_Rechnung_Settings::get(), array_flip( self::SNAPSHOT_EXCLUDED_KEYS ) );
		if ( '' === trim( (string) $company['company_address'] ) ) {
			$company['store_address_lines'] = self::store_address_lines();
		}
		$company['seller_country'] = self::seller_country();
		$company['pdf_template']   = 'modern';

		$order_tax = (float) $order->get_total_tax();
		$due_ts    = current_time( 'timestamp' ) + absint( $company['payment_terms_days'] ) * DAY_IN_SECONDS; // phpcs:ignore WordPress.DateTime.CurrentTimeTimestamp.Requested -- local shop date for the due date, as printed on the invoice.
		return array(
			'snapshot_version'   => 2,
			'created_with'       => 'infopan-rechnung ' . INFOPAN_RECHNUNG_VERSION,
			'demo_mark'          => 0,
			'invoice_number'     => $number,
			'invoice_type'       => self::doc_type( $type ),
			'invoice_date'       => current_time( 'Y-m-d' ),
			'order_date'         => $created ? $created->date( 'Y-m-d' ) : '',
			'delivery_date'      => $delivery ? $delivery->date( 'Y-m-d' ) : '',
			'due_date'           => gmdate( 'Y-m-d', $due_ts ),
			'order_id'           => $order->get_id(),
			'order_number'       => $order->get_order_number(),
			'customer_id'        => (int) $order->get_customer_id(),
			'payment_method'     => $order->get_payment_method_title(),
			'paid_at'            => $order->get_date_paid() ? $order->get_date_paid()->date( 'Y-m-d H:i:s' ) : '',
			'currency'           => $order->get_currency(),
			'prices_include_tax' => 'incl' === get_option( 'woocommerce_tax_display_cart', 'incl' ) ? 1 : 0,
			'pdf_template'       => 'modern',
			'invoice_language'   => $lang,
			'company'            => $company,
			'customer'           => $customer,
			'shipping_address'   => $shipping,
			'items'              => $items,
			'tax_breakdown'      => self::tax_breakdown( $items ),
			'tax_notes'          => self::tax_notes( $customer, $order_tax, $lang ),
			'coupons'            => array_values( array_map( 'strval', $order->get_coupon_codes() ) ),
			'totals'             => array(
				'net'          => wc_format_decimal( $order->get_total() - $order_tax, 2 ),
				'tax'          => wc_format_decimal( $order_tax, 2 ),
				'gross'        => wc_format_decimal( $order->get_total(), 2 ),
				'shipping'     => wc_format_decimal( (float) $order->get_shipping_total() + (float) $order->get_shipping_tax(), 2 ),
				'discount'     => wc_format_decimal( $discount_net, 2 ),
				'discount_tax' => wc_format_decimal( $discount_tax, 2 ),
			),
		);
	}

	/**
	 * Make sure the PDF of an invoice exists. Archived files are never rewritten; a lost file is rebuilt from the
	 * stored invoice data.
	 *
	 * @param int $invoice_id Invoice ID.
	 * @return true|WP_Error
	 */
	public static function ensure_pdf( $invoice_id ) {
		global $wpdb;
		$invoice = self::get( $invoice_id );
		if ( ! $invoice ) {
			return new WP_Error( 'invoice_missing', __( 'The document was not found.', 'infopan-rechnung' ) );
		}
		$path = (string) $invoice->pdf_path;
		if ( '' !== $path && is_file( $path ) ) {
			if ( ! empty( $invoice->pdf_hash ) && ! hash_equals( (string) $invoice->pdf_hash, (string) hash_file( 'sha256', $path ) ) && ! get_transient( 'infopan_rechnung_hash_warn_' . absint( $invoice_id ) ) ) {
				Infopan_Rechnung_Logger::log( 'invoice', $invoice_id, 'pdf_hash_mismatch', 'The PDF file does not match the stored hash.', array() );
				set_transient( 'infopan_rechnung_hash_warn_' . absint( $invoice_id ), 1, DAY_IN_SECONDS );
			}
			return true;
		}
		$data = json_decode( (string) $invoice->data_json, true );
		if ( ! in_array( $invoice->invoice_type, array( 'rechnung', 'lieferschein' ), true ) || ! is_array( $data ) || empty( $data['items'] ) ) {
			return new WP_Error( 'snapshot_missing', __( 'The PDF file was not found and cannot be rebuilt here.', 'infopan-rechnung' ) );
		}
		$data['invoice_number'] = $invoice->invoice_number;
		if ( '' === $path || ! Infopan_Rechnung_Storage::is_archive_path( $path ) ) {
			$path = Infopan_Rechnung_Storage::pdf_path( $invoice->invoice_number, $invoice->order_id );
		} elseif ( ! is_dir( dirname( $path ) ) ) {
			wp_mkdir_p( dirname( $path ) );
		}
		if ( ! self::write_pdf( $data, $path ) ) {
			return new WP_Error( 'pdf_failed', __( 'The PDF file could not be saved.', 'infopan-rechnung' ) );
		}
		$hash = hash_file( 'sha256', $path );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- own table.
		$wpdb->update( self::table(), array( 'pdf_path' => $path, 'pdf_hash' => $hash ), array( 'id' => absint( $invoice_id ) ) );
		Infopan_Rechnung_Logger::log( 'invoice', $invoice_id, 'pdf_restored_from_snapshot', 'A lost PDF was rebuilt from the stored invoice data.', array( 'old_hash' => $invoice->pdf_hash, 'pdf_hash' => $hash ) );
		return true;
	}

	/**
	 * Render and save a PDF.
	 *
	 * @param array  $data Invoice data.
	 * @param string $path Target.
	 * @return bool
	 */
	public static function write_pdf( array $data, $path ) {
		return Infopan_Rechnung_Storage::write( $path, self::render_pdf( $data ) ) && is_file( $path );
	}

	/**
	 * Labels printed on the invoice (language of the invoice, not of the admin).
	 *
	 * @param string $key  Key.
	 * @param string $lang de|en.
	 * @return string
	 */
	public static function label( $key, $lang ) {
		static $labels = array(
			'de' => array(
				'title'               => 'RECHNUNG',
				'number'              => 'Rechnung Nr.',
				'date'                => 'Datum',
				'delivery'            => 'Leistungsdatum',
				'order'               => 'Bestellung',
				'of'                  => 'vom',
				'customer_no'         => 'Kunden-Nr.',
				'payment'             => 'Zahlungsart',
				'paid'                => 'Bezahlt am',
				'due'                 => 'Fällig am',
				'replaces'            => 'Ersetzt Rechnung',
				'pos'                 => 'Pos.',
				'sku'                 => 'Art.-Nr.',
				'item'                => 'Bezeichnung',
				'qty'                 => 'Menge',
				'vat'                 => 'MwSt.',
				'unit'                => 'Einzelpreis',
				'total'               => 'Gesamt',
				'gross_word'          => 'brutto',
				'net_word'            => 'netto',
				'continued'           => 'Fortsetzung',
				'page'                => 'Seite',
				'subtotal'            => 'Zwischensumme',
				'discount'            => 'Rabatt',
				'net_amount'          => 'Nettobetrag',
				'vat_on'              => 'MwSt. %1$s auf %2$s',
				'grand_total'         => 'Gesamtbetrag',
				'terms'               => 'Zahlungsbedingungen',
				'bank'                => 'Bankverbindung',
				'note'                => 'Hinweis',
				'paid_text'           => "Der Rechnungsbetrag wurde bereits bezahlt.\nVielen Dank.",
				'pay_within'          => "Zahlbar innerhalb von %d Tagen\nohne Abzug.",
				'thanks'              => "Vielen Dank für Ihren Einkauf.\nBei Fragen sind wir für Sie da.",
				'vat_id'              => 'USt-IdNr.',
				'tax_number'          => 'Steuer-Nr.',
				'customer_vat_id'     => 'USt-IdNr. Kunde',
				'phone'               => 'Tel.',
				'shipping'            => 'Versand',
				'fee'                 => 'Gebühr',
				'note_small_business' => 'Gemäß § 19 UStG wird keine Umsatzsteuer berechnet.',
				'note_reverse_charge' => 'Steuerschuldnerschaft des Leistungsempfängers (Reverse Charge). Bei Warenlieferungen: steuerfreie innergemeinschaftliche Lieferung gemäß § 4 Nr. 1b i. V. m. § 6a UStG.',
				'note_export'         => 'Steuerfreie Ausfuhrlieferung gemäß § 4 Nr. 1a i. V. m. § 6 UStG.',
				'ls_title'            => 'LIEFERSCHEIN',
				'ls_number'           => 'Lieferschein Nr.',
				'ls_invoice'          => 'Rechnung',
				'ls_invoice_text'     => 'Die Rechnung erhalten Sie separat.',
				'ls_address'          => 'Lieferadresse',
			),
			'en' => array(
				'title'               => 'INVOICE',
				'number'              => 'Invoice no.',
				'date'                => 'Date',
				'delivery'            => 'Delivery date',
				'order'               => 'Order',
				'of'                  => 'of',
				'customer_no'         => 'Customer no.',
				'payment'             => 'Payment method',
				'paid'                => 'Paid on',
				'due'                 => 'Due on',
				'replaces'            => 'Replaces invoice',
				'pos'                 => 'Pos.',
				'sku'                 => 'SKU',
				'item'                => 'Description',
				'qty'                 => 'Qty',
				'vat'                 => 'VAT',
				'unit'                => 'Unit price',
				'total'               => 'Total',
				'gross_word'          => 'gross',
				'net_word'            => 'net',
				'continued'           => 'continued',
				'page'                => 'Page',
				'subtotal'            => 'Subtotal',
				'discount'            => 'Discount',
				'net_amount'          => 'Net amount',
				'vat_on'              => 'VAT %1$s on %2$s',
				'grand_total'         => 'Total amount',
				'terms'               => 'Payment terms',
				'bank'                => 'Bank details',
				'note'                => 'Note',
				'paid_text'           => "The invoice amount has already been paid.\nThank you.",
				'pay_within'          => "Payable within %d days\nwithout deduction.",
				'thanks'              => "Thank you for your purchase.\nWe are happy to help with any questions.",
				'vat_id'              => 'VAT ID',
				'tax_number'          => 'Tax no.',
				'customer_vat_id'     => 'Customer VAT ID',
				'phone'               => 'Phone',
				'shipping'            => 'Shipping',
				'fee'                 => 'Fee',
				'note_small_business' => 'No VAT is charged in accordance with § 19 UStG (small business regulation).',
				'note_reverse_charge' => 'Reverse charge: the recipient of the service is liable for VAT. For goods: tax-free intra-community supply.',
				'note_export'         => 'Tax-free export delivery.',
				'ls_title'            => 'DELIVERY NOTE',
				'ls_number'           => 'Delivery note no.',
				'ls_invoice'          => 'Invoice',
				'ls_invoice_text'     => 'You will receive the invoice separately.',
				'ls_address'          => 'Delivery address',
			),
		);
		$lang = isset( $labels[ $lang ] ) ? $lang : 'de';
		return $labels[ $lang ][ $key ] ?? ( $labels['de'][ $key ] ?? $key );
	}

	/**
	 * Build the PDF (one clean A4 template with logo, address window, items, VAT per rate and footer).
	 *
	 * @param array $data Invoice data.
	 * @return string PDF bytes.
	 */
	public static function render_pdf( array $data ) {
		$lang      = isset( $data['invoice_language'] ) && 'en' === $data['invoice_language'] ? 'en' : 'de';
		$l         = function ( $key ) use ( $lang ) {
			return self::label( $key, $lang );
		};
		$c         = (array) ( $data['company'] ?? array() );
		$accent    = ! empty( $c['pdf_accent_color'] ) ? $c['pdf_accent_color'] : '#2563eb';
		$secondary = ! empty( $c['pdf_secondary_color'] ) ? $c['pdf_secondary_color'] : '#1f2937';
		$cur       = (string) ( $data['currency'] ?? 'EUR' );
		$money     = function ( $amount ) use ( $cur, $lang ) {
			return self::money( $amount, $cur, $lang );
		};

		$is_ls     = 'lieferschein' === ( $data['invoice_type'] ?? '' ); // Delivery note: no prices, delivery address.
		$title_key = $is_ls ? 'ls_title' : 'title';

		$pdf = new Infopan_Rechnung_PDF();
		$pdf->set_title( $l( $title_key ) . ' ' . ( $data['invoice_number'] ?? '' ) );
		$pdf->add_page();

		$left         = 58;
		$addr_right   = 348;
		$brand_top    = 745;
		$company_name = trim( (string) ( $c['company_name'] ?? '' ) );
		$company_name = '' !== $company_name ? $company_name : get_bloginfo( 'name' );
		$subtitle     = trim( (string) ( $c['company_owner'] ?? '' ) );

		// Logo (media library attachment) or company name.
		$logo_path = '';
		if ( 'yes' === ( $c['pdf_show_logo'] ?? 'yes' ) && ! empty( $c['company_logo_id'] ) ) {
			$file = get_attached_file( absint( $c['company_logo_id'] ) );
			if ( $file && is_readable( $file ) ) {
				$logo_path = $file;
			}
		}
		$logo_drawn = false;
		if ( $logo_path ) {
			$w    = max( 75, min( 250, (float) ( $c['pdf_logo_width'] ?? 160 ) * 0.62 ) );
			$size = wp_getimagesize( $logo_path );
			$h    = ( $size && $size[0] > 0 ) ? $w * $size[1] / $size[0] : 55;
			if ( $h > 92 ) {
				$w = $w * 92 / $h;
				$h = 92;
			}
			$h          = max( 24, $h );
			$logo_y     = $brand_top - $h + 8;
			$logo_drawn = $pdf->image( $logo_path, $left, $logo_y, $w, $h );
			if ( $logo_drawn && '' !== $subtitle ) {
				$pdf->text( $left, max( 650, $logo_y - 12 ), $subtitle, 7 );
			}
		}
		if ( ! $logo_drawn ) {
			$pdf->set_fill_color( $secondary );
			$pdf->text( $left, $brand_top - 4, self::short( $company_name, 30 ), 20, true );
			$pdf->reset_color();
			if ( '' !== $subtitle ) {
				$pdf->text( $left, $brand_top - 22, $subtitle, 8 );
			}
		}

		// Seller block (top right).
		$address_lines = array();
		if ( ! empty( $c['company_address'] ) ) {
			$address_lines = array_values( array_filter( array_map( 'trim', preg_split( '/\r\n|\r|\n/', (string) $c['company_address'] ) ) ) );
		}
		if ( ! $address_lines && ! empty( $c['store_address_lines'] ) ) {
			$address_lines = array_values( array_filter( array_map( 'strval', (array) $c['store_address_lines'] ) ) );
		}
		$address_only = $address_lines;
		if ( ! empty( $c['company_phone'] ) ) {
			$address_lines[] = $l( 'phone' ) . ' ' . $c['company_phone'];
		}
		if ( ! empty( $c['company_email'] ) ) {
			$address_lines[] = $c['company_email'];
		}
		if ( ! empty( $c['company_website'] ) ) {
			$address_lines[] = preg_replace( '#^https?://#', '', rtrim( (string) $c['company_website'], '/' ) );
		}
		$tax_lines = array();
		if ( '' !== trim( (string) ( $c['vat_id'] ?? '' ) ) ) {
			$tax_lines[] = $l( 'vat_id' ) . ': ' . trim( (string) $c['vat_id'] );
		}
		if ( '' !== trim( (string) ( $c['tax_number'] ?? '' ) ) ) {
			$tax_lines[] = $l( 'tax_number' ) . ': ' . trim( (string) $c['tax_number'] );
		}
		$ay = 745;
		foreach ( array_merge( array_slice( $address_lines, 0, 7 ), $tax_lines ) as $line ) {
			$pdf->text( 420, $ay, self::short( $line, 34 ), 8 );
			$ay -= 11;
		}

		// Footer on every page.
		$page_no     = 1;
		$draw_footer = function () use ( $pdf, $c, $left, &$page_no, $data, $l, $is_ls ) {
			$pdf->set_stroke_color( '#d1d5db' );
			$pdf->line( $left, 105, 538, 105 );
			$pdf->reset_color();
			$bank = array_values(
				array_filter(
					array(
						trim( (string) ( $c['bank_name'] ?? '' ) ),
						'' !== trim( (string) ( $c['iban'] ?? '' ) ) ? 'IBAN: ' . trim( (string) $c['iban'] ) : '',
						'' !== trim( (string) ( $c['bic'] ?? '' ) ) ? 'BIC: ' . trim( (string) $c['bic'] ) : '',
					)
				)
			);
			$pay  = ! empty( $data['paid_at'] ) ? $l( 'paid_text' ) : sprintf( $l( 'pay_within' ), max( 0, absint( $c['payment_terms_days'] ?? 14 ) ) );
			$note = trim( (string) ( $c['footer_note'] ?? '' ) );
			$cols = array(
				$is_ls ? array( $left, $l( 'ls_invoice' ), $l( 'ls_invoice_text' ) ) : array( $left, $l( 'terms' ), $pay ),
				array( 245, $l( 'bank' ), $bank ? implode( "\n", $bank ) : '-' ),
				array( 420, $l( 'note' ), '' !== $note ? $note : $l( 'thanks' ) ),
			);
			foreach ( $cols as $col ) {
				$pdf->text( $col[0], 86, $col[1], 7, true );
				$fy = 72;
				foreach ( self::wrap( $col[2], 40, 4 ) as $line ) {
					$pdf->text( $col[0], $fy, $line, 7 );
					$fy -= 10;
				}
			}
			$pdf->text_right( 538, 40, $l( 'page' ) . ' ' . $page_no, 7 );
		};

		// Address window (DIN 5008).
		$cu           = (array) ( $data['customer'] ?? array() );
		if ( $is_ls && ! empty( $data['shipping_address']['address_1'] ) ) {
			$cu = array_merge( $cu, (array) $data['shipping_address'] ); // Delivery note goes to the delivery address.
		}
		$seller_cc    = strtoupper( (string) ( $c['seller_country'] ?? 'DE' ) );
		$sender_line  = implode( ' · ', array_filter( array_merge( array( $company_name ), array_slice( $address_only, 0, 3 ) ) ) );
		$cust_lines   = array();
		foreach ( array( 'company', 'name', 'address_1', 'address_2' ) as $k ) {
			if ( '' !== trim( (string) ( $cu[ $k ] ?? '' ) ) ) {
				$cust_lines[] = trim( (string) $cu[ $k ] );
			}
		}
		$pc_city = trim( ( $cu['postcode'] ?? '' ) . ' ' . ( $cu['city'] ?? '' ) );
		if ( '' !== $pc_city ) {
			$cust_lines[] = $pc_city;
		}
		$cc = strtoupper( (string) ( $cu['country'] ?? '' ) );
		if ( '' !== $cc && $cc !== $seller_cc ) {
			$cust_lines[] = mb_strtoupper( (string) ( ! empty( $cu['country_name'] ) ? $cu['country_name'] : $cc ), 'UTF-8' );
		}
		$addr_top = 625;
		$pdf->text( $left, $addr_top, self::short( $sender_line, 74 ), 6 );
		$pdf->set_stroke_color( '#d1d5db' );
		$pdf->line( $left, $addr_top - 5, $left + 242, $addr_top - 5 );
		$pdf->reset_color();
		$cy = $addr_top - 22;
		foreach ( array_slice( $cust_lines, 0, 7 ) as $line ) {
			$pdf->text( $left, $cy, self::short( $line, 44 ), 10 );
			$cy -= 13;
		}
		if ( ! $is_ls && '' !== trim( (string) ( $cu['vat_id'] ?? '' ) ) ) {
			$cy -= 3;
			$pdf->text( $left, $cy, $l( 'customer_vat_id' ) . ': ' . self::short( $cu['vat_id'], 24 ), 8 );
			$cy -= 13;
		}

		// Invoice details (right).
		$inv_date = (string) ( $data['invoice_date'] ?? current_time( 'Y-m-d' ) );
		$meta     = array(
			array( $l( 'date' ), self::date( $inv_date, $lang ) ),
			array( $l( 'delivery' ), self::date( ! empty( $data['delivery_date'] ) ? $data['delivery_date'] : $inv_date, $lang ) ),
		);
		if ( ! empty( $data['order_number'] ) ) {
			$meta[] = array( $l( 'order' ), '#' . $data['order_number'] . ( ! empty( $data['order_date'] ) ? ' ' . $l( 'of' ) . ' ' . self::date( $data['order_date'], $lang ) : '' ) );
		}
		if ( (int) ( $data['customer_id'] ?? 0 ) > 0 ) {
			$meta[] = array( $l( 'customer_no' ), (string) (int) $data['customer_id'] );
		}
		if ( ! $is_ls && ! empty( $data['payment_method'] ) ) {
			$meta[] = array( $l( 'payment' ), (string) $data['payment_method'] );
		}
		if ( $is_ls ) {
			// Delivery notes show neither payment nor due date.
		} elseif ( ! empty( $data['paid_at'] ) ) {
			$meta[] = array( $l( 'paid' ), self::date( substr( (string) $data['paid_at'], 0, 10 ), $lang ) );
		} elseif ( ! empty( $data['due_date'] ) ) {
			$meta[] = array( $l( 'due' ), self::date( $data['due_date'], $lang ) );
		}
		if ( ! $is_ls && ! empty( $data['replaces_invoice'] ) ) {
			$meta[] = array( $l( 'replaces' ), (string) $data['replaces_invoice'] );
		}
		$my = $addr_top - 8;
		foreach ( $meta as $m ) {
			$pdf->text( $addr_right, $my, self::short( $m[0], 18 ), 9 );
			$pdf->text( $addr_right + 92, $my, self::short( $m[1], 26 ), 9 );
			$my -= 13;
		}
		$pdf->text( $addr_right, $my, $l( $is_ls ? 'ls_number' : 'number' ), 9, true );
		$pdf->set_fill_color( '#dbeafe' );
		$pdf->rect( $addr_right + 89, $my - 5, 103, 17, 'f' );
		$pdf->set_fill_color( $accent );
		$pdf->text( $addr_right + 95, $my, self::short( (string) ( $data['invoice_number'] ?? '' ), 22 ), 10, true );
		$pdf->reset_color();

		$title_y = min( 468, $my - 30, $cy - 14 );
		$pdf->set_fill_color( $secondary );
		$pdf->text( $left, $title_y, $l( $title_key ), 18, true );
		$pdf->reset_color();

		// Items.
		$items          = array_values( (array) ( $data['items'] ?? array() ) );
		if ( $is_ls ) {
			$items = array_values(
				array_filter(
					$items,
					function ( $it ) {
						return 'product' === ( $it['line_type'] ?? 'product' ); // Delivery note: products only (no shipping or fees).
					}
				)
			);
		}
		$incl           = 1 === (int) ( $data['prices_include_tax'] ?? 1 );
		$small_business = 'yes' === ( $c['small_business'] ?? 'no' );
		$table_y        = $title_y - 28;
		$col            = $is_ls
			? array(
				'pos'   => $left + 6,
				'sku'   => $left + 34,
				'name'  => $left + 112,
				'qty_r' => 534,
			)
			: array(
				'pos'     => $left + 6,
				'sku'     => $left + 30,
				'name'    => $left + 96,
				'qty_r'   => 352,
				'vat_r'   => 392,
				'unit_r'  => 462,
				'total_r' => 534,
			);
		$name_chars     = $is_ls ? 62 : 40;
		$price_word     = $small_business ? '' : ( $incl ? $l( 'gross_word' ) : $l( 'net_word' ) );
		$header         = function ( $y ) use ( $pdf, $accent, $left, $col, $price_word, $l, $is_ls ) {
			$pdf->set_fill_color( $accent );
			$pdf->rect( $left, $y, 538 - $left, 20, 'f' );
			$pdf->set_fill_color( '#ffffff' );
			$pdf->text( $col['pos'], $y + 7, $l( 'pos' ), 8, true );
			$pdf->text( $col['sku'], $y + 7, $l( 'sku' ), 8, true );
			$pdf->text( $col['name'], $y + 7, $l( 'item' ), 8, true );
			$pdf->text_right( $col['qty_r'], $y + 7, $l( 'qty' ), 8, true );
			if ( ! $is_ls ) {
				$pdf->text_right( $col['vat_r'], $y + 7, $l( 'vat' ), 8, true );
				$pdf->text_right( $col['unit_r'], $y + 7, $l( 'unit' ), 8, true );
				$pdf->text_right( $col['total_r'], $y + 7, '' !== $price_word ? $l( 'total' ) . ' (' . $price_word . ')' : $l( 'total' ), 8, true );
			}
			$pdf->reset_color();
		};
		$new_page       = function () use ( $pdf, $left, $secondary, $data, &$page_no, $draw_footer, $l, $title_key ) {
			$draw_footer();
			$pdf->add_page();
			++$page_no;
			$pdf->set_fill_color( $secondary );
			$pdf->text( $left, 800, $l( $title_key ) . ' ' . (string) ( $data['invoice_number'] ?? '' ) . ' – ' . $l( 'continued' ), 12, true );
			$pdf->text_right( 538, 800, $l( 'page' ) . ' ' . $page_no, 9 );
			$pdf->reset_color();
			return 770;
		};

		$header( $table_y );
		$row_y  = $table_y - 16;
		$pos    = 1;
		$bottom = 130;
		foreach ( $items as $item ) {
			$name_lines = self::wrap( (string) ( $item['name'] ?? '' ), $name_chars, 3 );
			$name_lines = $name_lines ? $name_lines : array( '' );
			$row_h      = 10 + 10 * count( $name_lines );
			if ( $row_y - $row_h < $bottom ) {
				$row_y = $new_page();
				$header( $row_y );
				$row_y -= 16;
			}
			$qty      = (float) ( $item['qty'] ?? 1 );
			$qty_txt  = ( abs( $qty - round( $qty ) ) < 0.001 ) ? (string) (int) round( $qty ) : self::number( $qty, $lang );
			$line_net = isset( $item['subtotal'] ) ? (float) $item['subtotal'] : (float) ( $item['total_net'] ?? 0 );
			$line_tax = isset( $item['subtotal_tax'] ) ? (float) $item['subtotal_tax'] : (float) ( $item['tax'] ?? 0 );
			$line     = $incl ? $line_net + $line_tax : $line_net;
			$unit     = abs( $qty ) > 0 ? $line / $qty : $line;
			$rate     = isset( $item['tax_rate'] ) ? (float) $item['tax_rate'] : self::derive_rate( $item['total_net'] ?? 0, $item['tax'] ?? 0 );
			$pdf->text( $col['pos'], $row_y, (string) $pos, 9 );
			$pdf->text( $col['sku'], $row_y, self::short( (string) ( $item['sku'] ?? '' ), 12 ), 8 );
			$ly = $row_y;
			foreach ( $name_lines as $nl ) {
				$pdf->text( $col['name'], $ly, $nl, 9 );
				$ly -= 10;
			}
			$pdf->text_right( $col['qty_r'], $row_y, $qty_txt, 9 );
			if ( ! $is_ls ) {
				$pdf->text_right( $col['vat_r'], $row_y, $small_business ? '-' : self::pct( $rate, $lang ), 9 );
				$pdf->text_right( $col['unit_r'], $row_y, $money( $unit ), 9 );
				$pdf->text_right( $col['total_r'], $row_y, $money( $line ), 9 );
			}
			$row_y -= $row_h;
			$pdf->set_stroke_color( '#e5e7eb' );
			$pdf->line( $left, $row_y + 12, 538, $row_y + 12 );
			$pdf->reset_color();
			++$pos;
		}
		$pdf->set_stroke_color( $accent );
		$pdf->line( $left, $row_y + 12, 538, $row_y + 12 );
		$pdf->reset_color();

		if ( $is_ls ) {
			$draw_footer();
			return $pdf->render();
		}

		// Totals: discount, net and VAT per rate, gross.
		$totals    = (array) ( $data['totals'] ?? array() );
		$breakdown = ! empty( $data['tax_breakdown'] ) ? (array) $data['tax_breakdown'] : self::tax_breakdown( $items );
		$disc_net  = (float) ( $totals['discount'] ?? 0 );
		$disc_tax  = (float) ( $totals['discount_tax'] ?? 0 );
		$rows      = array();
		if ( abs( $disc_net ) >= 0.005 && isset( $items[0]['subtotal_tax'] ) ) {
			$sum = 0.0;
			foreach ( $items as $it ) {
				$sum += $incl ? (float) $it['subtotal'] + (float) $it['subtotal_tax'] : (float) $it['subtotal'];
			}
			$rows[]  = array( $l( 'subtotal' ), $money( $sum ) );
			$coupons = array_filter( (array) ( $data['coupons'] ?? array() ) );
			$rows[]  = array( $l( 'discount' ) . ( $coupons ? ' (' . self::short( mb_strtoupper( implode( ', ', $coupons ), 'UTF-8' ), 18 ) . ')' : '' ), $money( -1 * ( $incl ? $disc_net + $disc_tax : $disc_net ) ) );
		}
		if ( ! $small_business ) {
			$rows[] = array( $l( 'net_amount' ), $money( (float) ( $totals['net'] ?? 0 ) ) );
			foreach ( $breakdown as $b ) {
				if ( abs( (float) $b['tax'] ) < 0.005 && abs( (float) $b['net'] ) < 0.005 ) {
					continue;
				}
				$rows[] = array( sprintf( $l( 'vat_on' ), self::pct( (float) $b['rate'], $lang ), $money( (float) $b['net'] ) ), $money( (float) $b['tax'] ) );
			}
			if ( ! $breakdown ) {
				$rows[] = array( $l( 'vat' ), $money( (float) ( $totals['tax'] ?? 0 ) ) );
			}
		}
		$notes  = array_values( array_filter( array_map( 'strval', (array) ( $data['tax_notes'] ?? array() ) ) ) );
		$needed = count( $rows ) * 15 + 40 + count( $notes ) * 11;
		$ty     = $row_y - 12;
		if ( $ty - $needed < $bottom ) {
			$ty = $new_page() - 10;
		}
		foreach ( $rows as $r ) {
			$pdf->text( 318, $ty, $r[0], 9 );
			$pdf->text_right( 538, $ty, $r[1], 9 );
			$ty -= 15;
		}
		if ( $rows ) {
			$pdf->set_stroke_color( $accent );
			$pdf->line( 316, $ty + 8, 538, $ty + 8 );
			$pdf->reset_color();
		}
		$pdf->set_fill_color( $secondary );
		$pdf->text( 318, $ty - 8, $l( 'grand_total' ), 13, true );
		$pdf->text_right( 538, $ty - 8, $money( (float) ( $totals['gross'] ?? 0 ) ), 13, true );
		$pdf->reset_color();
		$row_y = $ty - 26;

		if ( $notes ) {
			$ny = $row_y - 6;
			if ( $ny - count( $notes ) * 22 < $bottom ) {
				$ny = $new_page() - 10;
			}
			foreach ( $notes as $note ) {
				foreach ( self::wrap( $note, 100, 3 ) as $nl ) {
					$pdf->text( $left, $ny, $nl, 8 );
					$ny -= 11;
				}
				$ny -= 3;
			}
		}
		$draw_footer();
		return $pdf->render();
	}

	/**
	 * Date in the invoice language.
	 *
	 * @param string $date Y-m-d.
	 * @param string $lang Language.
	 * @return string
	 */
	private static function date( $date, $lang ) {
		$ts = strtotime( (string) $date );
		return $ts ? gmdate( 'en' === $lang ? 'Y-m-d' : 'd.m.Y', $ts ) : (string) $date;
	}

	/**
	 * Number with two decimals.
	 *
	 * @param float  $value Value.
	 * @param string $lang  Language.
	 * @return string
	 */
	private static function number( $value, $lang ) {
		return 'en' === $lang ? number_format( (float) $value, 2, '.', ',' ) : number_format( (float) $value, 2, ',', '.' );
	}

	/**
	 * Money.
	 *
	 * @param float  $amount   Amount.
	 * @param string $currency Currency code.
	 * @param string $lang     Language.
	 * @return string
	 */
	private static function money( $amount, $currency, $lang ) {
		$amount = round( (float) $amount, 2 );
		if ( abs( $amount ) < 0.005 ) {
			$amount = 0.0;
		}
		return self::number( $amount, $lang ) . ' ' . ( 'EUR' === $currency ? '€' : $currency );
	}

	/**
	 * Percentage.
	 *
	 * @param float  $rate Rate.
	 * @param string $lang Language.
	 * @return string
	 */
	private static function pct( $rate, $lang ) {
		$sep = 'en' === $lang ? '.' : ',';
		return rtrim( rtrim( number_format( (float) $rate, 2, $sep, '' ), '0' ), $sep ) . ' %';
	}

	/**
	 * Shorten text (multibyte safe).
	 *
	 * @param string $text Text.
	 * @param int    $max  Characters.
	 * @return string
	 */
	private static function short( $text, $max ) {
		$text = trim( html_entity_decode( wp_strip_all_tags( (string) $text ), ENT_QUOTES, 'UTF-8' ) );
		if ( mb_strlen( $text, 'UTF-8' ) <= $max ) {
			return $text;
		}
		return rtrim( mb_substr( $text, 0, max( 0, $max - 1 ), 'UTF-8' ) ) . '…';
	}

	/**
	 * Wrap text into lines.
	 *
	 * @param string $text      Text.
	 * @param int    $max_chars Characters per line.
	 * @param int    $max_lines Maximum lines.
	 * @return string[]
	 */
	private static function wrap( $text, $max_chars, $max_lines ) {
		$text  = html_entity_decode( wp_strip_all_tags( (string) $text ), ENT_QUOTES, 'UTF-8' );
		$lines = array();
		foreach ( (array) preg_split( '/\r\n|\r|\n/', $text ) as $paragraph ) {
			$paragraph = trim( (string) $paragraph );
			if ( '' === $paragraph ) {
				continue;
			}
			$line = '';
			foreach ( (array) preg_split( '/\s+/', $paragraph ) as $word ) {
				$candidate = '' === $line ? $word : $line . ' ' . $word;
				if ( mb_strlen( $candidate, 'UTF-8' ) <= $max_chars ) {
					$line = $candidate;
					continue;
				}
				if ( '' !== $line ) {
					$lines[] = $line;
				}
				$line = $word;
				if ( count( $lines ) >= $max_lines ) {
					break 2;
				}
			}
			if ( '' !== $line && count( $lines ) < $max_lines ) {
				$lines[] = $line;
			}
			if ( count( $lines ) >= $max_lines ) {
				break;
			}
		}
		return array_slice( $lines, 0, $max_lines );
	}
}
