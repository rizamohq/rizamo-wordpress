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

$failed = 0;
function check( $name, $ok ) {
	global $failed;
	echo ( $ok ? 'ok   ' : 'FAIL ' ) . $name . "\n";
	$failed += $ok ? 0 : 1;
}

foreach ( json_decode( file_get_contents( __DIR__ . '/caption-lengths.json' ), true ) as $case ) {
	foreach ( array( 'x', 'bluesky', 'telegram' ) as $network ) {
		$got = Rizamo_Networks::length( $network, $case['text'] );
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
foreach ( array( 'x', 'bluesky', 'telegram' ) as $network ) {
	check( $network . ' posts text alone', '' === Rizamo_Networks::media_problem( $network, '' ) );
	check( $network . ' takes an image', Rizamo_Networks::takes_media( $network, 'image' ) );
}
check( 'only X is paid', array( 'x' ) === array_values( array_filter( array_keys( Rizamo_Networks::all() ), array( 'Rizamo_Networks', 'is_paid' ) ) ) );

exit( $failed ? 1 : 0 );
