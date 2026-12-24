<?php
/**
 * The rename from RC Rocket (0.14.0): old wp-config constants, old filters,
 * the one-off copy of settings, the switch of WordPress to the new main file
 * and folder, the old drop-in, and updates from the renamed repository.
 */
require __DIR__ . '/stubs.php';

$tmp = sys_get_temp_dir() . '/rso-run13-' . getmypid();
@mkdir( $tmp . '/plugins/rhythm-speed-optimizer', 0777, true );
file_put_contents( $tmp . '/plugins/rhythm-speed-optimizer/rhythm-speed-optimizer.php', '<?php' );
define( 'WP_PLUGIN_DIR', $tmp . '/plugins' );
define( 'ARRAY_A', 'ARRAY_A' );
define( 'RHYTHMSPEED_FILE', '/wp/wp-content/plugins/rhythm-speed-optimizer/rhythm-speed-optimizer.php' );

$src = __DIR__ . '/../src';
require "$src/Autoloader.php";
RhythmSpeed\Autoloader::register( 'RhythmSpeed', $src );

use RhythmSpeed\Cache\Dropin;
use RhythmSpeed\Support\Legacy;
use RhythmSpeed\Support\Logger;
use RhythmSpeed\Update\Updater;

// ------------------------------------------------ WordPress bits this needs

function add_option( $k, $v, $d = '', $autoload = 'yes' ) {
	if ( array_key_exists( $k, $GLOBALS['options'] ) ) {
		return false;
	}
	$GLOBALS['options'][ $k ]  = $v;
	$GLOBALS['autoload'][ $k ] = $autoload;
	return true;
}
function maybe_unserialize( $v ) { return is_string( $v ) && ( 'b:0;' === $v || false !== @unserialize( $v ) ) ? unserialize( $v ) : $v; }
function wp_unschedule_hook( $h ) { $GLOBALS['unscheduled'][] = $h; return 1; }
function wp_cache_supports( $f ) { return true; }
function wp_cache_flush_group( $g ) { $GLOBALS['flushed'][] = $g; return true; }
function wp_cache_flush() { $GLOBALS['flushed'][] = '*'; return true; }
function is_multisite() { return false; }
function get_site_option( $k, $d = false ) { return $GLOBALS['site_options'][ $k ] ?? $d; }
function update_site_option( $k, $v ) { $GLOBALS['site_options'][ $k ] = $v; return true; }

final class FakeWpdb {
	public string $options  = 'wp_options';
	public string $postmeta = 'wp_postmeta';
	public array $meta      = [];

	public function esc_like( $s ) { return addcslashes( (string) $s, '_%\\' ); }
	public function prepare( $q, ...$a ) { return [ $q, $a ]; }

	public function get_results( $p, $o = null ) {
		$prefix = stripslashes( rtrim( (string) $p[1][0], '%' ) );
		$rows   = [];
		foreach ( $GLOBALS['options'] as $k => $v ) {
			if ( str_starts_with( $k, $prefix ) ) {
				$rows[] = [ 'option_name' => $k, 'option_value' => is_scalar( $v ) ? (string) $v : serialize( $v ), 'autoload' => $GLOBALS['autoload'][ $k ] ?? 'on' ];
			}
		}
		return $rows;
	}

	public function get_var( $p ) {
		return count( array_filter( $this->meta, static fn ( $r ) => $r[1] === $p[1][0] ) );
	}

	public function query( $p ) {
		[ $q, $a ] = $p;
		if ( str_starts_with( $q, 'INSERT' ) ) {
			foreach ( $this->meta as $r ) {
				if ( $r[1] === $a[1] ) {
					$this->meta[] = [ $r[0], $a[0], $r[2] ];
				}
			}
		}
		return 1;
	}
}

// ------------------------------------------------------------ constants

define( 'RC_ROCKET_CSS_KEY', 'old-key' );
define( 'RC_ROCKET_UPDATE_CHANNEL', 'beta' );
define( 'RHYTHM_SPEED_UPDATE_CHANNEL', 'stable' );
Legacy::bridge_constants();
ok( 'constants: an old wp-config constant still counts', defined( 'RHYTHM_SPEED_CSS_KEY' ) && 'old-key' === RHYTHM_SPEED_CSS_KEY );
ok( 'constants: the new name wins when both are set', 'stable' === RHYTHM_SPEED_UPDATE_CHANNEL );
ok( 'constants: nothing invented', ! defined( 'RHYTHM_SPEED_SAFE_MODE' ) );

