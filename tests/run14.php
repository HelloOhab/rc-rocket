<?php
/**
 * Shared exclusion lists (Support\RemoteLists) and the speed history
 * (Admin\SpeedHistory), 0.15.0.
 */
require __DIR__ . '/stubs.php';

$src = __DIR__ . '/../src';
require "$src/Autoloader.php";
RhythmSpeed\Autoloader::register( 'RhythmSpeed', $src );

use RhythmSpeed\Admin\SpeedHistory;
use RhythmSpeed\Media\MediaModule;
use RhythmSpeed\Support\Logger;
use RhythmSpeed\Support\RemoteLists;
use RhythmSpeed\Support\Settings;

function wp_rand( $a = 0, $b = 0 ) { return $a; }
define( 'RhythmSpeed\VERSION', '0.15.0' );

$logger = new Logger( '/tmp/rso.log', false );

// ------------------------------------------------------------ the file

$shipped = json_decode( (string) file_get_contents( __DIR__ . '/../lists/exclusions.json' ), true );
$parsed  = RemoteLists::parse( $shipped );
ok( 'file: the shipped list is valid', is_array( $parsed ) && '' !== $parsed['version'] );
ok( 'file: it has all three lists', isset( $parsed['lists']['delay_js'], $parsed['lists']['lazy_load'], $parsed['lists']['unused_css'] ) );
ok( 'file: cookie banners and call tracking are never delayed', in_array( 'cookieyes', $parsed['lists']['delay_js'], true ) && in_array( 'cdn.callrail.com', $parsed['lists']['delay_js'], true ) );

// ------------------------------------------------------------ checking

ok( 'parse: wrong schema refused', null === RemoteLists::parse( [ 'schema' => 2, 'delay_js' => [ 'abc' ] ] ) );
ok( 'parse: no schema refused', null === RemoteLists::parse( [ 'delay_js' => [ 'abc' ] ] ) );

$dirty = RemoteLists::parse(
	[
		'schema'     => 1,
		'version'    => '2027.01.01<script>',
		'delay_js'   => [ 'good-script', '  padded  ', 'ab', str_repeat( 'x', 201 ), '"><script>', "new\nline", 42, [ 'nested' ], 'good-script' ],
		'unused_css' => array_map( static fn ( $i ) => 'class-' . $i, range( 1, 400 ) ),
		'something'  => [ 'ignored' ],
	]
);
ok( 'parse: good entries kept, trimmed', [ 'good-script', 'padded' ] === $dirty['lists']['delay_js'] );
ok( 'parse: too short, too long, markup, line breaks, numbers and arrays dropped', 2 === count( $dirty['lists']['delay_js'] ) );
ok( 'parse: duplicates kept once', 1 === count( array_keys( $dirty['lists']['delay_js'], 'good-script', true ) ) );
ok( 'parse: at most 300 entries a list', 300 === count( $dirty['lists']['unused_css'] ) );
ok( 'parse: a missing list is empty', [] === $dirty['lists']['lazy_load'] );
ok( 'parse: unknown lists ignored', ! isset( $dirty['lists']['something'] ) );
ok( 'parse: the version is cleaned', '2027.01.01script' === $dirty['version'] );

// ------------------------------------------------------------ fetching

$settings = new Settings();
$settings->add_defaults( 'general', [ 'remote_lists' => true, 'speed_history' => true, 'preset' => 'recommended' ] );
$lists = new RemoteLists( $settings, $logger );

$good = json_encode( [ 'schema' => 1, 'version' => 'v2', 'delay_js' => [ 'cookieyes', 'new-banner' ], 'lazy_load' => [ 'hero-logo' ], 'unused_css' => [ 'popup-open' ] ] );
$GLOBALS['http'] = [ RemoteLists::SOURCES[0] => [ 'code' => 200, 'body' => $good ] ];

$result = $lists->refresh();
ok( 'fetch: stored', $result['ok'] && 'v2' === get_option( RemoteLists::OPTION )['version'] );
ok( 'fetch: a change is reported (the cache is cleared)', $result['changed'] );
ok( 'fetch: the same list again changes nothing', false === $lists->refresh()['changed'] );

