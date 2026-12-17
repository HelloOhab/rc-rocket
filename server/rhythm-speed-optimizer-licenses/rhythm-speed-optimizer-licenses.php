<?php
/**
 * Plugin Name:       Rhythm Speed Optimizer Licenses
 * Plugin URI:        https://rhythmco.com/
 * Description:       Gives every client site its own license key and delivers Rhythm Speed Optimizer updates to sites with a valid one. Install on one site only: ours.
 * Version:           1.0.0
 * Requires at least: 6.5
 * Requires PHP:      8.1
 * Author:            Abdul
 * License:           GPL-2.0-or-later
 * Text Domain:       rhythm-speed-optimizer-licenses
 * Update URI:        false
 *
 * There is no uninstall.php on purpose: deleting this plugin by mistake must
 * not delete the keys about 100 sites depend on.
 *
 * @package RhythmLicenses
 */

declare( strict_types=1 );

namespace RhythmLicenses;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

const VERSION = '1.0.0';

define( 'RSOL_FILE', __FILE__ );
define( 'RSOL_DIR', plugin_dir_path( __FILE__ ) );

require_once RSOL_DIR . 'includes/Licenses.php';
require_once RSOL_DIR . 'includes/Releases.php';
require_once RSOL_DIR . 'includes/Setup.php';
require_once RSOL_DIR . 'includes/Api.php';
require_once RSOL_DIR . 'includes/Admin.php';

register_activation_hook(
	__FILE__,
	static function (): void {
		Licenses::install();
		Releases::dir();
	}
);

add_action(
	'plugins_loaded',
	static function (): void {
		Licenses::maybe_upgrade();

		( new Api() )->hooks();

		if ( is_admin() ) {
			( new Admin() )->hooks();
		}
	}
);
