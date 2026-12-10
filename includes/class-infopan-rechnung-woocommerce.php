<?php
/**
 * WooCommerce integration: automatic invoices, e-mails, order screen and the VAT ID field.
 *
 * @package Infopan_Rechnung
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * WooCommerce.
 */
class Infopan_Rechnung_WooCommerce {

	/** Block checkout field (same ID as Pro, so existing orders keep their VAT ID). */
	const BLOCK_VAT_FIELD = 'infopan/vat-id';

	/**
	 * Register hooks.
	 */
	public static function init() {
		add_action( 'woocommerce_payment_complete', array( __CLASS__, 'on_payment_complete' ), 10, 1 );
		add_action( 'woocommerce_order_status_processing', array( __CLASS__, 'on_processing' ), 20, 1 );
		add_action( 'woocommerce_order_status_completed', array( __CLASS__, 'on_completed' ), 20, 1 );
		add_action( 'woocommerce_checkout_order_processed', array( __CLASS__, 'on_checkout_processed' ), 30, 3 );
		add_action( 'woocommerce_store_api_checkout_order_processed', array( __CLASS__, 'on_store_api_order' ), 30, 1 );
		add_filter( 'woocommerce_email_attachments', array( __CLASS__, 'attach_to_wc_email' ), 10, 4 );

		add_filter( 'woocommerce_checkout_fields', array( __CLASS__, 'checkout_fields' ) );
		add_action( 'woocommerce_checkout_create_order', array( __CLASS__, 'save_checkout_fields' ), 10, 2 );
		add_action( 'woocommerce_after_checkout_validation', array( __CLASS__, 'validate_classic_vat_id' ), 10, 2 );
		if ( did_action( 'woocommerce_init' ) ) {
			self::register_block_field();
		} else {
			add_action( 'woocommerce_init', array( __CLASS__, 'register_block_field' ) );
		}

		add_action( 'add_meta_boxes', array( __CLASS__, 'add_order_box' ) );
		add_filter( 'manage_edit-shop_order_columns', array( __CLASS__, 'order_column' ), 30 );
		add_action( 'manage_shop_order_posts_custom_column', array( __CLASS__, 'render_legacy_column' ), 30, 2 );
		add_filter( 'woocommerce_shop_order_list_table_columns', array( __CLASS__, 'order_column' ), 30 );
		add_action( 'woocommerce_shop_order_list_table_custom_column', array( __CLASS__, 'render_hpos_column' ), 30, 2 );
		add_action( 'admin_post_infopan_rechnung_create', array( __CLASS__, 'admin_create' ) );
		add_action( 'admin_post_infopan_rechnung_create_ls', array( __CLASS__, 'admin_create_delivery_note' ) );
		add_action( 'admin_post_infopan_rechnung_send', array( __CLASS__, 'admin_send' ) );
	}

	/* ------------------------------------------------------------------ automatic flow */

	/**
	 * Payment complete.
	 *
	 * @param int $order_id Order ID.
	 */
	public static function on_payment_complete( $order_id ) {
		self::handle_event( $order_id, 'payment_complete' );
	}

	/**
	 * Status processing.
	 *
	 * @param int $order_id Order ID.
	 */
	public static function on_processing( $order_id ) {
		self::handle_event( $order_id, 'processing' );
	}

	/**
	 * Status completed.
	 *
	 * @param int $order_id Order ID.
	 */
	public static function on_completed( $order_id ) {
		self::handle_event( $order_id, 'completed' );
	}

	/**
	 * Classic checkout: some gateways mark the order as paid before woocommerce_payment_complete fires.
	 *
	 * @param int      $order_id Order ID.
	 * @param array    $posted   Posted data.
	 * @param WC_Order $order    Order.
	 */
	public static function on_checkout_processed( $order_id, $posted = array(), $order = null ) {
		$order = $order instanceof WC_Order ? $order : wc_get_order( $order_id );
		if ( $order && $order->is_paid() ) {
			self::handle_event( $order->get_id(), 'payment_complete' );
		}
	}

