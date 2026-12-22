<?php
/**
 * Checks the settings cleaning with WordPress's functions stubbed: run with `php tests/settings-sanitize.php`.
 */

define( 'ABSPATH', '/' );
define( 'MINUTE_IN_SECONDS', 60 );
$GLOBALS['rizamo_test_options'] = array();
function get_option( $key, $default = false ) {
	return array_key_exists( $key, $GLOBALS['rizamo_test_options'] ) ? $GLOBALS['rizamo_test_options'][ $key ] : $default;
}
function sanitize_text_field( $text ) {
	return trim( preg_replace( '/[\r\n\t ]+/', ' ', strip_tags( (string) $text ) ) );
}
function sanitize_textarea_field( $text ) {
	return trim( strip_tags( (string) $text ) );
}
function sanitize_key( $key ) {
	return preg_replace( '/[^a-z0-9_\-]/', '', strtolower( (string) $key ) );
}
define( 'RIZAMO_FILE', '/rizamo/rizamo.php' );
$GLOBALS['rizamo_test_hooks'] = array();
function add_action( $hook, $callback ) {
	$GLOBALS['rizamo_test_hooks'][ $hook ][] = $callback;
}
function add_filter( $hook, $callback ) {
	add_action( $hook, $callback );
}
function plugin_basename( $file ) {
	return basename( dirname( $file ) ) . '/' . basename( $file );
}
function get_post_types() {
	return array( 'post' => 'post', 'page' => 'page', 'attachment' => 'attachment' );
}
$GLOBALS['rizamo_test_transients'] = array();
function get_transient( $key ) {
	return array_key_exists( $key, $GLOBALS['rizamo_test_transients'] ) ? $GLOBALS['rizamo_test_transients'][ $key ] : false;
}
function set_transient( $key, $value ) {
	$GLOBALS['rizamo_test_transients'][ $key ] = $value;
	return true;
}
function delete_transient( $key ) {
	return true;
}
function __( $text ) {
	return $text;
}
class WP_Error {
}
function is_wp_error( $thing ) {
	return $thing instanceof WP_Error;
}

$dir = dirname( __DIR__ ) . '/rizamo/includes/';
require $dir . 'class-rizamo-settings.php';
require $dir . 'class-rizamo-discord.php';
require $dir . 'class-rizamo-post-data.php';
require $dir . 'class-rizamo-admin-settings.php';

$failed = 0;
function check( $name, $ok ) {
	global $failed;
	echo ( $ok ? 'ok   ' : 'FAIL ' ) . $name . "\n";
	$failed += $ok ? 0 : 1;
}

$saved = array(
	'api_key'          => 'rz_live_abc',
	'profile_id'       => 'prof_123',
	'post_types'       => array( 'post' ),
	'default_accounts' => array( 'acc_1' ),
	'default_when'     => 'queue',
	'template'         => '{title}',
	'product_template' => '{title}',
	'short_links'      => false,
	'discord'          => array(
		'acc_d' => array(
			'channel' => '1180000000000000002',
			'tags'    => array(),
		),
	),
);
$GLOBALS['rizamo_test_options']['rizamo_settings'] = $saved;

$forged = Rizamo_Admin_Settings::sanitize(
	array(
		'api_key'          => "<b>key</b>\n",
		'profile_id'       => '../../etc',
		'post_types'       => array( 'Post<script>', 5 ),
		'default_accounts' => array( 'acc_2', 'bad id' ),
		'default_when'     => 'now',
		'template'         => '<script>x</script>hi',
		'unknown'          => '1',
	)
);
check( 'a submission without the form marker is cleaned', 'key' === $forged['api_key'] && 'prof_123' === $forged['profile_id'] && array( 'postscript' ) === $forged['post_types'] && array( 'acc_2' ) === $forged['default_accounts'] && 'xhi' === $forged['template'] );
check( 'a When that is not one of the three keeps the saved one', 'queue' === $forged['default_when'] );
check( 'unknown fields are dropped', ! isset( $forged['unknown'] ) && ! isset( $forged['form'] ) );
check( 'fields it leaves out keep their saved value', '{title}' === $forged['product_template'] && false === $forged['short_links'] );