RemoteLists::reset();
ok( 'use: the fetched list is what the site uses', [ 'cookieyes', 'new-banner' ] === RemoteLists::get( 'delay_js' ) );
ok( 'use: lazy-load exclusions reach the image check', MediaModule::excluded( '<img class="hero-logo" src="a.jpg">', array_merge( [], RemoteLists::get( 'lazy_load' ) ) ) );

// The repository under its new name is not there yet: the old name answers.
$GLOBALS['http'] = [
	RemoteLists::SOURCES[0] => [ 'code' => 404, 'body' => 'Not Found' ],
	RemoteLists::SOURCES[1] => [ 'code' => 200, 'body' => json_encode( [ 'schema' => 1, 'version' => 'v3', 'delay_js' => [ 'from-old-name' ] ] ) ],
];
$lists->refresh();
RemoteLists::reset();
ok( 'fetch: falls back to the old repository name', [ 'from-old-name' ] === RemoteLists::get( 'delay_js' ) );

// Broken answers keep the last good copy.
foreach (
	[
		'offline'      => [],
		'server error' => [ RemoteLists::SOURCES[0] => [ 'code' => 500, 'body' => '' ] ],
		'not JSON'     => [ RemoteLists::SOURCES[0] => [ 'code' => 200, 'body' => '<html>' ] ],
		'wrong schema' => [ RemoteLists::SOURCES[0] => [ 'code' => 200, 'body' => json_encode( [ 'schema' => 9 ] ) ] ],
		'too big'      => [ RemoteLists::SOURCES[0] => [ 'code' => 200, 'body' => json_encode( [ 'schema' => 1, 'delay_js' => [ str_repeat( 'a', 70000 ) ] ] ) ] ],
	] as $case => $http
) {
	$GLOBALS['http'] = $http;
	$r = $lists->refresh();
	RemoteLists::reset();
	ok( "fetch: $case keeps the last good copy", false === $r['ok'] && [ 'from-old-name' ] === RemoteLists::get( 'delay_js' ) && '' !== get_option( RemoteLists::OPTION )['error'] );
}

// Not HTTPS: never fetched.
$GLOBALS['stub_run_filters'] = true;
add_filter( 'rhythm-speed/lists/sources', static fn () => [ 'http://example.com/lists.json' ] );
$GLOBALS['http'] = [ 'http://example.com/lists.json' => [ 'code' => 200, 'body' => $good ] ];
$GLOBALS['http_log'] = [];
$r = $lists->refresh();
ok( 'fetch: a source that is not HTTPS is never asked', false === $r['ok'] && [] === $GLOBALS['http_log'] );
$GLOBALS['filters']['rhythm-speed/lists/sources'] = [];
$GLOBALS['stub_run_filters'] = false;

// Switched off: nothing used, nothing fetched.
$off = new Settings();
$off->add_defaults( 'general', [ 'remote_lists' => false ] );
ok( 'off: not enabled', false === ( new RemoteLists( $off, $logger ) )->enabled() );
ok( 'off: refresh does nothing', 'off' === ( new RemoteLists( $off, $logger ) )->refresh()['error'] );

$report = $lists->report();
ok( 'report: says which copy is in use and counts', 'fetched' === $report['using'] && 1 === $report['counts']['delay_js'] );

// The three places that use the lists.
$js    = (string) file_get_contents( "$src/Js/JsModule.php" );
$media = (string) file_get_contents( "$src/Media/MediaModule.php" );
$css   = (string) file_get_contents( "$src/Assets/UsedCss.php" );
ok( 'wiring: delay exclusions include the shared list', str_contains( $js, "RemoteLists::get( 'delay_js' )" ) );
ok( 'wiring: lazy-load exclusions include the shared list', str_contains( $media, "RemoteLists::get( 'lazy_load' )" ) );
ok( 'wiring: unused CSS keeps the shared classes, locally and on the service', 2 === substr_count( $css, "RemoteLists::get( 'unused_css' )" ) );
ok( 'wiring: a changed class list prepares page styles again', str_contains( $css, "'rhythm-speed/lists/changed'" ) );

