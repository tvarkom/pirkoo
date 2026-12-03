<?php
/**
 * Restores from a backup (PIRKOO-182, spec PIRKOO-173 section 4): the app asks for a restore of a
 * part; the plugin downloads the backup's objects it needs into temporary tables
 * (pirkoo_restore_*), compares them with the live site and sends the app a preview. Nothing changes
 * until someone confirms in the app; then the plugin applies it and drops the temporary tables.
 *
 * Part "data" adds back only what's missing: orders, refunds, coupons and customers the backup has
 * whose IDs the site doesn't use any more. Existing records are never overwritten. Putting stock
 * levels back is a separate choice, off by default. Parts "setup" and "content" are in
 * includes/restore-site.php, part "site" (the full site) in includes/restore-full.php.
 *
 * @package Pirkoo
 */

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared -- a restore works on whole tables, uncached; table and column names come from SHOW, never from a request.

const PIRKOO_RESTORE_JOB  = 'pirkoo_restore_job';
const PIRKOO_RESTORE_HOOK = 'pirkoo_restore_step';
const PIRKOO_RESTORE_TMP  = 'pirkoo_restore_';

add_action( PIRKOO_RESTORE_HOOK, 'pirkoo_restore_step' );

/**
 * The tables part "data" needs, without the site's prefix.
 *
 * @return string[]
 */
function pirkoo_restore_data_tables() {
	return array(
		'posts',
		'postmeta',
		'comments',
		'commentmeta',
		'users',
		'usermeta',
		'woocommerce_order_items',
		'woocommerce_order_itemmeta',
		'wc_orders',
		'wc_orders_meta',
		'wc_order_addresses',
		'wc_order_operational_data',
		'wc_order_stats',
		'wc_order_product_lookup',
		'wc_order_tax_lookup',
		'wc_order_coupon_lookup',
		'wc_customer_lookup',
		'wc_product_meta_lookup',
	);
}

/**
 * The tables a part needs, without the site's prefix.
 *
 * @param string $part The part: data, setup or content.
 * @return string[]
 */
function pirkoo_restore_tables( $part ) {
	if ( 'setup' === $part ) {
		return pirkoo_restore_setup_tables();
	}
	if ( 'content' === $part ) {
		return pirkoo_restore_content_tables();
	}
	return pirkoo_restore_data_tables();
}

/**
 * The temporary table holding a table's rows from the backup.
 *
 * @param string $name The table without the site's prefix, e.g. "posts".
 * @return string
 */
function pirkoo_restore_tmp( $name ) {
	return PIRKOO_RESTORE_TMP . $name;
}

/**
 * Whether a table exists.
 *
 * @param string $table The table.
 * @return bool
 */
function pirkoo_restore_has( $table ) {
	global $wpdb;
	$errors = $wpdb->suppress_errors( true );
	$found  = false !== $wpdb->query( "SELECT 1 FROM `{$table}` LIMIT 0" );
	$wpdb->suppress_errors( $errors );
	return $found;
}

/**
 * Drops every temporary table of a restore.
 *
 * @return void
 */
function pirkoo_restore_drop() {
	global $wpdb;
	$names = array_merge( pirkoo_restore_data_tables(), pirkoo_restore_setup_tables(), pirkoo_restore_content_tables(), array( 'ids', 'fp', 'fplive' ) );
	foreach ( array_unique( $names ) as $name ) {
		$wpdb->query( 'DROP TABLE IF EXISTS `' . pirkoo_restore_tmp( $name ) . '`' );
	}
	$job = get_option( PIRKOO_RESTORE_JOB );
	pirkoo_full_drop( is_array( $job ) && isset( $job['tables'] ) && is_array( $job['tables'] ) ? $job['tables'] : array() );
}

