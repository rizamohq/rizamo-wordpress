<?php
/**
 * Checks what a Google Business post is sent as: an update, an event or an offer, with the fields Rizamo's API takes for
 * each (and refuses on the others): run with `php tests/google.php`.
 */

define( 'ABSPATH', '/' );
define( 'DAY_IN_SECONDS', 86400 );
function __( $text ) {
	return $text;
}
function sanitize_text_field( $text ) {
	return trim( preg_replace( '/\s+/', ' ', strip_tags( $text ) ) );
}
function sanitize_textarea_field( $text ) {
	return trim( strip_tags( $text ) );
}
function esc_url_raw( $url, $protocols = array() ) {
	return preg_match( '#^(' . implode( '|', $protocols ) . ')://#', $url ) ? $url : '';
}
function wp_timezone() {
	return new DateTimeZone( 'Europe/Lisbon' );
}
function get_the_title( $post ) {
	return $post->post_title;
}
function get_bloginfo() {
	return 'Cafe Lumen';
}
function apply_filters( $name, $value ) {
	return $value;
}
class Rizamo_Settings {}
class Rizamo_Captions {
	public static function plain( $html ) {
		return trim( strip_tags( $html ) );
	}
}
class Rizamo_WooCommerce {
	public static $sale = array(
		'start' => '',
		'end'   => '',
	);
	public static function sale_dates( $id ) {
		return self::$sale;
	}
}
$dir = dirname( __DIR__ ) . '/rizamo/includes/';
require $dir . 'class-rizamo-networks.php';
require $dir . 'class-rizamo-discord.php';
require $dir . 'class-rizamo-post-data.php';
require $dir . 'class-rizamo-publisher.php';

$failed = 0;
function check( $name, $ok ) {
	global $failed;
	echo ( $ok ? 'ok   ' : 'FAIL ' ) . $name . "\n";
	$failed += $ok ? 0 : 1;
}
function call( $method, ...$args ) {
	$m = new ReflectionMethod( 'Rizamo_Publisher', $method );
	if ( PHP_VERSION_ID < 80100 ) {
		$m->setAccessible( true );
	}
	return $m->invoke( null, ...$args );
}
/** The first target Rizamo gets for a post with these Google choices, its note, and whether it stays a draft. */
function sent( $google, $post = array(), $when = 'publish', $at = '' ) {
	$post  = (object) array_merge(
		array(
			'ID'         => 7,
			'post_type'  => 'post',
			'post_title' => 'Summer menu',
		),
		$post
	);
	$clean = Rizamo_Post_Data::clean( array( 'google' => $google ) );
	$share = array(
		'link'     => 'https://example.com/menu',
		'links'    => array(),
		'captions' => array( 'google' => 'Come by.' ),
		'media'    => array(
			'id'   => '',
			'type' => '',
		),
		'when'     => $when,
		'at'       => $at,
		'profile'  => 'prof_1',
		'google'   => call( 'google_choices', $post, $clean['google'], $at ),
	);
	return result( $share );
}
function result( $share ) {
	list( $body, $note, $draft ) = call( 'body', $share, 'acc_1', array( 'network' => 'google' ) );
	return array( $body['targets'][0], $note, $draft, $body );
}
$link = 'https://example.com/menu';

list( $target, $note, $draft ) = sent( array( 'button' => 'book' ) );
check( 'an update is as before: a button, no format', array( 'accountId' => 'acc_1', 'options' => array( 'google' => array( 'callToAction' => array( 'type' => 'book', 'url' => $link ) ) ) ) === $target && ! $draft );
list( $target ) = sent( array( 'button' => 'call', 'title' => 'Left over', 'start' => '2027-01-01T10:00', 'coupon' => 'X' ) );
check( 'an update never carries an event\'s fields', array( 'google' => array( 'callToAction' => array( 'type' => 'call' ) ) ) === $target['options'] );

list( $target, $note, $draft ) = sent( array( 'kind' => 'event', 'button' => 'sign_up', 'title' => 'Tasting', 'start' => '2027-07-10T18:00', 'end' => '2027-07-10T20:30' ) );
check( 'an event: its format, title and button', 'event' === $target['format'] && 'Tasting' === $target['options']['google']['title'] && 'sign_up' === $target['options']['google']['callToAction']['type'] );
check( 'its times go in UTC, from the site\'s time zone', '2027-07-10T17:00:00Z' === $target['options']['google']['startsAt'] && '2027-07-10T19:30:00Z' === $target['options']['google']['endsAt'] );
check( 'and it is no draft', ! $draft && '' === $note );

