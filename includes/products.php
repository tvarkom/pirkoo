<?php
/**
 * Product management from app.pirkoo.com (PIRKOO-241, owner decision PIRKOO-237 of 8 Dec 2026):
 * the signed route /product, which reads a product for the app's form, lists what a form may choose
 * from (categories, tax classes, attributes and the store's media library) and creates, changes or
 * trashes simple and variable products through WooCommerce's own objects.
 *
 * The app decides who may change what (Owners and Admins everything, Members and Customers only an
 * existing product's stock, descriptions and categories); this route repeats the field checks so no
 * request can write something the app's forms don't offer. Every change is checked whole before
 * anything is saved: an invalid price, attribute or variation leaves the product as it was.
 *
 * No image is uploaded or fetched from outside the store: the form chooses an image already in the
 * store's media library by id, and the app only ever sees that attachment's id and addresses. A
 * request carries the product's modified time as the app last saw it; a newer store copy gets 409
 * with the current record, and nothing changes.
 *
 * @package Pirkoo
 */

defined( 'ABSPATH' ) || exit;

/** The longest texts a product may carry, in bytes. */
const PIRKOO_PRODUCT_MAX_NAME  = 200;
const PIRKOO_PRODUCT_MAX_SLUG  = 200;
const PIRKOO_PRODUCT_MAX_TEXT  = 20000;
const PIRKOO_PRODUCT_MAX_SHORT = 5000;
const PIRKOO_PRODUCT_MAX_SKU   = 100;

/** The most attributes, options, variations, categories, gallery images and tags one save takes. */
const PIRKOO_PRODUCT_MAX_ATTRIBUTES = 30;
const PIRKOO_PRODUCT_MAX_OPTIONS    = 50;
const PIRKOO_PRODUCT_MAX_VARIATIONS = 200;
const PIRKOO_PRODUCT_MAX_CATEGORIES = 200;
const PIRKOO_PRODUCT_MAX_GALLERY    = 20;
const PIRKOO_PRODUCT_MAX_TAGS       = 100;

/** A price's largest whole part and a stock quantity's range. */
const PIRKOO_PRODUCT_MAX_PRICE = 1000000000;
const PIRKOO_PRODUCT_MAX_STOCK = 1000000;

/** The media list's page size and the most pages a search walks. */
const PIRKOO_PRODUCT_MEDIA_PER_PAGE = 50;
const PIRKOO_PRODUCT_MEDIA_MAX_PAGE = 200;

/** The statuses a product may be given from Pirkoo (trash only through delete). */
const PIRKOO_PRODUCT_STATUSES = array( 'publish', 'draft', 'pending', 'private' );

/** The statuses a variation may be given. */
const PIRKOO_PRODUCT_VARIATION_STATUSES = array( 'publish', 'draft', 'private' );

/** A product's tax statuses, and its stock statuses. */
const PIRKOO_PRODUCT_TAX_STATUSES = array( 'taxable', 'shipping', 'none' );

/**
 * POST /pirkoo/v1/product {"action", …}.
 *
 * - get {"product_id"}: the product with everything the form edits.
 * - options {}: the store's categories, tax classes and global attributes with their terms.
 * - media {"search", "page"}: the store's image attachments, newest first.
 * - save {"product_id", "modified", …}: creates (product_id 0) or changes a product; only the fields
 *   sent change. "modified" is the product's time as the app saw it.
 * - delete {"product_id", "modified"}: moves a product to the trash.
 *
 * @param WP_REST_Request $request The request.
 * @return array<string, mixed>|WP_Error
 */
function pirkoo_rest_product( WP_REST_Request $request ) {
	$params = $request->get_json_params();
	$params = is_array( $params ) ? $params : array();
	$action = isset( $params['action'] ) && is_string( $params['action'] ) ? $params['action'] : '';
	switch ( $action ) {
		case 'get':
			return pirkoo_product_read( $params );
		case 'options':
			return pirkoo_product_options();
		case 'media':
			return pirkoo_product_media( $params );
		case 'save':
			return pirkoo_product_save( $params );
		case 'delete':
			return pirkoo_product_delete( $params );
	}
	return new WP_Error( 'pirkoo_invalid_product_action', 'Unknown action.', array( 'status' => 400 ) );
}

/**
 * The product a request names, when it is one the form may edit.
 *
 * @param array<string, mixed> $params The request.
 * @return WC_Product|WP_Error
 */
function pirkoo_product_named( array $params ) {
	$id = isset( $params['product_id'] ) && is_int( $params['product_id'] ) ? $params['product_id'] : 0;
	if ( $id <= 0 ) {
		return new WP_Error( 'pirkoo_unknown_product', 'No such product.', array( 'status' => 404 ) );
	}
	$product = wc_get_product( $id );
	if ( ! $product instanceof WC_Product || $product->get_parent_id() > 0 || ! in_array( $product->get_type(), array( 'simple', 'variable' ), true ) || 'trash' === $product->get_status() ) {
		return new WP_Error( 'pirkoo_unknown_product', 'No such product.', array( 'status' => 404 ) );
	}
	return $product;
}

/**
 * The 409 answer when the product changed since the app's copy ("modified", Unix seconds), or null.
 *
 * @param WC_Product           $product The product.
 * @param array<string, mixed> $params  The request.
 * @return WP_Error|null
 */
function pirkoo_product_conflict( WC_Product $product, array $params ) {
	$seen = isset( $params['modified'] ) && is_int( $params['modified'] ) ? $params['modified'] : -1;
	if ( pirkoo_sync_time( $product->get_date_modified() ) !== $seen ) {
		return pirkoo_product_changed( $product );
	}
	// A variation changed in the store since the form read the product: its own modified time
	// doesn't move the parent's, so the count and the latest variation's time are checked too.
	if ( $product instanceof WC_Product_Variable && ( isset( $params['variations_count'] ) || isset( $params['variations_modified'] ) ) ) {
		$children = $product->get_children();
		$latest   = 0;
		foreach ( $children as $child_id ) {
			$child = wc_get_product( $child_id );
			if ( $child instanceof WC_Product_Variation ) {
				$latest = max( $latest, pirkoo_sync_time( $child->get_date_modified() ) );
			}
		}
		$count_ok    = ! isset( $params['variations_count'] ) || ( is_int( $params['variations_count'] ) && count( $children ) === $params['variations_count'] );
		$modified_ok = ! isset( $params['variations_modified'] ) || ( is_int( $params['variations_modified'] ) && $latest === $params['variations_modified'] );
		if ( ! $count_ok || ! $modified_ok ) {
			return pirkoo_product_changed( $product );
		}
	}
	return null;
}

