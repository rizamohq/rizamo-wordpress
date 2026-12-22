<?php
/**
 * The plugin's settings and the account list it keeps for a few minutes.
 *
 * @package Rizamo
 */

defined( 'ABSPATH' ) || exit;

/**
 * Reads and writes the `rizamo_settings` option.
 */
class Rizamo_Settings {

	const OPTION        = 'rizamo_settings';
	const TOKEN_OPTION  = 'rizamo_site_token';
	const ACCOUNTS_KEY  = 'rizamo_accounts_';
	const PROFILES_KEY  = 'rizamo_profiles';
	const X_PRICES_KEY  = 'rizamo_x_prices';
	const QUEUE_KEY     = 'rizamo_queue_';
	const CACHE_MINUTES = 5;

	/**
	 * True while the plugin itself writes the option, so the settings form's cleaning leaves it as it is.
	 *
	 * @var bool
	 */
	public static $writing = false;

	/**
	 * Saved settings merged over the defaults.
	 *
	 * @return array<string, mixed>
	 */
	public static function all() {
		$saved = get_option( self::OPTION, array() );
		if ( ! is_array( $saved ) ) {
			$saved = array();
		}
		return array_merge( self::defaults(), $saved );
	}

	/**
	 * Settings of a new install.
	 *
	 * @return array<string, mixed>
	 */
	public static function defaults() {
		return array(
			'api_key'          => '',
			'profile_id'       => '',
			'post_types'       => array( 'post', 'product' ),
			'default_accounts' => array(),
			'default_when'     => 'publish',
			'template'         => "{title}\n\n{excerpt}\n\n{link}",
			'product_template' => "{title}\n{price}\n\n{excerpt}\n\n{link}",
			'short_links'      => true,
			'discord'          => array(),
		);
	}

	/**
	 * One setting.
	 *
	 * @param string $name Setting name.
	 * @return mixed
	 */
	public static function get( $name ) {
		$all = self::all();
		return isset( $all[ $name ] ) ? $all[ $name ] : null;
	}

	/**
	 * Changes some settings and keeps the rest.
	 *
	 * @param array<string, mixed> $changes Settings to change.
	 */
	public static function update( $changes ) {
		$saved = get_option( self::OPTION, array() );
		if ( ! is_array( $saved ) ) {
			$saved = array();
		}
		self::$writing = true;
		update_option( self::OPTION, array_merge( $saved, $changes ), false );
		self::$writing = false;
	}

	/**
	 * The saved API key, or an empty string.
	 *
	 * @return string
	 */
	public static function api_key() {
		return (string) self::get( 'api_key' );
	}

	/**
	 * Whether the plugin has a key and a brand, so it can post.
	 *
	 * @return bool
	 */
	public static function is_ready() {
		return '' !== self::api_key() && '' !== (string) self::get( 'profile_id' );
	}

	/**
	 * Post types that share automatically when published.
	 *
	 * @return string[]
	 */
	public static function post_types() {
		$types = self::get( 'post_types' );
		return is_array( $types ) ? array_values( array_filter( array_map( 'strval', $types ) ) ) : array();
	}

	/**
	 * A random token of this site, which keeps its idempotency keys apart from another site's with the same API key.
	 *
	 * @return string
	 */
	public static function site_token() {
		$token = (string) get_option( self::TOKEN_OPTION, '' );
		if ( '' === $token ) {
			$token = strtolower( wp_generate_password( 12, false, false ) );
			update_option( self::TOKEN_OPTION, $token, false );
		}
		return $token;
	}

	/**
	 * Runs once when the plugin is activated.
	 */
	public static function activate() {
		if ( false === get_option( self::OPTION, false ) ) {
			add_option( self::OPTION, self::defaults(), '', false );
		}
		self::site_token();
	}

	/**
	 * The brands the key reaches, kept for a few minutes.
	 *
	 * @param bool $fresh Ask Rizamo again instead of using the copy kept.
	 * @return array<int, array<string, mixed>>|WP_Error
	 */
	public static function profiles( $fresh = false ) {
		if ( ! $fresh ) {
			$cached = get_transient( self::PROFILES_KEY );
			if ( is_array( $cached ) ) {
				return $cached;
			}
		}
		$api      = new Rizamo_Api();
		$profiles = $api->profiles();
		if ( ! is_wp_error( $profiles ) ) {
			set_transient( self::PROFILES_KEY, $profiles, self::CACHE_MINUTES * MINUTE_IN_SECONDS );
		}
		return $profiles;
	}

