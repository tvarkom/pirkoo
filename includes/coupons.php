<?php
/**
 * Coupon changes from app.pirkoo.com (PIRKOO-240, owner decision PIRKOO-237): the signed route
 * /coupon creates, changes and deletes a WooCommerce coupon. The app enforces who may change what;
 * this route checks every value it is sent, accepts only the fields below and changes nothing else.
 * Every change goes through WC_Coupon, so WooCommerce's hooks and validation behave as in wp-admin.
 * A request carries the coupon's modified time as the app last saw it; if the store's copy changed
 * since, nothing changes and the answer is 409 with the current coupon.
 *
 * @package Pirkoo
 */

defined( 'ABSPATH' ) || exit;

/** The coupon fields a request may carry (code, type and amount must come with a create). */
const PIRKOO_COUPON_FIELDS = array(
	'code',
	'type',
	'amount',
	'free_shipping',
	'expires',
	'usage_limit',
	'usage_limit_per_user',
	'limit_usage_to_x_items',
	'minimum_amount',
	'maximum_amount',
	'product_ids',
	'excluded_product_ids',
	'product_categories',
	'excluded_product_categories',
);

/** The discount types this route sets. */
const PIRKOO_COUPON_TYPES = array( 'percent', 'fixed_cart', 'fixed_product' );

/** The most product or category IDs one restriction holds. */
const PIRKOO_COUPON_MAX_IDS = 500;

/** The highest usage limit, and the furthest expiry (2100-01-01 UTC). */
const PIRKOO_COUPON_MAX_LIMIT  = 1000000;
const PIRKOO_COUPON_MAX_EXPIRY = 4102444800;

/**
 * POST /pirkoo/v1/coupon {"action", …}.
 *
 * - create: {"code", "type", "amount"} and any of the optional fields.
 * - update: {"id", "modified"} and the fields to change; fields not sent stay as they are.
 * - delete: {"id", "modified"}: deletes the coupon for good.
 *
 * @param WP_REST_Request $request The request.
 * @return array<string, mixed>|WP_Error
 */
function pirkoo_rest_coupon( WP_REST_Request $request ) {
	$params = $request->get_json_params();
	$params = is_array( $params ) ? $params : array();
	$action = isset( $params['action'] ) && is_string( $params['action'] ) ? $params['action'] : '';
	if ( ! in_array( $action, array( 'create', 'update', 'delete' ), true ) ) {
		return new WP_Error( 'pirkoo_invalid_coupon', 'Unknown action.', array( 'status' => 400 ) );
	}
	$allowed = array( 'action', 'id', 'modified' );
	if ( 'create' === $action || 'update' === $action ) {
		$allowed = array_merge( $allowed, PIRKOO_COUPON_FIELDS );
	}
	foreach ( array_keys( $params ) as $key ) {
		if ( ! in_array( $key, $allowed, true ) ) {
			return new WP_Error( 'pirkoo_invalid_coupon', 'Unknown coupon field: ' . $key . '.', array( 'status' => 400 ) );
		}
	}
	if ( 'create' === $action ) {
		return pirkoo_coupon_create( $params );
	}
	if ( 'update' === $action ) {
		return pirkoo_coupon_update( $params );
	}
	return pirkoo_coupon_delete( $params );
}

/**
 * Creates a coupon with the fields sent.
 *
 * @param array<string, mixed> $params The request.
 * @return array<string, mixed>|WP_Error
 */
function pirkoo_coupon_create( array $params ) {
	$fields = pirkoo_coupon_fields( $params, true, '' );
	if ( is_wp_error( $fields ) ) {
		return $fields;
	}
	$coupon = new WC_Coupon();
	pirkoo_coupon_set( $coupon, $fields );
	if ( wc_get_coupon_id_by_code( $coupon->get_code() ) ) {
		return new WP_Error( 'pirkoo_coupon_exists', 'A coupon with this code already exists.', array( 'status' => 409 ) );
	}
	$coupon->save();
	if ( $coupon->get_id() <= 0 ) {
		return new WP_Error( 'pirkoo_coupon_failed', 'The coupon could not be saved.', array( 'status' => 500 ) );
	}
	return array( 'coupon' => pirkoo_sync_coupon( new WC_Coupon( $coupon->get_id() ) ) );
}

/**
 * Changes the fields sent on an existing coupon.
 *
 * @param array<string, mixed> $params The request.
 * @return array<string, mixed>|WP_Error
 */
