<?php
/**
 * The plugin's own REST routes, for the block editor and the meta box. They never expose the API key.
 *
 * @package Rizamo
 */

defined( 'ABSPATH' ) || exit;

/**
 * Routes under /wp-json/rizamo/v1.
 */
class Rizamo_Rest {

	const NAMESPACE_V1 = 'rizamo/v1';

	/**
	 * Hooks into WordPress.
	 */
	public static function init() {
		add_action( 'rest_api_init', array( __CLASS__, 'routes' ) );
	}

	/**
	 * Registers the routes.
	 */
	public static function routes() {
		$post_arg = array(
			'post' => array(
				'type'              => 'integer',
				'required'          => true,
				'sanitize_callback' => 'absint',
			),
		);

		register_rest_route(
			self::NAMESPACE_V1,
			'/editor/(?P<post>\d+)',
			array(
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => array( __CLASS__, 'editor' ),
				'permission_callback' => array( __CLASS__, 'can_edit_post' ),
				'args'                => array_merge(
					$post_arg,
					array(
						'fresh' => array(
							'type'    => 'boolean',
							'default' => false,
						),
					)
				),
			)
		);

		register_rest_route(
			self::NAMESPACE_V1,
			'/shares/(?P<post>\d+)',
			array(
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => array( __CLASS__, 'shares' ),
					'permission_callback' => array( __CLASS__, 'can_edit_post' ),
					'args'                => array_merge(
						$post_arg,
						array(
							'refresh' => array(
								'type'    => 'boolean',
								'default' => false,
							),
						)
					),
				),
				array(
					'methods'             => WP_REST_Server::CREATABLE,
					'callback'            => array( __CLASS__, 'share_now' ),
					'permission_callback' => array( __CLASS__, 'can_edit_post' ),
					'args'                => $post_arg,
				),
			)
		);

		register_rest_route(
			self::NAMESPACE_V1,
			'/tiktok/(?P<account>[a-z]+_[A-Za-z0-9]+)',
			array(
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => array( __CLASS__, 'tiktok' ),
				'permission_callback' => static function () {
					return current_user_can( 'edit_posts' );
				},
				'args'                => array(
					'account' => array(
						'type'     => 'string',
						'required' => true,
					),
				),
			)
		);