	/**
	 * Block checkout: copy the VAT ID to the standard meta key, then as classic checkout.
	 *
	 * @param WC_Order $order Order.
	 */
	public static function on_store_api_order( $order ) {
		if ( ! $order instanceof WC_Order ) {
			return;
		}
		$vat = self::normalize_vat_id( (string) $order->get_meta( '_wc_other/' . self::BLOCK_VAT_FIELD ) );
		if ( '' !== $vat && '' === (string) $order->get_meta( '_imf_customer_vat_id' ) ) {
			$order->update_meta_data( '_imf_customer_vat_id', $vat );
			$order->save();
		}
		self::on_checkout_processed( $order->get_id(), array(), $order );
	}

	/**
	 * Run the configured action of an event once per order (same lock keys as Pro).
	 *
	 * @param int    $order_id Order ID.
	 * @param string $event    Event.
	 * @return int|false Invoice ID.
	 */
	public static function handle_event( $order_id, $event ) {
		$order = wc_get_order( $order_id );
		if ( ! $order || ! isset( Infopan_Rechnung_Settings::FLOW_EVENTS[ $event ] ) ) {
			return false;
		}
		$action = sanitize_key( (string) Infopan_Rechnung_Settings::get( Infopan_Rechnung_Settings::FLOW_EVENTS[ $event ], 'none' ) );
		if ( ! in_array( $action, array( 'rechnung_create', 'rechnung_send' ), true ) ) {
			return false;
		}
		$lock_key = '_imf_flow_done_' . $event . '_' . substr( md5( $action ), 0, 10 );
		if ( 'yes' === $order->get_meta( $lock_key ) ) {
			return false;
		}
		$invoice_id = Infopan_Rechnung_Invoice::create_for_order( $order->get_id() );
		if ( is_wp_error( $invoice_id ) ) {
			Infopan_Rechnung_Logger::log( 'order', $order->get_id(), 'document_error', $invoice_id->get_error_message(), array( 'event' => $event ) );
			return false;
		}
		$order = wc_get_order( $order->get_id() );
		Infopan_Rechnung_Invoice::sync_payment_state( $invoice_id, $order );
		Infopan_Rechnung_Logger::log( 'order', $order->get_id(), 'flow_event', 'Automatic invoice rule ran.', array( 'event' => $event, 'action' => $action ) );
		if ( 'rechnung_send' === $action && 'yes' === Infopan_Rechnung_Settings::get( 'send_invoice_email', 'yes' ) && 'sent' !== self::email_state( $order ) ) {
			// The invoice travels with the WooCommerce order e-mail of this request if one is sent; otherwise on its own.
			if ( self::wc_email_follows( $order, $event ) ) {
				self::$pending[ $order->get_id() ] = $invoice_id;
				if ( ! has_action( 'shutdown', array( __CLASS__, 'send_pending' ) ) ) {
					add_action( 'shutdown', array( __CLASS__, 'send_pending' ) );
				}
			} else {
				self::send_invoice_mail( $order, $invoice_id );
			}
		}
		$order->update_meta_data( $lock_key, 'yes' );
		$order->save();
		return $invoice_id;
	}

	/** @var array Invoices waiting for the WooCommerce order e-mail of this request (order ID => invoice ID). */
	private static $pending = array();

	/**
	 * End of request: an invoice that was not attached to a WooCommerce e-mail is sent on its own.
	 */
	public static function send_pending() {
		foreach ( self::$pending as $order_id => $invoice_id ) {
			$order = wc_get_order( $order_id );
			if ( $order && 'sent' !== self::email_state( $order ) ) {
				self::send_invoice_mail( $order, $invoice_id );
			}
		}
		self::$pending = array();
	}

	/**
	 * Will WooCommerce send its processing/completed customer e-mail for this status change (so the PDF can be
	 * attached there instead of sending a second e-mail)?
	 *
	 * @param WC_Order $order Order.
	 * @param string   $event Event.
	 * @return bool
	 */
	private static function wc_email_follows( $order, $event ) {
		$map = array(
			'processing' => 'WC_Email_Customer_Processing_Order',
			'completed'  => 'WC_Email_Customer_Completed_Order',
		);
		if ( ! isset( $map[ $event ] ) || ! function_exists( 'WC' ) || ! WC()->mailer() ) {
			return false;
		}
		$emails = WC()->mailer()->get_emails();
		$email  = $emails[ $map[ $event ] ] ?? null;
		return $email && $email->is_enabled() && '' !== (string) $order->get_billing_email();
	}

