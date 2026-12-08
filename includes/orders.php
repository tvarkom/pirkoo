<?php
/**
 * Order and stock changes from app.pirkoo.com (PIRKOO-161, spec in PIRKOO-163, owner approval of
 * 2 Dec 2026): the signed routes /order (status, note, delete a private note, items, address),
 * /orders (PIRKOO-238: a manual order, coupons, totals, payment, fulfillment, refunds, delete) and
 * /stock. Every change goes through WooCommerce's own objects, so its emails, hooks, stock rules and
 * HPOS behave as in wp-admin. A request carries the record's modified time as the app last saw it;
 * if the store's copy changed since, nothing changes and the answer is 409 with the current record.
 * Answers hold the changed record in the shape /sync sends (includes/sync.php), so the app's copy
 * stays the same as the store's. No data leaves the store that /sync doesn't already send.
 *
 * The /orders actions were decided in PIRKOO-237 (8 Dec 2026): the app's Owners and Admins may do
 * all of them; Members only coupons, totals, payment and fulfillment; Customers only the /order
 * actions. The app enforces the roles; this route reads only the fields it needs (a whitelist),
 * adds a private note naming the app user, and never takes or stores card details. Refunds are
 * recorded in WooCommerce (refund_payment false): no money moves through the app, so a refusal
 * leaves no partial refund.
 *
 * @package Pirkoo
 */

defined( 'ABSPATH' ) || exit;

/** Order statuses whose items may change (as wp-admin allows). */
const PIRKOO_EDITABLE_ORDER_STATUSES = array( 'pending', 'on-hold', 'processing' );

/** The most item changes one request makes, and the largest quantity. */
const PIRKOO_ORDER_MAX_ITEM_CHANGES = 100;
const PIRKOO_ORDER_MAX_QUANTITY     = 100000;

/** The longest order note, and the longest name of the person who made a change. */
const PIRKOO_ORDER_MAX_NOTE = 5000;
const PIRKOO_ORDER_MAX_BY   = 100;

/**
 * POST /pirkoo/v1/order {"action", "order_id", "modified", "by", …}.
 *
 * - status {"status"}: any status the store has, without "wc-"; WooCommerce sends its usual emails.
 * - note {"note", "customer"}: a private note, or a note to the shopper (emailed by WooCommerce).
 * - note_delete {"note_id"}: deletes a private note (a note to the shopper can't be taken back).
 * - items {"set": [{"id", "quantity"}], "add": [{"product_id", "quantity"}]}: quantity 0 removes a
 *   line; product_id may be a variation. Only for pending, on-hold and processing orders. Totals
 *   and taxes are recalculated, and stock is adjusted as wp-admin does.
 * - address {"billing": {…}, "shipping": {…}}: the fields /sync sends; billing may carry "email".
 *
 * @param WP_REST_Request $request The request.
 * @return array<string, mixed>|WP_Error
 */
function pirkoo_rest_order( WP_REST_Request $request ) {
	$params = $request->get_json_params();
	$params = is_array( $params ) ? $params : array();
	$action = isset( $params['action'] ) && is_string( $params['action'] ) ? $params['action'] : '';
	if ( ! in_array( $action, array( 'status', 'note', 'note_delete', 'items', 'address' ), true ) ) {
		return new WP_Error( 'pirkoo_invalid_order', 'Unknown action.', array( 'status' => 400 ) );
	}
	$order = isset( $params['order_id'] ) && is_int( $params['order_id'] ) ? wc_get_order( $params['order_id'] ) : false;
	if ( ! $order instanceof WC_Order || 'shop_order' !== $order->get_type() ) {
		return new WP_Error( 'pirkoo_unknown_order', 'No such order.', array( 'status' => 404 ) );
	}
	$conflict = pirkoo_order_conflict( $order, $params );
	if ( $conflict ) {
		return $conflict;
	}
	$by = pirkoo_order_by( $params );
	switch ( $action ) {
		case 'status':
			$result = pirkoo_order_set_status( $order, $params, $by );
			break;
		case 'note':
			$result = pirkoo_order_add_note( $order, $params, $by );
			break;
		case 'note_delete':
			$result = pirkoo_order_delete_note( $order, $params );
			break;
		case 'items':
			$result = pirkoo_order_set_items( $order, $params, $by );
			break;
		default:
			$result = pirkoo_order_set_address( $order, $params, $by );
	}
	if ( is_wp_error( $result ) ) {
		return $result;
	}
	$order = wc_get_order( $order->get_id() );
	if ( ! $order instanceof WC_Order ) {
		return new WP_Error( 'pirkoo_unknown_order', 'No such order.', array( 'status' => 404 ) );
	}
	return array_merge( $result, array( 'order' => pirkoo_sync_order( $order ) ) );
}

/**
 * The 409 answer when the order changed since the app's copy ("modified", Unix seconds), or null.
 *
 * @param WC_Order             $order  The order.
 * @param array<string, mixed> $params The request.
 * @return WP_Error|null
 */
function pirkoo_order_conflict( WC_Order $order, array $params ) {
	$seen = isset( $params['modified'] ) && is_int( $params['modified'] ) ? $params['modified'] : -1;
	if ( pirkoo_sync_time( $order->get_date_modified() ) === $seen ) {
		return null;
	}
	return new WP_Error(
		'pirkoo_changed',
		'The order changed in the store since it was loaded.',
		array(
			'status' => 409,
			'order'  => pirkoo_sync_order( $order ),
		)
	);
}

