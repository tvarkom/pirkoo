<?php
/**
 * Order and stock changes (includes/orders.php): the app's signed /order and /stock requests.
 *
 * @package Pirkoo
 */

/**
 * Orders and stock.
 */
class Pirkoo_Orders_Test extends Pirkoo_Test_Case {

	const SECRET = 'orders-secret-0123456789-0123456789-abcd';

	public function set_up() {
		parent::set_up();
		$this->connect_store( self::SECRET );
	}

	/**
	 * Sends a signed request and returns the response.
	 *
	 * @param string               $route The route, e.g. "/pirkoo/v1/order".
	 * @param array<string, mixed> $body  The request.
	 * @return WP_REST_Response
	 */
	private function send( $route, array $body ) {
		return $this->rest_post( $route, (string) wp_json_encode( $body ), self::SECRET );
	}

	/**
	 * A simple product that manages its stock.
	 *
	 * @param string $price Its price.
	 * @param int    $stock Its stock quantity.
	 * @return WC_Product_Simple
	 */
	private function product( $price = '10', $stock = 20 ) {
		$product = new WC_Product_Simple();
		$product->set_name( 'Merino scarf' );
		$product->set_regular_price( $price );
		$product->set_manage_stock( true );
		$product->set_stock_quantity( $stock );
		$product->save();
		return $product;
	}

	/**
	 * A processing order of 2 × the product.
	 *
	 * @param WC_Product $product The product.
	 * @return WC_Order
	 */
	private function order( WC_Product $product ) {
		$order = wc_create_order();
		$order->add_product( $product, 2 );
		$order->set_billing_first_name( 'Ana' );
		$order->set_billing_email( 'ana@example.com' );
		$order->calculate_totals();
		$order->set_status( 'processing' );
		$order->save();
		return wc_get_order( $order->get_id() );
	}

	/**
	 * The order's modified time as /sync sends it.
	 *
	 * @param WC_Order $order The order.
	 * @return int
	 */
	private function seen( WC_Order $order ) {
		return pirkoo_sync_time( wc_get_order( $order->get_id() )->get_date_modified() );
	}

	public function test_only_a_signed_request_changes_an_order() {
		$order    = $this->order( $this->product() );
		$response = $this->rest_post(
			'/pirkoo/v1/order',
			(string) wp_json_encode(
				array(
					'action'   => 'status',
					'order_id' => $order->get_id(),
					'status'   => 'completed',
				)
			)
		);
		$this->assertSame( 401, $response->get_status() );
		$this->assertSame( 'processing', wc_get_order( $order->get_id() )->get_status() );
	}

	public function test_status_change_answers_the_synced_order_and_notes_who() {
		$order    = $this->order( $this->product() );
		$response = $this->send(
			'/pirkoo/v1/order',
			array(
				'action'   => 'status',
				'order_id' => $order->get_id(),
				'modified' => $this->seen( $order ),
				'status'   => 'completed',
				'by'       => 'Maria',
			)
		);
		$this->assertSame( 200, $response->get_status() );
		$data = $response->get_data();
		$this->assertSame( 'completed', $data['order']['status'] );
		$this->assertSame( 'completed', wc_get_order( $order->get_id() )->get_status() );
		$notes = wc_get_order_notes( array( 'order_id' => $order->get_id() ) );
		$this->assertStringContainsString( 'in Pirkoo by Maria', $notes[0]->content );

		$bad = $this->send(
			'/pirkoo/v1/order',
			array(
				'action'   => 'status',
				'order_id' => $order->get_id(),
				'modified' => $this->seen( $order ),
				'status'   => 'shipped-to-mars',
			)
		);
		$this->assertSame( 400, $bad->get_status() );
	}

	public function test_a_stale_copy_changes_nothing_and_gets_the_current_order() {
		$order    = $this->order( $this->product() );
		$response = $this->send(
			'/pirkoo/v1/order',
			array(
				'action'   => 'status',
				'order_id' => $order->get_id(),
				'modified' => $this->seen( $order ) - 60,
				'status'   => 'cancelled',
			)
		);
		$this->assertSame( 409, $response->get_status() );
		$data = $response->get_data();
		$this->assertSame( 'processing', $data['data']['order']['status'] );
		$this->assertSame( 'processing', wc_get_order( $order->get_id() )->get_status() );
	}

	public function test_notes_private_and_to_the_shopper() {
		$order   = $this->order( $this->product() );
		$private = $this->send(
			'/pirkoo/v1/order',
			array(
				'action'   => 'note',
				'order_id' => $order->get_id(),
				'modified' => $this->seen( $order ),
				'note'     => 'Called the shopper.',
			)
		);
		$this->assertSame( 200, $private->get_status() );
		$id = $private->get_data()['note_id'];

		$deleted = $this->send(
			'/pirkoo/v1/order',
			array(
				'action'   => 'note_delete',
				'order_id' => $order->get_id(),
				'modified' => $this->seen( $order ),
				'note_id'  => $id,
			)
		);
		$this->assertSame( 200, $deleted->get_status() );
		$this->assertNull( get_comment( $id ) );

		$public = $this->send(
			'/pirkoo/v1/order',
			array(
				'action'   => 'note',
				'order_id' => $order->get_id(),
				'modified' => $this->seen( $order ),
				'note'     => 'Your scarf ships tomorrow.',
				'customer' => true,
			)
		);
		$this->assertSame( 200, $public->get_status() );
		$kept = $this->send(
			'/pirkoo/v1/order',
			array(
				'action'   => 'note_delete',
				'order_id' => $order->get_id(),
				'modified' => $this->seen( $order ),
				'note_id'  => $public->get_data()['note_id'],
			)
		);
		$this->assertSame( 400, $kept->get_status() );
	}

