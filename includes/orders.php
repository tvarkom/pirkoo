<?php
/**
 * Order and stock changes from app.pirkoo.com (PIRKOO-161, spec in PIRKOO-163, owner approval of
 * 2 Dec 2026): the signed routes /order (status, note, delete a private note, items, address) and
 * /stock. Every change goes through WooCommerce's own objects, so its emails, hooks, stock rules and
 * HPOS behave as in wp-admin. A request carries the record's modified time as the app last saw it;
 * if the store's copy changed since, nothing changes and the answer is 409 with the current record.
 * Answers hold the changed record in the shape /sync sends (includes/sync.php), so the app's copy
 * stays the same as the store's. No data leaves the store that /sync doesn't already send.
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
