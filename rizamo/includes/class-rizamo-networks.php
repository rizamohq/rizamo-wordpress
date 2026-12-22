<?php
/**
 * What each network takes: its name, its caption limit and how it counts, and what files it needs.
 *
 * The numbers follow Rizamo's channel pages (docs.rizamo.com/channels).
 *
 * @package Rizamo
 */

defined( 'ABSPATH' ) || exit;

/**
 * Network rules used by the editor, the meta box and the publisher.
 */
class Rizamo_Networks {

	/** What X counts a link as, however long. */
	const X_LINK_LENGTH = 23;

	/** The endings X reads as a link without https://, the common generic ones. */
	const X_ENDINGS = 'com|net|org|edu|gov|mil|int|info|biz|name|pro|app|dev|xyz|online|site|store|shop|tech|blog|news|live|link|page|club|top|art|design|agency|studio|media|cloud|email|io|ai|co|tv|me|ly|gg';

	/**
	 * Every network Rizamo connects to, in menu order.
	 *
	 * Units: `codepoints` counts characters (an emoji is one), `utf16` counts as JavaScript does (most emoji are two),
	 * `bytes` counts UTF-8 bytes (an accented letter is two), `emojibytes` counts characters, but each emoji as its
	 * UTF-8 bytes (Threads), `graphemes` counts what a person sees as one character (Bluesky), `weighted` counts as X
	 * does: a link is 23, an emoji or a Chinese, Japanese or Korean character 2.
	 *
	 * Media: `required` needs an image or a video, `video` needs a video, `image` takes one image or none,
	 * `optional` takes text alone too.
	 *
	 * `limit_photo` is the limit with an image, `limit_files` with an image or a video. `paid` networks charge for each
	 * post, from the team's Rizamo balance, so no account of theirs is ever ticked by itself.
	 *
	 * @return array<string, array<string, mixed>>
	 */
	public static function all() {
		return array(
			'instagram' => array(
				'name'        => 'Instagram',
				'limit'       => 2200,
				'unit'        => 'codepoints',
				'media'       => 'required',
				'live'        => true,
				'connectable' => true,
			),
			'facebook'  => array(
				'name'        => 'Facebook',
				'limit'       => 5000,
				'unit'        => 'codepoints',
				'media'       => 'optional',
				'live'        => true,
				'connectable' => true,
			),
			'tiktok'    => array(
				'name'        => 'TikTok',
				'limit'       => 2200,
				'limit_photo' => 4000,
				'unit'        => 'utf16',
				'media'       => 'required',
				'live'        => true,
				'connectable' => true,
			),
			'threads'   => array(
				'name'        => 'Threads',
				'limit'       => 500,
				'unit'        => 'emojibytes',
				'media'       => 'optional',
				'live'        => true,
				'connectable' => true,
			),
			'linkedin'  => array(
				'name'        => 'LinkedIn',
				'limit'       => 3000,
				'unit'        => 'codepoints',
				'media'       => 'optional',
				'live'        => true,
				'connectable' => true,
			),
			'youtube'   => array(
				'name'        => 'YouTube',
				'limit'       => 5000,
				'unit'        => 'bytes',
				'media'       => 'video',
				'live'        => true,
				'connectable' => true,
			),
			'google'    => array(
				'name'        => 'Google Business',
				'limit'       => 1500,
				'unit'        => 'codepoints',
				'media'       => 'image',
				'live'        => true,
				'connectable' => true,
			),
			'x'         => array(
				'name'        => 'X',
				'limit'       => 280,
				'unit'        => 'weighted',
				'media'       => 'optional',
				'live'        => true,
				'connectable' => true,
				'paid'        => true,
			),
			'bluesky'   => array(
				'name'        => 'Bluesky',
				'limit'       => 300,
				'unit'        => 'graphemes',
				'media'       => 'optional',
				'live'        => true,
				'connectable' => true,
			),
			'telegram'  => array(
				'name'        => 'Telegram',
				'limit'       => 4096,
				'limit_files' => 1024,
				'unit'        => 'utf16',
				'media'       => 'optional',
				'live'        => true,
				'connectable' => true,
			),
			// A media channel's post needs a file: Rizamo_Discord::target() checks the channel picked.
			'discord'   => array(
				'name'        => 'Discord',
				'limit'       => 2000,
				'unit'        => 'utf16',
				'media'       => 'optional',
				'live'        => true,
				'connectable' => true,
			),
			'pinterest' => array(
				'name'        => 'Pinterest',
				'limit'       => 500,
				'unit'        => 'codepoints',
				'media'       => 'required',
				'live'        => false,
				'connectable' => false,
			),
		);
	}

