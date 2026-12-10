<?php
/**
 * Settings (stored in the option shared with Infopan Rechnung Pro).
 *
 * @package Infopan_Rechnung
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Settings.
 */
class Infopan_Rechnung_Settings {

	/** Option name, shared with Pro. Keys this plugin does not know are kept unchanged. */
	const OPTION = 'imf_settings';

	/** Events that can create an invoice automatically, mapped to their setting key. */
	const FLOW_EVENTS = array(
		'payment_complete' => 'flow_payment_complete',
		'processing'       => 'flow_processing',
		'completed'        => 'flow_completed',
	);

	/**
	 * Defaults for the keys this plugin uses.
	 *
	 * @return array
	 */
	public static function defaults() {
		return array(
			'company_name'            => get_bloginfo( 'name' ),
			'company_owner'           => '',
			'company_address'         => '',
			'company_email'           => get_option( 'admin_email' ),
			'company_phone'           => '',
			'company_website'         => home_url(),
			'company_logo'            => '',
			'company_logo_id'         => 0,
			'pdf_show_logo'           => 'yes',
			'pdf_logo_width'          => 160,
			'pdf_logo_align'          => 'left', // Not editable here; stored so that Pro can render these invoices unchanged.
			'pdf_logo_x_offset'       => 0,
			'pdf_logo_y_offset'       => 0,
			'tax_number'              => '',
			'vat_id'                  => '',
			'small_business'          => 'no',
			'note_small_business'     => '',
			'note_reverse_charge'     => '',
			'note_export'             => '',
			'bank_name'               => '',
			'iban'                    => '',
			'bic'                     => '',
			'payment_terms_days'      => 14,
			'invoice_prefix'          => 'RE-',
			'invoice_number_pattern'  => '{prefix}{year}-{number}',
			'invoice_digits'          => 5,
			'invoice_start_number'    => 1,
			'invoice_next_number'     => 1,
			'lieferschein_prefix'     => 'LS-',
			'lieferschein_next_number' => 1,
			'pdf_template'            => 'modern',
			'pdf_accent_color'        => '#2563eb',
			'pdf_secondary_color'     => '#1f2937',
			'pdf_archive_by_month'    => 'yes',
			'footer_note'             => '',
			'flow_payment_complete'   => 'rechnung_send',
			'flow_processing'         => 'rechnung_send',
			'flow_completed'          => 'rechnung_send',
			'send_invoice_email'      => 'yes',
			'email_subject_rechnung'  => '',
			'email_body_rechnung'     => '',
			'email_from_name'         => get_bloginfo( 'name' ),
			'email_from_address'      => get_option( 'admin_email' ),
			'email_reply_to'          => get_option( 'admin_email' ),
			'enable_customer_vat_id'  => 'yes',
		);
	}

	/**
	 * Read all settings or one key.
	 *
	 * @param string|null $key     Key or null for all.
	 * @param mixed       $fallback Fallback for a missing key.
	 * @return mixed
	 */
	public static function get( $key = null, $fallback = null ) {
		$stored   = get_option( self::OPTION, array() );
		$settings = wp_parse_args( is_array( $stored ) ? $stored : array(), self::defaults() );
		if ( null === $key ) {
			return $settings;
		}
		return array_key_exists( $key, $settings ) ? $settings[ $key ] : $fallback;
	}

	/**
	 * Merge values into the stored settings (keys of other plugins stay).
	 *
	 * @param array $values Values.
	 */
	public static function update( array $values ) {
		$stored = get_option( self::OPTION, array() );
		$stored = is_array( $stored ) ? $stored : array();
		update_option( self::OPTION, array_merge( $stored, $values ) );
	}