// ---------------------------------------------------------- speed history

$psi = [
	'lighthouseResult'        => [
		'categories' => [ 'performance' => [ 'score' => 0.87 ] ],
		'audits'     => [
			'largest-contentful-paint' => [ 'numericValue' => 2412.6 ],
			'cumulative-layout-shift'  => [ 'numericValue' => 0.0213 ],
			'total-blocking-time'      => [ 'numericValue' => 180 ],
			'first-contentful-paint'   => [ 'numericValue' => 1100 ],
			'speed-index'              => [ 'numericValue' => 2900 ],
		],
	],
	'loadingExperience'       => [],
	'originLoadingExperience' => [
		'overall_category' => 'AVERAGE',
		'metrics'          => [
			'LARGEST_CONTENTFUL_PAINT_MS'   => [ 'percentile' => 2600 ],
			'INTERACTION_TO_NEXT_PAINT'     => [ 'percentile' => 210 ],
			'CUMULATIVE_LAYOUT_SHIFT_SCORE' => [ 'percentile' => 5 ],
		],
	],
];

$entry = SpeedHistory::entry( $psi, 'mobile', 'https://example.com/' );
ok( 'entry: score out of 100', 87 === $entry['score'] );
ok( 'entry: lab timings', 2412.6 === $entry['lab']['lcp'] && 0.021 === $entry['lab']['cls'] && 180.0 === $entry['lab']['tbt'] );
ok( 'entry: real visitors, for the whole site when the page has none', 'site' === $entry['field']['scope'] && 2600.0 === $entry['field']['lcp'] && 0.05 === $entry['field']['cls'] );
ok( 'entry: no score, no entry', null === SpeedHistory::entry( [ 'lighthouseResult' => [] ], 'mobile', 'x' ) );
ok( 'entry: no field data is fine', null === SpeedHistory::entry( [ 'lighthouseResult' => $psi['lighthouseResult'] ], 'desktop', 'x' )['field'] );

$speed = new SpeedHistory( $settings, $logger );
$api   = add_query_arg( array_map( 'rawurlencode', [ 'url' => 'https://example.com/', 'strategy' => 'mobile', 'category' => 'performance' ] ), 'https://www.googleapis.com/pagespeedonline/v5/runPagespeed' );

$GLOBALS['http'] = [ $api => [ 'code' => 200, 'body' => json_encode( $psi ) ] ];
$stored = $speed->test( 'mobile' );
ok( 'test: stored with the plugin version and level', is_array( $stored ) && '0.15.0' === $stored['version'] && 'recommended' === $stored['preset'] );
ok( 'test: the lock is released', false === get_transient( 'rhythmspeed_speed_running' ) );
ok( 'report: latest phone result', 87 === $speed->report()['latest']['mobile']['score'] );

$GLOBALS['http'] = [ $api => [ 'code' => 429, 'body' => '{}' ] ];
$limit = $speed->test( 'mobile' );
ok( 'test: without a key, the refusal says to add one', is_wp_error( $limit ) && str_contains( $limit->get_error_message(), 'Add a free Google PageSpeed key' ) );
ok( 'report: says there is no key', false === $speed->report()['has_key'] );
ok( 'test: a failure adds nothing to the history', 1 === count( $speed->history() ) );

set_transient( 'rhythmspeed_speed_running', 1, 60 );
ok( 'test: one at a time', is_wp_error( $speed->test( 'mobile' ) ) );
delete_transient( 'rhythmspeed_speed_running' );

$GLOBALS['http'] = [ $api => [ 'code' => 200, 'body' => json_encode( $psi ) ] ];
for ( $i = 0; $i < 110; $i++ ) {
	$speed->test( 'mobile' );
}
ok( 'history: a year kept, oldest dropped first', 104 === count( $speed->history() ) );