/**
 * REST actions of /pirkoo/v1/backup for restores: restore_prepare {"restore_id", "part"},
 * restore_apply {"restore_id", "stock"} (data) or {"restore_id", "all"} or {"restore_id", "items"}
 * (setup, content) or {"restore_id"} (site), restore_cancel {"restore_id"}.
 *
 * @param array<string, mixed> $params The request.
 * @return WP_REST_Response|WP_Error
 */
function pirkoo_restore_action( array $params ) {
	$id = isset( $params['restore_id'] ) && is_int( $params['restore_id'] ) ? $params['restore_id'] : 0;
	if ( $id <= 0 ) {
		return new WP_Error( 'pirkoo_invalid_backup', 'Unknown restore request.', array( 'status' => 400 ) );
	}
	$job = get_option( PIRKOO_RESTORE_JOB );
	switch ( $params['action'] ) {
		case 'restore_prepare':
			if ( ! isset( $params['part'] ) || ! in_array( $params['part'], array( 'data', 'setup', 'content', 'site' ), true ) ) {
				return new WP_Error( 'pirkoo_invalid_backup', 'Unknown part.', array( 'status' => 400 ) );
			}
			pirkoo_restore_drop();
			update_option(
				PIRKOO_RESTORE_JOB,
				array(
					'id'      => $id,
					'part'    => $params['part'],
					'phase'   => 'download',
					'done'    => array(),
					'stock'   => false,
					'all'     => false,
					'items'   => array(),
					'fails'   => 0,
					// Part "site": its tables, where the compare or the writing is, its counts.
					'tables'  => array(),
					'cursor'  => 0,
					'files'   => 0,
					'write'   => 0,
					'written' => 0,
					'stage'   => '',
					'partial' => null,
				),
				false
			);
			as_enqueue_async_action( PIRKOO_RESTORE_HOOK, array( $id ), 'pirkoo' );
			return new WP_REST_Response( array( 'started' => true ), 200 );
		case 'restore_apply':
			if ( ! is_array( $job ) || (int) $job['id'] !== $id || 'ready' !== $job['phase'] ) {
				return new WP_Error( 'pirkoo_restore_not_ready', 'This restore isn\'t ready.', array( 'status' => 409 ) );
			}
			$job['phase'] = 'apply';
			$job['stock'] = ! empty( $params['stock'] );
			$job['all']   = ! empty( $params['all'] );
			$job['items'] = isset( $params['items'] ) && is_array( $params['items'] ) ? array_values( array_filter( $params['items'], 'is_string' ) ) : array();
			update_option( PIRKOO_RESTORE_JOB, $job, false );
			as_enqueue_async_action( PIRKOO_RESTORE_HOOK, array( $id ), 'pirkoo' );
			return new WP_REST_Response( array( 'started' => true ), 200 );
		default: // restore_cancel.
			if ( is_array( $job ) && (int) $job['id'] === $id ) {
				delete_option( PIRKOO_RESTORE_JOB );
				pirkoo_restore_drop();
			}
			return new WP_REST_Response( array( 'started' => true ), 200 );
	}
}

/**
 * An object's plain bytes from the frame format (pirkoo_backup_encrypt), or false when it's damaged.
 *
 * @param string $body The object as stored.
 * @param string $key  The store's 32-byte key.
 * @param string $name The object's name in the backup.
 * @return string|false
 */
function pirkoo_restore_decrypt( $body, $key, $name ) {
	if ( 'PKB1' !== substr( $body, 0, 4 ) ) {
		return false;
	}
	$out    = '';
	$at     = 4;
	$n      = 0;
	$length = strlen( $body );
	while ( $at < $length ) {
		if ( $at + 28 > $length ) {
			return false;
		}
		$size  = unpack( 'N', substr( $body, $at, 4 ) );
		$size  = is_array( $size ) ? (int) $size[1] : 0;
		$nonce = substr( $body, $at + 4, 24 );
		$at   += 28;
		if ( $size <= 0 || $at + $size > $length ) {
			return false;
		}
		$last  = $at + $size >= $length;
		$plain = sodium_crypto_aead_xchacha20poly1305_ietf_decrypt( substr( $body, $at, $size ), $name . ':' . $n . ( $last ? ':last' : '' ), $nonce, $key );
		if ( false === $plain ) {
			return false;
		}
		$out .= $plain;
		$at  += $size;
		++$n;
	}
	return $n > 0 ? $out : false;
}

