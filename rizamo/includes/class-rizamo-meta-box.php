<?php
/**
 * The "Share on social media" box of the classic editor and of WooCommerce's product screen.
 *
 * @package Rizamo
 */

defined( 'ABSPATH' ) || exit;

/**
 * Renders and saves the classic editor's box.
 */
class Rizamo_Meta_Box {

	const NONCE = 'rizamo_meta_box';

	/**
	 * Hooks into WordPress.
	 */
	public static function init() {
		add_action( 'add_meta_boxes', array( __CLASS__, 'add' ), 10, 2 );
		add_action( 'save_post', array( __CLASS__, 'save' ), 10, 2 );
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'enqueue' ) );
	}

	/**
	 * Adds the box to post types that share, in the classic editor only: the block editor has its own panel.
	 *
	 * @param string  $post_type Post type.
	 * @param WP_Post $post      The post.
	 */
	public static function add( $post_type, $post = null ) {
		if ( ! in_array( $post_type, Rizamo_Settings::post_types(), true ) ) {
			return;
		}
		add_meta_box(
			'rizamo-share',
			__( 'Share on social media', 'rizamo' ),
			array( __CLASS__, 'render' ),
			$post_type,
			'normal',
			'default',
			array( '__back_compat_meta_box' => true )
		);
	}

	/**
	 * Loads the box's script and style on the classic edit screen.
	 *
	 * @param string $hook Admin page.
	 */
	public static function enqueue( $hook ) {
		if ( 'post.php' !== $hook && 'post-new.php' !== $hook ) {
			return;
		}
		$screen = get_current_screen();
		if ( ! $screen || ! in_array( $screen->post_type, Rizamo_Settings::post_types(), true ) ) {
			return;
		}
		if ( method_exists( $screen, 'is_block_editor' ) && $screen->is_block_editor() ) {
			return;
		}
		Rizamo_Editor::register_shared();
		wp_enqueue_media();
		wp_enqueue_script( 'rizamo-classic', RIZAMO_URL . 'assets/js/classic.js', array( 'rizamo-shared', 'jquery', 'wp-api-fetch', 'wp-i18n' ), RIZAMO_VERSION, true );
		wp_set_script_translations( 'rizamo-classic', 'rizamo' );
		wp_enqueue_style( 'rizamo-admin' );
	}

	/**
	 * Prints the box.
	 *
	 * @param WP_Post $post The post.
	 */
	public static function render( $post ) {
		wp_nonce_field( self::NONCE, 'rizamo_nonce' );
		$data = Rizamo_Rest::editor_data( $post );

		if ( ! $data['configured'] ) {
			echo '<p>' . esc_html__( 'Connect Rizamo to share this post on social media.', 'rizamo' ) . ' <a href="' . esc_url( $data['settingsUrl'] ) . '">' . esc_html__( 'Open the settings', 'rizamo' ) . '</a></p>';
			return;
		}

		$settings  = Rizamo_Post_Data::get( $post );
		$media     = Rizamo_Post_Data::media( $post, $settings );
		$published = 'publish' === $post->post_status;
		$accounts  = $data['accounts'];
		$networks  = array();
		foreach ( $accounts as $account ) {
			if ( $account['live'] ) {
				$networks[ $account['network'] ] = true;
			}
		}

		echo '<div class="rizamo-box" data-post="' . esc_attr( (string) $post->ID ) . '" data-template="' . esc_attr( $data['template'] ) . '" data-values="' . esc_attr( (string) wp_json_encode( $data['values'] ) ) . '" data-media-type="' . esc_attr( $media['type'] ) . '" data-x-prices="' . esc_attr( (string) wp_json_encode( $data['xPrices'] ) ) . '">';
		echo '<input type="hidden" name="rizamo[present]" value="1" />';

		self::render_shares( $post->ID );

		if ( '' !== $data['error'] ) {
			echo '<div class="notice notice-error inline"><p>' . esc_html( $data['error'] ) . '</p></div>';
		}

		if ( ! $published ) {
			echo '<p><label><input type="checkbox" name="rizamo[enabled]" value="1" ' . checked( ! empty( $settings['enabled'] ), true, false ) . ' /> ' . esc_html__( 'Share when published', 'rizamo' ) . '</label></p>';
		}

		echo '<fieldset class="rizamo-field"><legend>' . esc_html__( 'Post to', 'rizamo' ) . '</legend><div class="rizamo-grid">';
		if ( ! $accounts ) {
			echo '<p class="rizamo-help">' . esc_html__( 'No social accounts in this brand yet.', 'rizamo' ) . '</p>';
		}
		foreach ( $accounts as $account ) {
			$checked = in_array( $account['id'], $settings['accounts'], true );
			echo '<div><label class="rizamo-account"><input type="checkbox" name="rizamo[accounts][]" value="' . esc_attr( $account['id'] ) . '" data-network="' . esc_attr( $account['network'] ) . '" ' . checked( $checked, true, false ) . ' ' . disabled( ! $account['live'], true, false ) . ' /> ' . esc_html( $account['networkName'] . ' ' . $account['handle'] ) . '</label>';
			if ( '' !== $account['problem'] ) {
				echo '<span class="rizamo-help rizamo-account__problem">' . esc_html( $account['problem'] ) . '</span>';
			}
			echo '</div>';
		}
		echo '</div><a class="rizamo-small-link" href="' . esc_url( $data['settingsUrl'] . '#rizamo-accounts' ) . '">' . esc_html__( 'Connect more accounts', 'rizamo' ) . '</a>';
		echo '</fieldset>';

		echo '<div class="rizamo-grid rizamo-grid--wide">';
		$when_options = array(
			'publish'  => $published ? __( 'Now', 'rizamo' ) : __( 'When it is published', 'rizamo' ),
			'queue'    => __( 'At the next free time in your Rizamo queue', 'rizamo' ),
			'schedule' => __( 'At a set time', 'rizamo' ),
			'draft'    => __( 'Save as a draft in Rizamo', 'rizamo' ),
		);
		echo '<fieldset class="rizamo-field"><legend>' . esc_html__( 'When', 'rizamo' ) . '</legend>';
		foreach ( $when_options as $value => $label ) {
			echo '<label class="rizamo-radio"><input type="radio" name="rizamo[when]" value="' . esc_attr( $value ) . '" ' . checked( $settings['when'], $value, false ) . ' /> ' . esc_html( $label ) . '</label>';
		}
		echo '<label class="rizamo-at" ' . ( 'schedule' === $settings['when'] ? '' : 'hidden' ) . '>' . esc_html__( 'Date and time', 'rizamo' ) . '<input type="datetime-local" name="rizamo[at]" value="' . esc_attr( (string) $settings['at'] ) . '" /><span class="rizamo-help">';
		/* translators: %s: the site's time zone, such as Europe/Lisbon. */
		echo esc_html( sprintf( __( 'In the site\'s time zone (%s).', 'rizamo' ), wp_timezone_string() ) );
		echo '</span></label>';
		echo '</fieldset>';

		self::render_media( $settings, $media );
		echo '</div>';

		echo '<div class="rizamo-captions">';
		foreach ( array_keys( Rizamo_Networks::all() ) as $network ) {
			if ( empty( $networks[ $network ] ) ) {
				continue;
			}
			$custom   = isset( $settings['captions'][ $network ] ) && '' !== trim( $settings['captions'][ $network ] );
			$default  = Rizamo_Captions::default_caption( $post, $network, $media['type'] );
			$value    = $custom ? $settings['captions'][ $network ] : $default;
			$field_id = 'rizamo-caption-' . $network;
			echo '<div class="rizamo-caption" data-network="' . esc_attr( $network ) . '">';
			/* translators: %s: a social network, such as Instagram. */
			echo '<label for="' . esc_attr( $field_id ) . '">' . esc_html( sprintf( __( '%s caption', 'rizamo' ), Rizamo_Networks::name( $network ) ) ) . '</label>';
			echo '<textarea id="' . esc_attr( $field_id ) . '" name="rizamo[captions][' . esc_attr( $network ) . ']" rows="7" data-default="' . esc_attr( $default ) . '">' . esc_textarea( $value ) . '</textarea>';
			echo '<input type="hidden" class="rizamo-custom" name="rizamo[custom][' . esc_attr( $network ) . ']" value="' . ( $custom ? '1' : '0' ) . '" />';
			echo '<div class="rizamo-caption__meta"><span class="rizamo-count"></span> <button type="button" class="button-link rizamo-reset" ' . ( $custom ? '' : 'hidden' ) . '>' . esc_html__( 'Use the default', 'rizamo' ) . '</button></div>';
			if ( 'google' === $network ) {
				echo '<p class="rizamo-help">' . esc_html__( 'No phone number or email in the text: Google may remove the post. The link goes on the button.', 'rizamo' ) . '</p>';
			}
			if ( Rizamo_Networks::is_paid( $network ) ) {
				echo '<p class="rizamo-help rizamo-cost">' . esc_html( Rizamo_Settings::x_cost_text() ) . '</p>';
			}
			echo '</div>';
		}
		echo '</div>';

		if ( ! empty( $networks['tiktok'] ) ) {
			self::render_tiktok( $settings );
		}
		if ( ! empty( $networks['youtube'] ) ) {
			self::render_youtube( $settings );
		}
		if ( ! empty( $networks['google'] ) ) {
			self::render_google( $post, $settings );
		}
		if ( ! empty( $networks['discord'] ) ) {
			self::render_discord( $post, $settings, $accounts, $media );
		}

		echo '<p><label><input type="checkbox" name="rizamo[shortLink]" value="1" ' . checked( ! empty( $settings['shortLink'] ), true, false ) . ' /> ' . esc_html__( 'Count clicks with a Rizamo short link', 'rizamo' ) . '</label></p>';

		if ( $published ) {
			echo '<p><button type="submit" name="rizamo_share_now" value="1" class="button button-primary">' . esc_html__( 'Save and share now', 'rizamo' ) . '</button></p>';
		}
		echo '</div>';
	}

	/**
	 * Prints the latest shares of the post and each account's status.
	 *
	 * @param int $post_id Post id.
	 */
	private static function render_shares( $post_id ) {
		$shares = Rizamo_Rest::describe_shares( $post_id );
		echo '<div class="rizamo-status" data-post="' . esc_attr( (string) $post_id ) . '">';
		if ( $shares ) {
			echo self::shares_html( $shares ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Built with esc_html() and esc_url() in shares_html().
			echo '<button type="button" class="button-link rizamo-refresh">' . esc_html__( 'Check again', 'rizamo' ) . '</button>';
		}
		echo '</div>';
	}

	/**
	 * The HTML of a list of shares.
	 *
	 * @param array<int, array<string, mixed>> $shares Shares, as Rizamo_Rest::describe_shares() gives them.
	 * @return string
	 */
	public static function shares_html( $shares ) {
		$html = '';
		foreach ( array_slice( $shares, 0, 3 ) as $share ) {
			$html .= '<div class="rizamo-share"><p class="rizamo-share__date">' . esc_html( $share['date'] ) . '</p><ul>';
			foreach ( $share['targets'] as $target ) {
				$html .= '<li><span class="rizamo-dot is-' . esc_attr( $target['tone'] ) . '" aria-hidden="true"></span>';
				$html .= '<span class="rizamo-status__who">' . esc_html( $target['networkName'] . ' ' . $target['handle'] ) . '</span> ';
				$html .= '<span class="rizamo-status__label">' . esc_html( $target['label'] ) . '</span>';
				if ( '' !== $target['url'] ) {
					$html .= ' <a href="' . esc_url( $target['url'] ) . '" target="_blank" rel="noopener noreferrer">' . esc_html__( 'View', 'rizamo' ) . '</a>';
				} elseif ( '' !== $target['rizamoUrl'] ) {
					$html .= ' <a href="' . esc_url( $target['rizamoUrl'] ) . '" target="_blank" rel="noopener noreferrer">' . esc_html__( 'Open in Rizamo', 'rizamo' ) . '</a>';
				}
				if ( null !== $target['clicks'] ) {
					/* translators: %d: number of clicks on the short link. */
					$html .= ' <span class="rizamo-status__clicks">' . esc_html( sprintf( __( '%d clicks', 'rizamo' ), $target['clicks'] ) ) . '</span>';
				}
				if ( '' !== $target['detail'] ) {
					$html .= '<span class="rizamo-status__detail">' . esc_html( $target['detail'] ) . '</span>';
				}
				$html .= '</li>';
			}
			$html .= '</ul></div>';
		}
		return $html;
	}

	/**
	 * Prints the image or video chooser.
	 *
	 * @param array<string, mixed>         $settings The post's settings.
	 * @param array{id: int, type: string} $media    The file to post.
	 */
	private static function render_media( $settings, $media ) {
		$setting = (int) $settings['media'];
		echo '<fieldset class="rizamo-field rizamo-media-field"><legend>' . esc_html__( 'Image or video', 'rizamo' ) . '</legend>';
		echo '<input type="hidden" name="rizamo[media]" value="' . esc_attr( (string) $setting ) . '" />';
		echo '<div class="rizamo-media">';
		if ( $media['id'] && 'image' === $media['type'] ) {
			echo wp_get_attachment_image( $media['id'], 'thumbnail', false, array( 'class' => 'rizamo-media__thumb' ) );
		} elseif ( $media['id'] ) {
			echo '<span class="rizamo-media__video dashicons dashicons-video-alt3" aria-hidden="true"></span>';
		}
		echo '<span class="rizamo-media__label">';
		if ( $setting < 0 ) {
			esc_html_e( 'No image or video', 'rizamo' );
		} elseif ( 0 === $setting ) {
			echo $media['id'] ? esc_html__( 'The featured image', 'rizamo' ) : esc_html__( 'The featured image (none set yet)', 'rizamo' );
		} else {
			echo esc_html( get_the_title( $setting ) );
		}
		echo '</span></div>';
		echo '<p class="rizamo-media__buttons"><button type="button" class="button button-small rizamo-media-choose">' . esc_html__( 'Choose another', 'rizamo' ) . '</button> ';
		echo '<button type="button" class="button-link rizamo-media-featured">' . esc_html__( 'Use the featured image', 'rizamo' ) . '</button> ';
		echo '<button type="button" class="button-link button-link-delete rizamo-media-none">' . esc_html__( 'No image', 'rizamo' ) . '</button></p>';
		echo '</fieldset>';
	}

	/**
	 * Prints TikTok's choices.
	 *
	 * @param array<string, mixed> $settings The post's settings.
	 */
	private static function render_tiktok( $settings ) {
		$tiktok = $settings['tiktok'];
		echo '<fieldset class="rizamo-field rizamo-network-box rizamo-tiktok" data-network="tiktok"><legend>' . esc_html__( 'TikTok', 'rizamo' ) . '</legend>';
		echo '<label class="rizamo-radio"><input type="radio" name="rizamo[tiktok][mode]" value="draft" ' . checked( $tiktok['mode'], 'draft', false ) . ' /> ' . esc_html__( 'Send to the TikTok app as a draft. You finish it there.', 'rizamo' ) . '</label>';
		echo '<label class="rizamo-radio"><input type="radio" name="rizamo[tiktok][mode]" value="publish" ' . checked( $tiktok['mode'], 'publish', false ) . ' /> ' . esc_html__( 'Post it on TikTok from here', 'rizamo' ) . '</label>';
		echo '<div class="rizamo-tiktok__choices" ' . ( 'publish' === $tiktok['mode'] ? '' : 'hidden' ) . '>';
		echo '<p class="rizamo-help rizamo-tiktok__who"></p>';
		echo '<label class="rizamo-tiktok__privacy">' . esc_html__( 'Who can see it', 'rizamo' ) . ' <select name="rizamo[tiktok][privacy]" data-value="' . esc_attr( $tiktok['privacy'] ) . '"><option value="">' . esc_html__( 'Choose', 'rizamo' ) . '</option></select></label>';
		$boxes = array(
			'comments' => __( 'Allow comments', 'rizamo' ),
			'duet'     => __( 'Allow Duet', 'rizamo' ),
			'stitch'   => __( 'Allow Stitch', 'rizamo' ),
			'ai'       => __( 'Made with AI', 'rizamo' ),
			'brand'    => __( 'Promotes my own business', 'rizamo' ),
			'branded'  => __( 'Paid partnership with another brand', 'rizamo' ),
			'consent'  => __( 'I agree to TikTok\'s Music Usage Confirmation (and Branded Content Policy for a paid partnership).', 'rizamo' ),
		);
		foreach ( $boxes as $key => $label ) {
			echo '<label class="rizamo-check rizamo-tiktok__' . esc_attr( $key ) . '"><input type="checkbox" name="rizamo[tiktok][' . esc_attr( $key ) . ']" value="1" ' . checked( ! empty( $tiktok[ $key ] ), true, false ) . ' /> ' . esc_html( $label ) . '</label>';
		}
		echo '<p class="rizamo-help"><a href="https://www.tiktok.com/legal/page/global/music-usage-confirmation/en" target="_blank" rel="noopener noreferrer">' . esc_html__( 'Music Usage Confirmation', 'rizamo' ) . '</a> <a href="https://www.tiktok.com/legal/page/global/bc-policy/en" target="_blank" rel="noopener noreferrer">' . esc_html__( 'Branded Content Policy', 'rizamo' ) . '</a></p>';
		echo '</div></fieldset>';
	}

	/**
	 * Prints YouTube's questions.
	 *
	 * @param array<string, mixed> $settings The post's settings.
	 */
	private static function render_youtube( $settings ) {
		$youtube = $settings['youtube'];
		echo '<fieldset class="rizamo-field rizamo-network-box" data-network="youtube"><legend>' . esc_html__( 'YouTube: is the video made for kids?', 'rizamo' ) . '</legend>';
		echo '<label class="rizamo-radio"><input type="radio" name="rizamo[youtube][kids]" value="yes" ' . checked( $youtube['kids'], 'yes', false ) . ' /> ' . esc_html__( 'Yes, it is made for kids', 'rizamo' ) . '</label>';
		echo '<label class="rizamo-radio"><input type="radio" name="rizamo[youtube][kids]" value="no" ' . checked( $youtube['kids'], 'no', false ) . ' /> ' . esc_html__( 'No, it is not made for kids', 'rizamo' ) . '</label>';
		echo '<label>' . esc_html__( 'Who can watch it', 'rizamo' ) . ' <select name="rizamo[youtube][privacy]">';
		$options = array(
			'public'   => __( 'Everyone (public)', 'rizamo' ),
			'unlisted' => __( 'People with the link (unlisted)', 'rizamo' ),
			'private'  => __( 'Only me (private)', 'rizamo' ),
		);
		foreach ( $options as $value => $label ) {
			echo '<option value="' . esc_attr( $value ) . '" ' . selected( $youtube['privacy'], $value, false ) . '>' . esc_html( $label ) . '</option>';
		}
		echo '</select></label></fieldset>';
	}

	/**
	 * Prints what the post is on Google Business: an update, an event or an offer, with the fields of each.
	 *
	 * @param WP_Post              $post     The post.
	 * @param array<string, mixed> $settings The post's settings.
	 */
	private static function render_google( $post, $settings ) {
		$google  = $settings['google'];
		$limits  = Rizamo_Post_Data::GOOGLE_LIMITS;
		$product = 'product' === $post->post_type;
		$kinds   = array(
			'update' => __( 'An update', 'rizamo' ),
			'event'  => __( 'An event', 'rizamo' ),
			'offer'  => __( 'An offer', 'rizamo' ),
		);
		$buttons = array(
			'learn_more' => __( 'Learn more', 'rizamo' ),
			'shop'       => __( 'Buy', 'rizamo' ),
			'order'      => __( 'Order online', 'rizamo' ),
			'book'       => __( 'Book', 'rizamo' ),
			'sign_up'    => __( 'Sign up', 'rizamo' ),
			'call'       => __( 'Call now', 'rizamo' ),
			'none'       => __( 'No button', 'rizamo' ),
		);
		echo '<fieldset class="rizamo-field rizamo-network-box rizamo-google" data-network="google"><legend>' . esc_html__( 'Google Business', 'rizamo' ) . '</legend>';
		echo '<label>' . esc_html__( 'Post it as', 'rizamo' ) . ' <select name="rizamo[google][kind]" class="rizamo-google__kind">';
		foreach ( $kinds as $value => $label ) {
			echo '<option value="' . esc_attr( $value ) . '" ' . selected( $google['kind'], $value, false ) . '>' . esc_html( $label ) . '</option>';
		}
		echo '</select></label>';
		$dated = 'update' === $google['kind'] ? 'hidden' : '';
		$offer = 'offer' === $google['kind'] ? '' : 'hidden';
		echo '<div class="rizamo-google__dated" ' . esc_attr( $dated ) . '>';
		echo '<label>' . esc_html__( 'Title on Google', 'rizamo' ) . ' <input type="text" name="rizamo[google][title]" maxlength="' . esc_attr( (string) $limits['title'] ) . '" value="' . esc_attr( $google['title'] ) . '" /><span class="rizamo-help">' . esc_html__( 'Leave it empty to use this title.', 'rizamo' ) . '</span></label>';
		echo '<label>' . esc_html__( 'Starts', 'rizamo' ) . ' <input type="datetime-local" name="rizamo[google][start]" value="' . esc_attr( $google['start'] ) . '" /><span class="rizamo-help">' . esc_html__( 'Leave it empty to start when it is posted.', 'rizamo' ) . '</span></label>';
		echo '<label>' . esc_html__( 'Ends', 'rizamo' ) . ' <input type="datetime-local" name="rizamo[google][end]" value="' . esc_attr( $google['end'] ) . '" /><span class="rizamo-help">' . esc_html__( 'Google needs an end. Without one, this waits as a draft in Rizamo.', 'rizamo' ) . '</span></label>';
		echo '</div><div class="rizamo-google__offer" ' . esc_attr( $offer ) . '>';
		if ( $product ) {
			echo '<p class="rizamo-help">' . esc_html__( 'With no dates here, the offer takes the dates of the product\'s sale.', 'rizamo' ) . '</p>';
		}
		echo '<label>' . esc_html__( 'Coupon code (optional)', 'rizamo' ) . ' <input type="text" name="rizamo[google][coupon]" maxlength="' . esc_attr( (string) $limits['coupon'] ) . '" value="' . esc_attr( $google['coupon'] ) . '" /></label>';
		echo '<label>' . esc_html__( 'Link to redeem it', 'rizamo' ) . ' <input type="url" name="rizamo[google][redeem]" value="' . esc_attr( $google['redeem'] ) . '" /><span class="rizamo-help">' . esc_html__( 'Leave it empty to use this page.', 'rizamo' ) . '</span></label>';
		echo '<label>' . esc_html__( 'Terms (optional)', 'rizamo' ) . ' <textarea name="rizamo[google][terms]" rows="2" maxlength="' . esc_attr( (string) $limits['terms'] ) . '">' . esc_textarea( $google['terms'] ) . '</textarea></label>';
		echo '</div>';
		echo '<label class="rizamo-google__button" ' . esc_attr( 'offer' === $google['kind'] ? 'hidden' : '' ) . '>' . esc_html__( 'Button on Google', 'rizamo' ) . ' <select name="rizamo[google][button]">';
		foreach ( $buttons as $value => $label ) {
			echo '<option value="' . esc_attr( $value ) . '" ' . selected( $google['button'], $value, false ) . '>' . esc_html( $label ) . '</option>';
		}
		echo '</select></label></fieldset>';
	}

	/**
	 * Prints the channel picker of each Discord account, shown while the account is ticked.
	 *
	 * @param WP_Post                          $post     The post.
	 * @param array<string, mixed>             $settings The post's settings.
	 * @param array<int, array<string, mixed>> $accounts The brand's accounts, as the editor's data gives them.
	 * @param array{id: int, type: string}     $media    The file to post.
	 */
	private static function render_discord( $post, $settings, $accounts, $media ) {
		$caption = isset( $settings['captions']['discord'] ) && '' !== trim( $settings['captions']['discord'] ) ? $settings['captions']['discord'] : Rizamo_Captions::default_caption( $post, 'discord', $media['type'] );
		$title   = Rizamo_Discord::title( Rizamo_Captions::plain( get_the_title( $post ) ), $caption, Rizamo_Captions::plain( get_bloginfo( 'name' ) ) );
		foreach ( $accounts as $account ) {
			if ( 'discord' !== $account['network'] || ! $account['live'] ) {
				continue;
			}
			Rizamo_Discord::render_picker(
				array(
					'name'     => 'rizamo[discord][' . $account['id'] . ']',
					'id'       => 'rizamo-discord-' . $account['id'],
					/* translators: %s: a Discord server's name. */
					'label'    => sprintf( __( 'Discord channel for %s', 'rizamo' ), $account['handle'] ),
					'account'  => $account['id'],
					'choice'   => isset( $settings['discord'][ $account['id'] ] ) ? $settings['discord'][ $account['id'] ] : null,
					'channels' => Rizamo_Discord::channels( $account['id'] ),
					'title'    => $title,
					'hidden'   => ! in_array( $account['id'], $settings['accounts'], true ),
				)
			);
		}
	}

	/**
	 * The Discord channels and tags the box sent, over the post's: an account the box did not send keeps its channel.
	 *
	 * @param array<string, mixed> $input   The box's fields.
	 * @param mixed                $current The post's channels, by account.
	 * @return array<string, mixed>
	 */
	private static function read_discord( $input, $current ) {
		$discord = is_array( $current ) ? $current : array();
		if ( ! isset( $input['discord'] ) || ! is_array( $input['discord'] ) ) {
			return $discord;
		}
		foreach ( $input['discord'] as $account_id => $choice ) {
			// A channel Rizamo can no longer post in shows, but is not sent: it stays as it was.
			if ( ! is_array( $choice ) || ! isset( $choice['channel'] ) || ! is_string( $choice['channel'] ) ) {
				continue;
			}
			$channel = trim( $choice['channel'] );
			if ( '' === $channel ) {
				unset( $discord[ $account_id ] );
				continue;
			}
			$discord[ $account_id ] = array(
				'channel' => $channel,
				'tags'    => isset( $choice['tags'][ $channel ] ) && is_array( $choice['tags'][ $channel ] ) ? array_values( $choice['tags'][ $channel ] ) : array(),
			);
		}
		return $discord;
	}

	/**
	 * Saves the box with the post, and shares it now when asked.
	 *
	 * @param int     $post_id Post id.
	 * @param WP_Post $post    The post.
	 */
	public static function save( $post_id, $post ) {
		if ( ! isset( $_POST['rizamo_nonce'] ) || ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['rizamo_nonce'] ) ), self::NONCE ) ) {
			return;
		}
		if ( ( defined( 'DOING_AUTOSAVE' ) && DOING_AUTOSAVE ) || wp_is_post_revision( $post_id ) || ! current_user_can( 'edit_post', $post_id ) ) {
			return;
		}
		if ( ! isset( $_POST['rizamo'] ) || ! is_array( $_POST['rizamo'] ) ) {
			return;
		}
		// Each field is cleaned below, by Rizamo_Post_Data::clean() and sanitize_textarea_field().
		$input = map_deep( wp_unslash( $_POST['rizamo'] ), 'sanitize_textarea_field' ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
		if ( empty( $input['present'] ) ) {
			return;
		}

		if ( isset( $_POST['rizamo']['google']['redeem'] ) && is_string( $_POST['rizamo']['google']['redeem'] ) ) {
			// As an address: cleaning it as text would drop its %-encoded characters.
			$input['google']['redeem'] = esc_url_raw( trim( wp_unslash( $_POST['rizamo']['google']['redeem'] ) ), array( 'http', 'https' ) );
		}

		$current  = Rizamo_Post_Data::get( $post );
		$captions = array();
		if ( isset( $input['captions'] ) && is_array( $input['captions'] ) ) {
			foreach ( $input['captions'] as $network => $caption ) {
				if ( ! empty( $input['custom'][ $network ] ) && '' !== trim( (string) $caption ) ) {
					$captions[ $network ] = (string) $caption;
				}
			}
		}
		$tiktok = isset( $input['tiktok'] ) && is_array( $input['tiktok'] ) ? $input['tiktok'] : array();
		foreach ( array( 'comments', 'duet', 'stitch', 'ai', 'brand', 'branded', 'consent' ) as $key ) {
			$tiktok[ $key ] = ! empty( $tiktok[ $key ] );
		}

		$settings = array(
			'enabled'   => 'publish' === $post->post_status ? $current['enabled'] : ! empty( $input['enabled'] ),
			'accounts'  => isset( $input['accounts'] ) && is_array( $input['accounts'] ) ? $input['accounts'] : array(),
			'captions'  => $captions,
			'media'     => isset( $input['media'] ) ? (int) $input['media'] : 0,
			'when'      => isset( $input['when'] ) ? $input['when'] : 'publish',
			'at'        => isset( $input['at'] ) ? $input['at'] : '',
			'shortLink' => ! empty( $input['shortLink'] ),
			'tiktok'    => $tiktok,
			'youtube'   => isset( $input['youtube'] ) && is_array( $input['youtube'] ) ? $input['youtube'] : array(),
			'google'    => isset( $input['google'] ) && is_array( $input['google'] ) ? $input['google'] : array(),
			'discord'   => self::read_discord( $input, $current['discord'] ),
		);
		Rizamo_Post_Data::save( $post_id, $settings );

		if ( ! empty( $_POST['rizamo_share_now'] ) && 'publish' === $post->post_status ) {
			$saved = get_post( $post_id );
			if ( $saved ) {
				Rizamo_Publisher::start( $saved, Rizamo_Post_Data::get( $saved ), 'manual' );
			}
		}
	}
}
