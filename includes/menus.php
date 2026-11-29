<?php
/**
 * Classic menus (PIRKOO-18; owner decision of 27 Nov 2026): the agency's client changes the store's
 * classic WordPress menus from Pirkoo, without wp-admin. Block-theme navigation (wp_navigation) is
 * out of scope. New items link only to existing pages, products, product categories or a custom
 * address; no page is created.
 *
 * @package Pirkoo
 */

defined( 'ABSPATH' ) || exit;

/**
 * The most items a menu saved from Pirkoo holds.
 */
const PIRKOO_MENU_MAX_ITEMS = 300;

/**
 * POST /pirkoo/v1/menus (signed): the app's menu requests, by "action":
 *
 * - list: the classic menus with their items, where each is shown (locations), and whether the
 *   theme uses classic menus at all (classic) or is a block theme (block_theme);
 * - search {kind: page|product|product_cat, query}: up to 20 published pages, products or
 *   product categories to add;
 * - save {menu, items}: the menu becomes items, in their order. Each item is {key, id, parent,
 *   title, object, object_id, url}: id is an item of the menu to keep (0 for a new one), parent the
 *   key of an earlier item it's under (or ""), object page|product|product_cat|custom (or, to put
 *   back an item the menu had, its own type). Items of the menu not sent are removed.
 *
 * @param WP_REST_Request $request The request.
 * @return array<string, mixed>|WP_Error
 */
function pirkoo_rest_menus( WP_REST_Request $request ) {
	$params = $request->get_json_params();
	$params = is_array( $params ) ? $params : array();
	$action = isset( $params['action'] ) ? $params['action'] : '';
	switch ( $action ) {
		case 'list':
			$menus = array();
			foreach ( wp_get_nav_menus() as $menu ) {
				$menus[] = pirkoo_menu_answer( $menu );
			}
			return array(
				'menus'       => $menus,
				'classic'     => current_theme_supports( 'menus' ) || array() !== get_registered_nav_menus(),
				'block_theme' => function_exists( 'wp_is_block_theme' ) && wp_is_block_theme(),
			);
		case 'search':
			return pirkoo_menu_search( $params );
		case 'save':
			if ( ! pirkoo_lock() ) {
				return new WP_Error( 'pirkoo_busy', 'Another Pirkoo task is running.', array( 'status' => 409 ) );
			}
			try {
				return pirkoo_menu_save( $params );
			} finally {
				pirkoo_unlock();
			}
	}
	return new WP_Error( 'pirkoo_invalid_menu', 'Unknown action.', array( 'status' => 400 ) );
}

/**
 * A menu as the app reads it.
 *
 * @param WP_Term $menu The menu.
 * @return array<string, mixed>
 */
function pirkoo_menu_answer( $menu ) {
	$registered = get_registered_nav_menus();
	$locations  = array();
	foreach ( get_nav_menu_locations() as $location => $menu_id ) {
		if ( (int) $menu_id === (int) $menu->term_id && isset( $registered[ $location ] ) ) {
			$locations[] = (string) $registered[ $location ];
		}
	}
	$items = array();
	foreach ( pirkoo_menu_items( (int) $menu->term_id ) as $item ) {
		$items[] = array(
			'id'        => (int) $item->ID,
			'parent'    => (int) $item->menu_item_parent,
			'title'     => wp_strip_all_tags( (string) $item->title ),
			'type'      => (string) $item->type,
			'object'    => (string) $item->object,
			'object_id' => (int) $item->object_id,
			'url'       => (string) $item->url,
			'kind'      => isset( $item->type_label ) ? wp_strip_all_tags( (string) $item->type_label ) : '',
		);
	}
	return array(
		'id'        => (int) $menu->term_id,
		'name'      => (string) $menu->name,
		'locations' => $locations,
		'items'     => $items,
	);
}

/**
 * A menu's items, in order, set up (title, address, type label).
 *
 * @param int $menu_id The menu.
 * @return array<int, object>
 */
function pirkoo_menu_items( $menu_id ) {
	$items = wp_get_nav_menu_items(
		$menu_id,
		array(
			'post_status'            => 'any',
			'update_menu_item_cache' => true,
		)
	);
	return is_array( $items ) ? array_values( $items ) : array();
}

/**
 * Published pages, products or product categories whose title has the query, for the app's list
 * of things to add.
 *
 * @param array<string, mixed> $params The request.
 * @return array<string, mixed>|WP_Error
 */
