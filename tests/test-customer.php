<?php
/**
 * Customer changes (includes/customer.php): the app's signed /customer requests.
 *
 * @package Pirkoo
 */

/**
 * Customers.
 */
class Pirkoo_Customer_Test extends Pirkoo_Test_Case {

	const SECRET = 'customer-secret-0123456789-0123456789-ab';

	public function set_up() {
		parent::set_up();
		$this->connect_store( self::SECRET );
	}

	/**
	 * Sends a signed request and returns the response.
	 *
	 * @param array<string, mixed> $body The request.
	 * @return WP_REST_Response
	 */
	private function send( array $body ) {
		return $this->rest_post( '/pirkoo/v1/customer', (string) wp_json_encode( $body ), self::SECRET );
	}

	/**
	 * A customer with an account and a billing address.
	 *
	 * @param string $email The address.
	 * @param string $first The first name.
	 * @return WC_Customer
	 */
	private function customer( $email = 'ana@example.com', $first = 'Ana' ) {
		$id       = self::factory()->user->create(
			array(
				'role'       => 'customer',
				'user_email' => $email,
			)
		);
		$customer = new WC_Customer( $id );
		$customer->set_first_name( $first );
		$customer->set_last_name( 'Silva' );
		$customer->set_billing_first_name( 'Ana' );
		$customer->set_billing_last_name( 'Silva' );
		$customer->set_billing_email( $email );
		$customer->set_billing_phone( '+370 600 00000' );
		$customer->set_billing_address_1( 'Gedimino pr. 1' );
		$customer->set_billing_city( 'Vilnius' );
		$customer->set_billing_country( 'LT' );
		$customer->save();
		return new WC_Customer( $id );
	}

	/**
	 * The customer's modified time as /sync sends it.
	 *
	 * @param WC_Customer $customer The customer.
	 * @return int
	 */
	private function seen( WC_Customer $customer ) {
		return pirkoo_sync_time( ( new WC_Customer( $customer->get_id() ) )->get_date_modified() );
	}

	public function test_only_a_signed_request_changes_a_customer() {
		$customer = $this->customer();
		$response = $this->rest_post(
			'/pirkoo/v1/customer',
			(string) wp_json_encode(
				array(
					'action'      => 'update',
					'customer_id' => $customer->get_id(),
					'modified'    => $this->seen( $customer ),
					'first_name'  => 'Changed',
				)
			)
		);
		$this->assertSame( 401, $response->get_status() );
		$this->assertSame( 'Ana', ( new WC_Customer( $customer->get_id() ) )->get_first_name() );
	}

	public function test_update_changes_the_fields_and_answers_the_synced_customer() {
		$customer = $this->customer();
		$response = $this->send(
			array(
				'action'      => 'update',
				'customer_id' => $customer->get_id(),
				'modified'    => $this->seen( $customer ),
				'first_name'  => 'Ana',
				'last_name'   => 'Petraitė',
				'email'       => 'ana.petraite@example.com',
				'billing'     => array(
					'first_name' => 'Ana',
					'last_name'  => 'Petraitė',
					'company'    => 'Acme',
					'phone'      => '+370 600 11111',
					'address_1'  => 'Gedimino pr. 2',
					'city'       => 'Vilnius',
					'postcode'   => '01100',
					'country'    => 'LT',
				),
				'shipping'    => array(
					'first_name' => 'Ana',
					'last_name'  => 'Petraitė',
					'address_1'  => 'Vilniaus g. 3',
					'city'       => 'Kaunas',
					'country'    => 'LT',
				),
			)
		);
		$this->assertSame( 200, $response->get_status() );
		$data = $response->get_data();
		$this->assertSame( 'ana.petraite@example.com', $data['customer']['email'] );
		$this->assertSame( 'Acme', $data['customer']['billing']['company'] );
		$this->assertSame( 'Kaunas', $data['customer']['shipping']['city'] );
		$this->assertGreaterThan( 0, $data['customer']['modified'] );

		$customer = new WC_Customer( $customer->get_id() );
		$this->assertSame( 'Petraitė', $customer->get_last_name() );
		$this->assertSame( 'ana.petraite@example.com', $customer->get_email() );
		$this->assertSame( '+370 600 11111', $customer->get_billing_phone() );
		$this->assertSame( 'Kaunas', $customer->get_shipping_city() );
	}

	public function test_an_email_change_sends_no_email() {
		$customer = $this->customer();
		$sent     = array();
		$record   = function ( $pre, $atts ) use ( &$sent ) {
			$sent[] = $atts;
			return true;
		};
		add_filter( 'pre_wp_mail', $record, 10, 2 );
		try {
			$response = $this->send(
				array(
					'action'      => 'update',
					'customer_id' => $customer->get_id(),
					'modified'    => $this->seen( $customer ),
					'email'       => 'ana.new@example.com',
				)
			);
		} finally {
			remove_filter( 'pre_wp_mail', $record, 10 );
		}
		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( array(), $sent, 'an email was sent' );
		$this->assertSame( 'ana.new@example.com', ( new WC_Customer( $customer->get_id() ) )->get_email() );
	}

