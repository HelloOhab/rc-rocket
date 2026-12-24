<?php
require __DIR__ . '/stubs.php';
require __DIR__ . '/fixtures.php';
define( 'ET_CORE_VERSION', '4.27.4' );

$src = __DIR__ . '/../src';
require "$src/Autoloader.php";
RhythmSpeed\Autoloader::register( 'RhythmSpeed', $src );

use RhythmSpeed\Container;
use RhythmSpeed\Integrations\Divi;
use RhythmSpeed\Integrations\DiviOptimizer;
use RhythmSpeed\Media\MediaModule;
use RhythmSpeed\Js\JsModule;
use RhythmSpeed\Support\Context;
use RhythmSpeed\Support\Logger;
use RhythmSpeed\Support\SafeMode;
use RhythmSpeed\Support\Settings;

// Build a real container the way Plugin does, so wiring is exercised too.
$settings = new Settings();
$logger   = new Logger( '/tmp/rso.log', false );

$c = new Container();
$c->set( 'settings', fn() => $settings );
$c->set( 'logger', fn() => $logger );
$c->set( 'context', fn() => new Context() );
$c->set( 'safe_mode', fn( $c ) => new SafeMode( $c->get( 'settings' ) ) );
$c->set( 'divi', fn( $c ) => new Divi( $c->get( 'logger' ), [] ) );

$media = new MediaModule();
$js    = new JsModule();
$settings->add_defaults( 'media', $media->defaults() );
$settings->add_defaults( 'js', $js->defaults() );
$media->register( $c );
$js->register( $c );

ok( 'container: lazy service resolves', $c->get( 'media.video' ) instanceof RhythmSpeed\Media\Video );
ok( 'container: same instance is reused', $c->get( 'media.video' ) === $c->get( 'media.video' ) );
ok( 'container: unknown service throws', (function () use ( $c ) {
	try { $c->get( 'nope' ); return false; } catch ( \RuntimeException $e ) { return true; }
})() );

// ==================== 11. Media rewriting ====================

$reflect = new ReflectionMethod( MediaModule::class, 'rewrite' );
$reflect->setAccessible( true );
$GLOBALS['ctx'] = [ 'front_page' => true ];
$out = $reflect->invoke( $media, IMAGE_MARKUP, $c );

preg_match_all( '#<img\b[^>]*>#i', $out, $imgs );
$imgs = $imgs[0];

ok( 'media: first image is high priority', str_contains( $imgs[0], 'fetchpriority="high"' ), $imgs[0] );
ok( 'media: first image is not lazy', ! str_contains( $imgs[0], 'loading="lazy"' ) );
ok( 'media: second image is also eager', str_contains( $imgs[1], 'fetchpriority="high"' ) );
ok( 'media: excluded image is untouched', ! str_contains( $imgs[2], 'loading=' ), $imgs[2] );
ok( 'media: later image is lazy', str_contains( $imgs[3], 'loading="lazy"' ), $imgs[3] );
ok( 'media: existing dimensions are kept once', substr_count( $imgs[3], 'width=' ) === 1 );
ok( 'media: existing loading attribute is respected', ! str_contains( $imgs[4], 'loading="lazy"' ), $imgs[4] );
ok( 'media: iframes are lazy', str_contains( $out, '<iframe' ) && str_contains( $out, 'loading="lazy"' ) );
ok( 'media: decoding is set', str_contains( $out, 'decoding=' ) );

// Idempotence.
$twice = $reflect->invoke( $media, $out, $c );
ok( 'media: rewriting twice adds nothing', substr_count( $twice, 'fetchpriority="high"' ) === substr_count( $out, 'fetchpriority="high"' ),
	substr_count( $out, 'high' ) . ' vs ' . substr_count( $twice, 'high' ) );

// Malformed markup must not destroy the document.
$broken = '<body><img src="a.jpg" <img src="b.jpg"></body>';
$safe_out = $reflect->invoke( $media, $broken, $c );
ok( 'media: malformed markup survives', strlen( $safe_out ) >= strlen( $broken ) - 5 );

// On an HTTPS site the site's own http:// image addresses become https://;
// other hosts are left alone.
$sec = MediaModule::secure_own_urls( ' src="http://example.com/wp-content/uploads/logo.png" srcset="http://example.com/a.png 1x, http://cdn.other.com/b.png 2x"' );
ok( 'media: own http image becomes https', str_contains( $sec, 'src="https://example.com/wp-content/uploads/logo.png"' ) );
ok( 'media: own http srcset entry becomes https', str_contains( $sec, 'https://example.com/a.png 1x' ) );
ok( 'media: another host is left alone', str_contains( $sec, 'http://cdn.other.com/b.png' ) );
ok( 'media: a lookalike host is left alone', str_contains( MediaModule::secure_own_urls( ' src="http://example.com.evil.net/x.png"' ), 'http://example.com.evil.net' ) );

// ==================== 12. Script delay ====================

