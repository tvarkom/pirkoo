<?php
/**
 * The Elementor Pro "Pirkoo slot" dynamic tag for text fields (includes/content.php): a
 * text slot, picked from a list instead of pasting its [pirkoo_slot] shortcode. Loaded only from pirkoo_register_elementor_tags(), when Elementor Pro
 * is active, so its base classes exist.
 *
 * @package Pirkoo
 */

defined( 'ABSPATH' ) || exit;

/**
 * A text slot, for text fields.
 */
class Pirkoo_Elementor_Slot_Text extends \Elementor\Core\DynamicTags\Tag {

	/**
	 * The tag's id.
	 *
	 * @return string
	 */
	public function get_name() {
		return 'pirkoo-slot-text';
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
		return array( \Elementor\Modules\DynamicTags\Module::TEXT_CATEGORY );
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
				'options' => pirkoo_slot_choices( 'text' ),
			)
		);
	}

	/**
	 * Prints the slot's text, escaped, with its line breaks; nothing when the slot is unknown.
	 *
	 * @return void
	 */
	public function render() {
		$name  = pirkoo_slot_name( $this->get_settings( 'slot' ) );
		$slots = pirkoo_slots();
		if ( '' !== $name && isset( $slots[ $name ] ) && 'text' === $slots[ $name ]['type'] ) {
			echo nl2br( esc_html( $slots[ $name ]['text'] ), false );
		}
	}
}