/**
 * Runs a backup object's SQL into the temporary tables: only the statements the backup writes
 * (DROP TABLE IF EXISTS, CREATE TABLE, INSERT INTO) of a table in $tables, renamed to its
 * temporary table. Returns false when a statement fails.
 *
 * @param string      $sql    The object's SQL.
 * @param string[]    $tables The tables to load, without the site's prefix.
 * @param string      $tmp    The temporary tables' prefix.
 * @param string|null $prefix The backup's table prefix (null: the site's).
 * @return bool
 */
function pirkoo_restore_import( $sql, array $tables, $tmp = PIRKOO_RESTORE_TMP, $prefix = null ) {
	global $wpdb;
	if ( null === $prefix ) {
		$prefix = $wpdb->prefix;
	}
	$statement = '';
	$offset    = 0;
	$length    = strlen( $sql );
	while ( $offset < $length ) {
		$end = strpos( $sql, "\n", $offset );
		if ( false === $end ) {
			$end = $length;
		}
		$line       = substr( $sql, $offset, $end - $offset );
		$offset     = $end + 1;
		$statement .= ( '' === $statement ? '' : "\n" ) . $line;
		// Values never hold a raw line break (esc_sql escapes it): a statement ends at a line ending in ";".
		if ( ';' !== substr( $line, -1 ) ) {
			continue;
		}
		$query     = $statement;
		$statement = '';
		if ( ! preg_match( '/^(DROP TABLE IF EXISTS|CREATE TABLE|INSERT INTO) `([^`]+)`/', $query, $m ) ) {
			continue;
		}
		$name = substr( $m[2], strlen( $prefix ) );
		if ( 0 !== strpos( $m[2], $prefix ) || ! in_array( $name, $tables, true ) ) {
			continue;
		}
		$query = $m[1] . ' `' . $tmp . $name . '`' . substr( $query, strlen( $m[0] ) );
		if ( false === $wpdb->query( $query ) ) {
			return false;
		}
	}
	return true;
}

/**
 * The columns both tables have, in the live table's order, quoted for SQL.
 *
 * @param string $live The live table.
 * @param string $tmp  Its temporary table.
 * @return string
 */
function pirkoo_restore_columns( $live, $tmp ) {
	global $wpdb;
	$have = $wpdb->get_col( "SHOW COLUMNS FROM `{$live}`" );
	$from = $wpdb->get_col( "SHOW COLUMNS FROM `{$tmp}`" );
	$both = array_values( array_intersect( (array) $have, (array) $from ) );
	return array() === $both ? '' : '`' . implode( '`, `', $both ) . '`';
}

/**
 * Adds the temporary table's rows matching $where to the live table, never replacing a row the
 * site has (INSERT IGNORE). Returns how many rows were added.
 *
 * @param string $name  The table without the site's prefix.
 * @param string $where A condition on the temporary table's rows (alias t).
 * @return int
 */
function pirkoo_restore_add( $name, $where ) {
	global $wpdb;
	$live = $wpdb->prefix . $name;
	$tmp  = pirkoo_restore_tmp( $name );
	if ( ! pirkoo_restore_has( $live ) || ! pirkoo_restore_has( $tmp ) ) {
		return 0;
	}
	$columns = pirkoo_restore_columns( $live, $tmp );
	if ( '' === $columns ) {
		return 0;
	}
	$select = 't.' . str_replace( ', ', ', t.', $columns );
	$added  = $wpdb->query( "INSERT IGNORE INTO `{$live}` ({$columns}) SELECT {$select} FROM `{$tmp}` t WHERE {$where}" );
	return false === $added ? 0 : (int) $added;
}

