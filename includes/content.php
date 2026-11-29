<?php
/**
 * Content slots (PIRKOO-47, owner decisions of 27 Nov 2026): an agency names a slot in
 * app.pirkoo.com, an image or a text, and pastes its shortcode [pirkoo_slot name="…"] where it
 * should appear (or picks it in an Elementor Pro "Pirkoo slot" dynamic tag, for image fields a
 * shortcode can't fill). Its client then changes the image or text in the app, and the app sends
 * it here (POST /pirkoo/v1/content, signed). Images go into the store's media library, so the site
 * never depends on Pirkoo being online. Pirkoo changes only the slots the agency created, and never
 * deletes an image from the media library.
 *
 * @package Pirkoo
 */

defined( 'ABSPATH' ) || exit;

define( 'PIRKOO_SLOTS_OPTION', 'pirkoo_slots' );
// Marks the attachments Pirkoo added (their slot's name): only these can be put back by Undo.
define( 'PIRKOO_SLOT_META', '_pirkoo_slot' );
// Largest image accepted, before base64 (the app's relay tasks carry it base64-encoded in JSON).
define( 'PIRKOO_SLOT_MAX_BYTES', 4 * MB_IN_BYTES );
define( 'PIRKOO_SLOT_MAX_SLOTS', 200 );
define( 'PIRKOO_SLOT_MAX_TEXT', 5000 );

/**
 * The image types a slot accepts, by MIME type, with the file extension they're saved under.
 *
 * @return array<string, string>
 */
function pirkoo_slot_image_types() {
	return array(
		'image/jpeg' => 'jpg',
		'image/png'  => 'png',
		'image/webp' => 'webp',
		'image/gif'  => 'gif',
	);
}

/**
 * The store's slots, by name: type "image" (attachment, the attachment before it) or "text".
 *
 * @return array<string, array{label: string, type: string, attachment: int, previous: int, text: string}>
 */
function pirkoo_slots() {
	$stored = get_option( PIRKOO_SLOTS_OPTION, array() );
	$slots  = array();
	foreach ( is_array( $stored ) ? $stored : array() as $name => $slot ) {
		if ( ! is_string( $name ) || ! is_array( $slot ) || ! isset( $slot['type'] ) || ! in_array( $slot['type'], array( 'image', 'text' ), true ) ) {
			continue;
		}
		$slots[ $name ] = array(
			'label'      => isset( $slot['label'] ) ? (string) $slot['label'] : $name,
			'type'       => $slot['type'],
			'attachment' => isset( $slot['attachment'] ) ? (int) $slot['attachment'] : 0,
			'previous'   => isset( $slot['previous'] ) ? (int) $slot['previous'] : 0,
			'text'       => isset( $slot['text'] ) ? (string) $slot['text'] : '',
		);
	}
	return $slots;
}

/**
 * Saves the slots. Not autoloaded: only pages with a slot and the app's requests read them.
 *
 * @param array<string, array<string, mixed>> $slots The slots, by name.
 * @return void
 */
function pirkoo_save_slots( array $slots ) {
	update_option( PIRKOO_SLOTS_OPTION, $slots, false );
}

/**
 * A slot's name as the shortcode uses it (lowercase letters, digits and hyphens), or "" when the
 * value isn't one.
 *
 * @param mixed $name The name sent.
 * @return string
 */
function pirkoo_slot_name( $name ) {
	if ( ! is_string( $name ) || ! preg_match( '/^[a-z0-9]+(?:-[a-z0-9]+)*$/', $name ) || strlen( $name ) > 64 ) {
		return '';
	}
	return $name;
}

/**
 * A slot as the app sees it.
 *
 * @param string                                                                           $name The slot's name.
 * @param array{label: string, type: string, attachment: int, previous: int, text: string} $slot The slot.
 * @return array<string, mixed>
 */
function pirkoo_slot_answer( $name, array $slot ) {
	$out = array(
		'name'  => $name,
		'label' => $slot['label'],
		'type'  => $slot['type'],
	);
	if ( 'text' === $slot['type'] ) {
		$out['text'] = $slot['text'];
		return $out;
	}
	$out['attachment'] = pirkoo_slot_attachment_answer( $slot['attachment'] );
	$out['previous']   = $slot['previous'];
	return $out;
}