Rizamo_Settings::$writing = true;
$internal = Rizamo_Admin_Settings::sanitize( array_merge( $saved, array( 'default_accounts' => array( 'acc_9' ) ) ) );
Rizamo_Settings::$writing = false;
check( 'the plugin\'s own write keeps clean settings as they are', array_merge( $saved, array( 'default_accounts' => array( 'acc_9' ) ) ) === $internal );
check( 'a second pass changes nothing', Rizamo_Admin_Settings::sanitize( $internal ) === $internal );
check( 'a value that is not an array keeps the saved settings', Rizamo_Admin_Settings::sanitize( 'x' ) === $saved );

$wrong = Rizamo_Admin_Settings::sanitize(
	array(
		'api_key'          => array( 'x' ),
		'profile_id'       => 7,
		'post_types'       => 'post',
		'default_accounts' => 'acc_2',
		'default_when'     => array( 'draft' ),
		'template'         => array( 'x' ),
		'product_template' => 5,
		'short_links'      => array( true ),
		'discord'          => 'acc_d',
	)
);
check( 'values of the wrong type keep the saved settings', $saved === $wrong );

$tags    = array( '1180000000000000101', 'x', '1180000000000000101', '1180000000000000102', '1180000000000000103', '1180000000000000104', '1180000000000000105', '1180000000000000106', 7 );
$discord = Rizamo_Admin_Settings::sanitize(
	array(
		'discord' => array(
			'acc_d'  => array(
				'channel' => '1180000000000000003',
				'tags'    => $tags,
			),
			'bad id' => array( 'channel' => '1180000000000000002' ),
			'acc_e'  => array( 'channel' => 'general' ),
			'acc_f'  => '1180000000000000002',
			3        => array( 'channel' => '1180000000000000002' ),
		),
	)
);
check( 'Discord: a channel is a Discord id, with up to 5 tags that are Discord ids, once each', array( 'acc_d' => array( 'channel' => '1180000000000000003', 'tags' => array( '1180000000000000101', '1180000000000000102', '1180000000000000103', '1180000000000000104', '1180000000000000105' ) ) ) === $discord['discord'] );
check( 'Discord: an empty list leaves no default channel', array() === Rizamo_Admin_Settings::sanitize( array( 'discord' => array() ) )['discord'] );

$GLOBALS['rizamo_test_options']['rizamo_settings'] = array_merge( $saved, array( 'default_when' => 'nope', 'template' => array( 'x' ) ) );
$fallback = Rizamo_Admin_Settings::sanitize( array( 'default_when' => 'later' ) );
check( 'with nothing valid written or saved, a field takes its default', 'publish' === $fallback['default_when'] && Rizamo_Settings::defaults()['template'] === $fallback['template'] );
$GLOBALS['rizamo_test_options']['rizamo_settings'] = array_merge( $saved, array( 'default_when' => 'draft' ) );

$outside = Rizamo_Admin_Settings::sanitize( array( 'form' => '1', 'api_key' => 'rz_live_new', 'sharing_shown' => '1' ) );
check( 'the form marker outside wp-admin is cleaned like any write, without the form\'s steps', 'rz_live_new' === $outside['api_key'] && array( 'post' ) === $outside['post_types'] && ! isset( $outside['form'] ) );
$cleared = Rizamo_Admin_Settings::sanitize( array( 'profile_id' => '' ) );
check( 'an empty brand clears it', '' === $cleared['profile_id'] );

if ( ! function_exists( 'add_settings_error' ) ) {
	// wp-admin's function, defined only from here on, so the form's steps run below.
	function add_settings_error( $setting, $code, $message, $type = 'error' ) {
		$GLOBALS['rizamo_test_notices'][] = $message;
	}
}

$form = Rizamo_Admin_Settings::sanitize(
	array(
		'form'             => '1',
		'api_key'          => 'rz_live_abc',
		'profile_id'       => 'prof_123',
		'sharing_shown'    => '1',
		'post_types'       => 'post',
		'default_when'     => 'now',
		'template'         => array( 'x' ),
		'product_template' => 'New {title}',
	)
);
check( 'the form keeps the saved When, types and template when it sends bad ones', 'draft' === $form['default_when'] && array( 'post' ) === $form['post_types'] && '{title}' === $form['template'] && 'New {title}' === $form['product_template'] );
$none = Rizamo_Admin_Settings::sanitize( array( 'form' => '1', 'api_key' => 'rz_live_abc', 'profile_id' => 'prof_123', 'sharing_shown' => '1', 'default_when' => 'draft' ) );
check( 'the form with every type unticked shares none', array() === $none['post_types'] );
$types = Rizamo_Admin_Settings::sanitize( array( 'form' => '1', 'api_key' => 'rz_live_abc', 'profile_id' => 'prof_123', 'sharing_shown' => '1', 'post_types' => array( 'page', 'attachment', 'nope', 5 ), 'default_when' => 'draft' ) );
check( 'the form keeps only post types that can be shared', array( 'page' ) === $types['post_types'] );

