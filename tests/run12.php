<?php
/**
 * License keys: the site's side (src/Update/License.php) against a scripted
 * server, and the server's rules about which site a key covers.
 */
require __DIR__ . '/stubs.php';

// Must be defined before the plugin asks for it: an old wp-config.php line
// naming the repository that has since gone private.
define( 'RC_ROCKET_UPDATE_GITHUB', 'HelloOhab/rc-rocket' );

$src = __DIR__ . '/../src';
require "$src/Autoloader.php";
RCRocket\Autoloader::register( 'RCRocket', $src );
require __DIR__ . '/../server/rhythm-speed-optimizer-licenses/includes/Licenses.php';

use RCRocket\Support\Logger;
use RCRocket\Update\License;
use RCRocket\Update\Updater;
use RhythmLicenses\Licenses;

$file = '/wp/wp-content/plugins/rc-rocket/rc-rocket.php';
$dir  = sys_get_temp_dir() . '/rcr-license-' . getmypid();
mkdir( $dir );

$good    = 'RSO-AAAAA-BBBBB-CCCCC-DDDDD';
$release = [ 'version' => '9.0.0', 'package' => 'https://rhythmco.com/x.zip', 'requires' => '6.5', 'requires_php' => '8.1', 'tested' => '7.2', 'changelog' => '' ];

$check  = 'https://rhythmco.com/wp-json/rhythm-licenses/v1/check';
$server = static function ( array $answer, int $code = 200 ) use ( $check ): void {
	$GLOBALS['http_post'][ $check ] = [ 'code' => $code, 'body' => json_encode( $answer ) ];
	delete_site_transient( 'rcrocket_update_check' );
};
$updater = static fn( License $l ): Updater => new Updater( $file, '0.13.0', new Logger( '/tmp/rcr.log', false ), null, $l );

// ---- no key
$l = new License( $dir );
$u = $updater( $l );
ok( 'license: the retired repository in wp-config.php falls through to the license server', 'https://rhythmco.com' === $u->report()['source'] );
ok( 'license: no key means no update', null === $u->report()['available'] );
ok( 'license: and the server is not bothered', empty( $GLOBALS['http_posts'] ) );
ok( 'license: the plugins screen says so', '' !== $u->license_problem() );

// ---- typed keys
ok( 'license: nonsense is refused without asking', is_wp_error( $l->activate( 'hello', '0.13.0', 'stable' ) ) && empty( $GLOBALS['http_posts'] ) );
$server( [ 'status' => 'invalid', 'message' => 'No such key.' ] );
$r = $l->activate( $good, '0.13.0', 'stable' );
ok( 'license: the server\'s reason is passed on', is_wp_error( $r ) && 'No such key.' === $r->get_error_message() );
ok( 'license: a rejected key is not saved', '' === $l->key() );
$server( [ 'status' => 'active', 'message' => '', 'release' => $release ] );
ok( 'license: a good key is saved, however it was typed', true === $l->activate( ' ' . strtolower( $good ) . ' ', '0.13.0', 'stable' ) && $good === $l->key() );
ok( 'license: the full key never reaches a screen', ! str_contains( json_encode( $l->report() ), 'AAAAA' ) );
ok( 'license: the update is offered', true === $updater( $l )->report()['update'] );
ok( 'license: the site says who it is', 'https://example.com/' === end( $GLOBALS['http_posts'] )['args']['body']['url'] );

// ---- answers that must not install anything
$server( [ 'status' => 'off', 'message' => 'Switched off.', 'release' => $release ] );
$rep = $updater( $l )->report();
ok( 'license: switched off means no update, even if one is sent along', null === $rep['available'] && 'off' === $rep['license']['status'] );
ok( 'license: but the key is kept, so switching it back on is enough', $good === $l->key() );
$server( [ 'status' => 'active', 'release' => [ 'package' => 'http://rhythmco.com/x.zip' ] + $release ] );
ok( 'license: a package over plain HTTP is ignored', null === $updater( $l )->report()['available'] );
$server( [ 'message' => 'oops' ], 500 );
$rep = $updater( $l )->report();
ok( 'license: a broken server changes nothing about the license', null === $rep['available'] && 'active' === $rep['license']['status'] );
$GLOBALS['http_post'][ $check ] = [ 'code' => 200, 'body' => '<html>maintenance</html>' ];
delete_site_transient( 'rcrocket_update_check' );
ok( 'license: nor does a maintenance page', null === $updater( $l )->report()['available'] && 'active' === $l->report()['status'] );

// ---- the key inside the zip
$zip_key = 'RSO-EEEEE-FFFFF-GGGGG-HHHHH';
file_put_contents( "$dir/license-key.php", "<?php\nreturn '$zip_key';\n" );
ok( 'license: installing a zip with a key uses that key', $zip_key === $l->key() );
$fresh = $dir . '-fresh';
mkdir( $fresh );
file_put_contents( "$fresh/license-key.php", "<?php\nreturn 'RSO-JJJJJ-KKKKK-MMMMM-NNNNN';\n" );
$server( [ 'status' => 'active', 'message' => '', 'release' => $release ] );
set_site_transient( 'rcrocket_update_check', [ 'version' => false ], 3600 );
ok( 'license: a failed check from before the zip is not reused', true === $updater( new License( $fresh ) )->report()['update'] );
unlink( "$fresh/license-key.php" );
rmdir( $fresh );
$server( [ 'status' => 'active', 'message' => '', 'release' => null ] );
$l->activate( $good, '0.13.0', 'stable' );
ok( 'license: a key typed in later wins over the zip', $good === $l->key() );
$l->remove();
ok( 'license: a removed key is not brought back by the zip', '' === $l->key() );
file_put_contents( "$dir/license-key.php", "<?php\nreturn 'rubbish';\n" );
ok( 'license: rubbish in the zip is ignored', '' === $l->key() );

// ---- the server's rules
ok( 'server: www, case, scheme and path do not matter', 'example.com' === Licenses::normalize( ' HTTPS://www.Example.com/blog/ ' ) );
ok( 'server: junk is not a domain', '' === Licenses::normalize( 'not a domain!' ) && '' === Licenses::normalize( '' ) );
ok( 'server: a key covers its own site', Licenses::covers( 'example.com', 'example.com' ) );
ok( 'server: and its subdomains', Licenses::covers( 'example.com', 'shop.example.com' ) );
ok( 'server: and a staging copy', Licenses::covers( 'example.com', 'stg-example.kinsta.cloud' ) );
ok( 'server: but no other site', ! Licenses::covers( 'example.com', 'other.com' ) );
ok( 'server: nor one that only ends the same', ! Licenses::covers( 'example.com', 'badexample.com' ) && ! Licenses::covers( 'example.com', 'evilkinsta.cloud' ) );
$keys = array_map( static fn() => Licenses::new_key(), range( 1, 500 ) );
ok( 'server: its keys are ones the plugin accepts', $keys === array_map( [ License::class, 'clean' ], $keys ) && 500 === count( array_unique( $keys ) ) );

unlink( "$dir/license-key.php" );
rmdir( $dir );

report();