/**
 * An image slot's attachment: its id, address and alt text, or null when it has none (or it was
 * deleted from the media library).
 *
 * @param int $id The attachment id.
 * @return array{id: int, url: string, alt: string}|null
 */
function pirkoo_slot_attachment_answer( $id ) {
	$url = $id > 0 ? wp_get_attachment_url( $id ) : false;
	if ( false === $url ) {
		return null;
	}
	return array(
		'id'  => $id,
		'url' => $url,
		'alt' => (string) get_post_meta( $id, '_wp_attachment_image_alt', true ),
	);
}

/**
 * POST /pirkoo/v1/content (signed): the app's content-slot requests, by "action":
 *
 * - list: every slot, and the largest image the store accepts (max_bytes);
 * - create {name, label, type: image|text};
 * - rename {name, label, new_name?}: a new name changes the shortcode, so the old one prints nothing;
 * - delete {name}: the slot is removed; its images stay in the media library;
 * - set {name, text} for a text slot; for an image slot {name, image (base64), filename, alt} to
 *   add an image, {name, attachment, alt?} to put back one Pirkoo added (Undo), or {name, alt} to
 *   change only the alt text.
 *
 * Each answers the slot (or the list) as it is now.
 *
 * @param WP_REST_Request $request The request.
 * @return array<string, mixed>|WP_Error
 */
function pirkoo_rest_content( WP_REST_Request $request ) {
	$params = $request->get_json_params();
	$params = is_array( $params ) ? $params : array();
	$action = isset( $params['action'] ) ? $params['action'] : '';
	if ( 'list' === $action ) {
		$out = array();
		foreach ( pirkoo_slots() as $name => $slot ) {
			$out[] = pirkoo_slot_answer( $name, $slot );
		}
		return array(
			'slots'     => $out,
			'max_bytes' => pirkoo_slot_max_bytes(),
		);
	}
	if ( ! in_array( $action, array( 'create', 'rename', 'delete', 'set' ), true ) ) {
		return new WP_Error( 'pirkoo_invalid_content', 'Unknown action.', array( 'status' => 400 ) );
	}
	$name = pirkoo_slot_name( isset( $params['name'] ) ? $params['name'] : null );
	if ( '' === $name ) {
		return new WP_Error( 'pirkoo_invalid_slot', 'A slot name has lowercase letters, digits and hyphens, at most 64.', array( 'status' => 400 ) );
	}
	// One change at a time, so two saves can't overwrite each other's slots.
	if ( ! pirkoo_lock() ) {
		return new WP_Error( 'pirkoo_busy', 'Another Pirkoo task is running.', array( 'status' => 409 ) );
	}
	try {
		$slots = pirkoo_slots();
		if ( 'create' === $action ) {
			return pirkoo_slot_create( $slots, $name, $params );
		}
		if ( ! isset( $slots[ $name ] ) ) {
			return new WP_Error( 'pirkoo_unknown_slot', 'No such slot.', array( 'status' => 404 ) );
		}
		switch ( $action ) {
			case 'rename':
				return pirkoo_slot_rename( $slots, $name, $params );
			case 'delete':
				unset( $slots[ $name ] );
				pirkoo_save_slots( $slots );
				pirkoo_purge_page_caches();
				return array( 'deleted' => $name );
			default:
				return 'text' === $slots[ $name ]['type'] ? pirkoo_slot_set_text( $slots, $name, $params ) : pirkoo_slot_set_image( $slots, $name, $params );
		}
	} finally {
		pirkoo_unlock();
	}
}

/**
 * A slot's label from the request: plain text, at most 100 characters.
 *
 * @param array<string, mixed> $params The request.
 * @param string               $fallback When the request has none.
 * @return string
 */
function pirkoo_slot_label( array $params, $fallback ) {
	$label = isset( $params['label'] ) && is_string( $params['label'] ) ? trim( sanitize_text_field( $params['label'] ) ) : '';
	return '' === $label ? $fallback : mb_substr( $label, 0, 100 );
}

/**
 * Creates a slot.
 *
 * @param array<string, array<string, mixed>> $slots  The slots.
 * @param string                              $name   The new slot's name.
 * @param array<string, mixed>                $params The request.
 * @return array<string, mixed>|WP_Error
 */