/**
 * The 409 answer with the store's current product, for a conflict.
 *
 * @param WC_Product $product The product.
 * @return WP_Error
 */
function pirkoo_product_changed( WC_Product $product ) {
	return new WP_Error(
		'pirkoo_changed',
		'The product changed in the store since it was loaded.',
		array(
			'status'  => 409,
			'product' => pirkoo_product_record( $product ),
		)
	);
}

/**
 * GET-shaped action: the product as the form edits it.
 *
 * @param array<string, mixed> $params The request.
 * @return array<string, mixed>|WP_Error
 */
function pirkoo_product_read( array $params ) {
	$product = pirkoo_product_named( $params );
	if ( is_wp_error( $product ) ) {
		return $product;
	}
	return array( 'product' => pirkoo_product_edit( $product ) );
}

/**
 * A product with everything the app's edit form shows.
 *
 * @param WC_Product $product The product.
 * @return array<string, mixed>
 */
function pirkoo_product_edit( WC_Product $product ) {
	$categories = array();
	foreach ( $product->get_category_ids() as $id ) {
		$term = get_term( (int) $id, 'product_cat' );
		if ( $term instanceof WP_Term ) {
			$categories[] = array(
				'id'   => (int) $term->term_id,
				'name' => $term->name,
			);
		}
	}
	$tags = array();
	foreach ( $product->get_tag_ids() as $id ) {
		$term = get_term( (int) $id, 'product_tag' );
		if ( $term instanceof WP_Term ) {
			$tags[] = array(
				'id'   => (int) $term->term_id,
				'name' => $term->name,
			);
		}
	}
	$image   = $product->get_image_id() ? pirkoo_product_media_item( (int) $product->get_image_id() ) : null;
	$gallery = array();
	foreach ( $product->get_gallery_image_ids() as $id ) {
		$item = pirkoo_product_media_item( (int) $id );
		if ( is_array( $item ) ) {
			$gallery[] = $item;
		}
	}
	$variations = array();
	if ( $product instanceof WC_Product_Variable ) {
		$names = pirkoo_product_attribute_names( $product );
		foreach ( $product->get_children() as $child_id ) {
			$child = wc_get_product( $child_id );
			if ( ! $child instanceof WC_Product_Variation ) {
				continue;
			}
			$variation_attributes = array();
			foreach ( $child->get_variation_attributes( false ) as $name => $attribute_value ) {
				$variation_attributes[ $names[ (string) $name ] ?? (string) $name ] = (string) $attribute_value;
			}
			$variations[] = array(
				'id'             => $child->get_id(),
				'attributes'     => (object) $variation_attributes,
				'sku'            => $child->get_sku(),
				'regular_price'  => $child->get_regular_price(),
				'sale_price'     => $child->get_sale_price(),
				'manage_stock'   => (bool) $child->get_manage_stock(),
				'stock_quantity' => $child->get_manage_stock() ? $child->get_stock_quantity() : null,
				'stock_status'   => $child->get_stock_status(),
				'status'         => $child->get_status(),
				'modified'       => pirkoo_sync_time( $child->get_date_modified() ),
			);
		}
	}
	$quantity = $product->get_manage_stock() ? $product->get_stock_quantity() : null;
	return array(
		'id'                => $product->get_id(),
		'type'              => $product->get_type(),
		'status'            => $product->get_status(),
		'name'              => $product->get_name(),
		'slug'              => $product->get_slug(),
		'description'       => $product->get_description(),
		'short_description' => $product->get_short_description(),
		'sku'               => $product->get_sku(),
		'regular_price'     => $product->get_regular_price(),
		'sale_price'        => $product->get_sale_price(),
		'tax_status'        => $product->get_tax_status(),
		'tax_class'         => $product->get_tax_class(),
		'manage_stock'      => (bool) $product->get_manage_stock(),
		'stock_quantity'    => is_numeric( $quantity ) ? (int) $quantity : null,
		'stock_status'      => $product->get_stock_status(),
		'backorders'        => $product->get_backorders(),
		'categories'        => $categories,
		'tags'              => $tags,
		'image'             => $image,
		'gallery'           => $gallery,
		'attributes'        => pirkoo_product_edit_attributes( $product ),
		'variations'        => $variations,
		'permalink'         => 'publish' === $product->get_status() ? (string) get_permalink( $product->get_id() ) : '',
		'modified'          => pirkoo_sync_time( $product->get_date_modified() ),
	);
}

/**
 * The attributes' stored keys → the names the product gives them: WooCommerce stores a custom
 * attribute under sanitize_title(name) ("size"), while the form and its variations use "Size".
 *
 * @param WC_Product $product The product.
 * @return array<string, string>
 */
function pirkoo_product_attribute_names( WC_Product $product ) {
	$names = array();
	foreach ( $product->get_attributes() as $key => $attribute ) {
		if ( $attribute instanceof WC_Product_Attribute ) {
			$names[ (string) $key ] = $attribute->get_name();
		}
	}
	return $names;
}

/**
 * A product's attributes as the form edits them. A taxonomy attribute's options are its terms'
 * slugs with their names; a custom attribute's options are its values.
 *
 * @param WC_Product $product The product.
 * @return array<int, array<string, mixed>>
 */
