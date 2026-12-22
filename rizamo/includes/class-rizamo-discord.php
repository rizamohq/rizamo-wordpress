<?php
/**
 * Discord: a server's channels, the channel and tags a post goes to, and the picker of the settings page and the
 * classic editor's box.
 *
 * Every Discord message goes to one channel of the server, which the person picks: Rizamo has no default, and the
 * plugin never guesses one. A forum or media channel's post is a thread of its own, with a title and the channel's tags.
 *
 * @package Rizamo
 */

defined( 'ABSPATH' ) || exit;

/**
 * Discord's channels and a post's choice of one.
 */
class Rizamo_Discord {

	/** Discord's ids are its numbers (snowflakes). */
	const ID = '/^\d{15,25}$/';

	/** The longest title of a forum or media channel's post, in UTF-16 units as Rizamo counts it. */
	const TITLE = 100;

	/** The most tags a post carries. */
	const TAGS = 5;

	/** The channel kinds Rizamo posts to. */
	const KINDS = array( 'text', 'announcement', 'forum', 'media' );

	/** Transient of an account's channels, followed by the md5 of its id. */
	const CACHE_KEY = 'rizamo_discord_';

	/**
	 * A Discord account's channels, kept for a few minutes.
	 *
	 * @param string $account_id Rizamo account id.
	 * @param bool   $fresh      Ask Rizamo again instead of using the copy kept.
	 * @return array<int, array<string, mixed>>|WP_Error
	 */
	public static function channels( $account_id, $fresh = false ) {
		$key = self::CACHE_KEY . md5( (string) $account_id );
		if ( ! $fresh ) {
			$cached = get_transient( $key );
			if ( is_array( $cached ) ) {
				return $cached;
			}
		}
		$api    = new Rizamo_Api();
		$result = $api->discord_channels( (string) $account_id );
		if ( is_wp_error( $result ) ) {
			return $result;
		}
		$keep  = array();
		$items = isset( $result['items'] ) && is_array( $result['items'] ) ? $result['items'] : array();
		foreach ( $items as $item ) {
			if ( ! is_array( $item ) || ! isset( $item['id'], $item['kind'] ) || ! in_array( $item['kind'], self::KINDS, true ) ) {
				continue;
			}
			$tags = array();
			foreach ( isset( $item['tags'] ) && is_array( $item['tags'] ) ? $item['tags'] : array() as $tag ) {
				if ( is_array( $tag ) && isset( $tag['id'] ) ) {
					$tags[] = array(
						'id'    => (string) $tag['id'],
						'name'  => isset( $tag['name'] ) ? (string) $tag['name'] : '',
						'emoji' => isset( $tag['emoji'] ) && is_string( $tag['emoji'] ) ? $tag['emoji'] : '',
					);
				}
			}
			$keep[] = array(
				'id'          => (string) $item['id'],
				'name'        => isset( $item['name'] ) ? (string) $item['name'] : '',
				'kind'        => $item['kind'],
				'category'    => isset( $item['category'] ) && is_string( $item['category'] ) ? $item['category'] : '',
				'canPost'     => ! empty( $item['canPost'] ),
				'problem'     => isset( $item['problem'] ) && is_string( $item['problem'] ) ? $item['problem'] : '',
				'note'        => isset( $item['note'] ) && is_string( $item['note'] ) ? $item['note'] : '',
				'tags'        => $tags,
				'requiresTag' => ! empty( $item['requiresTag'] ),
			);
		}
		set_transient( $key, $keep, Rizamo_Settings::CACHE_MINUTES * MINUTE_IN_SECONDS );
		return $keep;
	}

	/**
	 * Forgets the channels kept for these accounts.
	 *
	 * @param string[] $account_ids Rizamo account ids.
	 */
	public static function clear_cache( $account_ids ) {
		foreach ( $account_ids as $account_id ) {
			delete_transient( self::CACHE_KEY . md5( (string) $account_id ) );
		}
	}

	/**
	 * One channel of a list, or null.
	 *
	 * @param array<int, array<string, mixed>> $channels   Channels, as channels() keeps them.
	 * @param string                           $channel_id Discord channel id.
	 * @return array<string, mixed>|null
	 */
	public static function find( $channels, $channel_id ) {
		foreach ( $channels as $channel ) {
			if ( '' !== (string) $channel_id && $channel['id'] === $channel_id ) {
				return $channel;
			}
		}
		return null;
	}

