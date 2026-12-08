<?php
/**
 * Customer changes from app.pirkoo.com (PIRKOO-239, owner decision PIRKOO-237): the signed route
 * /customer creates, changes and deletes a WooCommerce customer. Every change goes through
 * WooCommerce's own objects, so its hooks, roles and order links behave as in wp-admin. A request
 * carries the customer's modified time as the app last saw it; if the store's copy changed since,
 * nothing changes and the answer is 409 with the current customer. Answers hold the customer in
 * the shape /sync sends (includes/sync.php), so the app's copy stays the same as the store's.
 *
 * Creating a customer makes a WordPress user with the customer role: the route requires
 * "account": true, generates the password itself and never returns, emails or logs it. The
 * app.pirkoo.com roles limit who may create, delete or change a customer (Owner/Admin for creation
 * and deletion, and the company's Customers for changes on their stores); the plugin only knows
 * the store's signed app.
 *
 * @package Pirkoo
 */

defined( 'ABSPATH' ) || exit;

/** The fields of a customer's billing or shipping address (as /sync sends them). */
const PIRKOO_CUSTOMER_ADDRESS_FIELDS = array( 'first_name', 'last_name', 'company', 'phone', 'address_1', 'address_2', 'city', 'state', 'postcode', 'country' );

/** The keys the route takes; anything else is refused (no password, no payment data). */
const PIRKOO_CUSTOMER_KEYS = array( 'action', 'customer_id', 'modified', 'account', 'first_name', 'last_name', 'email', 'billing', 'shipping' );

/** The longest name, company, street line, city, state, postcode, phone or email sent. */
const PIRKOO_CUSTOMER_MAX_FIELD = 200;
const PIRKOO_CUSTOMER_MAX_EMAIL = 100;

/**
 * POST /pirkoo/v1/customer {"action": "create"|"update"|"delete", …}.
 *
 * - create {"account": true, "first_name", "last_name", "email", "billing", "shipping"}: makes a
 *   WordPress customer account. An email address is required and must be unused. "account" must
 *   be true: creating a customer is creating an account, never a silent one.
 * - update {"customer_id", "modified", "first_name", "last_name", "email", "billing", "shipping"}:
 *   changes the fields sent; fields not sent stay as they are. Billing and shipping hold only the
 *   address fields of PIRKOO_CUSTOMER_ADDRESS_FIELDS, and "country" must be a WooCommerce country.
 * - delete {"customer_id", "modified"}: deletes the customer's account (orders stay).
 *
 * @param WP_REST_Request $request The request.
 * @return array<string, mixed>|WP_Error
 */
function pirkoo_rest_customer( WP_REST_Request $request ) {
	$params = $request->get_json_params();
	$params = is_array( $params ) ? $params : array();
	$action = isset( $params['action'] ) && is_string( $params['action'] ) ? $params['action'] : '';
	if ( ! in_array( $action, array( 'create', 'update', 'delete' ), true ) ) {
		return new WP_Error( 'pirkoo_invalid_customer', 'Unknown action.', array( 'status' => 400 ) );
	}
	foreach ( array_keys( $params ) as $key ) {
		if ( ! in_array( $key, PIRKOO_CUSTOMER_KEYS, true ) ) {
			return new WP_Error( 'pirkoo_invalid_customer', 'Unknown field.', array( 'status' => 400 ) );
		}
	}
	if ( 'create' === $action ) {
		return pirkoo_customer_create( $params );
	}

	$id   = isset( $params['customer_id'] ) && is_int( $params['customer_id'] ) ? $params['customer_id'] : 0;
	$user = $id > 0 ? get_userdata( $id ) : false;
	if ( ! $user instanceof WP_User || ! in_array( 'customer', (array) $user->roles, true ) ) {
		return new WP_Error( 'pirkoo_unknown_customer', 'No such customer.', array( 'status' => 404 ) );
	}
	$customer = new WC_Customer( $id );
	$conflict = pirkoo_customer_conflict( $customer, $params );
	if ( $conflict ) {
		return $conflict;
	}
	if ( 'delete' === $action ) {
		return pirkoo_customer_delete( $customer );
	}
	return pirkoo_customer_update( $customer, $params );
}

