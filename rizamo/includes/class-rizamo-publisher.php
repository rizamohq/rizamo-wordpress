<?php
/**
 * Shares a post to its social accounts through Rizamo, in the background.
 *
 * A share is one send of a WordPress post to its accounts. Each account gets its own Rizamo post, so a problem on one
 * network never holds back the others, and each call carries an Idempotency-Key made of the site, the post, the share
 * and the account: a retry gets Rizamo's first answer instead of posting twice.
 *
 * @package Rizamo
 */

defined( 'ABSPATH' ) || exit;

/**
 * Starts shares when posts go live, runs them, and follows their status.
 */
class Rizamo_Publisher {

	const MAX_ATTEMPTS = 6;
	const MAX_UPLOAD   = 67108864; // 64 MB: one upload part, read into memory at once.
	const LOCK_SECONDS = 600;

	/**
	 * Seconds between status checks of a share's posts while they are going out. After the last, the editor's panel
	 * checks again when someone opens the post.
	 */
	const REFRESH_STEPS = array( 120, 600, 1800, 3600, 10800, 21600, 43200 );

	const MEDIA_TYPES = array( 'image/jpeg', 'image/png', 'image/webp', 'video/mp4', 'video/quicktime' );

	/**
	 * Hooks into WordPress.
	 */
	public static function init() {
		add_action( 'wp_after_insert_post', array( __CLASS__, 'on_after_insert' ), 20, 4 );
		add_action( 'rizamo_run_share', array( __CLASS__, 'run' ) );
		add_action( 'rizamo_refresh_share', array( __CLASS__, 'refresh_job' ) );
	}

	/**
	 * Starts a share when a post goes live for the first time, once its meta and terms are saved.
	 *
	 * @param int          $post_id     Post id.
	 * @param WP_Post      $post        The post as saved.
	 * @param bool         $update      Whether it existed before.
	 * @param WP_Post|null $post_before The post before the save.
	 */
	public static function on_after_insert( $post_id, $post, $update, $post_before ) {
		if ( ! $post instanceof WP_Post || 'publish' !== $post->post_status ) {
			return;
		}
		if ( $post_before instanceof WP_Post && 'publish' === $post_before->post_status ) {
			return;
		}
		if ( wp_is_post_revision( $post ) || wp_is_post_autosave( $post ) || '' !== $post->post_password ) {
			return;
		}
		if ( ! Rizamo_Settings::is_ready() || ! in_array( $post->post_type, Rizamo_Settings::post_types(), true ) ) {
			return;
		}
		if ( get_post_meta( $post_id, Rizamo_Post_Data::AUTO_META, true ) ) {
			return;
		}
		if ( ! Rizamo_Post_Data::has_own( $post_id ) ) {
			// Posts nobody opened in the editor share with the site's defaults, but only fresh ones: an import of
			// old content should not flood the accounts.
			$published = strtotime( $post->post_date_gmt . ' UTC' );
			if ( $published && $published < time() - 2 * DAY_IN_SECONDS ) {
				return;
			}
		}

		$settings = Rizamo_Post_Data::get( $post );
		/**
		 * Filters whether a post that just went live is shared.
		 *
		 * @param bool                 $share    Whether to share it.
		 * @param WP_Post              $post     The post.
		 * @param array<string, mixed> $settings Its social settings.
		 */
		$share = (bool) apply_filters( 'rizamo_share_on_publish', ! empty( $settings['enabled'] ) && ! empty( $settings['accounts'] ), $post, $settings );
		if ( ! $share ) {
			return;
		}
		update_post_meta( $post_id, Rizamo_Post_Data::AUTO_META, time() );
		self::start( $post, $settings, 'publish' );
	}

	/**
	 * Saves a new share of the post and sends it in the background.
	 *
	 * @param WP_Post              $post     The post.
	 * @param array<string, mixed> $settings Its social settings.
	 * @param string               $trigger  `publish` or `manual`.
	 * @return array<string, mixed>|WP_Error The share.
	 */
	public static function start( $post, $settings, $trigger ) {
		if ( ! Rizamo_Settings::is_ready() ) {
			return new WP_Error( 'rizamo_not_ready', __( 'Connect Rizamo and pick a brand in Settings, Rizamo first.', 'rizamo' ) );
		}
		if ( empty( $settings['accounts'] ) ) {
			return new WP_Error( 'rizamo_no_accounts', __( 'Choose at least one social account.', 'rizamo' ) );
		}
		$share = self::build( $post, $settings, $trigger );
		Rizamo_Post_Data::save_share( $post->ID, $share );
		Rizamo_Queue::add(
			'rizamo_run_share',
			array(
				'post'  => $post->ID,
				'share' => $share['id'],
			)
		);
		return $share;
	}

	/**
	 * Takes a copy of everything the share sends, so a retry sends the same thing even if the post changes.
	 *
	 * @param WP_Post              $post     The post.
	 * @param array<string, mixed> $settings Its social settings.
	 * @param string               $trigger  `publish` or `manual`.
	 * @return array<string, mixed>
	 */
	private static function build( $post, $settings, $trigger ) {
		$media    = Rizamo_Post_Data::media( $post, $settings );
		$captions = array();
		foreach ( Rizamo_Networks::all() as $network => $rules ) {
			if ( empty( $rules['live'] ) ) {
				continue;
			}
			$custom               = isset( $settings['captions'][ $network ] ) ? trim( (string) $settings['captions'][ $network ] ) : '';
			$captions[ $network ] = '' !== $custom ? $custom : Rizamo_Captions::default_caption( $post, $network, $media['type'] );
		}

		$at = 'schedule' === $settings['when'] ? self::utc( $settings['at'] ) : '';

		$targets = array();
		foreach ( $settings['accounts'] as $account_id ) {
			$account                = Rizamo_Settings::account( $account_id );
			$targets[ $account_id ] = array(
				'network' => $account ? $account['network'] : '',
				'handle'  => $account ? $account['handle'] : '',
				'state'   => 'waiting',
				'post'    => '',
				'status'  => '',
				'post_status' => '',
				'scheduled_at' => '',
				'queued'  => false,
				'url'     => '',
				'error'   => '',
				'note'    => '',
				'checked' => 0,
			);
		}

		return array(
			'id'         => 's' . gmdate( 'ymdHis' ) . wp_rand( 100, 999 ),
			'created'    => time(),
			'trigger'    => $trigger,
			'state'      => 'waiting',
			'attempts'   => 0,
			'refreshes'  => 0,
			'profile'    => (string) Rizamo_Settings::get( 'profile_id' ),
			'when'       => 'schedule' === $settings['when'] && '' === $at ? 'draft' : $settings['when'],
			'at'         => $at,
			'link'       => (string) get_permalink( $post ),
			'old_links'  => array_values( array_unique( array_filter( array( add_query_arg( 'p', $post->ID, home_url( '/' ) ), (string) wp_get_shortlink( $post->ID ) ) ) ) ),
			'title'      => Rizamo_Captions::plain( get_the_title( $post ) ),
			'captions'   => $captions,
			'short_link' => ! empty( $settings['shortLink'] ),
			'links'      => array(),
			'media'      => array(
				'attachment' => $media['id'],
				'type'       => $media['type'],
				'id'         => '',
				'error'      => '',
			),
			'tiktok'     => $settings['tiktok'],
			'youtube'    => $settings['youtube'],
			'google'     => self::google_choices( $post, $settings['google'], $at ),
			'discord'    => array_intersect_key( isset( $settings['discord'] ) ? (array) $settings['discord'] : array(), $targets ),
			'targets'    => $targets,
		);
	}