/**
 * The name of the person who asked for the change, for the order's notes ("" when not sent).
 *
 * @param array<string, mixed> $params The request.
 * @return string
 */
function pirkoo_order_by( array $params ) {
	$by = isset( $params['by'] ) && is_string( $params['by'] ) ? sanitize_text_field( $params['by'] ) : '';
	return function_exists( 'mb_substr' ) ? mb_substr( $by, 0, PIRKOO_ORDER_MAX_BY ) : substr( $by, 0, PIRKOO_ORDER_MAX_BY );
}

/**
 * The private note that records a change made from Pirkoo, naming who made it.
 *
 * @param string $what What changed, e.g. "Status changed".
 * @param string $by   Who asked for it.
 * @return string
 */
function pirkoo_order_change_note( $what, $by ) {
	return '' === $by ? $what . ' in Pirkoo.' : $what . ' in Pirkoo by ' . $by . '.';
}

/**
 * Changes the order's status.
 *
 * @param WC_Order             $order  The order.
 * @param array<string, mixed> $params The request.
 * @param string               $by     Who asked for it.
 * @return array<string, mixed>|WP_Error
 */
function pirkoo_order_set_status( WC_Order $order, array $params, $by ) {
	$status = isset( $params['status'] ) && is_string( $params['status'] ) ? $params['status'] : '';
	if ( ! array_key_exists( 'wc-' . $status, wc_get_order_statuses() ) ) {
		return new WP_Error( 'pirkoo_invalid_status', 'The store has no such order status.', array( 'status' => 400 ) );
	}
	if ( $order->get_status() !== $status ) {
		$order->update_status( $status, pirkoo_order_change_note( 'Status changed', $by ) );
	}
	return array();
}

/**
 * Adds a note to the order: private, or to the shopper.
 *
 * @param WC_Order             $order  The order.
 * @param array<string, mixed> $params The request.
 * @param string               $by     Who asked for it.
 * @return array<string, mixed>|WP_Error
 */
function pirkoo_order_add_note( WC_Order $order, array $params, $by ) {
	$note = isset( $params['note'] ) && is_string( $params['note'] ) ? trim( sanitize_textarea_field( $params['note'] ) ) : '';
	if ( '' === $note || strlen( $note ) > PIRKOO_ORDER_MAX_NOTE ) {
		return new WP_Error( 'pirkoo_invalid_note', 'A note has 1 to 5000 characters.', array( 'status' => 400 ) );
	}
	$customer = ! empty( $params['customer'] );
	if ( '' !== $by && ! $customer ) {
		$note .= "\n\n" . '(' . $by . ', in Pirkoo)';
	}
	$id = $order->add_order_note( $note, $customer ? 1 : 0, false );
	if ( ! $id ) {
		return new WP_Error( 'pirkoo_note_failed', 'The note could not be added.', array( 'status' => 500 ) );
	}
	return array( 'note_id' => (int) $id );
}

/**
 * Deletes one of the order's private notes.
 *
 * @param WC_Order             $order  The order.
 * @param array<string, mixed> $params The request.
 * @return array<string, mixed>|WP_Error
 */
function pirkoo_order_delete_note( WC_Order $order, array $params ) {
	$id   = isset( $params['note_id'] ) && is_int( $params['note_id'] ) ? $params['note_id'] : 0;
	$note = $id ? get_comment( $id ) : null;
	if ( ! $note instanceof WP_Comment || 'order_note' !== $note->comment_type || (int) $note->comment_post_ID !== $order->get_id() ) {
		return new WP_Error( 'pirkoo_unknown_note', 'No such note on this order.', array( 'status' => 404 ) );
	}
	if ( get_comment_meta( $id, 'is_customer_note', true ) ) {
		return new WP_Error( 'pirkoo_customer_note', 'A note to the shopper was already emailed and can’t be deleted.', array( 'status' => 400 ) );
	}
	wc_delete_order_note( $id );
	return array( 'deleted_note' => $id );
}

/**
 * Changes the order's items: quantities, removed lines and added products. The whole request is
 * checked before anything changes.
 *
 * @param WC_Order             $order  The order.
 * @param array<string, mixed> $params The request.
 * @param string               $by     Who asked for it.
 * @return array<string, mixed>|WP_Error
 */
