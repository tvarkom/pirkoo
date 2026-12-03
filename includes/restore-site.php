<?php
/**
 * Restores of parts "setup" and "content" (PIRKOO-181, spec PIRKOO-173 section 4), on top of
 * includes/restore.php, which downloads the backup's tables into temporary tables.
 *
 * Store setup: the settings (options) that differ from the backup, and the tax rates and shipping
 * zones as two items; restore all or some. Left out: transients, scheduled tasks, the site's
 * address, the active theme and plugins, version numbers and Pirkoo's own settings.
 *
 * Content: posts, pages, products (with their variations), other post types, terms (categories,
 * tags and others) and menus that changed or were deleted since the backup; restore one, some or
 * all. Items created since the backup are always kept. Stock, sales counts and ratings stay as
 * they are (part "data" puts stock back). Media files come back with file backups (PIRKOO-178):
 * attachments aren't restored here.
 *
 * @package Pirkoo
 */

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared -- a restore works on whole tables, uncached; table and column names come from SHOW or constants, IDs are cast to int.

/**
 * The tables part "setup" needs, without the site's prefix.
 *
 * @return string[]
 */
function pirkoo_restore_setup_tables() {
	return array(
		'options',
		'woocommerce_tax_rates',
		'woocommerce_tax_rate_locations',
		'woocommerce_shipping_zones',
		'woocommerce_shipping_zone_locations',
		'woocommerce_shipping_zone_methods',
	);
}

/**
 * The tables part "content" needs, without the site's prefix.
 *
 * @return string[]
 */
function pirkoo_restore_content_tables() {
	return array( 'posts', 'postmeta', 'terms', 'term_taxonomy', 'term_relationships', 'termmeta', 'wc_product_meta_lookup' );
}

/**
 * A list of SQL strings, quoted.
 *
 * @param string[] $values The values.
 * @return string
 */
function pirkoo_restore_quote( array $values ) {
	return "'" . implode( "', '", array_map( 'esc_sql', $values ) ) . "'";
}

/**
 * A list of IDs for SQL ("0" when empty, which matches nothing).
 *
 * @param int[] $ids The IDs.
 * @return string
 */
function pirkoo_restore_ids_sql( array $ids ) {
	$ids = array_unique( array_map( 'intval', $ids ) );
	return array() === $ids ? '0' : implode( ',', $ids );
}

/**
 * The condition leaving out the options a setup restore never touches.
 *
 * @param string $column The option name's column.
 * @return string
 */
function pirkoo_restore_option_where( $column ) {
	$names = array( 'cron', 'rewrite_rules', 'siteurl', 'home', 'active_plugins', 'template', 'stylesheet', 'current_theme', 'recently_activated', 'uninstall_plugins', 'db_upgraded', 'can_compress_scripts', 'theme_switched', 'fresh_site', 'admin_email_lifespan', 'auto_core_update_notified', 'upload_path', 'upload_url_path' );
	$likes = array( '_transient_%', '_site_transient_%', 'pirkoo%', '%_version', '_wc_session_%', 'action_scheduler%', '%_lock', '%.lock', 'wc_remote_inbox%' );
	$where = "{$column} NOT IN (" . pirkoo_restore_quote( $names ) . ')';
	foreach ( $likes as $like ) {
		$where .= ' AND ' . $column . " NOT LIKE '" . esc_sql( str_replace( '_', '\\_', $like ) ) . "'";
	}
	return $where;
}

/**
 * Whether a setting's name looks like it holds a secret (an API key, a password…): its value is
 * never sent to the app.
 *
 * @param string $name The setting's name, or the option's and the key's.
 * @return bool
 */
function pirkoo_restore_sensitive( $name ) {
	return 1 === preg_match( '/key|secret|token|pass|pwd|salt|auth|private|signature|webhook|licen[cs]e|credential/i', $name );
}

/**
 * A value as the preview shows it: secrets hidden, lists counted, long text cut.
 *
 * @param mixed $value     The value (null: missing).
 * @param bool  $sensitive Whether to hide it.
 * @return string
 */
function pirkoo_restore_show( $value, $sensitive ) {
	if ( null === $value || '' === $value ) {
		return '';
	}
	if ( $sensitive ) {
		return '•••';
	}
	if ( is_array( $value ) ) {
		return '(' . count( $value ) . ')';
	}
	if ( is_bool( $value ) ) {
		return $value ? 'true' : 'false';
	}
	if ( ! is_scalar( $value ) ) {
		return '…';
	}
	$text = (string) $value;
	return strlen( $text ) > 80 ? substr( $text, 0, 77 ) . '…' : $text;
}

