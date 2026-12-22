<?php
/**
 * Settings, Rizamo: the API key, the brand, its social accounts, and how posts share.
 *
 * @package Rizamo
 */

defined( 'ABSPATH' ) || exit;

/**
 * The settings page and its actions (test the key, connect an account, remove the key).
 */
class Rizamo_Admin_Settings {

	const PAGE        = 'rizamo';
	const BILLING_KEY = 'rizamo_billing';

	/**
	 * Hooks into WordPress.
	 */
	public static function init() {
		add_action( 'admin_menu', array( __CLASS__, 'menu' ) );
		// On init, not admin_init, so writes from REST, WP-Cron, WP-CLI and the front end are cleaned too.
		add_action( 'init', array( __CLASS__, 'register' ) );
		add_action( 'admin_post_rizamo_test', array( __CLASS__, 'test' ) );
		add_action( 'admin_post_rizamo_connect', array( __CLASS__, 'connect' ) );
		add_action( 'admin_post_rizamo_disconnect', array( __CLASS__, 'disconnect' ) );
		add_action( 'admin_notices', array( __CLASS__, 'setup_notice' ) );
		add_filter( 'plugin_action_links_' . plugin_basename( RIZAMO_FILE ), array( __CLASS__, 'action_links' ) );
	}

	/**
	 * The settings page's address.
	 *
	 * @param array<string, string> $args Extra query arguments.
	 * @return string
	 */
	public static function url( $args = array() ) {
		return add_query_arg( array_merge( array( 'page' => self::PAGE ), $args ), admin_url( 'options-general.php' ) );
	}

	/**
	 * Adds Settings, Rizamo.
	 */
	public static function menu() {
		$hook = add_options_page( __( 'Rizamo', 'rizamo' ), __( 'Rizamo', 'rizamo' ), 'manage_options', self::PAGE, array( __CLASS__, 'render' ) );
		add_action( 'admin_print_styles-' . $hook, array( __CLASS__, 'styles' ) );
		add_action( 'load-' . $hook, array( __CLASS__, 'came_back' ) );
	}

	/**
	 * Loads the page's styles, and the script that shows the tags and note of the Discord channel picked.
	 */
	public static function styles() {
		Rizamo_Editor::register_shared();
		wp_enqueue_style( 'rizamo-admin' );
		wp_enqueue_script( 'rizamo-shared' );
		wp_add_inline_script( 'rizamo-shared', 'if ( window.rizamoDiscord ) { window.rizamoDiscord.wire( document ); }' );
	}

	/**
	 * A "Settings" link under the plugin's name in Plugins.
	 *
	 * @param string[] $links Links.
	 * @return string[]
	 */
	public static function action_links( $links ) {
		array_unshift( $links, '<a href="' . esc_url( self::url() ) . '">' . esc_html__( 'Settings', 'rizamo' ) . '</a>' );
		return $links;
	}

	/**
	 * One notice, on the Plugins screen only, until the plugin is set up.
	 */
	public static function setup_notice() {
		$screen = get_current_screen();
		if ( ! $screen || 'plugins' !== $screen->id || ! current_user_can( 'manage_options' ) || Rizamo_Settings::is_ready() ) {
			return;
		}
		echo '<div class="notice notice-info"><p>' . esc_html__( 'Rizamo is almost ready: add your API key and pick a brand to share your posts on social media.', 'rizamo' ) . ' <a href="' . esc_url( self::url() ) . '">' . esc_html__( 'Set it up', 'rizamo' ) . '</a></p></div>';
	}

	/**
	 * Registers the option with its cleaning.
	 */
	public static function register() {
		register_setting(
			self::PAGE,
			Rizamo_Settings::OPTION,
			array(
				'type'              => 'array',
				'sanitize_callback' => array( __CLASS__, 'sanitize' ),
				'show_in_rest'      => false,
				'default'           => Rizamo_Settings::defaults(),
			)
		);
	}

	/**
	 * Cleans every write of the settings, field by field. A submission of the settings form is read first: a new
	 * API key is tested, and kept only when Rizamo takes it, and only the sections the form showed change.
	 *
	 * @param mixed $input Submitted settings.
	 * @return array<string, mixed>
	 */
	public static function sanitize( $input ) {
		$input = is_array( $input ) ? $input : array();
		// The plugin's own writes and WordPress's second pass, when it adds the option for the first time, carry no
		// form marker. They skip the form's steps, and are cleaned below like any other write. So does a write outside
		// wp-admin that copies the marker: the form's steps need wp-admin's functions.
		if ( ! Rizamo_Settings::$writing && ! empty( $input['form'] ) && function_exists( 'add_settings_error' ) ) {
			$input = self::read_form( $input );
		}
		return self::clean( $input );
	}