function pirkoo_order_set_items( WC_Order $order, array $params, $by ) {
	if ( ! in_array( $order->get_status(), PIRKOO_EDITABLE_ORDER_STATUSES, true ) ) {
		return new WP_Error( 'pirkoo_not_editable', 'Only pending, on-hold and processing orders can have their items changed.', array( 'status' => 400 ) );
	}
	$set = isset( $params['set'] ) && is_array( $params['set'] ) ? $params['set'] : array();
	$add = isset( $params['add'] ) && is_array( $params['add'] ) ? $params['add'] : array();
	if ( ( ! $set && ! $add ) || count( $set ) + count( $add ) > PIRKOO_ORDER_MAX_ITEM_CHANGES ) {
		return new WP_Error( 'pirkoo_invalid_items', 'Send between 1 and 100 item changes.', array( 'status' => 400 ) );
	}
	$lines = $order->get_items( 'line_item' );
	$plan  = array();
	foreach ( $set as $change ) {
		$id       = is_array( $change ) && isset( $change['id'] ) && is_int( $change['id'] ) ? $change['id'] : 0;
		$quantity = is_array( $change ) && isset( $change['quantity'] ) && is_int( $change['quantity'] ) ? $change['quantity'] : -1;
		if ( ! isset( $lines[ $id ] ) || ! $lines[ $id ] instanceof WC_Order_Item_Product ) {
			return new WP_Error( 'pirkoo_unknown_line', 'No such line on this order.', array( 'status' => 400 ) );
		}
		if ( $quantity < 0 || $quantity > PIRKOO_ORDER_MAX_QUANTITY ) {
			return new WP_Error( 'pirkoo_invalid_quantity', 'A quantity is a whole number from 0 to 100000.', array( 'status' => 400 ) );
		}
		$plan[] = array( $lines[ $id ], $quantity );
	}
	$products = array();
	foreach ( $add as $new ) {
		$product  = is_array( $new ) && isset( $new['product_id'] ) && is_int( $new['product_id'] ) ? wc_get_product( $new['product_id'] ) : null;
		$quantity = is_array( $new ) && isset( $new['quantity'] ) && is_int( $new['quantity'] ) ? $new['quantity'] : 0;
		if ( ! $product instanceof WC_Product || $product->is_type( 'variable' ) || $product->is_type( 'grouped' ) || 'trash' === $product->get_status() ) {
			return new WP_Error( 'pirkoo_invalid_product', 'Add a simple product or a variation.', array( 'status' => 400 ) );
		}
		if ( $quantity < 1 || $quantity > PIRKOO_ORDER_MAX_QUANTITY ) {
			return new WP_Error( 'pirkoo_invalid_quantity', 'A quantity is a whole number from 1 to 100000.', array( 'status' => 400 ) );
		}
		$products[] = array( $product, $quantity );
	}

	foreach ( $plan as $step ) {
		list( $item, $quantity ) = $step;
		if ( 0 === $quantity ) {
			pirkoo_order_adjust_stock( $item, 0 );
			$order->remove_item( $item->get_id() );
			continue;
		}
		if ( (int) $item->get_quantity() === $quantity ) {
			continue;
		}
		// Keep the line's unit prices; WooCommerce recalculates its taxes with the order's totals.
		$unit_subtotal = (float) $item->get_subtotal() / max( 1, (int) $item->get_quantity() );
		$unit_total    = (float) $item->get_total() / max( 1, (int) $item->get_quantity() );
		$item->set_quantity( $quantity );
		$item->set_subtotal( (string) wc_format_decimal( $unit_subtotal * $quantity ) );
		$item->set_total( (string) wc_format_decimal( $unit_total * $quantity ) );
		$item->save();
		pirkoo_order_adjust_stock( $item, $quantity );
	}
	foreach ( $products as $step ) {
		list( $product, $quantity ) = $step;

		$id   = $order->add_product( $product, $quantity );
		$item = $id ? $order->get_item( $id ) : null;
		if ( $item instanceof WC_Order_Item_Product ) {
			pirkoo_order_adjust_stock( $item, $quantity );
		}
	}
	$order->calculate_totals( true );
	$order->add_order_note( pirkoo_order_change_note( 'Items changed', $by ), 0, false );
	$order->save();
	return array();
}

/**
 * Adjusts a line's stock as wp-admin does when an order's items change: only for orders whose stock
 * was already reduced (WooCommerce checks that itself).
 *
 * @param WC_Order_Item_Product $item     The line.
 * @param int                   $quantity Its new quantity (0: removed).
 * @return void
 */
function pirkoo_order_adjust_stock( WC_Order_Item_Product $item, $quantity ) {
	if ( function_exists( 'wc_maybe_adjust_line_item_product_stock' ) ) {
		wc_maybe_adjust_line_item_product_stock( $item, $quantity );
	}
}

/** The address fields an order's billing and shipping address carry (as /sync sends them). */
const PIRKOO_ORDER_ADDRESS_FIELDS = array( 'first_name', 'last_name', 'company', 'phone', 'address_1', 'address_2', 'city', 'state', 'postcode', 'country' );

/**
 * Changes the order's billing and/or shipping address. Fields not sent stay as they are.
 *
 * @param WC_Order             $order  The order.
 * @param array<string, mixed> $params The request.
 * @param string               $by     Who asked for it.
 * @return array<string, mixed>|WP_Error
 */
function pirkoo_order_set_address( WC_Order $order, array $params, $by ) {
	$changes = array();
	foreach ( array( 'billing', 'shipping' ) as $type ) {
		if ( ! isset( $params[ $type ] ) ) {
			continue;
		}
		if ( ! is_array( $params[ $type ] ) ) {
			return new WP_Error( 'pirkoo_invalid_address', 'An address is an object of fields.', array( 'status' => 400 ) );
		}
		$fields = PIRKOO_ORDER_ADDRESS_FIELDS;
		if ( 'billing' === $type ) {
			$fields[] = 'email';
		}
		foreach ( $params[ $type ] as $field => $value ) {
			if ( ! in_array( $field, $fields, true ) || ! is_string( $value ) || strlen( $value ) > 200 ) {
				return new WP_Error( 'pirkoo_invalid_address', 'Unknown address field or value too long.', array( 'status' => 400 ) );
			}
			$value = sanitize_text_field( $value );
			if ( 'email' === $field && '' !== $value && ! is_email( $value ) ) {
				return new WP_Error( 'pirkoo_invalid_email', 'Not an email address.', array( 'status' => 400 ) );
			}
			if ( 'country' === $field && '' !== $value && ! array_key_exists( $value, WC()->countries->get_countries() ) ) {
				return new WP_Error( 'pirkoo_invalid_country', 'Unknown country code.', array( 'status' => 400 ) );
			}
			$changes[] = array( 'set_' . $type . '_' . $field, $value );
		}
	}
	if ( ! $changes ) {
		return new WP_Error( 'pirkoo_invalid_address', 'Send a billing or shipping address.', array( 'status' => 400 ) );
	}
	foreach ( $changes as $change ) {
		call_user_func( array( $order, $change[0] ), $change[1] );
	}
	$order->add_order_note( pirkoo_order_change_note( 'Address changed', $by ), 0, false );
	$order->save();
	return array();
}

