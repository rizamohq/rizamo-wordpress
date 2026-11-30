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

	/**
	 * Every network Rizamo connects to, in menu order.
	 *
	 * Units: `codepoints` counts characters (an emoji is one), `utf16` counts as JavaScript does (most emoji are two),
	 * `bytes` counts UTF-8 bytes (an accented letter is two), `emojibytes` counts characters, but each emoji as its
	 * UTF-8 bytes (Threads).
	 *
	 * Media: `required` needs an image or a video, `video` needs a video, `image` takes one image or none,
	 * `optional` takes text alone too.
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
				'connectable' => false,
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
			'pinterest' => array(
				'name'        => 'Pinterest',
				'limit'       => 500,
				'unit'        => 'codepoints',
				'media'       => 'required',
				'live'        => false,
				'connectable' => false,
			),
			'x'         => array(
				'name'        => 'X',
				'limit'       => 280,
				'unit'        => 'codepoints',
				'media'       => 'optional',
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
			default:
				return count( $chars );
		}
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
				'limitPhoto' => isset( $rules['limit_photo'] ) ? $rules['limit_photo'] : $rules['limit'],
				'unit'       => $rules['unit'],
				'media'      => $rules['media'],
				'live'       => $rules['live'],
			);
		}
		return $out;
	}
}
