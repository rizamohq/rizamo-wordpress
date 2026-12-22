<?php
/**
 * The Rizamo API client: every call the plugin makes to Rizamo goes through here.
 *
 * @package Rizamo
 */

defined( 'ABSPATH' ) || exit;

/**
 * Calls https://api.rizamo.com/v1 with the site's API key.
 *
 * Define RIZAMO_API_BASE in wp-config.php to point the plugin at another Rizamo environment, for testing.
 */
class Rizamo_Api {

	const DEFAULT_BASE = 'https://api.rizamo.com/v1';
	const DEFAULT_APP  = 'https://app.rizamo.com';

	/**
	 * The API key used for calls.
	 *
	 * @var string
	 */
	private $key;

	/**
	 * Client for the saved key, or for the key given (to test one before saving it).
	 *
	 * @param string|null $key API key, or null for the saved one.
	 */
	public function __construct( $key = null ) {
		$this->key = null === $key ? Rizamo_Settings::api_key() : (string) $key;
	}

	/**
	 * The API's base address, without a trailing slash.
	 *
	 * @return string
	 */
	public static function base_url() {
		$base = defined( 'RIZAMO_API_BASE' ) ? (string) constant( 'RIZAMO_API_BASE' ) : self::DEFAULT_BASE;
		return untrailingslashit( esc_url_raw( $base ) );
	}

	/**
	 * The Rizamo web app's address: RIZAMO_APP_URL when defined, else the app next to the API in use.
	 *
	 * @return string
	 */
	public static function app_url() {
		if ( defined( 'RIZAMO_APP_URL' ) ) {
			return untrailingslashit( esc_url_raw( (string) constant( 'RIZAMO_APP_URL' ) ) );
		}
		$host = wp_parse_url( self::base_url(), PHP_URL_HOST );
		if ( is_string( $host ) && preg_match( '/^api(-[a-z0-9-]+)?\.rizamo\.com$/', $host, $match ) ) {
			$suffix = isset( $match[1] ) ? $match[1] : '';
			return 'https://app' . $suffix . '.rizamo.com';
		}
		return self::DEFAULT_APP;
	}

	/**
	 * A page of the web app, with UTM tags so Rizamo's sign-up attribution knows people came from the plugin.
	 *
	 * @param string $path Path such as `/developers`.
	 * @return string
	 */
	public static function app_link( $path ) {
		return add_query_arg(
			array(
				'utm_source' => 'wordpress',
				'utm_medium' => 'plugin',
			),
			self::app_url() . $path
		);
	}

	/**
	 * Whether a key is saved.
	 *
	 * @return bool
	 */
	public function has_key() {
		return '' !== $this->key;
	}

	/**
	 * Sends one request to the API.
	 *
	 * @param string               $method          GET, POST, PATCH, PUT or DELETE.
	 * @param string               $path            Path under the base, such as `/posts`.
	 * @param array<string, mixed> $args            `query`, `body`, `idempotency_key`, `timeout`.
	 * @return array<string, mixed>|WP_Error The decoded answer, or an error whose data has `status`, `code` and `retry`.
	 */
	public function request( $method, $path, $args = array() ) {
		if ( ! $this->has_key() ) {
			return new WP_Error(
				'rizamo_no_key',
				__( 'Add your Rizamo API key in Settings, Rizamo.', 'rizamo' ),
				array(
					'status' => 0,
					'retry'  => false,
				)
			);
		}

		$url = self::base_url() . $path;
		if ( ! empty( $args['query'] ) ) {
			$url = add_query_arg( array_map( 'rawurlencode', $args['query'] ), $url );
		}

		$headers = array(
			'Authorization' => 'Bearer ' . $this->key,
			'Accept'        => 'application/json',
		);
		$request = array(
			'method'     => $method,
			'timeout'    => isset( $args['timeout'] ) ? (int) $args['timeout'] : 20,
			'headers'    => $headers,
			'user-agent' => self::user_agent(),
		);
		if ( array_key_exists( 'body', $args ) ) {
			$request['headers']['Content-Type'] = 'application/json';
			$request['body']                    = wp_json_encode( $args['body'] );
		}
		if ( ! empty( $args['idempotency_key'] ) ) {
			$request['headers']['Idempotency-Key'] = substr( (string) $args['idempotency_key'], 0, 255 );
		}

		$response = wp_remote_request( $url, $request );
		return self::parse( $response );
	}

	/**
	 * The User-Agent of the plugin's calls: the plugin and WordPress versions, without the site's address.
	 *
	 * @return string
	 */
	public static function user_agent() {
		return 'Rizamo-WordPress/' . RIZAMO_VERSION . ' WordPress/' . get_bloginfo( 'version' );
	}

