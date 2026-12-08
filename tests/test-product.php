<?php
/**
 * Product management (includes/products.php): the app's signed /product requests.
 *
 * @package Pirkoo
 */

/**
 * Products.
 */
class Pirkoo_Product_Test extends Pirkoo_Test_Case {

	const SECRET = 'product-secret-0123456789-0123456789-ab';

	public function set_up() {
		parent::set_up();
		$this->connect_store( self::SECRET );
	}

	/**
	 * Sends a signed /product request and returns the response.
	 *
	 * @param array<string, mixed> $body The request.
	 * @return WP_REST_Response
	 */
	private function send( array $body ) {
		return $this->rest_post( '/pirkoo/v1/product', (string) wp_json_encode( $body ), self::SECRET );
	}

	/**
	 * A product's modified time as /sync sends it.
	 *
	 * @param WC_Product $product The product.
	 * @return int
	 */
	private function seen( WC_Product $product ) {
		return pirkoo_sync_time( wc_get_product( $product->get_id() )->get_date_modified() );
	}

	/**
	 * Creates a simple product in WooCommerce and returns it.
	 *
	 * @return WC_Product
	 */
	private function simple_product() {
		$product = new WC_Product_Simple();
		$product->set_name( 'Merino scarf' );
		$product->set_description( 'Warm.' );
		$product->set_short_description( 'A scarf.' );
		$product->set_sku( 'SCARF-1' );
		$product->set_regular_price( '20.00' );
		$product->set_tax_status( 'taxable' );
		$product->set_manage_stock( true );
		$product->set_stock_quantity( 10 );
		$product->set_stock_status( 'instock' );
		$product->set_backorders( 'no' );
		$product->set_status( 'publish' );
		$product->save();
		return wc_get_product( $product->get_id() );
	}

	/**
	 * Creates a variable product (Size S and M) in WooCommerce and returns it.
	 *
	 * @return WC_Product
	 */
	private function variable_product() {
		$product = new WC_Product_Variable();
		$product->set_name( 'Merino hat' );
		$product->set_status( 'publish' );
		$attribute = new WC_Product_Attribute();
		$attribute->set_id( 0 );
		$attribute->set_name( 'Size' );
		$attribute->set_options( array( 'S', 'M' ) );
		$attribute->set_visible( true );
		$attribute->set_variation( true );
		$product->set_attributes( array( $attribute ) );
		$product->save();
		foreach ( array(
			'S' => array( 'HAT-S', '10.00', 3 ),
			'M' => array( 'HAT-M', '11.00', 4 ),
		) as $size => $row ) {
			$variation = new WC_Product_Variation();
			$variation->set_parent_id( $product->get_id() );
			$variation->set_attributes( array( 'size' => $size ) );
			$variation->set_sku( $row[0] );
			$variation->set_regular_price( $row[1] );
			$variation->set_manage_stock( true );
			$variation->set_stock_quantity( $row[2] );
			$variation->set_stock_status( 'instock' );
			$variation->set_status( 'publish' );
			$variation->save();
		}
		return wc_get_product( $product->get_id() );
	}

	public function test_a_signed_request_is_required() {
		$response = $this->rest_post( '/pirkoo/v1/product', (string) wp_json_encode( array( 'action' => 'options' ) ) );
		$this->assertSame( 401, $response->get_status() );
	}

	public function test_a_product_is_not_created_from_pirkoo() {
		$term = wp_insert_term( 'Scarves', 'product_cat' );
		$this->assertIsArray( $term );
		$response = $this->send(
			array(
				'action'            => 'save',
				'product_id'        => 0,
				'type'              => 'simple',
				'name'              => 'Merino scarf',
				'slug'              => 'merino-scarf',
				'description'       => '<p>Warm.</p>',
				'short_description' => 'A scarf.',
				'sku'               => 'SCARF-1',
				'regular_price'     => '20.00',
				'sale_price'        => '15.50',
				'tax_status'        => 'shipping',
				'tax_class'         => '',
				'manage_stock'      => true,
				'stock_quantity'    => 12,
				'stock_status'      => 'instock',
				'backorders'        => 'notify',
				'status'            => 'publish',
				'categories'        => array( (int) $term['term_id'] ),
				'image_id'          => 0,
				'gallery_ids'       => array(),
				'attributes'        => array(),
			)
		);
		$this->assertSame( 400, $response->get_status() );
		$this->assertSame( 'pirkoo_invalid_product', $response->get_data()['code'] );
		$this->assertSame( 0, wc_get_product_id_by_sku( 'SCARF-1' ) );
		$this->assertNull( get_page_by_path( 'merino-scarf', OBJECT, 'product' ) );
	}