function pirkoo_slot_create( array $slots, $name, array $params ) {
	$type = isset( $params['type'] ) ? $params['type'] : '';
	if ( ! in_array( $type, array( 'image', 'text' ), true ) ) {
		return new WP_Error( 'pirkoo_invalid_slot', 'A slot is an image or a text.', array( 'status' => 400 ) );
	}
	if ( isset( $slots[ $name ] ) ) {
		return new WP_Error( 'pirkoo_slot_exists', 'A slot with this name exists.', array( 'status' => 409 ) );
	}
	if ( count( $slots ) >= PIRKOO_SLOT_MAX_SLOTS ) {
		return new WP_Error( 'pirkoo_too_many_slots', 'This store has the most slots it can hold.', array( 'status' => 409 ) );
	}
	$slots[ $name ] = array(
		'label'      => pirkoo_slot_label( $params, $name ),
		'type'       => $type,
		'attachment' => 0,
		'previous'   => 0,
		'text'       => '',
	);
	pirkoo_save_slots( $slots );
	return pirkoo_slot_answer( $name, $slots[ $name ] );
}

/**
 * Renames a slot: its label, and its name (and so its shortcode) when new_name is sent.
 *
 * @param array<string, array{label: string, type: string, attachment: int, previous: int, text: string}> $slots  The slots.
 * @param string                                                                                          $name   The slot's name.
 * @param array<string, mixed>                                                                            $params The request.
 * @return array<string, mixed>|WP_Error
 */
function pirkoo_slot_rename( array $slots, $name, array $params ) {
	$slot          = $slots[ $name ];
	$slot['label'] = pirkoo_slot_label( $params, $slot['label'] );
	$new           = $name;
	if ( isset( $params['new_name'] ) ) {
		$new = pirkoo_slot_name( $params['new_name'] );
		if ( '' === $new ) {
			return new WP_Error( 'pirkoo_invalid_slot', 'A slot name has lowercase letters, digits and hyphens, at most 64.', array( 'status' => 400 ) );
		}
		if ( $new !== $name && isset( $slots[ $new ] ) ) {
			return new WP_Error( 'pirkoo_slot_exists', 'A slot with this name exists.', array( 'status' => 409 ) );
		}
	}
	unset( $slots[ $name ] );
	$slots[ $new ] = $slot;
	pirkoo_save_slots( $slots );
	if ( $new !== $name ) {
		pirkoo_purge_page_caches();
	}
	return pirkoo_slot_answer( $new, $slot );
}

/**
 * Sets a text slot: plain text with line breaks; tags are removed, and it's escaped when printed.
 *
 * @param array<string, array{label: string, type: string, attachment: int, previous: int, text: string}> $slots  The slots.
 * @param string                                                                                          $name   The slot's name.
 * @param array<string, mixed>                                                                            $params The request.
 * @return array<string, mixed>|WP_Error
 */
function pirkoo_slot_set_text( array $slots, $name, array $params ) {
	if ( ! isset( $params['text'] ) || ! is_string( $params['text'] ) ) {
		return new WP_Error( 'pirkoo_invalid_text', 'A text slot needs its text.', array( 'status' => 400 ) );
	}
	$text = sanitize_textarea_field( $params['text'] );
	if ( mb_strlen( $text ) > PIRKOO_SLOT_MAX_TEXT ) {
		return new WP_Error( 'pirkoo_text_too_long', sprintf( 'A text slot holds at most %d characters.', PIRKOO_SLOT_MAX_TEXT ), array( 'status' => 413 ) );
	}
	$slots[ $name ]['text'] = $text;
	pirkoo_save_slots( $slots );
	pirkoo_purge_page_caches();
	return pirkoo_slot_answer( $name, $slots[ $name ] );
}

/**
 * Sets an image slot: a new image, an image Pirkoo added before (Undo), or only the alt text. The
 * image it had is kept as "previous", so Undo can put it back.
 *
 * @param array<string, array{label: string, type: string, attachment: int, previous: int, text: string}> $slots  The slots.
 * @param string                                                                                          $name   The slot's name.
 * @param array<string, mixed>                                                                            $params The request.
 * @return array<string, mixed>|WP_Error
 */
