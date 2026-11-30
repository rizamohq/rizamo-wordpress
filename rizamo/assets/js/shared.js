/**
 * Rizamo: caption rules shared by the block editor panel and the classic meta box.
 *
 * Counts a caption the way each network does and builds the default caption from a template, as the plugin's PHP
 * does (includes/class-rizamo-captions.php and class-rizamo-networks.php).
 */
( function ( window ) {
	'use strict';

	var config = window.rizamoEditor || {};
	var NETWORKS = config.networks || {};
	var EMOJI = /\p{Extended_Pictographic}|\p{Emoji_Modifier}|\p{Regional_Indicator}|‍|️|⃣/u;
	var EXCERPT_WORDS = 55;

	function utf8Bytes( code ) {
		if ( code < 0x80 ) {
			return 1;
		}
		if ( code < 0x800 ) {
			return 2;
		}
		return code < 0x10000 ? 3 : 4;
	}

	/**
	 * A caption's length as the network counts it.
	 *
	 * @param {string} network Network key.
	 * @param {string} text    Caption.
	 * @return {number} Length.
	 */
	function count( network, text ) {
		var rules = NETWORKS[ network ] || { unit: 'codepoints' };
		var chars = Array.from( text || '' );
		switch ( rules.unit ) {
			case 'utf16':
				return ( text || '' ).length;
			case 'bytes':
				return chars.reduce( function ( n, c ) {
					return n + utf8Bytes( c.codePointAt( 0 ) );
				}, 0 );
			case 'emojibytes':
				return chars.reduce( function ( n, c ) {
					return n + ( EMOJI.test( c ) ? utf8Bytes( c.codePointAt( 0 ) ) : 1 );
				}, 0 );
			default:
				return chars.length;
		}
	}

	/**
	 * The longest caption a network takes with this kind of file.
	 *
	 * @param {string} network   Network key.
	 * @param {string} mediaType 'image', 'video' or ''.
	 * @return {number} Limit.
	 */
	function limit( network, mediaType ) {
		var rules = NETWORKS[ network ];
		if ( ! rules ) {
			return 5000;
		}
		return 'image' === mediaType ? rules.limitPhoto : rules.limit;
	}

	/**
	 * HTML as plain text, without running anything in it.
	 *
	 * @param {string} html HTML.
	 * @return {string} Text.
	 */
	function plain( html ) {
		if ( ! html ) {
			return '';
		}
		var doc = new window.DOMParser().parseFromString( String( html ), 'text/html' );
		return ( doc.body.textContent || '' ).replace( /\s+/g, ' ' ).trim();
	}

	/**
	 * The excerpt, or the start of the content when there is none.
	 *
	 * @param {string} excerpt Manual excerpt.
	 * @param {string} content Post content.
	 * @return {string} Excerpt.
	 */
	function excerpt( excerptText, content ) {
		var text = plain( excerptText );
		if ( ! text ) {
			text = plain( String( content || '' ).replace( /\[[^\]]*\]/g, '' ) );
		}
		var words = text.split( /\s+/ ).filter( Boolean );
		if ( words.length > EXCERPT_WORDS ) {
			return words.slice( 0, EXCERPT_WORDS ).join( ' ' ) + '…';
		}
		return text;
	}

	/**
	 * The template with its placeholders filled, empty lines tidied.
	 *
	 * @param {string} template Template with {placeholders}.
	 * @param {Object} values   Placeholder values.
	 * @return {string} Text.
	 */
	function fill( template, values ) {
		var text = String( template || '' );
		Object.keys( values ).forEach( function ( name ) {
			text = text.split( '{' + name + '}' ).join( values[ name ] || '' );
		} );
		return text
			.replace( /\r\n/g, '\n' )
			.replace( /[ \t]+\n/g, '\n' )
			.replace( /\n{3,}/g, '\n\n' )
			.trim();
	}

	function shorten( text ) {
		var words = String( text ).replace( /…$/, '' ).split( /\s+/ ).filter( Boolean );
		if ( words.length <= 1 ) {
			return '';
		}
		var keep = Math.max( 1, Math.floor( words.length * 0.8 ) );
		if ( keep >= words.length ) {
			keep = words.length - 1;
		}
		return words.slice( 0, keep ).join( ' ' ) + '…';
	}

	/**
	 * A network's default caption, shortened to fit it.
	 *
	 * @param {string} network   Network key.
	 * @param {string} template  Template.
	 * @param {Object} values    title, excerpt, link, site, hashtags, price.
	 * @param {string} mediaType 'image', 'video' or ''.
	 * @return {string} Caption.
	 */
	function defaultCaption( network, template, values, mediaType ) {
		var v = Object.assign( {}, values );
		if ( 'google' === network ) {
			v.link = '';
		}
		var max = limit( network, mediaType );
		var text = fill( template, v );
		[ 'excerpt', 'title' ].forEach( function ( field ) {
			while ( count( network, text ) > max && v[ field ] ) {
				v[ field ] = shorten( v[ field ] );
				text = fill( template, v );
			}
		} );
		return text;
	}

	window.rizamoCaptions = {
		count: count,
		limit: limit,
		plain: plain,
		excerpt: excerpt,
		fill: fill,
		defaultCaption: defaultCaption,
		networks: NETWORKS,
	};
} )( window );