/**
 * POST /pirkoo/v1/stock {"product_id", "modified", "quantity" | "adjust" | "stock_status",
 * "expect"}: sets a product's or variation's stock quantity, adds to it or takes from it (products
 * that manage stock), or sets its stock status (products that don't). "expect" (optional) is the
 * quantity the app expects the product to have now: if it differs, nothing changes (409), so Undo
 * never overwrites a sale made since.
 *
 * @param WP_REST_Request $request The request.
 * @return array<string, mixed>|WP_Error
 */
function pirkoo_rest_stock( WP_REST_Request $request ) {
	$params  = $request->get_json_params();
	$params  = is_array( $params ) ? $params : array();
	$product = isset( $params['product_id'] ) && is_int( $params['product_id'] ) ? wc_get_product( $params['product_id'] ) : null;
	if ( ! $product instanceof WC_Product || ! ( $product->is_type( 'simple' ) || $product->is_type( 'variation' ) ) ) {
		return new WP_Error( 'pirkoo_unknown_product', 'No such simple product or variation.', array( 'status' => 404 ) );
	}
	$seen    = isset( $params['modified'] ) && is_int( $params['modified'] ) ? $params['modified'] : -1;
	$changed = pirkoo_sync_time( $product->get_date_modified() ) !== $seen;
	if ( ! $changed && isset( $params['expect'] ) ) {
		$changed = ! is_int( $params['expect'] ) || ! $product->get_manage_stock() || (int) $product->get_stock_quantity() !== $params['expect'];
	}
	if ( $changed ) {
		return new WP_Error(
			'pirkoo_changed',
			'The product changed in the store since it was loaded.',
			array(
				'status'  => 409,
				'product' => pirkoo_sync_product( $product ),
			)
		);
	}
	if ( $product->get_manage_stock() ) {
		if ( isset( $params['quantity'] ) && is_int( $params['quantity'] ) && abs( $params['quantity'] ) <= PIRKOO_ORDER_MAX_QUANTITY ) {
			wc_update_product_stock( $product, $params['quantity'], 'set' );
		} elseif ( isset( $params['adjust'] ) && is_int( $params['adjust'] ) && 0 !== $params['adjust'] && abs( $params['adjust'] ) <= PIRKOO_ORDER_MAX_QUANTITY ) {
			wc_update_product_stock( $product, abs( $params['adjust'] ), $params['adjust'] > 0 ? 'increase' : 'decrease' );
		} else {
			return new WP_Error( 'pirkoo_invalid_stock', 'Send a quantity or an adjustment.', array( 'status' => 400 ) );
		}
	} else {
		$status = isset( $params['stock_status'] ) && is_string( $params['stock_status'] ) ? $params['stock_status'] : '';
		if ( ! array_key_exists( $status, wc_get_product_stock_status_options() ) ) {
			return new WP_Error( 'pirkoo_invalid_stock', 'This product doesn’t track its quantity: send a stock status.', array( 'status' => 400 ) );
		}
		$product->set_stock_status( $status );
		$product->save();
	}
	$product = wc_get_product( $product->get_id() );
	if ( ! $product instanceof WC_Product ) {
		return new WP_Error( 'pirkoo_unknown_product', 'No such product.', array( 'status' => 404 ) );
	}
	return array( 'product' => pirkoo_sync_product( $product ) );
}

/** The most items, coupons and characters the /orders route takes. */
const PIRKOO_ORDER_MAX_ITEMS          = 50;
const PIRKOO_ORDER_MAX_COUPONS        = 10;
const PIRKOO_ORDER_MAX_REASON         = 200;
const PIRKOO_ORDER_MAX_SHIPPING_TITLE = 100;

/**
 * A decimal amount as WooCommerce stores it ("12.50"), or null when it isn't one: up to 10 integer
 * digits and 4 decimals, never negative.
 *
 * @param mixed $value The amount from the request.
 * @return string|null
 */
function pirkoo_order_decimal( $value ) {
	if ( is_int( $value ) || is_float( $value ) ) {
		$value = (string) $value;
	}
	if ( ! is_string( $value ) ) {
		return null;
	}
	$value = trim( $value );
	if ( ! preg_match( '/^\d{1,10}(\.\d{1,4})?$/', $value ) ) {
		return null;
	}
	return wc_format_decimal( $value, wc_get_price_decimals() );
}

/**
 * An address from the request, checked against the fields /sync sends; WP_Error on anything else.
 * Billing may carry an email address.
 *
 * @param mixed  $data The address object.
 * @param string $type billing or shipping.
 * @return array<string, string>|WP_Error
 */
