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
check( 'a submission without the form marker is cleaned', 'key' === $forged['api_key'] && '' === $forged['profile_id'] && array( 'postscript' ) === $forged['post_types'] && array( 'acc_2' ) === $forged['default_accounts'] && 'publish' === $forged['default_when'] && 'xhi' === $forged['template'] );
check( 'unknown fields are dropped', ! isset( $forged['unknown'] ) && ! isset( $forged['form'] ) );
check( 'fields it leaves out keep their saved value', '{title}' === $forged['product_template'] && false === $forged['short_links'] );

Rizamo_Settings::$writing = true;
$internal = Rizamo_Admin_Settings::sanitize( array_merge( $saved, array( 'default_accounts' => array( 'acc_9' ) ) ) );
Rizamo_Settings::$writing = false;
check( 'the plugin\'s own write keeps clean settings as they are', array_merge( $saved, array( 'default_accounts' => array( 'acc_9' ) ) ) === $internal );
check( 'a second pass changes nothing', Rizamo_Admin_Settings::sanitize( $internal ) === $internal );
check( 'a value that is not an array keeps the saved settings', Rizamo_Admin_Settings::sanitize( 'x' ) === $saved );

exit( $failed ? 1 : 0 );