	/**
	 * Keeps the known settings only, each cleaned to its type. Each field takes the first valid value of what is
	 * written, what is saved and the default, so a bad value never turns a setting into another one (such as a
	 * Rizamo draft into posting on publish).
	 *
	 * @param array<string, mixed> $input Settings to keep.
	 * @return array<string, mixed>
	 */
	private static function clean( $input ) {
		$sources = array( $input, Rizamo_Settings::all(), Rizamo_Settings::defaults() );
		$pick    = static function ( $field, $clean ) use ( $sources ) {
			foreach ( $sources as $source ) {
				if ( array_key_exists( $field, $source ) ) {
					$value = $clean( $source[ $field ] );
					if ( null !== $value ) {
						return $value;
					}
				}
			}
			return null;
		};
		$text    = static function ( $value ) {
			return is_string( $value ) ? trim( sanitize_text_field( $value ) ) : null;
		};
		$id      = static function ( $value ) {
			if ( ! is_string( $value ) ) {
				return null;
			}
			$clean = Rizamo_Post_Data::clean_id( $value );
			// An empty id clears the brand; one that is not an id keeps the saved brand.
			return '' === $value || '' !== $clean ? $clean : null;
		};
		$keys    = static function ( $value ) {
			return is_array( $value ) ? array_values( array_filter( array_map( 'sanitize_key', array_filter( $value, 'is_string' ) ) ) ) : null;
		};
		$ids     = static function ( $value ) {
			return is_array( $value ) ? array_values( array_filter( array_map( array( 'Rizamo_Post_Data', 'clean_id' ), $value ) ) ) : null;
		};
		$when    = static function ( $value ) {
			$value = is_string( $value ) ? sanitize_key( $value ) : '';
			return in_array( $value, array( 'publish', 'queue', 'draft' ), true ) ? $value : null;
		};
		$caption = static function ( $value ) {
			return is_string( $value ) ? substr( sanitize_textarea_field( $value ), 0, 5000 ) : null;
		};
		$flag    = static function ( $value ) {
			return is_scalar( $value ) || null === $value ? ! empty( $value ) : null;
		};
		$discord = static function ( $value ) {
			return is_array( $value ) ? Rizamo_Discord::clean_choices( $value ) : null;
		};
		// In the order of Rizamo_Settings::defaults(), so clean settings come back exactly as they went in.
		return array(
			'api_key'          => $pick( 'api_key', $text ),
			'profile_id'       => $pick( 'profile_id', $id ),
			'post_types'       => $pick( 'post_types', $keys ),
			'default_accounts' => $pick( 'default_accounts', $ids ),
			'default_when'     => $pick( 'default_when', $when ),
			'template'         => $pick( 'template', $caption ),
			'product_template' => $pick( 'product_template', $caption ),
			'short_links'      => $pick( 'short_links', $flag ),
			'discord'          => $pick( 'discord', $discord ),
		);
	}

	/**
	 * Reads a submission of the settings form: tests a new API key, and changes the sections the form showed.
	 *
	 * @param array<string, mixed> $input Submitted settings.
	 * @return array<string, mixed>
	 */
	private static function read_form( $input ) {
		$old = Rizamo_Settings::all();
		$out = $old;

		$key         = isset( $input['api_key'] ) ? trim( sanitize_text_field( $input['api_key'] ) ) : '';
		$new_profile = isset( $input['profile_id'] ) ? Rizamo_Post_Data::clean_id( $input['profile_id'] ) : $old['profile_id'];

		if ( '' !== $key && $key !== $old['api_key'] ) {
			$api      = new Rizamo_Api( $key );
			$profiles = $api->profiles();
			if ( is_wp_error( $profiles ) && ! Rizamo_Api::is_retryable( $profiles ) ) {
				add_settings_error( self::PAGE, 'rizamo_key', $profiles->get_error_message() );
				return $old;
			}
			$out['api_key'] = $key;
			if ( is_wp_error( $profiles ) ) {
				add_settings_error( self::PAGE, 'rizamo_key', __( 'The key is saved, but Rizamo could not be reached to check it. Use Test connection in a moment.', 'rizamo' ), 'warning' );
			} else {
				set_transient( Rizamo_Settings::PROFILES_KEY, $profiles, Rizamo_Settings::CACHE_MINUTES * MINUTE_IN_SECONDS );
				$ids = wp_list_pluck( $profiles, 'id' );
				if ( 1 === count( $ids ) ) {
					$new_profile = $ids[0];
				} elseif ( ! in_array( $new_profile, $ids, true ) ) {
					$new_profile = '';
				}
				add_settings_error( self::PAGE, 'rizamo_key', __( 'Connected to Rizamo.', 'rizamo' ), 'success' );
			}
		}

		if ( $new_profile !== $old['profile_id'] ) {
			$out['profile_id']       = $new_profile;
			$out['default_accounts'] = array();
			$out['discord']          = array();
			if ( '' !== $new_profile ) {
				$out['default_accounts'] = self::preselect( new Rizamo_Api( $out['api_key'] ), $new_profile );
			}
		} else {
			if ( isset( $input['accounts_shown'] ) ) {
				$accounts                = isset( $input['default_accounts'] ) && is_array( $input['default_accounts'] ) ? $input['default_accounts'] : array();
				$out['default_accounts'] = array_values( array_filter( array_map( array( 'Rizamo_Post_Data', 'clean_id' ), $accounts ) ) );
			}
			if ( isset( $input['discord_shown'] ) ) {
				$out['discord'] = self::read_discord( isset( $input['discord'] ) && is_array( $input['discord'] ) ? $input['discord'] : array(), $old['discord'] );
			}
		}

		if ( isset( $input['sharing_shown'] ) ) {
			// No post_types means every box was unticked; a value that is not a list keeps the saved types.
			if ( ! isset( $input['post_types'] ) || is_array( $input['post_types'] ) ) {
				$types             = isset( $input['post_types'] ) ? array_map( 'sanitize_key', array_filter( $input['post_types'], 'is_string' ) ) : array();
				$out['post_types'] = array_values( array_intersect( $types, Rizamo_Post_Data::shareable_types() ) );
			}
			$when                = isset( $input['default_when'] ) && is_string( $input['default_when'] ) ? sanitize_key( $input['default_when'] ) : '';
			$out['default_when'] = in_array( $when, array( 'publish', 'queue', 'draft' ), true ) ? $when : $old['default_when'];
			$out['short_links']  = ! empty( $input['short_links'] );
			foreach ( array( 'template', 'product_template' ) as $field ) {
				if ( isset( $input[ $field ] ) && is_string( $input[ $field ] ) ) {
					$out[ $field ] = substr( sanitize_textarea_field( $input[ $field ] ), 0, 5000 );
				}
			}
		}

		Rizamo_Settings::clear_cache();
		delete_transient( self::BILLING_KEY );
		return $out;
	}