	/**
	 * Sanitize the settings form.
	 *
	 * @param array $input Raw input (already unslashed).
	 * @return array Values to merge.
	 */
	public static function sanitize( array $input ) {
		$old = self::get();
		$out = array();

		foreach ( array( 'company_name', 'company_owner', 'company_phone', 'tax_number', 'vat_id', 'bank_name', 'iban', 'bic', 'invoice_prefix', 'invoice_number_pattern', 'email_subject_rechnung', 'email_from_name' ) as $key ) {
			$out[ $key ] = isset( $input[ $key ] ) ? sanitize_text_field( $input[ $key ] ) : '';
		}
		foreach ( array( 'company_address', 'note_small_business', 'note_reverse_charge', 'note_export', 'footer_note', 'email_body_rechnung' ) as $key ) {
			$out[ $key ] = isset( $input[ $key ] ) ? sanitize_textarea_field( $input[ $key ] ) : '';
		}
		foreach ( array( 'company_email', 'email_from_address', 'email_reply_to' ) as $key ) {
			$out[ $key ] = isset( $input[ $key ] ) ? sanitize_email( $input[ $key ] ) : '';
		}
		$out['company_website'] = isset( $input['company_website'] ) ? esc_url_raw( $input['company_website'] ) : '';
		$out['company_logo_id'] = isset( $input['company_logo_id'] ) ? absint( $input['company_logo_id'] ) : 0;
		$out['company_logo']    = $out['company_logo_id'] ? (string) wp_get_attachment_url( $out['company_logo_id'] ) : '';

		foreach ( array( 'pdf_show_logo', 'small_business', 'send_invoice_email', 'enable_customer_vat_id' ) as $key ) {
			$out[ $key ] = ! empty( $input[ $key ] ) ? 'yes' : 'no';
		}
		$out['pdf_logo_width']     = isset( $input['pdf_logo_width'] ) ? max( 80, min( 400, absint( $input['pdf_logo_width'] ) ) ) : 160;
		$out['payment_terms_days'] = isset( $input['payment_terms_days'] ) ? min( 365, absint( $input['payment_terms_days'] ) ) : 14;
		$out['invoice_digits']     = isset( $input['invoice_digits'] ) ? max( 3, min( 10, absint( $input['invoice_digits'] ) ) ) : 5;

		if ( '' === $out['invoice_prefix'] && ! isset( $input['invoice_prefix'] ) ) {
			$out['invoice_prefix'] = 'RE-';
		}
		if ( '' === $out['invoice_number_pattern'] || false === strpos( $out['invoice_number_pattern'], '{number}' ) && false === strpos( $out['invoice_number_pattern'], '{raw_number}' ) ) {
			$out['invoice_number_pattern'] = '{prefix}{year}-{number}';
		}

		// The next number can only move forward: numbers that were already used are never handed out again.
		$old_next                     = max( 1, absint( $old['invoice_next_number'] ) );
		$start                        = isset( $input['invoice_start_number'] ) ? max( 1, absint( $input['invoice_start_number'] ) ) : $old_next;
		$out['invoice_start_number']  = $start;
		$out['invoice_next_number']   = max( $old_next, $start );

		// Delivery notes: own prefix and counter (same keys as Pro); the counter also only moves forward.
		$ls_prefix                       = isset( $input['lieferschein_prefix'] ) ? sanitize_text_field( $input['lieferschein_prefix'] ) : (string) $old['lieferschein_prefix'];
		$out['lieferschein_prefix']      = '' !== $ls_prefix ? $ls_prefix : 'LS-';
		$ls_old                          = max( 1, absint( $old['lieferschein_next_number'] ) );
		$ls_start                        = isset( $input['lieferschein_start_number'] ) ? max( 1, absint( $input['lieferschein_start_number'] ) ) : $ls_old;
		$out['lieferschein_next_number'] = max( $ls_old, $ls_start );

		$accent                     = isset( $input['pdf_accent_color'] ) ? sanitize_hex_color( $input['pdf_accent_color'] ) : '';
		$out['pdf_accent_color']    = $accent ? $accent : '#2563eb';
		$secondary                  = isset( $input['pdf_secondary_color'] ) ? sanitize_hex_color( $input['pdf_secondary_color'] ) : '';
		$out['pdf_secondary_color'] = $secondary ? $secondary : '#1f2937';


		foreach ( self::FLOW_EVENTS as $key ) {
			$value       = isset( $input[ $key ] ) ? sanitize_key( $input[ $key ] ) : 'none';
			$out[ $key ] = in_array( $value, array( 'none', 'rechnung_create', 'rechnung_send' ), true ) ? $value : 'none';
		}

		Infopan_Rechnung_Logger::log( 'settings', 0, 'settings_updated', 'Invoice settings updated.', array( 'changed_keys' => array_keys( $out ) ) );
		return $out;
	}
}