$settings->merge( [ 'js' => [ 'delay' => true, 'exclusions' => RhythmSpeed\Assets\Presets::js_exclusions() ] ] );
$delay = new ReflectionMethod( JsModule::class, 'delay_scripts' );
$delay->setAccessible( true );
$dout = $delay->invoke( $js, SCRIPT_MARKUP, $c );

ok( 'delay: jquery is never delayed', ! preg_match( '#<script type="rhythmspeed/delayed"[^>]*jquery\.min#', $dout ), 'jquery was delayed' );
ok( 'delay: divi custom script is never delayed', ! preg_match( '#rhythmspeed/delayed[^>]*divi-custom-script#', $dout ) );
ok( 'delay: our own beacon is never delayed', ! preg_match( '#rhythmspeed/delayed[^>]*rso-beacon#', $dout ) );
ok( 'delay: json-ld is never delayed', str_contains( $dout, 'application/ld+json' ) );
ok( 'delay: a third-party script is delayed', str_contains( $dout, 'rhythmspeed/delayed' ), 'nothing was delayed at all' );
ok( 'delay: delayed src is detached', ! preg_match( '#rhythmspeed/delayed[^>]*\ssrc=#', $dout ) );
ok( 'delay: loader is emitted once', substr_count( $dout, 'rso-delay-loader' ) === 1 );

// Divi 4 must never have inline scripts delayed.
ok( 'delay: divi 4 inline script is left alone',
	preg_match( '#<script>var inline#', $dout ) === 1, 'inline script was delayed on Divi 4' );

// Google Tag Manager and invisible reCAPTCHA v3 wait for the visitor, even
// on Divi; reCAPTCHA v2 (and its setup) and other inline code do not.
$settings->merge( [ 'js' => [ 'delay_tracking' => true ] ] );
$track = '<html><head><script>(function(w,d,s,l,i){w[l]=w[l]||[];w[l].push({\'gtm.start\':new Date().getTime(),event:\'gtm.js\'});j.src=\'https://www.googletagmanager.com/gtm.js?id=\'+i;})(window,document,\'script\',\'dataLayer\',\'GTM-X\');</script></head><body>'
	. '<script id="wpforms-recaptcha-js" src="https://www.google.com/recaptcha/api.js?render=KEY"></script>'
	. '<script id="wpforms-recaptcha-js-after">grecaptcha.ready(function(){});</script>'
	. '<script>var keep_me = 1;</script></body></html>';
$tout = $delay->invoke( $js, $track, $c );
ok( 'delay: tag manager snippet waits for the visitor', (bool) preg_match( '#<script type="rhythmspeed/delayed">\(function\(w,d,s,l,i\)#', $tout ) );
ok( 'delay: recaptcha v3 file waits', (bool) preg_match( '#rhythmspeed/delayed"[^>]*id="wpforms-recaptcha-js" data-rso-src=#', $tout ) );
ok( 'delay: recaptcha v3 setup moves with it', (bool) preg_match( '#rhythmspeed/delayed"[^>]*id="wpforms-recaptcha-js-after"#', $tout ) );
ok( 'delay: other inline scripts still run on time', str_contains( $tout, '<script>var keep_me = 1;</script>' ) );

// Meta Pixel and Hotjar snippets pasted into the page, as on a live Divi 4
// site: they wait for the visitor too, unless an on-time script needs them.
$hotjar = '<script>(function(h,o,t,j,a,r){h.hj=h.hj||function(){(h.hj.q=h.hj.q||[]).push(arguments)};h._hjSettings={hjid:2913522,hjsv:6};a=o.getElementsByTagName(\'head\')[0];r=o.createElement(\'script\');r.async=1;r.src=t+h._hjSettings.hjid+j+h._hjSettings.hjsv;a.appendChild(r);})(window,document,\'https://static.hotjar.com/c/hotjar-\',\'.js?sv=\');</script>';
$pixel  = '<script>!function(f,b,e,v,n,t,s){if(f.fbq)return;n=f.fbq=function(){n.callMethod?n.callMethod.apply(n,arguments):n.queue.push(arguments)};if(!f._fbq)f._fbq=n;n.push=n;n.loaded=!0;n.version=\'2.0\';n.queue=[];t=b.createElement(e);t.async=!0;t.src=v;s=b.getElementsByTagName(e)[0];s.parentNode.insertBefore(t,s)}(window,document,\'script\',\'https://connect.facebook.net/en_US/fbevents.js\');fbq(\'init\',\'123\');fbq(\'track\',\'PageView\');</script>';
$trk    = '<html><head>' . $hotjar . $pixel . '</head><body><script>var keep_me = 2;</script></body></html>';
$trko   = $delay->invoke( $js, $trk, $c );
ok( 'delay: hotjar snippet waits for the visitor', (bool) preg_match( '#<script type="rhythmspeed/delayed">\(function\(h,o,t,j,a,r\)#', $trko ), $trko );
ok( 'delay: meta pixel snippet waits for the visitor', (bool) preg_match( '#<script type="rhythmspeed/delayed">!function\(f,b,e,v,n,t,s\)#', $trko ), $trko );
ok( 'delay: the delay loader is added for them', str_contains( $trko, 'rso-delay-loader' ) );
ok( 'delay: unrelated inline code stays on time beside them', str_contains( $trko, '<script>var keep_me = 2;</script>' ) );

