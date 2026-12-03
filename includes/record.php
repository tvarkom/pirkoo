<?php
/**
 * One record read live (PIRKOO-175): app.pirkoo.com no longer keeps shoppers' phone numbers,
 * street addresses, order notes and meta, and reads them from the store when its order or customer
 * page is opened. POST /pirkoo/v1/record {"kind": "order"|"customer", "id"} answers the record as
 * /sync sends it, or 404.
 *
 * @package Pirkoo
 */

defined( 'ABSPATH' ) || exit;

/**
 * POST /pirkoo/v1/record: an order or a customer, as /sync sends it.
 *
 * @param WP_REST_Request $request The request.
 * @return array<string, mixed>|WP_Error
 */
function pirkoo_rest_record( WP_REST_Request $request ) {
	$params = $request->get_json_params();
	$params = is_array( $params ) ? $params : array();
	$kind   = isset( $params['kind'] ) && is_string( $params['kind'] ) ? $params['kind'] : '';
	$id     = isset( $params['id'] ) && is_int( $params['id'] ) ? $params['id'] : 0;
	$record = null;
	if ( $id > 0 && 'order' === $kind ) {
		$order = wc_get_order( $id );
		if ( $order instanceof WC_Order && 'shop_order' === $order->get_type() && 'checkout-draft' !== $order->get_status() ) {
			$record = pirkoo_sync_order( $order );
		}
	} elseif ( $id > 0 && 'customer' === $kind ) {
		$user = get_userdata( $id );
		if ( $user instanceof WP_User && in_array( 'customer', (array) $user->roles, true ) ) {
			$record = pirkoo_sync_customer( new WC_Customer( $id ) );
		}
	} else {
		return new WP_Error( 'pirkoo_invalid_record', 'Send kind order or customer and an id.', array( 'status' => 400 ) );
	}
	if ( null === $record ) {
		return new WP_Error( 'pirkoo_unknown_record', 'No such record.', array( 'status' => 404 ) );
	}
	return array(
		'kind'   => $kind,
		'schema' => PIRKOO_SYNC_SCHEMA,
		'record' => $record,
	);
}