	/**
	 * Attach the invoice to the WooCommerce processing/completed e-mail if it was not sent separately.
	 *
	 * @param array    $attachments Attachments.
	 * @param string   $email_id    E-mail ID.
	 * @param mixed    $order       Order.
	 * @param WC_Email $email       E-mail.
	 * @return array
	 */
	public static function attach_to_wc_email( $attachments, $email_id, $order, $email = null ) {
		if ( ! $order instanceof WC_Order || ! in_array( $email_id, array( 'customer_processing_order', 'customer_completed_order' ), true ) ) {
			return $attachments;
		}
		if ( 'yes' !== Infopan_Rechnung_Settings::get( 'send_invoice_email', 'yes' ) ) {
			return $attachments;
		}
		$order      = wc_get_order( $order->get_id() );
		$invoice_id = $order ? Infopan_Rechnung_Invoice::active_invoice_id( $order->get_id() ) : 0;
		if ( ! $invoice_id || 'sent' === self::email_state( $order ) ) {
			return $attachments;
		}
		if ( true !== Infopan_Rechnung_Invoice::ensure_pdf( $invoice_id ) ) {
			return $attachments;
		}
		$invoice = Infopan_Rechnung_Invoice::get( $invoice_id );
		if ( $invoice && is_file( $invoice->pdf_path ) && ! in_array( $invoice->pdf_path, (array) $attachments, true ) ) {
			$attachments[] = $invoice->pdf_path;
			self::mark_email_state( $order, true );
			Infopan_Rechnung_Logger::log( 'invoice', $invoice_id, 'document_email_sent', 'Invoice attached to the WooCommerce order e-mail.', array( 'email' => $email_id ) );
		}
		return $attachments;
	}

	/**
	 * Send the invoice in its own e-mail.
	 *
	 * @param WC_Order $order      Order.
	 * @param int      $invoice_id Invoice ID.
	 * @return bool
	 */
	public static function send_invoice_mail( $order, $invoice_id ) {
		$ready   = Infopan_Rechnung_Invoice::ensure_pdf( $invoice_id );
		$invoice = Infopan_Rechnung_Invoice::get( $invoice_id );
		$to      = (string) $order->get_billing_email();
		if ( true !== $ready || ! $invoice || '' === $to ) {
			self::mark_email_state( $order, false );
			Infopan_Rechnung_Logger::log( 'invoice', $invoice_id, 'document_email_failed', 'The invoice e-mail could not be sent (PDF or e-mail address missing).', array() );
			return false;
		}
		$subject = trim( (string) Infopan_Rechnung_Settings::get( 'email_subject_rechnung', '' ) );
		$body    = trim( (string) Infopan_Rechnung_Settings::get( 'email_body_rechnung', '' ) );
		$subject = '' !== $subject ? $subject : self::default_subject();
		$body    = '' !== $body ? $body : self::default_body();
		$subject = self::replace_tags( $subject, $order, $invoice );
		$body    = self::replace_tags( $body, $order, $invoice );
		$html    = nl2br( esc_html( $body ) );
		if ( WC()->mailer() ) {
			$html = WC()->mailer()->wrap_message( $subject, $html );
		}
		$sent = wp_mail( $to, $subject, $html, self::mail_headers(), array( $invoice->pdf_path ) );
		self::mark_email_state( $order, (bool) $sent );
		Infopan_Rechnung_Logger::log( 'invoice', $invoice_id, $sent ? 'document_email_sent' : 'document_email_failed', $sent ? 'Invoice e-mail sent.' : 'The invoice e-mail could not be sent.', array( 'to' => $to ) );
		return (bool) $sent;
	}

	/**
	 * Default e-mail subject (German, like the invoice).
	 *
	 * @return string
	 */
	public static function default_subject() {
		return 'Ihre Rechnung {invoice_number}';
	}

	/**
	 * Default e-mail text (German, like the invoice).
	 *
	 * @return string
	 */
	public static function default_body() {
		return "Hallo {customer_name},\n\nim Anhang finden Sie Ihre Rechnung {invoice_number} als PDF.\n\nVielen Dank.";
	}

