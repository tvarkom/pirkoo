<?php
/**
 * The few Elementor and Elementor Pro classes the "Pirkoo slot" dynamic tags use, for PHPStan
 * only (Elementor publishes no stubs). Not shipped.
 *
 * @package Pirkoo
 */

namespace Elementor\Core\DynamicTags;

abstract class Base_Tag {
	/**
	 * @param string               $id   The control's id.
	 * @param array<string, mixed> $args The control.
	 * @return bool
	 */
	public function add_control( $id, array $args ) {}

	/**
	 * @param string|null $setting_key A setting, or null for all.
	 * @return mixed
	 */
	public function get_settings( $setting_key = null ) {}
}

abstract class Tag extends Base_Tag {}

abstract class Data_Tag extends Base_Tag {}

namespace Elementor\Modules\DynamicTags;

class Module {
	const TEXT_CATEGORY  = 'text';
	const IMAGE_CATEGORY = 'image';
}

namespace Elementor;

class Controls_Manager {
	const SELECT = 'select';
}

class Plugin {
	/**
	 * @var Plugin|null Set once Elementor has loaded.
	 */
	public static $instance;

	/**
	 * @var Core\Files\Manager|null Set on Elementor's init.
	 */
	public $files_manager;
}

namespace Elementor\Core\Files;

class Manager {
	/**
	 * @return void
	 */
	public function clear_cache() {}
}