	public function test_items_change_recalculates_totals_and_is_checked_whole() {
		$scarf  = $this->product( '10' );
		$beanie = $this->product( '7' );
		$order  = $this->order( $scarf );
		$lines  = $order->get_items( 'line_item' );
		$line   = reset( $lines );

		$refused = $this->send(
			'/pirkoo/v1/order',
			array(
				'action'   => 'items',
				'order_id' => $order->get_id(),
				'modified' => $this->seen( $order ),
				'set'      => array(
					array(
						'id'       => $line->get_id(),
						'quantity' => 3,
					),
				),
				'add'      => array(
					array(
						'product_id' => 999999,
						'quantity'   => 1,
					),
				),
			)
		);
		$this->assertSame( 400, $refused->get_status() );
		$this->assertSame( 2, (int) wc_get_order( $order->get_id() )->get_item( $line->get_id() )->get_quantity() );

		$response = $this->send(
			'/pirkoo/v1/order',
			array(
				'action'   => 'items',
				'order_id' => $order->get_id(),
				'modified' => $this->seen( $order ),
				'set'      => array(
					array(
						'id'       => $line->get_id(),
						'quantity' => 3,
					),
				),
				'add'      => array(
					array(
						'product_id' => $beanie->get_id(),
						'quantity'   => 1,
					),
				),
			)
		);
		$this->assertSame( 200, $response->get_status() );
		$this->assertEquals( 37, (float) wc_get_order( $order->get_id() )->get_total() );
		$this->assertCount( 2, $response->get_data()['order']['items'] );
	}

	public function test_items_of_a_completed_order_stay_as_they_are() {
		$order = $this->order( $this->product() );
		$order->set_status( 'completed' );
		$order->save();
		$lines    = $order->get_items( 'line_item' );
		$response = $this->send(
			'/pirkoo/v1/order',
			array(
				'action'   => 'items',
				'order_id' => $order->get_id(),
				'modified' => $this->seen( $order ),
				'set'      => array(
					array(
						'id'       => reset( $lines )->get_id(),
						'quantity' => 0,
					),
				),
			)
		);
		$this->assertSame( 400, $response->get_status() );
	}

	public function test_address_change() {
		$order    = $this->order( $this->product() );
		$response = $this->send(
			'/pirkoo/v1/order',
			array(
				'action'   => 'address',
				'order_id' => $order->get_id(),
				'modified' => $this->seen( $order ),
				'shipping' => array(
					'address_1' => 'Gedimino g. 1',
					'city'      => 'Kaunas',
					'country'   => 'LT',
				),
			)
		);
		$this->assertSame( 200, $response->get_status() );
		$order = wc_get_order( $order->get_id() );
		$this->assertSame( 'Kaunas', $order->get_shipping_city() );
		$this->assertSame( 'Ana', $order->get_billing_first_name() );

		$bad = $this->send(
			'/pirkoo/v1/order',
			array(
				'action'   => 'address',
				'order_id' => $order->get_id(),
				'modified' => $this->seen( $order ),
				'billing'  => array( 'password' => 'x' ),
			)
		);
		$this->assertSame( 400, $bad->get_status() );
	}

	public function test_stock_set_adjust_and_expect() {
		$product = $this->product( '10', 20 );
		$seen    = pirkoo_sync_time( wc_get_product( $product->get_id() )->get_date_modified() );

		$set = $this->send(
			'/pirkoo/v1/stock',
			array(
				'product_id' => $product->get_id(),
				'modified'   => $seen,
				'quantity'   => 5,
			)
		);
		$this->assertSame( 200, $set->get_status() );
		$this->assertSame( 5, $set->get_data()['product']['stock_quantity'] );

		$seen   = $set->get_data()['product']['modified'];
		$adjust = $this->send(
			'/pirkoo/v1/stock',
			array(
				'product_id' => $product->get_id(),
				'modified'   => $seen,
				'adjust'     => -2,
			)
		);
		$this->assertSame( 3, $adjust->get_data()['product']['stock_quantity'] );

		// Undo expects the quantity Pirkoo set; a sale since then makes it refuse.
		$undo = $this->send(
			'/pirkoo/v1/stock',
			array(
				'product_id' => $product->get_id(),
				'modified'   => $adjust->get_data()['product']['modified'],
				'quantity'   => 20,
				'expect'     => 4,
			)
		);
		$this->assertSame( 409, $undo->get_status() );
		$this->assertSame( 3, (int) wc_get_product( $product->get_id() )->get_stock_quantity() );
	}

	public function test_stock_status_for_products_that_dont_track_quantity() {
		$product = new WC_Product_Simple();
		$product->set_regular_price( '5' );
		$product->save();
		$response = $this->send(
			'/pirkoo/v1/stock',
			array(
				'product_id'   => $product->get_id(),
				'modified'     => pirkoo_sync_time( wc_get_product( $product->get_id() )->get_date_modified() ),
				'stock_status' => 'outofstock',
			)
		);
		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( 'outofstock', wc_get_product( $product->get_id() )->get_stock_status() );
	}

	public function test_relay_runs_order_changes_and_keeps_a_conflicts_record() {
		$order  = $this->order( $this->product() );
		$result = pirkoo_relay_run(
			array(
				'id'    => 't1',
				'route' => '/order',
				'body'  => array(
					'action'   => 'status',
					'order_id' => $order->get_id(),
					'modified' => 1,
					'status'   => 'completed',
				),
			)
		);
		$this->assertSame( 409, $result['status'] );
		$this->assertSame( 'processing', $result['body']['data']['order']['status'] );
	}
}