/**
 * The 409 answer when the customer changed since the app's copy ("modified", Unix seconds), or null.
 *
 * @param WC_Customer          $customer The customer.
 * @param array<string, mixed> $params   The request.
 * @return WP_Error|null
 */
function pirkoo_customer_conflict( WC_Customer $customer, array $params ) {
	$seen = isset( $params['modified'] ) && is_int( $params['modified'] ) ? $params['modified'] : -1;
	if ( pirkoo_sync_time( $customer->get_date_modified() ) === $seen ) {
		return null;
	}
	return new WP_Error(
		'pirkoo_changed',
		'The customer changed in the store since it was loaded.',
		array(
			'status'   => 409,
			'customer' => pirkoo_sync_customer( $customer ),
		)
	);
}

/**
 * The customer fields sent (first name, last name, email), checked; a WP_Error when one is bad.
 *
 * @param array<string, mixed> $params The request.
 * @return array<string, string>|WP_Error
 */
function pirkoo_customer_fields( array $params ) {
	$out = array();
	foreach ( array( 'first_name', 'last_name', 'email' ) as $field ) {
		if ( ! isset( $params[ $field ] ) ) {
			continue;
		}
		if ( ! is_string( $params[ $field ] ) ) {
			return new WP_Error( 'pirkoo_invalid_customer', 'A customer field is not text.', array( 'status' => 400 ) );
		}
		if ( 'email' === $field ) {
			// sanitize_email() can empty an invalid address: check what it left, always.
			$value = sanitize_email( $params[ $field ] );
			if ( strlen( $value ) > PIRKOO_CUSTOMER_MAX_EMAIL || ! is_email( $value ) ) {
				return new WP_Error( 'pirkoo_invalid_email', 'Not an email address.', array( 'status' => 400 ) );
			}
		} else {
			$value = sanitize_text_field( $params[ $field ] );
			if ( strlen( $value ) > PIRKOO_CUSTOMER_MAX_FIELD ) {
				return new WP_Error( 'pirkoo_invalid_customer', 'A customer field is too long.', array( 'status' => 400 ) );
			}
		}
		$out[ $field ] = $value;
	}
	return $out;
}

/**
 * One address of the request (billing or shipping), checked; fields not sent stay unchanged.
 *
 * @param array<string, mixed> $params The request.
 * @param string               $type   billing or shipping.
 * @return array<string, string>|WP_Error
 */
function pirkoo_customer_address( array $params, $type ) {
	if ( ! isset( $params[ $type ] ) ) {
		return array();
	}
	if ( ! is_array( $params[ $type ] ) ) {
		return new WP_Error( 'pirkoo_invalid_address', 'An address is an object of fields.', array( 'status' => 400 ) );
	}
	$out = array();
	foreach ( $params[ $type ] as $field => $value ) {
		if ( ! is_string( $field ) || ! in_array( $field, PIRKOO_CUSTOMER_ADDRESS_FIELDS, true ) || ! is_string( $value ) ) {
			return new WP_Error( 'pirkoo_invalid_address', 'Unknown address field.', array( 'status' => 400 ) );
		}
		$value = sanitize_text_field( $value );
		if ( strlen( $value ) > PIRKOO_CUSTOMER_MAX_FIELD ) {
			return new WP_Error( 'pirkoo_invalid_address', 'An address field is too long.', array( 'status' => 400 ) );
		}
		if ( 'country' === $field && '' !== $value && ! array_key_exists( $value, WC()->countries->get_countries() ) ) {
			return new WP_Error( 'pirkoo_invalid_address', 'Unknown country code.', array( 'status' => 400 ) );
		}
		$out[ $field ] = $value;
	}
	return $out;
}

