<?php
/**
 * Loads the block editor's "Share on social media" panel.
 *
 * @package Rizamo
 */

defined( 'ABSPATH' ) || exit;

/**
 * Scripts and styles of the block editor panel.
 */
class Rizamo_Editor {

	/**
	 * Hooks into WordPress.
	 */
	public static function init() {
		add_action( 'enqueue_block_editor_assets', array( __CLASS__, 'enqueue' ) );
	}

	/**
	 * The data every script of the plugin reads, as `window.rizamoEditor`.
	 *
	 * @return array<string, mixed>
	 */
	public static function script_data() {
		return array(
			'networks' => Rizamo_Networks::for_script(),
		);
	}

	/**
	 * Registers the script that counts captions, shared by the panel and the meta box.
	 */
	public static function register_shared() {
		if ( wp_script_is( 'rizamo-shared', 'registered' ) ) {
			return;
		}
		wp_register_script( 'rizamo-shared', RIZAMO_URL . 'assets/js/shared.js', array( 'wp-i18n' ), RIZAMO_VERSION, true );
		wp_set_script_translations( 'rizamo-shared', 'rizamo' );
		wp_add_inline_script( 'rizamo-shared', 'window.rizamoEditor = ' . wp_json_encode( self::script_data() ) . ';', 'before' );
		wp_register_style( 'rizamo-admin', RIZAMO_URL . 'assets/css/admin.css', array(), RIZAMO_VERSION );
	}

	/**
	 * Adds the panel to the block editor of post types that share.
	 */
	public static function enqueue() {
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		if ( ! $screen || empty( $screen->post_type ) || ! in_array( $screen->post_type, Rizamo_Post_Data::shareable_types(), true ) ) {
			return;
		}
		if ( ! current_user_can( 'edit_posts' ) ) {
			return;
		}
		self::register_shared();
		wp_enqueue_script(
			'rizamo-editor',
			RIZAMO_URL . 'assets/js/editor.js',
			array( 'rizamo-shared', 'wp-plugins', 'wp-element', 'wp-components', 'wp-data', 'wp-i18n', 'wp-api-fetch', 'wp-edit-post', 'wp-editor', 'wp-block-editor', 'wp-core-data' ),
			RIZAMO_VERSION,
			true
		);
		wp_set_script_translations( 'rizamo-editor', 'rizamo' );
		wp_enqueue_style( 'rizamo-admin' );
	}
}