/**
 * An option's stored value, unserialized without objects.
 *
 * @param string|null $raw The stored value.
 * @return mixed
 */
function pirkoo_restore_value( $raw ) {
	if ( null === $raw || ! is_serialized( $raw ) ) {
		return $raw;
	}
	$value = @unserialize( trim( $raw ), array( 'allowed_classes' => false ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_unserialize, WordPress.PHP.NoSilencedErrors.Discouraged -- the store's own option, no objects.
	return false === $value && 'b:0;' !== trim( $raw ) ? $raw : $value;
}

/**
 * What differs in an option, for the preview: its value, or for a list the keys that differ (at
 * most 20).
 *
 * @param string      $name   The option.
 * @param string|null $now    The live value (null: the site doesn't have it).
 * @param string      $backup The backup's value.
 * @return array<int, array{name: string, now: string, backup: string}>
 */
function pirkoo_restore_option_changes( $name, $now, $backup ) {
	$live = pirkoo_restore_value( $now );
	$back = pirkoo_restore_value( $backup );
	if ( $live === $back ) {
		return array();
	}
	if ( ! is_array( $live ) || ! is_array( $back ) ) {
		return array(
			array(
				'name'   => '',
				'now'    => pirkoo_restore_show( $live, pirkoo_restore_sensitive( $name ) ),
				'backup' => pirkoo_restore_show( $back, pirkoo_restore_sensitive( $name ) ),
			),
		);
	}
	$changes = array();
	$more    = 0;
	foreach ( array_unique( array_merge( array_keys( $live ), array_keys( $back ) ) ) as $key ) {
		$a = array_key_exists( $key, $live ) ? $live[ $key ] : null;
		$b = array_key_exists( $key, $back ) ? $back[ $key ] : null;
		if ( $a === $b ) {
			continue;
		}
		if ( count( $changes ) >= 20 ) {
			++$more;
			continue;
		}
		$hide      = pirkoo_restore_sensitive( $name . ' ' . $key );
		$changes[] = array(
			'name'   => (string) $key,
			'now'    => pirkoo_restore_show( $a, $hide ),
			'backup' => pirkoo_restore_show( $b, $hide ),
		);
	}
	if ( $more > 0 ) {
		$changes[] = array(
			'name'   => '…',
			'now'    => '',
			'backup' => '+' . $more,
		);
	}
	return $changes;
}

/**
 * A fingerprint of a table's rows (MD5), or '' when it doesn't exist.
 *
 * @param string $table   The table.
 * @param string $columns Its columns, quoted.
 * @param string $order   The rows' order.
 * @return string
 */
function pirkoo_restore_sum( $table, $columns, $order ) {
	global $wpdb;
	if ( '' === $columns || ! pirkoo_restore_has( $table ) ) {
		return '';
	}
	return (string) $wpdb->get_var( "SELECT MD5(GROUP_CONCAT(CONCAT_WS(0x1f, {$columns}) ORDER BY {$order} SEPARATOR 0x1e)) FROM `{$table}`" );
}

/**
 * Whether a group of tables differs from the backup, and how many rows the first has in each.
 *
 * @param array<string, string> $tables The tables (without the prefix) and their order.
 * @return array{0: bool, 1: int, 2: int}
 */
function pirkoo_restore_tables_differ( array $tables ) {
	global $wpdb;
	$differ = false;
	foreach ( $tables as $name => $order ) {
		$live    = $wpdb->prefix . $name;
		$tmp     = pirkoo_restore_tmp( $name );
		$columns = pirkoo_restore_has( $live ) && pirkoo_restore_has( $tmp ) ? pirkoo_restore_columns( $live, $tmp ) : '';
		if ( '' !== $columns && pirkoo_restore_sum( $live, $columns, $order ) !== pirkoo_restore_sum( $tmp, $columns, $order ) ) {
			$differ = true;
		}
	}
	$first = (string) array_key_first( $tables );
	$now   = pirkoo_restore_has( $wpdb->prefix . $first ) ? (int) $wpdb->get_var( "SELECT count(*) FROM `{$wpdb->prefix}{$first}`" ) : 0;
	$then  = pirkoo_restore_has( pirkoo_restore_tmp( $first ) ) ? (int) $wpdb->get_var( 'SELECT count(*) FROM `' . pirkoo_restore_tmp( $first ) . '`' ) : 0;
	return array( $differ, $now, $then );
}

/**
 * The tax and shipping tables, each group restored as one item.
 *
 * @return array<string, array{label: string, tables: array<string, string>}>
 */
function pirkoo_restore_setup_groups() {
	return array(
		'tax'      => array(
			'label'  => 'Tax rates',
			'tables' => array(
				'woocommerce_tax_rates'          => 'tax_rate_id',
				'woocommerce_tax_rate_locations' => 'location_id',
			),
		),
		'shipping' => array(
			'label'  => 'Shipping zones',
			'tables' => array(
				'woocommerce_shipping_zones'          => 'zone_id',
				'woocommerce_shipping_zone_locations' => 'location_id',
				'woocommerce_shipping_zone_methods'   => 'instance_id',
			),
		),
	);
}

/**
 * Part "setup": the settings that differ from the backup (at most 300), then tax rates and
 * shipping zones when they differ.
 *
 * @return array<int, array{key: string, label: string, changes: array<int, array{name: string, now: string, backup: string}>}>
 */
function pirkoo_restore_setup_items() {
	global $wpdb;
	$tmp   = pirkoo_restore_tmp( 'options' );
	$items = array();
	if ( pirkoo_restore_has( $tmp ) ) {
		$rows = (array) $wpdb->get_results(
			"SELECT t.option_name AS name, t.option_value AS backup, o.option_value AS now FROM `{$tmp}` t LEFT JOIN `{$wpdb->options}` o ON o.option_name = t.option_name
			WHERE NOT (BINARY t.option_value <=> BINARY o.option_value) AND " . pirkoo_restore_option_where( 't.option_name' ) . ' ORDER BY t.option_name LIMIT 2000',
			ARRAY_A
		);
		foreach ( $rows as $row ) {
			$changes = pirkoo_restore_option_changes( (string) $row['name'], $row['now'], (string) $row['backup'] );
			if ( array() === $changes ) {
				continue;
			}
			$items[] = array(
				'key'     => 'option:' . $row['name'],
				'label'   => (string) $row['name'],
				'changes' => $changes,
			);
			if ( count( $items ) >= 300 ) {
				break;
			}
		}
	}
	foreach ( pirkoo_restore_setup_groups() as $key => $group ) {
		list( $differ, $now, $then ) = pirkoo_restore_tables_differ( $group['tables'] );
		if ( $differ ) {
			$items[] = array(
				'key'     => $key,
				'label'   => $group['label'],
				'changes' => array(
					array(
						'name'   => '',
						'now'    => (string) $now,
						'backup' => (string) $then,
					),
				),
			);
		}
	}
	return $items;
}

/**
 * Replaces a live table's rows with the backup's.
 *
 * @param string $name The table without the site's prefix.
 * @return void
 */
function pirkoo_restore_replace_table( $name ) {
	global $wpdb;
	$live = $wpdb->prefix . $name;
	$tmp  = pirkoo_restore_tmp( $name );
	if ( ! pirkoo_restore_has( $live ) || ! pirkoo_restore_has( $tmp ) ) {
		return;
	}
	$columns = pirkoo_restore_columns( $live, $tmp );
	if ( '' === $columns ) {
		return;
	}
	$wpdb->query( "DELETE FROM `{$live}`" );
	$wpdb->query( "INSERT INTO `{$live}` ({$columns}) SELECT {$columns} FROM `{$tmp}`" );
}

/**
 * Applies part "setup": the chosen items (keys from the preview), or all. Returns how many.
 *
 * @param bool     $all  Whether to restore every item.
 * @param string[] $keys The items to restore.
 * @return array<string, int>
 */
function pirkoo_restore_apply_setup( $all, array $keys ) {
	global $wpdb;
	$tmp  = pirkoo_restore_tmp( 'options' );
	$done = 0;
	foreach ( pirkoo_restore_setup_items() as $item ) {
		if ( ! $all && ! in_array( $item['key'], $keys, true ) ) {
			continue;
		}
		if ( 0 === strpos( $item['key'], 'option:' ) ) {
			$wpdb->query(
				$wpdb->prepare(
					"INSERT INTO `{$wpdb->options}` (option_name, option_value, autoload) SELECT option_name, option_value, autoload FROM `{$tmp}` WHERE option_name = %s
					ON DUPLICATE KEY UPDATE option_value = VALUES(option_value), autoload = VALUES(autoload)",
					substr( $item['key'], strlen( 'option:' ) )
				)
			);
		} else {
			foreach ( array_keys( pirkoo_restore_setup_groups()[ $item['key'] ]['tables'] ) as $name ) {
				pirkoo_restore_replace_table( $name );
			}
		}
		++$done;
	}
	wp_cache_flush();
	if ( class_exists( 'WC_Cache_Helper' ) ) {
		WC_Cache_Helper::invalidate_cache_group( 'taxes' );
		WC_Cache_Helper::invalidate_cache_group( 'shipping_zones' );
		WC_Cache_Helper::get_transient_version( 'shipping', true );
	}
	return array( 'settings' => $done );
}

/**
 * Meta that changes on its own (stock, sales, ratings, edit locks, caches): left out of the
 * comparison, and kept as it is when an item the site still has is restored.
 *
 * @return string[]
 */
function pirkoo_restore_volatile_meta() {
	return array( '_edit_lock', '_edit_last', 'total_sales', '_stock', '_stock_status', '_wc_average_rating', '_wc_rating_count', '_wc_review_count', '_product_version', '_elementor_css', '_elementor_page_assets', '_elementor_element_cache', '_encloseme', '_pingme' );
}

/**
 * The post types a content restore leaves out (store data, revisions, media, internals).
 *
 * @return string[]
 */
function pirkoo_restore_skipped_types() {
	return array( 'shop_order', 'shop_order_refund', 'shop_order_placehold', 'shop_coupon', 'revision', 'customize_changeset', 'oembed_cache', 'user_request', 'attachment', 'scheduled-action' );
}

/**
 * The taxonomies that aren't items of their own (menus are, separately).
 *
 * @return string[]
 */
function pirkoo_restore_skipped_taxonomies() {
	return array( 'nav_menu', 'product_type', 'product_visibility', 'action-group', 'wp_theme', 'wp_template_part_area', 'post_format' );
}

/**
 * Fills a fingerprint table with the posts of a set of tables (the live site's or the backup's):
 * each post's fields, meta and terms, as MD5s.
 *
 * @param string $dest  The fingerprint table.
 * @param string $posts The posts table.
 * @param string $meta  The postmeta table.
 * @param string $rel   The term relationships table.
 * @return void
 */
function pirkoo_restore_fingerprint( $dest, $posts, $meta, $rel ) {
	global $wpdb;
	$wpdb->query( "DROP TABLE IF EXISTS `{$dest}`" );
	$wpdb->query( "CREATE TABLE `{$dest}` (id BIGINT UNSIGNED NOT NULL, type VARCHAR(20) NOT NULL, parent BIGINT UNSIGNED NOT NULL, title TEXT, post CHAR(32) NOT NULL, meta CHAR(32) NOT NULL DEFAULT '', terms CHAR(32) NOT NULL DEFAULT '', PRIMARY KEY (id))" );
	if ( ! pirkoo_restore_has( $posts ) ) {
		return;
	}
	$wpdb->query(
		"INSERT INTO `{$dest}` (id, type, parent, title, post) SELECT ID, post_type, post_parent, post_title,
		MD5(CONCAT_WS(0x1f, post_title, post_content, post_excerpt, post_status, post_name, post_parent, menu_order, post_password, comment_status, ping_status, post_mime_type))
		FROM `{$posts}` WHERE post_type NOT IN (" . pirkoo_restore_quote( pirkoo_restore_skipped_types() ) . ')'
	);
	if ( pirkoo_restore_has( $meta ) ) {
		$wpdb->query(
			"UPDATE `{$dest}` d JOIN (SELECT post_id, MD5(GROUP_CONCAT(CONCAT(meta_key, 0x1e, meta_value) ORDER BY meta_key, meta_value SEPARATOR 0x1f)) AS h
			FROM `{$meta}` WHERE meta_key NOT IN (" . pirkoo_restore_quote( pirkoo_restore_volatile_meta() ) . ')
			GROUP BY post_id) m ON m.post_id = d.id SET d.meta = m.h'
		);
	}
	if ( pirkoo_restore_has( $rel ) ) {
		$wpdb->query( "UPDATE `{$dest}` d JOIN (SELECT object_id, MD5(GROUP_CONCAT(term_taxonomy_id ORDER BY term_taxonomy_id)) AS h FROM `{$rel}` GROUP BY object_id) r ON r.object_id = d.id SET d.terms = r.h" );
	}
}

/**
 * Terms of a set of tables, by term_taxonomy_id: taxonomy, name, slug, parent, description.
 *
 * @param string $tt    The term_taxonomy table.
 * @param string $terms The terms table.
 * @return array<int, array<string, string>>
 */
function pirkoo_restore_terms( $tt, $terms ) {
	global $wpdb;
	if ( ! pirkoo_restore_has( $tt ) || ! pirkoo_restore_has( $terms ) ) {
		return array();
	}
	$out = array();
	foreach ( (array) $wpdb->get_results( "SELECT x.term_taxonomy_id AS id, x.term_id, x.taxonomy, x.parent, x.description, t.name, t.slug FROM `{$tt}` x JOIN `{$terms}` t ON t.term_id = x.term_id LIMIT 50000", ARRAY_A ) as $row ) {
		$out[ (int) $row['id'] ] = $row;
	}
	return $out;
}

/**
 * The menu each menu item belongs to (its nav_menu term_taxonomy_id), in a set of tables.
 *
 * @param string $rel The term relationships table.
 * @param int[]  $tts The menus' term_taxonomy_ids.
 * @return array<int, int>
 */
function pirkoo_restore_menu_of( $rel, array $tts ) {
	global $wpdb;
	if ( array() === $tts || ! pirkoo_restore_has( $rel ) ) {
		return array();
	}
	$out = array();
	foreach ( (array) $wpdb->get_results( "SELECT object_id, term_taxonomy_id FROM `{$rel}` WHERE term_taxonomy_id IN (" . pirkoo_restore_ids_sql( $tts ) . ')', ARRAY_A ) as $row ) {
		$out[ (int) $row['object_id'] ] = (int) $row['term_taxonomy_id'];
	}
	return $out;
}

/**
 * Part "content": compares the backup with the site. Returns the items that changed or were
 * deleted (posts, terms, menus) and how many posts were created since.
 *
 * @return array{items: array<string, array{key: string, type: string, title: string, state: string}>, created: int}
 */
function pirkoo_restore_content_find() {
	global $wpdb;
	$back = pirkoo_restore_tmp( 'fp' );
	$live = pirkoo_restore_tmp( 'fplive' );
	$wpdb->query( 'SET SESSION group_concat_max_len = 100000000' );
	pirkoo_restore_fingerprint( $back, pirkoo_restore_tmp( 'posts' ), pirkoo_restore_tmp( 'postmeta' ), pirkoo_restore_tmp( 'term_relationships' ) );
	pirkoo_restore_fingerprint( $live, $wpdb->posts, $wpdb->postmeta, $wpdb->term_relationships );

	$diff  = array_merge(
		(array) $wpdb->get_results( "SELECT b.id, b.type, b.parent, b.title, 'deleted' AS state FROM `{$back}` b LEFT JOIN `{$live}` l ON l.id = b.id WHERE l.id IS NULL", ARRAY_A ),
		(array) $wpdb->get_results( "SELECT b.id, b.type, b.parent, b.title, 'changed' AS state FROM `{$back}` b JOIN `{$live}` l ON l.id = b.id WHERE b.post <> l.post OR b.meta <> l.meta OR b.terms <> l.terms", ARRAY_A )
	);
	$added = (array) $wpdb->get_results( "SELECT l.id, l.type, l.parent FROM `{$live}` l LEFT JOIN `{$back}` b ON b.id = l.id WHERE b.id IS NULL", ARRAY_A );

	$terms_then = pirkoo_restore_terms( pirkoo_restore_tmp( 'term_taxonomy' ), pirkoo_restore_tmp( 'terms' ) );
	$terms_now  = pirkoo_restore_terms( $wpdb->term_taxonomy, $wpdb->terms );
	$menus      = array();
	foreach ( $terms_then as $tt => $term ) {
		if ( 'nav_menu' === $term['taxonomy'] ) {
			$menus[] = $tt;
		}
	}
	$menu_then = pirkoo_restore_menu_of( pirkoo_restore_tmp( 'term_relationships' ), $menus );
	$menu_now  = pirkoo_restore_menu_of( $wpdb->term_relationships, $menus );

	$items   = array();
	$created = 0;
	$posts   = array();
	foreach ( $diff as $row ) {
		$posts[ (int) $row['id'] ] = $row;
	}
	foreach ( $posts as $id => $row ) {
		if ( 'product_variation' === $row['type'] ) {
			$parent = (int) $row['parent'];
			if ( ! isset( $items[ 'post:' . $parent ] ) && ! isset( $posts[ $parent ] ) ) {
				$items[ 'post:' . $parent ] = array(
					'key'   => 'post:' . $parent,
					'type'  => 'product',
					'title' => (string) $wpdb->get_var( $wpdb->prepare( "SELECT post_title FROM `{$back}` WHERE id = %d", $parent ) ),
					'state' => 'changed',
				);
			}
			continue;
		}
		if ( 'nav_menu_item' === $row['type'] ) {
			if ( isset( $menu_then[ $id ] ) ) {
				$items[ 'menu:' . $menu_then[ $id ] ] = array();
			}
			continue;
		}
		$items[ 'post:' . $id ] = array(
			'key'   => 'post:' . $id,
			'type'  => (string) $row['type'],
			'title' => (string) $row['title'],
			'state' => (string) $row['state'],
		);
	}
	foreach ( $added as $row ) {
		if ( 'nav_menu_item' === $row['type'] ) {
			if ( isset( $menu_now[ (int) $row['id'] ] ) ) {
				$items[ 'menu:' . $menu_now[ (int) $row['id'] ] ] = array();
			}
		} elseif ( 'product_variation' !== $row['type'] ) {
			++$created;
		}
	}
	foreach ( $terms_then as $tt => $term ) {
		$now     = isset( $terms_now[ $tt ] ) ? $terms_now[ $tt ] : null;
		$changed = null === $now || $now['name'] !== $term['name'] || $now['slug'] !== $term['slug'] || $now['parent'] !== $term['parent'] || $now['description'] !== $term['description'];
		$menu    = 'nav_menu' === $term['taxonomy'];
		$key     = ( $menu ? 'menu:' : 'term:' ) . $tt;
		if ( ! $changed && ! ( $menu && isset( $items[ $key ] ) ) ) {
			continue;
		}
		if ( ! $menu && in_array( $term['taxonomy'], pirkoo_restore_skipped_taxonomies(), true ) ) {
			continue;
		}
		$items[ $key ] = array(
			'key'   => $key,
			'type'  => $menu ? 'menu' : (string) $term['taxonomy'],
			'title' => (string) $term['name'],
			'state' => null === $now ? 'deleted' : 'changed',
		);
	}
	// A menu item of a menu the backup doesn't have, or an item marked for a menu that ended up without a term: drop.
	$items = array_filter(
		$items,
		static function ( $item ) {
			return array() !== $item;
		}
	);
	return array(
		'items'   => $items,
		'created' => $created,
	);
}

/**
 * The preview of part "content": counts and the items (at most 500).
 *
 * @param array{items: array<string, array{key: string, type: string, title: string, state: string}>, created: int} $found What pirkoo_restore_content_find found.
 * @return array<string, mixed>
 */
function pirkoo_restore_content_preview( array $found ) {
	$counts = array(
		'changed' => 0,
		'deleted' => 0,
	);
	foreach ( $found['items'] as $item ) {
		++$counts[ $item['state'] ];
	}
	$items = array_values( $found['items'] );
	usort(
		$items,
		static function ( $a, $b ) {
			return array( $a['type'], $a['title'] ) <=> array( $b['type'], $b['title'] );
		}
	);
	return array(
		'changed' => $counts['changed'],
		'deleted' => $counts['deleted'],
		'created' => $found['created'],
		'items'   => array_slice( $items, 0, 500 ),
	);
}

/**
 * Puts terms back as they are in the backup (term, taxonomy row, meta); for terms the site lost,
 * also their links to posts the site still has.
 *
 * @param int[] $tts The term_taxonomy_ids.
 * @return void
 */
function pirkoo_restore_put_terms( array $tts ) {
	global $wpdb;
	$tt_tmp = pirkoo_restore_tmp( 'term_taxonomy' );
	if ( array() === $tts || ! pirkoo_restore_has( $tt_tmp ) ) {
		return;
	}
	$in      = pirkoo_restore_ids_sql( $tts );
	$lost    = array_diff( array_map( 'intval', $tts ), array_map( 'intval', (array) $wpdb->get_col( "SELECT term_taxonomy_id FROM `{$wpdb->term_taxonomy}` WHERE term_taxonomy_id IN ({$in})" ) ) );
	$term_in = pirkoo_restore_ids_sql( array_map( 'intval', (array) $wpdb->get_col( "SELECT term_id FROM `{$tt_tmp}` WHERE term_taxonomy_id IN ({$in})" ) ) );
	foreach ( array(
		'terms'         => "term_id IN ({$term_in})",
		'term_taxonomy' => "term_taxonomy_id IN ({$in})",
	) as $name => $where ) {
		$columns = pirkoo_restore_columns( $wpdb->prefix . $name, pirkoo_restore_tmp( $name ) );
		if ( '' !== $columns ) {
			$wpdb->query( "REPLACE INTO `{$wpdb->prefix}{$name}` ({$columns}) SELECT {$columns} FROM `" . pirkoo_restore_tmp( $name ) . "` WHERE {$where}" );
		}
	}
	if ( pirkoo_restore_has( pirkoo_restore_tmp( 'termmeta' ) ) ) {
		$wpdb->query( "DELETE FROM `{$wpdb->termmeta}` WHERE term_id IN ({$term_in})" );
		$wpdb->query( "INSERT INTO `{$wpdb->termmeta}` (term_id, meta_key, meta_value) SELECT term_id, meta_key, meta_value FROM `" . pirkoo_restore_tmp( 'termmeta' ) . "` WHERE term_id IN ({$term_in})" );
	}
	$rel = pirkoo_restore_tmp( 'term_relationships' );
	if ( array() !== $lost && pirkoo_restore_has( $rel ) ) {
		$wpdb->query( "INSERT IGNORE INTO `{$wpdb->term_relationships}` (object_id, term_taxonomy_id, term_order) SELECT r.object_id, r.term_taxonomy_id, r.term_order FROM `{$rel}` r JOIN `{$wpdb->posts}` p ON p.ID = r.object_id WHERE r.term_taxonomy_id IN (" . pirkoo_restore_ids_sql( $lost ) . ')' );
	}
	pirkoo_restore_recount( $tts );
}

/**
 * Recounts terms' posts.
 *
 * @param int[] $tts The term_taxonomy_ids.
 * @return void
 */
function pirkoo_restore_recount( array $tts ) {
	global $wpdb;
	if ( array() === $tts ) {
		return;
	}
	$by = array();
	foreach ( (array) $wpdb->get_results( "SELECT term_taxonomy_id AS id, term_id, taxonomy FROM `{$wpdb->term_taxonomy}` WHERE term_taxonomy_id IN (" . pirkoo_restore_ids_sql( $tts ) . ')', ARRAY_A ) as $row ) {
		$by[ $row['taxonomy'] ][] = (int) $row['id'];
		clean_term_cache( (int) $row['term_id'], $row['taxonomy'] );
	}
	foreach ( $by as $taxonomy => $ids ) {
		if ( taxonomy_exists( $taxonomy ) ) {
			wp_update_term_count_now( $ids, $taxonomy );
		}
	}
}

/**
 * Puts posts back as they are in the backup: the row, its meta (keeping the live stock, sales and
 * other volatile meta of a post the site still has), its terms (adding back terms the site lost)
 * and, for products, their lookup row.
 *
 * @param int[] $ids The posts.
 * @return void
 */
function pirkoo_restore_put_posts( array $ids ) {
	global $wpdb;
	$tmp = pirkoo_restore_tmp( 'posts' );
	if ( array() === $ids || ! pirkoo_restore_has( $tmp ) ) {
		return;
	}
	$in       = pirkoo_restore_ids_sql( $ids );
	$have     = array_map( 'intval', (array) $wpdb->get_col( "SELECT ID FROM `{$wpdb->posts}` WHERE ID IN ({$in})" ) );
	$lost     = array_diff( array_map( 'intval', $ids ), $have );
	$have_in  = pirkoo_restore_ids_sql( $have );
	$lost_in  = pirkoo_restore_ids_sql( $lost );
	$volatile = pirkoo_restore_quote( pirkoo_restore_volatile_meta() );
	$columns  = pirkoo_restore_columns( $wpdb->posts, $tmp );
	if ( '' === $columns ) {
		return;
	}
	$wpdb->query( "REPLACE INTO `{$wpdb->posts}` ({$columns}) SELECT {$columns} FROM `{$tmp}` WHERE ID IN ({$in})" );

	$meta = pirkoo_restore_tmp( 'postmeta' );
	if ( pirkoo_restore_has( $meta ) ) {
		$wpdb->query( "DELETE FROM `{$wpdb->postmeta}` WHERE post_id IN ({$have_in}) AND meta_key NOT IN ({$volatile})" );
		$wpdb->query( "INSERT INTO `{$wpdb->postmeta}` (post_id, meta_key, meta_value) SELECT post_id, meta_key, meta_value FROM `{$meta}` WHERE post_id IN ({$have_in}) AND meta_key NOT IN ({$volatile})" );
		$wpdb->query( "INSERT INTO `{$wpdb->postmeta}` (post_id, meta_key, meta_value) SELECT post_id, meta_key, meta_value FROM `{$meta}` WHERE post_id IN ({$lost_in})" );
	}

	$rel = pirkoo_restore_tmp( 'term_relationships' );
	if ( pirkoo_restore_has( $rel ) ) {
		$old = array_map( 'intval', (array) $wpdb->get_col( "SELECT DISTINCT term_taxonomy_id FROM `{$wpdb->term_relationships}` WHERE object_id IN ({$in})" ) );
		$new = array_map( 'intval', (array) $wpdb->get_col( "SELECT DISTINCT term_taxonomy_id FROM `{$rel}` WHERE object_id IN ({$in})" ) );
		$wpdb->query( "DELETE FROM `{$wpdb->term_relationships}` WHERE object_id IN ({$in})" );
		$wpdb->query( "INSERT IGNORE INTO `{$wpdb->term_relationships}` (object_id, term_taxonomy_id, term_order) SELECT object_id, term_taxonomy_id, term_order FROM `{$rel}` WHERE object_id IN ({$in})" );
		$missing = array_diff( $new, array_map( 'intval', (array) $wpdb->get_col( "SELECT term_taxonomy_id FROM `{$wpdb->term_taxonomy}` WHERE term_taxonomy_id IN (" . pirkoo_restore_ids_sql( $new ) . ')' ) ) );
		if ( array() !== $missing ) {
			pirkoo_restore_put_terms( $missing );
		}
		pirkoo_restore_recount( array_merge( $old, $new ) );
	}

	$lookup = 'wc_product_meta_lookup';
	if ( pirkoo_restore_has( $wpdb->prefix . $lookup ) && pirkoo_restore_has( pirkoo_restore_tmp( $lookup ) ) ) {
		$all = array_map( 'trim', explode( ',', str_replace( '`', '', pirkoo_restore_columns( $wpdb->prefix . $lookup, pirkoo_restore_tmp( $lookup ) ) ) ) );
		$set = array();
		foreach ( array_diff( $all, array( 'product_id', 'stock_quantity', 'stock_status', 'total_sales', 'average_rating', 'rating_count' ) ) as $column ) {
			$set[] = "l.`{$column}` = b.`{$column}`";
		}
		if ( array() !== $set ) {
			$wpdb->query( "UPDATE `{$wpdb->prefix}{$lookup}` l JOIN `" . pirkoo_restore_tmp( $lookup ) . '` b ON b.product_id = l.product_id SET ' . implode( ', ', $set ) . " WHERE l.product_id IN ({$have_in})" );
		}
		pirkoo_restore_add( $lookup, "t.product_id IN ({$lost_in})" );
	}
	foreach ( array_map( 'intval', $ids ) as $id ) {
		clean_post_cache( $id );
		if ( function_exists( 'wc_delete_product_transients' ) ) {
			wc_delete_product_transients( $id );
		}
	}
}

/**
 * Applies part "content": the chosen items (keys from the preview), or all. Returns how many.
 *
 * @param bool     $all  Whether to restore every item.
 * @param string[] $keys The items to restore.
 * @return array<string, int>
 */
function pirkoo_restore_apply_content( $all, array $keys ) {
	global $wpdb;
	$found = pirkoo_restore_content_find();
	$posts = array();
	$terms = array();
	$menus = array();
	$done  = 0;
	foreach ( $found['items'] as $key => $item ) {
		if ( ! $all && ! in_array( $key, $keys, true ) ) {
			continue;
		}
		list( $kind, $id ) = explode( ':', $key, 2 );
		if ( 'post' === $kind ) {
			$posts[] = (int) $id;
		} elseif ( 'term' === $kind ) {
			$terms[] = (int) $id;
		} else {
			$menus[] = (int) $id;
		}
		++$done;
	}
	pirkoo_restore_put_terms( array_merge( $terms, $menus ) );
	// A product comes back with its variations; a menu with its items, and without the items added since.
	$back = pirkoo_restore_tmp( 'fp' );
	if ( array() !== $posts ) {
		$posts = array_merge( $posts, array_map( 'intval', (array) $wpdb->get_col( "SELECT id FROM `{$back}` WHERE type = 'product_variation' AND parent IN (" . pirkoo_restore_ids_sql( $posts ) . ')' ) ) );
	}
	if ( array() !== $menus ) {
		$then  = array_keys( pirkoo_restore_menu_of( pirkoo_restore_tmp( 'term_relationships' ), $menus ) );
		$now   = array_keys( pirkoo_restore_menu_of( $wpdb->term_relationships, $menus ) );
		$posts = array_merge( $posts, $then );
		foreach ( array_diff( $now, $then ) as $extra ) {
			if ( 'nav_menu_item' === get_post_type( $extra ) ) {
				wp_delete_post( $extra, true );
			}
		}
	}
	pirkoo_restore_put_posts( $posts );
	wp_cache_flush();
	return array( 'items' => $done );
}