function pirkoo_order_address( $data, $type ) {
	if ( ! is_array( $data ) ) {
		return new WP_Error( 'pirkoo_invalid_address', 'An address is an object of fields.', array( 'status' => 400 ) );
	}
	$fields = PIRKOO_ORDER_ADDRESS_FIELDS;
	if ( 'billing' === $type ) {
		$fields[] = 'email';
	}
	$out = array();
	foreach ( $data as $field => $value ) {
		if ( ! in_array( $field, $fields, true ) || ! is_string( $value ) || strlen( $value ) > 200 ) {
			return new WP_Error( 'pirkoo_invalid_address', 'Unknown address field or value too long.', array( 'status' => 400 ) );
		}
		$value = sanitize_text_field( $value );
		if ( 'email' === $field && '' !== $value && ! is_email( $value ) ) {
			return new WP_Error( 'pirkoo_invalid_email', 'Not an email address.', array( 'status' => 400 ) );
		}
		if ( 'country' === $field && '' !== $value && ! array_key_exists( strtoupper( $value ), WC()->countries->get_countries() ) ) {
			return new WP_Error( 'pirkoo_invalid_country', 'Unknown country code.', array( 'status' => 400 ) );
		}
		$out[ $field ] = 'country' === $field ? strtoupper( $value ) : $value;
	}
	return $out;
}

/**
 * POST /pirkoo/v1/orders {"action", "by", …} (PIRKOO-238): the order management actions the client
 * panel needs beyond /order.
 *
 * - create {"customer", "items", "shipping", "shipping_title", "coupons", "status", "note"}: a
 *   manual order, only for the app's Owners and Admins (the app checks).
 * - coupon_add / coupon_remove {"code"}: apply or remove one of the store's coupons; totals and
 *   taxes are recalculated.
 * - totals {"shipping", "shipping_title"}: the shipping line and, with it, the order's totals.
 * - payment {"paid"}: mark the order paid (WooCommerce's payment_complete) or unpaid.
 * - fulfillment {"completed"}: mark it completed (status and date) or not.
 * - refund {"amount", "reason", "full"}: record a full or partial refund in WooCommerce. No gateway
 *   is called and no card details are read or stored, so a refusal leaves no partial refund.
 * - delete {"mode": "trash"|"delete"}: move the order to the trash or delete it.
 *
 * Every action on an existing order carries its "modified" time; a newer store copy gets 409 with
 * the current order, as /order does.
 *
 * @param WP_REST_Request $request The request.
 * @return array<string, mixed>|WP_Error
 */
function pirkoo_rest_orders( WP_REST_Request $request ) {
	$params = $request->get_json_params();
	$params = is_array( $params ) ? $params : array();
	$action = isset( $params['action'] ) && is_string( $params['action'] ) ? $params['action'] : '';
	if ( ! in_array( $action, array( 'create', 'coupon_add', 'coupon_remove', 'totals', 'payment', 'fulfillment', 'refund', 'delete' ), true ) ) {
		return new WP_Error( 'pirkoo_invalid_order', 'Unknown action.', array( 'status' => 400 ) );
	}
	$by = pirkoo_order_by( $params );
	if ( 'create' === $action ) {
		try {
			return pirkoo_order_create( $params, $by );
		} catch ( Exception $e ) {
			return new WP_Error( 'pirkoo_order_create_failed', 'The order could not be created.', array( 'status' => 400 ) );
		}
	}
	$order = isset( $params['order_id'] ) && is_int( $params['order_id'] ) ? wc_get_order( $params['order_id'] ) : false;
	if ( ! $order instanceof WC_Order || 'shop_order' !== $order->get_type() ) {
		return new WP_Error( 'pirkoo_unknown_order', 'No such order.', array( 'status' => 404 ) );
	}
	$conflict = pirkoo_order_conflict( $order, $params );
	if ( $conflict ) {
		return $conflict;
	}
	try {
		switch ( $action ) {
			case 'coupon_add':
				$result = pirkoo_order_coupon_add( $order, $params, $by );
				break;
			case 'coupon_remove':
				$result = pirkoo_order_coupon_remove( $order, $params, $by );
				break;
			case 'totals':
				$result = pirkoo_order_set_totals( $order, $params, $by );
				break;
			case 'payment':
				$result = pirkoo_order_set_payment( $order, $params, $by );
				break;
			case 'fulfillment':
				$result = pirkoo_order_set_fulfillment( $order, $params, $by );
				break;
			case 'refund':
				$result = pirkoo_order_refund( $order, $params, $by );
				break;
			default:
				$result = pirkoo_order_delete( $order, $params, $by );
		}
	} catch ( Exception $e ) {
		return new WP_Error( 'pirkoo_order_failed', 'The order could not be changed.', array( 'status' => 400 ) );
	}
	if ( is_wp_error( $result ) ) {
		return $result;
	}
	if ( isset( $result['deleted'] ) ) {
		return $result;
	}
	$order = wc_get_order( $order->get_id() );
	if ( ! $order instanceof WC_Order ) {
		return new WP_Error( 'pirkoo_unknown_order', 'No such order.', array( 'status' => 404 ) );
	}
	return array_merge( $result, array( 'order' => pirkoo_sync_order( $order ) ) );
}

/**
 * Creates a manual order: the customer, products, shipping line, coupons and status are all
 * checked before anything is saved; any later failure deletes the new order, so nothing partial
 * stays.
 *
 * @param array<string, mixed> $params The request.
 * @param string               $by     Who asked for it.
 * @return array<string, mixed>|WP_Error
 */
