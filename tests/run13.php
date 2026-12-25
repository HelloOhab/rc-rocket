<?php
/**
 * 0.14.1: an update of this plugin loads all of its classes before the files
 * are replaced, so the old code that still runs afterwards (on
 * upgrader_process_complete, at shutdown) never reads a class from the new
 * files. Reproduces the critical error of updating 0.12.9 straight to the
 * renamed 0.15.0, and shows it gone.
 */
require __DIR__ . '/stubs.php';

$root = sys_get_temp_dir() . '/rcr-run13-' . getmypid();
$dir  = "$root/plugins/rc-rocket";
@mkdir( $dir, 0777, true );
exec( 'cp -r ' . escapeshellarg( dirname( __DIR__ ) . '/src' ) . ' ' . escapeshellarg( "$dir/src" ) );

require "$dir/src/Autoloader.php";
RCRocket\Autoloader::register( 'RCRocket', "$dir/src" );

$updater = new RCRocket\Update\Updater( "$dir/rc-rocket.php", '0.14.1', new RCRocket\Support\Logger( '/tmp/rcr.log', false ) );

// Another plugin's update: nothing loaded.
$updater->load_everything( false, 'x.zip', null, [ 'plugin' => 'akismet/akismet.php' ] );
ok( 'other plugins: nothing preloaded', ! class_exists( 'RCRocket\Assets\CssPurger', false ) );

// Our update starts.
ok( 'hooked first, before the download', str_contains( (string) file_get_contents( dirname( __DIR__ ) . '/src/Update/Updater.php' ), "add_filter( 'upgrader_pre_download', [ \$this, 'load_everything' ], 1, 4 );" ) );
$reply = $updater->load_everything( false, 'x.zip', null, [ 'plugin' => plugin_basename( "$dir/rc-rocket.php" ) ] );
ok( 'the download goes ahead unchanged', false === $reply );
ok( 'every class is in memory', class_exists( 'RCRocket\Assets\CssPurger', false ) && class_exists( 'RCRocket\Support\Filesystem', false ) && interface_exists( 'RCRocket\Contracts\Module', false ) );

// WordPress swaps in a version whose classes have other names.
exec( 'rm -rf ' . escapeshellarg( "$dir/src" ) );
mkdir( "$dir/src/Support", 0777, true );
file_put_contents( "$dir/src/Support/Filesystem.php", "<?php\nnamespace RhythmSpeed\\Support;\nfinal class Filesystem {}\n" );

// The old code that still runs in this request.
$error = '';
try {
	RCRocket\Support\Filesystem::delete_tree( "$root/nothing-here" );
	new RCRocket\Assets\CssPurger( [], [] );
} catch ( Throwable $e ) {
	$error = $e->getMessage();
}
ok( 'after the swap the old code still runs: no critical error', '' === $error, $error );

exec( 'rm -rf ' . escapeshellarg( $root ) );

report();