// ------------------------------------------------------------ the copy

$GLOBALS['wpdb'] = new FakeWpdb();

$old_settings = [ 'cache' => [ 'enabled' => true ], 'general' => [ 'beta_updates' => true ] ];

$GLOBALS['options'] = [
	'rcrocket_settings'     => $old_settings,
	'rcrocket_history'      => [ [ 'at' => 1 ] ],
	'rcrocket_bad_url'      => [ '/x/' ],
	'rcrocket_font_index'   => [ '/wp/wp-content/uploads/rc-rocket/fonts/a.woff2' ],
	'rcrocket_dropin_version' => '0.13.0',
	'rcrocket_lcp'          => 'small',
	'rhythmspeed_lcp'       => 'already here',
	'blogname'              => 'Site',
];
$GLOBALS['autoload']['rcrocket_history'] = 'off';
$GLOBALS['wpdb']->meta = [
	[ 5, '_rcr_page_options', 'a:1:{s:5:"cache";b:0;}' ],
	[ 9, '_rcr_lcp', 'https://example.com/hero.jpg' ],
	[ 9, '_rcr_divi_modules', 'a:0:{}' ],
];

Legacy::migrate();

ok( 'copy: settings arrive under the new name', $old_settings === get_option( 'rhythmspeed_settings' ) );
ok( 'copy: the old row stays, for a rollback within the week', $old_settings === get_option( 'rcrocket_settings' ) );
ok( 'copy: history and safety data come along', [ [ 'at' => 1 ] ] === get_option( 'rhythmspeed_history' ) && [ '/x/' ] === get_option( 'rhythmspeed_bad_url' ) );
ok( 'copy: autoload is kept', 'no' === ( $GLOBALS['autoload']['rhythmspeed_history'] ?? '' ) && 'yes' === ( $GLOBALS['autoload']['rhythmspeed_settings'] ?? '' ) );
ok( 'copy: caches that point at old folders are rebuilt, not copied', false === get_option( 'rhythmspeed_font_index' ) );
ok( 'copy: the drop-in version is not copied, so the drop-in is replaced', false === get_option( 'rhythmspeed_dropin_version' ) );
ok( 'copy: a value already under the new name is not overwritten', 'already here' === get_option( 'rhythmspeed_lcp' ) );
ok( 'copy: other plugins\' options untouched', 'Site' === get_option( 'blogname' ) && false === get_option( 'rhythmspeed_blogname' ) );

$meta = array_map( static fn ( $r ) => $r[0] . ':' . $r[1], $GLOBALS['wpdb']->meta );
ok( 'copy: per-page switches come along', in_array( '5:_rso_page_options', $meta, true ) );
ok( 'copy: measured LCP images come along', in_array( '9:_rso_lcp', $meta, true ) );
ok( 'copy: the Divi module cache does not', ! in_array( '9:_rso_divi_modules', $meta, true ) );
ok( 'copy: the object cache forgets post meta', in_array( 'post_meta', $GLOBALS['flushed'] ?? [], true ) );

ok( 'copy: old scheduled events are removed', in_array( 'rc-rocket/preload/batch', $GLOBALS['unscheduled'] ?? [], true ) && in_array( 'rc-rocket/unused-css/build', $GLOBALS['unscheduled'] ?? [], true ) );
ok( 'copy: the week-later cleanup is scheduled', (bool) array_filter( $GLOBALS['scheduled'] ?? [], static fn ( $e ) => Legacy::CLEANUP_HOOK === $e[1] && $e[0] > time() + 6 * DAY_IN_SECONDS ) );
ok( 'copy: every cached page is cleared once WordPress is up', ! empty( $GLOBALS['actions']['init'] ) );
ok( 'copy: marked done', false !== get_option( Legacy::DONE_OPTION ) );