function pirkoo_product_edit_attributes( WC_Product $product ) {
	$attributes = array();
	foreach ( $product->get_attributes() as $attribute ) {
		if ( ! $attribute instanceof WC_Product_Attribute ) {
			continue;
		}
		$options = array();
		if ( $attribute->is_taxonomy() ) {
			foreach ( $attribute->get_options() as $term_id ) {
				$term = get_term( (int) $term_id, $attribute->get_name() );
				if ( $term instanceof WP_Term ) {
					$options[] = array(
						'value' => $term->slug,
						'label' => $term->name,
					);
				}
			}
		} else {
			foreach ( $attribute->get_options() as $option ) {
				$options[] = array(
					'value' => (string) $option,
					'label' => (string) $option,
				);
			}
		}
		$attributes[] = array(
			'name'      => $attribute->get_name(),
			'label'     => wc_attribute_label( $attribute->get_name(), $product ),
			'taxonomy'  => (bool) $attribute->is_taxonomy(),
			'visible'   => (bool) $attribute->get_visible(),
			'variation' => (bool) $attribute->get_variation(),
			'options'   => $options,
		);
	}
	return $attributes;
}

/**
 * A product in the shape /sync sends, with a variable product's variations: what the app keeps.
 *
 * @param WC_Product $product The product.
 * @return array<string, mixed>
 */
function pirkoo_product_record( WC_Product $product ) {
	$record = pirkoo_sync_product( $product );
	if ( $product instanceof WC_Product_Variable ) {
		$record['variations'] = array();
		foreach ( $product->get_children() as $child_id ) {
			$child = wc_get_product( $child_id );
			if ( $child instanceof WC_Product_Variation ) {
				$record['variations'][] = pirkoo_sync_product( $child );
			}
		}
	}
	return $record;
}

/**
 * The store's categories, tax classes and global attributes with their terms.
 *
 * @return array<string, mixed>|WP_Error
 */
function pirkoo_product_options() {
	$categories = get_terms(
		array(
			'taxonomy'   => 'product_cat',
			'hide_empty' => false,
			'number'     => 1000,
			'orderby'    => 'name',
			'order'      => 'ASC',
		)
	);
	if ( is_wp_error( $categories ) ) {
		return new WP_Error( 'pirkoo_categories_failed', 'The categories could not be read.', array( 'status' => 500 ) );
	}
	$category_list = array();
	foreach ( $categories as $term ) {
		$category_list[] = array(
			'id'     => (int) $term->term_id,
			'name'   => $term->name,
			'parent' => (int) $term->parent,
		);
	}
	$tax_classes = array();
	foreach ( WC_Tax::get_tax_classes() as $class ) {
		$tax_classes[] = array(
			'slug' => sanitize_title( $class ),
			'name' => $class,
		);
	}
	$attributes = array();
	foreach ( wc_get_attribute_taxonomies() as $taxonomy ) {
		$name   = wc_attribute_taxonomy_name( $taxonomy->attribute_name );
		$terms  = get_terms(
			array(
				'taxonomy'   => $name,
				'hide_empty' => false,
				'number'     => 500,
				'orderby'    => 'name',
				'order'      => 'ASC',
			)
		);
		$values = array();
		if ( ! is_wp_error( $terms ) ) {
			foreach ( $terms as $term ) {
				$values[] = array(
					'value' => $term->slug,
					'label' => $term->name,
				);
			}
		}
		$attributes[] = array(
			'name'     => $name,
			'label'    => $taxonomy->attribute_label ? $taxonomy->attribute_label : $taxonomy->attribute_name,
			'taxonomy' => true,
			'terms'    => $values,
		);
	}
	return array(
		'categories'  => $category_list,
		'tax_classes' => $tax_classes,
		'attributes'  => $attributes,
	);
}

/**
 * The store's image attachments, newest first, for choosing a product's pictures.
 *
 * @param array<string, mixed> $params The request ("search" and "page").
 * @return array<string, mixed>|WP_Error
 */
function pirkoo_product_media( array $params ) {
	$search = isset( $params['search'] ) && is_string( $params['search'] ) ? sanitize_text_field( $params['search'] ) : '';
	if ( strlen( $search ) > 100 ) {
		return new WP_Error( 'pirkoo_invalid_search', 'The search is too long.', array( 'status' => 400 ) );
	}
	$page = isset( $params['page'] ) && is_int( $params['page'] ) ? $params['page'] : 1;
	if ( $page < 1 || $page > PIRKOO_PRODUCT_MEDIA_MAX_PAGE ) {
		return new WP_Error( 'pirkoo_invalid_page', 'No such page.', array( 'status' => 400 ) );
	}
	$query = new WP_Query(
		array(
			'post_type'      => 'attachment',
			'post_status'    => 'inherit',
			'post_mime_type' => array( 'image/jpeg', 'image/png', 'image/webp', 'image/gif', 'image/avif' ),
			'posts_per_page' => PIRKOO_PRODUCT_MEDIA_PER_PAGE,
			'paged'          => $page,
			's'              => $search,
			'orderby'        => 'date',
			'order'          => 'DESC',
			'fields'         => 'ids',
		)
	);
	$items = array();
	foreach ( $query->posts as $id ) {
		$item = pirkoo_product_media_item( (int) $id );
		if ( is_array( $item ) ) {
			$items[] = $item;
		}
	}
	return array(
		'items' => $items,
		'more'  => $page < (int) $query->max_num_pages,
		'page'  => $page,
	);
}

/**
 * One image attachment as the form shows it (null when it isn't a readable image).
 *
 * @param int $id The attachment id.
 * @return array{id: int, title: string, url: string, thumb: string}|null
 */
function pirkoo_product_media_item( $id ) {
	if ( $id <= 0 || ! wp_attachment_is_image( $id ) ) {
		return null;
	}
	$url = wp_get_attachment_url( $id );
	if ( ! is_string( $url ) || '' === $url ) {
		return null;
	}
	$thumb = wp_get_attachment_image_url( $id, 'thumbnail' );
	$title = get_the_title( $id );
	if ( '' === $title ) {
		$title = wp_basename( $url );
	}
	return array(
		'id'    => $id,
		'title' => $title,
		'url'   => $url,
		'thumb' => is_string( $thumb ) && '' !== $thumb ? $thumb : $url,
	);
}

/**
 * Saves a product: creates one (product_id 0) or changes the fields sent.
 *
 * @param array<string, mixed> $params The request.
 * @return array<string, mixed>|WP_Error
 */