	/**
	 * Whether a channel's posts are threads of their own, with a title and tags: a forum or a media channel.
	 *
	 * @param string $kind Channel kind.
	 * @return bool
	 */
	public static function is_forum( $kind ) {
		return 'forum' === $kind || 'media' === $kind;
	}

	/**
	 * A channel's name as people see it in a list: #general, with its kind when it is not a text channel.
	 *
	 * @param array<string, mixed> $channel Channel.
	 * @return string
	 */
	public static function label( $channel ) {
		switch ( $channel['kind'] ) {
			case 'announcement':
				/* translators: %s: a Discord channel's name, such as news. */
				return sprintf( __( '#%s (announcements)', 'rizamo' ), $channel['name'] );
			case 'forum':
				/* translators: %s: a Discord channel's name, such as ideas. */
				return sprintf( __( '#%s (forum)', 'rizamo' ), $channel['name'] );
			case 'media':
				/* translators: %s: a Discord channel's name, such as photos. */
				return sprintf( __( '#%s (media)', 'rizamo' ), $channel['name'] );
		}
		return '#' . $channel['name'];
	}

	/**
	 * Accounts' channel choices, cleaned: `channel` a Discord id, `tags` up to 5 Discord ids. An account without a
	 * channel is left out.
	 *
	 * @param mixed $value Choices keyed by Rizamo account id.
	 * @return array<string, array{channel: string, tags: string[]}>
	 */
	public static function clean_choices( $value ) {
		$out = array();
		if ( ! is_array( $value ) ) {
			return $out;
		}
		foreach ( $value as $account_id => $choice ) {
			$account_id = Rizamo_Post_Data::clean_id( is_string( $account_id ) ? $account_id : '' );
			if ( '' === $account_id || ! is_array( $choice ) ) {
				continue;
			}
			$channel = isset( $choice['channel'] ) && is_string( $choice['channel'] ) && preg_match( self::ID, $choice['channel'] ) ? $choice['channel'] : '';
			if ( '' === $channel ) {
				continue;
			}
			$tags = array();
			if ( isset( $choice['tags'] ) && is_array( $choice['tags'] ) ) {
				foreach ( $choice['tags'] as $tag ) {
					if ( is_string( $tag ) && preg_match( self::ID, $tag ) && ! in_array( $tag, $tags, true ) ) {
						$tags[] = $tag;
					}
				}
			}
			$out[ $account_id ] = array(
				'channel' => $channel,
				'tags'    => array_slice( $tags, 0, self::TAGS ),
			);
		}
		return $out;
	}

	/**
	 * The channel new posts go to on each Discord account, from Settings, Rizamo.
	 *
	 * @return array<string, array{channel: string, tags: string[]}>
	 */
	public static function defaults() {
		return self::clean_choices( Rizamo_Settings::get( 'discord' ) );
	}

	/**
	 * A forum or media channel post's title: the post's title, else the caption's first line, else the site's name,
	 * cut to 100 UTF-16 units without splitting an emoji.
	 *
	 * @param string $title   The post's title, as plain text.
	 * @param string $caption The caption.
	 * @param string $site    The site's name.
	 * @return string
	 */
	public static function title( $title, $caption = '', $site = '' ) {
		$title = trim( (string) $title );
		if ( '' === $title ) {
			$lines = preg_split( '/\R/u', trim( (string) $caption ) );
			$title = is_array( $lines ) ? trim( (string) $lines[0] ) : '';
		}
		if ( '' === $title ) {
			$title = trim( (string) $site );
		}
		return trim( self::cut( $title, self::TITLE ) );
	}

	/**
	 * A text cut to a number of UTF-16 units, as JavaScript's length counts them, never in the middle of a character.
	 *
	 * @param string $text  Text.
	 * @param int    $units Most UTF-16 units.
	 * @return string
	 */
	public static function cut( $text, $units ) {
		$chars = preg_split( '//u', (string) $text, -1, PREG_SPLIT_NO_EMPTY );
		if ( ! is_array( $chars ) ) {
			return substr( (string) $text, 0, $units );
		}
		$out  = '';
		$used = 0;
		foreach ( $chars as $char ) {
			$size = strlen( $char ) > 3 ? 2 : 1;
			if ( $used + $size > $units ) {
				break;
			}
			$out  .= $char;
			$used += $size;
		}
		return $out;
	}