// Once only.
$GLOBALS['options']['rcrocket_settings'] = [ 'changed' => true ];
$GLOBALS['options']['rcrocket_keep_off'] = [ 1 ];
Legacy::migrate();
ok( 'copy: runs once', $old_settings === get_option( 'rhythmspeed_settings' ) && false === get_option( 'rhythmspeed_keep_off' ) );

// A fresh install has nothing to copy and schedules nothing.
$GLOBALS['options']   = [];
$GLOBALS['scheduled'] = [];
$GLOBALS['actions']   = [];
Legacy::migrate();
ok( 'fresh install: marked done', false !== get_option( Legacy::DONE_OPTION ) );
ok( 'fresh install: no cleanup, no purge', [] === $GLOBALS['scheduled'] && empty( $GLOBALS['actions']['init'] ) );

// ------------------------------------------------ which file WordPress loads

$GLOBALS['options']['active_plugins']           = [ 'akismet/akismet.php', 'rc-rocket/rc-rocket.php' ];
$GLOBALS['site_options']['auto_update_plugins'] = [ 'rc-rocket/rc-rocket.php', 'akismet/akismet.php' ];

ok( 'shim: switches WordPress to the new main file', Legacy::switch_basename( 'rc-rocket/rhythm-speed-optimizer.php' ) );
ok( 'shim: active list now names the new file', [ 'akismet/akismet.php', 'rc-rocket/rhythm-speed-optimizer.php' ] === get_option( 'active_plugins' ) );
ok( 'shim: auto-update choice follows', in_array( 'rc-rocket/rhythm-speed-optimizer.php', $GLOBALS['site_options']['auto_update_plugins'], true ) && ! in_array( 'rc-rocket/rc-rocket.php', $GLOBALS['site_options']['auto_update_plugins'], true ) );
ok( 'shim: second time changes nothing', ! Legacy::switch_basename( 'rc-rocket/rhythm-speed-optimizer.php' ) );

// The update that moves the folder.
$updater = new Updater( '/wp/wp-content/plugins/rc-rocket/rhythm-speed-optimizer.php', '0.14.0', new Logger( '/tmp/rso.log', false ) );
$updater->follow_folder_move( true, [ 'plugin' => 'rc-rocket/rhythm-speed-optimizer.php' ], [ 'destination_name' => 'rhythm-speed-optimizer' ] );
ok( 'move: WordPress follows the plugin to its new folder', [ 'akismet/akismet.php', 'rhythm-speed-optimizer/rhythm-speed-optimizer.php' ] === get_option( 'active_plugins' ) );
ok( 'move: auto-updates stay on', in_array( 'rhythm-speed-optimizer/rhythm-speed-optimizer.php', $GLOBALS['site_options']['auto_update_plugins'], true ) );

$GLOBALS['options']['active_plugins'] = [ 'rc-rocket/rhythm-speed-optimizer.php' ];
$updater->follow_folder_move( true, [ 'plugin' => 'akismet/akismet.php' ], [ 'destination_name' => 'rhythm-speed-optimizer' ] );
ok( 'move: another plugin\'s update changes nothing', [ 'rc-rocket/rhythm-speed-optimizer.php' ] === get_option( 'active_plugins' ) );
$updater->follow_folder_move( true, [ 'plugin' => 'rc-rocket/rhythm-speed-optimizer.php' ], [ 'destination_name' => 'somewhere-else' ] );
ok( 'move: nothing switched to a folder without the plugin in it', [ 'rc-rocket/rhythm-speed-optimizer.php' ] === get_option( 'active_plugins' ) );
$updater->follow_folder_move( new WP_Error( 'x', 'failed' ), [ 'plugin' => 'rc-rocket/rhythm-speed-optimizer.php' ], [ 'destination_name' => 'rhythm-speed-optimizer' ] );
ok( 'move: nothing switched after a failed install', [ 'rc-rocket/rhythm-speed-optimizer.php' ] === get_option( 'active_plugins' ) );