	/**
	 * The chosen brand, or null.
	 *
	 * @return array<string, mixed>|null
	 */
	public static function profile() {
		$profile_id = (string) self::get( 'profile_id' );
		if ( '' === $profile_id ) {
			return null;
		}
		$profiles = self::profiles();
		if ( is_wp_error( $profiles ) ) {
			return null;
		}
		foreach ( $profiles as $profile ) {
			if ( isset( $profile['id'] ) && $profile['id'] === $profile_id ) {
				return $profile;
			}
		}
		return null;
	}

	/**
	 * The chosen brand's social accounts, kept for a few minutes.
	 *
	 * @param bool $fresh Ask Rizamo again instead of using the copy kept.
	 * @return array<int, array<string, mixed>>|WP_Error
	 */
	public static function accounts( $fresh = false ) {
		$profile_id = (string) self::get( 'profile_id' );
		if ( '' === $profile_id || '' === self::api_key() ) {
			return array();
		}
		$cache_key = self::ACCOUNTS_KEY . md5( $profile_id );
		if ( ! $fresh ) {
			$cached = get_transient( $cache_key );
			if ( is_array( $cached ) ) {
				return $cached;
			}
		}
		$api      = new Rizamo_Api();
		$accounts = $api->accounts( $profile_id );
		if ( is_wp_error( $accounts ) ) {
			return $accounts;
		}
		$keep = array();
		foreach ( $accounts as $account ) {
			$keep[] = array(
				'id'      => isset( $account['id'] ) ? (string) $account['id'] : '',
				'network' => isset( $account['network'] ) ? (string) $account['network'] : '',
				'handle'  => isset( $account['handle'] ) ? (string) $account['handle'] : '',
				'name'    => isset( $account['name'] ) ? (string) $account['name'] : '',
				'status'  => isset( $account['status'] ) ? (string) $account['status'] : '',
				'billing' => isset( $account['billing'] ) ? (string) $account['billing'] : '',
				'formats' => isset( $account['formats'] ) && is_array( $account['formats'] ) ? array_values( $account['formats'] ) : array(),
			);
		}
		set_transient( $cache_key, $keep, self::CACHE_MINUTES * MINUTE_IN_SECONDS );
		return $keep;
	}

	/**
	 * One account of the chosen brand, or null.
	 *
	 * @param string $account_id Account id.
	 * @return array<string, mixed>|null
	 */
	public static function account( $account_id ) {
		$accounts = self::accounts();
		if ( is_wp_error( $accounts ) ) {
			return null;
		}
		foreach ( $accounts as $account ) {
			if ( $account['id'] === $account_id ) {
				return $account;
			}
		}
		return null;
	}

	/**
	 * What a post on X costs the team's Rizamo balance, in US dollars, as Rizamo answers it: with text alone (`post`) and
	 * with a link (`link`). Kept for a day. Null without an X account in the brand, or when Rizamo does not say.
	 *
	 * @return array{post: float, link: float}|null
	 */
	public static function x_prices() {
		$accounts   = self::accounts();
		$account_id = '';
		foreach ( is_wp_error( $accounts ) ? array() : $accounts as $account ) {
			if ( 'x' === $account['network'] ) {
				$account_id = $account['id'];
				break;
			}
		}
		if ( '' === $account_id ) {
			return null;
		}
		$cached = get_transient( self::X_PRICES_KEY );
		if ( is_array( $cached ) ) {
			return empty( $cached ) ? null : $cached;
		}
		$api    = new Rizamo_Api();
		$prices = array();
		$texts  = array(
			'post' => 'Rizamo',
			'link' => 'https://rizamo.com',
		);
		foreach ( $texts as $kind => $text ) {
			// Checks a sample, creates nothing.
			$checked = $api->validate_post(
				array(
					'profileId' => (string) self::get( 'profile_id' ),
					'text'      => $text,
					'targets'   => array( array( 'accountId' => $account_id ) ),
				)
			);
			if ( is_wp_error( $checked ) || ! isset( $checked['targets'][0]['cost']['usd'] ) ) {
				$prices = array();
				break;
			}
			$prices[ $kind ] = (float) $checked['targets'][0]['cost']['usd'];
		}
		set_transient( self::X_PRICES_KEY, $prices, $prices ? DAY_IN_SECONDS : self::CACHE_MINUTES * MINUTE_IN_SECONDS );
		return $prices ? $prices : null;
	}