	/**
	 * A time in the site's time zone, as Rizamo takes it: in UTC.
	 *
	 * @param string $local Such as 2026-12-31T18:00.
	 * @return string Empty when there is none.
	 */
	private static function utc( $local ) {
		if ( '' === (string) $local ) {
			return '';
		}
		try {
			$time = new DateTimeImmutable( (string) $local, wp_timezone() );
			return $time->setTimezone( new DateTimeZone( 'UTC' ) )->format( 'Y-m-d\TH:i:s\Z' );
		} catch ( Exception $e ) {
			return '';
		}
	}

	/**
	 * What the post is on Google Business, with what the person left blank filled in: an event's or an offer's title is
	 * the post's, it starts when the post goes out, and a product's offer takes the dates of its sale. With no end it is
	 * left empty, and the post waits as a draft in Rizamo: nobody but the person knows it.
	 *
	 * @param WP_Post               $post   The post.
	 * @param array<string, string> $google The post's Google choices.
	 * @param string                $at     When the post goes out, in UTC, or empty.
	 * @return array<string, string>
	 */
	private static function google_choices( $post, $google, $at ) {
		if ( 'update' === $google['kind'] ) {
			return array(
				'kind'   => 'update',
				'button' => $google['button'],
			);
		}
		$sale = array(
			'start' => '',
			'end'   => '',
		);
		if ( 'offer' === $google['kind'] && 'product' === $post->post_type ) {
			$sale = Rizamo_WooCommerce::sale_dates( $post->ID );
		}
		$title = '' !== $google['title'] ? $google['title'] : Rizamo_Captions::plain( get_the_title( $post ) );
		if ( '' === $title ) {
			$title = Rizamo_Captions::plain( get_bloginfo( 'name' ) );
		}
		$start = self::utc( '' !== $google['start'] ? $google['start'] : $sale['start'] );
		return array_merge(
			$google,
			array(
				'title' => Rizamo_Post_Data::cut( $title, Rizamo_Post_Data::GOOGLE_LIMITS['title'] ),
				'start' => '' !== $start ? $start : ( '' !== $at ? $at : gmdate( 'Y-m-d\TH:i:s\Z' ) ),
				'end'   => self::utc( '' !== $google['end'] ? $google['end'] : $sale['end'] ),
			)
		);
	}

	/**
	 * The options of a Google Business post, as Rizamo takes them.
	 *
	 * @param array<string, string> $google The share's Google choices. A share saved before 1.3.0 has only a button.
	 * @param string                $link   The post's link, or its short link.
	 * @return array<string, mixed>
	 */
	private static function google_options( $google, $link ) {
		$kind    = isset( $google['kind'] ) ? $google['kind'] : 'update';
		$options = array();
		if ( 'update' !== $kind ) {
			$options['title']    = $google['title'];
			$options['startsAt'] = $google['start'];
			if ( '' !== $google['end'] ) {
				$options['endsAt'] = $google['end'];
			}
		}
		if ( 'offer' === $kind ) {
			// Google shows its own button on an offer, and wants a code, a link or terms: the post's link unless another is given.
			$redeem = '' !== $google['redeem'] ? $google['redeem'] : $link;
			if ( '' !== $google['coupon'] ) {
				$options['couponCode'] = $google['coupon'];
			}
			if ( '' !== $redeem ) {
				$options['redeemUrl'] = $redeem;
			}
			if ( '' !== $google['terms'] ) {
				$options['terms'] = $google['terms'];
			}
			return $options;
		}
		$button = $google['button'];
		if ( 'none' !== $button && ( 'call' === $button || '' !== $link ) ) {
			$options['callToAction'] = array( 'type' => $button );
			if ( 'call' !== $button ) {
				$options['callToAction']['url'] = $link;
			}
		}
		return $options;
	}

	/**
	 * Background job: sends one share.
	 *
	 * @param array<string, mixed> $args `post` and `share`.
	 */
	public static function run( $args ) {
		$post_id  = isset( $args['post'] ) ? (int) $args['post'] : 0;
		$share_id = isset( $args['share'] ) ? (string) $args['share'] : '';
		$share    = Rizamo_Post_Data::share( $post_id, $share_id );
		if ( ! $share || 'done' === $share['state'] ) {
			return;
		}
		if ( ! self::lock( $post_id, $share_id ) ) {
			Rizamo_Queue::add( 'rizamo_run_share', $args, 60 );
			return;
		}
		try {
			self::process( $post_id, $share );
		} finally {
			self::unlock( $post_id, $share_id );
		}
	}