list( $target ) = sent( array( 'kind' => 'event', 'end' => '2027-01-10T20:00' ), array(), 'schedule', '2027-01-05T09:00:00Z' );
check( 'with no title and no start, the post\'s title and the time it goes out', 'Summer menu' === $target['options']['google']['title'] && '2027-01-05T09:00:00Z' === $target['options']['google']['startsAt'] );
list( $target ) = sent( array( 'kind' => 'event', 'end' => '2099-01-10T20:00' ) );
check( 'posted now, it starts now', abs( strtotime( $target['options']['google']['startsAt'] ) - time() ) < 5 );

list( $target, $note, $draft, $body ) = sent( array( 'kind' => 'event', 'title' => 'Tasting' ), array(), 'schedule', '2027-01-05T09:00:00Z' );
check( 'with no end it stays a draft, says why, and is not scheduled', $draft && '' !== $note && ! isset( $body['status'], $body['scheduledAt'] ) && ! isset( $target['options']['google']['endsAt'] ) );

list( $target, $note, $draft ) = sent( array( 'kind' => 'offer', 'button' => 'shop', 'end' => '2027-01-10T20:00' ) );
check( 'an offer has no button, and its link is the post\'s', 'offer' === $target['format'] && ! isset( $target['options']['google']['callToAction'] ) && $link === $target['options']['google']['redeemUrl'] && ! $draft );
list( $target ) = sent( array( 'kind' => 'offer', 'end' => '2027-01-10T20:00', 'coupon' => 'SUMMER10', 'redeem' => 'https://shop.example.com/a%20b?c=1', 'terms' => "One each.\nWhile stocks last." ) );
check( 'an offer\'s own code, link and terms', 'SUMMER10' === $target['options']['google']['couponCode'] && 'https://shop.example.com/a%20b?c=1' === $target['options']['google']['redeemUrl'] && "One each.\nWhile stocks last." === $target['options']['google']['terms'] );

Rizamo_WooCommerce::$sale = array(
	'start' => '2027-01-02T00:00:00',
	'end'   => '2027-01-09T23:59:59',
);
list( $target, $note, $draft ) = sent( array( 'kind' => 'offer' ), array( 'post_type' => 'product' ) );
check( 'a product\'s offer takes the dates of its sale', '2027-01-02T00:00:00Z' === $target['options']['google']['startsAt'] && '2027-01-09T23:59:59Z' === $target['options']['google']['endsAt'] && ! $draft );
list( $target ) = sent( array( 'kind' => 'offer', 'end' => '2027-01-05T12:00' ), array( 'post_type' => 'product' ) );
check( 'unless the person gave one', '2027-01-05T12:00:00Z' === $target['options']['google']['endsAt'] );
list( , , $draft ) = sent( array( 'kind' => 'event' ), array( 'post_type' => 'product' ) );
check( 'a product\'s event does not', $draft );

list( $target ) = sent( array( 'kind' => 'event', 'end' => '2027-01-10T20:00' ), array( 'post_title' => str_repeat( 'a', 57 ) . "\u{1F600}" . 'b' ) );
check( 'a long title is cut to 58, never inside an emoji', str_repeat( 'a', 57 ) === $target['options']['google']['title'] );
list( $target ) = sent( array( 'kind' => 'event', 'end' => '2027-01-10T20:00' ), array( 'post_title' => '' ) );
check( 'a post with no title gives the site\'s name', 'Cafe Lumen' === $target['options']['google']['title'] );

$clean = Rizamo_Post_Data::clean( array( 'google' => array( 'kind' => 'alert', 'button' => 'x', 'start' => 'tomorrow', 'end' => array(), 'title' => array( 'a' ), 'redeem' => 'javascript:alert(1)' ) ) );
check( 'values that are not valid are dropped', array( 'kind' => 'update', 'button' => 'learn_more', 'start' => '', 'end' => '', 'title' => '', 'coupon' => '', 'terms' => '', 'redeem' => '' ) === $clean['google'] );

$old = array(
	'link'     => $link,
	'links'    => array(),
	'captions' => array( 'google' => 'Hi.' ),
	'media'    => array(
		'id'   => '',
		'type' => '',
	),
	'when'     => 'publish',
	'at'       => '',
	'profile'  => 'prof_1',
	'google'   => array( 'button' => 'shop' ),
);
list( $target, , $draft ) = result( $old );
check( 'a share waiting since an older version still goes, as an update', ! isset( $target['format'] ) && 'shop' === $target['options']['google']['callToAction']['type'] && ! $draft );

exit( $failed ? 1 : 0 );