// With a key in the settings: sent to Google, kept out of exports.
$keyed = new Settings();
$keyed->add_defaults( 'general', [ 'speed_history' => true, 'psi_key' => 'AIzaTestKey123', 'preset' => 'recommended' ] );
$withkey = new SpeedHistory( $keyed, $logger );
$kapi    = add_query_arg( array_map( 'rawurlencode', [ 'url' => 'https://example.com/', 'strategy' => 'desktop', 'category' => 'performance', 'key' => 'AIzaTestKey123' ] ), 'https://www.googleapis.com/pagespeedonline/v5/runPagespeed' );
$GLOBALS['http'] = [ $kapi => [ 'code' => 200, 'body' => json_encode( $psi ) ] ];
ok( 'key: sent with the test', is_array( $withkey->test( 'desktop' ) ) );
ok( 'key: the report says a key is set, never what it is', true === $withkey->report()['has_key'] && ! str_contains( json_encode( $withkey->report() ), 'AIzaTestKey123' ) );
ok( 'key: left out of settings exports', ! str_contains( $keyed->export(), 'AIzaTestKey123' ) );

// ------------------------------------------- updates load all code first

$updater = new RhythmSpeed\Update\Updater( '/wp/wp-content/plugins/rhythm-speed-optimizer/rhythm-speed-optimizer.php', '0.15.0', $logger );
$count   = RhythmSpeed\Update\Updater::preload( $src, 'RhythmSpeed' );
$files   = count( iterator_to_array( new RecursiveIteratorIterator( new RecursiveDirectoryIterator( $src, FilesystemIterator::SKIP_DOTS ) ) ) );
ok( 'update: every class file is loaded before the files are replaced', $count === $files, "$count of $files" );
ok( 'update: hooked first, before the download', str_contains( (string) file_get_contents( "$src/Update/Updater.php" ), "add_filter( 'upgrader_pre_download', [ \$this, 'load_everything' ], 1, 4 );" ) );
ok( 'update: the download goes ahead unchanged', false === $updater->load_everything( false, 'x.zip', null, [ 'plugin' => 'akismet/akismet.php' ] ) );
ok( 'update: also before an uploaded zip replaces the plugin (no plugin name given)', str_contains( (string) file_get_contents( "$src/Update/Updater.php" ), "if ( '' === \$type || 'plugin' === \$type ) {" ) );

// -------------------------------------- scripts that ask to stay on time

$scalewithai = 'data-wp-strategy="defer" defer id="scalewithai-visits-js" data-no-optimize="1" data-no-defer="1" data-cfasync="false" data-pagespeed-no-defer nowprocket data-rcr-no-delay="1" src="https://example.com/wp-content/plugins/scalewithai/assets/visits.js"';
ok( 'on time: Scale with AI tracking (old attribute name) is never delayed', RhythmSpeed\Js\JsModule::asks_not_to_be_delayed( $scalewithai ) );
ok( 'on time: the old attribute alone is enough', RhythmSpeed\Js\JsModule::asks_not_to_be_delayed( 'id="x" data-rcr-no-delay="1" src="a.js"' ) );
ok( 'on time: data-no-optimize="1"', RhythmSpeed\Js\JsModule::asks_not_to_be_delayed( 'id="x" data-no-optimize="1" src="a.js"' ) );
ok( 'on time: nowprocket', RhythmSpeed\Js\JsModule::asks_not_to_be_delayed( 'id="x" nowprocket src="a.js"' ) );
ok( 'on time: data-no-optimize="0" does not count', ! RhythmSpeed\Js\JsModule::asks_not_to_be_delayed( 'id="x" data-no-optimize="0" src="a.js"' ) );
ok( 'on time: a file name containing the word does not count', ! RhythmSpeed\Js\JsModule::asks_not_to_be_delayed( 'id="x" src="/js/nowprocket-like.js"' ) );
ok( 'on time: an ordinary script can still be delayed', ! RhythmSpeed\Js\JsModule::asks_not_to_be_delayed( 'id="gtag" src="https://www.googletagmanager.com/gtag/js"' ) );
ok( 'on time: checked before any delay decision', str_contains( (string) file_get_contents( "$src/Js/JsModule.php" ), "if ( self::asks_not_to_be_delayed( \$attributes ) ) {" ) );

report();