/**
 * Whether another account uses the email address.
 *
 * @param string           $email    The address.
 * @param WC_Customer|null $customer The customer changing it (null: a new one).
 * @return bool
 */
function pirkoo_customer_email_taken( $email, $customer = null ) {
	$existing = email_exists( $email );
	return $existing && ( ! $customer instanceof WC_Customer || (int) $existing !== $customer->get_id() );
}

/**
 * Sets the address fields of the request on the customer.
 *
 * @param WC_Customer          $customer The customer.
 * @param array<string, mixed> $params   The request.
 * @return true|WP_Error
 */
function pirkoo_customer_set_addresses( WC_Customer $customer, array $params ) {
	foreach ( array( 'billing', 'shipping' ) as $type ) {
		$address = pirkoo_customer_address( $params, $type );
		if ( is_wp_error( $address ) ) {
			return $address;
		}
		foreach ( $address as $field => $value ) {
			$setter = 'set_' . $type . '_' . $field;
			if ( is_callable( array( $customer, $setter ) ) ) {
				$customer->$setter( $value );
			}
		}
	}
	return true;
}

/**
 * Holds back, or with false releases, the emails a customer save would send: WooCommerce's
 * new-account email (with the generated password) and WordPress's email-change notice. The core
 * new-account email can also be queued for later when a store enables deferred emails, so its
 * WooCommerce callback is taken off the created-customer action for the request, not only filtered.
 * The app's owner asked for no email from a customer change; the store's people tell the customer
 * themselves.
 *
 * @param bool $hold Whether to hold the emails back (true) or release them (false).
 * @return void
 */
function pirkoo_customer_emails( $hold ) {
	static $held = array();
	if ( $hold ) {
		$held = array();
		foreach ( array( 'send_transactional_email', 'queue_transactional_email' ) as $callback ) {
			$hook     = array( 'WC_Emails', $callback );
			$priority = has_action( 'woocommerce_created_customer', $hook );
			if ( false !== $priority ) {
				remove_action( 'woocommerce_created_customer', $hook, $priority );
				$held[] = array( $callback, $priority );
			}
		}
		add_filter( 'woocommerce_email_enabled_customer_new_account', '__return_false' );
		add_filter( 'send_email_change_email', '__return_false' );
		return;
	}
	foreach ( $held as $action ) {
		add_action( 'woocommerce_created_customer', array( 'WC_Emails', $action[0] ), $action[1], 10 );
	}
	$held = array();
	remove_filter( 'woocommerce_email_enabled_customer_new_account', '__return_false' );
	remove_filter( 'send_email_change_email', '__return_false' );
}

/**
 * Creates a WordPress customer account and its WooCommerce customer record. The generated password
 * is never shown, returned, emailed or logged: WooCommerce's new-account email and WordPress's
 * email-change notice are held back for this request (the shopper sets a password through the
 * store's password recovery).
 *
 * @param array<string, mixed> $params The request.
 * @return array<string, mixed>|WP_Error
 */