// Discord in the settings form: the brand's accounts and a server's channels, as Rizamo answers them, kept.
$GLOBALS['rizamo_test_transients'][ Rizamo_Settings::ACCOUNTS_KEY . md5( 'prof_123' ) ] = array(
	array( 'id' => 'acc_d', 'network' => 'discord', 'handle' => 'Lumen', 'name' => 'Lumen', 'status' => 'connected', 'billing' => '', 'formats' => array() ),
	array( 'id' => 'acc_x', 'network' => 'x', 'handle' => '@lumen', 'name' => 'Lumen', 'status' => 'connected', 'billing' => '', 'formats' => array() ),
);
$channels = array(
	array( 'id' => '1180000000000000002', 'name' => 'general', 'kind' => 'text', 'category' => 'Lumen', 'canPost' => true, 'problem' => '', 'note' => '', 'tags' => array(), 'requiresTag' => false ),
	array(
		'id'          => '1180000000000000003',
		'name'        => 'menu-ideas',
		'kind'        => 'forum',
		'category'    => 'Lumen',
		'canPost'     => true,
		'problem'     => '',
		'note'        => '',
		'tags'        => array(
			array( 'id' => '1180000000000000101', 'name' => 'Breakfast', 'emoji' => '' ),
			array( 'id' => '1180000000000000102', 'name' => 'Drinks', 'emoji' => '' ),
		),
		'requiresTag' => true,
	),
	array( 'id' => '1180000000000000005', 'name' => 'photos', 'kind' => 'media', 'category' => '', 'canPost' => true, 'problem' => '', 'note' => '', 'tags' => array(), 'requiresTag' => false ),
	array( 'id' => '1180000000000000004', 'name' => 'staff', 'kind' => 'text', 'category' => '', 'canPost' => false, 'problem' => 'Rizamo\'s bot cannot see this channel.', 'note' => '', 'tags' => array(), 'requiresTag' => false ),
);
$GLOBALS['rizamo_test_transients'][ Rizamo_Discord::CACHE_KEY . md5( 'acc_d' ) ] = $channels;
$GLOBALS['rizamo_test_options']['rizamo_settings'] = $saved;
$form_base = array( 'form' => '1', 'api_key' => 'rz_live_abc', 'profile_id' => 'prof_123', 'discord_shown' => '1' );