function pirkoo_slot_set_image( array $slots, $name, array $params ) {
	$alt = isset( $params['alt'] ) && is_string( $params['alt'] ) ? mb_substr( trim( sanitize_text_field( $params['alt'] ) ), 0, 250 ) : null;
	if ( isset( $params['image'] ) ) {
		$id = pirkoo_slot_add_image( $name, $params['image'], isset( $params['filename'] ) ? $params['filename'] : '' );
	} elseif ( isset( $params['attachment'] ) ) {
		$id = is_int( $params['attachment'] ) ? $params['attachment'] : 0;
		if ( $id <= 0 || '' === (string) get_post_meta( $id, PIRKOO_SLOT_META, true ) || ! wp_attachment_is_image( $id ) ) {
			return new WP_Error( 'pirkoo_unknown_attachment', 'Only an image Pirkoo added can be put back.', array( 'status' => 404 ) );
		}
	} elseif ( null !== $alt && $slots[ $name ]['attachment'] > 0 ) {
		$id = $slots[ $name ]['attachment'];
	} else {
		return new WP_Error( 'pirkoo_invalid_image', 'An image slot needs an image.', array( 'status' => 400 ) );
	}
	if ( is_wp_error( $id ) ) {
		return $id;
	}
	if ( null !== $alt ) {
		update_post_meta( $id, '_wp_attachment_image_alt', $alt );
	}
	if ( $id !== $slots[ $name ]['attachment'] ) {
		$slots[ $name ]['previous']   = $slots[ $name ]['attachment'];
		$slots[ $name ]['attachment'] = $id;
		pirkoo_save_slots( $slots );
	}
	pirkoo_purge_page_caches();
	return pirkoo_slot_answer( $name, $slots[ $name ] );
}

/**
 * The largest image a slot accepts: PIRKOO_SLOT_MAX_BYTES, or the site's own upload limit when
 * it's lower.
 *
 * @return int
 */
function pirkoo_slot_max_bytes() {
	$site = (int) wp_max_upload_size();
	return $site > 0 ? min( PIRKOO_SLOT_MAX_BYTES, $site ) : PIRKOO_SLOT_MAX_BYTES;
}

/**
 * Adds an image the app sent to the media library, after checking it's a real jpg, png, webp or
 * gif within PIRKOO_SLOT_MAX_BYTES (and the site's own upload limit). Its extension follows its
 * content, whatever the name sent says.
 *
 * @param string $slot     The slot it's for.
 * @param mixed  $data     The image, base64.
 * @param mixed  $filename Its file name.
 * @return int|WP_Error The attachment id.
 */
