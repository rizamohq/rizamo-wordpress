<?php
/**
 * What each WordPress post asks Rizamo to do (`_rizamo`), and what Rizamo did (`_rizamo_shares`).
 *
 * @package Rizamo
 */

defined( 'ABSPATH' ) || exit;

/**
 * Reads, cleans and saves a post's social settings and its shares.
 */
class Rizamo_Post_Data {

	const META        = '_rizamo';
	const SHARES_META = '_rizamo_shares';
	const AUTO_META   = '_rizamo_auto_shared';

	const WHEN = array( 'publish', 'queue', 'schedule', 'draft' );

	const TIKTOK_PRIVACY = array( 'everyone', 'friends', 'followers', 'only_me' );
	const YOUTUBE_PRIVACY = array( 'public', 'unlisted', 'private' );
	const GOOGLE_BUTTONS  = array( 'learn_more', 'shop', 'order', 'book', 'sign_up', 'call', 'none' );
	const GOOGLE_KINDS    = array( 'update', 'event', 'offer' );

	/** The most characters Rizamo takes in an event's or an offer's fields. */
	const GOOGLE_LIMITS = array(
		'title'  => 58,
		'coupon' => 58,
		'terms'  => 1500,
	);

	/** A date and time as the editor's field gives it, in the site's time zone. */
	const LOCAL_TIME = '/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}(:\d{2})?$/';

	/**
	 * Registers the post meta, so the block editor saves it with the post.
	 */
	public static function init() {
		add_action( 'init', array( __CLASS__, 'register' ), 20 );
	}

	/**
	 * Post types people can share from: public ones, without attachments.
	 *
	 * @return string[]
	 */
	public static function shareable_types() {
		$types = get_post_types( array( 'public' => true ), 'names' );
		unset( $types['attachment'] );
		return array_values( $types );
	}

	/**
	 * Registers `_rizamo` on every shareable post type.
	 */
	public static function register() {
		$enabled = Rizamo_Settings::post_types();
		foreach ( self::shareable_types() as $type ) {
			if ( in_array( $type, $enabled, true ) && ! post_type_supports( $type, 'custom-fields' ) && 'product' !== $type ) {
				// The block editor saves registered meta only on post types with custom fields.
				add_post_type_support( $type, 'custom-fields' );
			}
			register_post_meta(
				$type,
				self::META,
				array(
					'type'              => 'string',
					'single'            => true,
					'default'           => '',
					'show_in_rest'      => true,
					'sanitize_callback' => array( __CLASS__, 'sanitize_meta' ),
					'auth_callback'     => array( __CLASS__, 'can_edit' ),
				)
			);
		}
	}

	/**
	 * Whether the current person may change a post's social settings.
	 *
	 * @param bool   $allowed  Whether WordPress allows it so far.
	 * @param string $meta_key Meta key.
	 * @param int    $post_id  Post id.
	 * @return bool
	 */
	public static function can_edit( $allowed, $meta_key = '', $post_id = 0 ) {
		return current_user_can( 'edit_post', (int) $post_id );
	}

	/**
	 * Cleans the JSON the editor saves, keeping only known fields.
	 *
	 * @param mixed $value JSON string.
	 * @return string
	 */
	public static function sanitize_meta( $value ) {
		if ( is_array( $value ) ) {
			$data = $value;
		} else {
			$data = json_decode( (string) $value, true );
		}
		if ( ! is_array( $data ) ) {
			return '';
		}
		return (string) wp_json_encode( self::clean( $data ) );
	}

