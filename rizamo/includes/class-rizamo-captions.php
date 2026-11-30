<?php
/**
 * Builds each network's caption from the post: its title, excerpt, link, price and tags.
 *
 * @package Rizamo
 */

defined( 'ABSPATH' ) || exit;

/**
 * Caption templates and the text they make.
 */
class Rizamo_Captions {

	const EXCERPT_WORDS = 55;

	/**
	 * The template for a post type: products have their own, with the price.
	 *
	 * @param string $post_type Post type.
	 * @return string
	 */
	public static function template( $post_type ) {
		$key      = 'product' === $post_type ? 'product_template' : 'template';
		$template = (string) Rizamo_Settings::get( $key );
		if ( '' === trim( $template ) ) {
			$defaults = Rizamo_Settings::defaults();
			$template = $defaults[ $key ];
		}
		return $template;
	}

	/**
	 * The values the template's placeholders take for a post.
	 *
	 * @param WP_Post $post The post.
	 * @return array<string, string>
	 */
	public static function values( $post ) {
		$values = array(
			'title'    => self::plain( get_the_title( $post ) ),
			'excerpt'  => self::excerpt( $post ),
			'link'     => (string) get_permalink( $post ),
			'site'     => self::plain( get_bloginfo( 'name' ) ),
			'hashtags' => self::hashtags( $post ),
			'price'    => '',
		);
		if ( 'product' === $post->post_type && function_exists( 'wc_get_product' ) ) {
			$product = wc_get_product( $post->ID );
			if ( $product ) {
				$values['price'] = Rizamo_WooCommerce::price_text( $product );
			}
		}
		/**
		 * Filters the values of a post's caption placeholders: title, excerpt, link, site, hashtags and price.
		 *
		 * @param array<string, string> $values The values.
		 * @param WP_Post               $post   The post.
		 */
		return (array) apply_filters( 'rizamo_caption_values', $values, $post );
	}

	/**
	 * The default caption of a post for one network, shortened to fit the network.
	 *
	 * @param WP_Post $post       The post.
	 * @param string  $network    Network key.
	 * @param string  $media_type `image`, `video` or an empty string.
	 * @return string
	 */
	public static function default_caption( $post, $network, $media_type = '' ) {
		$values = self::values( $post );
		if ( 'google' === $network ) {
			// Google Business shows the link as the post's button, so the text goes without it.
			$values['link'] = '';
		}
		$limit   = Rizamo_Networks::limit( $network, $media_type );
		$caption = self::fill( self::template( $post->post_type ), $values );

		// Too long: shorten the excerpt, then the title, until it fits.
		foreach ( array( 'excerpt', 'title' ) as $field ) {
			while ( Rizamo_Networks::length( $network, $caption ) > $limit && '' !== $values[ $field ] ) {
				$values[ $field ] = self::shorten( $values[ $field ] );
				$caption          = self::fill( self::template( $post->post_type ), $values );
			}
		}
		/**
		 * Filters a post's default caption for one network.
		 *
		 * @param string  $caption The caption.
		 * @param WP_Post $post    The post.
		 * @param string  $network Network key, such as instagram.
		 */
		return (string) apply_filters( 'rizamo_default_caption', $caption, $post, $network );
	}

	/**
	 * Puts the values in the template and tidies empty lines.
	 *
	 * @param string                $template Template with {placeholders}.
	 * @param array<string, string> $values   Placeholder values.
	 * @return string
	 */
	public static function fill( $template, $values ) {
		$text = (string) $template;
		foreach ( $values as $name => $value ) {
			$text = str_replace( '{' . $name . '}', (string) $value, $text );
		}
		$text = str_replace( "\r\n", "\n", $text );
		$text = preg_replace( '/[ \t]+\n/', "\n", $text );
		$text = preg_replace( "/\n{3,}/", "\n\n", (string) $text );
		return trim( (string) $text );
	}

	/**
	 * The post's excerpt, or the start of its content when it has none.
	 *
	 * @param WP_Post $post The post.
	 * @return string
	 */
	public static function excerpt( $post ) {
		$text = '' !== trim( $post->post_excerpt ) ? $post->post_excerpt : $post->post_content;
		$text = excerpt_remove_blocks( $text );
		$text = strip_shortcodes( $text );
		$text = self::plain( $text );
		$words = preg_split( '/\s+/u', $text, -1, PREG_SPLIT_NO_EMPTY );
		if ( is_array( $words ) && count( $words ) > self::EXCERPT_WORDS ) {
			$text = implode( ' ', array_slice( $words, 0, self::EXCERPT_WORDS ) ) . '…';
		}
		return $text;
	}

	/**
	 * Up to 10 hashtags from the post's tags (product tags for products).
	 *
	 * @param WP_Post $post The post.
	 * @return string
	 */
	public static function hashtags( $post ) {
		$taxonomy = 'product' === $post->post_type ? 'product_tag' : 'post_tag';
		$terms    = get_the_terms( $post, $taxonomy );
		if ( ! is_array( $terms ) ) {
			return '';
		}
		$tags = array();
		foreach ( array_slice( $terms, 0, 10 ) as $term ) {
			$tag = self::hashtag( $term->name );
			if ( '' !== $tag ) {
				$tags[] = $tag;
			}
		}
		return implode( ' ', $tags );
	}

	/**
	 * A tag name as a hashtag: "Summer menu" becomes #SummerMenu.
	 *
	 * @param string $name Tag name.
	 * @return string
	 */
	public static function hashtag( $name ) {
		$name  = self::plain( $name );
		$parts = preg_split( '/[^\p{L}\p{N}_]+/u', $name, -1, PREG_SPLIT_NO_EMPTY );
		if ( ! is_array( $parts ) || ! $parts ) {
			return '';
		}
		$word = '';
		foreach ( $parts as $part ) {
			$word .= count( $parts ) > 1 ? self::upper_first( $part ) : $part;
		}
		return '#' . $word;
	}

	/**
	 * A word with its first letter in capitals.
	 *
	 * @param string $word Word.
	 * @return string
	 */
	private static function upper_first( $word ) {
		if ( function_exists( 'mb_strtoupper' ) ) {
			return mb_strtoupper( mb_substr( $word, 0, 1 ) ) . mb_substr( $word, 1 );
		}
		return ucfirst( $word );
	}

	/**
	 * HTML as plain text on one line: no tags, entities decoded, spaces collapsed.
	 *
	 * @param string $html HTML.
	 * @return string
	 */
	public static function plain( $html ) {
		$text = wp_strip_all_tags( (string) $html );
		$text = html_entity_decode( $text, ENT_QUOTES | ENT_HTML5, 'UTF-8' );
		$text = preg_replace( '/\s+/u', ' ', $text );
		return trim( (string) $text );
	}

	/**
	 * A text a few words shorter, ending in an ellipsis.
	 *
	 * @param string $text Text.
	 * @return string
	 */
	private static function shorten( $text ) {
		$text  = rtrim( (string) $text, '…' );
		$words = preg_split( '/\s+/u', $text, -1, PREG_SPLIT_NO_EMPTY );
		if ( ! is_array( $words ) || count( $words ) <= 1 ) {
			return '';
		}
		$keep = max( 1, (int) floor( count( $words ) * 0.8 ) );
		if ( $keep >= count( $words ) ) {
			$keep = count( $words ) - 1;
		}
		return implode( ' ', array_slice( $words, 0, $keep ) ) . '…';
	}
}
