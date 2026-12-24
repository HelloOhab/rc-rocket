<?php
require __DIR__ . '/stubs.php';

$src = __DIR__ . '/../src';
require "$src/Autoloader.php";
RhythmSpeed\Autoloader::register( 'RhythmSpeed', $src );

use RhythmSpeed\Support\Logger;
use RhythmSpeed\Update\Updater;

$logger = new Logger( '/tmp/rso.log', false );
$file   = '/wp/wp-content/plugins/rhythm-speed-optimizer/rhythm-speed-optimizer.php';

// ============ 24. Updater ============

// No wp-config.php lines at all: updates come from the public repository,
// like any other plugin, and the channel follows the plugin's own setting.
$settings = new RhythmSpeed\Support\Settings();
$settings->add_defaults( 'general', [ 'beta_updates' => false ] );
$u = new Updater( $file, '0.5.1', $logger, $settings );
ok( 'update: works with nothing in wp-config.php', $u->configured() );
ok( 'update: slug is the plugin folder', 'rhythm-speed-optimizer' === $u->slug(), $u->slug() );
ok( 'update: basename is folder/file', 'rhythm-speed-optimizer/rhythm-speed-optimizer.php' === $u->basename(), $u->basename() );

$report = $u->report();
ok( 'update: report names the built-in repository', 'github:HelloOhab/rhythm-speed-optimizer' === $report['source'], (string) $report['source'] );
ok( 'update: stable unless the site opts in', 'stable' === $u->channel() );
$settings->set( 'general.beta_updates', true );
ok( 'update: "Get test versions early" puts the site on beta', 'beta' === $u->channel() );
$settings->set( 'general.beta_updates', false );
ok( 'update: and unticking it puts it back on stable', 'stable' === $u->channel() );
// Settings copied from a test site must not move a client site to beta.
$settings->import( json_encode( [ 'general' => [ 'beta_updates' => true ] ] ) );
ok( 'update: importing settings keeps this site\'s channel', 'stable' === $u->channel() );
ok( 'update: an updater without settings stays stable', 'stable' === ( new Updater( $file, '0.5.1', $logger ) )->channel() );

// A manifest source, served from a local file through the stubbed fetcher.
define( 'RHYTHM_SPEED_UPDATE_URL', 'https://updates.example.com/rhythm-speed-optimizer.json' );
$u2 = new Updater( $file, '0.5.1', $logger );
ok( 'update: configured once a url exists', $u2->configured() );
ok( 'update: a manifest in wp-config.php wins over the built-in repository',
	'https://updates.example.com/rhythm-speed-optimizer.json' === $u2->report()['source'], (string) $u2->report()['source'] );

// With no network the check must fail quietly, never fatally, and never claim
// an update exists.
$r = $u2->report();
ok( 'update: a failed check reports no update', false === $r['update'] );
ok( 'update: a failed check does not invent a version', null === $r['available'] );

// The transient must inject nothing when there is no release.
$transient = (object) [ 'response' => [], 'no_update' => [] ];
$out = $u2->inject( $transient );
ok( 'update: nothing injected without a release', [] === $out->response );

// Right after an update the old code is still running: the version on disk
// (WordPress's "checked" list) decides, not the constant in memory.
set_site_transient( 'rhythmspeed_update_check', [
	'version' => '0.12.5', 'package' => 'https://example.com/rhythm-speed-optimizer-0.12.5.zip', 'requires' => '6.5',
	'requires_php' => '8.1', 'tested' => '7.1', 'changelog' => '', 'url' => '', 'description' => '',
], 3600 );
$stale    = new Updater( $file, '0.12.4', $logger );
$after    = $stale->inject( (object) [ 'response' => [], 'no_update' => [], 'checked' => [ 'rhythm-speed-optimizer/rhythm-speed-optimizer.php' => '0.12.5' ] ] );
ok( 'update: the release just installed is not offered again', ! isset( $after->response['rhythm-speed-optimizer/rhythm-speed-optimizer.php'] ) && isset( $after->no_update['rhythm-speed-optimizer/rhythm-speed-optimizer.php'] ) );
$before   = $stale->inject( (object) [ 'response' => [], 'no_update' => [], 'checked' => [ 'rhythm-speed-optimizer/rhythm-speed-optimizer.php' => '0.12.4' ] ] );
ok( 'update: a newer release is still offered', isset( $before->response['rhythm-speed-optimizer/rhythm-speed-optimizer.php'] ) );
$nochk    = $stale->inject( (object) [ 'response' => [], 'no_update' => [] ] );
ok( 'update: without a checked list the running version is used', isset( $nochk->response['rhythm-speed-optimizer/rhythm-speed-optimizer.php'] ) );
delete_transient( 'rhythmspeed_update_check' );

// Non-objects must pass straight through: WordPress passes false early on.
ok( 'update: a false transient is returned untouched', false === $u2->inject( false ) );

// plugins_api must ignore other plugins entirely.
$other = (object) [ 'slug' => 'some-other-plugin' ];
ok( 'update: details ignores other plugins', 'untouched' === $u2->details( 'untouched', 'plugin_information', $other ) );
ok( 'update: details ignores other actions', 'untouched' === $u2->details( 'untouched', 'query_plugins', (object) [ 'slug' => 'rhythm-speed-optimizer' ] ) );

// Private download must not intercept anything it does not own.
ok( 'update: download filter ignores other packages',
	'reply' === $u2->download_private( 'reply', 'https://example.com/other.zip', null, [ 'plugin' => 'other/other.php' ] ) );

// Folder renaming must not touch another plugin's install.
ok( 'update: folder fix ignores other plugins',
	'/tmp/src/' === $u2->fix_folder_name( '/tmp/src/', '/tmp/', null, [ 'plugin' => 'other/other.php' ] ) );

// Automatic updates follow WordPress's own per-plugin toggle unless forced.
$item = (object) [ 'plugin' => 'rhythm-speed-optimizer/rhythm-speed-optimizer.php' ];
ok( 'update: auto update follows the plugin toggle',
	false === $u2->allow_auto_update( false, $item ) && true === $u2->allow_auto_update( true, $item ) );

$other_item = (object) [ 'plugin' => 'other/other.php' ];
ok( 'update: auto update decision for others is untouched', 'keep' === $u2->allow_auto_update( 'keep', $other_item ) );

// Release channels: stable by default; beta picks the highest version among
// recent releases, pre-releases included, and never a draft.
ok( 'update: channel is stable by default', 'stable' === $u2->channel() );
$releases = json_encode( [
	[ 'tag_name' => 'v0.13.0', 'draft' => true, 'prerelease' => false ],
	[ 'tag_name' => 'v0.12.1', 'draft' => false, 'prerelease' => true ],
	[ 'tag_name' => 'v0.12.0', 'draft' => false, 'prerelease' => false ],
	[ 'tag_name' => 'v0.9.0', 'draft' => false, 'prerelease' => false ],
] );
ok( 'update: beta takes the newest pre-release and skips drafts', 'v0.12.1' === ( $u2->newest_release( $releases )['tag_name'] ?? '' ) );
ok( 'update: beta survives a malformed list', null === $u2->newest_release( '{"message":"Not Found"}' ) );
define( 'RHYTHM_SPEED_UPDATE_CHANNEL', 'beta' );
ok( 'update: channel follows the constant', 'beta' === $u2->channel() );
ok( 'update: the constant beats the setting', 'beta' === $u->channel() );
ok( 'update: and the System check says so', true === $u->report()['channel_locked'] );

report();