function pirkoo_order_create( array $params, $by ) {
	$customer = isset( $params['customer'] ) ? pirkoo_order_address( $params['customer'], 'billing' ) : new WP_Error( 'pirkoo_invalid_address', 'Send the customer.', array( 'status' => 400 ) );
	if ( is_wp_error( $customer ) ) {
		return $customer;
	}
	if ( empty( $customer['email'] ) ) {
		return new WP_Error( 'pirkoo_invalid_email', 'Send the customer’s email address.', array( 'status' => 400 ) );
	}
	$shipping_address = $customer;
	unset( $shipping_address['email'] );

	$items = isset( $params['items'] ) && is_array( $params['items'] ) ? $params['items'] : array();
	if ( ! $items || count( $items ) > PIRKOO_ORDER_MAX_ITEMS ) {
		return new WP_Error( 'pirkoo_invalid_items', 'Send between 1 and 50 products.', array( 'status' => 400 ) );
	}
	$products = array();
	foreach ( $items as $item ) {
		$product  = is_array( $item ) && isset( $item['product_id'] ) && is_int( $item['product_id'] ) ? wc_get_product( $item['product_id'] ) : null;
		$quantity = is_array( $item ) && isset( $item['quantity'] ) && is_int( $item['quantity'] ) ? $item['quantity'] : 0;
		if ( ! $product instanceof WC_Product || $product->is_type( 'variable' ) || $product->is_type( 'grouped' ) || 'trash' === $product->get_status() ) {
			return new WP_Error( 'pirkoo_invalid_product', 'Add a simple product or a variation.', array( 'status' => 400 ) );
		}
		if ( $quantity < 1 || $quantity > PIRKOO_ORDER_MAX_QUANTITY ) {
			return new WP_Error( 'pirkoo_invalid_quantity', 'A quantity is a whole number from 1 to 100000.', array( 'status' => 400 ) );
		}
		$products[] = array( $product, $quantity );
	}

	$shipping = isset( $params['shipping'] ) ? pirkoo_order_decimal( $params['shipping'] ) : '0';
	if ( null === $shipping ) {
		return new WP_Error( 'pirkoo_invalid_shipping', 'Send a shipping amount.', array( 'status' => 400 ) );
	}
	$shipping_title = isset( $params['shipping_title'] ) && is_string( $params['shipping_title'] ) ? sanitize_text_field( $params['shipping_title'] ) : 'Shipping';
	if ( '' === $shipping_title || strlen( $shipping_title ) > PIRKOO_ORDER_MAX_SHIPPING_TITLE ) {
		return new WP_Error( 'pirkoo_invalid_shipping', 'Send a shipping method title.', array( 'status' => 400 ) );
	}

	$coupons = isset( $params['coupons'] ) && is_array( $params['coupons'] ) ? $params['coupons'] : array();
	if ( count( $coupons ) > PIRKOO_ORDER_MAX_COUPONS ) {
		return new WP_Error( 'pirkoo_invalid_coupon', 'At most 10 coupons.', array( 'status' => 400 ) );
	}
	$coupon_codes = array();
	foreach ( $coupons as $code ) {
		if ( ! is_string( $code ) || '' === trim( $code ) || strlen( $code ) > 100 ) {
			return new WP_Error( 'pirkoo_invalid_coupon', 'Send coupon codes.', array( 'status' => 400 ) );
		}
		$code = trim( $code );
		if ( ! wc_get_coupon_id_by_code( $code ) ) {
			return new WP_Error( 'pirkoo_unknown_coupon', 'No such coupon.', array( 'status' => 404 ) );
		}
		if ( ! in_array( strtolower( $code ), array_map( 'strtolower', $coupon_codes ), true ) ) {
			$coupon_codes[] = $code;
		}
	}

	$status = isset( $params['status'] ) && is_string( $params['status'] ) ? $params['status'] : 'pending';
	if ( ! in_array( $status, array( 'pending', 'on-hold', 'processing' ), true ) ) {
		return new WP_Error( 'pirkoo_invalid_status', 'A manual order starts as pending, on-hold or processing.', array( 'status' => 400 ) );
	}
	$note = isset( $params['note'] ) && is_string( $params['note'] ) ? trim( sanitize_textarea_field( $params['note'] ) ) : '';
	if ( strlen( $note ) > PIRKOO_ORDER_MAX_NOTE ) {
		return new WP_Error( 'pirkoo_invalid_note', 'A note has at most 5000 characters.', array( 'status' => 400 ) );
	}

	$order = null;
	try {
		$order = wc_create_order(
			array(
				'status'      => $status,
				'created_via' => 'pirkoo',
			)
		);
		if ( is_wp_error( $order ) || ! $order instanceof WC_Order ) {
			return new WP_Error( 'pirkoo_order_create_failed', 'The order could not be created.', array( 'status' => 500 ) );
		}
		$user = get_user_by( 'email', $customer['email'] );
		if ( $user instanceof WP_User ) {
			$order->set_customer_id( $user->ID );
		}
		$order->set_address( $customer, 'billing' );
		$order->set_address( $shipping_address, 'shipping' );
		foreach ( $products as $product ) {
			$order->add_product( $product[0], $product[1] );
		}
		if ( (float) $shipping > 0 ) {
			$line = new WC_Order_Item_Shipping();
			$line->set_method_title( $shipping_title );
			$line->set_method_id( 'pirkoo_manual' );
			$line->set_total( $shipping );
			$order->add_item( $line );
		}
		foreach ( $coupon_codes as $code ) {
			$order->apply_coupon( $code );
		}
		$order->calculate_totals( true );
		$order->add_order_note( pirkoo_order_change_note( 'Order created', $by ), 0, false );
		if ( '' !== $note ) {
			$order->add_order_note( $note, 0, false );
		}
		$order->save();
		$order = wc_get_order( $order->get_id() );
		if ( ! $order instanceof WC_Order ) {
			return new WP_Error( 'pirkoo_order_create_failed', 'The order could not be created.', array( 'status' => 500 ) );
		}
		return array( 'order' => pirkoo_sync_order( $order ) );
	} catch ( Exception $e ) {
		if ( $order instanceof WC_Order ) {
			$order->delete( true );
		}
		return new WP_Error( 'pirkoo_order_create_failed', 'The order could not be created.', array( 'status' => 400 ) );
	}
}

