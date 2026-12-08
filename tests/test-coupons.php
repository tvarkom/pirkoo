<?php
/**
 * Coupon changes (includes/coupons.php): the app's signed /coupon requests.
 *
 * @package Pirkoo
 */

/**
 * Coupons.
 */
class Pirkoo_Coupons_Test extends Pirkoo_Test_Case {

	const SECRET = 'coupons-secret-0123456789-0123456789-abcd';

	public function set_up() {
		parent::set_up();
		$this->connect_store( self::SECRET );
	}

	/**
	 * Sends a signed request and returns the response.
	 *
	 * @param string               $route The route, e.g. "/pirkoo/v1/coupon".
	 * @param array<string, mixed> $body  The request.
	 * @return WP_REST_Response
	 */
	private function send( $route, array $body ) {
		return $this->rest_post( $route, (string) wp_json_encode( $body ), self::SECRET );
	}

	/**
	 * A simple product.
	 *
	 * @return WC_Product_Simple
	 */
	private function product() {
		$product = new WC_Product_Simple();
		$product->set_name( 'Merino scarf' );
		$product->set_regular_price( '10' );
		$product->save();
		return $product;
	}

	/**
	 * A product category id.
	 *
	 * @return int
	 */
	private function category() {
		$term = wp_insert_term( 'Sale', 'product_cat' );
		$this->assertIsArray( $term );
		return (int) $term['term_id'];
	}

	/**
	 * Creates a coupon through the route and returns the coupon /sync sent back.
	 *
	 * @param string               $code   The code.
	 * @param array<string, mixed> $fields Other fields.
	 * @return array<string, mixed>
	 */
	private function coupon( $code = 'spring10', array $fields = array() ) {
		$response = $this->send(
			'/pirkoo/v1/coupon',
			array_merge(
				array(
					'action' => 'create',
					'code'   => $code,
					'type'   => 'percent',
					'amount' => '10',
				),
				$fields
			)
		);
		$this->assertSame( 200, $response->get_status(), (string) wp_json_encode( $response->get_data() ) );
		return $response->get_data()['coupon'];
	}

	public function test_only_a_signed_request_changes_a_coupon() {
		$coupon   = $this->coupon();
		$response = $this->rest_post(
			'/pirkoo/v1/coupon',
			(string) wp_json_encode(
				array(
					'action'   => 'delete',
					'id'       => $coupon['id'],
					'modified' => $coupon['modified'],
				)
			)
		);
		$this->assertSame( 401, $response->get_status() );
		$this->assertSame( $coupon['id'], ( new WC_Coupon( $coupon['id'] ) )->get_id() );
	}

	public function test_create_sends_back_the_coupon_and_validates_every_field() {
		$product  = $this->product();
		$category = $this->category();
		$expires  = time() + DAY_IN_SECONDS;
		$response = $this->send(
			'/pirkoo/v1/coupon',
			array(
				'action'                      => 'create',
				'code'                        => 'SPRING10',
				'type'                        => 'percent',
				'amount'                      => '15',
				'free_shipping'               => true,
				'expires'                     => $expires,
				'usage_limit'                 => 100,
				'usage_limit_per_user'        => 2,
				'limit_usage_to_x_items'      => 3,
				'minimum_amount'              => '20',
				'maximum_amount'              => '80',
				'product_ids'                 => array( $product->get_id() ),
				'excluded_product_ids'        => array(),
				'product_categories'          => array( $category ),
				'excluded_product_categories' => array(),
			)
		);
		$this->assertSame( 200, $response->get_status(), (string) wp_json_encode( $response->get_data() ) );
		$data = $response->get_data()['coupon'];
		$this->assertSame( 'spring10', $data['code'] ); // WooCommerce keeps coupon codes lowercase.
		$this->assertSame( 'percent', $data['type'] );
		$this->assertSame( '15.00', $data['amount'] );
		$this->assertSame( $expires, $data['expires'] );
		$this->assertTrue( $data['restrictions']['free_shipping'] );
		$this->assertSame( 100, $data['restrictions']['usage_limit'] );
		$this->assertSame( 2, $data['restrictions']['usage_limit_per_user'] );
		$this->assertSame( 3, $data['restrictions']['limit_usage_to_x_items'] );
		$this->assertSame( '20.00', $data['restrictions']['minimum_amount'] );
		$this->assertSame( '80.00', $data['restrictions']['maximum_amount'] );
		$this->assertSame( array( $product->get_id() ), $data['restrictions']['product_ids'] );
		$this->assertSame( array( $category ), $data['restrictions']['product_categories'] );
		$id = (int) $data['id'];
		$this->assertSame( '15', ( new WC_Coupon( $id ) )->get_amount() );

		// A code is unique, case-insensitively.
		$duplicate = $this->send(
			'/pirkoo/v1/coupon',
			array(
				'action' => 'create',
				'code'   => 'spring10',
				'type'   => 'fixed_cart',
				'amount' => '5',
			)
		);
		$this->assertSame( 409, $duplicate->get_status() );
	}

