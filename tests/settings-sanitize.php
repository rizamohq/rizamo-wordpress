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
function delete_transient( $key ) {
	return true;
}

$dir = dirname( __DIR__ ) . '/rizamo/includes/';
require $dir . 'class-rizamo-settings.php';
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
	)
);
check( 'values of the wrong type keep the saved settings', $saved === $wrong );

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

Rizamo_Admin_Settings::init();
check( 'the cleaning is registered on init, for every request', isset( $GLOBALS['rizamo_test_hooks']['init'] ) && in_array( array( 'Rizamo_Admin_Settings', 'register' ), $GLOBALS['rizamo_test_hooks']['init'], true ) && ! isset( $GLOBALS['rizamo_test_hooks']['admin_init'] ) );

exit( $failed ? 1 : 0 );