function pirkoo_menu_search( array $params ) {
	$kind  = isset( $params['kind'] ) ? $params['kind'] : '';
	$query = isset( $params['query'] ) && is_string( $params['query'] ) ? mb_substr( sanitize_text_field( $params['query'] ), 0, 100 ) : '';
	$out   = array();
	if ( 'product_cat' === $kind ) {
		if ( ! taxonomy_exists( 'product_cat' ) ) {
			return array( 'results' => array() );
		}
		$terms = get_terms(
			array(
				'taxonomy'   => 'product_cat',
				'hide_empty' => false,
				'number'     => 20,
				'search'     => $query,
				'orderby'    => 'name',
			)
		);
		foreach ( is_array( $terms ) ? $terms : array() as $term ) {
			$link  = get_term_link( $term );
			$out[] = array(
				'object_id' => (int) $term->term_id,
				'title'     => (string) $term->name,
				'url'       => is_string( $link ) ? $link : '',
			);
		}
		return array( 'results' => $out );
	}
	if ( ! in_array( $kind, array( 'page', 'product' ), true ) ) {
		return new WP_Error( 'pirkoo_invalid_menu', 'Search pages, products or product categories.', array( 'status' => 400 ) );
	}
	if ( ! post_type_exists( $kind ) ) {
		return array( 'results' => array() );
	}
	$posts = get_posts(
		array(
			'post_type'        => $kind,
			'post_status'      => 'publish',
			's'                => $query,
			'posts_per_page'   => 20,
			'orderby'          => '' === $query ? 'title' : 'relevance',
			'order'            => 'ASC',
			'suppress_filters' => false,
		)
	);
	foreach ( $posts as $post ) {
		$out[] = array(
			'object_id' => (int) $post->ID,
			'title'     => wp_strip_all_tags( get_the_title( $post ) ),
			'url'       => (string) get_permalink( $post ),
		);
	}
	return array( 'results' => $out );
}

/**
 * Saves a menu as the app sent it (see pirkoo_rest_menus).
 *
 * @param array<string, mixed> $params The request.
 * @return array<string, mixed>|WP_Error
 */
function pirkoo_menu_save( array $params ) {
	$menu = isset( $params['menu'] ) && is_int( $params['menu'] ) ? wp_get_nav_menu_object( $params['menu'] ) : false;
	if ( ! $menu instanceof WP_Term ) {
		return new WP_Error( 'pirkoo_unknown_menu', 'No such menu.', array( 'status' => 404 ) );
	}
	$items = isset( $params['items'] ) && is_array( $params['items'] ) ? array_values( $params['items'] ) : null;
	if ( null === $items || count( $items ) > PIRKOO_MENU_MAX_ITEMS ) {
		return new WP_Error( 'pirkoo_invalid_menu', 'A menu is a list of at most ' . PIRKOO_MENU_MAX_ITEMS . ' items.', array( 'status' => 400 ) );
	}
	$menu_id  = (int) $menu->term_id;
	$existing = array();
	foreach ( pirkoo_menu_items( $menu_id ) as $item ) {
		$existing[ (int) $item->ID ] = $item;
	}

	// Check everything before changing anything, so a refused save leaves the menu as it was.
	$plan = array();
	$keys = array();
	foreach ( $items as $i => $raw ) {
		$item = pirkoo_menu_plan_item( $raw, $existing, $keys );
		if ( is_wp_error( $item ) ) {
			return new WP_Error( $item->get_error_code(), 'Item ' . ( $i + 1 ) . ': ' . $item->get_error_message(), array( 'status' => 400 ) );
		}
		$keys[ $item['key'] ] = true;
		$plan[]               = $item;
	}

	$ids  = array();
	$kept = array();
	foreach ( $plan as $position => $item ) {
		$args = $item['args'];
		// The parent is the item saved for its key; its id is known only now for a new one.
		$args['menu-item-parent-id'] = '' !== $item['parent'] && isset( $ids[ $item['parent'] ] ) ? $ids[ $item['parent'] ] : 0;
		$args['menu-item-position']  = $position + 1;
		$args['menu-item-status']    = 'publish';
		$id                          = wp_update_nav_menu_item( $menu_id, $item['id'], $args );
		if ( is_wp_error( $id ) ) {
			return new WP_Error( 'pirkoo_menu_failed', $id->get_error_message(), array( 'status' => 500 ) );
		}
		$ids[ $item['key'] ] = (int) $id;
		$kept[ (int) $id ]   = true;
	}
	foreach ( array_keys( $existing ) as $id ) {
		if ( ! isset( $kept[ $id ] ) ) {
			wp_delete_post( $id, true );
		}
	}
	pirkoo_purge_page_caches();
	return pirkoo_menu_answer( $menu );
}

/**
 * One item of a save, checked: its key, the item it keeps (0 for a new one), its parent's key and
 * the arguments for wp_update_nav_menu_item, but the parent and position.
 *
 * @param mixed               $raw      The item as sent.
 * @param array<int, object>  $existing The menu's items, by id.
 * @param array<string, bool> $keys     The keys of the items before it.
 * @return array{key: string, id: int, parent: string, args: array<string, mixed>}|WP_Error
 */