$GLOBALS['rizamo_test_notices'] = array();
$forum = Rizamo_Admin_Settings::sanitize( array_merge( $form_base, array( 'discord' => array( 'acc_d' => array( 'channel' => '1180000000000000003', 'tags' => array( '1180000000000000003' => array( '1180000000000000101', '1180000000000000999' ), '1180000000000000002' => array( '1180000000000000102' ) ) ), 'acc_x' => array( 'channel' => '1180000000000000002' ) ) ) ) );
check( 'Discord form: a forum keeps only its own tags, and only Discord accounts get a channel', array( 'acc_d' => array( 'channel' => '1180000000000000003', 'tags' => array( '1180000000000000101' ) ) ) === $forum['discord'] && ! $GLOBALS['rizamo_test_notices'] );
$untagged = Rizamo_Admin_Settings::sanitize( array_merge( $form_base, array( 'discord' => array( 'acc_d' => array( 'channel' => '1180000000000000003' ) ) ) ) );
check( 'Discord form: a forum that asks for a tag is saved without one, with a warning', '1180000000000000003' === $untagged['discord']['acc_d']['channel'] && 1 === count( $GLOBALS['rizamo_test_notices'] ) );
$text = Rizamo_Admin_Settings::sanitize( array_merge( $form_base, array( 'discord' => array( 'acc_d' => array( 'channel' => '1180000000000000002', 'tags' => array( '1180000000000000002' => array( '1180000000000000101' ) ) ) ) ) ) );
check( 'Discord form: a text channel takes no tags', array( 'channel' => '1180000000000000002', 'tags' => array() ) === $text['discord']['acc_d'] );
$cleared = Rizamo_Admin_Settings::sanitize( array_merge( $form_base, array( 'discord' => array( 'acc_d' => array( 'channel' => '' ) ) ) ) );
check( 'Discord form: no channel clears the default', array() === $cleared['discord'] );
$unknown = Rizamo_Admin_Settings::sanitize( array_merge( $form_base, array( 'discord' => array( 'acc_d' => array( 'channel' => '1180000000000000777' ) ) ) ) );
$missing = Rizamo_Admin_Settings::sanitize( $form_base );
$garbled = Rizamo_Admin_Settings::sanitize( array_merge( $form_base, array( 'discord' => array( 'acc_d' => array( 'channel' => 'general' ) ) ) ) );
check( 'Discord form: a channel not in the server, none sent, or not an id keeps the saved one', $saved['discord'] === $unknown['discord'] && $saved['discord'] === $missing['discord'] && $saved['discord'] === $garbled['discord'] );
$GLOBALS['rizamo_test_options']['rizamo_settings'] = array_merge( $saved, array( 'discord' => array( 'acc_gone' => array( 'channel' => '1180000000000000002', 'tags' => array() ) ) ) );
$pruned = Rizamo_Admin_Settings::sanitize( $form_base );
check( 'Discord form: an account no longer in the brand loses its channel', array() === $pruned['discord'] );
$GLOBALS['rizamo_test_options']['rizamo_settings'] = $saved;

// What a share sends to Discord, checked against the server's channels.
$no_channel = Rizamo_Discord::target( 'acc_d', null, 'Title', '' );
$gone       = Rizamo_Discord::target( 'acc_d', array( 'channel' => '1180000000000000777', 'tags' => array() ), 'Title', '' );
$blocked    = Rizamo_Discord::target( 'acc_d', array( 'channel' => '1180000000000000004', 'tags' => array() ), 'Title', '' );
$no_tag     = Rizamo_Discord::target( 'acc_d', array( 'channel' => '1180000000000000003', 'tags' => array( '1180000000000000999' ) ), 'Title', 'image' );
$no_file    = Rizamo_Discord::target( 'acc_d', array( 'channel' => '1180000000000000005', 'tags' => array() ), 'Title', '' );
check( 'Discord share: no channel is not sent, and says where to pick one', 'Pick a Discord channel in Settings, Rizamo, or in this post.' === $no_channel['skip'] );
check( 'Discord share: a channel gone, one Rizamo cannot post in, a forum without its tag and a media channel without a file are not sent', isset( $gone['skip'], $blocked['skip'], $no_tag['skip'], $no_file['skip'] ) && false !== strpos( $blocked['skip'], 'cannot see' ) );
$plain = Rizamo_Discord::target( 'acc_d', array( 'channel' => '1180000000000000002', 'tags' => array( '1180000000000000101' ) ), 'Title', '' );
check( 'Discord share: a text channel gets its id alone', array( 'options' => array( 'channelId' => '1180000000000000002' ) ) === $plain );
$post = Rizamo_Discord::target( 'acc_d', array( 'channel' => '1180000000000000003', 'tags' => array( '1180000000000000999', '1180000000000000102' ) ), 'Title', '' );
check( 'Discord share: a forum post gets its title and the tags still in the channel', array( 'options' => array( 'channelId' => '1180000000000000003', 'title' => 'Title', 'tagIds' => array( '1180000000000000102' ) ) ) === $post );
$photo = Rizamo_Discord::target( 'acc_d', array( 'channel' => '1180000000000000005', 'tags' => array() ), 'Title', 'image' );
check( 'Discord share: a media channel post with a file gets its title', array( 'options' => array( 'channelId' => '1180000000000000005', 'title' => 'Title' ) ) === $photo );

Rizamo_Admin_Settings::init();
check( 'the cleaning is registered on init, for every request', isset( $GLOBALS['rizamo_test_hooks']['init'] ) && in_array( array( 'Rizamo_Admin_Settings', 'register' ), $GLOBALS['rizamo_test_hooks']['init'], true ) && ! isset( $GLOBALS['rizamo_test_hooks']['admin_init'] ) );

exit( $failed ? 1 : 0 );