	public function test_a_stale_copy_changes_nothing_and_gets_the_current_customer() {
		$customer = $this->customer();
		$response = $this->send(
			array(
				'action'      => 'update',
				'customer_id' => $customer->get_id(),
				'modified'    => $this->seen( $customer ) - 60,
				'first_name'  => 'Changed',
			)
		);
		$this->assertSame( 409, $response->get_status() );
		$data = $response->get_data();
		$this->assertSame( 'Ana', $data['data']['customer']['first_name'] );
		$this->assertSame( 'Ana', ( new WC_Customer( $customer->get_id() ) )->get_first_name() );
	}

	public function test_a_duplicate_email_is_refused() {
		$ana      = $this->customer( 'ana@example.com' );
		$beta     = $this->customer( 'beta@example.com', 'Beta' );
		$response = $this->send(
			array(
				'action'      => 'update',
				'customer_id' => $ana->get_id(),
				'modified'    => $this->seen( $ana ),
				'email'       => $beta->get_email(),
			)
		);
		$this->assertSame( 400, $response->get_status() );
		$this->assertSame( 'pirkoo_email_exists', $response->get_data()['code'] );
		$this->assertSame( 'ana@example.com', ( new WC_Customer( $ana->get_id() ) )->get_email() );
	}

	public function test_bad_fields_are_refused_before_anything_changes() {
		$customer = $this->customer();
		$seen     = $this->seen( $customer );
		$requests = array(
			array(
				'action'      => 'update',
				'customer_id' => $customer->get_id(),
				'modified'    => $seen,
				'email'       => 'not-an-email',
			),
			array(
				'action'      => 'update',
				'customer_id' => $customer->get_id(),
				'modified'    => $seen,
				'billing'     => array( 'country' => 'XX' ),
			),
			array(
				'action'      => 'update',
				'customer_id' => $customer->get_id(),
				'modified'    => $seen,
				'billing'     => array( 'password' => 'x' ),
			),
			array(
				'action'      => 'update',
				'customer_id' => $customer->get_id(),
				'modified'    => $seen,
				'password'    => 'x',
			),
		);
		foreach ( $requests as $request ) {
			$response = $this->send( $request );
			$this->assertSame( 400, $response->get_status(), (string) wp_json_encode( $request ) );
		}
		$customer = new WC_Customer( $customer->get_id() );
		$this->assertSame( 'ana@example.com', $customer->get_email() );
		$this->assertSame( 'Vilnius', $customer->get_billing_city() );
	}

	public function test_create_and_delete_are_refused_and_change_nothing() {
		$customer = $this->customer();
		$before   = count( get_users( array( 'role' => 'customer' ) ) );

		$create = $this->send(
			array(
				'action'     => 'create',
				'account'    => true,
				'first_name' => 'Nora',
				'last_name'  => 'New',
				'email'      => 'new@example.com',
				'billing'    => array(
					'first_name' => 'Nora',
					'company'    => 'Studio',
					'phone'      => '+370 600 22222',
					'address_1'  => 'Pilies g. 1',
					'city'       => 'Vilnius',
					'country'    => 'LT',
				),
			)
		);
		$this->assertSame( 400, $create->get_status() );
		$this->assertSame( 'pirkoo_invalid_customer', $create->get_data()['code'] );
		$this->assertFalse( email_exists( 'new@example.com' ) );
		$this->assertCount( $before, get_users( array( 'role' => 'customer' ) ) );

		$delete = $this->send(
			array(
				'action'      => 'delete',
				'customer_id' => $customer->get_id(),
				'modified'    => $this->seen( $customer ),
			)
		);
		$this->assertSame( 400, $delete->get_status() );
		$this->assertSame( 'pirkoo_invalid_customer', $delete->get_data()['code'] );
		$user = get_userdata( $customer->get_id() );
		$this->assertInstanceOf( WP_User::class, $user );
		$this->assertSame( 'ana@example.com', ( new WC_Customer( $customer->get_id() ) )->get_email() );
	}

	public function test_the_account_field_is_no_longer_taken() {
		$customer = $this->customer();
		$response = $this->send(
			array(
				'action'      => 'update',
				'customer_id' => $customer->get_id(),
				'modified'    => $this->seen( $customer ),
				'email'       => 'new@example.com',
				'account'     => true,
			)
		);
		$this->assertSame( 400, $response->get_status() );
		$this->assertSame( 'pirkoo_invalid_customer', $response->get_data()['code'] );
		$this->assertSame( 'ana@example.com', ( new WC_Customer( $customer->get_id() ) )->get_email() );
	}

	public function test_relay_runs_customer_changes() {
		$customer = $this->customer();
		$result   = pirkoo_relay_run(
			array(
				'id'    => 't1',
				'route' => '/customer',
				'body'  => array(
					'action'      => 'update',
					'customer_id' => $customer->get_id(),
					'modified'    => $this->seen( $customer ) - 60,
					'first_name'  => 'Changed',
				),
			)
		);
		$this->assertSame( 409, $result['status'] );
		$this->assertSame( 'Ana', $result['body']['data']['customer']['first_name'] );
	}
}