	/**
	 * One network's rules, or generic ones for a network this version does not know.
	 *
	 * @param string $network Network key, such as `instagram`.
	 * @return array<string, mixed>
	 */
	public static function get( $network ) {
		$all = self::all();
		if ( isset( $all[ $network ] ) ) {
			return $all[ $network ];
		}
		return array(
			'name'        => ucfirst( (string) $network ),
			'limit'       => 5000,
			'unit'        => 'codepoints',
			'media'       => 'optional',
			'live'        => false,
			'connectable' => false,
		);
	}

	/**
	 * The network's name as people know it.
	 *
	 * @param string $network Network key.
	 * @return string
	 */
	public static function name( $network ) {
		$rules = self::get( $network );
		return $rules['name'];
	}

	/**
	 * The longest caption a network takes for this kind of file.
	 *
	 * @param string $network    Network key.
	 * @param string $media_type `image`, `video` or an empty string.
	 * @return int
	 */
	public static function limit( $network, $media_type = '' ) {
		$rules = self::get( $network );
		if ( 'image' === $media_type && isset( $rules['limit_photo'] ) ) {
			return (int) $rules['limit_photo'];
		}
		if ( '' !== $media_type && isset( $rules['limit_files'] ) ) {
			return (int) $rules['limit_files'];
		}
		return (int) $rules['limit'];
	}

	/**
	 * A text's length as the network counts it.
	 *
	 * @param string $network Network key.
	 * @param string $text    The caption.
	 * @return int
	 */
	public static function length( $network, $text ) {
		$rules = self::get( $network );
		$chars = preg_split( '//u', (string) $text, -1, PREG_SPLIT_NO_EMPTY );
		if ( ! is_array( $chars ) ) {
			return strlen( (string) $text );
		}
		switch ( $rules['unit'] ) {
			case 'bytes':
				return strlen( (string) $text );
			case 'utf16':
				$count = 0;
				foreach ( $chars as $char ) {
					$count += strlen( $char ) > 3 ? 2 : 1;
				}
				return $count;
			case 'emojibytes':
				$count = 0;
				foreach ( $chars as $char ) {
					$count += self::is_emoji_part( $char ) ? strlen( $char ) : 1;
				}
				return $count;
			case 'graphemes':
				return count( self::graphemes( $text ) );
			case 'weighted':
				return self::weighted_length( $text );
			default:
				return count( $chars );
		}
	}

	/**
	 * Whether posts on the network are paid from the team's Rizamo balance (X charges for each).
	 *
	 * @param string $network Network key.
	 * @return bool
	 */
	public static function is_paid( $network ) {
		$rules = self::get( $network );
		return ! empty( $rules['paid'] );
	}

	/**
	 * A text's characters as a person sees them: a flag, or an emoji with a skin tone, is one.
	 *
	 * @param string $text Text.
	 * @return string[]
	 */
	private static function graphemes( $text ) {
		return preg_match_all( '/\X/u', (string) $text, $found ) ? $found[0] : array();
	}

	/**
	 * A text's length as X counts it: a link 23, an emoji 2, a character 1 in most scripts and 2 in the rest.
	 *
	 * @param string $text Text.
	 * @return int
	 */
	private static function weighted_length( $text ) {
		$text = (string) $text;
		if ( class_exists( 'Normalizer' ) ) {
			$normal = Normalizer::normalize( $text, Normalizer::FORM_C );
			$text   = is_string( $normal ) ? $normal : $text;
		}
		$count = 0;
		foreach ( self::x_links( $text ) as $link ) {
			$at     = strpos( $text, $link );
			$text   = substr_replace( $text, ' ', $at, strlen( $link ) );
			$count += self::X_LINK_LENGTH - 1;
		}
		foreach ( self::graphemes( $text ) as $seen ) {
			$chars = preg_split( '//u', $seen, -1, PREG_SPLIT_NO_EMPTY );
			if ( array_filter( $chars, array( __CLASS__, 'is_emoji_part' ) ) ) {
				$count += 2;
				continue;
			}
			foreach ( $chars as $char ) {
				$code   = self::code_point( $char );
				$light  = $code <= 4351 || ( $code >= 8192 && $code <= 8205 ) || ( $code >= 8208 && $code <= 8223 ) || ( $code >= 8242 && $code <= 8247 );
				$count += $light ? 1 : 2;
			}
		}
		return $count;
	}