function pirkoo_menu_plan_item( $raw, array $existing, array $keys ) {
	if ( ! is_array( $raw ) ) {
		return new WP_Error( 'pirkoo_invalid_menu', 'Not an item.' );
	}
	$key    = isset( $raw['key'] ) && is_string( $raw['key'] ) && '' !== $raw['key'] ? substr( $raw['key'], 0, 64 ) : '';
	$parent = isset( $raw['parent'] ) && is_string( $raw['parent'] ) ? $raw['parent'] : '';
	if ( '' === $key || isset( $keys[ $key ] ) ) {
		return new WP_Error( 'pirkoo_invalid_menu', 'Each item needs its own key.' );
	}
	if ( '' !== $parent && ! isset( $keys[ $parent ] ) ) {
		return new WP_Error( 'pirkoo_invalid_menu', 'An item can only be under an item before it.' );
	}
	$title = isset( $raw['title'] ) && is_string( $raw['title'] ) ? mb_substr( trim( sanitize_text_field( $raw['title'] ) ), 0, 200 ) : '';
	$id    = isset( $raw['id'] ) && is_int( $raw['id'] ) ? $raw['id'] : 0;

	if ( $id > 0 && isset( $existing[ $id ] ) ) {
		// An item the menu has: only its title, place and (for a custom link) address change.
		$item = $existing[ $id ];
		$url  = (string) $item->url;
		if ( 'custom' === $item->type && isset( $raw['url'] ) ) {
			$url = pirkoo_menu_url( $raw['url'] );
			if ( '' === $url ) {
				return new WP_Error( 'pirkoo_invalid_menu', 'A link needs an http or https address.' );
			}
		}
		if ( '' === $title ) {
			$title = (string) $item->title;
		}
		return array(
			'key'    => $key,
			'id'     => $id,
			'parent' => $parent,
			'args'   => array(
				'menu-item-object-id'   => (int) $item->object_id,
				'menu-item-object'      => (string) $item->object,
				'menu-item-type'        => (string) $item->type,
				'menu-item-title'       => $title,
				'menu-item-url'         => $url,
				'menu-item-description' => (string) $item->description,
				'menu-item-attr-title'  => (string) $item->attr_title,
				'menu-item-target'      => (string) $item->target,
				'menu-item-classes'     => implode( ' ', array_filter( (array) $item->classes ) ),
				'menu-item-xfn'         => (string) $item->xfn,
			),
		);
	}

	// A new item, or one put back (Undo) after it was removed: it gets a new id.
	$object    = isset( $raw['object'] ) && is_string( $raw['object'] ) ? $raw['object'] : '';
	$object_id = isset( $raw['object_id'] ) && is_int( $raw['object_id'] ) ? $raw['object_id'] : 0;
	$restore   = $id > 0;
	if ( ! $restore && ! in_array( $object, array( 'page', 'product', 'product_cat', 'custom' ), true ) ) {
		return new WP_Error( 'pirkoo_invalid_menu', 'A new item links to a page, a product, a product category or an address.' );
	}
	$args = array(
		'menu-item-title'  => $title,
		'menu-item-object' => $object,
	);
	if ( 'custom' === $object ) {
		$url = pirkoo_menu_url( isset( $raw['url'] ) ? $raw['url'] : '' );
		if ( '' === $url || '' === $title ) {
			return new WP_Error( 'pirkoo_invalid_menu', 'A link needs a title and an http or https address.' );
		}
		$args['menu-item-type'] = 'custom';
		$args['menu-item-url']  = $url;
	} elseif ( taxonomy_exists( $object ) ) {
		$tax  = get_taxonomy( $object );
		$term = get_term( $object_id, $object );
		if ( ! $tax || ! $tax->public || ! $term instanceof WP_Term ) {
			return new WP_Error( 'pirkoo_invalid_menu', 'No such category.' );
		}
		$args['menu-item-type']      = 'taxonomy';
		$args['menu-item-object-id'] = $object_id;
	} elseif ( post_type_exists( $object ) ) {
		$type = get_post_type_object( $object );
		$post = get_post( $object_id );
		if ( ! $type || ! $type->public || ! $post instanceof WP_Post || $post->post_type !== $object || 'publish' !== $post->post_status ) {
			return new WP_Error( 'pirkoo_invalid_menu', 'No such published page or product.' );
		}
		$args['menu-item-type']      = 'post_type';
		$args['menu-item-object-id'] = $object_id;
	} else {
		return new WP_Error( 'pirkoo_invalid_menu', 'Unknown item type.' );
	}
	return array(
		'key'    => $key,
		'id'     => 0,
		'parent' => $parent,
		'args'   => $args,
	);
}

/**
 * An http or https address from the request, or "" when it isn't one.
 *
 * @param mixed $raw The address as sent.
 * @return string
 */
function pirkoo_menu_url( $raw ) {
	if ( ! is_string( $raw ) || strlen( $raw ) > 2000 ) {
		return '';
	}
	$url    = esc_url_raw( trim( $raw ), array( 'http', 'https' ) );
	$scheme = wp_parse_url( $url, PHP_URL_SCHEME );
	return in_array( $scheme, array( 'http', 'https' ), true ) ? $url : '';
}