	/**
	 * Keeps only known fields, each of its type.
	 *
	 * @param array<string, mixed> $data Raw settings.
	 * @return array<string, mixed>
	 */
	public static function clean( $data ) {
		$out = array();

		if ( array_key_exists( 'enabled', $data ) ) {
			$out['enabled'] = (bool) $data['enabled'];
		}
		if ( isset( $data['accounts'] ) && is_array( $data['accounts'] ) ) {
			$out['accounts'] = array_values( array_unique( array_filter( array_map( array( __CLASS__, 'clean_id' ), $data['accounts'] ) ) ) );
		}
		if ( isset( $data['captions'] ) && is_array( $data['captions'] ) ) {
			$out['captions'] = array();
			foreach ( $data['captions'] as $network => $caption ) {
				$network = sanitize_key( $network );
				if ( '' !== $network && is_string( $caption ) ) {
					$out['captions'][ $network ] = substr( sanitize_textarea_field( $caption ), 0, 20000 );
				}
			}
		}
		if ( isset( $data['media'] ) ) {
			$out['media'] = max( -1, (int) $data['media'] );
		}
		if ( isset( $data['when'] ) && in_array( $data['when'], self::WHEN, true ) ) {
			$out['when'] = $data['when'];
		}
		if ( isset( $data['at'] ) && is_string( $data['at'] ) && preg_match( self::LOCAL_TIME, $data['at'] ) ) {
			$out['at'] = $data['at'];
		}
		if ( array_key_exists( 'shortLink', $data ) ) {
			$out['shortLink'] = (bool) $data['shortLink'];
		}
		if ( isset( $data['tiktok'] ) && is_array( $data['tiktok'] ) ) {
			$tiktok        = $data['tiktok'];
			$out['tiktok'] = array(
				'mode'     => isset( $tiktok['mode'] ) && 'publish' === $tiktok['mode'] ? 'publish' : 'draft',
				'privacy'  => isset( $tiktok['privacy'] ) && in_array( $tiktok['privacy'], self::TIKTOK_PRIVACY, true ) ? $tiktok['privacy'] : '',
				'comments' => ! empty( $tiktok['comments'] ),
				'duet'     => ! empty( $tiktok['duet'] ),
				'stitch'   => ! empty( $tiktok['stitch'] ),
				'brand'    => ! empty( $tiktok['brand'] ),
				'branded'  => ! empty( $tiktok['branded'] ),
				'ai'       => ! empty( $tiktok['ai'] ),
				'consent'  => ! empty( $tiktok['consent'] ),
			);
		}
		if ( isset( $data['youtube'] ) && is_array( $data['youtube'] ) ) {
			$youtube        = $data['youtube'];
			$out['youtube'] = array(
				'kids'    => isset( $youtube['kids'] ) && in_array( $youtube['kids'], array( 'yes', 'no' ), true ) ? $youtube['kids'] : '',
				'privacy' => isset( $youtube['privacy'] ) && in_array( $youtube['privacy'], self::YOUTUBE_PRIVACY, true ) ? $youtube['privacy'] : 'public',
			);
		}
		if ( isset( $data['google'] ) && is_array( $data['google'] ) ) {
			$out['google'] = self::clean_google( $data['google'] );
		}
		if ( isset( $data['discord'] ) && is_array( $data['discord'] ) ) {
			// Each Discord account's channel and tags, keyed by account.
			$out['discord'] = Rizamo_Discord::clean_choices( $data['discord'] );
		}
		return $out;
	}

	/**
	 * What a post is on Google Business (an update, an event or an offer), its button, and an event's or offer's fields.
	 *
	 * @param array<string, mixed> $google Raw choices.
	 * @return array<string, string>
	 */
	private static function clean_google( $google ) {
		$out = array(
			'kind'   => isset( $google['kind'] ) && in_array( $google['kind'], self::GOOGLE_KINDS, true ) ? $google['kind'] : 'update',
			'button' => isset( $google['button'] ) && in_array( $google['button'], self::GOOGLE_BUTTONS, true ) ? $google['button'] : 'learn_more',
		);
		foreach ( array( 'start', 'end' ) as $key ) {
			$out[ $key ] = isset( $google[ $key ] ) && is_string( $google[ $key ] ) && preg_match( self::LOCAL_TIME, $google[ $key ] ) ? $google[ $key ] : '';
		}
		foreach ( self::GOOGLE_LIMITS as $key => $limit ) {
			$text        = isset( $google[ $key ] ) && is_string( $google[ $key ] ) ? str_replace( "\r\n", "\n", $google[ $key ] ) : '';
			$out[ $key ] = self::cut( trim( 'terms' === $key ? sanitize_textarea_field( $text ) : sanitize_text_field( $text ) ), $limit );
		}
		$out['redeem'] = isset( $google['redeem'] ) && is_string( $google['redeem'] ) ? substr( esc_url_raw( trim( $google['redeem'] ), array( 'http', 'https' ) ), 0, 2000 ) : '';
		return $out;
	}

	/**
	 * A text cut to a length, counted as Rizamo's API counts it (UTF-16 units: most emoji are two), never inside a character.
	 *
	 * @param string $text  Text.
	 * @param int    $limit Most units.
	 * @return string
	 */
	public static function cut( $text, $limit ) {
		$chars = preg_split( '//u', (string) $text, -1, PREG_SPLIT_NO_EMPTY );
		if ( ! is_array( $chars ) ) {
			return '';
		}
		$out  = '';
		$used = 0;
		foreach ( $chars as $char ) {
			$used += strlen( $char ) > 3 ? 2 : 1;
			if ( $used > $limit ) {
				return trim( $out );
			}
			$out .= $char;
		}
		return $out;
	}

	/**
	 * An id such as `acc_01abc`, or an empty string.
	 *
	 * @param mixed $id Id.
	 * @return string
	 */
	public static function clean_id( $id ) {
		$id = is_string( $id ) ? $id : '';
		return preg_match( '/^[a-z]+_[A-Za-z0-9]{1,90}$/', $id ) ? $id : '';
	}