/**
 * Lists what the backup has and the site is missing in pirkoo_restore_ids: orders and refunds,
 * coupons and customers (users with the customer role) whose IDs the site doesn't use.
 *
 * @return void
 */
function pirkoo_restore_find() {
	global $wpdb;
	$ids = pirkoo_restore_tmp( 'ids' );
	$wpdb->query( "DROP TABLE IF EXISTS `{$ids}`" );
	$wpdb->query( "CREATE TABLE `{$ids}` (kind VARCHAR(20) NOT NULL, id BIGINT UNSIGNED NOT NULL, PRIMARY KEY (kind, id))" );
	$posts  = pirkoo_restore_tmp( 'posts' );
	$orders = pirkoo_restore_tmp( 'wc_orders' );
	$users  = pirkoo_restore_tmp( 'users' );
	$umeta  = pirkoo_restore_tmp( 'usermeta' );
	if ( pirkoo_restore_has( $orders ) ) {
		$wpdb->query( "INSERT IGNORE INTO `{$ids}` SELECT IF(type = 'shop_order_refund', 'refund', 'order'), id FROM `{$orders}` WHERE type IN ('shop_order', 'shop_order_refund')" );
	}
	if ( pirkoo_restore_has( $posts ) ) {
		$wpdb->query( "INSERT IGNORE INTO `{$ids}` SELECT IF(post_type = 'shop_order_refund', 'refund', 'order'), ID FROM `{$posts}` WHERE post_type IN ('shop_order', 'shop_order_refund')" );
		$wpdb->query( "INSERT IGNORE INTO `{$ids}` SELECT 'coupon', ID FROM `{$posts}` WHERE post_type = 'shop_coupon'" );
	}
	if ( pirkoo_restore_has( $users ) && pirkoo_restore_has( $umeta ) ) {
		$wpdb->query(
			$wpdb->prepare(
				"INSERT IGNORE INTO `{$ids}` SELECT 'customer', u.ID FROM `{$users}` u JOIN `{$umeta}` m ON m.user_id = u.ID AND m.meta_key = %s AND m.meta_value LIKE %s",
				$wpdb->prefix . 'capabilities',
				'%' . $wpdb->esc_like( '"customer"' ) . '%'
			)
		);
	}
	// An ID the site still uses (by any record) is never restored over.
	$wpdb->query( "DELETE i FROM `{$ids}` i JOIN `{$wpdb->posts}` p ON p.ID = i.id WHERE i.kind IN ('order', 'refund', 'coupon')" );
	if ( pirkoo_restore_has( $wpdb->prefix . 'wc_orders' ) ) {
		$wpdb->query( "DELETE i FROM `{$ids}` i JOIN `{$wpdb->prefix}wc_orders` o ON o.id = i.id WHERE i.kind IN ('order', 'refund', 'coupon')" );
	}
	$wpdb->query( "DELETE i FROM `{$ids}` i JOIN `{$wpdb->users}` u ON u.ID = i.id WHERE i.kind = 'customer'" );
	if ( pirkoo_restore_has( $users ) ) {
		$wpdb->query( "DELETE i FROM `{$ids}` i JOIN `{$users}` b ON b.ID = i.id JOIN `{$wpdb->users}` u ON u.user_login = b.user_login OR u.user_email = b.user_email WHERE i.kind = 'customer'" );
	}
}

/**
 * The preview: how many of each the restore would add, and how many products' stock differs.
 *
 * @return array<string, int>
 */