	public function test_a_product_is_read_with_its_fields() {
		$term = wp_insert_term( 'Scarves', 'product_cat' );
		$this->assertIsArray( $term );
		$product = $this->simple_product();
		$product->set_category_ids( array( (int) $term['term_id'] ) );
		$product->set_sale_price( '15.50' );
		$product->set_tax_status( 'shipping' );
		$product->set_backorders( 'notify' );
		$product->set_tag_ids(
			array(
				self::factory()->term->create(
					array(
						'taxonomy' => 'product_tag',
						'name'     => 'Winter',
					)
				),
			)
		);
		$product->save();

		$read = $this->send(
			array(
				'action'     => 'get',
				'product_id' => $product->get_id(),
			)
		);
		$this->assertSame( 200, $read->get_status() );
		$data = $read->get_data()['product'];
		$this->assertSame( 'Merino scarf', $data['name'] );
		$this->assertSame( 'Warm.', $data['description'] );
		$this->assertSame( 'A scarf.', $data['short_description'] );
		$this->assertSame( '15.50', $data['sale_price'] );
		$this->assertSame( 'shipping', $data['tax_status'] );
		$this->assertSame( 10, $data['stock_quantity'] );
		$this->assertSame( array( 'Winter' ), wp_list_pluck( $data['tags'], 'name' ) );
	}

	public function test_an_update_changes_only_the_fields_sent_and_checks_the_time() {
		$product = $this->simple_product();

		$response = $this->send(
			array(
				'action'     => 'save',
				'product_id' => $product->get_id(),
				'modified'   => $this->seen( $product ),
				'name'       => 'Cashmere scarf',
			)
		);
		$this->assertSame( 200, $response->get_status(), (string) wp_json_encode( $response->get_data() ) );
		$product = wc_get_product( $product->get_id() );
		$this->assertSame( 'Cashmere scarf', $product->get_name() );
		$this->assertSame( '20.00', $product->get_regular_price() );

		$stale = $this->send(
			array(
				'action'     => 'save',
				'product_id' => $product->get_id(),
				'modified'   => $this->seen( $product ) - 60,
				'name'       => 'Too old',
			)
		);
		$this->assertSame( 409, $stale->get_status() );
		$this->assertSame( 'Cashmere scarf', $stale->get_data()['data']['product']['name'] );
		$this->assertSame( 'Cashmere scarf', wc_get_product( $product->get_id() )->get_name() );
	}

	public function test_a_variable_product_and_its_variations_are_changed() {
		$product = $this->variable_product();
		$this->assertInstanceOf( WC_Product_Variable::class, $product );
		$this->assertCount( 2, $product->get_children() );

		$variations = array();
		foreach ( $product->get_children() as $child_id ) {
			$child                           = wc_get_product( $child_id );
			$variations[ $child->get_sku() ] = $child;
		}
		$this->assertSame( 3, $variations['HAT-S']->get_stock_quantity() );
		$this->assertSame( '11.00', $variations['HAT-M']->get_regular_price() );
		// WooCommerce stores the custom attribute under the sanitized key but reads it by name.
		$this->assertSame( 'S', $variations['HAT-S']->get_attribute( 'Size' ) );

		// Change both existing variations: one save.
		$response = $this->send(
			array(
				'action'     => 'save',
				'product_id' => $product->get_id(),
				'modified'   => $this->seen( $product ),
				'attributes' => array(
					array(
						'name'      => 'Size',
						'options'   => array( 'S', 'M' ),
						'visible'   => true,
						'variation' => true,
					),
				),
				'variations' => array(
					array(
						'id'             => $variations['HAT-S']->get_id(),
						'attributes'     => array( 'Size' => 'S' ),
						'sku'            => 'HAT-S',
						'regular_price'  => '12.00',
						'sale_price'     => '',
						'manage_stock'   => true,
						'stock_quantity' => 5,
						'stock_status'   => 'instock',
						'status'         => 'publish',
					),
					array(
						'id'             => $variations['HAT-M']->get_id(),
						'attributes'     => array( 'Size' => 'M' ),
						'sku'            => 'HAT-M',
						'regular_price'  => '13.00',
						'sale_price'     => '',
						'manage_stock'   => true,
						'stock_quantity' => 6,
						'stock_status'   => 'instock',
						'status'         => 'publish',
					),
				),
			)
		);
		$this->assertSame( 200, $response->get_status(), (string) wp_json_encode( $response->get_data() ) );
		$product = wc_get_product( $product->get_id() );
		$skus    = array();
		foreach ( $product->get_children() as $child_id ) {
			$child                     = wc_get_product( $child_id );
			$skus[ $child->get_sku() ] = $child;
		}
		$this->assertCount( 2, $skus );
		$this->assertSame( '12.00', $skus['HAT-S']->get_regular_price() );
		$this->assertSame( 5, $skus['HAT-S']->get_stock_quantity() );
		$this->assertSame( '13.00', $skus['HAT-M']->get_regular_price() );
		$this->assertSame( 6, $skus['HAT-M']->get_stock_quantity() );

		$read = $this->send(
			array(
				'action'     => 'get',
				'product_id' => $product->get_id(),
			)
		);
		$this->assertCount( 2, $read->get_data()['product']['variations'] );
		$this->assertSame( 'Size', $read->get_data()['product']['attributes'][0]['name'] );
		$values = array();
		foreach ( $read->get_data()['product']['variations'] as $read_variation ) {
			$values[] = $read_variation['attributes']->Size;
		}
		sort( $values );
		$this->assertSame( array( 'M', 'S' ), $values );
	}

