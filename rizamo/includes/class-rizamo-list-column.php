<?php
/**
 * A "Social" column in the posts and products lists: where the latest share went and how it went.
 *
 * @package Rizamo
 */

defined( 'ABSPATH' ) || exit;

/**
 * The posts list column.
 */
class Rizamo_List_Column {

	/**
	 * Hooks into the lists of post types that share.
	 */
	public static function init() {
		add_action( 'admin_init', array( __CLASS__, 'hook' ) );
	}

	/**
	 * Adds the column to each post type that shares.
	 */
	public static function hook() {
		if ( ! Rizamo_Settings::is_ready() ) {
			return;
		}
		foreach ( Rizamo_Settings::post_types() as $type ) {
			add_filter( "manage_{$type}_posts_columns", array( __CLASS__, 'columns' ) );
			add_action( "manage_{$type}_posts_custom_column", array( __CLASS__, 'cell' ), 10, 2 );
		}
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'styles' ) );
	}

	/**
	 * Loads the column's styles on the lists.
	 *
	 * @param string $hook Admin page.
	 */
	public static function styles( $hook ) {
		if ( 'edit.php' === $hook ) {
			Rizamo_Editor::register_shared();
			wp_enqueue_style( 'rizamo-admin' );
		}
	}

	/**
	 * Adds "Social" before the date.
	 *
	 * @param array<string, string> $columns Columns.
	 * @return array<string, string>
	 */
	public static function columns( $columns ) {
		$out = array();
		foreach ( $columns as $key => $label ) {
			if ( 'date' === $key ) {
				$out['rizamo'] = __( 'Social', 'rizamo' );
			}
			$out[ $key ] = $label;
		}
		if ( ! isset( $out['rizamo'] ) ) {
			$out['rizamo'] = __( 'Social', 'rizamo' );
		}
		return $out;
	}

	/**
	 * Prints the latest share of a post: one mark per account, linked to the post on its network.
	 *
	 * @param string $column  Column.
	 * @param int    $post_id Post id.
	 */
	public static function cell( $column, $post_id ) {
		if ( 'rizamo' !== $column ) {
			return;
		}
		$shares = Rizamo_Post_Data::shares( $post_id );
		if ( ! $shares ) {
			$post = get_post( $post_id );
			if ( $post && 'publish' !== $post->post_status ) {
				$settings = Rizamo_Post_Data::get( $post );
				if ( ! empty( $settings['enabled'] ) && ! empty( $settings['accounts'] ) ) {
					echo '<span class="rizamo-pill is-wait">' . esc_html__( 'Shares when published', 'rizamo' ) . '</span>';
					return;
				}
			}
			echo '<span aria-hidden="true">&ndash;</span><span class="screen-reader-text">' . esc_html__( 'Not shared', 'rizamo' ) . '</span>';
			return;
		}
		$share = end( $shares );
		echo '<span class="rizamo-pills">';
		foreach ( $share['targets'] as $target ) {
			$said  = Rizamo_Publisher::describe( $target );
			$name  = '' === $target['network'] ? __( 'Account', 'rizamo' ) : Rizamo_Networks::name( $target['network'] );
			$title = trim( $name . ' ' . $target['handle'] . ': ' . $said['label'] . ( '' !== $said['detail'] ? ' (' . $said['detail'] . ')' : '' ) );
			if ( '' !== $said['url'] ) {
				echo '<a class="rizamo-pill is-' . esc_attr( $said['tone'] ) . '" href="' . esc_url( $said['url'] ) . '" target="_blank" rel="noopener noreferrer" title="' . esc_attr( $title ) . '">' . esc_html( $name ) . '</a> ';
			} else {
				echo '<span class="rizamo-pill is-' . esc_attr( $said['tone'] ) . '" title="' . esc_attr( $title ) . '">' . esc_html( $name ) . '</span> ';
			}
		}
		echo '</span>';
	}
}