function pirkoo_product_save( array $params ) {
	$id = isset( $params['product_id'] ) && is_int( $params['product_id'] ) ? $params['product_id'] : 0;
	if ( $id < 0 ) {
		return new WP_Error( 'pirkoo_invalid_product', 'No such product.', array( 'status' => 400 ) );
	}
	$product = null;
	if ( $id > 0 ) {
		$product = pirkoo_product_named( $params );
		if ( is_wp_error( $product ) ) {
			return $product;
		}
		$conflict = pirkoo_product_conflict( $product, $params );
		if ( $conflict instanceof WP_Error ) {
			return $conflict;
		}
	}
	if ( isset( $params['type'] ) ) {
		if ( ! is_string( $params['type'] ) || ! in_array( $params['type'], array( 'simple', 'variable' ), true ) ) {
			return new WP_Error( 'pirkoo_invalid_type', 'A product is simple or variable.', array( 'status' => 400 ) );
		}
		$type = $params['type'];
		if ( $product instanceof WC_Product && $product->get_type() !== $type ) {
			return new WP_Error( 'pirkoo_type_change', 'The product type cannot be changed here.', array( 'status' => 400 ) );
		}
	} elseif ( $product instanceof WC_Product ) {
		$type = $product->get_type();
	} else {
		$type = 'simple';
	}

	// Every field sent is checked into $set before anything is saved.
	$set = array();
	foreach ( array(
		'name'              => PIRKOO_PRODUCT_MAX_NAME,
		'description'       => PIRKOO_PRODUCT_MAX_TEXT,
		'short_description' => PIRKOO_PRODUCT_MAX_SHORT,
	) as $field => $max ) {
		if ( ! array_key_exists( $field, $params ) ) {
			continue;
		}
		if ( ! is_string( $params[ $field ] ) ) {
			return pirkoo_product_invalid( $field );
		}
		$value = 'name' === $field ? sanitize_text_field( $params[ $field ] ) : wp_kses_post( $params[ $field ] );
		$value = trim( $value );
		if ( ( 'name' === $field && '' === $value ) || strlen( $value ) > $max ) {
			return pirkoo_product_invalid( $field );
		}
		$set[ $field ] = $value;
	}
	if ( array_key_exists( 'slug', $params ) ) {
		if ( ! is_string( $params['slug'] ) || strlen( $params['slug'] ) > PIRKOO_PRODUCT_MAX_SLUG ) {
			return pirkoo_product_invalid( 'slug' );
		}
		$set['slug'] = sanitize_title( $params['slug'] );
	}
	if ( array_key_exists( 'sku', $params ) ) {
		if ( ! is_string( $params['sku'] ) || strlen( $params['sku'] ) > PIRKOO_PRODUCT_MAX_SKU ) {
			return pirkoo_product_invalid( 'sku' );
		}
		$sku = trim( sanitize_text_field( $params['sku'] ) );
		if ( '' !== $sku ) {
			$other = wc_get_product_id_by_sku( $sku );
			if ( $other > 0 && $other !== $id ) {
				return new WP_Error( 'pirkoo_duplicate_sku', 'Another product already has this SKU.', array( 'status' => 400 ) );
			}
		}
		$set['sku'] = $sku;
	}
	foreach ( array( 'regular_price', 'sale_price' ) as $field ) {
		if ( ! array_key_exists( $field, $params ) ) {
			continue;
		}
		$price = pirkoo_product_money( $params[ $field ] );
		if ( is_wp_error( $price ) ) {
			return $price;
		}
		$set[ $field ] = $price;
	}
	if ( array_key_exists( 'tax_status', $params ) ) {
		if ( ! is_string( $params['tax_status'] ) || ! in_array( $params['tax_status'], PIRKOO_PRODUCT_TAX_STATUSES, true ) ) {
			return pirkoo_product_invalid( 'tax_status' );
		}
		$set['tax_status'] = $params['tax_status'];
	}
	if ( array_key_exists( 'tax_class', $params ) ) {
		$classes = array_merge( array( '' ), array_map( 'sanitize_title', WC_Tax::get_tax_classes() ) );
		if ( ! is_string( $params['tax_class'] ) || ! in_array( $params['tax_class'], $classes, true ) ) {
			return pirkoo_product_invalid( 'tax_class' );
		}
		$set['tax_class'] = $params['tax_class'];
	}
	if ( array_key_exists( 'status', $params ) ) {
		if ( ! is_string( $params['status'] ) || ! in_array( $params['status'], PIRKOO_PRODUCT_STATUSES, true ) ) {
			return pirkoo_product_invalid( 'status' );
		}
		$set['status'] = $params['status'];
	}
	if ( array_key_exists( 'manage_stock', $params ) ) {
		if ( ! is_bool( $params['manage_stock'] ) ) {
			return pirkoo_product_invalid( 'manage_stock' );
		}
		$set['manage_stock'] = $params['manage_stock'];
	}
	if ( array_key_exists( 'stock_quantity', $params ) ) {
		$quantity = $params['stock_quantity'];
		if ( null !== $quantity && ( ! is_int( $quantity ) || abs( $quantity ) > PIRKOO_PRODUCT_MAX_STOCK ) ) {
			return pirkoo_product_invalid( 'stock_quantity' );
		}
		$set['stock_quantity'] = $quantity;
	}
	if ( array_key_exists( 'stock_status', $params ) ) {
		if ( ! is_string( $params['stock_status'] ) || ! array_key_exists( $params['stock_status'], wc_get_product_stock_status_options() ) ) {
			return pirkoo_product_invalid( 'stock_status' );
		}
		$set['stock_status'] = $params['stock_status'];
	}
	if ( array_key_exists( 'backorders', $params ) ) {
		if ( ! is_string( $params['backorders'] ) || ! array_key_exists( $params['backorders'], wc_get_product_backorder_options() ) ) {
			return pirkoo_product_invalid( 'backorders' );
		}
		$set['backorders'] = $params['backorders'];
	}
	if ( array_key_exists( 'categories', $params ) ) {
		if ( ! is_array( $params['categories'] ) || count( $params['categories'] ) > PIRKOO_PRODUCT_MAX_CATEGORIES ) {
			return pirkoo_product_invalid( 'categories' );
		}
		$categories = array();
		foreach ( $params['categories'] as $category_id ) {
			if ( ! is_int( $category_id ) || $category_id <= 0 ) {
				return pirkoo_product_invalid( 'categories' );
			}
			$term = get_term( $category_id, 'product_cat' );
			if ( ! $term instanceof WP_Term ) {
				return new WP_Error( 'pirkoo_unknown_category', 'No such product category.', array( 'status' => 400 ) );
			}
			$categories[] = $category_id;
		}
		$set['categories'] = array_values( array_unique( $categories ) );
	}
	if ( array_key_exists( 'tags', $params ) ) {
		if ( ! is_array( $params['tags'] ) || count( $params['tags'] ) > PIRKOO_PRODUCT_MAX_TAGS ) {
			return pirkoo_product_invalid( 'tags' );
		}
		$tags = array();
		foreach ( $params['tags'] as $tag ) {
			if ( ! is_string( $tag ) ) {
				return pirkoo_product_invalid( 'tags' );
			}
			$tag = trim( sanitize_text_field( $tag ) );
			if ( '' !== $tag && strlen( $tag ) <= PIRKOO_PRODUCT_MAX_SKU ) {
				$tags[] = $tag;
			}
		}
		$set['tags'] = array_values( array_unique( $tags ) );
	}
	if ( array_key_exists( 'image_id', $params ) ) {
		if ( ! is_int( $params['image_id'] ) || $params['image_id'] < 0 ) {
			return pirkoo_product_invalid( 'image_id' );
		}
		if ( $params['image_id'] > 0 && ! wp_attachment_is_image( $params['image_id'] ) ) {
			return new WP_Error( 'pirkoo_unknown_image', 'No such image in the media library.', array( 'status' => 400 ) );
		}
		$set['image_id'] = $params['image_id'];
	}
	if ( array_key_exists( 'gallery_ids', $params ) ) {
		if ( ! is_array( $params['gallery_ids'] ) || count( $params['gallery_ids'] ) > PIRKOO_PRODUCT_MAX_GALLERY ) {
			return pirkoo_product_invalid( 'gallery_ids' );
		}
		$gallery = array();
		foreach ( $params['gallery_ids'] as $image_id ) {
			if ( ! is_int( $image_id ) || $image_id <= 0 || ! wp_attachment_is_image( $image_id ) ) {
				return new WP_Error( 'pirkoo_unknown_image', 'No such image in the media library.', array( 'status' => 400 ) );
			}
			$gallery[] = $image_id;
		}
		$set['gallery_ids'] = array_values( array_unique( $gallery ) );
	}

	$attributes = null;
	if ( array_key_exists( 'attributes', $params ) ) {
		$attributes = pirkoo_product_attributes( $params['attributes'] );
		if ( is_wp_error( $attributes ) ) {
			return $attributes;
		}
		$set['attributes'] = $attributes;
	} elseif ( $product instanceof WC_Product ) {
		$attributes = pirkoo_product_current_attributes( $product );
	} else {
		$attributes = array();
	}

	$variations = null;
	if ( array_key_exists( 'variations', $params ) ) {
		if ( 'variable' !== $type ) {
			return new WP_Error( 'pirkoo_not_variable', 'A simple product has no variations.', array( 'status' => 400 ) );
		}
		$variations = pirkoo_product_variations( $params['variations'], $attributes, $product );
		if ( is_wp_error( $variations ) ) {
			return $variations;
		}
		$set['variations'] = $variations;
	}

	// Everything is valid: save the product, then its variations.
	try {
		if ( $product instanceof WC_Product ) {
			$product = wc_get_product( $product->get_id() );
		} else {
			$product = 'variable' === $type ? new WC_Product_Variable() : new WC_Product_Simple();
		}
		if ( ! $product instanceof WC_Product ) {
			return new WP_Error( 'pirkoo_save_failed', 'The product could not be saved.', array( 'status' => 500 ) );
		}
		pirkoo_product_apply( $product, $set );
		$product->save();
		if ( array_key_exists( 'tags', $set ) ) {
			$tagged = wp_set_object_terms( $product->get_id(), $set['tags'], 'product_tag' );
			if ( is_wp_error( $tagged ) ) {
				return new WP_Error( 'pirkoo_save_failed', 'The product was saved, but its tags could not be.', array( 'status' => 500 ) );
			}
		}
		if ( is_array( $variations ) ) {
			pirkoo_product_apply_variations( $product, $variations );
		}
	} catch ( Exception $e ) {
		return new WP_Error( 'pirkoo_save_failed', 'The product could not be saved.', array( 'status' => 500 ) );
	}
	$product = wc_get_product( $product->get_id() );
	if ( ! $product instanceof WC_Product ) {
		return new WP_Error( 'pirkoo_save_failed', 'The product could not be read back.', array( 'status' => 500 ) );
	}
	return array(
		'product' => pirkoo_product_edit( $product ),
		'record'  => pirkoo_product_record( $product ),
	);
}