	/**
	 * What one account's Discord post sends, checked against the server's channels: `options` for the target's
	 * `options.discord`, or `skip` with why nothing is sent. A WP_Error when the channels could not be read.
	 *
	 * @param string                                       $account_id Rizamo account id.
	 * @param array{channel: string, tags: string[]}|null $choice     The post's channel and tags.
	 * @param string                                       $title      The title a forum or media channel's post takes.
	 * @param string                                       $file_type  `image`, `video` or an empty string for none.
	 * @return array{options?: array<string, mixed>, skip?: string}|WP_Error
	 */
	public static function target( $account_id, $choice, $title, $file_type ) {
		if ( ! is_array( $choice ) || empty( $choice['channel'] ) ) {
			return array( 'skip' => __( 'Pick a Discord channel in Settings, Rizamo, or in this post.', 'rizamo' ) );
		}
		$channels = self::channels( $account_id );
		if ( is_wp_error( $channels ) ) {
			return $channels;
		}
		$channel = self::find( $channels, $choice['channel'] );
		if ( ! $channel ) {
			return array( 'skip' => __( 'The Discord channel picked is no longer in the server. Pick another in Settings, Rizamo, or in this post.', 'rizamo' ) );
		}
		if ( ! $channel['canPost'] ) {
			$why = '' !== $channel['problem'] ? $channel['problem'] : __( 'Rizamo cannot post there.', 'rizamo' );
			return array( 'skip' => '#' . $channel['name'] . ': ' . $why );
		}
		$options = array( 'channelId' => $channel['id'] );
		if ( self::is_forum( $channel['kind'] ) ) {
			$known = array_column( $channel['tags'], 'id' );
			$tags  = array_values( array_intersect( isset( $choice['tags'] ) ? (array) $choice['tags'] : array(), $known ) );
			if ( ! $tags && $channel['requiresTag'] ) {
				/* translators: %s: a Discord channel's name, such as ideas. */
				return array( 'skip' => sprintf( __( '#%s asks every post for a tag. Pick one in Settings, Rizamo, or in this post.', 'rizamo' ), $channel['name'] ) );
			}
			if ( 'media' === $channel['kind'] && '' === $file_type ) {
				/* translators: %s: a Discord channel's name, such as photos. */
				return array( 'skip' => sprintf( __( '#%s is a media channel: each post needs an image or a video.', 'rizamo' ), $channel['name'] ) );
			}
			$options['title'] = $title;
			if ( $tags ) {
				$options['tagIds'] = array_slice( $tags, 0, self::TAGS );
			}
		}
		return array( 'options' => $options );
	}