/**
 * Adds one of the store's coupons to the order.
 *
 * @param WC_Order             $order  The order.
 * @param array<string, mixed> $params The request.
 * @param string               $by     Who asked for it.
 * @return array<string, mixed>|WP_Error
 */
function pirkoo_order_coupon_add( WC_Order $order, array $params, $by ) {
	$code = isset( $params['code'] ) && is_string( $params['code'] ) ? trim( $params['code'] ) : '';
	if ( '' === $code || strlen( $code ) > 100 ) {
		return new WP_Error( 'pirkoo_invalid_coupon', 'Send a coupon code.', array( 'status' => 400 ) );
	}
	if ( ! wc_get_coupon_id_by_code( $code ) ) {
		return new WP_Error( 'pirkoo_unknown_coupon', 'No such coupon.', array( 'status' => 404 ) );
	}
	if ( ! $order->apply_coupon( $code ) ) {
		return new WP_Error( 'pirkoo_coupon_failed', 'The coupon could not be applied.', array( 'status' => 400 ) );
	}
	$order->add_order_note( pirkoo_order_change_note( 'Coupon ' . $code . ' added', $by ), 0, false );
	$order->save();
	return array();
}

/**
 * Removes one of the order's coupons.
 *
 * @param WC_Order             $order  The order.
 * @param array<string, mixed> $params The request.
 * @param string               $by     Who asked for it.
 * @return array<string, mixed>|WP_Error
 */
function pirkoo_order_coupon_remove( WC_Order $order, array $params, $by ) {
	$code = isset( $params['code'] ) && is_string( $params['code'] ) ? trim( $params['code'] ) : '';
	if ( '' === $code || strlen( $code ) > 100 ) {
		return new WP_Error( 'pirkoo_invalid_coupon', 'Send a coupon code.', array( 'status' => 400 ) );
	}
	$has = false;
	foreach ( $order->get_items( 'coupon' ) as $coupon_item ) {
		if ( $coupon_item instanceof WC_Order_Item_Coupon && 0 === strcasecmp( $coupon_item->get_code(), $code ) ) {
			$has = true;
			break;
		}
	}
	if ( ! $has ) {
		return new WP_Error( 'pirkoo_unknown_coupon', 'That coupon is not on this order.', array( 'status' => 400 ) );
	}
	if ( ! $order->remove_coupon( $code ) ) {
		return new WP_Error( 'pirkoo_coupon_failed', 'The coupon could not be removed.', array( 'status' => 400 ) );
	}
	$order->add_order_note( pirkoo_order_change_note( 'Coupon ' . $code . ' removed', $by ), 0, false );
	$order->save();
	return array();
}

/**
 * Sets the order's shipping line, and with it recalcs its totals and taxes.
 *
 * @param WC_Order             $order  The order.
 * @param array<string, mixed> $params The request.
 * @param string               $by     Who asked for it.
 * @return array<string, mixed>|WP_Error
 */
function pirkoo_order_set_totals( WC_Order $order, array $params, $by ) {
	$shipping = isset( $params['shipping'] ) ? pirkoo_order_decimal( $params['shipping'] ) : null;
	if ( null === $shipping ) {
		return new WP_Error( 'pirkoo_invalid_shipping', 'Send a shipping amount.', array( 'status' => 400 ) );
	}
	$title = isset( $params['shipping_title'] ) && is_string( $params['shipping_title'] ) ? sanitize_text_field( $params['shipping_title'] ) : 'Shipping';
	if ( '' === $title || strlen( $title ) > PIRKOO_ORDER_MAX_SHIPPING_TITLE ) {
		return new WP_Error( 'pirkoo_invalid_shipping', 'Send a shipping method title.', array( 'status' => 400 ) );
	}
	foreach ( $order->get_items( 'shipping' ) as $item_id => $item ) {
		$order->remove_item( $item_id );
	}
	if ( (float) $shipping > 0 ) {
		$line = new WC_Order_Item_Shipping();
		$line->set_method_title( $title );
		$line->set_method_id( 'pirkoo_manual' );
		$line->set_total( $shipping );
		$order->add_item( $line );
	}
	$order->calculate_totals( true );
	$order->add_order_note( pirkoo_order_change_note( 'Totals changed', $by ), 0, false );
	$order->save();
	return array();
}

/**
 * Marks the order paid (WooCommerce's payment_complete) or unpaid. No card or gateway data is read
 * or stored.
 *
 * @param WC_Order             $order  The order.
 * @param array<string, mixed> $params The request.
 * @param string               $by     Who asked for it.
 * @return array<string, mixed>|WP_Error
 */