/**
 * Sets the checked fields on the product (not saved yet).
 *
 * @param WC_Product           $product The product (new or found).
 * @param array<string, mixed> $set     The checked fields.
 * @return void
 */
function pirkoo_product_apply( WC_Product $product, array $set ) {
	foreach ( array( 'name', 'slug', 'description', 'short_description', 'sku', 'regular_price', 'sale_price', 'tax_status', 'tax_class', 'status' ) as $field ) {
		if ( ! array_key_exists( $field, $set ) ) {
			continue;
		}
		$setter = 'set_' . $field;
		call_user_func( array( $product, $setter ), $set[ $field ] );
	}
	if ( array_key_exists( 'manage_stock', $set ) ) {
		$product->set_manage_stock( $set['manage_stock'] );
	}
	if ( array_key_exists( 'stock_status', $set ) ) {
		$product->set_stock_status( $set['stock_status'] );
	}
	if ( array_key_exists( 'backorders', $set ) ) {
		$product->set_backorders( $set['backorders'] );
	}
	if ( array_key_exists( 'stock_quantity', $set ) ) {
		$product->set_stock_quantity( $set['stock_quantity'] );
	}
	if ( array_key_exists( 'categories', $set ) ) {
		$product->set_category_ids( $set['categories'] );
	}
	if ( array_key_exists( 'image_id', $set ) ) {
		$product->set_image_id( $set['image_id'] );
	}
	if ( array_key_exists( 'gallery_ids', $set ) ) {
		$product->set_gallery_image_ids( $set['gallery_ids'] );
	}
	if ( array_key_exists( 'attributes', $set ) ) {
		$attributes = array();
		foreach ( $set['attributes'] as $attribute ) {
			$item = new WC_Product_Attribute();
			if ( $attribute['taxonomy'] ) {
				$item->set_id( (int) wc_attribute_taxonomy_id_by_name( $attribute['name'] ) );
				$item->set_options( $attribute['term_ids'] );
			} else {
				$item->set_id( 0 );
				$item->set_options( $attribute['options'] );
			}
			$item->set_name( $attribute['name'] );
			$item->set_visible( $attribute['visible'] );
			$item->set_variation( $attribute['variation'] );
			$attributes[] = $item;
		}
		$product->set_attributes( $attributes );
	}
}