	/**
	 * A price in US dollars, to the cent or, where it has one, the tenth of a cent: $0.23, $0.018.
	 *
	 * @param float $usd Dollars.
	 * @return string
	 */
	public static function dollars( $usd ) {
		$cents = round( $usd * 100, 4 );
		return '$' . number_format( $usd, abs( $cents - round( $cents ) ) < 0.0001 ? 2 : 3, '.', '' );
	}

	/**
	 * What X costs, in words.
	 *
	 * @return string
	 */
	public static function x_cost_text() {
		$prices = self::x_prices();
		if ( ! $prices ) {
			return __( 'X charges for each post, more with a link. It is paid from your Rizamo balance.', 'rizamo' );
		}
		/* translators: 1: a price such as $0.018, 2: a price such as $0.23. */
		return sprintf( __( 'X charges for each post, paid from your Rizamo balance: %1$s, or %2$s with a link.', 'rizamo' ), self::dollars( $prices['post'] ), self::dollars( $prices['link'] ) );
	}

	/**
	 * Forgets the brands, accounts and Discord channels kept, so the next read asks Rizamo.
	 */
	public static function clear_cache() {
		delete_transient( self::PROFILES_KEY );
		delete_transient( self::X_PRICES_KEY );
		$profile_id = (string) self::get( 'profile_id' );
		if ( '' !== $profile_id ) {
			// The Discord accounts' channels too, read from the accounts kept before they are forgotten.
			$accounts = get_transient( self::ACCOUNTS_KEY . md5( $profile_id ) );
			$discord  = array();
			foreach ( is_array( $accounts ) ? $accounts : array() as $account ) {
				if ( isset( $account['network'], $account['id'] ) && 'discord' === $account['network'] ) {
					$discord[] = $account['id'];
				}
			}
			Rizamo_Discord::clear_cache( $discord );
			delete_transient( self::ACCOUNTS_KEY . md5( $profile_id ) );
			delete_transient( self::QUEUE_KEY . md5( $profile_id ) );
		}
	}

	/**
	 * Whether the chosen brand has no posting times in Rizamo, kept for a few minutes. False when it cannot tell.
	 *
	 * With none, a post sent "at the next free time in your queue" is saved in Rizamo as a draft.
	 *
	 * @return bool
	 */
	public static function queue_is_empty() {
		$profile_id = (string) self::get( 'profile_id' );
		if ( '' === $profile_id || '' === self::api_key() ) {
			return false;
		}
		$cache_key = self::QUEUE_KEY . md5( $profile_id );
		$cached    = get_transient( $cache_key );
		if ( is_array( $cached ) && isset( $cached['slots'] ) ) {
			return 0 === (int) $cached['slots'];
		}
		$api   = new Rizamo_Api();
		$queue = $api->queue( $profile_id );
		if ( is_wp_error( $queue ) || ! isset( $queue['slots'] ) || ! is_array( $queue['slots'] ) ) {
			return false;
		}
		$slots = count( $queue['slots'] );
		set_transient( $cache_key, array( 'slots' => $slots ), self::CACHE_MINUTES * MINUTE_IN_SECONDS );
		return 0 === $slots;
	}

	/**
	 * What to tell people about an account that cannot post right now, or an empty string.
	 *
	 * @param array<string, mixed> $account Account as accounts() keeps it.
	 * @return string
	 */
	public static function account_problem( $account ) {
		if ( 'disconnected' === $account['status'] ) {
			return __( 'Disconnected: log in again in Rizamo.', 'rizamo' );
		}
		if ( 'awaiting_payment' === $account['billing'] ) {
			return __( 'Waiting for payment in Rizamo.', 'rizamo' );
		}
		if ( 'paused' === $account['billing'] ) {
			return __( 'Paused: your Rizamo plan does not cover it.', 'rizamo' );
		}
		if ( 'expiring' === $account['status'] ) {
			return __( 'Log in again in Rizamo soon.', 'rizamo' );
		}
		return '';
	}
}