	/**
	 * Replace placeholders.
	 *
	 * @param string   $text    Text.
	 * @param WC_Order $order   Order.
	 * @param object   $invoice Invoice.
	 * @return string
	 */
	private static function replace_tags( $text, $order, $invoice ) {
		return strtr(
			(string) $text,
			array(
				'{invoice_number}' => $invoice->invoice_number,
				'{customer_name}'  => trim( $order->get_billing_first_name() . ' ' . $order->get_billing_last_name() ),
				'{order_number}'   => $order->get_order_number(),
				'{order_date}'     => $order->get_date_created() ? $order->get_date_created()->date_i18n( 'd.m.Y' ) : '',
				'{total}'          => html_entity_decode( wp_strip_all_tags( $order->get_formatted_order_total() ), ENT_QUOTES, 'UTF-8' ),
				'{payment_method}' => $order->get_payment_method_title(),
				'{site_name}'      => get_bloginfo( 'name' ),
				'{company_name}'   => Infopan_Rechnung_Settings::get( 'company_name', get_bloginfo( 'name' ) ),
			)
		);
	}

	/**
	 * Mail headers.
	 *
	 * @return string[]
	 */
	private static function mail_headers() {
		$headers = array( 'Content-Type: text/html; charset=UTF-8' );
		$name    = preg_replace( '/[\r\n]+/', ' ', trim( (string) Infopan_Rechnung_Settings::get( 'email_from_name', get_bloginfo( 'name' ) ) ) );
		$from    = sanitize_email( (string) Infopan_Rechnung_Settings::get( 'email_from_address', '' ) );
		$reply   = sanitize_email( (string) Infopan_Rechnung_Settings::get( 'email_reply_to', '' ) );
		if ( $from ) {
			$headers[] = 'From: ' . ( '' !== $name ? $name : get_bloginfo( 'name' ) ) . ' <' . $from . '>';
		}
		if ( $reply ) {
			$headers[] = 'Reply-To: ' . $reply;
		}
		return $headers;
	}

	/**
	 * E-mail state of the invoice of an order: sent, failed or none.
	 *
	 * @param WC_Order $order Order.
	 * @return string
	 */
	public static function email_state( $order ) {
		$state = sanitize_key( (string) $order->get_meta( '_imf_rechnung_email_status' ) );
		if ( in_array( $state, array( 'sent', 'failed' ), true ) ) {
			return $state;
		}
		return 'yes' === $order->get_meta( '_imf_rechnung_email_sent' ) ? 'sent' : 'none';
	}

	/**
	 * Store the e-mail state (same meta keys as Pro).
	 *
	 * @param WC_Order $order Order.
	 * @param bool     $sent  Sent.
	 */
	private static function mark_email_state( $order, $sent ) {
		$now = current_time( 'mysql' );
		$order->update_meta_data( '_imf_rechnung_email_status', $sent ? 'sent' : 'failed' );
		$order->update_meta_data( '_imf_rechnung_email_attempted_at', $now );
		if ( $sent ) {
			$order->update_meta_data( '_imf_rechnung_email_sent', 'yes' );
			$order->update_meta_data( '_imf_rechnung_email_sent_at', $now );
		}
		$order->save();
	}

	/* ------------------------------------------------------------------ VAT ID at checkout */

	/**
	 * Normalize a VAT ID.
	 *
	 * @param string $value Value.
	 * @return string
	 */
	public static function normalize_vat_id( $value ) {
		return substr( strtoupper( preg_replace( '/[\s.\-\/]+/', '', sanitize_text_field( (string) $value ) ) ), 0, 20 );
	}

	/**
	 * Format check: '' = valid or empty, otherwise an error message.
	 *
	 * @param string $value Value.
	 * @return string
	 */
	public static function vat_id_error( $value ) {
		$v = self::normalize_vat_id( $value );
		if ( '' === $v ) {
			return '';
		}
		if ( preg_match( '/^(AT|BE|BG|CY|CZ|DE|DK|EE|EL|GR|ES|FI|FR|HR|HU|IE|IT|LT|LU|LV|MT|NL|PL|PT|RO|SE|SI|SK|XI|CH|GB|NO)[0-9A-Z+*]{2,13}$/', $v ) || preg_match( '/^[0-9]{5,20}$/', $v ) ) {
			return '';
		}
		return __( 'Please check the VAT ID (for example DE123456789).', 'infopan-rechnung' );
	}