/**
 * Creates, changes and deletes the variations a save sent. All of them were checked first.
 *
 * @param WC_Product                       $product    The saved product.
 * @param array<int, array<string, mixed>> $variations The checked variations.
 * @return void
 */
function pirkoo_product_apply_variations( WC_Product $product, array $variations ) {
	foreach ( $variations as $variation ) {
		if ( ! empty( $variation['delete'] ) ) {
			$child = wc_get_product( (int) $variation['id'] );
			if ( $child instanceof WC_Product_Variation ) {
				$child->delete( true );
			}
			continue;
		}
		$child = $variation['id'] > 0 ? wc_get_product( (int) $variation['id'] ) : new WC_Product_Variation();
		if ( ! $child instanceof WC_Product_Variation ) {
			continue;
		}
		$child->set_parent_id( $product->get_id() );
		$attributes = array();
		foreach ( $variation['attributes'] as $name => $value ) {
			// WooCommerce stores a variation attribute under the parent attribute's sanitized key.
			$attributes[ sanitize_title( $name ) ] = $value;
		}
		$child->set_attributes( $attributes );
		$child->set_sku( $variation['sku'] );
		$child->set_regular_price( $variation['regular_price'] );
		$child->set_sale_price( $variation['sale_price'] );
		$child->set_manage_stock( $variation['manage_stock'] );
		if ( $variation['manage_stock'] ) {
			$child->set_stock_quantity( $variation['stock_quantity'] );
		}
		$child->set_stock_status( $variation['stock_status'] );
		$child->set_status( $variation['status'] );
		$child->save();
	}
}

/**
 * Moves a product to the trash (it can be restored in wp-admin).
 *
 * @param array<string, mixed> $params The request.
 * @return array<string, mixed>|WP_Error
 */
function pirkoo_product_delete( array $params ) {
	$product = pirkoo_product_named( $params );
	if ( is_wp_error( $product ) ) {
		return $product;
	}
	$conflict = pirkoo_product_conflict( $product, $params );
	if ( $conflict instanceof WP_Error ) {
		return $conflict;
	}
	$id = $product->get_id();
	try {
		if ( ! $product->delete( false ) ) {
			return new WP_Error( 'pirkoo_delete_failed', 'The product could not be deleted.', array( 'status' => 500 ) );
		}
	} catch ( Exception $e ) {
		return new WP_Error( 'pirkoo_delete_failed', 'The product could not be deleted.', array( 'status' => 500 ) );
	}
	return array( 'deleted' => $id );
}

/**
 * A checked price: an empty string, or a decimal with at most two places (as WooCommerce keeps it).
 *
 * @param mixed $value The value sent.
 * @return string|WP_Error
 */
function pirkoo_product_money( $value ) {
	if ( ! is_string( $value ) ) {
		return new WP_Error( 'pirkoo_invalid_price', 'A price is a number.', array( 'status' => 400 ) );
	}
	$value = trim( $value );
	if ( '' === $value ) {
		return '';
	}
	if ( ! preg_match( '/^[0-9]{1,10}(?:\.[0-9]{1,2})?$/', $value ) || (float) $value > PIRKOO_PRODUCT_MAX_PRICE ) {
		return new WP_Error( 'pirkoo_invalid_price', 'A price is a number with at most two decimals.', array( 'status' => 400 ) );
	}
	return wc_format_decimal( $value );
}

/**
 * The checked attributes of a save: taxonomy attributes keep term ids and slugs; custom attributes
 * keep their values.
 *
 * @param mixed $value The attributes sent.
 * @return array<int, array<string, mixed>>|WP_Error
 */