	/**
	 * Reads the Discord channels new posts go to, one for each Discord account of the brand. A channel is kept only when
	 * it is one of the server's (when the channels can be read), with the tags of a forum or media channel that are its
	 * own. An account the form did not send keeps its channel; an empty one has none.
	 *
	 * @param array<string, mixed> $input Submitted choices, keyed by account: `channel`, and `tags` keyed by channel.
	 * @param mixed                $saved The saved choices.
	 * @return array<string, array{channel: string, tags: string[]}>
	 */
	private static function read_discord( $input, $saved ) {
		$out      = Rizamo_Discord::clean_choices( $saved );
		$accounts = Rizamo_Settings::accounts();
		if ( is_wp_error( $accounts ) ) {
			return $out;
		}
		$kept = array();
		foreach ( $accounts as $account ) {
			if ( 'discord' !== $account['network'] ) {
				continue;
			}
			$id    = $account['id'];
			$given = isset( $input[ $id ] ) && is_array( $input[ $id ] ) ? $input[ $id ] : array();
			if ( ! array_key_exists( 'channel', $given ) || ! is_string( $given['channel'] ) ) {
				// Not sent, such as a channel Rizamo can no longer post in, shown but not choosable: kept as it was.
				if ( isset( $out[ $id ] ) ) {
					$kept[ $id ] = $out[ $id ];
				}
				continue;
			}
			$channel = trim( sanitize_text_field( $given['channel'] ) );
			if ( '' === $channel ) {
				continue;
			}
			if ( ! preg_match( Rizamo_Discord::ID, $channel ) ) {
				if ( isset( $out[ $id ] ) ) {
					$kept[ $id ] = $out[ $id ];
				}
				continue;
			}
			$tags = isset( $given['tags'][ $channel ] ) && is_array( $given['tags'][ $channel ] ) ? array_values( array_filter( $given['tags'][ $channel ], 'is_string' ) ) : array();
			$list = Rizamo_Discord::channels( $id );
			if ( ! is_wp_error( $list ) ) {
				$found = Rizamo_Discord::find( $list, $channel );
				if ( ! $found ) {
					if ( isset( $out[ $id ] ) ) {
						$kept[ $id ] = $out[ $id ];
					}
					continue;
				}
				$tags = Rizamo_Discord::is_forum( $found['kind'] ) ? array_values( array_intersect( $tags, array_column( $found['tags'], 'id' ) ) ) : array();
				if ( $found['requiresTag'] && ! $tags && function_exists( 'add_settings_error' ) ) {
					/* translators: 1: a Discord server's name, 2: a channel's name, such as ideas. */
					add_settings_error( self::PAGE, 'rizamo_discord_tag', sprintf( __( 'Discord %1$s: #%2$s asks every post for a tag. Pick one, or posts there are not sent.', 'rizamo' ), $account['handle'], $found['name'] ), 'warning' );
				}
			}
			$kept[ $id ] = array(
				'channel' => $channel,
				'tags'    => $tags,
			);
		}
		return Rizamo_Discord::clean_choices( $kept );
	}

	/**
	 * The accounts a new brand posts to by default: every account that can post, but YouTube, which needs a video, paid
	 * networks (X), whose posts cost money, and Discord, which needs a channel picked first.
	 *
	 * @param Rizamo_Api $api        API client with the key to use.
	 * @param string     $profile_id Brand.
	 * @return string[]
	 */
	private static function preselect( $api, $profile_id ) {
		$accounts = $api->accounts( $profile_id );
		if ( is_wp_error( $accounts ) ) {
			return array();
		}
		$ids = array();
		foreach ( $accounts as $account ) {
			$network = isset( $account['network'] ) ? (string) $account['network'] : '';
			$rules   = Rizamo_Networks::get( $network );
			if ( ! in_array( $network, array( 'youtube', 'discord' ), true ) && ! Rizamo_Networks::is_paid( $network ) && $rules['live'] && isset( $account['status'] ) && 'disconnected' !== $account['status'] ) {
				$ids[] = (string) $account['id'];
			}
		}
		return $ids;
	}

	/**
	 * A notice to show once on the settings page, after an action.
	 *
	 * @param string $type    success, warning, error or info.
	 * @param string $message Text.
	 */
	private static function flash( $type, $message ) {
		set_transient(
			'rizamo_notice_' . get_current_user_id(),
			array(
				'type'    => $type,
				'message' => $message,
			),
			120
		);
	}