function pirkoo_slot_add_image( $slot, $data, $filename ) {
	$max = pirkoo_slot_max_bytes();
	if ( ! is_string( $data ) || strlen( $data ) > 4 * (int) ceil( $max / 3 ) + 4 ) {
		return new WP_Error( 'pirkoo_image_too_large', sprintf( 'An image can be at most %s.', size_format( $max ) ), array( 'status' => 413 ) );
	}
	$bytes = base64_decode( $data, true ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- the app sends the image base64-encoded in JSON.
	if ( false === $bytes || '' === $bytes ) {
		return new WP_Error( 'pirkoo_invalid_image', 'The image isn\'t valid base64.', array( 'status' => 400 ) );
	}
	if ( strlen( $bytes ) > $max ) {
		return new WP_Error( 'pirkoo_image_too_large', sprintf( 'An image can be at most %s.', size_format( $max ) ), array( 'status' => 413 ) );
	}
	require_once ABSPATH . 'wp-admin/includes/file.php';
	require_once ABSPATH . 'wp-admin/includes/media.php';
	require_once ABSPATH . 'wp-admin/includes/image.php';

	$tmp = wp_tempnam( 'pirkoo-slot' );
	if ( ! $tmp || false === file_put_contents( $tmp, $bytes ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- a temporary file for media_handle_sideload.
		return new WP_Error( 'pirkoo_image_failed', 'The image couldn\'t be saved on the store.', array( 'status' => 500 ) );
	}
	$types = pirkoo_slot_image_types();
	$mime  = wp_get_image_mime( $tmp );
	$size  = false !== $mime && isset( $types[ $mime ] ) ? @getimagesize( $tmp ) : false; // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- a broken image is answered below.
	if ( false === $size || empty( $size[0] ) || empty( $size[1] ) ) {
		wp_delete_file( $tmp );
		return new WP_Error( 'pirkoo_invalid_image', 'The file isn\'t a jpg, png, webp or gif image.', array( 'status' => 415 ) );
	}
	$base = is_string( $filename ) ? sanitize_file_name( pathinfo( $filename, PATHINFO_FILENAME ) ) : '';
	$file = array(
		'name'     => ( '' === $base ? $slot : $base ) . '.' . $types[ (string) $mime ],
		'tmp_name' => $tmp,
		'size'     => (string) strlen( $bytes ),
	);
	$id   = media_handle_sideload( $file, 0 );
	if ( is_wp_error( $id ) ) {
		wp_delete_file( $tmp );
		return new WP_Error( 'pirkoo_image_failed', $id->get_error_message(), array( 'status' => 500 ) );
	}
	update_post_meta( $id, PIRKOO_SLOT_META, $slot );
	return $id;
}

/**
 * Clears the page caches it can after a change, so visitors see it: WP Rocket, LiteSpeed Cache,
 * W3 Total Cache, WP Super Cache and Elementor's element cache. The whole cache, because a slot may
 * be in a header, footer or widget shown on every page. Other caches (a host's) keep the old page
 * until they expire.
 *
 * @return void
 */
function pirkoo_purge_page_caches() {
	if ( function_exists( 'rocket_clean_domain' ) ) {
		rocket_clean_domain();
	}
	do_action( 'litespeed_purge_all' ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- LiteSpeed Cache's own hook.
	if ( function_exists( 'w3tc_flush_all' ) ) {
		w3tc_flush_all();
	}
	if ( function_exists( 'wp_cache_clear_cache' ) ) {
		wp_cache_clear_cache();
	}
	$elementor = class_exists( '\\Elementor\\Plugin' ) ? \Elementor\Plugin::$instance : null;
	if ( null !== $elementor && null !== $elementor->files_manager ) {
		$elementor->files_manager->clear_cache();
	}
}

/**
 * The shortcode [pirkoo_slot name="…" size="…"]: the slot's image (responsive, with its alt text;
 * size is an image size, "full" by default) or its text. Nothing when the slot is unknown or empty:
 * visitors never see an error.
 *
 * @param array<string, string>|string $atts The shortcode's attributes.
 * @return string
 */
function pirkoo_slot_shortcode( $atts ) {
	$atts  = shortcode_atts(
		array(
			'name' => '',
			'size' => 'full',
		),
		is_array( $atts ) ? $atts : array(),
		'pirkoo_slot'
	);
	$name  = pirkoo_slot_name( $atts['name'] );
	$slots = pirkoo_slots();
	if ( '' === $name || ! isset( $slots[ $name ] ) ) {
		return '';
	}
	$slot = $slots[ $name ];
	if ( 'text' === $slot['type'] ) {
		return nl2br( esc_html( $slot['text'] ), false );
	}
	$size = in_array( $atts['size'], get_intermediate_image_sizes(), true ) ? $atts['size'] : 'full';
	return $slot['attachment'] > 0 ? wp_get_attachment_image( $slot['attachment'], $size, false, array( 'class' => 'pirkoo-slot pirkoo-slot-' . $name ) ) : '';
}

/**
 * Registers the Elementor Pro "Pirkoo slot" dynamic tags, one for image fields and one for text,
 * only when Elementor Pro is active (dynamic tags are an Elementor Pro feature).
 *
 * @param object $dynamic_tags Elementor's dynamic tags manager.
 * @return void
 */
function pirkoo_register_elementor_tags( $dynamic_tags ) {
	if ( ! defined( 'ELEMENTOR_PRO_VERSION' ) || ! method_exists( $dynamic_tags, 'register' ) ) {
		return;
	}
	require_once __DIR__ . '/class-pirkoo-elementor-slot-image.php';
	require_once __DIR__ . '/class-pirkoo-elementor-slot-text.php';
	if ( method_exists( $dynamic_tags, 'register_group' ) ) {
		$dynamic_tags->register_group( 'pirkoo', array( 'title' => 'Pirkoo' ) );
	}
	$dynamic_tags->register( new Pirkoo_Elementor_Slot_Image() );
	$dynamic_tags->register( new Pirkoo_Elementor_Slot_Text() );
}

/**
 * The slots of a type, for the Elementor tags' list: name => label.
 *
 * @param string $type "image" or "text".
 * @return array<string, string>
 */
function pirkoo_slot_choices( $type ) {
	$out = array( '' => '—' );
	foreach ( pirkoo_slots() as $name => $slot ) {
		if ( $type === $slot['type'] ) {
			$out[ $name ] = $slot['label'];
		}
	}
	return $out;
}
