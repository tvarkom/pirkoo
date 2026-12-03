<?php
/**
 * Restores (includes/restore.php, includes/restore-site.php, includes/restore-full.php): part
 * "data" adds back only what's missing; parts "setup" and "content" put back what changed, all or
 * some; part "site" swaps every table in and writes the files that differ.
 *
 * @package Pirkoo
 */

/**
 * Restores.
 */
class Pirkoo_Restore_Test extends Pirkoo_Test_Case {

	const SECRET = 'restore-secret-0123456789-0123456789-abc';

	/**
	 * The store's key.
	 *
	 * @var string
	 */
	private $key;

	/**
	 * The fake bucket, by object name, in upload order.
	 *
	 * @var array<string, string>
	 */
	private $bucket = array();

	/**
	 * What the fake app was told.
	 *
	 * @var array<int, array<string, mixed>>
	 */
	private $told = array();

	public function set_up() {
		parent::set_up();
		$this->connect_store( self::SECRET );
		$this->key    = random_bytes( 32 );
		$this->bucket = array();
		$this->told   = array();
		add_filter( 'pre_http_request', array( $this, 'fake_app' ), 0, 3 );
	}

	public function tear_down() {
		remove_filter( 'pre_http_request', array( $this, 'fake_app' ), 0 );
		delete_option( PIRKOO_BACKUP_JOB );
		delete_option( PIRKOO_RESTORE_JOB );
		pirkoo_restore_drop();
		parent::tear_down();
	}