function pirkoo_coupon_update( array $params ) {
	$coupon = pirkoo_coupon_find( $params );
	if ( is_wp_error( $coupon ) ) {
		return $coupon;
	}
	$conflict = pirkoo_coupon_conflict( $coupon, $params );
	if ( $conflict ) {
		return $conflict;
	}
	$fields = pirkoo_coupon_fields( $params, false, $coupon->get_discount_type() );
	if ( is_wp_error( $fields ) ) {
		return $fields;
	}
	if ( ! $fields ) {
		return new WP_Error( 'pirkoo_invalid_coupon', 'Send at least one field to change.', array( 'status' => 400 ) );
	}
	$renamed = array_key_exists( 'code', $fields );
	pirkoo_coupon_set( $coupon, $fields );
	if ( 'percent' === $coupon->get_discount_type() && (float) $coupon->get_amount() > 100 ) {
		return new WP_Error( 'pirkoo_invalid_coupon', 'A percentage discount is at most 100.', array( 'status' => 400 ) );
	}
	if ( $renamed && wc_get_coupon_id_by_code( $coupon->get_code(), $coupon->get_id() ) ) {
		return new WP_Error( 'pirkoo_coupon_exists', 'A coupon with this code already exists.', array( 'status' => 409 ) );
	}
	$coupon->save();
	return array( 'coupon' => pirkoo_sync_coupon( new WC_Coupon( $coupon->get_id() ) ) );
}

/**
 * Deletes a coupon for good.
 *
 * @param array<string, mixed> $params The request.
 * @return array<string, mixed>|WP_Error
 */
function pirkoo_coupon_delete( array $params ) {
	$coupon = pirkoo_coupon_find( $params );
	if ( is_wp_error( $coupon ) ) {
		return $coupon;
	}
	$conflict = pirkoo_coupon_conflict( $coupon, $params );
	if ( $conflict ) {
		return $conflict;
	}
	$id = $coupon->get_id();
	if ( ! $coupon->delete( true ) ) {
		return new WP_Error( 'pirkoo_coupon_failed', 'The coupon could not be deleted.', array( 'status' => 500 ) );
	}
	return array( 'deleted' => $id );
}

/**
 * The coupon a request names, or a 404.
 *
 * @param array<string, mixed> $params The request.
 * @return WC_Coupon|WP_Error
 */
function pirkoo_coupon_find( array $params ) {
	$id     = isset( $params['id'] ) && is_int( $params['id'] ) ? $params['id'] : 0;
	$coupon = $id > 0 ? new WC_Coupon( $id ) : null;
	if ( ! $coupon instanceof WC_Coupon || $coupon->get_id() <= 0 || '' === $coupon->get_code() ) {
		return new WP_Error( 'pirkoo_unknown_coupon', 'No such coupon.', array( 'status' => 404 ) );
	}
	return $coupon;
}

/**
 * The 409 answer when the coupon changed since the app's copy ("modified", Unix seconds), or null.
 *
 * @param WC_Coupon            $coupon The coupon.
 * @param array<string, mixed> $params The request.
 * @return WP_Error|null
 */
function pirkoo_coupon_conflict( WC_Coupon $coupon, array $params ) {
	$seen = isset( $params['modified'] ) && is_int( $params['modified'] ) ? $params['modified'] : -1;
	if ( pirkoo_sync_time( $coupon->get_date_modified() ) === $seen ) {
		return null;
	}
	return new WP_Error(
		'pirkoo_changed',
		'The coupon changed in the store since it was loaded.',
		array(
			'status' => 409,
			'coupon' => pirkoo_sync_coupon( $coupon ),
		)
	);
}

/**
 * The validated coupon fields a request carries; fields not sent are left out.
 *
 * @param array<string, mixed> $params The request.
 * @param bool                 $create Whether a create's required fields must come.
 * @param string               $type   The coupon's discount type before this request ("" on a create).
 * @return array<string, mixed>|WP_Error
 */
