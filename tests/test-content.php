<?php
/**
 * Content slots (includes/content.php): the app's signed requests, the shortcode, relay mode.
 *
 * @package Pirkoo
 */

/**
 * Content slots.
 */
class Pirkoo_Content_Test extends Pirkoo_Test_Case {

	const SECRET = 'content-secret-0123456789-0123456789-ab';

	// A 1×1 PNG.
	const PNG = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg==';

	public function set_up() {
		parent::set_up();
		delete_option( PIRKOO_SLOTS_OPTION );
		$this->connect_store( self::SECRET );
	}

	/**
	 * Sends the app's content request.
	 *
	 * @param array<string, mixed> $body The request.
	 * @return WP_REST_Response
	 */
	private function send( array $body ) {
		return $this->rest_post( '/pirkoo/v1/content', (string) wp_json_encode( $body ), self::SECRET );
	}

	public function test_only_a_signed_request_changes_slots() {
		$response = $this->rest_post( '/pirkoo/v1/content', '{"action":"create","name":"hero","type":"text"}' );
		$this->assertSame( 401, $response->get_status() );
		$this->assertSame( array(), pirkoo_slots() );
	}

	public function test_a_text_slot_is_created_set_and_printed_escaped() {
		$response = $this->send(
			array(
				'action' => 'create',
				'name'   => 'welcome-text',
				'label'  => 'Welcome text',
				'type'   => 'text',
			)
		);
		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( '', do_shortcode( '[pirkoo_slot name="welcome-text"]' ) );

		$response = $this->send(
			array(
				'action' => 'set',
				'name'   => 'welcome-text',
				'text'   => "Black Friday<script>alert(1)</script>\nUp to 50% & more",
			)
		);
		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( 'Welcome text', $response->get_data()['label'] );
		$this->assertSame( 'Black Friday<br>' . "\n" . 'Up to 50% &amp; more', do_shortcode( '[pirkoo_slot name="welcome-text"]' ) );
	}

	public function test_names_and_types_are_checked() {
		$this->assertSame(
			400,
			$this->send(
				array(
					'action' => 'create',
					'name'   => 'Bad Name',
					'type'   => 'text',
				)
			)->get_status()
		);
		$this->assertSame(
			400,
			$this->send(
				array(
					'action' => 'create',
					'name'   => 'hero',
					'type'   => 'video',
				)
			)->get_status()
		);
		$this->assertSame(
			400,
			$this->send(
				array(
					'action' => 'drop',
					'name'   => 'hero',
				)
			)->get_status()
		);
		$this->assertSame(
			404,
			$this->send(
				array(
					'action' => 'set',
					'name'   => 'missing',
					'text'   => 'x',
				)
			)->get_status()
		);
		$this->send(
			array(
				'action' => 'create',
				'name'   => 'hero',
				'type'   => 'text',
			)
		);
		$this->assertSame(
			409,
			$this->send(
				array(
					'action' => 'create',
					'name'   => 'hero',
					'type'   => 'image',
				)
			)->get_status()
		);
	}

	public function test_an_image_slot_takes_a_real_image_and_keeps_the_previous_one() {
		$this->send(
			array(
				'action' => 'create',
				'name'   => 'slide-1',
				'type'   => 'image',
			)
		);
		$response = $this->send(
			array(
				'action'   => 'set',
				'name'     => 'slide-1',
				'image'    => self::PNG,
				'filename' => '../../evil.php',
				'alt'      => 'Summer sale',
			)
		);
		$this->assertSame( 200, $response->get_status() );
		$first = $response->get_data()['attachment'];
		$this->assertSame( 'Summer sale', $first['alt'] );
		$this->assertStringEndsWith( '.png', $first['url'] );
		$this->assertStringNotContainsString( '.php', $first['url'] );
		$this->assertSame( 'slide-1', get_post_meta( $first['id'], PIRKOO_SLOT_META, true ) );
		$html = do_shortcode( '[pirkoo_slot name="slide-1"]' );
		$this->assertStringContainsString( 'alt="Summer sale"', $html );
		$this->assertStringContainsString( 'pirkoo-slot-slide-1', $html );

		$second = $this->send(
			array(
				'action' => 'set',
				'name'   => 'slide-1',
				'image'  => self::PNG,
			)
		)->get_data();
		$this->assertNotSame( $first['id'], $second['attachment']['id'] );
		$this->assertSame( $first['id'], $second['previous'] );

		// Undo puts the first image back; it was never deleted.
		$undo = $this->send(
			array(
				'action'     => 'set',
				'name'       => 'slide-1',
				'attachment' => $first['id'],
			)
		)->get_data();
		$this->assertSame( $first['id'], $undo['attachment']['id'] );
		$this->assertSame( $second['attachment']['id'], $undo['previous'] );
	}