	public function test_a_variation_is_not_added_or_deleted() {
		$product = $this->variable_product();
		$before  = $this->seen( $product );
		$skus    = array();
		foreach ( $product->get_children() as $child_id ) {
			$child                     = wc_get_product( $child_id );
			$skus[ $child->get_sku() ] = $child;
		}

		$added = $this->send(
			array(
				'action'     => 'save',
				'product_id' => $product->get_id(),
				'modified'   => $before,
				'name'       => 'Changed',
				'attributes' => array(
					array(
						'name'      => 'Size',
						'options'   => array( 'S', 'M', 'L' ),
						'visible'   => true,
						'variation' => true,
					),
				),
				'variations' => array(
					array(
						'id'             => 0,
						'attributes'     => array( 'Size' => 'L' ),
						'sku'            => 'HAT-L',
						'regular_price'  => '13.00',
						'sale_price'     => '',
						'manage_stock'   => false,
						'stock_quantity' => null,
						'stock_status'   => 'instock',
						'status'         => 'publish',
					),
				),
			)
		);
		$this->assertSame( 400, $added->get_status() );
		$this->assertSame( 'pirkoo_variation_added', $added->get_data()['code'] );
		$this->assertSame( 0, wc_get_product_id_by_sku( 'HAT-L' ) );
		$this->assertCount( 2, wc_get_product( $product->get_id() )->get_children() );
		$this->assertSame( 'Merino hat', wc_get_product( $product->get_id() )->get_name() );
		$this->assertSame( $before, $this->seen( wc_get_product( $product->get_id() ) ) );

		$deleted = $this->send(
			array(
				'action'     => 'save',
				'product_id' => $product->get_id(),
				'modified'   => $before,
				'name'       => 'Changed',
				'variations' => array(
					array(
						'id'     => $skus['HAT-M']->get_id(),
						'delete' => true,
					),
				),
			)
		);
		$this->assertSame( 400, $deleted->get_status() );
		$this->assertSame( 'pirkoo_variation_deleted', $deleted->get_data()['code'] );
		$this->assertCount( 2, wc_get_product( $product->get_id() )->get_children() );
		$this->assertSame( 'Merino hat', wc_get_product( $product->get_id() )->get_name() );
		$this->assertSame( $before, $this->seen( wc_get_product( $product->get_id() ) ) );
	}

