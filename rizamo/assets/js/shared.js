/**
 * Rizamo: caption rules shared by the block editor panel and the classic meta box.
 *
 * Counts a caption the way each network does and builds the default caption from a template, as the plugin's PHP
 * does (includes/class-rizamo-captions.php and class-rizamo-networks.php).
 */
( function ( window ) {
	'use strict';

	var __ = window.wp.i18n.__;
	var sprintf = window.wp.i18n.sprintf;
	var config = window.rizamoEditor || {};
	var NETWORKS = config.networks || {};
	var EMOJI = /\p{Extended_Pictographic}|\p{Emoji_Modifier}|\p{Regional_Indicator}|‍|️|⃣/u;
	var EXCERPT_WORDS = 55;
	var X_LINK_LENGTH = 23;
	// The links X finds, as class-rizamo-networks.php reads them: no lookbehind, which older browsers do not take.
	var X_LINKS = /(?:^|[^@A-Za-z0-9_.\-/])(https?:\/\/[^\s<>"]+|(?:[a-z0-9](?:[a-z0-9-]*[a-z0-9])?\.)+(?:(?:com|net|org|edu|gov|mil|int|info|biz|name|pro|app|dev|xyz|online|site|store|shop|tech|blog|news|live|link|page|club|top|art|design|agency|studio|media|cloud|email|io|ai|co|tv|me|ly|gg)(?![a-z0-9-])(?:\/[^\s<>"]*)?|[a-z]{2}\/[^\s<>"]+))/giu;
	var segmenter = window.Intl && window.Intl.Segmenter ? new window.Intl.Segmenter( undefined, { granularity: 'grapheme' } ) : null;

	function utf8Bytes( code ) {
		if ( code < 0x80 ) {
			return 1;
		}
		if ( code < 0x800 ) {
			return 2;
		}
		return code < 0x10000 ? 3 : 4;
	}

	// A text's characters as a person sees them: a flag, or an emoji with a skin tone, is one.
	function graphemes( text ) {
		return segmenter
			? Array.from( segmenter.segment( text ), function ( part ) {
				return part.segment;
			} )
			: Array.from( text );
	}

	function xLinks( text ) {
		return Array.from( text.matchAll( X_LINKS ), function ( match ) {
			return match[ 1 ].replace( /[).,!?;:'"]+$/, '' );
		} );
	}

	// X counts a link as 23, an emoji as 2, and a character as 1 in most scripts and 2 in the rest.
	function weighted( text ) {
		var rest = text.normalize( 'NFC' );
		var total = 0;
		xLinks( rest ).forEach( function ( link ) {
			// A function, so a "$&" in the address is not read as a pattern.
			rest = rest.replace( link, function () {
				return ' ';
			} );
			total += X_LINK_LENGTH - 1;
		} );
		graphemes( rest ).forEach( function ( seen ) {
			if ( EMOJI.test( seen ) ) {
				total += 2;
				return;
			}
			Array.from( seen ).forEach( function ( c ) {
				var code = c.codePointAt( 0 );
				var light = code <= 4351 || ( code >= 8192 && code <= 8205 ) || ( code >= 8208 && code <= 8223 ) || ( code >= 8242 && code <= 8247 );
				total += light ? 1 : 2;
			} );
		} );
		return total;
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
			case 'graphemes':
				return graphemes( text || '' ).length;
			case 'weighted':
				return weighted( text || '' );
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
		if ( 'image' === mediaType ) {
			return rules.limitImage;
		}
		return 'video' === mediaType ? rules.limitVideo : rules.limit;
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

	function dollars( usd ) {
		var cents = Math.round( usd * 1000 ) / 10;
		return '$' + usd.toFixed( cents === Math.round( cents ) ? 2 : 3 );
	}

	/**
	 * What a caption costs on X, in words. X charges more for an address written with http:// or https://.
	 *
	 * @param {string}      text   Caption.
	 * @param {Object|null} prices `post` and `link` in US dollars, or null when Rizamo did not say.
	 * @param {string}      type   'image' when the post has one: X also charges for its alt text.
	 * @return {string} The cost.
	 */
	function xCost( text, prices, type ) {
		if ( ! prices ) {
			return __( 'X charges for each post, more with a link. It is paid from your Rizamo balance.', 'rizamo' );
		}
		var linked = xLinks( text || '' ).some( function ( link ) {
			return /^https?:\/\//i.test( link );
		} );
		var cost = linked
			/* translators: %s: a price such as $0.23. */
			? sprintf( __( '%s from your Rizamo balance, as X charges more for a post with a link.', 'rizamo' ), dollars( prices.link ) )
			/* translators: %s: a price such as $0.018. */
			: sprintf( __( '%s from your Rizamo balance, as X charges for each post.', 'rizamo' ), dollars( prices.post ) );
		return 'image' === type ? cost + ' ' + __( 'Alt text on the image adds less than a cent.', 'rizamo' ) : cost;
	}

	window.rizamoCaptions = {
		xCost: xCost,
		count: count,
		limit: limit,
		plain: plain,
		excerpt: excerpt,
		fill: fill,
		defaultCaption: defaultCaption,
		networks: NETWORKS,
	};

	/* ---------- Discord, as includes/class-rizamo-discord.php ---------- */

	var DISCORD_TITLE = 100;
	var DISCORD_TAGS = 5;

	/**
	 * A text cut to a number of UTF-16 units, never in the middle of a character.
	 *
	 * @param {string} text  Text.
	 * @param {number} units Most units.
	 * @return {string} Text.
	 */
	function cutUnits( text, units ) {
		var out = '';
		Array.from( String( text || '' ) ).some( function ( c ) {
			if ( out.length + c.length > units ) {
				return true;
			}
			out += c;
			return false;
		} );
		return out;
	}

	/**
	 * A forum or media channel post's title: the post's title, else the caption's first line, else the site's name, up
	 * to 100 UTF-16 units.
	 *
	 * @param {string} title   The post's title, as plain text.
	 * @param {string} caption The caption.
	 * @param {string} site    The site's name.
	 * @return {string} Title.
	 */
	function discordTitle( title, caption, site ) {
		var text = String( title || '' ).trim();
		if ( ! text ) {
			text = String( caption || '' ).trim().split( /\r\n|[\n\v\f\r\x85\u2028\u2029]/ )[ 0 ].trim();
		}
		if ( ! text ) {
			text = String( site || '' ).trim();
		}
		return cutUnits( text, DISCORD_TITLE ).trim();
	}

	function isForum( kind ) {
		return 'forum' === kind || 'media' === kind;
	}

	function findChannel( channels, id ) {
		return ( channels || [] ).filter( function ( channel ) {
			return id && channel.id === id;
		} )[ 0 ] || null;
	}

	/**
	 * A channel's name in a list: #general, with its kind when it is not a text channel, and why Rizamo cannot post there.
	 *
	 * @param {Object} channel Channel, as the plugin's REST route gives it.
	 * @return {string} Label.
	 */
	function channelLabel( channel ) {
		var label = '#' + channel.name;
		if ( 'announcement' === channel.kind ) {
			/* translators: %s: a Discord channel's name, such as news. */
			label = sprintf( __( '#%s (announcements)', 'rizamo' ), channel.name );
		} else if ( 'forum' === channel.kind ) {
			/* translators: %s: a Discord channel's name, such as ideas. */
			label = sprintf( __( '#%s (forum)', 'rizamo' ), channel.name );
		} else if ( 'media' === channel.kind ) {
			/* translators: %s: a Discord channel's name, such as photos. */
			label = sprintf( __( '#%s (media)', 'rizamo' ), channel.name );
		}
		return ! channel.canPost && channel.problem ? label + ': ' + channel.problem : label;
	}

	/**
	 * Shows the note and tags of the channel picked in each `.rizamo-discord` picker the plugin's PHP prints (settings
	 * page, classic editor's box), and keeps each forum's tags to 5.
	 *
	 * @param {Document|Element} root Where the pickers are.
	 */
	function wire( root ) {
		Array.prototype.forEach.call( root.querySelectorAll( '.rizamo-discord' ), function ( box ) {
			var select = box.querySelector( 'select' );
			if ( ! select || box.getAttribute( 'data-wired' ) ) {
				return;
			}
			box.setAttribute( 'data-wired', '1' );
			function limitTags() {
				Array.prototype.forEach.call( box.querySelectorAll( '.rizamo-discord__tags' ), function ( group ) {
					var boxes = group.querySelectorAll( 'input[type="checkbox"]' );
					var on = Array.prototype.filter.call( boxes, function ( input ) {
						return input.checked;
					} ).length;
					Array.prototype.forEach.call( boxes, function ( input ) {
						input.disabled = ! input.checked && on >= DISCORD_TAGS;
					} );
				} );
			}
			function show() {
				var option = select.options[ select.selectedIndex ];
				var kind = option ? option.getAttribute( 'data-kind' ) : '';
				var note = box.querySelector( '.rizamo-discord__note' );
				if ( note ) {
					note.textContent = option ? option.getAttribute( 'data-note' ) || '' : '';
					note.hidden = ! note.textContent;
				}
				var title = box.querySelector( '.rizamo-discord__title' );
				if ( title ) {
					title.hidden = ! isForum( kind );
				}
				var gone = box.querySelector( '.rizamo-discord__gone' );
				if ( gone && select.value ) {
					gone.hidden = true;
				}
				Array.prototype.forEach.call( box.querySelectorAll( '.rizamo-discord__tags' ), function ( group ) {
					group.hidden = group.getAttribute( 'data-channel' ) !== select.value;
				} );
				limitTags();
			}
			select.addEventListener( 'change', show );
			box.addEventListener( 'change', function ( event ) {
				if ( event.target && 'checkbox' === event.target.type ) {
					limitTags();
				}
			} );
			show();
		} );
	}

	window.rizamoDiscord = {
		TAGS: DISCORD_TAGS,
		title: discordTitle,
		isForum: isForum,
		find: findChannel,
		label: channelLabel,
		wire: wire,
	};
} )( window );