function pirkoo_product_attributes( $value ) {
	if ( ! is_array( $value ) || count( $value ) > PIRKOO_PRODUCT_MAX_ATTRIBUTES ) {
		return pirkoo_product_invalid( 'attributes' );
	}
	$taxonomies = wc_get_attribute_taxonomy_names();
	$out        = array();
	$seen       = array();
	foreach ( $value as $raw ) {
		if ( ! is_array( $raw ) ) {
			return pirkoo_product_invalid( 'attributes' );
		}
		$name = isset( $raw['name'] ) && is_string( $raw['name'] ) ? trim( $raw['name'] ) : '';
		if ( '' === $name || strlen( $name ) > 100 || isset( $seen[ strtolower( $name ) ] ) ) {
			return pirkoo_product_invalid( 'attributes' );
		}
		$seen[ strtolower( $name ) ] = true;
		$options                     = isset( $raw['options'] ) && is_array( $raw['options'] ) ? $raw['options'] : array();
		if ( count( $options ) > PIRKOO_PRODUCT_MAX_OPTIONS ) {
			return pirkoo_product_invalid( 'attributes' );
		}
		$visible   = ! empty( $raw['visible'] );
		$variation = ! empty( $raw['variation'] );
		if ( in_array( $name, $taxonomies, true ) ) {
			$term_ids = array();
			$values   = array();
			$labels   = array();
			foreach ( $options as $option ) {
				if ( ! is_string( $option ) ) {
					return pirkoo_product_invalid( 'attributes' );
				}
				$option = trim( $option );
				if ( '' === $option || strlen( $option ) > 200 ) {
					return pirkoo_product_invalid( 'attributes' );
				}
				$term = get_term_by( 'slug', $option, $name );
				if ( ! $term instanceof WP_Term ) {
					$term = get_term_by( 'name', $option, $name );
				}
				if ( ! $term instanceof WP_Term ) {
					return new WP_Error( 'pirkoo_unknown_attribute_value', 'The store has no such value for an attribute.', array( 'status' => 400 ) );
				}
				if ( ! in_array( (int) $term->term_id, $term_ids, true ) ) {
					$term_ids[] = (int) $term->term_id;
					$values[]   = $term->slug;
					$labels[]   = $term->name;
				}
			}
			$out[] = array(
				'name'      => $name,
				'label'     => wc_attribute_label( $name ),
				'taxonomy'  => true,
				'visible'   => $visible,
				'variation' => $variation,
				'options'   => $values,
				'labels'    => $labels,
				'term_ids'  => $term_ids,
			);
			continue;
		}
		if ( 0 === strpos( $name, 'pa_' ) ) {
			return new WP_Error( 'pirkoo_unknown_attribute', 'The store has no such global attribute.', array( 'status' => 400 ) );
		}
		$values = array();
		foreach ( $options as $option ) {
			if ( ! is_string( $option ) ) {
				return pirkoo_product_invalid( 'attributes' );
			}
			$option = trim( sanitize_text_field( $option ) );
			if ( '' === $option || strlen( $option ) > 200 ) {
				return pirkoo_product_invalid( 'attributes' );
			}
			if ( ! in_array( $option, $values, true ) ) {
				$values[] = $option;
			}
		}
		$out[] = array(
			'name'      => $name,
			'label'     => $name,
			'taxonomy'  => false,
			'visible'   => $visible,
			'variation' => $variation,
			'options'   => $values,
			'labels'    => $values,
			'term_ids'  => array(),
		);
	}
	return $out;
}

/**
 * A product's current attributes in the checked shape (when a save doesn't send them).
 *
 * @param WC_Product $product The product.
 * @return array<int, array<string, mixed>>
 */
function pirkoo_product_current_attributes( WC_Product $product ) {
	$out = array();
	foreach ( $product->get_attributes() as $attribute ) {
		if ( ! $attribute instanceof WC_Product_Attribute ) {
			continue;
		}
		$term_ids = array();
		$values   = array();
		$labels   = array();
		if ( $attribute->is_taxonomy() ) {
			foreach ( $attribute->get_options() as $term_id ) {
				$term = get_term( (int) $term_id, $attribute->get_name() );
				if ( $term instanceof WP_Term ) {
					$term_ids[] = (int) $term->term_id;
					$values[]   = $term->slug;
					$labels[]   = $term->name;
				}
			}
		} else {
			foreach ( $attribute->get_options() as $option ) {
				$values[] = (string) $option;
				$labels[] = (string) $option;
			}
		}
		$out[] = array(
			'name'      => $attribute->get_name(),
			'label'     => wc_attribute_label( $attribute->get_name(), $product ),
			'taxonomy'  => (bool) $attribute->is_taxonomy(),
			'visible'   => (bool) $attribute->get_visible(),
			'variation' => (bool) $attribute->get_variation(),
			'options'   => $values,
			'labels'    => $labels,
			'term_ids'  => $term_ids,
		);
	}
	return $out;
}

/**
 * The checked variations of a save: each one's attribute combination, price, stock, SKU and status.
 * Every variation is checked before any is saved, and two variations may not share a combination.
 *
 * @param mixed                            $value      The variations sent.
 * @param array<int, array<string, mixed>> $attributes The product's attributes after the save.
 * @param WC_Product|null                  $product    The product (null when new).
 * @return array<int, array<string, mixed>>|WP_Error
 */