		register_rest_route(
			self::NAMESPACE_V1,
			'/discord/(?P<account>[a-z]+_[A-Za-z0-9]+)',
			array(
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => array( __CLASS__, 'discord' ),
				'permission_callback' => static function () {
					return current_user_can( 'edit_posts' );
				},
				'args'                => array(
					'account' => array(
						'type'     => 'string',
						'required' => true,
					),
					'fresh'   => array(
						'type'    => 'boolean',
						'default' => false,
					),
				),
			)
		);
	}

	/**
	 * Whether the person may edit the post in the route.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return bool
	 */
	public static function can_edit_post( $request ) {
		$post_id = (int) $request['post'];
		return $post_id > 0 && current_user_can( 'edit_post', $post_id );
	}

	/**
	 * What the editor's panel needs: the brand, its accounts, the post's defaults and the template.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public static function editor( $request ) {
		$post = get_post( (int) $request['post'] );
		if ( ! $post ) {
			return new WP_Error( 'rizamo_not_found', __( 'Post not found.', 'rizamo' ), array( 'status' => 404 ) );
		}
		return rest_ensure_response( self::editor_data( $post, (bool) $request['fresh'] ) );
	}

	/**
	 * The editor's data for a post, also printed into the classic meta box.
	 *
	 * @param WP_Post $post  The post.
	 * @param bool    $fresh Ask Rizamo again for the accounts.
	 * @return array<string, mixed>
	 */
	public static function editor_data( $post, $fresh = false ) {
		$data = array(
			'configured'   => Rizamo_Settings::is_ready(),
			'enabledType'  => in_array( $post->post_type, Rizamo_Settings::post_types(), true ),
			'error'        => '',
			'profile'      => null,
			'accounts'     => array(),
			'defaults'     => Rizamo_Post_Data::defaults( $post ),
			'googleLimits' => Rizamo_Post_Data::GOOGLE_LIMITS,
			'hasOwn'       => Rizamo_Post_Data::has_own( $post->ID ),
			'autoShared'   => (bool) get_post_meta( $post->ID, Rizamo_Post_Data::AUTO_META, true ),
			'template'     => Rizamo_Captions::template( $post->post_type ),
			'values'       => Rizamo_Captions::values( $post ),
			'settingsUrl'  => admin_url( 'options-general.php?page=rizamo' ),
			'appUrl'       => Rizamo_Api::app_url(),
			'timezone'     => wp_timezone_string(),
			'xPrices'      => null,
		);
		if ( ! $data['configured'] ) {
			return $data;
		}
		if ( $fresh ) {
			Rizamo_Settings::clear_cache();
		}
		$profile         = Rizamo_Settings::profile();
		$data['profile'] = $profile ? array(
			'id'       => $profile['id'],
			'name'     => $profile['name'],
			'timeZone' => $profile['timeZone'],
		) : null;
		$accounts        = Rizamo_Settings::accounts();
		if ( is_wp_error( $accounts ) ) {
			$data['error'] = $accounts->get_error_message();
			return $data;
		}
		foreach ( $accounts as $account ) {
			$data['accounts'][] = array(
				'id'          => $account['id'],
				'network'     => $account['network'],
				'networkName' => Rizamo_Networks::name( $account['network'] ),
				'handle'      => $account['handle'],
				'name'        => $account['name'],
				'problem'     => Rizamo_Settings::account_problem( $account ),
				'live'        => (bool) Rizamo_Networks::get( $account['network'] )['live'],
			);
		}
		$data['xPrices'] = Rizamo_Settings::x_prices();
		return $data;
	}

	/**
	 * A post's shares, each account's status in words, checked again with `refresh`.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response
	 */
	public static function shares( $request ) {
		$post_id = (int) $request['post'];
		if ( $request['refresh'] ) {
			foreach ( Rizamo_Post_Data::shares( $post_id ) as $share ) {
				$recent = isset( $share['checked'] ) && $share['checked'] > time() - 30;
				if ( 'done' === $share['state'] && ! $recent ) {
					Rizamo_Publisher::refresh( $post_id, $share );
				}
			}
		}
		return rest_ensure_response( self::describe_shares( $post_id ) );
	}

	/**
	 * Shares the post now with its saved settings, such as a post that is already live.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public static function share_now( $request ) {
		$post = get_post( (int) $request['post'] );
		if ( ! $post || 'publish' !== $post->post_status ) {
			return new WP_Error( 'rizamo_not_live', __( 'Publish the post first.', 'rizamo' ), array( 'status' => 400 ) );
		}
		$share = Rizamo_Publisher::start( $post, Rizamo_Post_Data::get( $post ), 'manual' );
		if ( is_wp_error( $share ) ) {
			$share->add_data( array( 'status' => 400 ) );
			return $share;
		}
		return rest_ensure_response( self::describe_shares( $post->ID ) );
	}

	/**
	 * A TikTok account's posting choices, read from TikTok through Rizamo.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public static function tiktok( $request ) {
		$account = Rizamo_Settings::account( (string) $request['account'] );
		if ( ! $account || 'tiktok' !== $account['network'] ) {
			return new WP_Error( 'rizamo_not_found', __( 'TikTok account not found in this brand.', 'rizamo' ), array( 'status' => 404 ) );
		}
		$api  = new Rizamo_Api();
		$info = $api->tiktok_creator_info( $account['id'] );
		if ( is_wp_error( $info ) ) {
			return new WP_Error( 'rizamo_tiktok', $info->get_error_message(), array( 'status' => 502 ) );
		}
		return rest_ensure_response(
			array(
				'accountId'       => $account['id'],
				'nickname'        => isset( $info['nickname'] ) ? (string) $info['nickname'] : '',
				'username'        => isset( $info['username'] ) ? (string) $info['username'] : $account['handle'],
				'privacyLevels'   => isset( $info['privacyLevels'] ) && is_array( $info['privacyLevels'] ) ? array_values( $info['privacyLevels'] ) : array(),
				'commentDisabled' => ! empty( $info['commentDisabled'] ),
				'duetDisabled'    => ! empty( $info['duetDisabled'] ),
				'stitchDisabled'  => ! empty( $info['stitchDisabled'] ),
				'maxVideoSeconds' => isset( $info['maxVideoSeconds'] ) ? (int) $info['maxVideoSeconds'] : null,
			)
		);
	}

	/**
	 * A Discord account's channels, for the panel's channel picker: each with its kind, whether Rizamo can post there and
	 * why not, a note, and a forum's tags. Kept a few minutes; `fresh` reads them again.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public static function discord( $request ) {
		$account = Rizamo_Settings::account( (string) $request['account'] );
		if ( ! $account || 'discord' !== $account['network'] ) {
			return new WP_Error( 'rizamo_not_found', __( 'Discord account not found in this brand.', 'rizamo' ), array( 'status' => 404 ) );
		}
		$channels = Rizamo_Discord::channels( $account['id'], (bool) $request['fresh'] );
		if ( is_wp_error( $channels ) ) {
			return new WP_Error( 'rizamo_discord', $channels->get_error_message(), array( 'status' => 502 ) );
		}
		return rest_ensure_response(
			array(
				'accountId' => $account['id'],
				'items'     => $channels,
			)
		);
	}

	/**
	 * A post's shares, newest first, as the panel shows them.
	 *
	 * @param int $post_id Post id.
	 * @return array<int, array<string, mixed>>
	 */
	public static function describe_shares( $post_id ) {
		$out = array();
		foreach ( array_reverse( Rizamo_Post_Data::shares( $post_id ) ) as $share ) {
			$targets = array();
			foreach ( $share['targets'] as $account_id => $target ) {
				$said      = Rizamo_Publisher::describe( $target );
				$network   = (string) $target['network'];
				if ( ! empty( $share['links'][ $network ]['error'] ) && in_array( $target['state'], array( 'sent', 'created' ), true ) ) {
					/* translators: %s: why the short link was not made. */
					$said['detail'] = trim( $said['detail'] . ' ' . sprintf( __( 'Sent with the post\'s own link, as the short link was not made: %s', 'rizamo' ), $share['links'][ $network ]['error'] ) );
				}
				$targets[] = array(
					'accountId'   => $account_id,
					'network'     => $network,
					'networkName' => '' === $network ? __( 'Account', 'rizamo' ) : Rizamo_Networks::name( $network ),
					'handle'      => (string) $target['handle'],
					'tone'        => $said['tone'],
					'label'       => $said['label'],
					'detail'      => $said['detail'],
					'url'         => esc_url_raw( $said['url'] ),
					'rizamoUrl'   => '' !== $target['post'] ? esc_url_raw( Rizamo_Api::app_url() . '/posts/' . rawurlencode( $target['post'] ) ) : '',
					'clicks'      => isset( $share['links'][ $network ]['clicks'] ) && ! empty( $share['links'][ $network ]['id'] ) ? (int) $share['links'][ $network ]['clicks'] : null,
					'shortUrl'    => isset( $share['links'][ $network ]['url'] ) ? esc_url_raw( (string) $share['links'][ $network ]['url'] ) : '',
				);
			}
			$out[] = array(
				'id'      => $share['id'],
				'created' => (int) $share['created'],
				'date'    => wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), (int) $share['created'] ),
				'trigger' => $share['trigger'],
				'state'   => $share['state'],
				'targets' => $targets,
			);
		}
		return $out;
	}
}
