<?php
/**
 * The plugin's main file is now rhythm-speed-optimizer.php.
 *
 * Sites updated from 0.13 or older still have WordPress pointed at this
 * file. It loads the real one and points WordPress there, once. There is no
 * plugin header here, so it is never listed as a second plugin.
 *
 * @package RhythmSpeed
 */

declare( strict_types=1 );

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once __DIR__ . '/rhythm-speed-optimizer.php';

if ( class_exists( \RhythmSpeed\Support\Legacy::class ) ) {
	\RhythmSpeed\Support\Legacy::switch_basename( plugin_basename( __DIR__ . '/rhythm-speed-optimizer.php' ), [ plugin_basename( __FILE__ ) ] );
}