function pirkoo_order_set_payment( WC_Order $order, array $params, $by ) {
	if ( ! isset( $params['paid'] ) || ! is_bool( $params['paid'] ) ) {
		return new WP_Error( 'pirkoo_invalid_payment', 'Send whether the order is paid.', array( 'status' => 400 ) );
	}
	if ( $params['paid'] ) {
		if ( 0 === pirkoo_sync_time( $order->get_date_paid() ) ) {
			$order->payment_complete();
			// payment_complete() records the date on a gateway payment; a manual order may come
			// back without one, so the date is set here too.
			$order->set_date_paid( time() );
			if ( 'pending' === $order->get_status() ) {
				$order->set_status( 'processing' );
			}
			$order->save();
		}
		$order->add_order_note( pirkoo_order_change_note( 'Payment marked paid', $by ), 0, false );
	} else {
		$order->set_date_paid( null );
		$order->add_order_note( pirkoo_order_change_note( 'Payment marked unpaid', $by ), 0, false );
		$order->save();
	}
	return array();
}

/**
 * Marks the order fulfilled (completed, with its completion date) or not.
 *
 * @param WC_Order             $order  The order.
 * @param array<string, mixed> $params The request.
 * @param string               $by     Who asked for it.
 * @return array<string, mixed>|WP_Error
 */
function pirkoo_order_set_fulfillment( WC_Order $order, array $params, $by ) {
	if ( ! isset( $params['completed'] ) || ! is_bool( $params['completed'] ) ) {
		return new WP_Error( 'pirkoo_invalid_fulfillment', 'Send whether the order is completed.', array( 'status' => 400 ) );
	}
	if ( $params['completed'] ) {
		$order->set_date_completed( time() );
		if ( 'completed' !== $order->get_status() ) {
			$order->set_status( 'completed' );
		}
		$order->add_order_note( pirkoo_order_change_note( 'Order marked fulfilled', $by ), 0, false );
	} else {
		$order->set_date_completed( null );
		if ( 'completed' === $order->get_status() ) {
			$order->set_status( 'processing' );
		}
		$order->add_order_note( pirkoo_order_change_note( 'Order marked unfulfilled', $by ), 0, false );
	}
	$order->save();
	return array();
}

/**
 * Records a full or partial refund in WooCommerce, with its reason. The payment gateway is not
 * called (refund_payment false): the app holds no card data, and a refusal must leave no partial
 * refund behind.
 *
 * @param WC_Order             $order  The order.
 * @param array<string, mixed> $params The request.
 * @param string               $by     Who asked for it.
 * @return array<string, mixed>|WP_Error
 */
function pirkoo_order_refund( WC_Order $order, array $params, $by ) {
	if ( ! function_exists( 'wc_create_refund' ) ) {
		return new WP_Error( 'pirkoo_refund_failed', 'The refund could not be recorded.', array( 'status' => 500 ) );
	}
	$reason = isset( $params['reason'] ) && is_string( $params['reason'] ) ? trim( sanitize_textarea_field( $params['reason'] ) ) : '';
	if ( '' === $reason || strlen( $reason ) > PIRKOO_ORDER_MAX_REASON ) {
		return new WP_Error( 'pirkoo_invalid_refund', 'A refund has a reason of at most 200 characters.', array( 'status' => 400 ) );
	}
	$remaining = (float) $order->get_total() - (float) $order->get_total_refunded();
	if ( $remaining <= 0 ) {
		return new WP_Error( 'pirkoo_refund_nothing', 'This order has nothing left to refund.', array( 'status' => 400 ) );
	}
	$full   = isset( $params['full'] ) && true === $params['full'];
	$amount = $full ? $remaining : ( isset( $params['amount'] ) ? (float) pirkoo_order_decimal( $params['amount'] ) : 0 );
	if ( $amount <= 0 || $amount > $remaining + 0.0001 ) {
		return new WP_Error( 'pirkoo_invalid_refund', 'The amount is more than the order has left to refund.', array( 'status' => 400 ) );
	}
	$refund = wc_create_refund(
		array(
			'order_id'       => $order->get_id(),
			'amount'         => wc_format_decimal( $amount, wc_get_price_decimals() ),
			'reason'         => $reason,
			'refund_payment' => false,
			'restock_items'  => false,
		)
	);
	if ( is_wp_error( $refund ) || ! $refund ) {
		return new WP_Error( 'pirkoo_refund_failed', 'The refund could not be recorded.', array( 'status' => 400 ) );
	}
	$order->add_order_note( pirkoo_order_change_note( 'Refund of ' . wc_format_decimal( $amount, wc_get_price_decimals() ) . ' recorded', $by ), 0, false );
	$order->save();
	return array();
}

/**
 * Moves the order to the trash or deletes it permanently, after a note naming who asked.
 *
 * @param WC_Order             $order  The order.
 * @param array<string, mixed> $params The request.
 * @param string               $by     Who asked for it.
 * @return array<string, mixed>|WP_Error
 */
function pirkoo_order_delete( WC_Order $order, array $params, $by ) {
	$mode = isset( $params['mode'] ) && is_string( $params['mode'] ) ? $params['mode'] : '';
	if ( 'trash' !== $mode && 'delete' !== $mode ) {
		return new WP_Error( 'pirkoo_invalid_delete', 'Send trash or delete.', array( 'status' => 400 ) );
	}
	$order->add_order_note( pirkoo_order_change_note( 'trash' === $mode ? 'Order moved to the trash' : 'Order deleted', $by ), 0, false );
	$order->save();
	if ( ! $order->delete( 'delete' === $mode ) ) {
		return new WP_Error( 'pirkoo_delete_failed', 'The order could not be deleted.', array( 'status' => 500 ) );
	}
	return array(
		'deleted'  => true,
		'order_id' => $order->get_id(),
		'mode'     => $mode,
	);
}