	public function test_only_images_pirkoo_added_can_be_put_back() {
		$this->send(
			array(
				'action' => 'create',
				'name'   => 'slide-1',
				'type'   => 'image',
			)
		);
		$other = self::factory()->attachment->create_object( 'other.png', 0, array( 'post_mime_type' => 'image/png' ) );
		$this->assertSame(
			404,
			$this->send(
				array(
					'action'     => 'set',
					'name'       => 'slide-1',
					'attachment' => $other,
				)
			)->get_status()
		);
	}

	public function test_a_file_that_isnt_an_image_is_refused() {
		$this->send(
			array(
				'action' => 'create',
				'name'   => 'slide-1',
				'type'   => 'image',
			)
		);
		$php = base64_encode( '<?php echo "x";' ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- the app's encoding.
		$this->assertSame(
			415,
			$this->send(
				array(
					'action' => 'set',
					'name'   => 'slide-1',
					'image'  => $php,
				)
			)->get_status()
		);
		$this->assertSame(
			400,
			$this->send(
				array(
					'action' => 'set',
					'name'   => 'slide-1',
					'image'  => 'not base64!',
				)
			)->get_status()
		);
		$big = base64_encode( str_repeat( 'a', PIRKOO_SLOT_MAX_BYTES + 1 ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- the app's encoding.
		$this->assertSame(
			413,
			$this->send(
				array(
					'action' => 'set',
					'name'   => 'slide-1',
					'image'  => $big,
				)
			)->get_status()
		);
		$this->assertSame( '', do_shortcode( '[pirkoo_slot name="slide-1"]' ) );
	}

	public function test_rename_and_delete() {
		$this->send(
			array(
				'action' => 'create',
				'name'   => 'hero',
				'type'   => 'text',
			)
		);
		$this->send(
			array(
				'action' => 'set',
				'name'   => 'hero',
				'text'   => 'Hello',
			)
		);
		$data = $this->send(
			array(
				'action'   => 'rename',
				'name'     => 'hero',
				'label'    => 'Top banner',
				'new_name' => 'top-banner',
			)
		)->get_data();
		$this->assertSame( 'top-banner', $data['name'] );
		$this->assertSame( 'Top banner', $data['label'] );
		$this->assertSame( '', do_shortcode( '[pirkoo_slot name="hero"]' ) );
		$this->assertSame( 'Hello', do_shortcode( '[pirkoo_slot name="top-banner"]' ) );

		$this->assertSame(
			200,
			$this->send(
				array(
					'action' => 'delete',
					'name'   => 'top-banner',
				)
			)->get_status()
		);
		$this->assertSame( '', do_shortcode( '[pirkoo_slot name="top-banner"]' ) );
		$this->assertSame( array(), $this->send( array( 'action' => 'list' ) )->get_data()['slots'] );
	}

	public function test_list_answers_every_slot() {
		$this->send(
			array(
				'action' => 'create',
				'name'   => 'a',
				'type'   => 'text',
			)
		);
		$this->send(
			array(
				'action' => 'create',
				'name'   => 'b',
				'type'   => 'image',
			)
		);
		$slots = $this->send( array( 'action' => 'list' ) )->get_data()['slots'];
		$this->assertSame( array( 'a', 'b' ), wp_list_pluck( $slots, 'name' ) );
		$this->assertNull( $slots[1]['attachment'] );
		$this->assertSame( pirkoo_slot_max_bytes(), $this->send( array( 'action' => 'list' ) )->get_data()['max_bytes'] );
	}

	public function test_relay_mode_runs_the_same_route() {
		$result = pirkoo_relay_run(
			array(
				'route' => '/content',
				'body'  => array(
					'action' => 'create',
					'name'   => 'hero',
					'type'   => 'text',
				),
			)
		);
		$this->assertSame( 200, $result['status'] );
		$this->assertArrayHasKey( 'hero', pirkoo_slots() );
	}
}
