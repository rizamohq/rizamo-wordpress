<?php
/**
 * Posts that wait as drafts in Rizamo: a mark on each, a notice on the posts lists, and a check that they still wait.
 *
 * A post the plugin saves as a draft in Rizamo goes nowhere until someone finishes it there. That happens when "When" is
 * "Save as a draft", when the queue has no posting times or no free one, and for a YouTube video nobody said is made
 * for kids or not. The plugin used to stop looking at a draft, so its column said "Draft in Rizamo" after it went out.
 *
 * @package Rizamo
 */

defined( 'ABSPATH' ) || exit;

/**
 * Drafts waiting in Rizamo.
 */
class Rizamo_Drafts {

	/**
	 * Post meta set while one of the post's shares waits as a draft in Rizamo.
	 */
	const META = '_rizamo_draft';

	/**
	 * Background job that reads the drafts again.
	 */
	const HOOK = 'rizamo_check_drafts';

	/**
	 * Transient held while a check is planned or running, so one runs an hour at most.
	 */
	const CHECKED_KEY = 'rizamo_drafts_checked';

	/**
	 * User meta: how many drafts were waiting when the person hid the notice.
	 */
	const HIDDEN_META = 'rizamo_drafts_hidden';

	/**
	 * Drafts read again in one check, newest first.
	 */
	const PER_CHECK = 20;

	/**
	 * Option set once the drafts saved before 1.2.1 were marked.
	 */
	const MARKED_OPTION = 'rizamo_drafts_marked';

	/**
	 * Background job that marks them.
	 */
	const MARK_HOOK = 'rizamo_mark_drafts';

	/**
	 * Hooks the job, the notice and its Hide link.
	 */
	public static function init() {
		add_action( self::HOOK, array( __CLASS__, 'check_job' ) );
		add_action( self::MARK_HOOK, array( __CLASS__, 'mark_job' ) );
		add_action( 'admin_init', array( __CLASS__, 'mark_old_ones' ) );
		add_action( 'admin_notices', array( __CLASS__, 'notice' ) );
		add_action( 'admin_post_rizamo_hide_drafts', array( __CLASS__, 'hide' ) );
	}