	public function test_invalid_fields_never_reach_the_coupon() {
		$product  = $this->product();
		$category = $this->category();
		$bad      = array(
			'missing required'       => array(
				'action' => 'create',
				'code'   => 'x',
			),
			'unknown field'          => array(
				'action'      => 'create',
				'code'        => 'x',
				'type'        => 'percent',
				'amount'      => '10',
				'description' => 'x',
			),
			'unknown type'           => array(
				'action' => 'create',
				'code'   => 'x',
				'type'   => 'bogus',
				'amount' => '10',
			),
			'negative amount'        => array(
				'action' => 'create',
				'code'   => 'x',
				'type'   => 'percent',
				'amount' => '-1',
			),
			'percent over 100'       => array(
				'action' => 'create',
				'code'   => 'x',
				'type'   => 'percent',
				'amount' => '101',
			),
			'five decimals'          => array(
				'action' => 'create',
				'code'   => 'x',
				'type'   => 'percent',
				'amount' => '10.12345',
			),
			'free shipping not bool' => array(
				'action'        => 'create',
				'code'          => 'x',
				'type'          => 'percent',
				'amount'        => '10',
				'free_shipping' => 'yes',
			),
			'negative expiry'        => array(
				'action'  => 'create',
				'code'    => 'x',
				'type'    => 'percent',
				'amount'  => '10',
				'expires' => -1,
			),
			'negative limit'         => array(
				'action'      => 'create',
				'code'        => 'x',
				'type'        => 'percent',
				'amount'      => '10',
				'usage_limit' => -1,
			),
			'limit too high'         => array(
				'action'               => 'create',
				'code'                 => 'x',
				'type'                 => 'percent',
				'amount'               => '10',
				'usage_limit_per_user' => 1000001,
			),
			'bad minimum'            => array(
				'action'         => 'create',
				'code'           => 'x',
				'type'           => 'percent',
				'amount'         => '10',
				'minimum_amount' => 'ten',
			),
			'ids not a list'         => array(
				'action'      => 'create',
				'code'        => 'x',
				'type'        => 'percent',
				'amount'      => '10',
				'product_ids' => 10,
			),
			'id zero'                => array(
				'action'      => 'create',
				'code'        => 'x',
				'type'        => 'percent',
				'amount'      => '10',
				'product_ids' => array( 0 ),
			),
			'unknown product'        => array(
				'action'      => 'create',
				'code'        => 'x',
				'type'        => 'percent',
				'amount'      => '10',
				'product_ids' => array( 999999 ),
			),
			'unknown category'       => array(
				'action'             => 'create',
				'code'               => 'x',
				'type'               => 'percent',
				'amount'             => '10',
				'product_categories' => array( 999999 ),
			),
			'both included and not'  => array(
				'action'               => 'create',
				'code'                 => 'x',
				'type'                 => 'percent',
				'amount'               => '10',
				'product_ids'          => array( $product->get_id() ),
				'excluded_product_ids' => array( $product->get_id() ),
			),
			'code too long'          => array(
				'action' => 'create',
				'code'   => str_repeat( 'a', 101 ),
				'type'   => 'percent',
				'amount' => '10',
			),
		);
		foreach ( $bad as $name => $body ) {
			$response = $this->send( '/pirkoo/v1/coupon', $body );
			$this->assertSame( 400, $response->get_status(), $name . ': ' . (string) wp_json_encode( $response->get_data() ) );
		}
		// A category that exists is accepted.
		$this->coupon( 'withcategory', array( 'product_categories' => array( $category ) ) );
	}

