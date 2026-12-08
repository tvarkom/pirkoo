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

	public function test_relay_runs_order_management() {
		$order  = $this->order( $this->product() );
		$result = pirkoo_relay_run(
			array(
				'id'    => 't2',
				'route' => '/orders',
				'body'  => array(
					'action'   => 'payment',
					'order_id' => $order->get_id(),
					'modified' => 1,
					'paid'     => true,
				),
			)
		);
		$this->assertSame( 409, $result['status'] );
		$this->assertSame( 'processing', $result['body']['data']['order']['status'] );
	}

	/**
	 * A coupon for the tests.
	 *
	 * @param string $code   Its code.
	 * @param string $type   Its discount type.
	 * @param string $amount Its amount.
	 * @return WC_Coupon
	 */
	private function coupon( $code = 'SCARF10', $type = 'percent', $amount = '10' ) {
		$coupon = new WC_Coupon();
		$coupon->set_code( $code );
		$coupon->set_discount_type( $type );
		$coupon->set_amount( $amount );
		$coupon->save();
		return $coupon;
	}

	public function test_only_a_signed_request_uses_the_orders_route() {
		$order = $this->order( $this->product() );
		$order->set_date_paid( null );
		$order->save();
		$response = $this->rest_post(
			'/pirkoo/v1/orders',
			(string) wp_json_encode(
				array(
					'action'   => 'payment',
					'order_id' => $order->get_id(),
					'modified' => $this->seen( $order ),
					'paid'     => true,
				)
			)
		);
		$this->assertSame( 401, $response->get_status() );
		$this->assertSame( 0, pirkoo_sync_time( wc_get_order( $order->get_id() )->get_date_paid() ) );
	}

	public function test_coupons_add_and_remove_and_recalculate() {
		$order  = $this->order( $this->product() );
		$coupon = $this->coupon();

		$added = $this->send(
			'/pirkoo/v1/orders',
			array(
				'action'   => 'coupon_add',
				'order_id' => $order->get_id(),
				'modified' => $this->seen( $order ),
				'code'     => $coupon->get_code(),
				'by'       => 'Maria',
			)
		);
		$this->assertSame( 200, $added->get_status() );
		$this->assertEquals( 18, (float) wc_get_order( $order->get_id() )->get_total() );
		$this->assertContains( strtolower( $coupon->get_code() ), array_map( 'strtolower', wc_get_order( $order->get_id() )->get_coupon_codes() ) );
		$notes = wc_get_order_notes( array( 'order_id' => $order->get_id() ) );
		$text  = implode( "\n", wp_list_pluck( $notes, 'content' ) );
		$this->assertStringContainsString( 'Coupon ' . $coupon->get_code() . ' added in Pirkoo by Maria', $text );

		$removed = $this->send(
			'/pirkoo/v1/orders',
			array(
				'action'   => 'coupon_remove',
				'order_id' => $order->get_id(),
				'modified' => $this->seen( $order ),
				'code'     => $coupon->get_code(),
			)
		);
		$this->assertSame( 200, $removed->get_status() );
		$this->assertEquals( 20, (float) wc_get_order( $order->get_id() )->get_total() );
		$this->assertNotContains( strtolower( $coupon->get_code() ), array_map( 'strtolower', wc_get_order( $order->get_id() )->get_coupon_codes() ) );

		$missing = $this->send(
			'/pirkoo/v1/orders',
			array(
				'action'   => 'coupon_add',
				'order_id' => $order->get_id(),
				'modified' => $this->seen( $order ),
				'code'     => 'NOPE',
			)
		);
		$this->assertSame( 404, $missing->get_status() );
	}

	public function test_totals_set_the_shipping_and_recalculate() {
		$order    = $this->order( $this->product() );
		$response = $this->send(
			'/pirkoo/v1/orders',
			array(
				'action'         => 'totals',
				'order_id'       => $order->get_id(),
				'modified'       => $this->seen( $order ),
				'shipping'       => '4.50',
				'shipping_title' => 'Courier',
			)
		);
		$this->assertSame( 200, $response->get_status() );
		$order = wc_get_order( $order->get_id() );
		$this->assertEquals( 4.5, (float) $order->get_shipping_total() );
		$this->assertEquals( 24.5, (float) $order->get_total() );
		$this->assertSame( 'Courier', $order->get_shipping_method() );

		$cleared = $this->send(
			'/pirkoo/v1/orders',
			array(
				'action'   => 'totals',
				'order_id' => $order->get_id(),
				'modified' => $this->seen( $order ),
				'shipping' => '0',
			)
		);
		$this->assertSame( 200, $cleared->get_status() );
		$this->assertEquals( 0, (float) wc_get_order( $order->get_id() )->get_shipping_total() );
		$this->assertEquals( 20, (float) wc_get_order( $order->get_id() )->get_total() );
	}

	public function test_payment_and_fulfillment() {
		$order = $this->order( $this->product() );
		$order->set_status( 'pending' );
		$order->set_date_paid( null );
		$order->save();

		$paid = $this->send(
			'/pirkoo/v1/orders',
			array(
				'action'   => 'payment',
				'order_id' => $order->get_id(),
				'modified' => $this->seen( $order ),
				'paid'     => true,
				'by'       => 'Maria',
			)
		);
		$this->assertSame( 200, $paid->get_status() );
		$order = wc_get_order( $order->get_id() );
		$this->assertNotSame( 0, pirkoo_sync_time( $order->get_date_paid() ) );
		$this->assertSame( 'processing', $order->get_status() );
		$notes = wc_get_order_notes( array( 'order_id' => $order->get_id() ) );
		$text  = implode( "\n", wp_list_pluck( $notes, 'content' ) );
		$this->assertStringContainsString( 'Payment marked paid in Pirkoo by Maria', $text );

		$unpaid = $this->send(
			'/pirkoo/v1/orders',
			array(
				'action'   => 'payment',
				'order_id' => $order->get_id(),
				'modified' => $this->seen( $order ),
				'paid'     => false,
			)
		);
		$this->assertSame( 200, $unpaid->get_status() );
		$this->assertSame( 0, pirkoo_sync_time( wc_get_order( $order->get_id() )->get_date_paid() ) );

		$fulfilled = $this->send(
			'/pirkoo/v1/orders',
			array(
				'action'    => 'fulfillment',
				'order_id'  => $order->get_id(),
				'modified'  => $this->seen( $order ),
				'completed' => true,
			)
		);
		$this->assertSame( 200, $fulfilled->get_status() );
		$order = wc_get_order( $order->get_id() );
		$this->assertSame( 'completed', $order->get_status() );
		$this->assertNotSame( 0, pirkoo_sync_time( $order->get_date_completed() ) );

		$unfulfilled = $this->send(
			'/pirkoo/v1/orders',
			array(
				'action'    => 'fulfillment',
				'order_id'  => $order->get_id(),
				'modified'  => $this->seen( $order ),
				'completed' => false,
			)
		);
		$this->assertSame( 200, $unfulfilled->get_status() );
		$order = wc_get_order( $order->get_id() );
		$this->assertSame( 'processing', $order->get_status() );
		$this->assertSame( 0, pirkoo_sync_time( $order->get_date_completed() ) );
	}

	public function test_refunds_partial_and_full_and_refuse_more() {
		$order = $this->order( $this->product() );

		$partial = $this->send(
			'/pirkoo/v1/orders',
			array(
				'action'   => 'refund',
				'order_id' => $order->get_id(),
				'modified' => $this->seen( $order ),
				'amount'   => '5.00',
				'reason'   => 'One scarf returned',
				'by'       => 'Maria',
			)
		);
		$this->assertSame( 200, $partial->get_status() );
		$order = wc_get_order( $order->get_id() );
		$this->assertEquals( 5, (float) $order->get_total_refunded() );
		$refunds = $order->get_refunds();
		$this->assertCount( 1, $refunds );
		$this->assertSame( 'One scarf returned', $refunds[0]->get_reason() );
		$notes = wc_get_order_notes( array( 'order_id' => $order->get_id() ) );
		$text  = implode( "\n", wp_list_pluck( $notes, 'content' ) );
		$this->assertStringContainsString( 'Refund of 5.00 recorded in Pirkoo by Maria', $text );

		$too_much = $this->send(
			'/pirkoo/v1/orders',
			array(
				'action'   => 'refund',
				'order_id' => $order->get_id(),
				'modified' => $this->seen( $order ),
				'amount'   => '99.00',
			)
		);
		$this->assertSame( 400, $too_much->get_status() );
		$this->assertEquals( 5, (float) wc_get_order( $order->get_id() )->get_total_refunded() );

		$full = $this->send(
			'/pirkoo/v1/orders',
			array(
				'action'   => 'refund',
				'order_id' => $order->get_id(),
				'modified' => $this->seen( $order ),
				'full'     => true,
				'reason'   => 'Everything returned',
			)
		);
		$this->assertSame( 200, $full->get_status() );
		$this->assertEquals( 20, (float) wc_get_order( $order->get_id() )->get_total_refunded() );

		$nothing = $this->send(
			'/pirkoo/v1/orders',
			array(
				'action'   => 'refund',
				'order_id' => $order->get_id(),
				'modified' => $this->seen( $order ),
				'amount'   => '1.00',
				'reason'   => 'Already refunded',
			)
		);
		$this->assertSame( 400, $nothing->get_status() );
		$this->assertSame( 'pirkoo_refund_nothing', $nothing->get_data()['code'] );
	}

	public function test_delete_trash_and_permanent() {
		$order = $this->order( $this->product() );
		$trash = $this->send(
			'/pirkoo/v1/orders',
			array(
				'action'   => 'delete',
				'order_id' => $order->get_id(),
				'modified' => $this->seen( $order ),
				'mode'     => 'trash',
				'by'       => 'Maria',
			)
		);
		$this->assertSame( 200, $trash->get_status() );
		$this->assertTrue( $trash->get_data()['deleted'] );
		$reloaded = wc_get_order( $order->get_id() );
		$this->assertTrue( ! $reloaded || 'trash' === $reloaded->get_status() );

		$second = $this->order( $this->product() );
		$delete = $this->send(
			'/pirkoo/v1/orders',
			array(
				'action'   => 'delete',
				'order_id' => $second->get_id(),
				'modified' => $this->seen( $second ),
				'mode'     => 'delete',
			)
		);
		$this->assertSame( 200, $delete->get_status() );
		$this->assertNull( get_post( $second->get_id() ) );
	}

	public function test_create_a_manual_order_and_leave_nothing_on_failure() {
		$product  = $this->product( '10' );
		$coupon   = $this->coupon( 'WELCOME', 'fixed_cart', '2' );
		$before   = count(
			wc_get_orders(
				array(
					'type'   => 'shop_order',
					'status' => array_keys( wc_get_order_statuses() ),
					'limit'  => -1,
					'return' => 'ids',
				)
			)
		);
		$body     = array(
			'action'         => 'create',
			'by'             => 'Maria',
			'customer'       => array(
				'first_name' => 'Ana',
				'last_name'  => 'R',
				'email'      => 'ana@example.com',
				'phone'      => '+370 600 00000',
				'company'    => 'Scarves',
				'address_1'  => 'Gedimino pr. 1',
				'city'       => 'Vilnius',
				'postcode'   => '01103',
				'country'    => 'LT',
			),
			'items'          => array(
				array(
					'product_id' => $product->get_id(),
					'quantity'   => 2,
				),
			),
			'shipping'       => '4.50',
			'shipping_title' => 'Courier',
			'coupons'        => array( 'WELCOME' ),
			'status'         => 'pending',
			'note'           => 'Call before shipping.',
		);
		$response = $this->send( '/pirkoo/v1/orders', $body );
		$this->assertSame( 200, $response->get_status() );
		$created = wc_get_order( $response->get_data()['order']['id'] );
		$this->assertInstanceOf( WC_Order::class, $created );
		$this->assertSame( 'pending', $created->get_status() );
		$this->assertSame( 'Ana', $created->get_billing_first_name() );
		$this->assertSame( 'Vilnius', $created->get_billing_city() );
		$this->assertSame( 'Vilnius', $created->get_shipping_city() );
		$this->assertEquals( 22.5, (float) $created->get_total() );
		$this->assertEquals( 4.5, (float) $created->get_shipping_total() );
		$this->assertContains( 'welcome', $created->get_coupon_codes() );
		$notes = wc_get_order_notes( array( 'order_id' => $created->get_id() ) );
		$text  = implode( "\n", wp_list_pluck( $notes, 'content' ) );
		$this->assertStringContainsString( 'Order created in Pirkoo by Maria', $text );
		$this->assertStringContainsString( 'Call before shipping.', $text );

		// A coupon that does not exist is refused before an order is made.
		$body['coupons'] = array( 'NOPE' );
		$refused         = $this->send( '/pirkoo/v1/orders', $body );
		$this->assertSame( 404, $refused->get_status() );
		$after = count(
			wc_get_orders(
				array(
					'type'   => 'shop_order',
					'status' => array_keys( wc_get_order_statuses() ),
					'limit'  => -1,
					'return' => 'ids',
				)
			)
		);
		$this->assertSame( $before + 1, $after );
	}

	public function test_orders_route_keeps_the_modified_conflict_check() {
		$order = $this->order( $this->product() );
		$body  = array(
			'action'   => 'totals',
			'order_id' => $order->get_id(),
			'modified' => $this->seen( $order ) - 60,
			'shipping' => '9.00',
		);
		$stale = $this->send( '/pirkoo/v1/orders', $body );
		$this->assertSame( 409, $stale->get_status() );
		$this->assertSame( 'processing', $stale->get_data()['data']['order']['status'] );
		$this->assertEquals( 0, (float) wc_get_order( $order->get_id() )->get_shipping_total() );
	}
}