	/**
	 * Prints one account's channel picker, with the chosen channel's note and a forum's tags: for the settings page and
	 * the classic editor's box. The script in assets/js/shared.js shows the tags and note of the channel picked.
	 *
	 * @param array<string, mixed> $args `name` (the fields' name), `id`, `label`, `account` (Rizamo account id), `choice`,
	 *                                   `channels` (from channels()), `none` (an empty choice's label, shown always
	 *                                   when given), `title` (shown on a forum's post, or null), `hidden`.
	 */
	public static function render_picker( $args ) {
		$args     = array_merge(
			array(
				'name'     => '',
				'id'       => '',
				'label'    => '',
				'account'  => '',
				'choice'   => null,
				'channels' => array(),
				'none'     => '',
				'title'    => null,
				'hidden'   => false,
			),
			$args
		);
		$choice   = is_array( $args['choice'] ) ? $args['choice'] : array();
		$chosen   = isset( $choice['channel'] ) ? (string) $choice['channel'] : '';
		$tags     = isset( $choice['tags'] ) ? (array) $choice['tags'] : array();
		$channels = $args['channels'];

		echo '<div class="rizamo-discord" data-account="' . esc_attr( $args['account'] ) . '"' . ( $args['hidden'] ? ' hidden' : '' ) . '>';
		echo '<label for="' . esc_attr( $args['id'] ) . '">' . esc_html( $args['label'] ) . '</label>';

		if ( is_wp_error( $channels ) ) {
			echo '<p class="rizamo-help rizamo-discord__error">' . esc_html( $channels->get_error_message() ) . '</p>';
			// The choice made before stays as it is until the channels can be read again.
			if ( '' !== $chosen ) {
				echo '<input type="hidden" name="' . esc_attr( $args['name'] . '[channel]' ) . '" value="' . esc_attr( $chosen ) . '" />';
				foreach ( $tags as $tag ) {
					echo '<input type="hidden" name="' . esc_attr( $args['name'] . '[tags][' . $chosen . '][]' ) . '" value="' . esc_attr( $tag ) . '" />';
				}
			}
			echo '</div>';
			return;
		}

		$current = self::find( $channels, $chosen );
		echo '<select id="' . esc_attr( $args['id'] ) . '" name="' . esc_attr( $args['name'] . '[channel]' ) . '">';
		if ( '' !== $args['none'] || ! $current ) {
			echo '<option value="">' . esc_html( '' !== $args['none'] ? $args['none'] : __( 'Pick a channel', 'rizamo' ) ) . '</option>';
		}
		$group = null;
		foreach ( $channels as $channel ) {
			// Discord lists a category's channels together: each run of one category is a group.
			if ( $channel['category'] !== $group ) {
				if ( null !== $group && '' !== $group ) {
					echo '</optgroup>';
				}
				$group = $channel['category'];
				if ( '' !== $group ) {
					echo '<optgroup label="' . esc_attr( $group ) . '">';
				}
			}
			$label = self::label( $channel );
			$note  = $channel['canPost'] ? $channel['note'] : $channel['problem'];
			if ( ! $channel['canPost'] && '' !== $channel['problem'] ) {
				$label .= ': ' . $channel['problem'];
			}
			echo '<option value="' . esc_attr( $channel['id'] ) . '" data-kind="' . esc_attr( $channel['kind'] ) . '" data-note="' . esc_attr( $note ) . '" ' . selected( $chosen, $channel['id'], false ) . ' ' . disabled( ! $channel['canPost'], true, false ) . '>' . esc_html( $label ) . '</option>';
		}
		if ( null !== $group && '' !== $group ) {
			echo '</optgroup>';
		}
		echo '</select>';

		if ( '' !== $chosen && ! $current ) {
			echo '<p class="rizamo-help rizamo-discord__gone">' . esc_html__( 'The channel picked before is no longer in the server. Pick another.', 'rizamo' ) . '</p>';
		}
		$note = '';
		if ( $current ) {
			$note = $current['canPost'] ? $current['note'] : $current['problem'];
		}
		echo '<p class="rizamo-help rizamo-discord__note"' . ( '' === $note ? ' hidden' : '' ) . '>' . esc_html( $note ) . '</p>';
		if ( null !== $args['title'] ) {
			$forum = $current && self::is_forum( $current['kind'] );
			echo '<p class="rizamo-help rizamo-discord__title"' . ( $forum ? '' : ' hidden' ) . '>' . esc_html__( 'Title:', 'rizamo' ) . ' <span class="rizamo-discord__title-text">' . esc_html( (string) $args['title'] ) . '</span></p>';
		}

		foreach ( $channels as $channel ) {
			if ( ! self::is_forum( $channel['kind'] ) || ! $channel['tags'] ) {
				continue;
			}
			$shown = $current && $current['id'] === $channel['id'];
			echo '<fieldset class="rizamo-discord__tags" data-channel="' . esc_attr( $channel['id'] ) . '"' . ( $shown ? '' : ' hidden' ) . '><legend>' . esc_html__( 'Tags', 'rizamo' ) . '</legend>';
			foreach ( $channel['tags'] as $tag ) {
				$on = $shown && in_array( $tag['id'], $tags, true );
				echo '<label class="rizamo-check"><input type="checkbox" name="' . esc_attr( $args['name'] . '[tags][' . $channel['id'] . '][]' ) . '" value="' . esc_attr( $tag['id'] ) . '" ' . checked( $on, true, false ) . ' /> ' . esc_html( trim( $tag['emoji'] . ' ' . $tag['name'] ) ) . '</label>';
			}
			echo '<p class="rizamo-help">' . esc_html( $channel['requiresTag'] ? __( 'One at least, up to 5.', 'rizamo' ) : __( 'Up to 5.', 'rizamo' ) ) . '</p>';
			echo '</fieldset>';
		}
		echo '</div>';
	}
}
