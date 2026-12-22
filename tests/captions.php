<?php
/**
 * Checks how captions are counted and what each network takes, against the lengths Rizamo's API counts
 * (tests/caption-lengths.json, which tests/captions.mjs checks the editor's script with too): run with
 * `php tests/captions.php`.
 */

define( 'ABSPATH', '/' );
function __( $text ) {
	return $text;
}
$dir = dirname( __DIR__ ) . '/rizamo/includes/';
require $dir . 'class-rizamo-networks.php';
require $dir . 'class-rizamo-discord.php';

$failed = 0;
function check( $name, $ok ) {
	global $failed;
	echo ( $ok ? 'ok   ' : 'FAIL ' ) . $name . "\n";
	$failed += $ok ? 0 : 1;
}

// Each network and the column of caption-lengths.json it counts as: Discord counts UTF-16 units, as Telegram does.
$columns = array(
	'x'        => 'x',
	'bluesky'  => 'bluesky',
	'telegram' => 'telegram',
	'discord'  => 'telegram',
);
foreach ( json_decode( file_get_contents( __DIR__ . '/caption-lengths.json' ), true ) as $case ) {
	foreach ( $columns as $network => $column ) {
		$case[ $network ] = $case[ $column ];
		$got              = Rizamo_Networks::length( $network, $case['text'] );
		// Without PHP's intl extension, or with an older PCRE, an accent typed as its own character or a Hindi conjunct
		// can count one more. Never less, so a caption is shortened early rather than refused.
		$marks = preg_match( '/[\x{0300}-\x{036F}\x{0900}-\x{097F}]/u', $case['text'] );
		$ok    = $marks ? $got >= $case[ $network ] && $got <= $case[ $network ] + 2 : $got === $case[ $network ];
		check( $network . ' counts ' . $case[ $network ] . ' (' . $got . '): ' . json_encode( $case['text'], JSON_UNESCAPED_UNICODE ), $ok );
	}
}

check( 'X takes 280, with a file or not', 280 === Rizamo_Networks::limit( 'x' ) && 280 === Rizamo_Networks::limit( 'x', 'image' ) );
check( 'Bluesky takes 300', 300 === Rizamo_Networks::limit( 'bluesky', 'video' ) );
check( 'Telegram takes 4,096, and 1,024 under a file', 4096 === Rizamo_Networks::limit( 'telegram' ) && 1024 === Rizamo_Networks::limit( 'telegram', 'image' ) && 1024 === Rizamo_Networks::limit( 'telegram', 'video' ) );
check( 'TikTok takes 4,000 with an image, 2,200 with a video', 4000 === Rizamo_Networks::limit( 'tiktok', 'image' ) && 2200 === Rizamo_Networks::limit( 'tiktok', 'video' ) );
check( 'Discord takes 2,000, with a file or not', 2000 === Rizamo_Networks::limit( 'discord' ) && 2000 === Rizamo_Networks::limit( 'discord', 'image' ) && 2000 === Rizamo_Networks::limit( 'discord', 'video' ) );
foreach ( array( 'x', 'bluesky', 'telegram', 'discord' ) as $network ) {
	check( $network . ' posts text alone', '' === Rizamo_Networks::media_problem( $network, '' ) );
	check( $network . ' takes an image', Rizamo_Networks::takes_media( $network, 'image' ) );
}
check( 'Discord takes a video', Rizamo_Networks::takes_media( 'discord', 'video' ) );

// A forum or media channel post's title: 100 UTF-16 units, an emoji never cut in two.
check( 'Discord title: up to 100 characters', str_repeat( 'é', 100 ) === Rizamo_Discord::title( str_repeat( 'é', 150 ) ) );
check( 'Discord title: an emoji counts 2', str_repeat( '😀', 50 ) === Rizamo_Discord::title( str_repeat( '😀', 60 ) ) );
check( 'Discord title: an emoji that would pass 100 is left out', 'a' . str_repeat( '😀', 49 ) === Rizamo_Discord::title( 'a' . str_repeat( '😀', 60 ) ) );
check( 'Discord title: without a title, the caption\'s first line, then the site', 'First line' === Rizamo_Discord::title( '', "First line\nSecond", 'Site' ) && 'Site' === Rizamo_Discord::title( ' ', '', 'Site' ) );
check( 'Discord title: no space left at the end of a cut', str_repeat( 'x', 99 ) === Rizamo_Discord::title( str_repeat( 'x', 99 ) . ' yes' ) );
check( 'only X is paid', array( 'x' ) === array_values( array_filter( array_keys( Rizamo_Networks::all() ), array( 'Rizamo_Networks', 'is_paid' ) ) ) );

exit( $failed ? 1 : 0 );
