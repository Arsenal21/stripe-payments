<?php
/**
 * Checks that the plugin's version number is the same in the 4 places that a release changes:
 * - accept-stripe-payments.php: the "Version:" header and the WP_ASP_PLUGIN_VERSION constant.
 * - readme.txt: the "Stable tag:" line and the newest released heading in the changelog.
 *
 * A "= WIP x.y.z =" heading for the next version can be above the released one.
 *
 * Run: php tests/check-version.php (no WordPress needed). The exit code is 1 when a place is missing or different.
 */

$plugin_dir = dirname( __DIR__ ) . '/stripe-payments';
$plugin     = (string) file_get_contents( $plugin_dir . '/accept-stripe-payments.php' );
$readme     = (string) file_get_contents( $plugin_dir . '/readme.txt' );

$changelog_start = strpos( $readme, '== Changelog ==' );
$changelog       = false === $changelog_start ? '' : substr( $readme, $changelog_start );

function find_version( $pattern, $text ) {
	return preg_match( $pattern, $text, $m ) ? $m[1] : '';
}

$places = array(
	'accept-stripe-payments.php, "Version:" header'        => find_version( '/^[ \t*]*Version:[ \t]*(\S+)/m', $plugin ),
	'accept-stripe-payments.php, WP_ASP_PLUGIN_VERSION'    => find_version( '/define\(\s*[\'"]WP_ASP_PLUGIN_VERSION[\'"]\s*,\s*[\'"]([^\'"]+)[\'"]/', $plugin ),
	'readme.txt, "Stable tag:"'                            => find_version( '/^Stable tag:[ \t]*(\S+)/m', $readme ),
	'readme.txt, newest changelog heading (without "WIP")' => find_version( '/^= (\d[^\s=]*) =/m', $changelog ),
);

foreach ( $places as $place => $version ) {
	echo str_pad( '' === $version ? '(not found)' : $version, 14 ) . $place . "\n";
}

if ( in_array( '', $places, true ) || 1 !== count( array_unique( $places ) ) ) {
	echo "\nFAILED: the version number must be the same in all 4 places.\n";
	echo "If the changelog heading is the old version, check that \"WIP\" was removed from the new one.\n";
	exit( 1 );
}

echo "\nOK: the version number is the same in all 4 places.\n";