	/**
	 * Turns a response into the decoded body or a WP_Error that says whether trying again could work.
	 *
	 * @param array<string, mixed>|WP_Error $response From wp_remote_request().
	 * @return array<string, mixed>|WP_Error
	 */
	public static function parse( $response ) {
		if ( is_wp_error( $response ) ) {
			return new WP_Error(
				'rizamo_unreachable',
				/* translators: %s: the technical reason, from the web server. */
				sprintf( __( 'Could not reach Rizamo: %s', 'rizamo' ), $response->get_error_message() ),
				array(
					'status' => 0,
					'retry'  => true,
				)
			);
		}

		$status = (int) wp_remote_retrieve_response_code( $response );
		$raw    = wp_remote_retrieve_body( $response );
		$data   = '' === $raw ? array() : json_decode( $raw, true );

		if ( $status >= 200 && $status < 300 ) {
			return is_array( $data ) ? $data : array();
		}

		$code    = 'http_' . $status;
		$message = '';
		if ( is_array( $data ) && isset( $data['error'] ) && is_array( $data['error'] ) ) {
			$code    = isset( $data['error']['code'] ) ? (string) $data['error']['code'] : $code;
			$message = isset( $data['error']['message'] ) ? (string) $data['error']['message'] : '';
		}
		if ( '' === $message ) {
			/* translators: %d: an HTTP status code, such as 503. */
			$message = sprintf( __( 'Rizamo answered with an error (%d). Try again in a few minutes.', 'rizamo' ), $status );
		}
		if ( 401 === $status ) {
			$message = __( 'Rizamo did not accept the API key. Check it in Settings, Rizamo.', 'rizamo' );
		}
		if ( 'idempotency_key_reused' === $code ) {
			$message = __( 'This was already sent to Rizamo with other content. Share the post again to send the new version.', 'rizamo' );
		}

		$retry_after = (int) wp_remote_retrieve_header( $response, 'retry-after' );
		$retry       = $status >= 500 || 429 === $status || 'idempotency_key_in_use' === $code;

		return new WP_Error(
			'rizamo_' . $code,
			$message,
			array(
				'status'      => $status,
				'code'        => $code,
				'retry'       => $retry,
				'retry_after' => $retry_after,
				'request_id'  => is_array( $data ) && isset( $data['requestId'] ) ? (string) $data['requestId'] : '',
			)
		);
	}

	/**
	 * Whether an error is worth trying again later.
	 *
	 * @param WP_Error $error From request().
	 * @return bool
	 */
	public static function is_retryable( $error ) {
		$data = $error->get_error_data();
		return is_array( $data ) && ! empty( $data['retry'] );
	}

	/**
	 * The API's error code of a failed call, such as `queue_empty`.
	 *
	 * @param WP_Error $error From request().
	 * @return string
	 */
	public static function error_code( $error ) {
		$data = $error->get_error_data();
		return is_array( $data ) && isset( $data['code'] ) ? (string) $data['code'] : '';
	}

	/**
	 * The brands (Rizamo profiles) the key reaches.
	 *
	 * @return array<int, array<string, mixed>>|WP_Error
	 */
	public function profiles() {
		$result = $this->request( 'GET', '/profiles' );
		return is_wp_error( $result ) ? $result : ( isset( $result['items'] ) ? $result['items'] : array() );
	}

	/**
	 * A brand's connected social accounts.
	 *
	 * @param string $profile_id Rizamo profile id.
	 * @return array<int, array<string, mixed>>|WP_Error
	 */
	public function accounts( $profile_id ) {
		$result = $this->request( 'GET', '/accounts', array( 'query' => array( 'profileId' => $profile_id ) ) );
		return is_wp_error( $result ) ? $result : ( isset( $result['items'] ) ? $result['items'] : array() );
	}

	/**
	 * The team's plan and what one more account adds.
	 *
	 * @return array<string, mixed>|WP_Error
	 */
	public function billing() {
		return $this->request( 'GET', '/billing' );
	}

	/**
	 * A brand's posting times and the next free ones.
	 *
	 * @param string $profile_id Rizamo profile id.
	 * @return array<string, mixed>|WP_Error
	 */
	public function queue( $profile_id ) {
		return $this->request( 'GET', '/profiles/' . rawurlencode( $profile_id ) . '/queue', array( 'query' => array( 'count' => '1' ) ) );
	}

	/**
	 * A one-time link where a person connects an account on a network.
	 *
	 * @param string $network      A network that connects from the plugin, such as instagram or discord.
	 * @param string $profile_id   The brand the new accounts join.
	 * @param string $redirect_url Where the person comes back to, or an empty string for Rizamo's own page.
	 * @return array<string, mixed>|WP_Error
	 */
	public function connect_link( $network, $profile_id, $redirect_url = '' ) {
		$query = array( 'profileId' => $profile_id );
		if ( '' !== $redirect_url ) {
			$query['redirectUrl'] = $redirect_url;
		}
		return $this->request( 'GET', '/connect/' . rawurlencode( $network ), array( 'query' => $query ) );
	}

	/**
	 * What TikTok's posting screen needs for an account: its name and the choices it allows.
	 *
	 * @param string $account_id TikTok account id.
	 * @return array<string, mixed>|WP_Error
	 */
	public function tiktok_creator_info( $account_id ) {
		return $this->request( 'GET', '/accounts/' . rawurlencode( $account_id ) . '/tiktok/creator-info' );
	}