function pirkoo_product_variations( $value, array $attributes, $product ) {
	if ( ! is_array( $value ) || count( $value ) > PIRKOO_PRODUCT_MAX_VARIATIONS ) {
		return pirkoo_product_invalid( 'variations' );
	}
	$variation_attributes = array();
	foreach ( $attributes as $attribute ) {
		if ( $attribute['variation'] ) {
			$variation_attributes[ $attribute['name'] ] = $attribute;
		}
	}
	$children = array();
	if ( $product instanceof WC_Product ) {
		foreach ( $product->get_children() as $child_id ) {
			$child = wc_get_product( $child_id );
			if ( $child instanceof WC_Product_Variation ) {
				$children[ $child->get_id() ] = $child;
			}
		}
	}
	$names = $product instanceof WC_Product ? pirkoo_product_attribute_names( $product ) : array();
	$seen  = array();
	foreach ( $children as $child_id => $child ) {
		$attributes = array();
		foreach ( $child->get_variation_attributes( false ) as $name => $attribute_value ) {
			$attributes[ $names[ (string) $name ] ?? (string) $name ] = (string) $attribute_value;
		}
		$seen[ (string) $child_id ] = pirkoo_product_variation_key( $attributes );
	}
	// A variation deleted in the same save frees its SKU for a new one.
	$deleting = array();
	foreach ( $value as $raw ) {
		if ( is_array( $raw ) && isset( $raw['id'], $raw['delete'] ) && is_int( $raw['id'] ) && true === $raw['delete'] ) {
			$deleting[ $raw['id'] ] = true;
		}
	}
	$out = array();
	foreach ( $value as $raw ) {
		if ( ! is_array( $raw ) ) {
			return pirkoo_product_invalid( 'variations' );
		}
		$id = isset( $raw['id'] ) && is_int( $raw['id'] ) ? $raw['id'] : -1;
		if ( $id < 0 ) {
			return pirkoo_product_invalid( 'variations' );
		}
		if ( $id > 0 && ! isset( $children[ $id ] ) ) {
			return new WP_Error( 'pirkoo_unknown_variation', 'No such variation of this product.', array( 'status' => 400 ) );
		}
		if ( isset( $raw['delete'] ) && true === $raw['delete'] ) {
			if ( 0 === $id ) {
				return pirkoo_product_invalid( 'variations' );
			}
			unset( $seen[ (string) $id ] );
			$out[] = array(
				'id'     => $id,
				'delete' => true,
			);
			continue;
		}
		if ( ! $variation_attributes ) {
			return new WP_Error( 'pirkoo_no_variation_attributes', 'A variable product needs an attribute set to vary by.', array( 'status' => 400 ) );
		}
		$sent = isset( $raw['attributes'] ) && is_array( $raw['attributes'] ) ? $raw['attributes'] : array();
		if ( count( $sent ) !== count( $variation_attributes ) ) {
			return new WP_Error( 'pirkoo_invalid_variation', 'Each variation needs a value for every attribute it varies by.', array( 'status' => 400 ) );
		}
		$combination = array();
		foreach ( $variation_attributes as $name => $attribute ) {
			if ( ! isset( $sent[ $name ] ) || ! is_string( $sent[ $name ] ) ) {
				return new WP_Error( 'pirkoo_invalid_variation', 'Each variation needs a value for every attribute it varies by.', array( 'status' => 400 ) );
			}
			$choice = trim( $sent[ $name ] );
			if ( '' === $choice ) {
				return new WP_Error( 'pirkoo_invalid_variation', 'Each variation needs a value for every attribute it varies by.', array( 'status' => 400 ) );
			}
			if ( $attribute['taxonomy'] ) {
				$term = get_term_by( 'slug', $choice, $name );
				if ( ! $term instanceof WP_Term ) {
					$term = get_term_by( 'name', $choice, $name );
				}
				if ( ! $term instanceof WP_Term || ! in_array( (int) $term->term_id, $attribute['term_ids'], true ) ) {
					return new WP_Error( 'pirkoo_invalid_variation', 'A variation has a value the product does not offer.', array( 'status' => 400 ) );
				}
				$combination[ $name ] = $term->slug;
				continue;
			}
			if ( ! in_array( $choice, $attribute['options'], true ) ) {
				return new WP_Error( 'pirkoo_invalid_variation', 'A variation has a value the product does not offer.', array( 'status' => 400 ) );
			}
			$combination[ $name ] = $choice;
		}
		$key   = pirkoo_product_variation_key( $combination );
		$check = $seen;
		if ( $id > 0 ) {
			unset( $check[ (string) $id ] );
		}
		if ( in_array( $key, array_values( $check ), true ) ) {
			return new WP_Error( 'pirkoo_duplicate_variation', 'Two variations have the same values.', array( 'status' => 400 ) );
		}
		$seen[ 0 === $id ? 'new' . count( $out ) : (string) $id ] = $key;
		$sku = isset( $raw['sku'] ) && is_string( $raw['sku'] ) ? trim( sanitize_text_field( $raw['sku'] ) ) : '';
		if ( strlen( $sku ) > PIRKOO_PRODUCT_MAX_SKU ) {
			return pirkoo_product_invalid( 'variations' );
		}
		if ( '' !== $sku ) {
			$other = wc_get_product_id_by_sku( $sku );
			if ( $other > 0 && $other !== $id && ! isset( $deleting[ $other ] ) ) {
				return new WP_Error( 'pirkoo_duplicate_sku', 'Another product already has this SKU.', array( 'status' => 400 ) );
			}
		}
		$regular = pirkoo_product_money( isset( $raw['regular_price'] ) ? $raw['regular_price'] : '' );
		if ( is_wp_error( $regular ) ) {
			return $regular;
		}
		$sale = pirkoo_product_money( isset( $raw['sale_price'] ) ? $raw['sale_price'] : '' );
		if ( is_wp_error( $sale ) ) {
			return $sale;
		}
		$manage_stock = isset( $raw['manage_stock'] ) && is_bool( $raw['manage_stock'] ) ? $raw['manage_stock'] : false;
		$quantity     = null;
		if ( array_key_exists( 'stock_quantity', $raw ) ) {
			$quantity = $raw['stock_quantity'];
			if ( null !== $quantity && ( ! is_int( $quantity ) || abs( $quantity ) > PIRKOO_PRODUCT_MAX_STOCK ) ) {
				return pirkoo_product_invalid( 'variations' );
			}
		}
		$stock_status = isset( $raw['stock_status'] ) && is_string( $raw['stock_status'] ) ? $raw['stock_status'] : '';
		if ( ! array_key_exists( $stock_status, wc_get_product_stock_status_options() ) ) {
			return pirkoo_product_invalid( 'variations' );
		}
		$status = isset( $raw['status'] ) && is_string( $raw['status'] ) ? $raw['status'] : 'publish';
		if ( ! in_array( $status, PIRKOO_PRODUCT_VARIATION_STATUSES, true ) ) {
			return pirkoo_product_invalid( 'variations' );
		}
		$out[] = array(
			'id'             => $id,
			'attributes'     => $combination,
			'sku'            => $sku,
			'regular_price'  => $regular,
			'sale_price'     => $sale,
			'manage_stock'   => $manage_stock,
			'stock_quantity' => $quantity,
			'stock_status'   => $stock_status,
			'status'         => $status,
		);
	}
	return $out;
}

/**
 * A variation's attribute combination as one key, its names sorted.
 *
 * @param array<string, mixed> $attributes The variation's attributes.
 * @return string
 */
function pirkoo_product_variation_key( array $attributes ) {
	$pairs = array();
	foreach ( $attributes as $name => $value ) {
		$pairs[] = (string) $name . '=' . (string) $value;
	}
	sort( $pairs );
	return implode( '|', $pairs );
}

/**
 * A generic 400 for a product field.
 *
 * @param string $field The field.
 * @return WP_Error
 */
function pirkoo_product_invalid( $field ) {
	return new WP_Error( 'pirkoo_invalid_' . $field, 'The product has a field the store cannot take.', array( 'status' => 400 ) );
}
