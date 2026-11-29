<?php
/**
 * The Elementor Pro "Pirkoo slot" dynamic tag for image fields (includes/content.php): an
 * image slot, picked from a list, for fields a shortcode can't fill, such as a Slides widget's
 * background image. Loaded only from pirkoo_register_elementor_tags(), when Elementor Pro
 * is active, so its base classes exist.
 *
 * @package Pirkoo
 */

defined( 'ABSPATH' ) || exit;

/**
 * An image slot, for image fields.
 */
class Pirkoo_Elementor_Slot_Image extends \Elementor\Core\DynamicTags\Data_Tag {

	/**
	 * The tag's id.
	 *
	 * @return string
	 */
	public function get_name() {
		return 'pirkoo-slot-image';
	}

	/**
	 * Its name in the dynamic tags list.
	 *
	 * @return string
	 */
	public function get_title() {
		return 'Pirkoo slot';
	}

	/**
	 * Its group in the dynamic tags list.
	 *
	 * @return string
	 */
	public function get_group() {
		return 'pirkoo';
	}

	/**
	 * The fields it fills.
	 *
	 * @return string[]
	 */
	public function get_categories() {
		return array( \Elementor\Modules\DynamicTags\Module::IMAGE_CATEGORY );
	}

	/**
	 * Its setting: which slot.
	 *
	 * @return void
	 */
	protected function register_controls() {
		$this->add_control(
			'slot',
			array(
				'label'   => 'Slot',
				'type'    => \Elementor\Controls_Manager::SELECT,
				'options' => pirkoo_slot_choices( 'image' ),
			)
		);
	}

	/**
	 * The slot's image, as Elementor's image fields take it; empty when it has none.
	 *
	 * @param array<string, mixed> $options Elementor's options.
	 * @return array{id: int|string, url: string}
	 */
	public function get_value( array $options = array() ) {
		$name  = pirkoo_slot_name( $this->get_settings( 'slot' ) );
		$slots = pirkoo_slots();
		if ( '' === $name || ! isset( $slots[ $name ] ) || 'image' !== $slots[ $name ]['type'] ) {
			return array(
				'id'  => '',
				'url' => '',
			);
		}
		$image = pirkoo_slot_attachment_answer( $slots[ $name ]['attachment'] );
		return array(
			'id'  => null === $image ? '' : $image['id'],
			'url' => null === $image ? '' : $image['url'],
		);
	}
}
