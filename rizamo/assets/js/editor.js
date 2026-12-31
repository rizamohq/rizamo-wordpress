/**
 * Rizamo: the "Share on social media" panel of the block editor.
 *
 * Plain JavaScript on WordPress's own packages (no build step). The post's choices are saved in the `_rizamo` post
 * meta, as JSON, with the post.
 */
( function ( wp, window ) {
	'use strict';

	if ( ! wp || ! wp.plugins || ! wp.element || ! wp.data || ! window.rizamoCaptions ) {
		return;
	}

	var el = wp.element.createElement;
	var Fragment = wp.element.Fragment;
	var useState = wp.element.useState;
	var useEffect = wp.element.useEffect;
	var useRef = wp.element.useRef;
	var __ = wp.i18n.__;
	var sprintf = wp.i18n.sprintf;
	var useSelect = wp.data.useSelect;
	var useDispatch = wp.data.useDispatch;
	var apiFetch = wp.apiFetch;
	var c = wp.components;
	var editorPackage = wp.editor || {};
	var editPostPackage = wp.editPost || {};
	var DocumentPanel = editorPackage.PluginDocumentSettingPanel || editPostPackage.PluginDocumentSettingPanel;
	var PrePublishPanel = editorPackage.PluginPrePublishPanel || editPostPackage.PluginPrePublishPanel;
	var blockEditor = wp.blockEditor || {};
	var MediaUpload = blockEditor.MediaUpload;
	var MediaUploadCheck = blockEditor.MediaUploadCheck;
	var captions = window.rizamoCaptions;
	var discord = window.rizamoDiscord;
	var NETWORKS = captions.networks;
	var NETWORK_ORDER = Object.keys( NETWORKS );
	var META = '_rizamo';

	if ( ! DocumentPanel ) {
		return;
	}

	/* ---------- Settings ---------- */

	function parseOwn( raw ) {
		if ( ! raw ) {
			return {};
		}
		try {
			var value = JSON.parse( raw );
			return value && 'object' === typeof value ? value : {};
		} catch ( e ) {
			return {};
		}
	}

	function merged( defaults, own ) {
		var out = Object.assign( {}, defaults, own );
		[ 'tiktok', 'youtube', 'google' ].forEach( function ( group ) {
			out[ group ] = Object.assign( {}, defaults[ group ] || {}, own[ group ] || {} );
		} );
		out.captions = Object.assign( {}, own.captions || {} );
		out.accounts = Array.isArray( out.accounts ) ? out.accounts : [];
		// Discord's channel by account: the post's own over the one in the settings.
		out.discord = Object.assign( {}, defaults.discord || {}, own.discord || {} );
		return out;
	}

	function selectedNetworks( settings, accounts ) {
		var found = {};
		accounts.forEach( function ( account ) {
			if ( settings.accounts.indexOf( account.id ) !== -1 ) {
				found[ account.network ] = true;
			}
		} );
		return NETWORK_ORDER.filter( function ( key ) {
			return found[ key ];
		} );
	}

	/* ---------- Data from the editor ---------- */

	// Each select returns a plain value or a stored object, so the panel renders again only when one changes.
	function useEditor( name, arg ) {
		return useSelect( function ( select ) {
			var editor = select( 'core/editor' );
			return undefined === arg ? editor[ name ]() : editor[ name ]( arg );
		}, [ name, arg ] );
	}

	function usePost() {
		var id = useEditor( 'getCurrentPostId' );
		var title = useEditor( 'getEditedPostAttribute', 'title' ) || '';
		var excerptText = useEditor( 'getEditedPostAttribute', 'excerpt' ) || '';
		var link = useEditor( 'getPermalink' ) || '';
		var published = useEditor( 'isCurrentPostPublished' );
		var dirty = useEditor( 'isEditedPostDirty' );
		var featuredId = useEditor( 'getEditedPostAttribute', 'featured_media' ) || 0;
		var meta = useEditor( 'getEditedPostAttribute', 'meta' ) || {};
		// The start of the content, only when there is no excerpt: serializing the blocks costs time.
		var excerpt = useSelect(
			function ( select ) {
				if ( captions.plain( excerptText ) ) {
					return captions.excerpt( excerptText, '' );
				}
				return captions.excerpt( '', select( 'core/editor' ).getEditedPostContent() );
			},
			[ excerptText ]
		);
		var own = parseOwn( meta[ META ] );
		var mediaId = own.media || 0;
		var chosenId = mediaId > 0 ? mediaId : featuredId;
		var media = useSelect(
			function ( select ) {
				return chosenId > 0 && mediaId >= 0 ? select( 'core' ).getEntityRecord( 'postType', 'attachment', chosenId ) : null;
			},
			[ chosenId, mediaId ]
		);
		return {
			id: id,
			title: title,
			excerpt: excerpt,
			link: link,
			published: published,
			dirty: dirty,
			meta: meta,
			own: own,
			media: media || null,
		};
	}

	function mediaType( media ) {
		if ( ! media ) {
			return '';
		}
		var mime = media.mime_type || '';
		if ( 0 === mime.indexOf( 'video/' ) ) {
			return 'video';
		}
		return 0 === mime.indexOf( 'image/' ) ? 'image' : '';
	}

	/* ---------- Discord's channels ---------- */

	// Each account's channels, read once for the panel and the pre-publish check, again on "Try again".
	var discordLoads = {};

	function loadDiscord( id, fresh ) {
		if ( fresh || ! discordLoads[ id ] ) {
			discordLoads[ id ] = apiFetch( { path: '/rizamo/v1/discord/' + id + ( fresh ? '?fresh=1' : '' ) } ).then(
				function ( answer ) {
					return { items: answer && Array.isArray( answer.items ) ? answer.items : [] };
				},
				function ( e ) {
					return { error: e && e.message ? e.message : __( 'Could not read the Discord channels.', 'rizamo' ) };
				}
			);
		}
		return discordLoads[ id ];
	}

	function discordIds( settings, accounts ) {
		return settings
			? accounts.filter( function ( a ) {
				return 'discord' === a.network && a.live && settings.accounts.indexOf( a.id ) !== -1;
			} ).map( function ( a ) {
				return a.id;
			} )
			: [];
	}

	// The channels of the ticked Discord accounts, by account: `items`, or `error`, or nothing while they load.
	function useDiscord( ids ) {
		var key = ids.join( ',' );
		var infoState = useState( {} );
		var infos = infoState[ 0 ];
		var setInfos = infoState[ 1 ];
		var roundState = useState( 0 );
		var round = roundState[ 0 ];
		var setRound = roundState[ 1 ];
		useEffect( function () {
			var live = true;
			ids.forEach( function ( id ) {
				loadDiscord( id ).then( function ( info ) {
					if ( live ) {
						setInfos( function ( before ) {
							var next = Object.assign( {}, before );
							next[ id ] = info;
							return next;
						} );
					}
				} );
			} );
			return function () {
				live = false;
			};
		}, [ key, round ] );
		return {
			infos: infos,
			retry: function ( id ) {
				loadDiscord( id, true );
				setInfos( function ( before ) {
					var next = Object.assign( {}, before );
					delete next[ id ];
					return next;
				} );
				setRound( round + 1 );
			},
		};
	}

	// What stops each ticked Discord account's post, as the publisher would say it.
	function discordProblems( settings, accounts, infos, type ) {
		var list = [];
		accounts.forEach( function ( account ) {
			if ( 'discord' !== account.network || ! account.live || settings.accounts.indexOf( account.id ) === -1 ) {
				return;
			}
			var who = account.networkName + ' ' + account.handle;
			var choice = settings.discord[ account.id ];
			if ( ! choice || ! choice.channel ) {
				/* translators: %s: a Discord server, such as "Discord Lumen". */
				list.push( sprintf( __( '%s: pick a channel, or the post is not sent there.', 'rizamo' ), who ) );
				return;
			}
			var info = infos ? infos[ account.id ] : null;
			if ( ! info || ! info.items ) {
				return;
			}
			var channel = discord.find( info.items, choice.channel );
			if ( ! channel ) {
				/* translators: %s: a Discord server, such as "Discord Lumen". */
				list.push( sprintf( __( '%s: the channel picked is no longer in the server. Pick another.', 'rizamo' ), who ) );
				return;
			}
			if ( ! channel.canPost ) {
				list.push( who + ': #' + channel.name + ': ' + ( channel.problem || __( 'Rizamo cannot post there.', 'rizamo' ) ) );
				return;
			}
			if ( ! discord.isForum( channel.kind ) ) {
				return;
			}
			var known = channel.tags.map( function ( tag ) {
				return tag.id;
			} );
			var tags = ( choice.tags || [] ).filter( function ( id ) {
				return known.indexOf( id ) !== -1;
			} );
			if ( channel.requiresTag && ! tags.length ) {
				/* translators: 1: a Discord server, such as "Discord Lumen", 2: a channel's name, such as ideas. */
				list.push( sprintf( __( '%1$s: #%2$s asks every post for a tag. Pick one.', 'rizamo' ), who, channel.name ) );
			}
			if ( 'media' === channel.kind && ! type ) {
				/* translators: 1: a Discord server, such as "Discord Lumen", 2: a channel's name, such as photos. */
				list.push( sprintf( __( '%1$s: #%2$s is a media channel: the post needs an image or a video.', 'rizamo' ), who, channel.name ) );
			}
		} );
		return list;
	}

	/* ---------- Problems before publishing ---------- */

	function problems( settings, networks, type, values, template, data, discordInfos ) {
		var list = [];
		if ( ! settings.enabled || ! settings.accounts.length ) {
			return list;
		}
		networks.forEach( function ( network ) {
			var rules = NETWORKS[ network ];
			if ( 'required' === rules.media && ! type ) {
				/* translators: %s: a social network, such as Instagram. */
				list.push( sprintf( __( '%s needs an image or a video.', 'rizamo' ), rules.name ) );
			}
			if ( 'video' === rules.media && 'video' !== type ) {
				/* translators: %s: a social network, such as YouTube. */
				list.push( sprintf( __( '%s needs a video. Choose one under Image or video.', 'rizamo' ), rules.name ) );
			}
			var text = captionFor( network, settings, values, template, type );
			var over = captions.count( network, text ) - captions.limit( network, type );
			if ( over > 0 ) {
				/* translators: 1: a social network, 2: how many characters too many. */
				list.push( sprintf( __( 'The %1$s caption is %2$d characters too long.', 'rizamo' ), rules.name, over ) );
			}
		} );
		if ( networks.indexOf( 'youtube' ) !== -1 && ! settings.youtube.kids && 'draft' !== settings.when ) {
			list.push( __( 'Say whether the video is made for kids, or YouTube stays a draft in Rizamo.', 'rizamo' ) );
		}
		if ( networks.indexOf( 'google' ) !== -1 && 'update' !== settings.google.kind ) {
			// Both times are in the site's time zone, written alike, so they compare as text.
			var starts = settings.google.start || ( 'schedule' === settings.when ? settings.at : '' );
			if ( ! settings.google.end ) {
				if ( 'draft' !== settings.when ) {
					list.push( __( 'Say when the event or offer on Google ends, or it stays a draft in Rizamo.', 'rizamo' ) );
				}
			} else if ( starts && settings.google.end <= starts ) {
				list.push( __( 'The event or offer on Google ends before it starts.', 'rizamo' ) );
			} else if ( 'schedule' === settings.when && settings.at && settings.google.end <= settings.at ) {
				list.push( __( 'The event or offer on Google ends before the post goes out.', 'rizamo' ) );
			}
		}
		if ( networks.indexOf( 'tiktok' ) !== -1 && 'publish' === settings.tiktok.mode && ! settings.tiktok.consent ) {
			list.push( __( 'Answer TikTok\'s questions, or the post goes to the TikTok app as a draft.', 'rizamo' ) );
		}
		if ( 'schedule' === settings.when ) {
			if ( ! settings.at ) {
				list.push( __( 'Pick the time to post, or it is saved as a draft in Rizamo.', 'rizamo' ) );
			}
		}
		if ( data && data.accounts ) {
			data.accounts.forEach( function ( account ) {
				if ( settings.accounts.indexOf( account.id ) !== -1 && account.problem ) {
					list.push( account.networkName + ' ' + account.handle + ': ' + account.problem );
				}
			} );
			list = list.concat( discordProblems( settings, data.accounts, discordInfos, type ) );
		}
		return list;
	}

	function captionFor( network, settings, values, template, type ) {
		if ( typeof settings.captions[ network ] === 'string' && settings.captions[ network ].trim() ) {
			return settings.captions[ network ];
		}
		return captions.defaultCaption( network, template, values, type );
	}

	/* ---------- Pieces ---------- */

	function Dot( props ) {
		return el( 'span', { className: 'rizamo-dot is-' + props.tone, 'aria-hidden': 'true' } );
	}

	function ShareStatus( props ) {
		var shares = props.shares;
		if ( ! shares || ! shares.length ) {
			return null;
		}
		return el(
			'div',
			{ className: 'rizamo-status' },
			shares.slice( 0, 3 ).map( function ( share ) {
				return el(
					'div',
					{ key: share.id, className: 'rizamo-share' },
					el( 'p', { className: 'rizamo-share__date' }, share.date ),
					el(
						'ul',
						null,
						share.targets.map( function ( target ) {
							return el(
								'li',
								{ key: target.accountId },
								el( Dot, { tone: target.tone } ),
								el( 'span', { className: 'rizamo-status__who' }, target.networkName + ' ' + target.handle ),
								el( 'span', { className: 'rizamo-status__label' }, target.label ),
								target.url ? el( c.ExternalLink, { href: target.url }, __( 'View', 'rizamo' ) ) : null,
								target.rizamoUrl && ! target.url ? el( c.ExternalLink, { href: target.rizamoUrl }, __( 'Open in Rizamo', 'rizamo' ) ) : null,
								null !== target.clicks && undefined !== target.clicks
									? el(
										'span',
										{ className: 'rizamo-status__clicks' },
										/* translators: %d: number of clicks on the short link. */
										sprintf( __( '%d clicks', 'rizamo' ), target.clicks )
									)
									: null,
								target.detail ? el( 'span', { className: 'rizamo-status__detail' }, target.detail ) : null
							);
						} )
					)
				);
			} ),
			el( c.Button, { variant: 'link', onClick: props.onRefresh, disabled: props.busy }, __( 'Check again', 'rizamo' ) )
		);
	}

	function MediaChooser( props ) {
		var media = props.media;
		var setting = props.setting;
		var label;
		if ( setting < 0 ) {
			label = __( 'No image or video', 'rizamo' );
		} else if ( 0 === setting ) {
			label = media ? __( 'The featured image', 'rizamo' ) : __( 'The featured image (none set yet)', 'rizamo' );
		} else {
			label = media && media.title && media.title.rendered ? captions.plain( media.title.rendered ) : __( 'A file from the media library', 'rizamo' );
		}
		var thumb = null;
		if ( media && setting >= 0 ) {
			var sizes = media.media_details && media.media_details.sizes ? media.media_details.sizes : {};
			var src = sizes.thumbnail ? sizes.thumbnail.source_url : media.source_url;
			thumb = 0 === ( media.mime_type || '' ).indexOf( 'image/' ) ? el( 'img', { src: src, alt: '', className: 'rizamo-media__thumb' } ) : el( 'span', { className: 'rizamo-media__video dashicons dashicons-video-alt3', 'aria-hidden': 'true' } );
		}
		return el(
			c.BaseControl,
			{ label: __( 'Image or video', 'rizamo' ), id: 'rizamo-media', __nextHasNoMarginBottom: true },
			el( 'div', { className: 'rizamo-media' }, thumb, el( 'span', null, label ) ),
			el(
				'div',
				{ className: 'rizamo-media__buttons' },
				MediaUpload && MediaUploadCheck
					? el(
						MediaUploadCheck,
						null,
						el( MediaUpload, {
							allowedTypes: [ 'image', 'video' ],
							value: setting > 0 ? setting : undefined,
							onSelect: function ( item ) {
								props.onChange( item && item.id ? item.id : 0 );
							},
							render: function ( open ) {
								return el( c.Button, { variant: 'secondary', size: 'small', onClick: open.open }, __( 'Choose another', 'rizamo' ) );
							},
						} )
					)
					: null,
				0 !== setting ? el( c.Button, { variant: 'link', onClick: function () { props.onChange( 0 ); } }, __( 'Use the featured image', 'rizamo' ) ) : null,
				setting >= 0 ? el( c.Button, { variant: 'link', isDestructive: true, onClick: function () { props.onChange( -1 ); } }, __( 'No image', 'rizamo' ) ) : null
			)
		);
	}

	function CaptionBox( props ) {
		var network = props.network;
		var rules = NETWORKS[ network ];
		var custom = typeof props.custom === 'string' && props.custom.trim() !== '';
		var value = custom ? props.custom : props.fallback;
		var used = captions.count( network, value );
		var max = captions.limit( network, props.type );
		return el(
			'div',
			{ className: 'rizamo-caption' },
			el( c.TextareaControl, {
				/* translators: %s: a social network, such as Instagram. */
				label: sprintf( __( '%s caption', 'rizamo' ), rules.name ),
				value: value,
				rows: 6,
				onChange: props.onChange,
				__nextHasNoMarginBottom: true,
			} ),
			el(
				'div',
				{ className: 'rizamo-caption__meta' },
				el(
					'span',
					{ className: 'rizamo-count' + ( used > max ? ' is-over' : '' ) },
					used.toLocaleString() + ' / ' + max.toLocaleString()
				),
				custom
					? el( c.Button, { variant: 'link', onClick: function () { props.onChange( '' ); } }, __( 'Use the default', 'rizamo' ) )
					: el( 'span', { className: 'rizamo-caption__hint' }, __( 'From the title, excerpt and link', 'rizamo' ) )
			),
			'google' === network ? el( 'p', { className: 'rizamo-help' }, __( 'No phone number or email in the text: Google may remove the post. The link goes on the button.', 'rizamo' ) ) : null,
			'instagram' === network ? el( 'p', { className: 'rizamo-help' }, __( 'Links in Instagram captions cannot be clicked.', 'rizamo' ) ) : null,
			'x' === network ? el( 'p', { className: 'rizamo-help' }, captions.xCost( value, props.xPrices, props.type ) ) : null
		);
	}

	var PRIVACY_LABELS = {
		everyone: __( 'Everyone', 'rizamo' ),
		friends: __( 'Friends', 'rizamo' ),
		followers: __( 'Followers', 'rizamo' ),
		only_me: __( 'Only me', 'rizamo' ),
	};

	function TikTokChoices( props ) {
		var settings = props.settings.tiktok;
		var type = props.type;
		var info = props.info;
		var set = function ( changes ) {
			props.onChange( Object.assign( {}, settings, changes ) );
		};
		var children = [
			el( c.RadioControl, {
				key: 'mode',
				label: __( 'TikTok', 'rizamo' ),
				selected: settings.mode,
				options: [
					{ label: __( 'Send to the TikTok app as a draft. You finish it there.', 'rizamo' ), value: 'draft' },
					{ label: __( 'Post it on TikTok from here', 'rizamo' ), value: 'publish' },
				],
				onChange: function ( mode ) {
					set( { mode: mode } );
				},
			} ),
		];
		if ( 'publish' !== settings.mode ) {
			return el( 'div', { className: 'rizamo-network-box' }, children );
		}
		if ( ! info ) {
			children.push( el( c.Spinner, { key: 'wait' } ) );
			return el( 'div', { className: 'rizamo-network-box' }, children );
		}
		if ( info.error ) {
			children.push( el( c.Notice, { key: 'error', status: 'error', isDismissible: false }, info.error ) );
			return el( 'div', { className: 'rizamo-network-box' }, children );
		}
		var accounts = info.accounts || [];
		var levels = null;
		var commentsOff = false;
		var duetOff = false;
		var stitchOff = false;
		accounts.forEach( function ( account ) {
			levels = null === levels ? account.privacyLevels.slice() : levels.filter( function ( level ) {
				return account.privacyLevels.indexOf( level ) !== -1;
			} );
			commentsOff = commentsOff || account.commentDisabled;
			duetOff = duetOff || account.duetDisabled;
			stitchOff = stitchOff || account.stitchDisabled;
		} );
		children.push(
			el(
				'p',
				{ key: 'who', className: 'rizamo-help' },
				/* translators: %s: TikTok account names. */
				sprintf( __( 'Posting as %s', 'rizamo' ), accounts.map( function ( a ) {
					return a.nickname ? a.nickname + ' (@' + a.username + ')' : '@' + a.username;
				} ).join( ', ' ) )
			)
		);
		if ( 'image' === type ) {
			children.push(
				el( c.SelectControl, {
					key: 'privacy',
					label: __( 'Who can see it', 'rizamo' ),
					value: settings.privacy,
					options: [ { label: __( 'Choose', 'rizamo' ), value: '' } ].concat(
						( levels || [] ).map( function ( level ) {
							return {
								label: PRIVACY_LABELS[ level ] || level,
								value: level,
								disabled: 'only_me' === level && settings.branded,
							};
						} )
					),
					onChange: function ( value ) {
						set( { privacy: value } );
					},
					__nextHasNoMarginBottom: true,
				} )
			);
		}
		children.push(
			el( c.CheckboxControl, {
				key: 'comments',
				label: __( 'Allow comments', 'rizamo' ),
				checked: settings.comments && ! commentsOff,
				disabled: commentsOff,
				help: commentsOff ? __( 'Comments are off on this account.', 'rizamo' ) : undefined,
				onChange: function ( value ) {
					set( { comments: value } );
				},
			} )
		);
		if ( 'video' === type ) {
			children.push(
				el( c.CheckboxControl, {
					key: 'duet',
					label: __( 'Allow Duet', 'rizamo' ),
					checked: settings.duet && ! duetOff,
					disabled: duetOff,
					onChange: function ( value ) {
						set( { duet: value } );
					},
				} ),
				el( c.CheckboxControl, {
					key: 'stitch',
					label: __( 'Allow Stitch', 'rizamo' ),
					checked: settings.stitch && ! stitchOff,
					disabled: stitchOff,
					onChange: function ( value ) {
						set( { stitch: value } );
					},
				} ),
				el( c.CheckboxControl, {
					key: 'ai',
					label: __( 'Made with AI', 'rizamo' ),
					checked: settings.ai,
					onChange: function ( value ) {
						set( { ai: value } );
					},
				} )
			);
		}
		children.push(
			el( c.CheckboxControl, {
				key: 'brand',
				label: __( 'Promotes my own business', 'rizamo' ),
				help: settings.brand ? __( 'TikTok labels it "Promotional content".', 'rizamo' ) : undefined,
				checked: settings.brand,
				onChange: function ( value ) {
					set( { brand: value } );
				},
			} ),
			el( c.CheckboxControl, {
				key: 'branded',
				label: __( 'Paid partnership with another brand', 'rizamo' ),
				help: settings.branded ? __( 'TikTok labels it "Paid partnership". It cannot be private.', 'rizamo' ) : undefined,
				checked: settings.branded,
				onChange: function ( value ) {
					set( { branded: value, privacy: value && 'only_me' === settings.privacy ? '' : settings.privacy } );
				},
			} ),
			el( c.CheckboxControl, {
				key: 'consent',
				label: settings.branded
					? __( 'I agree to TikTok\'s Music Usage Confirmation and Branded Content Policy.', 'rizamo' )
					: __( 'I agree to TikTok\'s Music Usage Confirmation.', 'rizamo' ),
				checked: settings.consent,
				onChange: function ( value ) {
					set( { consent: value } );
				},
			} ),
			el(
				'p',
				{ key: 'links', className: 'rizamo-help' },
				el( c.ExternalLink, { href: 'https://www.tiktok.com/legal/page/global/music-usage-confirmation/en' }, __( 'Music Usage Confirmation', 'rizamo' ) ),
				settings.branded ? ' ' : null,
				settings.branded ? el( c.ExternalLink, { href: 'https://www.tiktok.com/legal/page/global/bc-policy/en' }, __( 'Branded Content Policy', 'rizamo' ) ) : null
			),
			el( 'p', { key: 'later', className: 'rizamo-help' }, __( 'TikTok can take a few minutes to show the post on the account.', 'rizamo' ) )
		);
		return el( 'div', { className: 'rizamo-network-box' }, children );
	}

	function YouTubeChoices( props ) {
		var settings = props.settings.youtube;
		var set = function ( changes ) {
			props.onChange( Object.assign( {}, settings, changes ) );
		};
		return el(
			'div',
			{ className: 'rizamo-network-box' },
			el( c.RadioControl, {
				label: __( 'YouTube: is the video made for kids?', 'rizamo' ),
				help: __( 'YouTube asks every video. Made for kids turns off comments on it.', 'rizamo' ),
				selected: settings.kids,
				options: [
					{ label: __( 'Yes, it is made for kids', 'rizamo' ), value: 'yes' },
					{ label: __( 'No, it is not made for kids', 'rizamo' ), value: 'no' },
				],
				onChange: function ( value ) {
					set( { kids: value } );
				},
			} ),
			el( c.SelectControl, {
				label: __( 'Who can watch it', 'rizamo' ),
				value: settings.privacy,
				options: [
					{ label: __( 'Everyone (public)', 'rizamo' ), value: 'public' },
					{ label: __( 'People with the link (unlisted)', 'rizamo' ), value: 'unlisted' },
					{ label: __( 'Only me (private)', 'rizamo' ), value: 'private' },
				],
				onChange: function ( value ) {
					set( { privacy: value } );
				},
				__nextHasNoMarginBottom: true,
			} )
		);
	}

	function GoogleChoices( props ) {
		var google = props.google;
		var limits = props.limits || {};
		var dated = 'event' === google.kind || 'offer' === google.kind;
		var offer = 'offer' === google.kind;
		var set = function ( key ) {
			return function ( value ) {
				var changes = {};
				changes[ key ] = value;
				props.onChange( Object.assign( {}, google, changes ) );
			};
		};
		var field = function ( key, label, more ) {
			return el( c.TextControl, Object.assign( {
				key: key,
				label: label,
				value: google[ key ] || '',
				onChange: set( key ),
				__nextHasNoMarginBottom: true,
			}, more || {} ) );
		};
		return el(
			'div',
			{ className: 'rizamo-network-box rizamo-google' },
			el( c.SelectControl, {
				label: __( 'On Google, post it as', 'rizamo' ),
				value: google.kind,
				options: [
					{ label: __( 'An update', 'rizamo' ), value: 'update' },
					{ label: __( 'An event', 'rizamo' ), value: 'event' },
					{ label: __( 'An offer', 'rizamo' ), value: 'offer' },
				],
				onChange: set( 'kind' ),
				__nextHasNoMarginBottom: true,
			} ),
			dated && field( 'title', __( 'Title on Google', 'rizamo' ), { maxLength: limits.title, placeholder: props.title, help: __( 'Leave it empty to use this title.', 'rizamo' ) } ),
			dated && field( 'start', __( 'Starts', 'rizamo' ), { type: 'datetime-local', help: __( 'Leave it empty to start when it is posted.', 'rizamo' ) } ),
			dated && field( 'end', __( 'Ends', 'rizamo' ), {
				type: 'datetime-local',
				/* translators: %s: the site's time zone, such as Europe/Lisbon. */
				help: sprintf( __( 'In the site\'s time zone (%s).', 'rizamo' ), props.timezone ),
			} ),
			offer && field( 'coupon', __( 'Coupon code (optional)', 'rizamo' ), { maxLength: limits.coupon } ),
			offer && field( 'redeem', __( 'Link to redeem it', 'rizamo' ), { type: 'url', placeholder: props.link, help: __( 'Leave it empty to use this page.', 'rizamo' ) } ),
			offer && el( c.TextareaControl, {
				label: __( 'Terms (optional)', 'rizamo' ),
				rows: 2,
				maxLength: limits.terms,
				value: google.terms || '',
				onChange: set( 'terms' ),
				__nextHasNoMarginBottom: true,
			} ),
			! offer && el( c.SelectControl, {
				label: __( 'Button on Google', 'rizamo' ),
				value: google.button,
				options: GOOGLE_BUTTONS,
				onChange: set( 'button' ),
				__nextHasNoMarginBottom: true,
			} )
		);
	}

	function DiscordChoices( props ) {
		var account = props.account;
		var choice = props.choice || { channel: '', tags: [] };
		var info = props.info;
		/* translators: %s: a Discord server's name. */
		var label = sprintf( __( 'Discord channel for %s', 'rizamo' ), account.handle );
		if ( ! info ) {
			return el( 'div', { className: 'rizamo-network-box' }, el( c.BaseControl, { label: label, id: 'rizamo-discord-' + account.id, __nextHasNoMarginBottom: true }, el( c.Spinner ) ) );
		}
		if ( info.error ) {
			return el(
				'div',
				{ className: 'rizamo-network-box' },
				el(
					c.BaseControl,
					{ label: label, id: 'rizamo-discord-' + account.id, __nextHasNoMarginBottom: true },
					el(
						c.Notice,
						{ status: 'error', isDismissible: false },
						info.error,
						' ',
						el( c.Button, { variant: 'link', onClick: props.onRetry }, __( 'Try again', 'rizamo' ) )
					)
				)
			);
		}
		var channel = discord.find( info.items, choice.channel );
		var forum = channel && discord.isForum( channel.kind );
		var known = forum
			? channel.tags.map( function ( tag ) {
				return tag.id;
			} )
			: [];
		var tags = ( choice.tags || [] ).filter( function ( id ) {
			return known.indexOf( id ) !== -1;
		} );

		// Discord lists a category's channels together: each run of one category is a group.
		var groups = [];
		info.items.forEach( function ( item ) {
			var last = groups[ groups.length - 1 ];
			if ( ! last || last.category !== item.category ) {
				last = { category: item.category, items: [] };
				groups.push( last );
			}
			last.items.push( item );
		} );
		var options = [];
		if ( ! channel ) {
			options.push( el( 'option', { key: 'none', value: '' }, __( 'Pick a channel', 'rizamo' ) ) );
		}
		groups.forEach( function ( group, index ) {
			var items = group.items.map( function ( item ) {
				return el( 'option', { key: item.id, value: item.id, disabled: ! item.canPost }, discord.label( item ) );
			} );
			options.push( group.category ? el( 'optgroup', { key: 'group-' + index, label: group.category }, items ) : items );
		} );

		var help;
		if ( choice.channel && ! channel ) {
			help = __( 'The channel picked before is no longer in the server. Pick another.', 'rizamo' );
		} else if ( channel ) {
			help = ( channel.canPost ? channel.note : channel.problem ) || undefined;
		}

		return el(
			'div',
			{ className: 'rizamo-network-box' },
			el(
				c.SelectControl,
				{
					label: label,
					value: channel ? channel.id : '',
					help: help,
					onChange: function ( id ) {
						var next = discord.find( info.items, id );
						if ( ! next ) {
							return;
						}
						var nextTags = discord.isForum( next.kind )
							? next.tags.map( function ( tag ) {
								return tag.id;
							} ).filter( function ( tagId ) {
								return ( choice.tags || [] ).indexOf( tagId ) !== -1;
							} )
							: [];
						props.onChange( { channel: next.id, tags: nextTags } );
					},
					__nextHasNoMarginBottom: true,
				},
				options
			),
			forum
				? el(
					'p',
					{ className: 'rizamo-help' },
					/* translators: %s: the title of the post in a Discord forum. */
					sprintf( __( 'Title: %s', 'rizamo' ), props.title )
				)
				: null,
			forum && channel.tags.length
				? el(
					c.BaseControl,
					{
						label: __( 'Tags', 'rizamo' ),
						id: 'rizamo-discord-tags-' + account.id,
						help: channel.requiresTag ? __( 'One at least, up to 5.', 'rizamo' ) : __( 'Up to 5.', 'rizamo' ),
						__nextHasNoMarginBottom: true,
					},
					channel.tags.map( function ( tag ) {
						var on = tags.indexOf( tag.id ) !== -1;
						return el( c.CheckboxControl, {
							key: tag.id,
							label: ( tag.emoji ? tag.emoji + ' ' : '' ) + tag.name,
							checked: on,
							disabled: ! on && tags.length >= discord.TAGS,
							onChange: function ( value ) {
								var next = tags.filter( function ( id ) {
									return id !== tag.id;
								} );
								if ( value ) {
									next.push( tag.id );
								}
								props.onChange( { channel: channel.id, tags: next } );
							},
						} );
					} )
				)
				: null
		);
	}

	var GOOGLE_BUTTONS = [
		{ label: __( 'Learn more', 'rizamo' ), value: 'learn_more' },
		{ label: __( 'Buy', 'rizamo' ), value: 'shop' },
		{ label: __( 'Order online', 'rizamo' ), value: 'order' },
		{ label: __( 'Book', 'rizamo' ), value: 'book' },
		{ label: __( 'Sign up', 'rizamo' ), value: 'sign_up' },
		{ label: __( 'Call now', 'rizamo' ), value: 'call' },
		{ label: __( 'No button', 'rizamo' ), value: 'none' },
	];

	/* ---------- The panel ---------- */

	function Panel() {
		var post = usePost();
		var editPost = useDispatch( 'core/editor' ).editPost;
		var savePost = useDispatch( 'core/editor' ).savePost;
		var tagNames = useSelect( function ( select ) {
			var ids = select( 'core/editor' ).getEditedPostAttribute( 'tags' );
			if ( ! Array.isArray( ids ) || ! ids.length ) {
				return [];
			}
			var terms = select( 'core' ).getEntityRecords( 'taxonomy', 'post_tag', { include: ids, per_page: 100 } );
			return ( terms || [] ).map( function ( term ) {
				return term.name;
			} );
		}, [] );

		var dataState = useState( null );
		var data = dataState[ 0 ];
		var setData = dataState[ 1 ];
		var sharesState = useState( [] );
		var shares = sharesState[ 0 ];
		var setShares = sharesState[ 1 ];
		var busyState = useState( false );
		var busy = busyState[ 0 ];
		var setBusy = busyState[ 1 ];
		var errorState = useState( '' );
		var error = errorState[ 0 ];
		var setError = errorState[ 1 ];
		var tiktokState = useState( null );
		var tiktok = tiktokState[ 0 ];
		var setTiktok = tiktokState[ 1 ];
		var wasPublished = useRef( post.published );

		function load( fresh ) {
			if ( ! post.id ) {
				return;
			}
			apiFetch( { path: '/rizamo/v1/editor/' + post.id + ( fresh ? '?fresh=1' : '' ) } )
				.then( setData )
				.catch( function ( e ) {
					setData( { configured: true, enabledType: true, error: e && e.message ? e.message : __( 'Could not load your social accounts.', 'rizamo' ), accounts: [], defaults: null } );
				} );
		}

		function loadShares( refresh ) {
			if ( ! post.id ) {
				return Promise.resolve();
			}
			return apiFetch( { path: '/rizamo/v1/shares/' + post.id + ( refresh ? '?refresh=1' : '' ) } )
				.then( setShares )
				.catch( function () {} );
		}

		useEffect( function () {
			load( false );
			loadShares( true );
		}, [ post.id ] );

		// Just published: the share goes out in the background, so look again a few times.
		useEffect( function () {
			if ( post.published && ! wasPublished.current ) {
				[ 4000, 12000, 30000, 60000 ].forEach( function ( wait ) {
					window.setTimeout( function () {
						loadShares( false );
					}, wait );
				} );
			}
			wasPublished.current = post.published;
		}, [ post.published ] );

		var defaults = data && data.defaults ? data.defaults : null;
		var settings = defaults ? merged( defaults, post.own ) : null;
		var accounts = data && data.accounts ? data.accounts : [];
		var networks = settings ? selectedNetworks( settings, accounts ) : [];
		var type = mediaType( post.media );
		var tiktokIds = settings
			? accounts.filter( function ( a ) {
				return 'tiktok' === a.network && settings.accounts.indexOf( a.id ) !== -1;
			} ).map( function ( a ) {
				return a.id;
			} )
			: [];
		var tiktokKey = tiktokIds.join( ',' );
		var wantsTiktok = settings && 'publish' === settings.tiktok.mode && tiktokIds.length > 0;
		var discordState = useDiscord( discordIds( settings, accounts ) );

		useEffect( function () {
			if ( ! wantsTiktok ) {
				return;
			}
			setTiktok( null );
			Promise.all(
				tiktokIds.map( function ( id ) {
					return apiFetch( { path: '/rizamo/v1/tiktok/' + id } );
				} )
			)
				.then( function ( list ) {
					setTiktok( { accounts: list } );
				} )
				.catch( function ( e ) {
					setTiktok( { error: e && e.message ? e.message : __( 'Could not read the TikTok account.', 'rizamo' ) } );
				} );
		}, [ wantsTiktok, tiktokKey ] );

		if ( ! data ) {
			return el( c.Spinner );
		}
		if ( ! data.configured ) {
			return el(
				c.Notice,
				{ status: 'info', isDismissible: false },
				__( 'Connect Rizamo to share this post on social media.', 'rizamo' ),
				' ',
				el( 'a', { href: data.settingsUrl }, __( 'Open the settings', 'rizamo' ) )
			);
		}
		if ( ! data.enabledType ) {
			return el(
				'p',
				{ className: 'rizamo-help' },
				__( 'Sharing is off for this kind of content.', 'rizamo' ),
				' ',
				el( 'a', { href: data.settingsUrl }, __( 'Change it in the settings', 'rizamo' ) )
			);
		}

		if ( ! settings ) {
			return el(
				c.Notice,
				{ status: 'error', isDismissible: false },
				data.error || __( 'Could not load your social accounts.', 'rizamo' ),
				' ',
				el( c.Button, { variant: 'link', onClick: function () { load( true ); } }, __( 'Try again', 'rizamo' ) )
			);
		}

		var values = Object.assign( {}, data.values || {}, {
			title: captions.plain( post.title ),
			excerpt: post.excerpt,
			link: post.link || ( data.values ? data.values.link : '' ),
		} );
		if ( tagNames.length ) {
			values.hashtags = tagNames.map( hashtag ).filter( Boolean ).slice( 0, 10 ).join( ' ' );
		}

		function change( changes ) {
			var next = Object.assign( {}, settings, changes );
			var meta = Object.assign( {}, post.meta );
			meta[ META ] = JSON.stringify( next );
			editPost( { meta: meta } );
		}

		function toggleAccount( id, on ) {
			var list = settings.accounts.filter( function ( a ) {
				return a !== id;
			} );
			if ( on ) {
				list.push( id );
			}
			change( { accounts: list } );
		}

		function shareNow() {
			setBusy( true );
			setError( '' );
			var saved = post.dirty ? Promise.resolve( savePost() ) : Promise.resolve();
			saved
				.then( function () {
					return apiFetch( { path: '/rizamo/v1/shares/' + post.id, method: 'POST' } );
				} )
				.then( function ( list ) {
					setShares( list );
					[ 4000, 12000, 30000 ].forEach( function ( wait ) {
						window.setTimeout( function () {
							loadShares( false );
						}, wait );
					} );
				} )
				.catch( function ( e ) {
					setError( e && e.message ? e.message : __( 'Could not share the post.', 'rizamo' ) );
				} )
				.then( function () {
					setBusy( false );
				} );
		}

		function refresh() {
			setBusy( true );
			loadShares( true ).then( function () {
				setBusy( false );
			} );
		}

		var list = problems( settings, networks, type, values, data.template, data, discordState.infos );
		var discordTitle = networks.indexOf( 'discord' ) !== -1 ? discord.title( values.title, captionFor( 'discord', settings, values, data.template, type ), values.site ) : '';
		var whenOptions = [
			{ label: post.published ? __( 'Now', 'rizamo' ) : __( 'When it is published', 'rizamo' ), value: 'publish' },
			{ label: __( 'At the next free time in your Rizamo queue', 'rizamo' ), value: 'queue' },
			{ label: __( 'At a set time', 'rizamo' ), value: 'schedule' },
			{ label: __( 'Save as a draft in Rizamo', 'rizamo' ), value: 'draft' },
		];

		return el(
			Fragment,
			null,
			error ? el( c.Notice, { status: 'error', onRemove: function () { setError( '' ); } }, error ) : null,
			el( ShareStatus, { shares: shares, onRefresh: refresh, busy: busy } ),
			data.error
				? el(
					c.Notice,
					{ status: 'error', isDismissible: false },
					data.error,
					' ',
					el( c.Button, { variant: 'link', onClick: function () { load( true ); } }, __( 'Try again', 'rizamo' ) )
				)
				: null,
			post.published
				? null
				: el( c.ToggleControl, {
					label: __( 'Share when published', 'rizamo' ),
					checked: !! settings.enabled,
					onChange: function ( value ) {
						change( { enabled: value } );
					},
					__nextHasNoMarginBottom: true,
				} ),
			( settings.enabled || post.published ) && el(
				Fragment,
				null,
				el(
					c.BaseControl,
					{ label: __( 'Post to', 'rizamo' ), id: 'rizamo-accounts', __nextHasNoMarginBottom: true },
					accounts.length
						? accounts.map( function ( account ) {
							return el( c.CheckboxControl, {
								key: account.id,
								label: account.networkName + ' ' + account.handle,
								help: account.live ? account.problem || undefined : __( 'Not available yet.', 'rizamo' ),
								disabled: ! account.live,
								checked: settings.accounts.indexOf( account.id ) !== -1,
								onChange: function ( on ) {
									toggleAccount( account.id, on );
								},
							} );
						} )
						: el( 'p', { className: 'rizamo-help' }, __( 'No social accounts in this brand yet.', 'rizamo' ) ),
					el( 'a', { href: data.settingsUrl + '#rizamo-accounts', className: 'rizamo-small-link' }, __( 'Connect more accounts', 'rizamo' ) )
				),
				el( c.RadioControl, {
					label: __( 'When', 'rizamo' ),
					selected: settings.when,
					options: whenOptions,
					onChange: function ( value ) {
						change( { when: value } );
					},
				} ),
				'schedule' === settings.when
					? el( c.TextControl, {
						type: 'datetime-local',
						label: __( 'Date and time', 'rizamo' ),
						/* translators: %s: the site's time zone, such as Europe/Lisbon. */
						help: sprintf( __( 'In the site\'s time zone (%s).', 'rizamo' ), data.timezone ),
						value: settings.at || '',
						onChange: function ( value ) {
							change( { at: value } );
						},
						__nextHasNoMarginBottom: true,
					} )
					: null,
				el( MediaChooser, {
					media: post.media,
					setting: settings.media || 0,
					onChange: function ( id ) {
						change( { media: id } );
					},
				} ),
				networks.map( function ( network ) {
					return el( CaptionBox, {
						key: network,
						network: network,
						type: type,
						custom: settings.captions[ network ],
						xPrices: data.xPrices,
						fallback: captions.defaultCaption( network, data.template, values, type ),
						onChange: function ( text ) {
							var next = Object.assign( {}, settings.captions );
							if ( text && text.trim() ) {
								next[ network ] = text;
							} else {
								delete next[ network ];
							}
							change( { captions: next } );
						},
					} );
				} ),
				networks.indexOf( 'tiktok' ) !== -1
					? el( TikTokChoices, {
						settings: settings,
						type: type,
						info: tiktok,
						onChange: function ( value ) {
							change( { tiktok: value } );
						},
					} )
					: null,
				networks.indexOf( 'youtube' ) !== -1
					? el( YouTubeChoices, {
						settings: settings,
						onChange: function ( value ) {
							change( { youtube: value } );
						},
					} )
					: null,
				networks.indexOf( 'google' ) !== -1
					? el( GoogleChoices, {
						google: settings.google,
						limits: data.googleLimits,
						timezone: data.timezone,
						title: values.title,
						link: values.link,
						onChange: function ( value ) {
							change( { google: value } );
						},
					} )
					: null,
				accounts
					.filter( function ( account ) {
						return 'discord' === account.network && account.live && settings.accounts.indexOf( account.id ) !== -1;
					} )
					.map( function ( account ) {
						return el( DiscordChoices, {
							key: account.id,
							account: account,
							choice: settings.discord[ account.id ],
							info: discordState.infos[ account.id ],
							title: discordTitle,
							onRetry: function () {
								discordState.retry( account.id );
							},
							onChange: function ( value ) {
								var next = Object.assign( {}, settings.discord );
								next[ account.id ] = value;
								change( { discord: next } );
							},
						} );
					} ),
				el( c.CheckboxControl, {
					label: __( 'Count clicks with a Rizamo short link', 'rizamo' ),
					help: __( 'Each network gets its own link, so you see which one brings visits.', 'rizamo' ),
					checked: !! settings.shortLink,
					onChange: function ( value ) {
						change( { shortLink: value } );
					},
				} ),
				list.length
					? el(
						c.Notice,
						{ status: 'warning', isDismissible: false },
						el(
							'ul',
							{ className: 'rizamo-problems' },
							list.map( function ( text ) {
								return el( 'li', { key: text }, text );
							} )
						)
					)
					: null,
				post.published
					? el(
						c.Button,
						{
							variant: 'primary',
							onClick: shareNow,
							isBusy: busy,
							disabled: busy || ! settings.accounts.length,
						},
						shares.length ? __( 'Share again', 'rizamo' ) : __( 'Share now', 'rizamo' )
					)
					: null
			)
		);
	}

	function hashtag( name ) {
		var parts = String( name ).split( /[^\p{L}\p{N}_]+/u ).filter( Boolean );
		if ( ! parts.length ) {
			return '';
		}
		return '#' + parts.map( function ( part ) {
			return parts.length > 1 ? part.charAt( 0 ).toUpperCase() + part.slice( 1 ) : part;
		} ).join( '' );
	}

	/* ---------- Before publishing ---------- */

	function PrePublish() {
		var post = usePost();
		var dataState = useState( null );
		var data = dataState[ 0 ];
		var setData = dataState[ 1 ];
		useEffect( function () {
			if ( post.id ) {
				apiFetch( { path: '/rizamo/v1/editor/' + post.id } ).then( setData ).catch( function () {} );
			}
		}, [ post.id ] );
		var ready = data && data.configured && data.enabledType && data.defaults;
		var discordState = useDiscord( ready ? discordIds( merged( data.defaults, post.own ), data.accounts || [] ) : [] );
		if ( ! ready ) {
			return null;
		}
		var settings = merged( data.defaults, post.own );
		var accounts = ( data.accounts || [] ).filter( function ( a ) {
			return settings.accounts.indexOf( a.id ) !== -1;
		} );
		if ( ! settings.enabled || ! accounts.length ) {
			return el( 'p', null, __( 'This post is not shared on social media.', 'rizamo' ) );
		}
		var networks = selectedNetworks( settings, data.accounts || [] );
		var type = mediaType( post.media );
		var values = Object.assign( {}, data.values || {}, {
			title: captions.plain( post.title ),
			excerpt: post.excerpt,
			link: post.link || ( data.values ? data.values.link : '' ),
		} );
		var list = problems( settings, networks, type, values, data.template, data, discordState.infos );
		var whenText = {
			publish: __( 'when it is published', 'rizamo' ),
			queue: __( 'at the next free time in your Rizamo queue', 'rizamo' ),
			schedule: settings.at ? settings.at.replace( 'T', ' ' ) : __( 'at a set time', 'rizamo' ),
			draft: __( 'as a draft in Rizamo', 'rizamo' ),
		}[ settings.when ];
		return el(
			Fragment,
			null,
			el(
				'p',
				null,
				/* translators: 1: list of accounts, 2: when, such as "when it is published". */
				sprintf( __( 'Shares to %1$s, %2$s.', 'rizamo' ), accounts.map( function ( a ) {
					return a.networkName + ' ' + a.handle;
				} ).join( ', ' ), whenText )
			),
			networks.indexOf( 'x' ) !== -1
				? el( 'p', null, 'X: ' + captions.xCost( captionFor( 'x', settings, values, data.template, type ), data.xPrices, type ) )
				: null,
			list.length
				? el(
					'ul',
					{ className: 'rizamo-problems' },
					list.map( function ( text ) {
						return el( 'li', { key: text }, text );
					} )
				)
				: null
		);
	}

	wp.plugins.registerPlugin( 'rizamo', {
		icon: 'share',
		render: function () {
			return el(
				Fragment,
				null,
				el(
					DocumentPanel,
					{ name: 'rizamo-panel', title: __( 'Share on social media', 'rizamo' ), className: 'rizamo-panel' },
					el( Panel )
				),
				PrePublishPanel
					? el( PrePublishPanel, { title: __( 'Social media', 'rizamo' ), initialOpen: true, className: 'rizamo-prepublish' }, el( PrePublish ) )
					: null
			);
		},
	} );
} )( window.wp, window );