	/**
	 * A Discord account's channels, read from Discord now: each with its kind, whether Rizamo can post there, and a
	 * forum's tags.
	 *
	 * @param string $account_id Discord account id.
	 * @return array<string, mixed>|WP_Error
	 */
	public function discord_channels( $account_id ) {
		return $this->request( 'GET', '/accounts/' . rawurlencode( $account_id ) . '/discord/channels' );
	}

	/**
	 * Adds media: imported from a public address (`url`), or announced for upload (`contentType` and `size`).
	 *
	 * @param array<string, mixed> $body            Request body.
	 * @param string               $idempotency_key Key that makes a retry return the first answer.
	 * @return array<string, mixed>|WP_Error
	 */
	public function create_media( $body, $idempotency_key ) {
		return $this->request(
			'POST',
			'/media',
			array(
				'body'            => $body,
				'idempotency_key' => $idempotency_key,
				'timeout'         => 60,
			)
		);
	}

	/**
	 * Sends a file's bytes to one of the signed upload links `create_media` returned. Takes no API key.
	 *
	 * @param array<string, mixed> $part  One of `upload.parts`: url, method, headers.
	 * @param string               $bytes The bytes of this part.
	 * @return array<string, mixed>|WP_Error
	 */
	public function upload_part( $part, $bytes ) {
		$headers = isset( $part['headers'] ) && is_array( $part['headers'] ) ? $part['headers'] : array();
		$result  = wp_remote_request(
			(string) $part['url'],
			array(
				'method'     => isset( $part['method'] ) ? (string) $part['method'] : 'PUT',
				'headers'    => $headers,
				'body'       => $bytes,
				'timeout'    => 120,
				'user-agent' => self::user_agent(),
			)
		);
		return self::parse( $result );
	}

	/**
	 * Finishes a file sent in several parts.
	 *
	 * @param array<string, mixed> $complete `upload.complete`: url and method.
	 * @return array<string, mixed>|WP_Error
	 */
	public function complete_upload( $complete ) {
		$result = wp_remote_request(
			(string) $complete['url'],
			array(
				'method'     => isset( $complete['method'] ) ? (string) $complete['method'] : 'POST',
				'timeout'    => 60,
				'user-agent' => self::user_agent(),
			)
		);
		return self::parse( $result );
	}

	/**
	 * One media, with its status.
	 *
	 * @param string $media_id Media id (`med_`).
	 * @return array<string, mixed>|WP_Error
	 */
	public function get_media( $media_id ) {
		return $this->request( 'GET', '/media/' . rawurlencode( $media_id ) );
	}

	/**
	 * Makes a short link that counts its clicks.
	 *
	 * @param array<string, mixed> $body            url, utm, profileId.
	 * @param string               $idempotency_key Key that makes a retry return the first answer.
	 * @return array<string, mixed>|WP_Error
	 */
	public function create_link( $body, $idempotency_key ) {
		return $this->request(
			'POST',
			'/links',
			array(
				'body'            => $body,
				'idempotency_key' => $idempotency_key,
			)
		);
	}

	/**
	 * A short link with its clicks.
	 *
	 * @param string $link_id Link id (`lnk_`).
	 * @return array<string, mixed>|WP_Error
	 */
	public function get_link( $link_id ) {
		return $this->request( 'GET', '/links/' . rawurlencode( $link_id ) );
	}

	/**
	 * Creates a post in Rizamo: a draft, scheduled, or queued.
	 *
	 * @param array<string, mixed> $body            Request body.
	 * @param string               $idempotency_key Key that makes a retry return the first answer.
	 * @return array<string, mixed>|WP_Error
	 */
	public function create_post( $body, $idempotency_key ) {
		return $this->request(
			'POST',
			'/posts',
			array(
				'body'            => $body,
				'idempotency_key' => $idempotency_key,
				'timeout'         => 30,
			)
		);
	}

	/**
	 * Checks a post without creating it.
	 *
	 * @param array<string, mixed> $body Request body, as create_post() takes it.
	 * @return array<string, mixed>|WP_Error
	 */
	public function validate_post( $body ) {
		return $this->request( 'POST', '/posts/validate', array( 'body' => $body ) );
	}

	/**
	 * Sends a post out now.
	 *
	 * @param string $post_id         Rizamo post id.
	 * @param string $idempotency_key Key that makes a retry return the first answer.
	 * @return array<string, mixed>|WP_Error
	 */
	public function publish_post( $post_id, $idempotency_key ) {
		return $this->request(
			'POST',
			'/posts/' . rawurlencode( $post_id ) . '/publish',
			array(
				'body'            => new stdClass(),
				'idempotency_key' => $idempotency_key,
			)
		);
	}

	/**
	 * One post with each target's status and link.
	 *
	 * @param string $post_id Rizamo post id.
	 * @return array<string, mixed>|WP_Error
	 */
	public function get_post( $post_id ) {
		return $this->request( 'GET', '/posts/' . rawurlencode( $post_id ) );
	}
}