	/**
	 * Classic checkout field.
	 *
	 * @param array $fields Fields.
	 * @return array
	 */
	public static function checkout_fields( $fields ) {
		if ( 'yes' === Infopan_Rechnung_Settings::get( 'enable_customer_vat_id', 'yes' ) ) {
			$fields['billing']['imf_customer_vat_id'] = array(
				'type'        => 'text',
				'label'       => __( 'VAT ID (optional, for businesses)', 'infopan-rechnung' ),
				'required'    => false,
				'priority'    => 122,
				'placeholder' => 'DE123456789',
			);
		}
		return $fields;
	}

	/**
	 * Validate the classic field.
	 *
	 * @param array    $data   Data.
	 * @param WP_Error $errors Errors.
	 */
	public static function validate_classic_vat_id( $data, $errors ) {
		if ( 'yes' !== Infopan_Rechnung_Settings::get( 'enable_customer_vat_id', 'yes' ) ) {
			return;
		}
		$msg = self::vat_id_error( (string) ( $data['imf_customer_vat_id'] ?? '' ) );
		if ( '' !== $msg && is_object( $errors ) ) {
			$errors->add( 'imf_vat_id', $msg );
		}
	}

	/**
	 * Save the classic field.
	 *
	 * @param WC_Order $order Order.
	 * @param array    $data  Checkout data (sanitized by WooCommerce).
	 */
	public static function save_checkout_fields( $order, $data ) {
		$vat = self::normalize_vat_id( (string) ( $data['imf_customer_vat_id'] ?? '' ) );
		if ( '' !== $vat ) {
			$order->update_meta_data( '_imf_customer_vat_id', $vat );
		}
	}

	/**
	 * Block checkout field (WooCommerce 8.9+).
	 */
	public static function register_block_field() {
		if ( 'yes' !== Infopan_Rechnung_Settings::get( 'enable_customer_vat_id', 'yes' ) || ! function_exists( 'woocommerce_register_additional_checkout_field' ) ) {
			return;
		}
		try {
			woocommerce_register_additional_checkout_field(
				array(
					'id'                => self::BLOCK_VAT_FIELD,
					'label'             => __( 'VAT ID (optional, for businesses)', 'infopan-rechnung' ),
					'optionalLabel'     => __( 'VAT ID (optional, for businesses)', 'infopan-rechnung' ),
					'location'          => 'order',
					'type'              => 'text',
					'required'          => false,
					'attributes'        => array(
						'autocomplete' => 'off',
						'maxLength'    => 20,
					),
					'sanitize_callback' => array( __CLASS__, 'normalize_vat_id' ),
					'validate_callback' => function ( $value ) {
						$msg = self::vat_id_error( $value );
						return '' !== $msg ? new WP_Error( 'imf_vat_id', $msg ) : true;
					},
				)
			);
		} catch ( Throwable $e ) {
			Infopan_Rechnung_Logger::log( 'system', 0, 'block_field_failed', 'The VAT ID field for the block checkout could not be registered.', array( 'error' => $e->getMessage() ) );
		}
	}

	/* ------------------------------------------------------------------ order screens */

	/**
	 * Meta box on the order screen (classic and HPOS).
	 */
	public static function add_order_box() {
		$screens = array( 'shop_order', 'woocommerce_page_wc-orders' );
		if ( function_exists( 'wc_get_page_screen_id' ) ) {
			$screens[] = wc_get_page_screen_id( 'shop-order' );
		}
		foreach ( array_unique( array_filter( $screens ) ) as $screen ) {
			add_meta_box( 'infopan_rechnung_order', __( 'Invoice', 'infopan-rechnung' ), array( __CLASS__, 'order_box' ), $screen, 'side', 'high' );
		}
	}