function pirkoo_coupon_fields( array $params, $create, $type ) {
	$fields = array();
	if ( array_key_exists( 'type', $params ) ) {
		if ( ! is_string( $params['type'] ) || ! in_array( $params['type'], PIRKOO_COUPON_TYPES, true ) ) {
			return new WP_Error( 'pirkoo_invalid_coupon', 'Unknown discount type.', array( 'status' => 400 ) );
		}
		$fields['type'] = $params['type'];
	}
	$type = isset( $fields['type'] ) ? $fields['type'] : $type;
	if ( array_key_exists( 'code', $params ) ) {
		$code = is_string( $params['code'] ) ? trim( sanitize_text_field( $params['code'] ) ) : '';
		if ( '' === $code || pirkoo_coupon_length( $code ) > 100 || preg_match( '/[\x00-\x1F\x7F]/', $code ) ) {
			return new WP_Error( 'pirkoo_invalid_coupon', 'A coupon code has 1 to 100 characters.', array( 'status' => 400 ) );
		}
		$fields['code'] = $code;
	}
	if ( array_key_exists( 'amount', $params ) ) {
		$amount = pirkoo_coupon_decimal( $params['amount'], 4 );
		if ( null === $amount || ( 'percent' === $type && pirkoo_coupon_scaled( $amount ) > 1000000 ) ) {
			return new WP_Error( 'pirkoo_invalid_coupon', 'A discount amount is 0 or more, and a percentage at most 100.', array( 'status' => 400 ) );
		}
		$fields['amount'] = $amount;
	}
	if ( array_key_exists( 'free_shipping', $params ) ) {
		if ( ! is_bool( $params['free_shipping'] ) ) {
			return new WP_Error( 'pirkoo_invalid_coupon', 'Free shipping is true or false.', array( 'status' => 400 ) );
		}
		$fields['free_shipping'] = $params['free_shipping'];
	}
	if ( array_key_exists( 'expires', $params ) ) {
		$expires = $params['expires'];
		if ( ! is_int( $expires ) || $expires < 0 || $expires > PIRKOO_COUPON_MAX_EXPIRY ) {
			return new WP_Error( 'pirkoo_invalid_coupon', 'The expiry is a Unix time, or 0 for never.', array( 'status' => 400 ) );
		}
		$fields['expires'] = $expires;
	}
	foreach ( array( 'usage_limit', 'usage_limit_per_user', 'limit_usage_to_x_items' ) as $field ) {
		if ( array_key_exists( $field, $params ) ) {
			$limit = $params[ $field ];
			if ( ! is_int( $limit ) || $limit < 0 || $limit > PIRKOO_COUPON_MAX_LIMIT ) {
				return new WP_Error( 'pirkoo_invalid_coupon', 'A usage limit is a whole number from 0 to 1000000.', array( 'status' => 400 ) );
			}
			$fields[ $field ] = $limit;
		}
	}
	foreach ( array( 'minimum_amount', 'maximum_amount' ) as $field ) {
		if ( array_key_exists( $field, $params ) ) {
			$amount = pirkoo_coupon_decimal( $params[ $field ], 4 );
			if ( null === $amount ) {
				return new WP_Error( 'pirkoo_invalid_coupon', 'A spend limit is 0 or more.', array( 'status' => 400 ) );
			}
			$fields[ $field ] = $amount;
		}
	}
	foreach ( array( 'product_ids', 'excluded_product_ids' ) as $field ) {
		if ( array_key_exists( $field, $params ) ) {
			$ids = pirkoo_coupon_ids( $params[ $field ], 'product' );
			if ( is_wp_error( $ids ) ) {
				return $ids;
			}
			$fields[ $field ] = $ids;
		}
	}
	foreach ( array( 'product_categories', 'excluded_product_categories' ) as $field ) {
		if ( array_key_exists( $field, $params ) ) {
			$ids = pirkoo_coupon_ids( $params[ $field ], 'product_cat' );
			if ( is_wp_error( $ids ) ) {
				return $ids;
			}
			$fields[ $field ] = $ids;
		}
	}
	foreach ( array( array( 'product_ids', 'excluded_product_ids' ), array( 'product_categories', 'excluded_product_categories' ) ) as $pair ) {
		if ( isset( $fields[ $pair[0] ], $fields[ $pair[1] ] ) && array_intersect( $fields[ $pair[0] ], $fields[ $pair[1] ] ) ) {
			return new WP_Error( 'pirkoo_invalid_coupon', 'An ID can’t be both included and excluded.', array( 'status' => 400 ) );
		}
	}
	if ( $create ) {
		foreach ( array( 'code', 'type', 'amount' ) as $required ) {
			if ( ! isset( $fields[ $required ] ) ) {
				return new WP_Error( 'pirkoo_invalid_coupon', 'A new coupon needs a code, a type and an amount.', array( 'status' => 400 ) );
			}
		}
	}
	return $fields;
}

/**
 * Writes validated fields into a coupon.
 *
 * @param WC_Coupon            $coupon The coupon.
 * @param array<string, mixed> $fields The fields to set.
 * @return void
 */