// Another script calls fbq on time: the Pixel must stay, Hotjar can still wait.
$needs  = str_replace( '<script>var keep_me = 2;</script>', '<script>document.addEventListener(\'wpformsAjaxSubmitSuccess\',function(){fbq(\'track\',\'Lead\');});</script>', $trk );
$needso = $delay->invoke( $js, $needs, $c );
ok( 'delay: pixel stays on time when another script calls fbq', str_contains( $needso, '<script>!function(f,b,e,v,n,t,s)' ), $needso );
ok( 'delay: hotjar still waits in that case', (bool) preg_match( '#<script type="rhythmspeed/delayed">\(function\(h,o,t,j,a,r\)#', $needso ) );

// And the reverse: a script talking to Hotjar keeps Hotjar on time only.
$hjneed  = str_replace( '<script>var keep_me = 2;</script>', '<script>hj(\'event\',\'quote_page\');</script>', $trk );
$hjneedo = $delay->invoke( $js, $hjneed, $c );
ok( 'delay: hotjar stays on time when another script calls hj', str_contains( $hjneedo, '<script>(function(h,o,t,j,a,r)' ), $hjneedo );
ok( 'delay: pixel still waits in that case', (bool) preg_match( '#<script type="rhythmspeed/delayed">!function\(f,b,e,v,n,t,s\)#', $hjneedo ) );

$settings->merge( [ 'js' => [ 'delay_tracking' => false ] ] );
$offo = $delay->invoke( $js, $trk, $c );
ok( 'delay: pixel and hotjar are on time with the setting off',
	str_contains( $offo, '<script>!function(f,b,e,v,n,t,s)' ) && str_contains( $offo, '<script>(function(h,o,t,j,a,r)' ) );
$settings->merge( [ 'js' => [ 'delay_tracking' => true ] ] );

$v2   = str_replace( 'api.js?render=KEY', 'api.js?onload=wpformsRecaptchaLoad&render=explicit', $track );
$v2o  = $delay->invoke( $js, $v2, $c );
ok( 'delay: recaptcha v2 file is left alone', ! preg_match( '#rhythmspeed/delayed"[^>]*id="wpforms-recaptcha-js"#', $v2o ) );
ok( 'delay: and so is its setup', ! preg_match( '#rhythmspeed/delayed"[^>]*id="wpforms-recaptcha-js-after"#', $v2o ) );

$settings->merge( [ 'js' => [ 'delay_tracking' => false ] ] );
ok( 'delay: tag manager is on time with the setting off', ! preg_match( '#rhythmspeed/delayed">\(function\(w,d,s,l,i\)#', $delay->invoke( $js, $track, $c ) ) );
$settings->merge( [ 'js' => [ 'delay_tracking' => true ] ] );

// ==================== 13. Divi optimizer ====================

$GLOBALS['ctx'] = [ 'singular' => true, 'object_id' => 5, 'post_type' => 'page' ];
$post = new WP_Post(); $post->ID = 5; $post->post_content = DIVI4_SHORTCODE;
$GLOBALS['posts'][5] = $post;

$divi = $c->get( 'divi' );
$opt  = new DiviOptimizer( $divi, new Context(), $logger, [ 'unload_modules' => true ] );

$modules = $opt->modules_in_play();
ok( 'optimizer: gallery module is detected', in_array( 'et_pb_gallery', $modules, true ), json_encode( $modules ) );
ok( 'optimizer: toggle module is detected', in_array( 'et_pb_toggle', $modules, true ) );
ok( 'optimizer: absent module is absent', ! in_array( 'et_pb_circle_counter', $modules, true ) );

$GLOBALS['dequeued'] = [];
$opt->unload();
ok( 'optimizer: unused circle counter library is dropped', in_array( 'script:easypiechart', $GLOBALS['dequeued'], true ),
	json_encode( $GLOBALS['dequeued'] ) );
ok( 'optimizer: lightbox is kept because a gallery is present', ! in_array( 'script:magnific-popup', $GLOBALS['dequeued'], true ) );
ok( 'optimizer: hashchange is kept because a toggle is present', ! in_array( 'script:hashchange', $GLOBALS['dequeued'], true ) );

// Failed detection must unload nothing at all.
$GLOBALS['posts'][5]->post_content = 'plain content, no builder';
$GLOBALS['post_meta'] = [];
$opt2 = new DiviOptimizer( $divi, new Context(), $logger, [ 'unload_modules' => true ] );
$GLOBALS['dequeued'] = [];
$opt2->unload();
ok( 'optimizer: no detection means no unloading', [] === $GLOBALS['dequeued'],
	'unloaded on an empty detection: ' . json_encode( $GLOBALS['dequeued'] ) );

report();