	/**
	 * Meta box content.
	 *
	 * @param WP_Post|WC_Order $post_or_order Post or order.
	 */
	public static function order_box( $post_or_order ) {
		$order = $post_or_order instanceof WC_Order ? $post_or_order : wc_get_order( $post_or_order instanceof WP_Post ? $post_or_order->ID : 0 );
		if ( ! $order ) {
			return;
		}
		$invoice_id = Infopan_Rechnung_Invoice::active_invoice_id( $order->get_id() );
		$vat        = (string) $order->get_meta( '_imf_customer_vat_id' );
		if ( '' !== $vat ) {
			echo '<p>' . esc_html__( 'VAT ID', 'infopan-rechnung' ) . ': <strong>' . esc_html( $vat ) . '</strong></p>';
		}
		if ( $invoice_id ) {
			$invoice = Infopan_Rechnung_Invoice::get( $invoice_id );
			$state   = self::email_state( $order );
			echo '<p><strong>' . esc_html( $invoice->invoice_number ) . '</strong> · ' . esc_html( mysql2date( get_option( 'date_format' ), $invoice->created_at ) ) . '</p>';
			if ( 'sent' === $state ) {
				echo '<p class="infopan-rechnung-ok">' . esc_html__( 'Sent to the customer by e-mail.', 'infopan-rechnung' ) . '</p>';
			} elseif ( 'failed' === $state ) {
				echo '<p class="infopan-rechnung-warn">' . esc_html__( 'The e-mail could not be sent.', 'infopan-rechnung' ) . '</p>';
			}
			echo '<p><a class="button" href="' . esc_url( Infopan_Rechnung_Admin::download_url( $invoice_id ) ) . '">' . esc_html__( 'Download PDF', 'infopan-rechnung' ) . '</a> ';
			echo '<a class="button" href="' . esc_url( self::send_url( $invoice_id ) ) . '">' . esc_html( 'sent' === $state ? __( 'Send again', 'infopan-rechnung' ) : __( 'Send by e-mail', 'infopan-rechnung' ) ) . '</a></p>';
		} else {
			echo '<p>' . esc_html__( 'No invoice yet.', 'infopan-rechnung' ) . '</p>';
			echo '<p><a class="button button-primary" href="' . esc_url( self::create_url( $order->get_id(), true ) ) . '">' . esc_html__( 'Create and send', 'infopan-rechnung' ) . '</a> ';
			echo '<a class="button" href="' . esc_url( self::create_url( $order->get_id(), false ) ) . '">' . esc_html__( 'Create only', 'infopan-rechnung' ) . '</a></p>';
		}
		// Delivery note (no prices; own number range).
		$ls_id = Infopan_Rechnung_Invoice::active_document_id( $order->get_id(), 'lieferschein' );
		echo '<hr><p><strong>' . esc_html__( 'Delivery note', 'infopan-rechnung' ) . '</strong></p>';
		if ( $ls_id ) {
			$ls = Infopan_Rechnung_Invoice::get( $ls_id );
			echo '<p>' . esc_html( $ls->invoice_number ) . ' · ' . esc_html( mysql2date( get_option( 'date_format' ), $ls->created_at ) ) . '</p>';
			echo '<p><a class="button" href="' . esc_url( Infopan_Rechnung_Admin::download_url( $ls_id ) ) . '">' . esc_html__( 'Download PDF', 'infopan-rechnung' ) . '</a></p>';
		} else {
			echo '<p><a class="button" href="' . esc_url( self::create_ls_url( $order->get_id() ) ) . '">' . esc_html__( 'Create delivery note', 'infopan-rechnung' ) . '</a></p>';
		}
		$others = array_filter(
			Infopan_Rechnung_Admin::other_documents( $order->get_id(), $invoice_id ),
			function ( $doc ) use ( $ls_id ) {
				return (int) $doc->id !== (int) $ls_id;
			}
		);
		if ( $others ) {
			echo '<p class="description">' . esc_html__( 'Further documents of this order:', 'infopan-rechnung' ) . '</p><ul>';
			foreach ( $others as $doc ) {
				echo '<li>' . esc_html( Infopan_Rechnung_Admin::type_label( $doc->invoice_type ) . ' ' . $doc->invoice_number . ( 'cancelled' === $doc->status ? ' (' . __( 'cancelled', 'infopan-rechnung' ) . ')' : '' ) ) . ' – <a href="' . esc_url( Infopan_Rechnung_Admin::download_url( $doc->id ) ) . '">PDF</a></li>';
			}
			echo '</ul>';
		}
	}

	/**
	 * Create URL.
	 *
	 * @param int  $order_id Order ID.
	 * @param bool $send     Also send.
	 * @return string
	 */
	public static function create_url( $order_id, $send ) {
		return wp_nonce_url( admin_url( 'admin-post.php?action=infopan_rechnung_create&order_id=' . absint( $order_id ) . '&send=' . ( $send ? '1' : '0' ) ), 'infopan_rechnung_create_' . absint( $order_id ) );
	}