	/**
	 * Whether a share has an account's post waiting as a draft in Rizamo.
	 *
	 * @param array<string, mixed> $share The share.
	 * @return bool
	 */
	public static function share_waits( $share ) {
		if ( empty( $share['targets'] ) || ! is_array( $share['targets'] ) ) {
			return false;
		}
		foreach ( $share['targets'] as $target ) {
			if ( is_array( $target ) && isset( $target['state'], $target['post_status'], $target['post'] ) && 'sent' === $target['state'] && 'draft' === $target['post_status'] && '' !== (string) $target['post'] ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Sets or clears the post's mark after its shares change.
	 *
	 * @param int                                 $post_id Post id.
	 * @param array<string, array<string, mixed>> $shares  All of the post's shares.
	 */
	public static function mark( $post_id, $shares ) {
		$waits = false;
		foreach ( $shares as $share ) {
			if ( is_array( $share ) && self::share_waits( $share ) ) {
				$waits = true;
				break;
			}
		}
		if ( $waits ) {
			update_post_meta( $post_id, self::META, 1 );
		} else {
			delete_post_meta( $post_id, self::META );
		}
	}

	/**
	 * The posts with a draft waiting in Rizamo, newest first.
	 *
	 * @param int $most How many ids to return.
	 * @return WP_Query
	 */
	private static function query( $most ) {
		return new WP_Query(
			array(
				'post_type'              => Rizamo_Settings::post_types(),
				'post_status'            => 'any',
				'posts_per_page'         => $most,
				'fields'                 => 'ids',
				'orderby'                => 'date',
				'order'                  => 'DESC',
				'update_post_meta_cache' => false,
				'update_post_term_cache' => false,
				// phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- One key, read on the posts lists and in the hourly check.
				'meta_key'               => self::META,
			)
		);
	}

	/**
	 * The newest posts with a draft waiting in Rizamo.
	 *
	 * @param int $most How many at most.
	 * @return int[]
	 */
	public static function post_ids( $most ) {
		return array_map( 'intval', self::query( $most )->posts );
	}

	/**
	 * How many posts have a draft waiting in Rizamo.
	 *
	 * @return int
	 */
	public static function count() {
		return (int) self::query( 1 )->found_posts;
	}

	/**
	 * Marks the drafts saved before 1.2.1, which kept no mark, once per site.
	 */
	public static function mark_old_ones() {
		if ( get_option( self::MARKED_OPTION ) ) {
			return;
		}
		update_option( self::MARKED_OPTION, RIZAMO_VERSION, false );
		Rizamo_Queue::add( self::MARK_HOOK, array( 'at' => time() ) );
	}

	/**
	 * Background job: sets the mark on the 500 newest shared posts that wait as drafts.
	 */
	public static function mark_job() {
		$query = new WP_Query(
			array(
				'post_type'              => Rizamo_Settings::post_types(),
				'post_status'            => 'any',
				'posts_per_page'         => 500,
				'fields'                 => 'ids',
				'orderby'                => 'date',
				'order'                  => 'DESC',
				'no_found_rows'          => true,
				'update_post_term_cache' => false,
				// phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- Once per site, after the update.
				'meta_key'               => Rizamo_Post_Data::SHARES_META,
			)
		);
		foreach ( $query->posts as $post_id ) {
			self::mark( (int) $post_id, Rizamo_Post_Data::shares( (int) $post_id ) );
		}
	}

	/**
	 * Background job: reads the newest drafts again from Rizamo, so one finished there loses its mark.
	 */
	public static function check_job() {
		if ( ! Rizamo_Settings::is_ready() ) {
			return;
		}
		foreach ( self::post_ids( self::PER_CHECK ) as $post_id ) {
			foreach ( Rizamo_Post_Data::shares( $post_id ) as $share ) {
				if ( self::share_waits( $share ) ) {
					Rizamo_Publisher::check_again( $post_id, $share );
				}
			}
		}
	}

	/**
	 * Plans a check, an hour after the last one at most.
	 */
	private static function plan_check() {
		if ( false !== get_transient( self::CHECKED_KEY ) ) {
			return;
		}
		set_transient( self::CHECKED_KEY, time(), HOUR_IN_SECONDS );
		Rizamo_Queue::add( self::HOOK, array( 'at' => time() ) );
	}

	/**
	 * Whether the current screen is a list of posts the plugin shares, or the plugin's settings page.
	 *
	 * @return bool
	 */
	private static function on_our_screen() {
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		if ( ! $screen ) {
			return false;
		}
		if ( 'settings_page_rizamo' === $screen->id ) {
			return true;
		}
		return 'edit' === $screen->base && in_array( $screen->post_type, Rizamo_Settings::post_types(), true );
	}

	/**
	 * On the posts lists and the settings page: how many posts wait as drafts in Rizamo, and where to finish them.
	 */
	public static function notice() {
		if ( ! Rizamo_Settings::is_ready() || ! current_user_can( 'edit_posts' ) || ! self::on_our_screen() ) {
			return;
		}
		$count = self::count();
		if ( $count < 1 ) {
			return;
		}
		self::plan_check();
		if ( (int) get_user_meta( get_current_user_id(), self::HIDDEN_META, true ) >= $count ) {
			return;
		}

		$message = sprintf(
			/* translators: %s: a number of posts. */
			_n(
				'%s post waits as a draft in Rizamo, so it has not gone to social media.',
				'%s posts wait as drafts in Rizamo, so they have not gone to social media.',
				$count,
				'rizamo'
			),
			number_format_i18n( $count )
		);
		$hide = wp_nonce_url( add_query_arg( 'action', 'rizamo_hide_drafts', admin_url( 'admin-post.php' ) ), 'rizamo_hide_drafts' );

		echo '<div class="notice notice-warning"><p>' . esc_html( $message ) . ' ';
		echo '<a href="' . esc_url( Rizamo_Api::app_link( '/posts?view=list' ) ) . '" target="_blank" rel="noopener noreferrer">' . esc_html__( 'Finish them in Rizamo', 'rizamo' ) . '</a>';
		if ( 'queue' === Rizamo_Settings::get( 'default_when' ) && Rizamo_Settings::queue_is_empty() ) {
			echo '<br />' . esc_html__( 'Your brand has no posting times in Rizamo, so every post waits as a draft. Add posting times there, or set When to "When the post is published" in Settings, Rizamo.', 'rizamo' );
		}
		echo ' <a href="' . esc_url( $hide ) . '">' . esc_html__( 'Hide until there are more', 'rizamo' ) . '</a></p></div>';
	}

	/**
	 * Hides the notice for this person until more posts wait.
	 */
	public static function hide() {
		check_admin_referer( 'rizamo_hide_drafts' );
		if ( ! current_user_can( 'edit_posts' ) ) {
			wp_die( esc_html__( 'You cannot do that.', 'rizamo' ) );
		}
		update_user_meta( get_current_user_id(), self::HIDDEN_META, self::count() );
		wp_safe_redirect( wp_get_referer() ? wp_get_referer() : admin_url( 'edit.php' ) );
		exit;
	}
}