	/**
	 * Sends what is left of a share: its file, its short links, then each account's post.
	 *
	 * @param int                  $post_id Post id.
	 * @param array<string, mixed> $share   The share.
	 */
	private static function process( $post_id, $share ) {
		$api = new Rizamo_Api();
		++$share['attempts'];
		$share['state'] = 'running';
		$retry          = false;
		$wait           = 0;

		$remember = static function ( $error ) use ( &$retry, &$wait ) {
			$retry = true;
			$data  = $error->get_error_data();
			if ( is_array( $data ) && ! empty( $data['retry_after'] ) ) {
				$wait = max( $wait, (int) $data['retry_after'] );
			}
		};

		// Accounts: their network, when the share was saved without it.
		$unknown = array_filter(
			$share['targets'],
			static function ( $target ) {
				return '' === $target['network'] && 'waiting' === $target['state'];
			}
		);
		if ( $unknown ) {
			$accounts = Rizamo_Settings::accounts( true );
			if ( is_wp_error( $accounts ) ) {
				if ( Rizamo_Api::is_retryable( $accounts ) ) {
					$remember( $accounts );
				} else {
					foreach ( array_keys( $unknown ) as $account_id ) {
						$share['targets'][ $account_id ]['state'] = 'failed';
						$share['targets'][ $account_id ]['error'] = $accounts->get_error_message();
					}
				}
			} else {
				foreach ( array_keys( $unknown ) as $account_id ) {
					$found = null;
					foreach ( $accounts as $account ) {
						if ( $account['id'] === $account_id ) {
							$found = $account;
						}
					}
					if ( $found ) {
						$share['targets'][ $account_id ]['network'] = $found['network'];
						$share['targets'][ $account_id ]['handle']  = $found['handle'];
					} else {
						$share['targets'][ $account_id ]['state'] = 'failed';
						$share['targets'][ $account_id ]['error'] = __( 'This account is no longer in the brand.', 'rizamo' );
					}
				}
			}
		}

		$waiting = array_filter(
			$share['targets'],
			static function ( $target ) {
				return '' !== $target['network'] && in_array( $target['state'], array( 'waiting', 'created' ), true );
			}
		);

		// The file, once, when a network of the share takes it.
		$media_type  = $share['media']['type'];
		$needs_media = false;
		foreach ( $waiting as $target ) {
			if ( Rizamo_Networks::takes_media( $target['network'], $media_type ) ) {
				$needs_media = true;
			}
		}
		if ( $needs_media && '' === $share['media']['id'] && '' === $share['media']['error'] && $share['media']['attachment'] > 0 ) {
			$media = self::add_media( $api, $post_id, $share );
			if ( is_wp_error( $media ) ) {
				if ( Rizamo_Api::is_retryable( $media ) && $share['attempts'] < self::MAX_ATTEMPTS ) {
					$remember( $media );
				} else {
					$share['media']['error'] = $media->get_error_message();
				}
			} else {
				$share['media']['id'] = $media;
			}
			Rizamo_Post_Data::save_share( $post_id, $share );
		}
		$media_pending = $needs_media && '' === $share['media']['id'] && '' === $share['media']['error'] && $share['media']['attachment'] > 0;

		// A short link for each network, so Rizamo counts clicks per network.
		if ( $share['short_link'] && '' !== $share['link'] ) {
			foreach ( $waiting as $target ) {
				$network = $target['network'];
				if ( isset( $share['links'][ $network ] ) || ! self::caption_uses_link( $share, $network ) ) {
					continue;
				}
				$link = $api->create_link(
					array(
						'url'       => $share['link'],
						'profileId' => $share['profile'],
						'utm'       => array(
							'source' => $network,
							'medium' => 'social',
						),
					),
					self::key( $post_id, $share, 'link-' . $network )
				);
				if ( is_wp_error( $link ) ) {
					if ( Rizamo_Api::is_retryable( $link ) && $share['attempts'] < 3 ) {
						$remember( $link );
						continue;
					}
					// No short link (such as a team with no connected account yet): the post's own link goes.
					$share['links'][ $network ] = array(
						'id'    => '',
						'url'   => '',
						'error' => $link->get_error_message(),
					);
				} else {
					$share['links'][ $network ] = array(
						'id'     => isset( $link['id'] ) ? (string) $link['id'] : '',
						'url'    => isset( $link['shortUrl'] ) ? (string) $link['shortUrl'] : '',
						'clicks' => isset( $link['clicks'] ) ? (int) $link['clicks'] : 0,
					);
				}
				Rizamo_Post_Data::save_share( $post_id, $share );
			}
		}

		foreach ( $waiting as $account_id => $target ) {
			$network = $target['network'];

			if ( 'waiting' === $target['state'] ) {
				if ( $media_pending && Rizamo_Networks::takes_media( $network, $media_type ) ) {
					continue;
				}
				if ( ! $share['short_link'] || isset( $share['links'][ $network ] ) || ! self::caption_uses_link( $share, $network ) || '' === $share['link'] ) {
					$ready = true;
				} else {
					$ready = false;
				}
				if ( ! $ready ) {
					continue;
				}

				$file_type = '' === $share['media']['id'] ? '' : $media_type;
				$problem   = Rizamo_Networks::media_problem( $network, $file_type );
				if ( '' !== $problem ) {
					$target['state'] = 'skipped';
					$target['error'] = '' !== $share['media']['error'] && '' !== $media_type ? $share['media']['error'] : $problem;
					$share['targets'][ $account_id ] = $target;
					Rizamo_Post_Data::save_share( $post_id, $share );
					continue;
				}

				if ( 'discord' === $network ) {
					// The channel picked, checked against the server's channels: never one Rizamo or the plugin guesses.
					$choice   = isset( $share['discord'][ $account_id ] ) ? $share['discord'][ $account_id ] : null;
					$title    = Rizamo_Discord::title( $share['title'], isset( $share['captions']['discord'] ) ? (string) $share['captions']['discord'] : '', Rizamo_Captions::plain( get_bloginfo( 'name' ) ) );
					$resolved = Rizamo_Discord::target( $account_id, $choice, $title, $file_type );
					if ( is_wp_error( $resolved ) ) {
						if ( Rizamo_Api::is_retryable( $resolved ) && $share['attempts'] < self::MAX_ATTEMPTS ) {
							$remember( $resolved );
						} else {
							$target['state'] = 'failed';
							$target['error'] = $resolved->get_error_message();
							$share['targets'][ $account_id ] = $target;
							Rizamo_Post_Data::save_share( $post_id, $share );
						}
						continue;
					}
					if ( isset( $resolved['skip'] ) ) {
						$target['state'] = 'skipped';
						$target['error'] = $resolved['skip'];
						$share['targets'][ $account_id ] = $target;
						Rizamo_Post_Data::save_share( $post_id, $share );
						continue;
					}
					$target['discord'] = $resolved['options'];
				}

				list( $body, $note, $as_draft ) = self::body( $share, $account_id, $target );
				$created                        = $api->create_post( $body, self::key( $post_id, $share, $account_id ) );

				if ( is_wp_error( $created ) && 'queue' === $share['when'] && in_array( Rizamo_Api::error_code( $created ), array( 'queue_empty', 'queue_full' ), true ) ) {
					// No posting time free: keep it as a draft in Rizamo rather than lose it.
					unset( $body['queue'] );
					$note     = 'queue_empty' === Rizamo_Api::error_code( $created )
						? __( 'This brand has no posting times in Rizamo, so it was saved as a draft there.', 'rizamo' )
						: __( 'No posting time was free in the next 90 days, so it was saved as a draft in Rizamo.', 'rizamo' );
					$as_draft = true;
					$created  = $api->create_post( $body, self::key( $post_id, $share, $account_id . '-draft' ) );
				}

				if ( is_wp_error( $created ) ) {
					if ( Rizamo_Api::is_retryable( $created ) && $share['attempts'] < self::MAX_ATTEMPTS ) {
						$remember( $created );
					} else {
						$target['state'] = 'failed';
						$target['error'] = $created->get_error_message();
					}
					$share['targets'][ $account_id ] = $target;
					Rizamo_Post_Data::save_share( $post_id, $share );
					continue;
				}

				$target          = self::apply_post( $target, $created );
				$target['state'] = 'created';
				$target['note']  = $note;
				$target['draft'] = $as_draft;
				if ( '' !== $share['media']['error'] && '' !== $media_type && Rizamo_Networks::takes_media( $network, $media_type ) ) {
					/* translators: %s: why the file could not be added. */
					$target['note'] = trim( $note . ' ' . sprintf( __( 'Sent without the image or video: %s', 'rizamo' ), $share['media']['error'] ) );
				}
			}

			if ( 'created' === $target['state'] ) {
				if ( 'publish' === $share['when'] && empty( $target['draft'] ) ) {
					$published = $api->publish_post( $target['post'], self::key( $post_id, $share, $account_id . '-publish' ) );
					if ( is_wp_error( $published ) ) {
						if ( Rizamo_Api::is_retryable( $published ) && $share['attempts'] < self::MAX_ATTEMPTS ) {
							$remember( $published );
						} else {
							$target['state'] = 'failed';
							$target['error'] = $published->get_error_message();
						}
						$share['targets'][ $account_id ] = $target;
						Rizamo_Post_Data::save_share( $post_id, $share );
						continue;
					}
					$target = self::apply_post( $target, $published );
				}
				$target['state'] = 'sent';
			}

			$share['targets'][ $account_id ] = $target;
			Rizamo_Post_Data::save_share( $post_id, $share );
		}

		$left = array_filter(
			$share['targets'],
			static function ( $target ) {
				return in_array( $target['state'], array( 'waiting', 'created' ), true );
			}
		);
		if ( $left && ( $retry || $media_pending ) && $share['attempts'] < self::MAX_ATTEMPTS ) {
			$share['state'] = 'retrying';
			$delay          = max( $wait, (int) ( 60 * pow( 2, $share['attempts'] - 1 ) ) );
			Rizamo_Queue::add(
				'rizamo_run_share',
				array(
					'post'    => $post_id,
					'share'   => $share['id'],
					'attempt' => $share['attempts'],
				),
				min( $delay, HOUR_IN_SECONDS )
			);
		} else {
			foreach ( array_keys( $left ) as $account_id ) {
				$share['targets'][ $account_id ]['state'] = 'failed';
				if ( '' === $share['targets'][ $account_id ]['error'] ) {
					$share['targets'][ $account_id ]['error'] = __( 'Rizamo could not be reached. Try sharing again.', 'rizamo' );
				}
			}
			$share['state'] = 'done';
		}
		Rizamo_Post_Data::save_share( $post_id, $share );

		if ( 'done' === $share['state'] ) {
			self::schedule_refresh( $post_id, $share );
		}
	}