	/**
	 * The app's backup and restore API, and the bucket.
	 *
	 * @param false|array|WP_Error $pre  Short-circuit value.
	 * @param array                $args Request arguments.
	 * @param string               $url  Request URL.
	 * @return false|array
	 */
	public function fake_app( $pre, $args, $url ) {
		$path   = (string) wp_parse_url( $url, PHP_URL_PATH );
		$answer = null;
		if ( 0 === strpos( $path, '/bucket/' ) ) {
			$name = substr( $path, strlen( '/bucket/' ) );
			if ( isset( $args['method'] ) && 'PUT' === $args['method'] ) {
				$this->bucket[ $name ] = $args['body'];
				$answer                = '';
			} else {
				$answer = $this->bucket[ $name ];
			}
		} elseif ( 0 === strpos( $path, '/api/stores/backup/' ) ) {
			$body = json_decode( $args['body'], true );
			switch ( substr( $path, strlen( '/api/stores/backup/' ) ) ) {
				case 'job':
					$answer = array( 'key' => base64_encode( $this->key ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode
					break;
				case 'restore/job':
					$objects = array();
					foreach ( array_keys( $this->bucket ) as $name ) {
						$objects[] = array(
							'name' => $name,
							'url'  => 'https://app.pirkoo.com/bucket/' . $name,
						);
					}
					$answer = array(
						'key'     => base64_encode( $this->key ), // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode
						'objects' => $objects,
					);
					break;
				case 'restore/blobs':
					$urls = array();
					foreach ( $body['blobs'] as $blob ) {
						$urls[ $blob ] = 'https://app.pirkoo.com/bucket/blobs/' . $blob;
					}
					$answer = array(
						'key'  => base64_encode( $this->key ), // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode
						'urls' => $urls,
					);
					break;
				case 'upload':
					$answer = array( 'url' => 'https://app.pirkoo.com/bucket/' . $body['name'] . '?X-Amz-Signature=x' );
					break;
				default:
					$this->told[] = $body + array( 'call' => substr( $path, strlen( '/api/stores/backup/' ) ) );
					$answer       = array( 'ok' => true );
			}
		} else {
			return $pre;
		}
		return array(
			'headers'  => array(),
			'body'     => is_array( $answer ) ? wp_json_encode( $answer ) : $answer,
			'response' => array(
				'code'    => 200,
				'message' => '',
			),
			'cookies'  => array(),
			'filename' => null,
		);
	}

	/**
	 * Backs the site up into the fake bucket.
	 *
	 * @return void
	 */
	private function back_up() {
		pirkoo_backup_start( 1 );
		for ( $i = 0; $i < 200; $i++ ) {
			if ( false === get_option( PIRKOO_BACKUP_JOB ) ) {
				break;
			}
			pirkoo_backup_step( 1 );
		}
		$this->assertFalse( get_option( PIRKOO_BACKUP_JOB ), 'the backup ended' );
	}

	/**
	 * Sends a signed /backup request.
	 *
	 * @param array<string, mixed> $body The request.
	 * @return WP_REST_Response
	 */
	private function send( array $body ) {
		return $this->rest_post( '/pirkoo/v1/backup', (string) wp_json_encode( $body ), self::SECRET );
	}

	/**
	 * Asks for a data restore.
	 *
	 * @param int $id The restore.
	 * @return WP_REST_Response
	 */
	private function prepare( $id ) {
		return $this->send(
			array(
				'action'     => 'restore_prepare',
				'restore_id' => $id,
				'part'       => 'data',
			)
		);
	}

	/**
	 * Confirms a restore.
	 *
	 * @param int  $id    The restore.
	 * @param bool $stock Whether to put stock back.
	 * @return WP_REST_Response
	 */
	private function apply( $id, $stock ) {
		return $this->send(
			array(
				'action'     => 'restore_apply',
				'restore_id' => $id,
				'stock'      => $stock,
			)
		);
	}

	/**
	 * Cancels a restore.
	 *
	 * @param int $id The restore.
	 * @return WP_REST_Response
	 */
	private function cancel( $id ) {
		return $this->send(
			array(
				'action'     => 'restore_cancel',
				'restore_id' => $id,
			)
		);
	}

	/**
	 * Asks for a restore of a part.
	 *
	 * @param int    $id   The restore.
	 * @param string $part The part.
	 * @return WP_REST_Response
	 */
	private function prepare_part( $id, $part ) {
		return $this->send(
			array(
				'action'     => 'restore_prepare',
				'restore_id' => $id,
				'part'       => $part,
			)
		);
	}

	/**
	 * Confirms a setup or content restore of some items, or all.
	 *
	 * @param int      $id    The restore.
	 * @param string[] $items The items' keys (empty: all).
	 * @return WP_REST_Response
	 */
	private function apply_items( $id, array $items ) {
		return $this->send(
			array(
				'action'     => 'restore_apply',
				'restore_id' => $id,
				'all'        => array() === $items,
				'items'      => $items,
			)
		);
	}

	/**
	 * The preview the fake app was sent last, its items by key.
	 *
	 * @return array<string, mixed>
	 */
	private function preview_items() {
		$told = end( $this->told );
		$this->assertSame( 'restore/preview', $told['call'] );
		$items = array();
		foreach ( $told['preview']['items'] as $item ) {
			$items[ $item['key'] ] = $item;
		}
		return $items;
	}

	/**
	 * Runs the restore's steps until it waits (ready) or ends.
	 *
	 * @param int $id The restore.
	 * @return void
	 */
	private function run_restore( $id ) {
		for ( $i = 0; $i < 50; $i++ ) {
			$job = get_option( PIRKOO_RESTORE_JOB );
			if ( ! is_array( $job ) || 'ready' === $job['phase'] ) {
				return;
			}
			pirkoo_restore_step( $id );
		}
	}

	public function test_decrypt_reads_the_backups_frames() {
		$plain = random_bytes( PIRKOO_BACKUP_FRAME + 5 );
		$body  = pirkoo_backup_encrypt( $plain, $this->key, 'db/x.0.sql.gz' );
		$this->assertSame( $plain, pirkoo_restore_decrypt( $body, $this->key, 'db/x.0.sql.gz' ) );
		$this->assertFalse( pirkoo_restore_decrypt( $body, $this->key, 'db/y.0.sql.gz' ), 'another name' );
		$this->assertFalse( pirkoo_restore_decrypt( substr( $body, 0, -1 ), $this->key, 'db/x.0.sql.gz' ), 'cut short' );
	}

	public function test_import_loads_only_the_backups_statements_into_temporary_tables() {
		global $wpdb;
		$sql = "DROP TABLE IF EXISTS `{$wpdb->posts}`;\nCREATE TABLE `{$wpdb->posts}` (\n  `ID` bigint(20) unsigned NOT NULL,\n  `post_title` text,\n  PRIMARY KEY (`ID`)\n);\n"
			. "INSERT INTO `{$wpdb->posts}` (`ID`, `post_title`) VALUES\n('1', 'a;'),\n('2', 'b');\nDELETE FROM `{$wpdb->posts}`;\nINSERT INTO `{$wpdb->options}` (`option_name`) VALUES\n('x');\n";

		$live = (int) $wpdb->get_var( "SELECT count(*) FROM {$wpdb->posts}" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$this->assertTrue( pirkoo_restore_import( $sql, array( 'posts' ) ) );
		$this->assertSame( '2', $wpdb->get_var( 'SELECT count(*) FROM pirkoo_restore_posts' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$this->assertSame( $live, (int) $wpdb->get_var( "SELECT count(*) FROM {$wpdb->posts}" ), 'the live table is untouched' ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$this->assertFalse( pirkoo_restore_has( 'pirkoo_restore_options' ) );
	}

	public function test_data_restore_adds_back_only_whats_missing() {
		$product = new WC_Product_Simple();
		$product->set_name( 'Scarf' );
		$product->set_regular_price( '10' );
		$product->set_manage_stock( true );
		$product->set_stock_quantity( 20 );
		$product->save();
		$kept = wc_create_order();
		$kept->add_product( $product, 1 );
		$kept->set_status( 'processing' );
		$kept->save();
		$lost = wc_create_order();
		$lost->add_product( $product, 2 );
		$lost->set_billing_email( 'lost@example.com' );
		$lost->calculate_totals();
		$lost->set_status( 'completed' );
		$lost->save();
		$lost->add_order_note( 'Shipped.' );
		$coupon = new WC_Coupon();
		$coupon->set_code( 'gone10' );
		$coupon->set_amount( 10 );
		$coupon->save();
		$customer = self::factory()->user->create(
			array(
				'role'       => 'customer',
				'user_login' => 'ana',
				'user_email' => 'ana@example.com',
			)
		);
		$admin    = self::factory()->user->create( array( 'role' => 'administrator' ) );
		$lost_id  = $lost->get_id();
		$this->back_up();

		// Since the backup: an order, a coupon, a customer and an admin deleted; the kept order changed; stock sold.
		wc_get_order( $lost_id )->delete( true );
		wp_delete_post( $coupon->get_id(), true );
		require_once ABSPATH . 'wp-admin/includes/user.php';
		wp_delete_user( $customer );
		wp_delete_user( $admin );
		$kept = wc_get_order( $kept->get_id() );
		$kept->set_status( 'on-hold' );
		$kept->save();
		wc_update_product_stock( $product->get_id(), 5, 'set' );
		$this->assertFalse( wc_get_order( $lost_id ) );

		$this->assertSame( 200, $this->prepare( 4 )->get_status() );
		$this->run_restore( 4 );
		$preview = end( $this->told );
		$this->assertSame( 'restore/preview', $preview['call'] );
		$this->assertSame( 1, $preview['preview']['orders'] );
		$this->assertSame( 1, $preview['preview']['coupons'] );
		$this->assertSame( 1, $preview['preview']['customers'], 'the customer, not the admin' );
		$this->assertSame( 1, $preview['preview']['stock'] );
		$this->assertFalse( wc_get_order( $lost_id ), 'nothing changes before the confirmation' );

		$this->assertSame( 200, $this->apply( 4, false )->get_status() );
		$this->run_restore( 4 );
		$done = end( $this->told );
		$this->assertSame( 'restore/done', $done['call'] );
		$this->assertTrue( $done['ok'] );
		$this->assertFalse( get_option( PIRKOO_RESTORE_JOB ) );
		$this->assertFalse( pirkoo_restore_has( 'pirkoo_restore_posts' ), 'temporary tables dropped' );

		wp_cache_flush();
		$back = wc_get_order( $lost_id );
		$this->assertInstanceOf( WC_Order::class, $back );
		$this->assertSame( 'completed', $back->get_status() );
		$this->assertSame( 'lost@example.com', $back->get_billing_email() );
		$this->assertCount( 1, $back->get_items() );
		$this->assertNotEmpty( wc_get_order_notes( array( 'order_id' => $lost_id ) ) );
		$this->assertSame( 'on-hold', wc_get_order( $kept->get_id() )->get_status(), 'an existing order is never overwritten' );
		$this->assertSame( 'gone10', ( new WC_Coupon( $coupon->get_id() ) )->get_code() );
		$this->assertSame( 'ana@example.com', get_userdata( $customer )->user_email );
		$this->assertFalse( get_userdata( $admin ), 'only customers come back' );
		$this->assertSame( 5, wc_get_product( $product->get_id() )->get_stock_quantity(), 'stock stays unless asked' );
	}

	public function test_stock_comes_back_when_asked_and_cancel_drops_everything() {
		$product = new WC_Product_Simple();
		$product->set_regular_price( '10' );
		$product->set_manage_stock( true );
		$product->set_stock_quantity( 20 );
		$product->save();
		$this->back_up();
		wc_update_product_stock( $product->get_id(), 5, 'set' );

		$this->prepare( 5 );
		$this->run_restore( 5 );
		$this->cancel( 5 );
		$this->assertFalse( get_option( PIRKOO_RESTORE_JOB ) );
		$this->assertFalse( pirkoo_restore_has( 'pirkoo_restore_postmeta' ) );
		$this->assertSame( 409, $this->apply( 5, false )->get_status() );

		$this->prepare( 6 );
		$this->run_restore( 6 );
		$this->apply( 6, true );
		$this->run_restore( 6 );
		wp_cache_flush();
		$this->assertSame( 20, wc_get_product( $product->get_id() )->get_stock_quantity() );
	}

	public function test_setup_restore_shows_what_differs_and_puts_back_what_was_picked() {
		global $wpdb;
		update_option( 'blogname', 'Before' );
		update_option( 'woocommerce_currency', 'EUR' );
		update_option(
			'woocommerce_fakepay_settings',
			array(
				'enabled' => 'yes',
				'title'   => 'Card',
				'api_key' => 'sk_live_backup',
			)
		);
		$wpdb->insert(
			$wpdb->prefix . 'woocommerce_tax_rates',
			array(
				'tax_rate_country' => 'DE',
				'tax_rate'         => '19.0000',
				'tax_rate_name'    => 'MwSt',
			)
		);
		$this->back_up();
		update_option( 'blogname', 'After' );
		update_option( 'woocommerce_currency', 'USD' );
		update_option(
			'woocommerce_fakepay_settings',
			array(
				'enabled' => 'yes',
				'title'   => 'Pay by card',
				'api_key' => 'sk_live_now',
			)
		);
		$wpdb->query( "DELETE FROM {$wpdb->prefix}woocommerce_tax_rates" );
		update_option( 'pirkoo_restore_test_new', 'kept' );

		$this->prepare_part( 7, 'setup' );
		$this->run_restore( 7 );
		$items    = $this->preview_items();
		$blogname = $items['option:blogname']['changes'][0];
		$this->assertSame( array( 'After', 'Before' ), array( $blogname['now'], $blogname['backup'] ) );
		$gateway = array_column( $items['option:woocommerce_fakepay_settings']['changes'], null, 'name' );
		$this->assertSame( 'Card', $gateway['title']['backup'] );
		$this->assertSame( '•••', $gateway['api_key']['backup'], 'secrets are never sent' );
		$this->assertStringNotContainsString( 'sk_live', wp_json_encode( $this->told ) );
		$this->assertArrayHasKey( 'tax', $items );
		$this->assertArrayNotHasKey( 'option:siteurl', $items );
		$this->assertArrayNotHasKey( 'option:pirkoo_restore_test_new', $items, 'settings added since are not listed' );
		$this->assertSame( 'After', get_option( 'blogname' ), 'nothing changes before the confirmation' );

		$this->apply_items( 7, array( 'option:blogname', 'tax' ) );
		$this->run_restore( 7 );
		$done = end( $this->told );
		$this->assertSame( 'restore/done', $done['call'] );
		$this->assertSame( 2, $done['counts']['settings'] );
		wp_cache_flush();
		$this->assertSame( 'Before', get_option( 'blogname' ) );
		$this->assertSame( 'USD', get_option( 'woocommerce_currency' ), 'only what was picked' );
		$this->assertSame( '1', $wpdb->get_var( "SELECT count(*) FROM {$wpdb->prefix}woocommerce_tax_rates" ) );

		$this->prepare_part( 8, 'setup' );
		$this->run_restore( 8 );
		$this->apply_items( 8, array() );
		$this->run_restore( 8 );
		wp_cache_flush();
		$this->assertSame( 'EUR', get_option( 'woocommerce_currency' ) );
		$this->assertSame( 'sk_live_backup', get_option( 'woocommerce_fakepay_settings' )['api_key'] );
		$this->assertSame( 'kept', get_option( 'pirkoo_restore_test_new' ) );
	}

	public function test_content_restore_puts_back_one_item_or_all_and_keeps_new_ones() {
		$page    = self::factory()->post->create(
			array(
				'post_type'  => 'page',
				'post_title' => 'About',
			)
		);
		$term    = wp_insert_term( 'Hats', 'product_cat' );
		$product = new WC_Product_Simple();
		$product->set_name( 'Bowler' );
		$product->set_regular_price( '30' );
		$product->set_sku( 'BOWL' );
		$product->set_category_ids( array( $term['term_id'] ) );
		$product->set_manage_stock( true );
		$product->set_stock_quantity( 4 );
		$product->save();
		$menu = wp_create_nav_menu( 'Main' );
		wp_update_nav_menu_item(
			$menu,
			0,
			array(
				'menu-item-title'  => 'Home',
				'menu-item-url'    => 'https://example.com/',
				'menu-item-status' => 'publish',
			)
		);
		$this->back_up();

		wp_update_post(
			array(
				'ID'         => $page,
				'post_title' => 'About us',
			)
		);
		wc_update_product_stock( $product->get_id(), 1, 'set' );
		wp_delete_post( $product->get_id(), true );
		wp_delete_term( $term['term_id'], 'product_cat' );
		$extra = wp_update_nav_menu_item(
			$menu,
			0,
			array(
				'menu-item-title'  => 'Sale',
				'menu-item-url'    => 'https://example.com/sale',
				'menu-item-status' => 'publish',
			)
		);
		$new   = self::factory()->post->create( array( 'post_type' => 'page' ) );
		$tt    = (int) $term['term_taxonomy_id'];
		$mtt   = (int) wp_get_nav_menu_object( $menu )->term_taxonomy_id;

		$this->prepare_part( 9, 'content' );
		$this->run_restore( 9 );
		$items   = $this->preview_items();
		$preview = end( $this->told )['preview'];
		$this->assertSame( 'changed', $items[ 'post:' . $page ]['state'] );
		$this->assertSame( 'deleted', $items[ 'post:' . $product->get_id() ]['state'] );
		$this->assertSame( 'product', $items[ 'post:' . $product->get_id() ]['type'] );
		$this->assertSame( 'deleted', $items[ 'term:' . $tt ]['state'] );
		$this->assertSame( 'changed', $items[ 'menu:' . $mtt ]['state'] );
		$this->assertSame( 1, $preview['created'] );
		$this->assertArrayNotHasKey( 'post:' . $new, $items );

		$this->apply_items( 9, array( 'post:' . $product->get_id() ) );
		$this->run_restore( 9 );
		$this->assertSame( 1, end( $this->told )['counts']['items'] );
		wp_cache_flush();
		$back = wc_get_product( $product->get_id() );
		$this->assertInstanceOf( WC_Product::class, $back );
		$this->assertSame( 'BOWL', $back->get_sku() );
		$this->assertSame( 4, $back->get_stock_quantity(), 'a lost product comes back whole' );
		$this->assertSame( (string) $product->get_id(), (string) wc_get_product_id_by_sku( 'BOWL' ), 'its lookup row is back' );
		$this->assertSame( 'About us', get_post( $page )->post_title, 'only what was picked' );
		$this->assertTrue( term_exists( 'Hats', 'product_cat' ) > 0, 'the term it uses comes back with it' );

		$this->prepare_part( 10, 'content' );
		$this->run_restore( 10 );
		$this->apply_items( 10, array() );
		$this->run_restore( 10 );
		wp_cache_flush();
		$this->assertSame( 'About', get_post( $page )->post_title );
		$this->assertNull( get_post( $extra ), 'the menu is as it was' );
		$this->assertCount( 1, wp_get_nav_menu_items( $menu ) );
		$this->assertInstanceOf( WP_Post::class, get_post( $new ), 'content created since is kept' );
		$this->assertFalse( pirkoo_restore_has( 'pirkoo_restore_fp' ), 'temporary tables dropped' );
	}

	/**
	 * Puts an object in the fake bucket as the backup would.
	 *
	 * @param string $name  The object's name.
	 * @param string $plain Its contents.
	 * @return void
	 */
	private function put( $name, $plain ) {
		$job = array(
			'id'    => 1,
			'bytes' => 0,
		);
		$this->assertTrue( pirkoo_backup_upload( $job, $name, $plain, $this->key ) );
	}

	/**
	 * A table's dump as the backup writes it.
	 *
	 * @param string $table  The table.
	 * @param string $create Its columns.
	 * @param string $values Its rows.
	 * @return string
	 */
	private function dump( $table, $create, $values ) {
		return "DROP TABLE IF EXISTS `{$table}`;\nCREATE TABLE `{$table}` ({$create});\nINSERT INTO `{$table}` VALUES\n{$values};\n";
	}

	public function test_full_restore_swaps_the_tables_in_and_writes_the_files_that_differ() {
		global $wpdb;
		// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.WP.AlternativeFunctions -- the test's own tables and files.
		$dir    = get_temp_dir() . 'pirkoo-full-' . wp_generate_password( 8, false );
		$own    = 'wp-content/plugins/' . basename( dirname( PIRKOO_FILE ) );
		$roots  = function () use ( $dir ) {
			return array(
				'wp-config.php' => $dir . '/wp-config.php',
				'wp-content'    => $dir . '/wp-content',
			);
		};
		$prefix = function () {
			return 'pkt_';
		};
		add_filter( 'pirkoo_backup_file_roots', $roots );
		add_filter( 'pirkoo_restore_site_prefix', $prefix );
		// RENAME TABLE doesn't see temporary tables: this test's tables are real ones (each CREATE
		// commits the test's transaction so far; the end puts back what it changed).
		remove_filter( 'query', array( $this, '_create_temporary_tables' ) );
		remove_filter( 'query', array( $this, '_drop_temporary_tables' ) );
		try {
			$this->full_restore( $dir, $own );
		} finally {
			foreach ( array( 'pkt_options', 'pkt_things', 'pkt_extra', 'pkt_actionscheduler_actions' ) as $table ) {
				$wpdb->query( "DROP TABLE IF EXISTS {$table}" );
			}
			pirkoo_full_drop( array( 'options', 'things' ) );
			delete_option( PIRKOO_RESTORE_JOB );
			delete_option( PIRKOO_OPTION );
			$wpdb->query( 'COMMIT' );
			add_filter( 'query', array( $this, '_create_temporary_tables' ) );
			add_filter( 'query', array( $this, '_drop_temporary_tables' ) );
			remove_filter( 'pirkoo_backup_file_roots', $roots );
			remove_filter( 'pirkoo_restore_site_prefix', $prefix );
			if ( is_dir( $dir ) ) {
				$it = new RecursiveIteratorIterator( new RecursiveDirectoryIterator( $dir, FilesystemIterator::SKIP_DOTS ), RecursiveIteratorIterator::CHILD_FIRST );
				foreach ( $it as $f ) {
					$f->isDir() ? rmdir( $f->getPathname() ) : unlink( $f->getPathname() );
				}
				rmdir( $dir );
			}
		}
		// phpcs:enable
	}

	/**
	 * The full restore test's body, on real tables pkt_* and files in $dir.
	 *
	 * @param string $dir The site's folder for the test.
	 * @param string $own Pirkoo's own folder, by its name in the backup.
	 * @return void
	 */
	private function full_restore( $dir, $own ) {
		global $wpdb;
		// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.WP.AlternativeFunctions, WordPress.DB.DirectDatabaseQuery.SchemaChange -- the test's own tables and files.

		$options = 'option_id bigint unsigned NOT NULL AUTO_INCREMENT, option_name varchar(191) NOT NULL, option_value longtext NOT NULL, autoload varchar(20) NOT NULL DEFAULT \'yes\', PRIMARY KEY (option_id), UNIQUE KEY option_name (option_name)';
		$active  = serialize( array( 'woocommerce/woocommerce.php' ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize
		$wpdb->query( "CREATE TABLE pkt_options ({$options})" );
		$wpdb->query( $wpdb->prepare( "INSERT INTO pkt_options (option_name, option_value) VALUES ('siteurl', 'https://live.example'), ('blogname', 'Live'), ('pirkoo', 'live-settings'), ('active_plugins', %s)", $active ) );
		$wpdb->query( 'CREATE TABLE pkt_things (id int NOT NULL, v text, PRIMARY KEY (id))' );
		$wpdb->query( "INSERT INTO pkt_things VALUES (1, 'changed'), (3, 'new since')" );
		$wpdb->query( 'CREATE TABLE pkt_extra (id int NOT NULL)' );
		$wpdb->query( 'CREATE TABLE pkt_actionscheduler_actions (id int NOT NULL)' );
		$wpdb->query( 'INSERT INTO pkt_actionscheduler_actions VALUES (7)' );

		$this->put( 'db/pkt_options.0.sql.gz', $this->dump( 'pkt_options', $options, $wpdb->prepare( "('1', 'siteurl', 'https://old.example', 'yes'),\n('2', 'blogname', 'Backup', 'yes'),\n('3', 'pirkoo', 'old-settings', 'yes'),\n('4', 'active_plugins', %s, 'yes')", $active ) ) );
		$this->put( 'db/pkt_things.0.sql.gz', $this->dump( 'pkt_things', 'id int NOT NULL, v text, PRIMARY KEY (id)', "('1', 'a'),\n('2', 'b')" ) );
		$this->put( 'db/pkt_actionscheduler_actions.0.sql.gz', $this->dump( 'pkt_actionscheduler_actions', 'id int NOT NULL', "('99')" ) );

		wp_mkdir_p( $dir . '/' . $own );
		file_put_contents( $dir . '/wp-content/a.txt', 'old' );
		file_put_contents( $dir . '/wp-content/same.txt', 'same' );
		touch( $dir . '/wp-content/same.txt', 1600000000 );
		file_put_contents( $dir . '/wp-content/added.txt', 'added since' );
		file_put_contents( $dir . '/wp-config.php', 'live config' );
		file_put_contents( $dir . '/' . $own . '/x.php', 'live plugin' );

		$pack  = 'helloworldsameold configold plugin'; // a.txt, sub/b.txt, same.txt, wp-config.php, x.php.
		$blobs = array(
			'pack' => str_repeat( 'a1', 32 ),
			'abc'  => str_repeat( 'b2', 32 ),
			'def'  => str_repeat( 'c3', 32 ),
		);
		$this->put( 'blobs/' . $blobs['pack'], $pack );
		$this->put( 'blobs/' . $blobs['abc'], 'abc' );
		$this->put( 'blobs/' . $blobs['def'], 'def' );
		$file  = function ( $p, $content, $m, array $c ) {
			return wp_json_encode(
				array(
					'p' => $p,
					's' => strlen( $content ),
					'm' => $m,
					'h' => hash_hmac( 'sha256', $content, $this->key ),
					'c' => $c,
				)
			) . "\n";
		};
		$p     = $blobs['pack'];
		$lines = $file( 'wp-config.php', 'old config', 1700000000, array( array( $p, 14, 10 ) ) )
			. $file( 'wp-content/a.txt', 'hello', 1700000000, array( array( $p, 0, 5 ) ) )
			. $file( 'wp-content/big.bin', 'abcdef', 1700000000, array( array( $blobs['abc'], 0, 3 ), array( $blobs['def'], 0, 3 ) ) )
			. $file( $own . '/x.php', 'old plugin', 1700000000, array( array( $p, 24, 10 ) ) )
			. $file( 'wp-content/same.txt', 'same', 1600000000, array( array( $p, 10, 4 ) ) )
			. $file( 'wp-content/sub/b.txt', 'world', 1700000000, array( array( $p, 5, 5 ) ) );
		$this->put( 'files/manifest.0.json.gz', $lines );

		$this->assertSame( 200, $this->prepare_part( 9, 'site' )->get_status() );
		$this->run_restore( 9 );
		$told = end( $this->told );
		$this->assertSame( 'restore/preview', $told['call'] );
		$this->assertSame(
			array(
				'tables' => 2,
				'files'  => 6,
				'write'  => 3,
			),
			$told['preview'],
			'options and things (not Action Scheduler); a.txt, big.bin and sub/b.txt differ'
		);
		$this->assertSame( 'Live', $wpdb->get_var( "SELECT option_value FROM pkt_options WHERE option_name = 'blogname'" ), 'nothing changes before the confirmation' );

		$this->assertSame(
			200,
			$this->send(
				array(
					'action'     => 'restore_apply',
					'restore_id' => 9,
				)
			)->get_status()
		);
		$this->run_restore( 9 );
		$this->assertFalse( get_option( PIRKOO_RESTORE_JOB ), 'the restore ended' );
		$told = end( $this->told );
		$this->assertSame( 'restore/done', $told['call'] );
		$this->assertTrue( $told['ok'], isset( $told['error'] ) ? $told['error'] : '' );
		$this->assertSame(
			array(
				'tables'  => 2,
				'written' => 3,
			),
			$told['counts']
		);

		$option = function ( $name ) use ( $wpdb ) {
			return $wpdb->get_var( $wpdb->prepare( 'SELECT option_value FROM pkt_options WHERE option_name = %s', $name ) );
		};
		$this->assertSame( 'Backup', $option( 'blogname' ) );
		$this->assertSame( 'https://live.example', $option( 'siteurl' ), 'the address stays' );
		$this->assertSame( 'live-settings', $option( 'pirkoo' ), 'Pirkoo\'s connection stays' );
		$this->assertContains( plugin_basename( PIRKOO_FILE ), maybe_unserialize( $option( 'active_plugins' ) ), 'Pirkoo stays active' );
		$this->assertSame( array( '1:a', '2:b' ), $wpdb->get_col( "SELECT CONCAT(id, ':', v) FROM pkt_things ORDER BY id" ), 'the table is the backup\'s' );
		$this->assertTrue( pirkoo_restore_has( 'pkt_extra' ), 'a table added since stays' );
		$this->assertSame( '7', $wpdb->get_var( 'SELECT id FROM pkt_actionscheduler_actions' ), 'Action Scheduler stays live' );
		$this->assertFalse( pirkoo_restore_has( 'pirkoo_rs_options' ) );
		$this->assertFalse( pirkoo_restore_has( 'pirkoo_ro_things' ) );
		$this->assertFalse( pirkoo_restore_has( PIRKOO_FULL_FILES ) );

		$this->assertSame( 'hello', file_get_contents( $dir . '/wp-content/a.txt' ) );
		$this->assertSame( 1700000000, filemtime( $dir . '/wp-content/a.txt' ) );
		$this->assertSame( 'world', file_get_contents( $dir . '/wp-content/sub/b.txt' ) );
		$this->assertSame( 'abcdef', file_get_contents( $dir . '/wp-content/big.bin' ) );
		$this->assertSame( 'same', file_get_contents( $dir . '/wp-content/same.txt' ) );
		$this->assertSame( 'added since', file_get_contents( $dir . '/wp-content/added.txt' ), 'a file added since stays' );
		$this->assertSame( 'live config', file_get_contents( $dir . '/wp-config.php' ), 'wp-config.php is never written' );
		$this->assertSame( 'live plugin', file_get_contents( $dir . '/' . $own . '/x.php' ), 'Pirkoo\'s own folder is never written' );
		$this->assertSame( array(), glob( $dir . '/wp-content/*.pirkoo-restore' ) );
		// phpcs:enable
	}

	public function test_full_restore_paths_stay_inside_what_backups_cover() {
		$this->assertNull( pirkoo_full_path( 'wp-content/../wp-config.php' ) );
		$this->assertNull( pirkoo_full_path( '/etc/passwd' ) );
		$this->assertNull( pirkoo_full_path( 'wp-content/./x' ) );
		$this->assertNull( pirkoo_full_path( 'wp-config.php' ) );
		$this->assertNull( pirkoo_full_path( 'wp-includes/version.php' ) );
		$this->assertNull( pirkoo_full_path( 'wp-content/plugins/' . basename( dirname( PIRKOO_FILE ) ) . '/pirkoo.php' ) );
		$this->assertSame( untrailingslashit( WP_CONTENT_DIR ) . '/uploads/a.jpg', pirkoo_full_path( 'wp-content/uploads/a.jpg' ) );
		$this->assertSame( '', pirkoo_full_table( 'db/' . $GLOBALS['wpdb']->prefix . 'actionscheduler_actions.0.sql.gz' ) );
		$this->assertSame( 'posts', pirkoo_full_table( 'db/' . $GLOBALS['wpdb']->prefix . 'posts.3.sql.gz' ) );
		$this->assertSame( '', pirkoo_full_table( 'db/other_posts.0.sql.gz' ) );
	}
}