// A site whose copy sits in a folder with another name.
$GLOBALS['options']['active_plugins'] = [ 'rc-rocket-main/rc-rocket.php' ];
Legacy::switch_basename( 'rc-rocket-main/rhythm-speed-optimizer.php', [ 'rc-rocket-main/rc-rocket.php' ] );
ok( 'shim: works in a folder with another name too', [ 'rc-rocket-main/rhythm-speed-optimizer.php' ] === get_option( 'active_plugins' ) );
$odd = new Updater( '/wp/wp-content/plugins/rc-rocket-main/rhythm-speed-optimizer.php', '0.14.0', new Logger( '/tmp/rso.log', false ) );
$odd->follow_folder_move( true, [ 'plugin' => 'rc-rocket-main/rhythm-speed-optimizer.php' ], [ 'destination_name' => 'rhythm-speed-optimizer' ] );
ok( 'move: and the update moves it to the right folder', [ 'rhythm-speed-optimizer/rhythm-speed-optimizer.php' ] === get_option( 'active_plugins' ) );

// The download is unpacked into the new folder name, whatever the zip calls it.
$GLOBALS['wp_filesystem'] = new class() {
	public array $moves = [];
	public function move( $a, $b ) { $this->moves[] = [ $a, $b ]; return true; }
};
$to = $updater->fix_folder_name( '/tmp/upgrade/x/rc-rocket/', '/tmp/upgrade/x', null, [ 'plugin' => 'rc-rocket/rhythm-speed-optimizer.php' ] );
ok( 'unpack: into rhythm-speed-optimizer', '/tmp/upgrade/x/rhythm-speed-optimizer/' === $to );
$same = $updater->fix_folder_name( '/tmp/upgrade/y/rhythm-speed-optimizer/', '/tmp/upgrade/y', null, [ 'plugin' => 'rc-rocket/rhythm-speed-optimizer.php' ] );
ok( 'unpack: already right, left alone', '/tmp/upgrade/y/rhythm-speed-optimizer/' === $same && 1 === count( $GLOBALS['wp_filesystem']->moves ) );

// ---------------------------------------------- the renamed repository

$release = json_encode( [ [ 'tag_name' => 'v0.14.1', 'draft' => false, 'assets' => [ [ 'name' => 'rhythm-speed-optimizer-0.14.1.zip', 'browser_download_url' => 'https://github.com/x.zip' ] ] ] ] );
$GLOBALS['http'] = [
	'https://api.github.com/repos/HelloOhab/rhythm-speed-optimizer/releases?per_page=20' => [ 'code' => 404, 'body' => '{}' ],
	'https://api.github.com/repos/HelloOhab/rc-rocket/releases?per_page=20'              => [ 'code' => 200, 'body' => $release ],
];
$beta = new Updater( RHYTHMSPEED_FILE, '0.14.0', new Logger( '/tmp/rso.log', false ) );
define( 'RHYTHM_SPEED_FORCE_BETA_FOR_TEST', true );
$found = ( new ReflectionMethod( $beta, 'from_repository' ) )->invoke( $beta, 'releases?per_page=20' );
ok( 'repository: before the rename, the old name still answers', $found === $release );
$GLOBALS['http']['https://api.github.com/repos/HelloOhab/rhythm-speed-optimizer/releases?per_page=20'] = [ 'code' => 200, 'body' => '[]' ];
$GLOBALS['http_log'] = [];
$found = ( new ReflectionMethod( $beta, 'from_repository' ) )->invoke( $beta, 'releases?per_page=20' );
ok( 'repository: after it, the new name is used and the old one not asked', '[]' === $found && 1 === count( $GLOBALS['http_log'] ) );

// ------------------------------------------------ the drop-in and filters

ok( 'drop-in: the old cache file finds the class by its old name', class_exists( 'RhythmSpeed\Cache\Key' ) && class_exists( 'RCRocket\Cache\Key', false ) );
ok( 'drop-in: same class, not a copy', ( new ReflectionClass( 'RCRocket\Cache\Key' ) )->getName() === 'RhythmSpeed\Cache\Key' );

$config_line = "<?php\ndefine( 'WP_CACHE', true ); // Added by RC Rocket.\n\$x = 1;\n";
ok( 'wp-config: the old marked line is recognized as ours', "<?php\n\$x = 1;\n" === preg_replace( Legacy::marker_pattern(), '', $config_line ) );
ok( 'wp-config: and the new one', "<?php\n" === preg_replace( Legacy::marker_pattern(), '', "<?php\ndefine( 'WP_CACHE', true ); // Added by Rhythm Speed Optimizer.\n" ) );

