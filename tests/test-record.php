<?php
/**
 * One record read live (includes/record.php, PIRKOO-175).
 *
 * @package Pirkoo
 */

/**
 * The /record route.
 */
class Pirkoo_Record_Test extends Pirkoo_Test_Case {

	const SECRET = 'record-secret-0123456789-0123456789-abcd';

	public function set_up() {
		parent::set_up();
		$this->connect_store( self::SECRET );
	}

	/**
	 * Sends a signed /record request.
	 *
	 * @param array<string, mixed> $body The request.
	 * @return WP_REST_Response
	 */
	private function record( array $body ) {
		return $this->rest_post( '/pirkoo/v1/record', (string) wp_json_encode( $body ), self::SECRET );
	}

	public function test_only_a_signed_request_reads_a_record() {
		$order    = wc_create_order();
		$response = $this->rest_post(
			'/pirkoo/v1/record',
			(string) wp_json_encode(
				array(
					'kind' => 'order',
					'id'   => $order->get_id(),
				)
			)
		);
		$this->assertSame( 401, $response->get_status() );
	}

	public function test_an_order_comes_as_sync_sends_it_with_its_address_and_notes() {
		$order = wc_create_order();
		$order->set_billing_first_name( 'Ana' );
		$order->set_billing_phone( '+370 600 00000' );
		$order->set_billing_address_1( 'Gedimino g. 1' );
		$order->set_shipping_address_1( 'Laisvės al. 2' );
		$order->set_customer_note( 'Ring twice.' );
		$order->save();
		$order->add_order_note( 'Packed.' );

		$response = $this->record(
			array(
				'kind' => 'order',
				'id'   => $order->get_id(),
			)
		);
		$this->assertSame( 200, $response->get_status() );
		$data = $response->get_data();
		$this->assertSame( 'order', $data['kind'] );
		$this->assertSame( PIRKOO_SYNC_SCHEMA, $data['schema'] );
		$this->assertSame( pirkoo_sync_order( wc_get_order( $order->get_id() ) ), $data['record'] );
		$json = (string) wp_json_encode( $data['record'] );
		foreach ( array( '+370 600 00000', 'Gedimino g. 1', 'Laisv', 'Ring twice.', 'Packed.' ) as $want ) {
			$this->assertStringContainsString( $want, $json );
		}
	}

	public function test_a_customer_comes_as_sync_sends_it() {
		$id       = self::factory()->user->create( array( 'role' => 'customer' ) );
		$customer = new WC_Customer( $id );
		$customer->set_billing_phone( '+55 11 90000-0000' );
		$customer->save();
		$response = $this->record(
			array(
				'kind' => 'customer',
				'id'   => $id,
			)
		);
		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( pirkoo_sync_customer( new WC_Customer( $id ) ), $response->get_data()['record'] );
		$this->assertSame( '+55 11 90000-0000', $response->get_data()['record']['phone'] );
	}

	public function test_unknown_records_and_bad_requests() {
		$admin = self::factory()->user->create( array( 'role' => 'administrator' ) );
		$cases = array(
			array( 404, 'customer', $admin ),
			array( 404, 'order', 999999 ),
			array( 400, 'product', 1 ),
			array( 400, 'order', '7' ),
		);
		foreach ( $cases as $case ) {
			$response = $this->record(
				array(
					'kind' => $case[1],
					'id'   => $case[2],
				)
			);
			$this->assertSame( $case[0], $response->get_status() );
		}
	}

	public function test_relay_runs_it() {
		$order  = wc_create_order();
		$answer = pirkoo_relay_run(
			array(
				'route' => '/record',
				'body'  => array(
					'kind' => 'order',
					'id'   => $order->get_id(),
				),
			)
		);
		$this->assertSame( 200, $answer['status'] );
		$this->assertSame( $order->get_id(), $answer['body']['record']['id'] );
	}
}