	/**
	 * Send URL.
	 *
	 * @param int $invoice_id Invoice ID.
	 * @return string
	 */
	public static function send_url( $invoice_id ) {
		return wp_nonce_url( admin_url( 'admin-post.php?action=infopan_rechnung_send&id=' . absint( $invoice_id ) ), 'infopan_rechnung_send_' . absint( $invoice_id ) );
	}

	/**
	 * Create URL for a delivery note.
	 *
	 * @param int $order_id Order ID.
	 * @return string
	 */
	public static function create_ls_url( $order_id ) {
		return wp_nonce_url( admin_url( 'admin-post.php?action=infopan_rechnung_create_ls&order_id=' . absint( $order_id ) ), 'infopan_rechnung_create_ls_' . absint( $order_id ) );
	}

	/**
	 * Create a delivery note from the order screen.
	 */
	public static function admin_create_delivery_note() {
		$order_id = isset( $_GET['order_id'] ) ? absint( $_GET['order_id'] ) : 0;
		check_admin_referer( 'infopan_rechnung_create_ls_' . $order_id );
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_die( esc_html__( 'You are not allowed to do this.', 'infopan-rechnung' ), '', array( 'response' => 403 ) );
		}
		$order = wc_get_order( $order_id );
		if ( ! $order ) {
			wp_die( esc_html__( 'The order was not found.', 'infopan-rechnung' ) );
		}
		$id = Infopan_Rechnung_Invoice::create_delivery_note( $order_id );
		if ( is_wp_error( $id ) ) {
			Infopan_Rechnung_Admin::flash( 'error', $id->get_error_message() );
		} else {
			$doc = Infopan_Rechnung_Invoice::get( $id );
			/* translators: %s: delivery note number */
			Infopan_Rechnung_Admin::flash( 'success', sprintf( __( 'Delivery note %s was created.', 'infopan-rechnung' ), $doc->invoice_number ) );
			/* translators: %s: delivery note number */
			wc_get_order( $order_id )->add_order_note( sprintf( __( 'Delivery note %s created.', 'infopan-rechnung' ), $doc->invoice_number ), false, true );
		}
		wp_safe_redirect( wp_get_referer() ? wp_get_referer() : admin_url( 'admin.php?page=wc-orders' ) );
		exit;
	}

	/**
	 * Create an invoice from the order screen or list.
	 */
	public static function admin_create() {
		$order_id = isset( $_GET['order_id'] ) ? absint( $_GET['order_id'] ) : 0;
		check_admin_referer( 'infopan_rechnung_create_' . $order_id );
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_die( esc_html__( 'You are not allowed to do this.', 'infopan-rechnung' ), '', array( 'response' => 403 ) );
		}
		$send  = isset( $_GET['send'] ) && '1' === $_GET['send'];
		$order = wc_get_order( $order_id );
		if ( ! $order ) {
			wp_die( esc_html__( 'The order was not found.', 'infopan-rechnung' ) );
		}
		$id = Infopan_Rechnung_Invoice::create_for_order( $order_id );
		if ( is_wp_error( $id ) ) {
			Infopan_Rechnung_Admin::flash( 'error', $id->get_error_message() );
		} else {
			$order = wc_get_order( $order_id );
			Infopan_Rechnung_Invoice::sync_payment_state( $id, $order );
			$invoice = Infopan_Rechnung_Invoice::get( $id );
			Infopan_Rechnung_Logger::log( 'order', $order_id, 'manual_document_action', 'Invoice created by an administrator.', array( 'document_id' => $id, 'send' => $send ? 'yes' : 'no' ) );
			if ( $send ) {
				$sent = self::send_invoice_mail( $order, $id );
				/* translators: %s: invoice number */
				Infopan_Rechnung_Admin::flash( $sent ? 'success' : 'warning', sprintf( $sent ? __( 'Invoice %s was created and sent to the customer.', 'infopan-rechnung' ) : __( 'Invoice %s was created, but the e-mail could not be sent.', 'infopan-rechnung' ), $invoice->invoice_number ) );
			} else {
				/* translators: %s: invoice number */
				Infopan_Rechnung_Admin::flash( 'success', sprintf( __( 'Invoice %s was created.', 'infopan-rechnung' ), $invoice->invoice_number ) );
			}
			/* translators: %s: invoice number */
			$order->add_order_note( sprintf( __( 'Invoice %s created.', 'infopan-rechnung' ), $invoice->invoice_number ), false, true );
		}
		wp_safe_redirect( wp_get_referer() ? wp_get_referer() : admin_url( 'admin.php?page=wc-orders' ) );
		exit;
	}

	/**
	 * Send (again) by e-mail.
	 */
	public static function admin_send() {
		$id = isset( $_GET['id'] ) ? absint( $_GET['id'] ) : 0;
		check_admin_referer( 'infopan_rechnung_send_' . $id );
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_die( esc_html__( 'You are not allowed to do this.', 'infopan-rechnung' ), '', array( 'response' => 403 ) );
		}
		$invoice = Infopan_Rechnung_Invoice::get( $id );
		$order   = $invoice ? wc_get_order( $invoice->order_id ) : null;
		if ( ! $invoice || ! $order || 'rechnung' !== $invoice->invoice_type ) {
			wp_die( esc_html__( 'The document was not found.', 'infopan-rechnung' ) );
		}
		$sent = self::send_invoice_mail( $order, $id );
		Infopan_Rechnung_Admin::flash( $sent ? 'success' : 'error', $sent ? __( 'The invoice was sent by e-mail.', 'infopan-rechnung' ) : __( 'The e-mail could not be sent.', 'infopan-rechnung' ) );
		wp_safe_redirect( wp_get_referer() ? wp_get_referer() : admin_url( 'admin.php?page=wc-orders' ) );
		exit;
	}

	/**
	 * Add the invoice column after the status column.
	 *
	 * @param array $columns Columns.
	 * @return array
	 */
	public static function order_column( $columns ) {
		$new = array();
		foreach ( (array) $columns as $key => $label ) {
			$new[ $key ] = $label;
			if ( in_array( $key, array( 'order_status', 'status' ), true ) ) {
				$new['infopan_rechnung'] = __( 'Invoice', 'infopan-rechnung' );
			}
		}
		if ( ! isset( $new['infopan_rechnung'] ) ) {
			$new['infopan_rechnung'] = __( 'Invoice', 'infopan-rechnung' );
		}
		return $new;
	}

	/**
	 * Column (classic order storage).
	 *
	 * @param string $column  Column.
	 * @param int    $post_id Post ID.
	 */
	public static function render_legacy_column( $column, $post_id ) {
		if ( 'infopan_rechnung' === $column ) {
			self::column_content( wc_get_order( $post_id ) );
		}
	}

	/**
	 * Column (HPOS).
	 *
	 * @param string   $column Column.
	 * @param WC_Order $order  Order.
	 */
	public static function render_hpos_column( $column, $order ) {
		if ( 'infopan_rechnung' === $column ) {
			self::column_content( $order );
		}
	}

	/**
	 * Column content: number with download, or a create button.
	 *
	 * @param WC_Order|false $order Order.
	 */
	private static function column_content( $order ) {
		if ( ! $order instanceof WC_Order ) {
			echo '–';
			return;
		}
		$invoice_id = Infopan_Rechnung_Invoice::active_invoice_id( $order->get_id() );
		if ( $invoice_id ) {
			$invoice = Infopan_Rechnung_Invoice::get( $invoice_id );
			echo '<a class="infopan-rechnung-badge is-created" href="' . esc_url( Infopan_Rechnung_Admin::download_url( $invoice_id ) ) . '" title="' . esc_attr__( 'Download PDF', 'infopan-rechnung' ) . '">' . esc_html( $invoice->invoice_number ) . '</a>';
			if ( 'sent' === self::email_state( $order ) ) {
				echo ' <span class="dashicons dashicons-email-alt" title="' . esc_attr__( 'Sent to the customer by e-mail.', 'infopan-rechnung' ) . '"></span>';
			}
		} else {
			echo '<a class="infopan-rechnung-badge is-missing" href="' . esc_url( self::create_url( $order->get_id(), true ) ) . '" title="' . esc_attr__( 'Create and send', 'infopan-rechnung' ) . '">+ ' . esc_html__( 'Invoice', 'infopan-rechnung' ) . '</a>';
		}
	}
}