	/**
	 * Whether the network's caption carries the post's link, which its short link then replaces.
	 *
	 * @param array<string, mixed> $share   The share.
	 * @param string               $network Network key.
	 * @return bool
	 */
	private static function caption_uses_link( $share, $network ) {
		if ( 'google' === $network || ( 'facebook' === $network && '' === $share['media']['type'] ) ) {
			// Google Business's button, and a Facebook link card, carry the link even when the text does not.
			return true;
		}
		$caption = isset( $share['captions'][ $network ] ) ? (string) $share['captions'][ $network ] : '';
		foreach ( self::link_forms( $share ) as $form ) {
			if ( false !== strpos( $caption, $form ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * The addresses of the post a caption may carry: its permalink, and the `?p=` form a draft's caption was written with.
	 *
	 * @param array<string, mixed> $share The share.
	 * @return string[]
	 */
	private static function link_forms( $share ) {
		$forms = array_merge( array( (string) $share['link'] ), isset( $share['old_links'] ) ? (array) $share['old_links'] : array() );
		$forms = array_values( array_unique( array_filter( $forms ) ) );
		// Longest first, so a link is never replaced inside a longer one.
		usort(
			$forms,
			static function ( $a, $b ) {
				return strlen( $b ) - strlen( $a );
			}
		);
		return $forms;
	}

	/**
	 * The link a network's post carries: its short link, or the post's own.
	 *
	 * @param array<string, mixed> $share   The share.
	 * @param string               $network Network key.
	 * @return string
	 */
	private static function link_for( $share, $network ) {
		if ( ! empty( $share['links'][ $network ]['url'] ) ) {
			return (string) $share['links'][ $network ]['url'];
		}
		return (string) $share['link'];
	}

	/**
	 * The body of one account's Rizamo post.
	 *
	 * @param array<string, mixed> $share      The share.
	 * @param string               $account_id Account id.
	 * @param array<string, mixed> $target     The account's part of the share.
	 * @return array{0: array<string, mixed>, 1: string, 2: bool} The body, a note for people, and whether it stays a draft.
	 */
	private static function body( $share, $account_id, $target ) {
		$network = $target['network'];
		$link    = self::link_for( $share, $network );
		$text    = isset( $share['captions'][ $network ] ) ? (string) $share['captions'][ $network ] : '';
		if ( '' !== $share['link'] && $link !== $share['link'] ) {
			$short = self::replace_links( $text, self::link_forms( $share ), $link );
			// A short link can be longer than the address of a site with a short name: the post's own link stays when
			// only that keeps the caption within the network's limit.
			$limit = Rizamo_Networks::limit( $network, '' === $share['media']['id'] ? '' : $share['media']['type'] );
			if ( Rizamo_Networks::length( $network, $short ) <= $limit || Rizamo_Networks::length( $network, $text ) > $limit ) {
				$text = $short;
			}
		}

		$media_ok = '' !== $share['media']['id'] && Rizamo_Networks::takes_media( $network, $share['media']['type'] );
		$options  = array();
		$note     = '';
		$format   = '';
		$as_draft = 'draft' === $share['when'];

		switch ( $network ) {
			case 'facebook':
				if ( ! $media_ok && '' !== $link ) {
					$options['facebook'] = array( 'link' => $link );
				}
				break;

			case 'tiktok':
				$options['tiktok'] = self::tiktok_options( $share );
				if ( ! empty( $options['tiktok']['draft'] ) && 'publish' === $share['tiktok']['mode'] ) {
					$note = __( 'Sent to the TikTok app as a draft, because TikTok\'s questions were not all answered.', 'rizamo' );
				}
				break;

			case 'youtube':
				$youtube = array(
					'title'   => self::youtube_title( $share['title'], $text ),
					'privacy' => $share['youtube']['privacy'],
				);
				if ( 'yes' === $share['youtube']['kids'] || 'no' === $share['youtube']['kids'] ) {
					$youtube['madeForKids'] = 'yes' === $share['youtube']['kids'];
				} elseif ( ! $as_draft ) {
					$as_draft = true;
					$note     = __( 'Saved as a draft in Rizamo: YouTube needs to know whether the video is made for kids. Answer it there, then schedule it.', 'rizamo' );
				}
				$options['youtube'] = $youtube;
				break;

			case 'discord':
				if ( ! empty( $target['discord'] ) ) {
					$options['discord'] = $target['discord'];
				}
				break;

			case 'google':
				$google = self::google_options( $share['google'], $link );
				if ( $google ) {
					$options['google'] = $google;
				}
				if ( isset( $share['google']['kind'] ) && 'update' !== $share['google']['kind'] ) {
					$format = $share['google']['kind'];
					if ( '' === $share['google']['end'] && ! $as_draft ) {
						$as_draft = true;
						$note     = __( 'Saved as a draft in Rizamo: Google needs to know when the event or offer ends. Add it there, then schedule it.', 'rizamo' );
					}
				}
				break;
		}

		$item = array( 'accountId' => $account_id );
		if ( '' !== $format ) {
			$item['format'] = $format;
		}
		if ( $options ) {
			$item['options'] = $options;
		}
		$body = array(
			'profileId' => $share['profile'],
			'text'      => $text,
			'targets'   => array( $item ),
		);
		if ( $media_ok ) {
			$body['mediaIds'] = array( $share['media']['id'] );
		}
		if ( ! $as_draft ) {
			if ( 'queue' === $share['when'] ) {
				$body['queue'] = true;
			} elseif ( 'schedule' === $share['when'] && '' !== $share['at'] ) {
				$body['status']      = 'scheduled';
				$body['scheduledAt'] = $share['at'];
			}
		}

		/**
		 * Filters the body of one account's Rizamo post before it is sent.
		 *
		 * @param array<string, mixed> $body       The body of POST /v1/posts.
		 * @param array<string, mixed> $share      The share.
		 * @param string               $account_id The account.
		 */
		$body = (array) apply_filters( 'rizamo_post_body', $body, $share, $account_id );
		return array( $body, $note, $as_draft );
	}

	/**
	 * Puts the short link where the caption has one of the post's addresses, leaving longer addresses alone.
	 *
	 * @param string   $text  Caption.
	 * @param string[] $forms The post's addresses, longest first.
	 * @param string   $link  The short link.
	 * @return string
	 */
	private static function replace_links( $text, $forms, $link ) {
		$quoted = array_map(
			static function ( $form ) {
				return preg_quote( $form, '#' );
			},
			$forms
		);
		$result = preg_replace( '#(' . implode( '|', $quoted ) . ')(?![A-Za-z0-9_/?=&%~-]|\.[A-Za-z0-9])#', $link, $text );
		return is_string( $result ) ? $result : $text;
	}

	/**
	 * TikTok's options: a draft in the creator's TikTok inbox, unless the person answered every question TikTok asks.
	 *
	 * @param array<string, mixed> $share The share.
	 * @return array<string, mixed>
	 */
	private static function tiktok_options( $share ) {
		$tiktok = $share['tiktok'];
		$photo  = 'image' === $share['media']['type'];
		if ( 'publish' !== $tiktok['mode'] || empty( $tiktok['consent'] ) || ( $photo && '' === $tiktok['privacy'] ) ) {
			return array( 'draft' => true );
		}
		$options = array(
			'disableComments'  => empty( $tiktok['comments'] ),
			'isYourBrand'      => ! empty( $tiktok['brand'] ),
			'isBrandedContent' => ! empty( $tiktok['branded'] ),
			'consent'          => true,
		);
		if ( $photo ) {
			$options['privacyLevel'] = $tiktok['privacy'];
			$options['title']        = self::cut( $share['title'], 90 );
		} else {
			$options['disableDuet']   = empty( $tiktok['duet'] );
			$options['disableStitch'] = empty( $tiktok['stitch'] );
			$options['isAiGenerated'] = ! empty( $tiktok['ai'] );
		}
		return $options;
	}

	/**
	 * A YouTube title: the post's title, without < or >, up to 100 characters.
	 *
	 * @param string $title Post title.
	 * @param string $text  Caption, used when the title is empty.
	 * @return string
	 */
	private static function youtube_title( $title, $text ) {
		$title = trim( str_replace( array( '<', '>' ), '', (string) $title ) );
		if ( '' === $title ) {
			$lines = explode( "\n", str_replace( array( '<', '>' ), '', (string) $text ) );
			$title = trim( (string) $lines[0] );
		}
		if ( '' === $title ) {
			$title = Rizamo_Captions::plain( get_bloginfo( 'name' ) );
		}
		return self::cut( $title, 100 );
	}

	/**
	 * A text cut to a number of characters.
	 *
	 * @param string $text  Text.
	 * @param int    $chars Most characters.
	 * @return string
	 */
	private static function cut( $text, $chars ) {
		$parts = preg_split( '//u', (string) $text, -1, PREG_SPLIT_NO_EMPTY );
		if ( ! is_array( $parts ) || count( $parts ) <= $chars ) {
			return (string) $text;
		}
		return trim( implode( '', array_slice( $parts, 0, $chars ) ) );
	}

	/**
	 * Keeps what Rizamo answered about one account's post: its status, time and link.
	 *
	 * @param array<string, mixed> $target The account's part of the share.
	 * @param array<string, mixed> $post   Rizamo's post.
	 * @return array<string, mixed>
	 */
	private static function apply_post( $target, $post ) {
		$target['post']         = isset( $post['id'] ) ? (string) $post['id'] : $target['post'];
		$target['post_status']  = isset( $post['status'] ) ? (string) $post['status'] : '';
		$target['scheduled_at'] = isset( $post['scheduledAt'] ) ? (string) $post['scheduledAt'] : '';
		$target['queued']       = ! empty( $post['queued'] );
		if ( isset( $post['deletedAt'] ) && $post['deletedAt'] ) {
			$target['post_status'] = 'deleted';
		}
		if ( isset( $post['targets'][0] ) && is_array( $post['targets'][0] ) ) {
			$first            = $post['targets'][0];
			$target['status'] = isset( $first['status'] ) ? (string) $first['status'] : '';
			$target['url']    = isset( $first['url'] ) ? (string) $first['url'] : '';
			$target['error']  = isset( $first['error'] ) ? (string) $first['error'] : '';
			// Why it is held back: an X post the team's balance does not cover, or an account at its daily limit.
			$target['held'] = isset( $first['waiting'] ) ? (string) $first['waiting'] : '';
			if ( isset( $first['options']['tiktok']['draft'] ) && $first['options']['tiktok']['draft'] ) {
				$target['tiktok_draft'] = true;
			}
		}
		$target['checked'] = time();
		return $target;
	}

	/**
	 * Adds the share's file to Rizamo: imported from its address when the site is public, else uploaded.
	 *
	 * @param Rizamo_Api           $api     API client.
	 * @param int                  $post_id Post id.
	 * @param array<string, mixed> $share   The share.
	 * @return string|WP_Error Rizamo's media id.
	 */
	private static function add_media( $api, $post_id, $share ) {
		$attachment = (int) $share['media']['attachment'];
		$alt        = Rizamo_Captions::plain( (string) get_post_meta( $attachment, '_wp_attachment_image_alt', true ) );
		$file       = self::media_file( $attachment );
		if ( is_wp_error( $file ) ) {
			return $file;
		}

		if ( self::is_public_url( $file['url'] ) ) {
			$imported = $api->create_media(
				array(
					'url'       => $file['url'],
					'alt'       => self::cut( $alt, 1000 ),
					'profileId' => $share['profile'],
				),
				self::key( $post_id, $share, 'media-url' )
			);
			if ( ! is_wp_error( $imported ) && isset( $imported['media']['id'] ) && 'ready' === $imported['media']['status'] ) {
				return (string) $imported['media']['id'];
			}
			if ( is_wp_error( $imported ) && Rizamo_Api::is_retryable( $imported ) ) {
				return $imported;
			}
			// Rizamo could not fetch it (a private site, a slow host): send the file itself.
		}
		return self::upload_media( $api, $post_id, $share, $file, $alt );
	}

	/**
	 * The file Rizamo gets: the attachment, or its largest size in a type Rizamo takes.
	 *
	 * @param int $attachment Attachment id.
	 * @return array{path: string, url: string, mime: string}|WP_Error
	 */
	private static function media_file( $attachment ) {
		$path = (string) get_attached_file( $attachment );
		$url  = (string) wp_get_attachment_url( $attachment );
		$mime = (string) get_post_mime_type( $attachment );
		if ( in_array( $mime, self::MEDIA_TYPES, true ) && '' !== $path ) {
			return array(
				'path' => $path,
				'url'  => $url,
				'mime' => $mime,
			);
		}
		// Another image type, such as GIF or AVIF: a size WordPress made in a type Rizamo takes.
		$meta = wp_get_attachment_metadata( $attachment );
		if ( is_array( $meta ) && ! empty( $meta['sizes'] ) && '' !== $path ) {
			$best = null;
			foreach ( $meta['sizes'] as $size ) {
				if ( isset( $size['mime-type'], $size['file'], $size['width'] ) && in_array( $size['mime-type'], self::MEDIA_TYPES, true ) ) {
					if ( null === $best || $size['width'] > $best['width'] ) {
						$best = $size;
					}
				}
			}
			if ( $best ) {
				return array(
					'path' => trailingslashit( dirname( $path ) ) . $best['file'],
					'url'  => trailingslashit( dirname( $url ) ) . $best['file'],
					'mime' => $best['mime-type'],
				);
			}
		}
		return new WP_Error( 'rizamo_media_type', __( 'This file type cannot be posted. Use a JPEG, PNG or WebP image, or an MP4 or MOV video.', 'rizamo' ) );
	}

	/**
	 * Sends the file's bytes to Rizamo.
	 *
	 * @param Rizamo_Api                                $api     API client.
	 * @param int                                       $post_id Post id.
	 * @param array<string, mixed>                      $share   The share.
	 * @param array{path: string, url: string, mime: string} $file    The file.
	 * @param string                                    $alt     Alternative text.
	 * @return string|WP_Error Rizamo's media id.
	 */
	private static function upload_media( $api, $post_id, $share, $file, $alt ) {
		if ( ! file_exists( $file['path'] ) ) {
			return new WP_Error( 'rizamo_media_missing', __( 'The image or video file is missing from this site.', 'rizamo' ) );
		}
		$size = (int) filesize( $file['path'] );
		if ( $size <= 0 || $size > self::MAX_UPLOAD ) {
			return new WP_Error( 'rizamo_media_size', __( 'This file is too large to send from this site (more than 64 MB). Choose a smaller one.', 'rizamo' ) );
		}

		$created = $api->create_media(
			array(
				'contentType' => $file['mime'],
				'size'        => $size,
				'alt'         => self::cut( $alt, 1000 ),
				'profileId'   => $share['profile'],
			),
			self::key( $post_id, $share, 'media-file' )
		);
		if ( is_wp_error( $created ) ) {
			return $created;
		}
		$media_id = isset( $created['media']['id'] ) ? (string) $created['media']['id'] : '';
		if ( '' === $media_id ) {
			return new WP_Error( 'rizamo_media', __( 'Rizamo did not take the file.', 'rizamo' ), array( 'retry' => true ) );
		}
		if ( isset( $created['media']['status'] ) && 'ready' === $created['media']['status'] ) {
			return $media_id;
		}
		if ( empty( $created['upload']['parts'] ) || ! is_array( $created['upload']['parts'] ) ) {
			return new WP_Error( 'rizamo_media', __( 'Rizamo did not say where to send the file.', 'rizamo' ), array( 'retry' => true ) );
		}

		$bytes = self::read_file( $file['path'] );
		if ( '' === $bytes ) {
			return new WP_Error( 'rizamo_media_read', __( 'The file could not be read on this site.', 'rizamo' ) );
		}
		$start = 0;
		$last  = null;
		foreach ( $created['upload']['parts'] as $part ) {
			$length = isset( $part['size'] ) ? (int) $part['size'] : $size - $start;
			$sent   = $api->upload_part( $part, substr( $bytes, $start, $length ) );
			if ( is_wp_error( $sent ) && 'conflict' === Rizamo_Api::error_code( $sent ) ) {
				// A retry of an upload that already went up: Rizamo has the part.
				$sent = array();
			}
			if ( is_wp_error( $sent ) ) {
				return $sent;
			}
			$last   = $sent;
			$start += $length;
		}
		if ( ! empty( $created['upload']['complete'] ) && is_array( $created['upload']['complete'] ) ) {
			$done = $api->complete_upload( $created['upload']['complete'] );
			if ( is_wp_error( $done ) ) {
				return $done;
			}
			$last = $done;
		}
		if ( is_array( $last ) && isset( $last['status'] ) && 'failed' === $last['status'] ) {
			return new WP_Error( 'rizamo_media_failed', __( 'Rizamo could not read this file. Try another one.', 'rizamo' ) );
		}
		return $media_id;
	}

	/**
	 * A local file's bytes.
	 *
	 * @param string $path Absolute path.
	 * @return string
	 */
	private static function read_file( $path ) {
		require_once ABSPATH . 'wp-admin/includes/class-wp-filesystem-base.php';
		require_once ABSPATH . 'wp-admin/includes/class-wp-filesystem-direct.php';
		$filesystem = new WP_Filesystem_Direct( null );
		$bytes      = $filesystem->get_contents( $path );
		return is_string( $bytes ) ? $bytes : '';
	}

	/**
	 * Whether Rizamo can download from an address: not a local name or a private network.
	 *
	 * @param string $url Address.
	 * @return bool
	 */
	public static function is_public_url( $url ) {
		$scheme = wp_parse_url( $url, PHP_URL_SCHEME );
		$host   = wp_parse_url( $url, PHP_URL_HOST );
		if ( ! in_array( $scheme, array( 'http', 'https' ), true ) || ! is_string( $host ) || '' === $host ) {
			return false;
		}
		$host = strtolower( trim( $host, '[]' ) );
		if ( 'localhost' === $host || preg_match( '/\.(local|localhost|test|internal|lan|home|example|invalid)$/', $host ) || false === strpos( $host, '.' ) && ! filter_var( $host, FILTER_VALIDATE_IP ) ) {
			return false;
		}
		$ip = filter_var( $host, FILTER_VALIDATE_IP ) ? $host : gethostbyname( $host );
		if ( ! filter_var( $ip, FILTER_VALIDATE_IP ) ) {
			// This server could not resolve the name: let Rizamo try, and send the file if it cannot fetch it.
			return true;
		}
		return (bool) filter_var( $ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE );
	}

	/**
	 * The Idempotency-Key of one call of a share: the site, the post, the share and what the call is for.
	 *
	 * @param int                  $post_id Post id.
	 * @param array<string, mixed> $share   The share.
	 * @param string               $what    Account id, or what else the call makes.
	 * @return string
	 */
	public static function key( $post_id, $share, $what ) {
		return 'wp-' . Rizamo_Settings::site_token() . '-' . $post_id . '-' . $share['id'] . '-' . preg_replace( '/[^A-Za-z0-9_-]/', '', $what );
	}

	/**
	 * Takes the share's lock, so two runs never send it at once.
	 *
	 * @param int    $post_id  Post id.
	 * @param string $share_id Share id.
	 * @return bool Whether the lock was taken.
	 */
	private static function lock( $post_id, $share_id ) {
		$name = 'rizamo_lock_' . md5( $post_id . '-' . $share_id );
		if ( add_option( $name, time(), '', false ) ) {
			return true;
		}
		$since = (int) get_option( $name, 0 );
		if ( $since < time() - self::LOCK_SECONDS ) {
			delete_option( $name );
			return add_option( $name, time(), '', false );
		}
		return false;
	}

	/**
	 * Gives the share's lock back.
	 *
	 * @param int    $post_id  Post id.
	 * @param string $share_id Share id.
	 */
	private static function unlock( $post_id, $share_id ) {
		delete_option( 'rizamo_lock_' . md5( $post_id . '-' . $share_id ) );
	}

	/**
	 * Plans the next status check of a share: after its scheduled time, or a little later each time.
	 *
	 * @param int                  $post_id Post id.
	 * @param array<string, mixed> $share   The share.
	 */
	private static function schedule_refresh( $post_id, $share ) {
		$next = null;
		$step = isset( $share['refreshes'] ) ? (int) $share['refreshes'] : 0;
		foreach ( $share['targets'] as $target ) {
			if ( ! self::is_moving( $target ) ) {
				continue;
			}
			$delay = isset( self::REFRESH_STEPS[ $step ] ) ? self::REFRESH_STEPS[ $step ] : null;
			if ( '' !== $target['scheduled_at'] ) {
				$at = strtotime( $target['scheduled_at'] );
				if ( $at && $at > time() ) {
					$delay = $at - time() + 120;
				}
			}
			if ( null !== $delay ) {
				$next = null === $next ? $delay : min( $next, $delay );
			}
		}
		if ( null !== $next ) {
			Rizamo_Queue::add(
				'rizamo_refresh_share',
				array(
					'post'  => $post_id,
					'share' => $share['id'],
					'step'  => $step,
				),
				(int) $next
			);
		}
	}

	/**
	 * Whether an account's post may still change on its own: scheduled, or going out.
	 *
	 * @param array<string, mixed> $target The account's part of the share.
	 * @return bool
	 */
	private static function is_moving( $target ) {
		if ( 'sent' !== $target['state'] || '' === $target['post'] ) {
			return false;
		}
		if ( in_array( $target['post_status'], array( 'draft', 'deleted' ), true ) ) {
			return false;
		}
		return in_array( $target['status'], array( 'pending', 'publishing', '' ), true );
	}

	/**
	 * Background job: checks a share's posts in Rizamo, and plans the next check while they move.
	 *
	 * @param array<string, mixed> $args `post`, `share` and `step`.
	 */
	public static function refresh_job( $args ) {
		$post_id  = isset( $args['post'] ) ? (int) $args['post'] : 0;
		$share_id = isset( $args['share'] ) ? (string) $args['share'] : '';
		$share    = Rizamo_Post_Data::share( $post_id, $share_id );
		if ( ! $share ) {
			return;
		}
		$share              = self::refresh( $post_id, $share );
		$share['refreshes'] = ( isset( $args['step'] ) ? (int) $args['step'] : 0 ) + 1;
		Rizamo_Post_Data::save_share( $post_id, $share );
		self::schedule_refresh( $post_id, $share );
	}

	/**
	 * Reads a share that waited as a draft again, and follows its posts again if someone scheduled or sent them in Rizamo.
	 *
	 * @param int                  $post_id Post id.
	 * @param array<string, mixed> $share   The share.
	 */
	public static function check_again( $post_id, $share ) {
		$share              = self::refresh( $post_id, $share );
		$share['refreshes'] = 0;
		Rizamo_Post_Data::save_share( $post_id, $share );
		self::schedule_refresh( $post_id, $share );
	}

	/**
	 * Reads each post of a share again from Rizamo, and its short links' clicks.
	 *
	 * @param int                  $post_id Post id.
	 * @param array<string, mixed> $share   The share.
	 * @return array<string, mixed> The share, updated and saved.
	 */
	public static function refresh( $post_id, $share ) {
		$api = new Rizamo_Api();
		foreach ( $share['targets'] as $account_id => $target ) {
			if ( 'sent' !== $target['state'] || '' === $target['post'] ) {
				continue;
			}
			$post = $api->get_post( $target['post'] );
			if ( is_wp_error( $post ) ) {
				$data = $post->get_error_data();
				if ( is_array( $data ) && isset( $data['status'] ) && 404 === $data['status'] ) {
					$target['post_status'] = 'deleted';
					$target['checked']     = time();
				}
			} else {
				$target = self::apply_post( $target, $post );
			}
			$share['targets'][ $account_id ] = $target;
		}
		foreach ( $share['links'] as $network => $link ) {
			if ( empty( $link['id'] ) ) {
				continue;
			}
			$read = $api->get_link( $link['id'] );
			if ( ! is_wp_error( $read ) && isset( $read['clicks'] ) ) {
				$share['links'][ $network ]['clicks'] = (int) $read['clicks'];
			}
		}
		$share['checked'] = time();
		Rizamo_Post_Data::save_share( $post_id, $share );
		return $share;
	}

	/**
	 * What to show people about one account's post: a tone, a short label, its link and any detail.
	 *
	 * @param array<string, mixed> $target The account's part of the share.
	 * @return array{tone: string, label: string, url: string, detail: string}
	 */
	public static function describe( $target ) {
		$out = array(
			'tone'   => 'wait',
			'label'  => '',
			'url'    => '',
			'detail' => isset( $target['note'] ) ? (string) $target['note'] : '',
		);
		switch ( $target['state'] ) {
			case 'waiting':
			case 'created':
				$out['label'] = __( 'Sending', 'rizamo' );
				return $out;
			case 'skipped':
				$out['tone']   = 'off';
				$out['label']  = __( 'Not sent', 'rizamo' );
				$out['detail'] = (string) $target['error'];
				return $out;
			case 'failed':
				$out['tone']   = 'bad';
				$out['label']  = __( 'Not sent', 'rizamo' );
				$out['detail'] = (string) $target['error'];
				return $out;
		}

		if ( 'deleted' === $target['post_status'] ) {
			$out['tone']  = 'off';
			$out['label'] = __( 'Deleted in Rizamo', 'rizamo' );
			return $out;
		}
		switch ( $target['status'] ) {
			case 'published':
				$out['tone']  = 'ok';
				$out['label'] = ! empty( $target['tiktok_draft'] ) ? __( 'In the TikTok app, to finish', 'rizamo' ) : __( 'Posted', 'rizamo' );
				$out['url']   = (string) $target['url'];
				if ( '' !== (string) $target['error'] ) {
					$out['detail'] = trim( $out['detail'] . ' ' . $target['error'] );
				}
				return $out;
			case 'failed':
				$out['tone']   = 'bad';
				$out['label']  = __( 'Failed', 'rizamo' );
				$out['detail'] = (string) $target['error'];
				return $out;
			case 'unknown':
				$out['tone']   = 'bad';
				$out['label']  = __( 'Not confirmed: check the account', 'rizamo' );
				$out['detail'] = (string) $target['error'];
				return $out;
			case 'publishing':
				$out['label'] = __( 'Posting now', 'rizamo' );
				if ( ! empty( $target['held'] ) ) {
					$out['label']  = __( 'Waiting', 'rizamo' );
					$out['detail'] = trim( $out['detail'] . ' ' . $target['held'] );
				}
				return $out;
		}
		if ( 'draft' === $target['post_status'] ) {
			$out['tone']  = 'off';
			$out['label'] = __( 'Draft in Rizamo, to finish there', 'rizamo' );
			$out['url']   = Rizamo_Api::app_link( '/posts/' . rawurlencode( (string) $target['post'] ) );
			return $out;
		}
		if ( ! empty( $target['held'] ) ) {
			$out['label']  = __( 'Waiting for your Rizamo balance', 'rizamo' );
			$out['detail'] = trim( $out['detail'] . ' ' . $target['held'] );
			return $out;
		}
		if ( '' !== $target['scheduled_at'] ) {
			$time = strtotime( $target['scheduled_at'] );
			$when = $time ? wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), $time ) : '';
			/* translators: %s: a date and time. */
			$out['label'] = sprintf( ! empty( $target['queued'] ) ? __( 'Queued for %s', 'rizamo' ) : __( 'Scheduled for %s', 'rizamo' ), $when );
			return $out;
		}
		$out['label'] = __( 'Sent to Rizamo', 'rizamo' );
		return $out;
	}
}
