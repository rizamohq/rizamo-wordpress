<?php
/**
 * Background jobs: Action Scheduler when it is there (WooCommerce ships it), else WP-Cron.
 *
 * @package Rizamo
 */

defined( 'ABSPATH' ) || exit;

/**
 * Runs the plugin's work outside the request that published the post.
 */
class Rizamo_Queue {

	const GROUP = 'rizamo';

	const HOOKS = array( 'rizamo_run_share', 'rizamo_refresh_share', 'rizamo_check_drafts', 'rizamo_mark_drafts' );

	/**
	 * Nothing to hook: the publisher adds the job callbacks.
	 */
	public static function init() {
	}

	/**
	 * Whether jobs go through Action Scheduler.
	 *
	 * @return bool
	 */
	public static function uses_action_scheduler() {
		return function_exists( 'as_schedule_single_action' ) && function_exists( 'as_enqueue_async_action' );
	}

	/**
	 * Runs `$hook` with `$args` in the background, after `$delay` seconds.
	 *
	 * @param string               $hook  Action to run.
	 * @param array<string, mixed> $args  Its one argument.
	 * @param int                  $delay Seconds to wait.
	 */
	public static function add( $hook, $args, $delay = 0 ) {
		if ( self::uses_action_scheduler() ) {
			if ( $delay <= 0 ) {
				as_enqueue_async_action( $hook, array( $args ), self::GROUP );
			} else {
				as_schedule_single_action( time() + $delay, $hook, array( $args ), self::GROUP );
			}
			return;
		}
		wp_schedule_single_event( time() + max( 0, $delay ), $hook, array( $args ) );
	}

	/**
	 * Stops the plugin's waiting jobs when it is deactivated.
	 */
	public static function deactivate() {
		foreach ( self::HOOKS as $hook ) {
			wp_unschedule_hook( $hook );
		}
		if ( function_exists( 'as_unschedule_all_actions' ) ) {
			as_unschedule_all_actions( '', array(), self::GROUP );
		}
	}
}
