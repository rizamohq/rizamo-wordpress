/**
 * Rizamo: the "Share on social media" box of the classic editor and WooCommerce's product screen.
 */
( function ( $, wp, window ) {
	'use strict';

	var captions = window.rizamoCaptions;
	var discord = window.rizamoDiscord;
	var __ = wp.i18n.__;
	var sprintf = wp.i18n.sprintf;
	var PRIVACY_LABELS = {
		everyone: __( 'Everyone', 'rizamo' ),
		friends: __( 'Friends', 'rizamo' ),
		followers: __( 'Followers', 'rizamo' ),
		only_me: __( 'Only me', 'rizamo' ),
	};

	$( function () {
		var $box = $( '.rizamo-box' );
		if ( ! $box.length || ! captions ) {
			return;
		}
		var values = $box.data( 'values' ) || {};
		var template = String( $box.data( 'template' ) || '' );
		var mediaType = String( $box.data( 'mediaType' ) || '' );
		var xPrices = $box.data( 'xPrices' ) || null;
		var tiktokInfo = {};
		var $media = $box.find( 'input[name="rizamo[media]"]' );

		function selectedNetworks() {
			var found = {};
			$box.find( 'input[name="rizamo[accounts][]"]:checked' ).each( function () {
				found[ $( this ).data( 'network' ) ] = true;
			} );
			return found;
		}

		function currentValues() {
			var v = $.extend( {}, values );
			var $title = $( '#title' );
			if ( $title.length ) {
				v.title = captions.plain( $title.val() );
			}
			var $excerpt = $( '#excerpt' );
			if ( $excerpt.length && $excerpt.val() ) {
				v.excerpt = captions.excerpt( $excerpt.val(), '' );
			}
			var $link = $( '#sample-permalink a' );
			if ( $link.length && $link.attr( 'href' ) ) {
				v.link = $link.attr( 'href' );
			}
			return v;
		}

		function updateCaption( $caption ) {
			var network = $caption.data( 'network' );
			var $text = $caption.find( 'textarea' );
			var custom = '1' === $caption.find( '.rizamo-custom' ).val();
			if ( ! custom ) {
				$text.val( captions.defaultCaption( network, template, currentValues(), mediaType ) );
			}
			var used = captions.count( network, $text.val() );
			var max = captions.limit( network, mediaType );
			$caption
				.find( '.rizamo-count' )
				.text( used.toLocaleString() + ' / ' + max.toLocaleString() )
				.toggleClass( 'is-over', used > max );
			$caption.find( '.rizamo-reset' ).prop( 'hidden', ! custom );
			$caption.find( '.rizamo-cost' ).text( captions.xCost( $text.val(), xPrices, mediaType ) );
		}

		function update() {
			var networks = selectedNetworks();
			$box.find( '.rizamo-caption' ).each( function () {
				var $caption = $( this );
				$caption.prop( 'hidden', ! networks[ $caption.data( 'network' ) ] );
				updateCaption( $caption );
			} );
			$box.find( '.rizamo-network-box' ).each( function () {
				$( this ).prop( 'hidden', ! networks[ $( this ).data( 'network' ) ] );
			} );
			// Each Discord server's channel, while its account is ticked, and the title a forum's post takes.
			var ticked = {};
			$box.find( 'input[name="rizamo[accounts][]"]:checked' ).each( function () {
				ticked[ $( this ).val() ] = true;
			} );
			$box.find( '.rizamo-discord' ).each( function () {
				$( this ).prop( 'hidden', ! ticked[ String( $( this ).attr( 'data-account' ) ) ] );
			} );
			if ( discord ) {
				var v = currentValues();
				$box.find( '.rizamo-discord__title-text' ).text( discord.title( v.title, $box.find( '#rizamo-caption-discord' ).val(), v.site ) );
			}
			// An event or an offer has a title and dates; an offer its code, link and terms, and Google's own button.
			var kind = $box.find( '.rizamo-google__kind' ).val();
			$box.find( '.rizamo-google__dated' ).prop( 'hidden', 'event' !== kind && 'offer' !== kind );
			$box.find( '.rizamo-google__offer' ).prop( 'hidden', 'offer' !== kind );
			$box.find( '.rizamo-google__button' ).prop( 'hidden', 'offer' === kind );
			var when = $box.find( 'input[name="rizamo[when]"]:checked' ).val();
			$box.find( '.rizamo-at' ).prop( 'hidden', 'schedule' !== when );
			var tiktokPublish = 'publish' === $box.find( 'input[name="rizamo[tiktok][mode]"]:checked' ).val();
			$box.find( '.rizamo-tiktok__choices' ).prop( 'hidden', ! tiktokPublish );
			$box.find( '.rizamo-tiktok__privacy' ).prop( 'hidden', 'image' !== mediaType );
			$box.find( '.rizamo-tiktok__duet, .rizamo-tiktok__stitch, .rizamo-tiktok__ai' ).prop( 'hidden', 'video' !== mediaType );
			var media = parseInt( $media.val(), 10 ) || 0;
			$box.find( '.rizamo-media-featured' ).prop( 'hidden', 0 === media );
			$box.find( '.rizamo-media-none' ).prop( 'hidden', media < 0 );
			if ( tiktokPublish && networks.tiktok ) {
				loadTikTok();
			}
		}

		function loadTikTok() {
			var ids = [];
			$box.find( 'input[name="rizamo[accounts][]"]:checked' ).each( function () {
				if ( 'tiktok' === $( this ).data( 'network' ) ) {
					ids.push( $( this ).val() );
				}
			} );
			var missing = ids.filter( function ( id ) {
				return ! tiktokInfo[ id ];
			} );
			if ( ! missing.length ) {
				showTikTok( ids );
				return;
			}
			Promise.all(
				missing.map( function ( id ) {
					return wp.apiFetch( { path: '/rizamo/v1/tiktok/' + id } ).then( function ( info ) {
						tiktokInfo[ id ] = info;
					} );
				} )
			)
				.then( function () {
					showTikTok( ids );
				} )
				.catch( function ( e ) {
					$box.find( '.rizamo-tiktok__who' ).text( e && e.message ? e.message : __( 'Could not read the TikTok account.', 'rizamo' ) );
				} );
		}

		function showTikTok( ids ) {
			var infos = ids.map( function ( id ) {
				return tiktokInfo[ id ];
			} ).filter( Boolean );
			if ( ! infos.length ) {
				return;
			}
			$box.find( '.rizamo-tiktok__who' ).text(
				/* translators: %s: TikTok account names. */
				sprintf( __( 'Posting as %s', 'rizamo' ), infos.map( function ( info ) {
					return info.nickname ? info.nickname + ' (@' + info.username + ')' : '@' + info.username;
				} ).join( ', ' ) )
			);
			var levels = null;
			var off = { comments: false, duet: false, stitch: false };
			infos.forEach( function ( info ) {
				levels = null === levels ? info.privacyLevels.slice() : levels.filter( function ( level ) {
					return info.privacyLevels.indexOf( level ) !== -1;
				} );
				off.comments = off.comments || info.commentDisabled;
				off.duet = off.duet || info.duetDisabled;
				off.stitch = off.stitch || info.stitchDisabled;
			} );
			var $select = $box.find( 'select[name="rizamo[tiktok][privacy]"]' );
			var chosen = $select.val() || $select.data( 'value' ) || '';
			$select.find( 'option:not([value=""])' ).remove();
			( levels || [] ).forEach( function ( level ) {
				$select.append( $( '<option>' ).val( level ).text( PRIVACY_LABELS[ level ] || level ) );
			} );
			$select.val( ( levels || [] ).indexOf( chosen ) !== -1 ? chosen : '' );
			Object.keys( off ).forEach( function ( key ) {
				var $input = $box.find( 'input[name="rizamo[tiktok][' + key + ']"]' );
				if ( off[ key ] ) {
					$input.prop( { checked: false, disabled: true } );
				} else {
					$input.prop( 'disabled', false );
				}
			} );
		}

		// A person editing a caption keeps it; "Use the default" gives it back to the template.
		$box.on( 'input', '.rizamo-caption textarea', function () {
			var $caption = $( this ).closest( '.rizamo-caption' );
			$caption.find( '.rizamo-custom' ).val( '1' );
			updateCaption( $caption );
		} );
		$box.on( 'click', '.rizamo-reset', function () {
			var $caption = $( this ).closest( '.rizamo-caption' );
			$caption.find( '.rizamo-custom' ).val( '0' );
			updateCaption( $caption );
		} );
		$box.on( 'change', 'input, .rizamo-google__kind', update );
		$( '#title, #excerpt' ).on( 'input', update );
		if ( discord ) {
			discord.wire( $box[ 0 ] );
		}

		// The image or video.
		var frame = null;
		function setMedia( id, type, label, thumb ) {
			$media.val( id );
			mediaType = type;
			var $preview = $box.find( '.rizamo-media' ).empty();
			if ( thumb ) {
				$preview.append( $( '<img>' ).attr( { src: thumb, alt: '' } ).addClass( 'rizamo-media__thumb' ) );
			} else if ( 'video' === type ) {
				$preview.append( $( '<span>' ).addClass( 'rizamo-media__video dashicons dashicons-video-alt3' ).attr( 'aria-hidden', 'true' ) );
			}
			$preview.append( $( '<span>' ).addClass( 'rizamo-media__label' ).text( label ) );
			update();
		}
		$box.on( 'click', '.rizamo-media-choose', function ( event ) {
			event.preventDefault();
			if ( ! frame ) {
				frame = wp.media( {
					title: __( 'Image or video to post', 'rizamo' ),
					library: { type: [ 'image', 'video' ] },
					button: { text: __( 'Use this file', 'rizamo' ) },
					multiple: false,
				} );
				frame.on( 'select', function () {
					var file = frame.state().get( 'selection' ).first().toJSON();
					var thumb = file.sizes && file.sizes.thumbnail ? file.sizes.thumbnail.url : 'image' === file.type ? file.url : '';
					setMedia( file.id, file.type, file.title || file.filename, thumb );
				} );
			}
			frame.open();
		} );
		$box.on( 'click', '.rizamo-media-featured', function () {
			var hasFeatured = parseInt( $( '#_thumbnail_id' ).val(), 10 ) > 0;
			var $img = $( '#postimagediv img' ).first();
			setMedia(
				0,
				hasFeatured ? 'image' : '',
				hasFeatured ? __( 'The featured image', 'rizamo' ) : __( 'The featured image (none set yet)', 'rizamo' ),
				hasFeatured && $img.length ? $img.attr( 'src' ) : ''
			);
		} );
		$box.on( 'click', '.rizamo-media-none', function () {
			setMedia( -1, '', __( 'No image or video', 'rizamo' ), '' );
		} );

		// Status of the shares already sent.
		function renderShares( shares ) {
			var $status = $box.find( '.rizamo-status' );
			$status.find( '.rizamo-share' ).remove();
			var $button = $status.find( '.rizamo-refresh' );
			shares.slice( 0, 3 ).forEach( function ( share ) {
				var $share = $( '<div>' ).addClass( 'rizamo-share' ).append( $( '<p>' ).addClass( 'rizamo-share__date' ).text( share.date ) );
				var $list = $( '<ul>' ).appendTo( $share );
				share.targets.forEach( function ( target ) {
					var $item = $( '<li>' ).appendTo( $list );
					$item.append( $( '<span>' ).addClass( 'rizamo-dot is-' + target.tone ).attr( 'aria-hidden', 'true' ) );
					$item.append( $( '<span>' ).addClass( 'rizamo-status__who' ).text( target.networkName + ' ' + target.handle ), ' ' );
					$item.append( $( '<span>' ).addClass( 'rizamo-status__label' ).text( target.label ) );
					var href = target.url || target.rizamoUrl;
					if ( href ) {
						$item.append( ' ', $( '<a>' ).attr( { href: href, target: '_blank', rel: 'noopener noreferrer' } ).text( target.url ? __( 'View', 'rizamo' ) : __( 'Open in Rizamo', 'rizamo' ) ) );
					}
					if ( null !== target.clicks && undefined !== target.clicks ) {
						/* translators: %d: number of clicks on the short link. */
						$item.append( ' ', $( '<span>' ).addClass( 'rizamo-status__clicks' ).text( sprintf( __( '%d clicks', 'rizamo' ), target.clicks ) ) );
					}
					if ( target.detail ) {
						$item.append( $( '<span>' ).addClass( 'rizamo-status__detail' ).text( target.detail ) );
					}
				} );
				if ( $button.length ) {
					$share.insertBefore( $button );
				} else {
					$status.append( $share );
				}
			} );
		}

		$box.on( 'click', '.rizamo-refresh', function () {
			var $button = $( this ).prop( 'disabled', true );
			wp.apiFetch( { path: '/rizamo/v1/shares/' + $box.data( 'post' ) + '?refresh=1' } )
				.then( renderShares )
				.catch( function () {} )
				.then( function () {
					$button.prop( 'disabled', false );
				} );
		} );

		update();
	} );
} )( window.jQuery, window.wp, window );
