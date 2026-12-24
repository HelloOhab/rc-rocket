<?php
/**
 * Extra user agents other plugins send past the page cache
 * (rhythmspeed_cache_reject_user_agents, 0.13.0): read when the config is
 * written, checked by the drop-in on every request, shown on the settings page.
 */
require __DIR__ . '/stubs.php';

$src = __DIR__ . '/../src';
require "$src/Autoloader.php";
RhythmSpeed\Autoloader::register( 'RhythmSpeed', $src );

use RhythmSpeed\Cache\Dropin;
use RhythmSpeed\Cache\Key;

$GLOBALS['stub_run_filters'] = true;

$gpt    = [ 'REQUEST_METHOD' => 'GET', 'REQUEST_URI' => '/about/', 'HTTP_HOST' => 'example.com', 'HTTPS' => 'on', 'HTTP_USER_AGENT' => 'Mozilla/5.0 AppleWebKit/537.36 (KHTML, like Gecko); compatible; GPTBot/1.2; +https://openai.com/gptbot' ];
$person = array_merge( $gpt, [ 'HTTP_USER_AGENT' => 'Mozilla/5.0 (Windows NT 10.0) Chrome/120' ] );
$google = array_merge( $gpt, [ 'HTTP_USER_AGENT' => 'Mozilla/5.0 (compatible; Googlebot/2.1; +http://www.google.com/bot.html)' ] );

// Nothing added: everything is cached as before.
ok( 'filter: none by default', [] === Dropin::extra_agents() );
$config = Key::config_defaults();
ok( 'config: extra_agents defaults to empty', [] === $config['extra_agents'] );
ok( 'drop-in: GPTBot cached without extras', null === Key::bypass_reason( $gpt, [], $config ) );

// Another plugin asks.
add_filter(
	'rhythmspeed_cache_reject_user_agents',
	static function ( $agents ) {
		$agents[] = [ 'agent' => 'GPTBot', 'by' => 'Scale with AI' ];
		$agents[] = [ 'agent' => 'ClaudeBot', 'by' => 'Scale with AI' ];
		$agents[] = [ 'agent' => 'gptbot', 'by' => 'Someone else' ];      // duplicate, any case
		$agents[] = 'PerplexityBot';                                          // plain string
		$agents[] = [ 'agent' => 'Mo', 'by' => 'Too short' ];                 // would match everyone
		$agents[] = [ 'agent' => "Evil<script>\n", 'by' => "<b>x</b>\n" ];    // cleaned
		$agents[] = 42;                                                       // ignored
		return $agents;
	}
);
$extra = Dropin::extra_agents();
ok( 'filter: entries cleaned and deduplicated', [
	[ 'agent' => 'GPTBot', 'by' => 'Scale with AI' ],
	[ 'agent' => 'ClaudeBot', 'by' => 'Scale with AI' ],
	[ 'agent' => 'PerplexityBot', 'by' => 'another plugin' ],
	[ 'agent' => 'Evilscript', 'by' => 'bx/b' ],
] === $extra, json_encode( $extra ) );

$config['extra_agents'] = $extra;
ok( 'drop-in: GPTBot skips the cache', 'excluded-agent' === Key::bypass_reason( $gpt, [], $config ) );
ok( 'drop-in: a person is still cached', null === Key::bypass_reason( $person, [], $config ) );
ok( 'drop-in: Googlebot is still cached', null === Key::bypass_reason( $google, [], $config ) );
ok( 'drop-in: the person\'s own list still works', 'excluded-agent' === Key::bypass_reason( array_merge( $gpt, [ 'HTTP_USER_AGENT' => 'facebookexternalhit/1.1' ] ), [], $config ) );
ok( 'drop-in: a broken extras value is ignored', null === Key::bypass_reason( $person, [], array_merge( $config, [ 'extra_agents' => 'GPTBot' ] ) ) );

// The config file carries them, so the drop-in sees them on the next request (no purge).
$dir = sys_get_temp_dir() . '/rhythmspeed-run12-' . getmypid();
@mkdir( $dir, 0777, true );
$dropin = new Dropin( $dir );
ok( 'config: written', $dropin->write_config( [ 'enabled' => true, 'excluded_agents' => [ 'facebookexternalhit' ] ] ) );
$written = include $dir . '/config.php';
ok( 'config: extra_agents written apart from the person\'s list', $extra === $written['extra_agents'] && [ 'facebookexternalhit' ] === $written['excluded_agents'] );
ok( 'config: a setting cannot smuggle extras in', true === $dropin->write_config( [ 'enabled' => true, 'extra_agents' => [ [ 'agent' => 'Mozilla', 'by' => 'x' ] ] ] ) && ( include $dir . '/config.php' )['extra_agents'] === $extra );

// Removed by the other plugin: gone at the next config write.
$GLOBALS['filters']['rhythmspeed_cache_reject_user_agents'] = [];
$dropin->write_config( [ 'enabled' => true ] );
ok( 'config: removed again', [] === ( include $dir . '/config.php' )['extra_agents'] );

foreach ( glob( $dir . '/{,.}*', GLOB_BRACE ) ?: [] as $f ) {
	if ( is_file( $f ) ) {
		@unlink( $f );
	}
}
@rmdir( $dir );

// Inside WordPress the same list decides whether a page is stored: a bot
// that skipped the cache in the drop-in does not write a copy either.
$module = (string) file_get_contents( __DIR__ . '/../src/Cache/CacheModule.php' );
ok( 'cache module: reads the same extra agents as the drop-in', str_contains( $module, "[ 'extra_agents' => Dropin::extra_agents() ]" ) );

// The settings page line names the agents and who added them.
// The shipped admin (assets/admin/app.js, plain JavaScript).
$js = (string) file_get_contents( __DIR__ . '/../assets/admin/app.js' );
ok( 'settings page: shows the extra agents and who added them', str_contains( $js, 'extraAgentsLine(x.extra_agents)' ) && str_contains( $js, '" (added by " + who + ")"' ) && str_contains( $js, 'createElement(K, { settings: t, update: b, status: s })' ) );
$rest = (string) file_get_contents( __DIR__ . '/../src/Admin/RestController.php' );
ok( 'status: extra_agents reported', str_contains( $rest, "'extra_agents' => \\RhythmSpeed\\Cache\\Dropin::extra_agents()" ) );
$plugin = (string) file_get_contents( __DIR__ . '/../src/Plugin.php' );
ok( 'action: rhythmspeed_refresh_cache_config writes the config again', str_contains( $plugin, "add_action( 'rhythmspeed_refresh_cache_config', [ \$this, 'refresh_cache_config' ] )" ) );

report();