	/**
	 * Admin action: checks the saved key and the brand's accounts again.
	 */
	public static function test() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You cannot change these settings.', 'rizamo' ) );
		}
		check_admin_referer( 'rizamo_test' );
		Rizamo_Settings::clear_cache();
		delete_transient( self::BILLING_KEY );
		$profiles = Rizamo_Settings::profiles( true );
		if ( is_wp_error( $profiles ) ) {
			self::flash( 'error', $profiles->get_error_message() );
		} else {
			$accounts = Rizamo_Settings::accounts( true );
			if ( is_wp_error( $accounts ) ) {
				self::flash( 'error', $accounts->get_error_message() );
			} elseif ( '' === (string) Rizamo_Settings::get( 'profile_id' ) ) {
				/* translators: %d: number of brands. */
				self::flash( 'success', sprintf( _n( 'Rizamo answered: your key reaches %d brand. Pick it below.', 'Rizamo answered: your key reaches %d brands. Pick one below.', count( $profiles ), 'rizamo' ), count( $profiles ) ) );
			} else {
				/* translators: %d: number of social accounts. */
				self::flash( 'success', sprintf( _n( 'Rizamo answered: the brand has %d social account.', 'Rizamo answered: the brand has %d social accounts.', count( $accounts ), 'rizamo' ), count( $accounts ) ) );
			}
		}
		wp_safe_redirect( self::url() );
		exit;
	}

	/**
	 * Admin action: forgets the API key and the brand.
	 */
	public static function disconnect() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You cannot change these settings.', 'rizamo' ) );
		}
		check_admin_referer( 'rizamo_disconnect' );
		Rizamo_Settings::clear_cache();
		Rizamo_Settings::update(
			array(
				'api_key'          => '',
				'profile_id'       => '',
				'default_accounts' => array(),
				'discord'          => array(),
			)
		);
		delete_transient( self::BILLING_KEY );
		self::flash( 'success', __( 'The API key is removed. Nothing is shared until you add one again.', 'rizamo' ) );
		wp_safe_redirect( self::url() );
		exit;
	}

	/**
	 * Admin action: asks Rizamo for a connect link for one network and sends the person there.
	 */
	public static function connect() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You cannot change these settings.', 'rizamo' ) );
		}
		check_admin_referer( 'rizamo_connect' );
		$network = isset( $_GET['network'] ) ? sanitize_key( wp_unslash( $_GET['network'] ) ) : '';
		$rules   = Rizamo_Networks::get( $network );
		if ( empty( $rules['connectable'] ) || ! Rizamo_Settings::is_ready() ) {
			wp_safe_redirect( self::url() );
			exit;
		}

		// Not wp_nonce_url(), which writes & as &amp; for a page: Rizamo sends people to this address as it is.
		$back = self::url(
			array(
				'rizamo_back' => '1',
				'_wpnonce'    => wp_create_nonce( 'rizamo_back' ),
			)
		);
		$api  = new Rizamo_Api();
		$link = $api->connect_link( $network, (string) Rizamo_Settings::get( 'profile_id' ), self::can_come_back( $back ) ? $back : '' );
		if ( is_wp_error( $link ) || empty( $link['url'] ) ) {
			self::flash( 'error', is_wp_error( $link ) ? $link->get_error_message() : __( 'Rizamo did not give a link. Try again.', 'rizamo' ) );
			wp_safe_redirect( self::url() );
			exit;
		}

		$url  = esc_url_raw( (string) $link['url'] );
		$host = wp_parse_url( $url, PHP_URL_HOST );
		if ( ! self::is_rizamo_host( $host ) ) {
			self::flash( 'error', __( 'Rizamo gave a link this site does not trust.', 'rizamo' ) );
			wp_safe_redirect( self::url() );
			exit;
		}
		add_filter(
			'allowed_redirect_hosts',
			static function ( $hosts ) use ( $host ) {
				$hosts[] = $host;
				return $hosts;
			}
		);
		wp_safe_redirect( $url );
		exit;
	}

	/**
	 * Whether Rizamo can send people back to this address: https, or a local address while developing.
	 *
	 * @param string $url Address.
	 * @return bool
	 */
	private static function can_come_back( $url ) {
		$scheme = wp_parse_url( $url, PHP_URL_SCHEME );
		$host   = wp_parse_url( $url, PHP_URL_HOST );
		return 'https' === $scheme || in_array( $host, array( 'localhost', '127.0.0.1' ), true );
	}

	/**
	 * Whether a host is Rizamo's: rizamo.com and its subdomains, or the host of RIZAMO_API_BASE and RIZAMO_APP_URL.
	 *
	 * @param mixed $host Host.
	 * @return bool
	 */
	private static function is_rizamo_host( $host ) {
		if ( ! is_string( $host ) || '' === $host ) {
			return false;
		}
		if ( 'rizamo.com' === $host || '.rizamo.com' === substr( $host, -11 ) ) {
			return true;
		}
		$known = array( wp_parse_url( Rizamo_Api::base_url(), PHP_URL_HOST ), wp_parse_url( Rizamo_Api::app_url(), PHP_URL_HOST ) );
		return in_array( $host, $known, true );
	}

	/**
	 * Back from connecting an account on a network: says what happened, once. It then moves to the page's own address,
	 * as saving the settings or loading the page again would otherwise tick the account again.
	 */
	public static function came_back() {
		// The nonce was put in the address the person comes back to, before they left for the network.
		if ( ! current_user_can( 'manage_options' ) || ! isset( $_GET['rizamo_back'], $_GET['_wpnonce'] ) || ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_GET['_wpnonce'] ) ), 'rizamo_back' ) ) {
			return;
		}
		$status = isset( $_GET['status'] ) ? sanitize_key( wp_unslash( $_GET['status'] ) ) : '';
		Rizamo_Settings::clear_cache();
		delete_transient( self::BILLING_KEY );
		if ( 'connected' === $status ) {
			$ids      = isset( $_GET['accountIds'] ) ? array_filter( array_map( array( 'Rizamo_Post_Data', 'clean_id' ), explode( ',', sanitize_text_field( wp_unslash( $_GET['accountIds'] ) ) ) ) ) : array();
			$accounts = Rizamo_Settings::accounts( true );
			$defaults = (array) Rizamo_Settings::get( 'default_accounts' );
			$message  = __( 'Account connected.', 'rizamo' );
			if ( ! is_wp_error( $accounts ) ) {
				foreach ( $accounts as $account ) {
					if ( ! in_array( $account['id'], $ids, true ) ) {
						continue;
					}
					if ( Rizamo_Networks::is_paid( $account['network'] ) ) {
						$message = __( 'Account connected. New posts do not go to X until you tick it below, as X charges for each post.', 'rizamo' );
					} elseif ( 'discord' === $account['network'] ) {
						// No channel is picked for it yet, so it is not ticked: a post would have nowhere to go.
						$message = __( 'Server connected. Pick the channel new posts go to below, then tick it.', 'rizamo' );
					} elseif ( 'youtube' !== $account['network'] ) {
						$defaults[] = $account['id'];
						$message    = __( 'Account connected. New posts share to it by default: change that below.', 'rizamo' );
					}
				}
				Rizamo_Settings::update( array( 'default_accounts' => array_values( array_unique( $defaults ) ) ) );
			}
			self::flash( 'success', $message );
		} else {
			$message = isset( $_GET['message'] ) ? sanitize_text_field( wp_unslash( $_GET['message'] ) ) : '';
			self::flash( 'error', '' !== $message ? $message : __( 'The account was not connected.', 'rizamo' ) );
		}
		wp_safe_redirect( self::url() );
		exit;
	}

	/**
	 * What one more account costs, kept for a few minutes. Null when the key cannot read the plan.
	 *
	 * @return array<string, mixed>|null
	 */
	private static function billing() {
		$billing = get_transient( self::BILLING_KEY );
		if ( is_array( $billing ) ) {
			return empty( $billing ) ? null : $billing;
		}
		$api     = new Rizamo_Api();
		$billing = $api->billing();
		$keep    = is_wp_error( $billing ) ? array() : $billing;
		set_transient( self::BILLING_KEY, $keep, Rizamo_Settings::CACHE_MINUTES * MINUTE_IN_SECONDS );
		return empty( $keep ) ? null : $keep;
	}

	/**
	 * Prints the settings page.
	 */
	public static function render() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		$settings = Rizamo_Settings::all();
		$has_key  = '' !== $settings['api_key'];
		$option   = Rizamo_Settings::OPTION;

		echo '<div class="wrap rizamo-settings">';
		echo '<h1>' . esc_html__( 'Rizamo', 'rizamo' ) . '</h1>';
		echo '<p class="rizamo-lead">' . esc_html__( 'Share your posts and products on Instagram, Facebook, TikTok, Threads, LinkedIn, YouTube, Google Business, X, Bluesky, Telegram and Discord, with a caption for each.', 'rizamo' ) . '</p>';

		$notice = get_transient( 'rizamo_notice_' . get_current_user_id() );
		if ( is_array( $notice ) ) {
			delete_transient( 'rizamo_notice_' . get_current_user_id() );
			echo '<div class="notice notice-' . esc_attr( $notice['type'] ) . ' is-dismissible"><p>' . esc_html( $notice['message'] ) . '</p></div>';
		}

		echo '<form method="post" action="options.php">';
		settings_fields( self::PAGE );
		echo '<input type="hidden" name="' . esc_attr( $option ) . '[form]" value="1" />';

		// 1. The Rizamo account.
		echo '<div class="rizamo-card">';
		echo '<h2>' . esc_html__( 'Rizamo account', 'rizamo' ) . '</h2>';
		if ( $has_key ) {
			/* translators: %s: the last four characters of the API key. */
			echo '<p class="rizamo-connected"><span class="rizamo-dot is-ok" aria-hidden="true"></span> ' . esc_html( sprintf( __( 'Connected with the key ending in %s.', 'rizamo' ), substr( $settings['api_key'], -4 ) ) ) . ' ';
			echo '<a href="' . esc_url( wp_nonce_url( admin_url( 'admin-post.php?action=rizamo_test' ), 'rizamo_test' ) ) . '">' . esc_html__( 'Test connection', 'rizamo' ) . '</a> · ';
			echo '<a class="rizamo-danger" href="' . esc_url( wp_nonce_url( admin_url( 'admin-post.php?action=rizamo_disconnect' ), 'rizamo_disconnect' ) ) . '">' . esc_html__( 'Remove key', 'rizamo' ) . '</a></p>';
		} else {
			echo '<p>' . esc_html__( 'Rizamo posts to your social accounts for you. It is free for 2 social accounts, with no card.', 'rizamo' ) . '</p>';
			echo '<ol class="rizamo-steps"><li><a href="' . esc_url( Rizamo_Api::app_link( '/sign-up' ) ) . '" target="_blank" rel="noopener noreferrer">' . esc_html__( 'Create a free Rizamo account', 'rizamo' ) . '</a> ' . esc_html__( 'and connect your social accounts.', 'rizamo' ) . '</li>';
			echo '<li><a href="' . esc_url( Rizamo_Api::app_link( '/developers' ) ) . '" target="_blank" rel="noopener noreferrer">' . esc_html__( 'Create an API key', 'rizamo' ) . '</a> ' . esc_html__( 'under Developers, and paste it here.', 'rizamo' ) . '</li></ol>';
		}
		echo '<p><label for="rizamo-api-key"><strong>' . esc_html( $has_key ? __( 'Replace the API key', 'rizamo' ) : __( 'API key', 'rizamo' ) ) . '</strong></label><br />';
		echo '<input type="password" id="rizamo-api-key" class="regular-text code" name="' . esc_attr( $option ) . '[api_key]" value="" autocomplete="off" spellcheck="false" placeholder="rz_live_..." /></p>';
		echo '<p class="description">' . esc_html__( 'Leave all permissions on when you create the key, or give it at least: read and write posts, media and links, and read accounts. Connecting accounts from here also needs write accounts.', 'rizamo' ) . '</p>';
		echo '</div>';

		if ( $has_key ) {
			self::render_brand( $settings, $option );
		}
		if ( Rizamo_Settings::is_ready() ) {
			self::render_accounts( $settings, $option );
		}
		self::render_sharing( $settings, $option );

		submit_button( __( 'Save settings', 'rizamo' ) );
		echo '</form></div>';
	}

	/**
	 * Prints the brand picker.
	 *
	 * @param array<string, mixed> $settings Settings.
	 * @param string               $option   Option name for the fields.
	 */
	private static function render_brand( $settings, $option ) {
		echo '<div class="rizamo-card">';
		echo '<h2>' . esc_html__( 'Brand', 'rizamo' ) . '</h2>';
		echo '<p class="description">' . esc_html__( 'A brand groups the social accounts this site posts to. Rizamo calls brands profiles.', 'rizamo' ) . '</p>';
		$profiles = Rizamo_Settings::profiles();
		if ( is_wp_error( $profiles ) ) {
			echo '<div class="notice notice-error inline"><p>' . esc_html( $profiles->get_error_message() ) . '</p></div>';
			echo '<input type="hidden" name="' . esc_attr( $option ) . '[profile_id]" value="' . esc_attr( $settings['profile_id'] ) . '" />';
		} else {
			echo '<p><label for="rizamo-profile" class="screen-reader-text">' . esc_html__( 'Brand', 'rizamo' ) . '</label><select id="rizamo-profile" name="' . esc_attr( $option ) . '[profile_id]">';
			echo '<option value="">' . esc_html__( 'Choose a brand', 'rizamo' ) . '</option>';
			foreach ( $profiles as $profile ) {
				echo '<option value="' . esc_attr( $profile['id'] ) . '" ' . selected( $settings['profile_id'], $profile['id'], false ) . '>' . esc_html( $profile['name'] ) . '</option>';
			}
			echo '</select></p>';
		}
		echo '</div>';
	}

	/**
	 * Prints the brand's accounts, which ones posts go to by default, and the buttons to connect more.
	 *
	 * @param array<string, mixed> $settings Settings.
	 * @param string               $option   Option name for the fields.
	 */
	private static function render_accounts( $settings, $option ) {
		echo '<div class="rizamo-card" id="rizamo-accounts">';
		echo '<h2>' . esc_html__( 'Social accounts', 'rizamo' ) . '</h2>';
		$accounts = Rizamo_Settings::accounts();
		if ( is_wp_error( $accounts ) ) {
			echo '<div class="notice notice-error inline"><p>' . esc_html( $accounts->get_error_message() ) . '</p></div>';
		} elseif ( ! $accounts ) {
			echo '<p>' . esc_html__( 'No social accounts in this brand yet. Connect one below.', 'rizamo' ) . '</p>';
		} else {
			echo '<input type="hidden" name="' . esc_attr( $option ) . '[accounts_shown]" value="1" />';
			echo '<table class="widefat striped rizamo-accounts"><thead><tr><th>' . esc_html__( 'Account', 'rizamo' ) . '</th><th>' . esc_html__( 'State', 'rizamo' ) . '</th><th>' . esc_html__( 'New posts go here', 'rizamo' ) . '</th></tr></thead><tbody>';
			$defaults = (array) $settings['default_accounts'];
			$discord  = Rizamo_Discord::clean_choices( $settings['discord'] );
			foreach ( $accounts as $account ) {
				$rules   = Rizamo_Networks::get( $account['network'] );
				$problem = $rules['live'] ? Rizamo_Settings::account_problem( $account ) : __( 'Not available yet.', 'rizamo' );
				$label   = $rules['name'] . ' ' . $account['handle'];
				echo '<tr><td><strong>' . esc_html( $rules['name'] ) . '</strong> ' . esc_html( $account['handle'] );
				if ( '' !== $account['name'] && $account['name'] !== $account['handle'] ) {
					echo '<br /><span class="description">' . esc_html( $account['name'] ) . '</span>';
				}
				echo '</td><td>';
				if ( '' === $problem ) {
					echo '<span class="rizamo-dot is-ok" aria-hidden="true"></span> ' . esc_html__( 'Ready', 'rizamo' );
				} else {
					echo '<span class="rizamo-dot is-bad" aria-hidden="true"></span> ' . esc_html( $problem );
				}
				if ( 'youtube' === $account['network'] ) {
					echo '<br /><span class="description">' . esc_html__( 'Needs a video on the post.', 'rizamo' ) . '</span>';
				}
				if ( 'tiktok' === $account['network'] ) {
					echo '<br /><span class="description">' . esc_html__( 'Goes to the TikTok app as a draft unless you answer TikTok\'s questions on the post.', 'rizamo' ) . '</span>';
				}
				if ( Rizamo_Networks::is_paid( $account['network'] ) ) {
					echo '<br /><span class="description">' . esc_html( Rizamo_Settings::x_cost_text() ) . '</span>';
				}
				if ( 'discord' === $account['network'] && empty( $discord[ $account['id'] ] ) ) {
					echo '<br /><span class="description">' . esc_html__( 'Pick its channel below.', 'rizamo' ) . '</span>';
				}
				echo '</td><td><label><input type="checkbox" name="' . esc_attr( $option ) . '[default_accounts][]" value="' . esc_attr( $account['id'] ) . '" ' . checked( in_array( $account['id'], $defaults, true ), true, false ) . ' ' . disabled( ! $rules['live'], true, false ) . ' /><span class="screen-reader-text">' . esc_html( $label ) . '</span></label></td></tr>';
			}
			echo '</tbody></table>';
			self::render_discord( $accounts, $discord, $option );
		}

		echo '<h3>' . esc_html__( 'Connect another account', 'rizamo' ) . '</h3>';
		echo '<p class="rizamo-connect">';
		foreach ( Rizamo_Networks::all() as $network => $rules ) {
			if ( empty( $rules['connectable'] ) ) {
				continue;
			}
			$link = wp_nonce_url(
				add_query_arg(
					array(
						'action'  => 'rizamo_connect',
						'network' => $network,
					),
					admin_url( 'admin-post.php' )
				),
				'rizamo_connect'
			);
			echo '<a class="button" href="' . esc_url( $link ) . '">' . esc_html( $rules['name'] ) . '</a> ';
		}
		echo '</p>';
		echo '<p class="description">' . esc_html__( 'Facebook also brings the Instagram accounts linked to your Pages. For Telegram, you add Rizamo\'s bot to your channel or group, and for Discord to your server.', 'rizamo' ) . '</p>';

		$billing = self::billing();
		if ( $billing && isset( $billing['balance']['amount'] ) && ! is_wp_error( $accounts ) && in_array( 'x', wp_list_pluck( $accounts, 'network' ), true ) ) {
			// Whole cents, rounded down, as Rizamo shows it.
			$left = floor( round( (float) $billing['balance']['amount'] * 100, 4 ) ) / 100;
			/* translators: %s: an amount in US dollars, such as 4.98. */
			echo '<p class="description">' . esc_html( sprintf( __( 'Your Rizamo balance, which pays for X, has $%s.', 'rizamo' ), number_format_i18n( $left, 2 ) ) ) . ' <a href="' . esc_url( Rizamo_Api::app_link( '/settings?tab=plan' ) . '#balance' ) . '" target="_blank" rel="noopener noreferrer">' . esc_html__( 'Top it up in Rizamo', 'rizamo' ) . '</a>.</p>';
		}
		if ( $billing && isset( $billing['price']['nextAccount'] ) ) {
			$next     = (float) $billing['price']['nextAccount'];
			$interval = isset( $billing['interval'] ) && 'year' === $billing['interval'] ? __( 'a year', 'rizamo' ) : __( 'a month', 'rizamo' );
			if ( $next <= 0 ) {
				echo '<p class="description">' . esc_html__( 'Your next account is free.', 'rizamo' ) . '</p>';
			} else {
				/* translators: 1: a price in US dollars, such as 4.00, 2: "a month" or "a year". */
				echo '<p class="description">' . esc_html( sprintf( __( 'One more account adds $%1$s %2$s to your Rizamo plan. Rizamo bills it, not this site.', 'rizamo' ), number_format_i18n( $next, 2 ), $interval ) ) . '</p>';
			}
		} else {
			echo '<p class="description">' . esc_html__( 'Rizamo is free for 2 social accounts, then from $4 per account a month. Rizamo bills it, not this site.', 'rizamo' ) . '</p>';
		}
		echo '</div>';
	}

	/**
	 * Prints the channel new posts go to on each Discord account of the brand.
	 *
	 * @param array<int, array<string, mixed>>                     $accounts The brand's accounts.
	 * @param array<string, array{channel: string, tags: string[]}> $discord  The saved channels, by account.
	 * @param string                                               $option   Option name for the fields.
	 */
	private static function render_discord( $accounts, $discord, $option ) {
		$servers = array_filter(
			$accounts,
			static function ( $account ) {
				return 'discord' === $account['network'];
			}
		);
		if ( ! $servers ) {
			return;
		}
		echo '<h3>' . esc_html__( 'Discord channels', 'rizamo' ) . '</h3>';
		echo '<p class="description">' . esc_html__( 'Each Discord post goes to one channel of the server. New posts go to the one picked here, and each post can change it.', 'rizamo' ) . '</p>';
		echo '<input type="hidden" name="' . esc_attr( $option ) . '[discord_shown]" value="1" />';
		foreach ( $servers as $account ) {
			Rizamo_Discord::render_picker(
				array(
					'name'     => $option . '[discord][' . $account['id'] . ']',
					'id'       => 'rizamo-discord-' . $account['id'],
					/* translators: %s: a Discord server's name. */
					'label'    => sprintf( __( 'Discord %s', 'rizamo' ), $account['handle'] ),
					'account'  => $account['id'],
					'choice'   => isset( $discord[ $account['id'] ] ) ? $discord[ $account['id'] ] : null,
					'channels' => Rizamo_Discord::channels( $account['id'] ),
					'none'     => __( 'No channel', 'rizamo' ),
				)
			);
		}
	}

	/**
	 * Prints how posts share: which kinds, when, the captions and short links.
	 *
	 * @param array<string, mixed> $settings Settings.
	 * @param string               $option   Option name for the fields.
	 */
	private static function render_sharing( $settings, $option ) {
		echo '<div class="rizamo-card">';
		echo '<h2>' . esc_html__( 'Sharing', 'rizamo' ) . '</h2>';
		echo '<input type="hidden" name="' . esc_attr( $option ) . '[sharing_shown]" value="1" />';
		echo '<table class="form-table" role="presentation"><tbody>';

		echo '<tr><th scope="row">' . esc_html__( 'Share these when published', 'rizamo' ) . '</th><td><fieldset>';
		foreach ( Rizamo_Post_Data::shareable_types() as $type ) {
			$object = get_post_type_object( $type );
			if ( ! $object ) {
				continue;
			}
			echo '<label><input type="checkbox" name="' . esc_attr( $option ) . '[post_types][]" value="' . esc_attr( $type ) . '" ' . checked( in_array( $type, (array) $settings['post_types'], true ), true, false ) . ' /> ' . esc_html( $object->labels->name ) . '</label><br />';
		}
		echo '<p class="description">' . esc_html__( 'Each post can still be changed, or kept off social media, in its editor.', 'rizamo' ) . '</p>';
		echo '</fieldset></td></tr>';

		$when = array(
			'publish' => __( 'When the post is published', 'rizamo' ),
			'queue'   => __( 'At the next free time in your Rizamo queue', 'rizamo' ),
			'draft'   => __( 'Save as a draft in Rizamo, to check there first', 'rizamo' ),
		);
		echo '<tr><th scope="row"><label for="rizamo-when">' . esc_html__( 'When', 'rizamo' ) . '</label></th><td><select id="rizamo-when" name="' . esc_attr( $option ) . '[default_when]">';
		foreach ( $when as $value => $label ) {
			echo '<option value="' . esc_attr( $value ) . '" ' . selected( $settings['default_when'], $value, false ) . '>' . esc_html( $label ) . '</option>';
		}
		echo '</select>';
		if ( 'queue' === $settings['default_when'] && Rizamo_Settings::queue_is_empty() ) {
			echo '<p class="description"><span class="rizamo-dot is-bad" aria-hidden="true"></span> ' . esc_html__( 'This brand has no posting times in Rizamo yet, so each post is saved there as a draft and goes nowhere.', 'rizamo' ) . ' <a href="' . esc_url( Rizamo_Api::app_link( '/settings?tab=accounts&profile=' . rawurlencode( (string) $settings['profile_id'] ) ) ) . '" target="_blank" rel="noopener noreferrer">' . esc_html__( 'Add posting times in Rizamo', 'rizamo' ) . '</a></p>';
		}
		echo '</td></tr>';

		echo '<tr><th scope="row"><label for="rizamo-template">' . esc_html__( 'Caption', 'rizamo' ) . '</label></th><td>';
		echo '<textarea id="rizamo-template" class="large-text code" rows="5" name="' . esc_attr( $option ) . '[template]">' . esc_textarea( $settings['template'] ) . '</textarea>';
		echo '<p class="description">' . esc_html__( 'Fills in: {title}, {excerpt}, {link}, {hashtags} (from the tags) and {site}. Each network\'s caption is shortened to fit it.', 'rizamo' ) . '</p></td></tr>';

		if ( Rizamo_WooCommerce::active() ) {
			echo '<tr><th scope="row"><label for="rizamo-product-template">' . esc_html__( 'Product caption', 'rizamo' ) . '</label></th><td>';
			echo '<textarea id="rizamo-product-template" class="large-text code" rows="6" name="' . esc_attr( $option ) . '[product_template]">' . esc_textarea( $settings['product_template'] ) . '</textarea>';
			echo '<p class="description">' . esc_html__( 'Also fills in {price}.', 'rizamo' ) . '</p></td></tr>';
		}

		echo '<tr><th scope="row">' . esc_html__( 'Short links', 'rizamo' ) . '</th><td><label><input type="checkbox" name="' . esc_attr( $option ) . '[short_links]" value="1" ' . checked( ! empty( $settings['short_links'] ), true, false ) . ' /> ' . esc_html__( 'Count clicks with a Rizamo short link, one for each network', 'rizamo' ) . '</label>';
		echo '<p class="description">' . esc_html__( 'The link in each caption becomes a short link that counts clicks, without cookies. Clicks show on the post.', 'rizamo' ) . '</p></td></tr>';

		echo '</tbody></table></div>';
	}
}