	/**
	 * What a post with no settings of its own does: the site's defaults.
	 *
	 * @param WP_Post $post The post.
	 * @return array<string, mixed>
	 */
	public static function defaults( $post ) {
		$accounts = Rizamo_Settings::get( 'default_accounts' );
		$accounts = is_array( $accounts ) ? array_values( $accounts ) : array();
		return array(
			'enabled'   => in_array( $post->post_type, Rizamo_Settings::post_types(), true ) && ! empty( $accounts ),
			'accounts'  => $accounts,
			'captions'  => array(),
			'media'     => 0,
			'when'      => in_array( Rizamo_Settings::get( 'default_when' ), self::WHEN, true ) ? Rizamo_Settings::get( 'default_when' ) : 'publish',
			'at'        => '',
			'shortLink' => (bool) Rizamo_Settings::get( 'short_links' ),
			'tiktok'    => array(
				'mode'     => 'draft',
				'privacy'  => '',
				'comments' => false,
				'duet'     => false,
				'stitch'   => false,
				'brand'    => false,
				'branded'  => false,
				'ai'       => false,
				'consent'  => false,
			),
			'youtube'   => array(
				'kids'    => '',
				'privacy' => 'public',
			),
			'google'    => array(
				'kind'   => 'update',
				'button' => 'product' === $post->post_type ? 'shop' : 'learn_more',
				'title'  => '',
				'start'  => '',
				'end'    => '',
				'coupon' => '',
				'redeem' => '',
				'terms'  => '',
			),
			'discord'   => Rizamo_Discord::defaults(),
		);
	}

	/**
	 * Whether the post has settings of its own, saved from the editor.
	 *
	 * @param int $post_id Post id.
	 * @return bool
	 */
	public static function has_own( $post_id ) {
		return '' !== (string) get_post_meta( $post_id, self::META, true );
	}

	/**
	 * A post's settings: its own over the site's defaults.
	 *
	 * @param WP_Post $post The post.
	 * @return array<string, mixed>
	 */
	public static function get( $post ) {
		$defaults = self::defaults( $post );
		$raw      = json_decode( (string) get_post_meta( $post->ID, self::META, true ), true );
		$own      = is_array( $raw ) ? self::clean( $raw ) : array();
		$settings = array_merge( $defaults, $own );
		// Discord's choices are by account: a post's own channel for an account over the one in Settings, Rizamo.
		foreach ( array( 'tiktok', 'youtube', 'google', 'discord' ) as $group ) {
			$settings[ $group ] = array_merge( $defaults[ $group ], isset( $own[ $group ] ) ? $own[ $group ] : array() );
		}
		return $settings;
	}

	/**
	 * Saves a post's settings.
	 *
	 * @param int                  $post_id  Post id.
	 * @param array<string, mixed> $settings Settings.
	 */
	public static function save( $post_id, $settings ) {
		update_post_meta( $post_id, self::META, wp_slash( (string) wp_json_encode( self::clean( $settings ) ) ) );
	}

	/**
	 * The file to post: its attachment id and kind, or none.
	 *
	 * @param WP_Post              $post     The post.
	 * @param array<string, mixed> $settings The post's settings.
	 * @return array{id: int, type: string}
	 */
	public static function media( $post, $settings ) {
		$id = (int) $settings['media'];
		if ( 0 === $id ) {
			$id = (int) get_post_thumbnail_id( $post );
		}
		if ( $id <= 0 || 'attachment' !== get_post_type( $id ) ) {
			return array(
				'id'   => 0,
				'type' => '',
			);
		}
		$mime = (string) get_post_mime_type( $id );
		$type = 0 === strpos( $mime, 'video/' ) ? 'video' : ( 0 === strpos( $mime, 'image/' ) ? 'image' : '' );
		return array(
			'id'   => '' === $type ? 0 : $id,
			'type' => $type,
		);
	}

	/**
	 * The shares of a post, newest last.
	 *
	 * @param int $post_id Post id.
	 * @return array<string, array<string, mixed>>
	 */
	public static function shares( $post_id ) {
		$shares = get_post_meta( $post_id, self::SHARES_META, true );
		return is_array( $shares ) ? $shares : array();
	}

	/**
	 * One share of a post, or null.
	 *
	 * @param int    $post_id  Post id.
	 * @param string $share_id Share id.
	 * @return array<string, mixed>|null
	 */
	public static function share( $post_id, $share_id ) {
		$shares = self::shares( $post_id );
		return isset( $shares[ $share_id ] ) ? $shares[ $share_id ] : null;
	}

	/**
	 * Saves one share of a post.
	 *
	 * @param int                  $post_id Post id.
	 * @param array<string, mixed> $share   Share.
	 */
	public static function save_share( $post_id, $share ) {
		$shares                 = self::shares( $post_id );
		$shares[ $share['id'] ] = $share;
		update_post_meta( $post_id, self::SHARES_META, $shares );
		Rizamo_Drafts::mark( $post_id, $shares );
	}
}