	public function test_a_variation_changed_in_the_store_is_a_conflict() {
		$product  = $this->variable_product();
		$children = $product->get_children();
		$latest   = 0;
		foreach ( $children as $child_id ) {
			$latest = max( $latest, pirkoo_sync_time( wc_get_product( $child_id )->get_date_modified() ) );
		}
		$this->assertGreaterThan( 0, $latest );
		$stale = $this->send(
			array(
				'action'              => 'save',
				'product_id'          => $product->get_id(),
				'modified'            => $this->seen( $product ),
				'variations_count'    => count( $children ),
				'variations_modified' => $latest - 60,
				'variations'          => array(),
			)
		);
		$this->assertSame( 409, $stale->get_status() );
		$this->assertCount( count( $children ), wc_get_product( $product->get_id() )->get_children() );
		$fine = $this->send(
			array(
				'action'              => 'save',
				'product_id'          => $product->get_id(),
				'modified'            => $this->seen( $product ),
				'variations_count'    => count( $children ),
				'variations_modified' => $latest,
				'variations'          => array(),
			)
		);
		$this->assertSame( 200, $fine->get_status(), (string) wp_json_encode( $fine->get_data() ) );
	}

	public function test_an_invalid_variation_leaves_the_product_as_it_was() {
		$product  = $this->variable_product();
		$before   = wc_get_product( $product->get_id() );
		$children = $before->get_children();
		$child_s  = 0;
		$child_m  = 0;
		foreach ( $children as $child_id ) {
			if ( 'HAT-S' === wc_get_product( $child_id )->get_sku() ) {
				$child_s = $child_id;
			}
			if ( 'HAT-M' === wc_get_product( $child_id )->get_sku() ) {
				$child_m = $child_id;
			}
		}
		$this->assertNotEmpty( $child_s );
		$this->assertNotEmpty( $child_m );

		// A value the product doesn't offer.
		$response = $this->send(
			array(
				'action'     => 'save',
				'product_id' => $product->get_id(),
				'modified'   => $this->seen( $product ),
				'attributes' => array(
					array(
						'name'      => 'Size',
						'options'   => array( 'S', 'M' ),
						'visible'   => true,
						'variation' => true,
					),
				),
				'variations' => array(
					array(
						'id'             => $child_s,
						'attributes'     => array( 'Size' => 'XL' ),
						'sku'            => 'HAT-S',
						'regular_price'  => '99.00',
						'sale_price'     => '',
						'manage_stock'   => true,
						'stock_quantity' => 1,
						'stock_status'   => 'instock',
						'status'         => 'publish',
					),
				),
			)
		);
		$this->assertSame( 400, $response->get_status() );
		$after = wc_get_product( $product->get_id() );
		$this->assertSame( '10.00', wc_get_product( $child_s )->get_regular_price() );
		$this->assertSame( $this->seen( $before ), $this->seen( $after ) );
		$this->assertCount( 2, $after->get_children() );

		// Two variations cannot share a combination.
		$duplicate = $this->send(
			array(
				'action'     => 'save',
				'product_id' => $product->get_id(),
				'modified'   => $this->seen( $after ),
				'variations' => array(
					array(
						'id'             => $child_s,
						'attributes'     => array( 'Size' => 'M' ),
						'sku'            => 'HAT-S',
						'regular_price'  => '10.00',
						'sale_price'     => '',
						'manage_stock'   => false,
						'stock_quantity' => null,
						'stock_status'   => 'instock',
						'status'         => 'publish',
					),
				),
			)
		);
		$this->assertSame( 400, $duplicate->get_status() );
		$this->assertSame( 'pirkoo_duplicate_variation', $duplicate->get_data()['code'] );
		$this->assertSame( '10.00', wc_get_product( $child_s )->get_regular_price() );
	}