function pirkoo_restore_preview() {
	global $wpdb;
	$ids     = pirkoo_restore_tmp( 'ids' );
	$preview = array(
		'orders'    => 0,
		'refunds'   => 0,
		'coupons'   => 0,
		'customers' => 0,
		'stock'     => 0,
	);
	foreach ( (array) $wpdb->get_results( "SELECT kind, count(*) AS n FROM `{$ids}` GROUP BY kind", ARRAY_A ) as $row ) {
		$key = 'customer' === $row['kind'] ? 'customers' : $row['kind'] . 's';
		if ( isset( $preview[ $key ] ) ) {
			$preview[ $key ] = (int) $row['n'];
		}
	}
	$meta = pirkoo_restore_tmp( 'postmeta' );
	if ( pirkoo_restore_has( $meta ) ) {
		$preview['stock'] = (int) $wpdb->get_var( "SELECT count(DISTINCT lm.post_id) FROM `{$wpdb->postmeta}` lm JOIN `{$meta}` tm ON tm.post_id = lm.post_id AND tm.meta_key = lm.meta_key WHERE " . pirkoo_restore_stock_where() );
	}
	return $preview;
}

/**
 * The condition, over the live meta lm joined to the backup's tm, of the products whose stock
 * differs from the backup.
 *
 * @return string
 */
function pirkoo_restore_stock_where() {
	global $wpdb;
	return "lm.meta_key IN ('_stock', '_stock_status') AND lm.meta_value <> tm.meta_value"
		. " AND lm.post_id IN (SELECT ID FROM `{$wpdb->posts}` WHERE post_type IN ('product', 'product_variation'))";
}

/**
 * Applies part "data": adds the missing records with everything that belongs to them, and puts
 * stock back when asked. Returns what was added.
 *
 * @param bool $stock Whether to put the products' stock back as it was in the backup.
 * @return array<string, int>
 */
function pirkoo_restore_apply_data( $stock ) {
	global $wpdb;
	$ids    = pirkoo_restore_tmp( 'ids' );
	$counts = pirkoo_restore_preview();
	// Each query names the ids table once (MySQL can't open a temporary table twice in one query).
	$orders = "SELECT id FROM `{$ids}` WHERE kind IN ('order', 'refund')";
	$posts  = "SELECT id FROM `{$ids}` WHERE kind IN ('order', 'refund', 'coupon')";
	$users  = "SELECT id FROM `{$ids}` WHERE kind = 'customer'";
	foreach ( array(
		'wc_orders'                 => 'id',
		'wc_orders_meta'            => 'order_id',
		'wc_order_addresses'        => 'order_id',
		'wc_order_operational_data' => 'order_id',
		'wc_order_stats'            => 'order_id',
		'wc_order_product_lookup'   => 'order_id',
		'wc_order_tax_lookup'       => 'order_id',
		'wc_order_coupon_lookup'    => 'order_id',
		'woocommerce_order_items'   => 'order_id',
		'comments'                  => 'comment_post_ID',
	) as $table => $column ) {
		pirkoo_restore_add( $table, "t.`{$column}` IN ({$orders})" );
	}
	pirkoo_restore_add( 'posts', "t.ID IN ({$posts})" );
	pirkoo_restore_add( 'postmeta', "t.post_id IN ({$posts})" );
	$items    = pirkoo_restore_tmp( 'woocommerce_order_items' );
	$comments = pirkoo_restore_tmp( 'comments' );
	if ( pirkoo_restore_has( $items ) ) {
		pirkoo_restore_add( 'woocommerce_order_itemmeta', "t.order_item_id IN (SELECT order_item_id FROM `{$items}` WHERE order_id IN ({$orders}))" );
	}
	if ( pirkoo_restore_has( $comments ) ) {
		pirkoo_restore_add( 'commentmeta', "t.comment_id IN (SELECT comment_ID FROM `{$comments}` WHERE comment_post_ID IN ({$orders}))" );
	}
	pirkoo_restore_add( 'users', "t.ID IN ({$users})" );
	pirkoo_restore_add( 'usermeta', "t.user_id IN ({$users})" );
	pirkoo_restore_add( 'wc_customer_lookup', "t.user_id IN ({$users})" );
	if ( ! $stock ) {
		$counts['stock'] = 0;
	} elseif ( $counts['stock'] > 0 ) {
		$meta = pirkoo_restore_tmp( 'postmeta' );
		$wpdb->query( "UPDATE `{$wpdb->postmeta}` lm JOIN `{$meta}` tm ON tm.post_id = lm.post_id AND tm.meta_key = lm.meta_key SET lm.meta_value = tm.meta_value WHERE " . pirkoo_restore_stock_where() );
		$lookup = pirkoo_restore_tmp( 'wc_product_meta_lookup' );
		if ( pirkoo_restore_has( $lookup ) && pirkoo_restore_has( $wpdb->prefix . 'wc_product_meta_lookup' ) ) {
			$wpdb->query( "UPDATE `{$wpdb->prefix}wc_product_meta_lookup` l JOIN `{$lookup}` b ON b.product_id = l.product_id SET l.stock_quantity = b.stock_quantity, l.stock_status = b.stock_status" );
		}
	}
	wp_cache_flush();
	return $counts;
}

