<?php
/**
 * Classic menus (includes/menus.php): the app's signed requests.
 *
 * @package Pirkoo
 */

/**
 * Classic menus.
 */
class Pirkoo_Menus_Test extends Pirkoo_Test_Case {

	const SECRET = 'menus-secret-0123456789-0123456789-abcd';

	/**
	 * The menu.
	 *
	 * @var int
	 */
	private $menu;

	/**
	 * Lists sent.
	 *
	 * @var int
	 */
	private $lists = 0;

	/**
	 * A published page.
	 *
	 * @var int
	 */
	private $page;

	public function set_up() {
		parent::set_up();
		$this->connect_store( self::SECRET );
		register_nav_menus( array( 'primary' => 'Primary Menu' ) );
		$this->menu = (int) wp_create_nav_menu( 'Main' );
		set_theme_mod( 'nav_menu_locations', array( 'primary' => $this->menu ) );
		$this->page = self::factory()->post->create(
			array(
				'post_type'   => 'page',
				'post_title'  => 'About us',
				'post_status' => 'publish',
			)
		);
		wp_update_nav_menu_item(
			$this->menu,
			0,
			array(
				'menu-item-title'   => 'Home',
				'menu-item-url'     => 'https://shop.example/',
				'menu-item-type'    => 'custom',
				'menu-item-status'  => 'publish',
				'menu-item-classes' => 'home-link',
			)
		);
		wp_update_nav_menu_item(
			$this->menu,
			0,
			array(
				'menu-item-object-id' => $this->page,
				'menu-item-object'    => 'page',
				'menu-item-type'      => 'post_type',
				'menu-item-status'    => 'publish',
			)
		);
	}

	/**
	 * Sends the app's menu request.
	 *
	 * @param array<string, mixed> $body The request.
	 * @return WP_REST_Response
	 */
	private function send( array $body ) {
		return $this->rest_post( '/pirkoo/v1/menus', (string) wp_json_encode( $body ), self::SECRET );
	}

	/**
	 * The menu as the app lists it.
	 *
	 * @return array<string, mixed>
	 */
	private function listed() {
		// Each list differs (n), as two identical signed requests in a second are a replay.
		++$this->lists;
		$data = $this->send(
			array(
				'action' => 'list',
				'n'      => $this->lists,
			)
		)->get_data();
		foreach ( $data['menus'] as $menu ) {
			if ( $menu['id'] === $this->menu ) {
				return $menu;
			}
		}
		$this->fail( 'menu not listed' );
		return array();
	}

	public function test_only_a_signed_request_reads_menus() {
		$this->assertSame( 401, $this->rest_post( '/pirkoo/v1/menus', '{"action":"list"}' )->get_status() );
	}

	public function test_menus_are_listed_with_items_and_locations() {
		$menu = $this->listed();
		$this->assertSame( 'Main', $menu['name'] );
		$this->assertSame( array( 'Primary Menu' ), $menu['locations'] );
		$this->assertSame( array( 'Home', 'About us' ), wp_list_pluck( $menu['items'], 'title' ) );
		$this->assertSame( 'page', $menu['items'][1]['object'] );
		$this->assertSame( $this->page, $menu['items'][1]['object_id'] );
	}

	public function test_a_save_reorders_renames_nests_adds_and_removes() {
		$menu  = $this->listed();
		$home  = $menu['items'][0]['id'];
		$about = $menu['items'][1]['id'];
		$cat   = self::factory()->term->create(
			array(
				'taxonomy' => 'product_cat',
				'name'     => 'Shoes',
			)
		);

		$response = $this->send(
			array(
				'action' => 'save',
				'menu'   => $this->menu,
				'items'  => array(
					array(
						'key'   => 'a',
						'id'    => $about,
						'title' => 'Who we are',
					),
					array(
						'key'       => 'n',
						'id'        => 0,
						'parent'    => 'a',
						'title'     => 'Shoes',
						'object'    => 'product_cat',
						'object_id' => $cat,
					),
				),
			)
		);
		$this->assertSame( 200, $response->get_status() );
		$items = $response->get_data()['items'];
		$this->assertSame( array( 'Who we are', 'Shoes' ), wp_list_pluck( $items, 'title' ) );
		$this->assertSame( $about, $items[0]['id'] );
		$this->assertSame( $about, $items[1]['parent'] );
		$this->assertSame( 'taxonomy', $items[1]['type'] );
		$this->assertNull( get_post( $home ), 'Home was removed' );
	}