function pirkoo_coupon_set( WC_Coupon $coupon, array $fields ) {
	if ( isset( $fields['code'] ) ) {
		$coupon->set_code( $fields['code'] );
	}
	if ( isset( $fields['type'] ) ) {
		$coupon->set_discount_type( $fields['type'] );
	}
	if ( isset( $fields['amount'] ) ) {
		$coupon->set_amount( $fields['amount'] );
	}
	if ( array_key_exists( 'free_shipping', $fields ) ) {
		$coupon->set_free_shipping( $fields['free_shipping'] );
	}
	if ( array_key_exists( 'expires', $fields ) ) {
		$coupon->set_date_expires( $fields['expires'] > 0 ? $fields['expires'] : null );
	}
	if ( array_key_exists( 'usage_limit', $fields ) ) {
		$coupon->set_usage_limit( $fields['usage_limit'] );
	}
	if ( array_key_exists( 'usage_limit_per_user', $fields ) ) {
		$coupon->set_usage_limit_per_user( $fields['usage_limit_per_user'] );
	}
	if ( array_key_exists( 'limit_usage_to_x_items', $fields ) ) {
		$coupon->set_limit_usage_to_x_items( $fields['limit_usage_to_x_items'] );
	}
	if ( array_key_exists( 'minimum_amount', $fields ) ) {
		$coupon->set_minimum_amount( $fields['minimum_amount'] );
	}
	if ( array_key_exists( 'maximum_amount', $fields ) ) {
		$coupon->set_maximum_amount( $fields['maximum_amount'] );
	}
	if ( array_key_exists( 'product_ids', $fields ) ) {
		$coupon->set_product_ids( $fields['product_ids'] );
	}
	if ( array_key_exists( 'excluded_product_ids', $fields ) ) {
		$coupon->set_excluded_product_ids( $fields['excluded_product_ids'] );
	}
	if ( array_key_exists( 'product_categories', $fields ) ) {
		$coupon->set_product_categories( $fields['product_categories'] );
	}
	if ( array_key_exists( 'excluded_product_categories', $fields ) ) {
		$coupon->set_excluded_product_categories( $fields['excluded_product_categories'] );
	}
}

/**
 * A non-negative decimal with at most 4 places, as a string, or null.
 *
 * @param mixed $value The value.
 * @param int   $places The most decimal places.
 * @return string|null
 */
function pirkoo_coupon_decimal( $value, $places ) {
	if ( ! is_string( $value ) && ! is_int( $value ) && ! is_float( $value ) ) {
		return null;
	}
	$value = trim( (string) $value );
	if ( ! preg_match( '/^[0-9]{1,12}([.][0-9]{1,4})?$/', $value ) ) {
		return null;
	}
	return wc_format_decimal( $value, $places, true );
}

/**
 * A decimal string in ten-thousandths, for comparisons.
 *
 * @param string $value The decimal.
 * @return int
 */
function pirkoo_coupon_scaled( $value ) {
	$parts = explode( '.', $value, 2 );
	$whole = (int) $parts[0];
	$frac  = isset( $parts[1] ) ? str_pad( $parts[1], 4, '0' ) : '0000';
	return $whole * 10000 + (int) substr( $frac, 0, 4 );
}

/**
 * A list of product or product category IDs, each existing in the store.
 *
 * @param mixed  $value The value.
 * @param string $kind  "product" or "product_cat".
 * @return array<int, int>|WP_Error
 */
function pirkoo_coupon_ids( $value, $kind ) {
	if ( ! is_array( $value ) || count( $value ) > PIRKOO_COUPON_MAX_IDS ) {
		return new WP_Error( 'pirkoo_invalid_coupon', 'Send at most 500 product or category IDs.', array( 'status' => 400 ) );
	}
	$out = array();
	foreach ( $value as $id ) {
		if ( ! is_int( $id ) || $id <= 0 ) {
			return new WP_Error( 'pirkoo_invalid_coupon', 'A product or category ID is a whole number above 0.', array( 'status' => 400 ) );
		}
		if ( ! in_array( $id, $out, true ) ) {
			$out[] = $id;
		}
	}
	foreach ( $out as $id ) {
		if ( 'product' === $kind ) {
			$product = wc_get_product( $id );
			if ( ! $product instanceof WC_Product || 'trash' === $product->get_status() ) {
				return new WP_Error( 'pirkoo_invalid_coupon', 'No such product.', array( 'status' => 400 ) );
			}
		} else {
			$term = get_term( $id, 'product_cat' );
			if ( ! $term instanceof WP_Term ) {
				return new WP_Error( 'pirkoo_invalid_coupon', 'No such product category.', array( 'status' => 400 ) );
			}
		}
	}
	return $out;
}

/**
 * A string's length in characters (bytes without mbstring).
 *
 * @param string $value The string.
 * @return int
 */
function pirkoo_coupon_length( $value ) {
	return function_exists( 'mb_strlen' ) ? mb_strlen( $value ) : strlen( $value );
}