	/**
	 * The links X finds in a text: an address with http:// or https://, or a bare one such as example.com/page.
	 *
	 * @param string $text Text.
	 * @return string[]
	 */
	private static function x_links( $text ) {
		// The character before a link is looked at apart, as in assets/js/shared.js: no lookbehind there, for older browsers.
		$pattern = '~(?:^|[^@A-Za-z0-9_.\-/])(https?://[^\s<>"]+|(?:[a-z0-9](?:[a-z0-9-]*[a-z0-9])?\.)+(?:(?:' . self::X_ENDINGS . ')(?![a-z0-9-])(?:/[^\s<>"]*)?|[a-z]{2}/[^\s<>"]+))~iu';
		if ( ! preg_match_all( $pattern, $text, $found ) ) {
			return array();
		}
		return array_map(
			static function ( $link ) {
				return rtrim( $link, ').,!?;:\'"' );
			},
			$found[1]
		);
	}

	/**
	 * Whether a character belongs to an emoji: pictographs, skin tones, flag letters, joiners and the emoji selector.
	 *
	 * @param string $char One UTF-8 character.
	 * @return bool
	 */
	private static function is_emoji_part( $char ) {
		$code = self::code_point( $char );
		return ( $code >= 0x1F000 && $code <= 0x1FAFF )
			|| ( $code >= 0x2600 && $code <= 0x27BF )
			|| ( $code >= 0x2300 && $code <= 0x23FF )
			|| ( $code >= 0x2B00 && $code <= 0x2BFF )
			|| 0x200D === $code
			|| 0xFE0F === $code
			|| 0x20E3 === $code
			|| 0x00A9 === $code
			|| 0x00AE === $code
			|| 0x203C === $code
			|| 0x2049 === $code
			|| 0x2122 === $code;
	}

	/**
	 * The Unicode code point of one UTF-8 character.
	 *
	 * @param string $char One UTF-8 character.
	 * @return int
	 */
	private static function code_point( $char ) {
		$bytes = array_values( unpack( 'C*', $char ) );
		$count = count( $bytes );
		if ( 1 === $count ) {
			return $bytes[0];
		}
		if ( 2 === $count ) {
			return ( ( $bytes[0] & 0x1F ) << 6 ) | ( $bytes[1] & 0x3F );
		}
		if ( 3 === $count ) {
			return ( ( $bytes[0] & 0x0F ) << 12 ) | ( ( $bytes[1] & 0x3F ) << 6 ) | ( $bytes[2] & 0x3F );
		}
		return ( ( $bytes[0] & 0x07 ) << 18 ) | ( ( $bytes[1] & 0x3F ) << 12 ) | ( ( $bytes[2] & 0x3F ) << 6 ) | ( $bytes[3] & 0x3F );
	}

	/**
	 * Whether the network can take a post with this file, and why not when it cannot.
	 *
	 * @param string $network    Network key.
	 * @param string $media_type `image`, `video` or an empty string for none.
	 * @return string Empty when it can, else the reason, for people.
	 */
	public static function media_problem( $network, $media_type ) {
		$rules = self::get( $network );
		if ( empty( $rules['live'] ) ) {
			/* translators: %s: a social network, such as Pinterest. */
			return sprintf( __( 'Posting to %s is not available yet.', 'rizamo' ), $rules['name'] );
		}
		switch ( $rules['media'] ) {
			case 'required':
				if ( '' === $media_type ) {
					/* translators: %s: a social network, such as Instagram. */
					return sprintf( __( '%s needs an image or a video.', 'rizamo' ), $rules['name'] );
				}
				break;
			case 'video':
				if ( 'video' !== $media_type ) {
					/* translators: %s: a social network, such as YouTube. */
					return sprintf( __( '%s needs a video.', 'rizamo' ), $rules['name'] );
				}
				break;
		}
		return '';
	}

	/**
	 * Whether the post's file goes with this network's post. Google Business takes images only, so a video is left out.
	 *
	 * @param string $network    Network key.
	 * @param string $media_type `image`, `video` or an empty string.
	 * @return bool
	 */
	public static function takes_media( $network, $media_type ) {
		if ( '' === $media_type ) {
			return false;
		}
		$rules = self::get( $network );
		if ( 'image' === $rules['media'] ) {
			return 'image' === $media_type;
		}
		return true;
	}

	/**
	 * The rules the editor's script needs, keyed by network.
	 *
	 * @return array<string, array<string, mixed>>
	 */
	public static function for_script() {
		$out = array();
		foreach ( self::all() as $key => $rules ) {
			$out[ $key ] = array(
				'name'       => $rules['name'],
				'limit'      => $rules['limit'],
				'limitImage' => self::limit( $key, 'image' ),
				'limitVideo' => self::limit( $key, 'video' ),
				'unit'       => $rules['unit'],
				'media'      => $rules['media'],
				'live'       => $rules['live'],
			);
		}
		return $out;
	}
}