	public function test_kept_items_keep_their_settings() {
		$menu = $this->listed();
		$this->send(
			array(
				'action' => 'save',
				'menu'   => $this->menu,
				'items'  => array(
					array(
						'key'   => 'h',
						'id'    => $menu['items'][0]['id'],
						'title' => 'Start',
					),
				),
			)
		);
		$item = wp_setup_nav_menu_item( get_post( $menu['items'][0]['id'] ) );
		$this->assertSame( 'Start', $item->title );
		$this->assertSame( array( 'home-link' ), array_values( array_filter( (array) $item->classes ) ) );
	}

	public function test_a_refused_save_changes_nothing() {
		$before   = $this->listed();
		$response = $this->send(
			array(
				'action' => 'save',
				'menu'   => $this->menu,
				'items'  => array(
					array(
						'key'   => 'a',
						'id'    => $before['items'][1]['id'],
						'title' => 'Renamed',
					),
					array(
						'key'    => 'x',
						'id'     => 0,
						'title'  => 'Evil',
						'object' => 'custom',
						'url'    => 'javascript:alert(1)',
					),
				),
			)
		);
		$this->assertSame( 400, $response->get_status() );
		$this->assertSame( $before, $this->listed() );

		$draft = self::factory()->post->create(
			array(
				'post_type'   => 'page',
				'post_status' => 'draft',
			)
		);
		foreach ( array(
			array(
				'object'    => 'page',
				'object_id' => $draft,
			),
			array(
				'object'    => 'post',
				'object_id' => $this->page,
			),
			array( 'object' => 'nav_menu_item' ),
		) as $bad ) {
			$item = array_merge(
				array(
					'key'   => 'b',
					'id'    => 0,
					'title' => 'Bad',
				),
				$bad
			);
			$this->assertSame(
				400,
				$this->send(
					array(
						'action' => 'save',
						'menu'   => $this->menu,
						'items'  => array( $item ),
					)
				)->get_status()
			);
		}
		$this->assertSame(
			400,
			$this->send(
				array(
					'action' => 'save',
					'menu'   => $this->menu,
					'items'  => array(
						array(
							'key'    => 'c',
							'parent' => 'z',
							'object' => 'custom',
							'title'  => 'x',
							'url'    => 'https://x.example',
						),
					),
				)
			)->get_status()
		);
		$this->assertSame(
			404,
			$this->send(
				array(
					'action' => 'save',
					'menu'   => 999999,
					'items'  => array(),
				)
			)->get_status()
		);
		$this->assertSame( $before, $this->listed() );
	}

	public function test_a_removed_item_can_be_put_back() {
		$before = $this->listed();
		$this->send(
			array(
				'action' => 'save',
				'menu'   => $this->menu,
				'items'  => array(),
			)
		);
		$this->assertSame( array(), $this->listed()['items'] );
		$items = array();
		foreach ( $before['items'] as $i => $item ) {
			$items[] = array_merge( $item, array( 'key' => 'k' . $i ) );
		}
		$response = $this->send(
			array(
				'action' => 'save',
				'menu'   => $this->menu,
				'items'  => $items,
			)
		);
		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( array( 'Home', 'About us' ), wp_list_pluck( $response->get_data()['items'], 'title' ) );
	}

	public function test_search_finds_published_pages() {
		$data = $this->send(
			array(
				'action' => 'search',
				'kind'   => 'page',
				'query'  => 'About',
			)
		)->get_data();
		$this->assertSame( array( $this->page ), wp_list_pluck( $data['results'], 'object_id' ) );
		$this->assertSame(
			400,
			$this->send(
				array(
					'action' => 'search',
					'kind'   => 'user',
				)
			)->get_status()
		);
	}

	public function test_relay_runs_menus() {
		$out = pirkoo_relay_run(
			array(
				'route' => '/menus',
				'body'  => array( 'action' => 'list' ),
			)
		);
		$this->assertSame( 200, $out['status'] );
	}
}