$GLOBALS['stub_run_filters'] = true;
add_filter( 'rcrocket_cache_reject_user_agents', static fn ( $a ) => array_merge( $a, [ [ 'agent' => 'GPTBot', 'by' => 'Scale with AI' ] ] ) );
add_filter( 'rhythmspeed_cache_reject_user_agents', static fn ( $a ) => array_merge( $a, [ [ 'agent' => 'ClaudeBot', 'by' => 'New' ] ] ) );
$agents = array_column( Dropin::extra_agents(), 'agent' );
ok( 'filter: agents added through the old filter name still skip the cache', in_array( 'GPTBot', $agents, true ) );
ok( 'filter: and through the new one', in_array( 'ClaudeBot', $agents, true ) );

$GLOBALS['actions'] = [];
Legacy::hooks();
ok( 'actions: the old purge actions are forwarded', isset( $GLOBALS['actions']['rc-rocket/purge/all'], $GLOBALS['actions']['rc-rocket/purge/url'], $GLOBALS['actions']['rc-rocket/purge/key'] ) );
ok( 'actions: the old "refresh cache config" call still works', isset( $GLOBALS['actions']['rcrocket_refresh_cache_config'] ) );

$asked = new ReflectionMethod( RhythmSpeed\Support\SafeMode::class, 'asked_in_url' );
$_GET  = [ 'rcr_safe' => '1' ];
ok( 'safe mode: the old ?rcr_safe=1 link still works', true === $asked->invoke( null ) );
$_GET  = [ 'rso_safe' => '1' ];
ok( 'safe mode: the new ?rso_safe=1', true === $asked->invoke( null ) );
$_GET  = [ 'rso_safe' => '0' ];
ok( 'safe mode: =0 is off', false === $asked->invoke( null ) );
$_GET  = [];

// ---------------------------------------------------------- the files

$root = dirname( __DIR__ );
$main = (string) file_get_contents( $root . '/rhythm-speed-optimizer.php' );
$shim = (string) file_get_contents( $root . '/rc-rocket.php' );
ok( 'files: the main file carries the header', str_contains( $main, 'Plugin Name:       Rhythm Speed Optimizer' ) );
ok( 'files: the old main file has no header, so it is not listed twice', ! str_contains( $shim, 'Plugin Name' ) );
ok( 'files: the old main file loads the new one', str_contains( $shim, "require_once __DIR__ . '/rhythm-speed-optimizer.php'" ) );
$dropin = (string) file_get_contents( $root . '/dropins/advanced-cache.php' );
ok( 'files: the drop-in still honours the old safe-mode constant', str_contains( $dropin, "defined( 'RC_ROCKET_SAFE_MODE' )" ) );
ok( 'files: the drop-in looks in both folders', str_contains( $dropin, "[ 'rhythm-speed-optimizer', 'rc-rocket' ]" ) );

// Nothing else in the code still says the old name.
$hits = [];
$it   = new RecursiveIteratorIterator( new RecursiveDirectoryIterator( $root . '/src', FilesystemIterator::SKIP_DOTS ) );
foreach ( $it as $file ) {
	if ( 'Legacy.php' === $file->getFilename() || ! str_ends_with( $file->getFilename(), '.php' ) ) {
		continue;
	}
	$text = (string) file_get_contents( $file->getPathname() );
	$text = str_replace( [ 'Legacy::', "'RCRocket\\\\Cache\\\\Key'" ], '', $text );
	if ( preg_match( '/rc[ _-]?rocket|rcrocket|\brcr[-_]/i', $text, $m ) ) {
		$hits[] = $file->getFilename() . ': ' . $m[0];
	}
}
ok( 'files: the old name appears only in the compatibility code', [] === $hits, implode( ', ', $hits ) );

@unlink( $tmp . '/plugins/rhythm-speed-optimizer/rhythm-speed-optimizer.php' );
@rmdir( $tmp . '/plugins/rhythm-speed-optimizer' );
@rmdir( $tmp . '/plugins' );
@rmdir( $tmp );

report();