	public function test_bad_fields_are_refused() {
		$product = $this->simple_product();
		$seen    = $this->seen( $product );
		$cases   = array(
			array(
				'action'     => 'save',
				'product_id' => $product->get_id(),
				'modified'   => $seen,
				'name'       => '',
			),
			array(
				'action'        => 'save',
				'product_id'    => $product->get_id(),
				'modified'      => $seen,
				'name'          => 'Bad price',
				'regular_price' => '1.234',
			),
			array(
				'action'     => 'save',
				'product_id' => $product->get_id(),
				'modified'   => $seen,
				'name'       => 'Bad tax',
				'tax_status' => 'sometimes',
			),
			array(
				'action'     => 'save',
				'product_id' => $product->get_id(),
				'modified'   => $seen,
				'name'       => 'Bad status',
				'status'     => 'trash',
			),
			array(
				'action'     => 'save',
				'product_id' => $product->get_id(),
				'modified'   => $seen,
				'name'       => 'Bad type',
				'type'       => 'grouped',
			),
			array(
				'action'     => 'save',
				'product_id' => $product->get_id(),
				'modified'   => $seen,
				'name'       => 'Bad category',
				'categories' => array( 999999 ),
			),
			array(
				'action'     => 'save',
				'product_id' => $product->get_id(),
				'modified'   => $seen,
				'name'       => 'Bad image',
				'image_id'   => 999999,
			),
			array(
				'action'     => 'save',
				'product_id' => $product->get_id(),
				'modified'   => $seen,
				'name'       => 'Bad attribute',
				'attributes' => array(
					array(
						'name'      => 'pa_missing',
						'options'   => array( 'Red' ),
						'visible'   => true,
						'variation' => true,
					),
				),
			),
		);
		foreach ( $cases as $case ) {
			$response = $this->send( $case );
			$this->assertSame( 400, $response->get_status(), (string) wp_json_encode( $case ) );
		}
		$after = wc_get_product( $product->get_id() );
		$this->assertSame( 'Merino scarf', $after->get_name() );
		$this->assertSame( $seen, $this->seen( $after ) );
	}

	public function test_tags_are_not_created_or_changed() {
		$product  = $this->simple_product();
		$response = $this->send(
			array(
				'action'     => 'save',
				'product_id' => $product->get_id(),
				'modified'   => $this->seen( $product ),
				'tags'       => array( 'Winter', 'wool' ),
			)
		);
		$this->assertSame( 400, $response->get_status() );
		$this->assertSame( 'pirkoo_tags_not_editable', $response->get_data()['code'] );
		$this->assertEmpty( term_exists( 'Winter', 'product_tag' ) );
		$this->assertSame( array(), wc_get_product( $product->get_id() )->get_tag_ids() );
	}

	public function test_delete_is_refused() {
		$product  = $this->simple_product();
		$response = $this->send(
			array(
				'action'     => 'delete',
				'product_id' => $product->get_id(),
				'modified'   => $this->seen( $product ),
			)
		);
		$this->assertSame( 400, $response->get_status() );
		$this->assertSame( 'pirkoo_invalid_product_action', $response->get_data()['code'] );
		$this->assertSame( 'publish', wc_get_product( $product->get_id() )->get_status() );
	}

	public function test_options_and_the_media_library_are_listed() {
		$term = wp_insert_term( 'Hats', 'product_cat' );
		$this->assertIsArray( $term );
		$attribute = wc_create_attribute(
			array(
				'name' => 'Color',
				'slug' => 'color',
				'type' => 'select',
			)
		);
		$this->assertIsInt( $attribute );
		if ( ! taxonomy_exists( 'pa_color' ) ) {
			register_taxonomy( 'pa_color', array( 'product' ), array( 'hierarchical' => false ) );
		}
		wp_insert_term( 'Red', 'pa_color' );

		$attachment = self::factory()->attachment->create_object(
			'photo.jpg',
			0,
			array(
				'post_mime_type' => 'image/jpeg',
				'post_title'     => 'Photo',
				'post_status'    => 'inherit',
			)
		);
		$this->assertIsInt( $attachment );
		update_post_meta( $attachment, '_wp_attached_file', 'photo.jpg' );

		$options = $this->send( array( 'action' => 'options' ) );
		$this->assertSame( 200, $options->get_status() );
		$data = $options->get_data();
		$this->assertContains( 'Hats', wp_list_pluck( $data['categories'], 'name' ) );
		$this->assertContains( 'pa_color', wp_list_pluck( $data['attributes'], 'name' ) );
		foreach ( $data['attributes'] as $item ) {
			if ( 'pa_color' === $item['name'] ) {
				$this->assertContains( 'Red', wp_list_pluck( $item['terms'], 'label' ) );
			}
		}

		$media = $this->send(
			array(
				'action' => 'media',
				'search' => 'Photo',
				'page'   => 1,
			)
		);
		$this->assertSame( 200, $media->get_status() );
		$this->assertContains( $attachment, wp_list_pluck( $media->get_data()['items'], 'id' ) );
	}

	public function test_a_product_the_form_does_not_edit_is_not_found() {
		$product = new WC_Product_Grouped();
		$product->set_name( 'A group' );
		$product->save();
		$response = $this->send(
			array(
				'action'     => 'get',
				'product_id' => $product->get_id(),
			)
		);
		$this->assertSame( 404, $response->get_status() );
	}
}