/**
 * One step of a restore (Action Scheduler): downloads and loads the backup's objects for at most
 * PIRKOO_BACKUP_STEP seconds, then compares and sends the preview; or applies a confirmed restore.
 *
 * @param int $id The app's restore id.
 * @return void
 */
function pirkoo_restore_step( $id ) {
	$job = get_option( PIRKOO_RESTORE_JOB );
	if ( ! is_array( $job ) || (int) $job['id'] !== (int) $id ) {
		return;
	}
	if ( isset( $job['part'] ) && 'site' === $job['part'] ) {
		pirkoo_full_step( $job );
		return;
	}
	if ( 'apply' === $job['phase'] ) {
		$part = isset( $job['part'] ) ? $job['part'] : 'data';
		$all  = ! empty( $job['all'] );
		$keys = isset( $job['items'] ) && is_array( $job['items'] ) ? $job['items'] : array();
		if ( 'setup' === $part ) {
			$counts = pirkoo_restore_apply_setup( $all, $keys );
		} elseif ( 'content' === $part ) {
			$counts = pirkoo_restore_apply_content( $all, $keys );
		} else {
			$counts = pirkoo_restore_apply_data( (bool) $job['stock'] );
		}
		delete_option( PIRKOO_RESTORE_JOB );
		pirkoo_restore_drop();
		pirkoo_backup_post(
			'/api/stores/backup/restore/done',
			array(
				'restore' => $job['id'],
				'ok'      => true,
				'counts'  => $counts,
			)
		);
		return;
	}
	if ( 'download' !== $job['phase'] ) {
		return;
	}
	list( $status, $answer ) = pirkoo_backup_post( '/api/stores/backup/restore/job', array( 'restore' => $job['id'] ) );
	if ( 409 === $status || 404 === $status ) {
		delete_option( PIRKOO_RESTORE_JOB ); // The app ended it.
		pirkoo_restore_drop();
		return;
	}
	$key = 200 === $status && isset( $answer['key'] ) && is_string( $answer['key'] ) ? base64_decode( $answer['key'], true ) : false; // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- the key.
	if ( false === $key || 32 !== strlen( $key ) || ! isset( $answer['objects'] ) || ! is_array( $answer['objects'] ) ) {
		pirkoo_restore_retry( $job, 'The app couldn\'t be reached.' );
		return;
	}
	$tables  = pirkoo_restore_tables( isset( $job['part'] ) ? $job['part'] : 'data' );
	$started = microtime( true );
	foreach ( $answer['objects'] as $object ) {
		if ( ! is_array( $object ) || ! isset( $object['name'], $object['url'] ) || ! is_string( $object['name'] ) || ! is_string( $object['url'] ) ) {
			continue;
		}
		$name = $object['name'];
		if ( in_array( $name, $job['done'], true ) || ! preg_match( '/^db\/(.+)\.\d+\.sql\.gz$/', $name, $m ) ) {
			continue;
		}
		$table = (string) substr( $m[1], strlen( $GLOBALS['wpdb']->prefix ) );
		if ( 0 !== strpos( $m[1], $GLOBALS['wpdb']->prefix ) || ! in_array( $table, $tables, true ) ) {
			continue;
		}
		if ( microtime( true ) - $started >= PIRKOO_BACKUP_STEP ) {
			break;
		}
		if ( 0 !== strpos( $object['url'], 'https://' ) ) {
			pirkoo_restore_fail( $job, 'The app sent a bad address.' );
			return;
		}
		$response = wp_remote_get( $object['url'], array( 'timeout' => 120 ) );
		if ( is_wp_error( $response ) || 200 !== (int) wp_remote_retrieve_response_code( $response ) ) {
			pirkoo_restore_retry( $job, 'A download failed.' );
			return;
		}
		$plain = pirkoo_restore_decrypt( (string) wp_remote_retrieve_body( $response ), $key, $name );
		$sql   = false === $plain ? false : gzdecode( $plain );
		if ( false === $sql ) {
			pirkoo_restore_fail( $job, 'The backup is damaged.' );
			return;
		}
		if ( ! pirkoo_restore_import( $sql, $tables ) ) {
			pirkoo_restore_fail( $job, 'The backup couldn\'t be loaded into the database.' );
			return;
		}
		$job['done'][] = $name;
		update_option( PIRKOO_RESTORE_JOB, $job, false );
	}
	sodium_memzero( $key );
	$left = 0;
	foreach ( $answer['objects'] as $object ) {
		if ( is_array( $object ) && isset( $object['name'] ) && is_string( $object['name'] ) && preg_match( '/^db\/(.+)\.\d+\.sql\.gz$/', $object['name'], $m )
			&& in_array( (string) substr( $m[1], strlen( $GLOBALS['wpdb']->prefix ) ), $tables, true ) && ! in_array( $object['name'], $job['done'], true ) ) {
			++$left;
		}
	}
	$job['fails'] = 0;
	if ( $left > 0 ) {
		update_option( PIRKOO_RESTORE_JOB, $job, false );
		as_enqueue_async_action( PIRKOO_RESTORE_HOOK, array( (int) $job['id'] ), 'pirkoo' );
		return;
	}
	$part = isset( $job['part'] ) ? $job['part'] : 'data';
	if ( 'setup' === $part ) {
		$preview = array( 'items' => pirkoo_restore_setup_items() );
	} elseif ( 'content' === $part ) {
		$preview = pirkoo_restore_content_preview( pirkoo_restore_content_find() );
	} else {
		pirkoo_restore_find();
		$preview = pirkoo_restore_preview();
	}
	$job['phase'] = 'ready';
	update_option( PIRKOO_RESTORE_JOB, $job, false );
	pirkoo_backup_post(
		'/api/stores/backup/restore/preview',
		array(
			'restore' => $job['id'],
			'part'    => $part,
			'preview' => $preview,
		)
	);
}

/**
 * Ends a restore that can't go on: tells the app and drops the temporary tables.
 *
 * @param array<string, mixed> $job    The job.
 * @param string               $reason Why.
 * @return void
 */
function pirkoo_restore_fail( array $job, $reason ) {
	delete_option( PIRKOO_RESTORE_JOB );
	pirkoo_restore_drop();
	pirkoo_backup_post(
		'/api/stores/backup/restore/done',
		array(
			'restore' => $job['id'],
			'ok'      => false,
			'error'   => $reason,
		)
	);
}

/**
 * Runs the step again in a minute, at most 5 times in a row; then the restore fails.
 *
 * @param array<string, mixed> $job    The job.
 * @param string               $reason Why the step failed.
 * @return void
 */
function pirkoo_restore_retry( array $job, $reason ) {
	++$job['fails'];
	if ( $job['fails'] > 5 ) {
		pirkoo_restore_fail( $job, $reason );
		return;
	}
	update_option( PIRKOO_RESTORE_JOB, $job, false );
	as_schedule_single_action( time() + 60, PIRKOO_RESTORE_HOOK, array( (int) $job['id'] ), 'pirkoo' );
}