function pirkoo_customer_create( array $params ) {
	if ( ! isset( $params['account'] ) || true !== $params['account'] ) {
		return new WP_Error( 'pirkoo_account_required', 'Creating a customer needs account: true: it creates a WordPress customer account.', array( 'status' => 400 ) );
	}
	$fields = pirkoo_customer_fields( $params );
	if ( is_wp_error( $fields ) ) {
		return $fields;
	}
	$email = isset( $fields['email'] ) ? $fields['email'] : '';
	if ( '' === $email ) {
		return new WP_Error( 'pirkoo_invalid_email', 'An email address is required.', array( 'status' => 400 ) );
	}
	if ( pirkoo_customer_email_taken( $email ) ) {
		return new WP_Error( 'pirkoo_email_exists', 'Another customer already uses this email address.', array( 'status' => 400 ) );
	}

	pirkoo_customer_emails( true );
	try {
		$customer = new WC_Customer();
		$customer->set_email( $email );
		$customer->set_billing_email( $email );
		if ( isset( $fields['first_name'] ) ) {
			$customer->set_first_name( $fields['first_name'] );
		}
		if ( isset( $fields['last_name'] ) ) {
			$customer->set_last_name( $fields['last_name'] );
		}
		$set = pirkoo_customer_set_addresses( $customer, $params );
		if ( is_wp_error( $set ) ) {
			return $set;
		}
		$customer->save();
	} catch ( WC_Data_Exception $e ) {
		// Generic: WooCommerce's message may name a field value, which isn't logged.
		return new WP_Error( 'pirkoo_invalid_customer', 'The customer could not be saved.', array( 'status' => 400 ) );
	} finally {
		pirkoo_customer_emails( false );
	}
	return pirkoo_customer_answer( $customer->get_id() );
}

/**
 * Changes the customer fields sent; fields not sent stay as they are.
 *
 * @param WC_Customer          $customer The customer.
 * @param array<string, mixed> $params   The request.
 * @return array<string, mixed>|WP_Error
 */
function pirkoo_customer_update( WC_Customer $customer, array $params ) {
	$fields = pirkoo_customer_fields( $params );
	if ( is_wp_error( $fields ) ) {
		return $fields;
	}
	if ( isset( $fields['email'] ) && '' !== $fields['email'] && pirkoo_customer_email_taken( $fields['email'], $customer ) ) {
		return new WP_Error( 'pirkoo_email_exists', 'Another customer already uses this email address.', array( 'status' => 400 ) );
	}
	pirkoo_customer_emails( true );
	try {
		if ( isset( $fields['email'] ) && '' !== $fields['email'] ) {
			$customer->set_email( $fields['email'] );
			$customer->set_billing_email( $fields['email'] );
		}
		if ( isset( $fields['first_name'] ) ) {
			$customer->set_first_name( $fields['first_name'] );
		}
		if ( isset( $fields['last_name'] ) ) {
			$customer->set_last_name( $fields['last_name'] );
		}
		$set = pirkoo_customer_set_addresses( $customer, $params );
		if ( is_wp_error( $set ) ) {
			return $set;
		}
		$customer->save();
	} catch ( WC_Data_Exception $e ) {
		// Generic: WooCommerce's message may name a field value, which isn't logged.
		return new WP_Error( 'pirkoo_invalid_customer', 'The customer could not be saved.', array( 'status' => 400 ) );
	} finally {
		pirkoo_customer_emails( false );
	}
	return pirkoo_customer_answer( $customer->get_id() );
}

/**
 * Deletes the customer's account. Its orders stay: the user's posts are reassigned to no author and
 * WooCommerce's own deleted_user hook clears their customer id, as when a user is deleted in
 * wp-admin. Nothing is emailed.
 *
 * @param WC_Customer $customer The customer.
 * @return array<string, mixed>|WP_Error
 */
function pirkoo_customer_delete( WC_Customer $customer ) {
	$id = $customer->get_id();
	// wp_delete_user(), which the data store uses, lives in wp-admin/includes/user.php.
	require_once ABSPATH . 'wp-admin/includes/user.php';
	if ( ! $customer->delete_and_reassign( 0 ) ) {
		return new WP_Error( 'pirkoo_delete_failed', 'The customer could not be deleted.', array( 'status' => 500 ) );
	}
	return array(
		'deleted' => true,
		'id'      => $id,
	);
}

/**
 * The answer to a create or update: the customer as /sync sends it, with a fresh modified time.
 *
 * @param int $id The customer's id.
 * @return array{customer: array<string, mixed>}
 */
function pirkoo_customer_answer( $id ) {
	wc_set_user_last_update_time( $id );
	clean_user_cache( $id );
	return array( 'customer' => pirkoo_sync_customer( new WC_Customer( $id ) ) );
}