	public function test_update_changes_only_what_is_sent_and_conflicts_are_refused() {
		$coupon   = $this->coupon(
			'spring10',
			array(
				'minimum_amount' => '20',
				'usage_limit'    => 100,
			)
		);
		$id       = (int) $coupon['id'];
		$response = $this->send(
			'/pirkoo/v1/coupon',
			array(
				'action'                 => 'update',
				'id'                     => $id,
				'modified'               => $coupon['modified'],
				'expires'                => time() + 2 * DAY_IN_SECONDS,
				'usage_limit'            => 5,
				'usage_limit_per_user'   => 1,
				'limit_usage_to_x_items' => 2,
			)
		);
		$this->assertSame( 200, $response->get_status(), (string) wp_json_encode( $response->get_data() ) );
		$changed = $response->get_data()['coupon'];
		$stored  = new WC_Coupon( $id );
		$this->assertSame( 5, $stored->get_usage_limit() );
		$this->assertSame( 1, $stored->get_usage_limit_per_user() );
		$this->assertSame( 2, $stored->get_limit_usage_to_x_items() );
		$this->assertSame( 'spring10', $stored->get_code() );
		$this->assertEquals( 10, (float) $stored->get_amount() );
		$this->assertEquals( 20, (float) $stored->get_minimum_amount() );

		// A change against a stale copy changes nothing and answers the current coupon.
		$stale = $this->send(
			'/pirkoo/v1/coupon',
			array(
				'action'      => 'update',
				'id'          => $id,
				'modified'    => (int) $coupon['modified'] - 60,
				'usage_limit' => 7,
			)
		);
		$this->assertSame( 409, $stale->get_status() );
		$this->assertSame( 'spring10', $stale->get_data()['data']['coupon']['code'] );
		$this->assertSame( 5, ( new WC_Coupon( $id ) )->get_usage_limit() );

		// Renaming to a code another coupon has is refused.
		$other   = $this->coupon( 'winter20' );
		$renamed = $this->send(
			'/pirkoo/v1/coupon',
			array(
				'action'   => 'update',
				'id'       => $id,
				'modified' => (int) $changed['modified'],
				'code'     => 'winter20',
			)
		);
		$this->assertSame( 409, $renamed->get_status() );
		$this->assertSame( 'spring10', ( new WC_Coupon( $id ) )->get_code() );

		// An update with no field, and an unknown field, are refused.
		$empty = $this->send(
			'/pirkoo/v1/coupon',
			array(
				'action'   => 'update',
				'id'       => $id,
				'modified' => (int) $changed['modified'],
			)
		);
		$this->assertSame( 400, $empty->get_status() );
		$unknown = $this->send(
			'/pirkoo/v1/coupon',
			array(
				'action'      => 'update',
				'id'          => $id,
				'modified'    => (int) $changed['modified'],
				'description' => 'Not a field this route takes.',
			)
		);
		$this->assertSame( 400, $unknown->get_status() );

		// Delete, once.
		$deleted = $this->send(
			'/pirkoo/v1/coupon',
			array(
				'action'   => 'delete',
				'id'       => $id,
				'modified' => (int) $changed['modified'],
			)
		);
		$this->assertSame( 200, $deleted->get_status() );
		$this->assertSame( $id, $deleted->get_data()['deleted'] );
		$this->assertSame( 0, ( new WC_Coupon( $id ) )->get_id() );
		$this->assertSame( $other['id'], ( new WC_Coupon( $other['id'] ) )->get_id() );
		$again = $this->send(
			'/pirkoo/v1/coupon',
			array(
				'action'   => 'delete',
				'id'       => $id,
				'modified' => (int) $changed['modified'] + 1, // A new body: a repeated signature is refused as a replay.
			)
		);
		$this->assertSame( 404, $again->get_status() );
	}

	public function test_a_percentage_change_validates_the_amount_it_keeps() {
		$coupon   = $this->coupon(
			'bigfixed',
			array(
				'type'   => 'fixed_cart',
				'amount' => '150',
			)
		);
		$response = $this->send(
			'/pirkoo/v1/coupon',
			array(
				'action'   => 'update',
				'id'       => $coupon['id'],
				'modified' => $coupon['modified'],
				'type'     => 'percent',
			)
		);
		$this->assertSame( 400, $response->get_status() );
		$this->assertSame( 'fixed_cart', ( new WC_Coupon( $coupon['id'] ) )->get_discount_type() );

		$ok = $this->send(
			'/pirkoo/v1/coupon',
			array(
				'action'   => 'update',
				'id'       => $coupon['id'],
				'modified' => $coupon['modified'],
				'type'     => 'percent',
				'amount'   => '50',
			)
		);
		$this->assertSame( 200, $ok->get_status() );
		$this->assertSame( 'percent', ( new WC_Coupon( $coupon['id'] ) )->get_discount_type() );
	}

	public function test_expiry_can_be_cleared() {
		$coupon   = $this->coupon( 'expiring', array( 'expires' => time() + DAY_IN_SECONDS ) );
		$response = $this->send(
			'/pirkoo/v1/coupon',
			array(
				'action'   => 'update',
				'id'       => $coupon['id'],
				'modified' => $coupon['modified'],
				'expires'  => 0,
			)
		);
		$this->assertSame( 200, $response->get_status() );
		$this->assertNull( ( new WC_Coupon( $coupon['id'] ) )->get_date_expires() );
		$this->assertSame( 0, $response->get_data()['coupon']['expires'] );
	}

	public function test_relay_runs_coupon_changes() {
		$coupon = $this->coupon();
		$result = pirkoo_relay_run(
			array(
				'id'    => 't1',
				'route' => '/coupon',
				'body'  => array(
					'action'      => 'update',
					'id'          => $coupon['id'],
					'modified'    => (int) $coupon['modified'] - 60,
					'usage_limit' => 9,
				),
			)
		);
		$this->assertSame( 409, $result['status'] );
		$this->assertSame( 'spring10', $result['body']['data']['coupon']['code'] );
		$this->assertSame( 0, (int) ( new WC_Coupon( $coupon['id'] ) )->get_usage_limit() );
	}
}
