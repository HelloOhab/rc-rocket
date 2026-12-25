<?php
/**
 * Runs on delete, not deactivate. Removes every trace: options, transients,
 * post meta, cached pages, localized fonts and the drop-in.
 *
 * @package RhythmSpeed
 */

declare( strict_types=1 );

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

global $wpdb;

// Every option and transient the plugin writes is prefixed rhythmspeed_.
$rhythmspeed_like = $wpdb->esc_like( 'rhythmspeed_' ) . '%';

$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name LIKE %s", $rhythmspeed_like ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name LIKE %s OR option_name LIKE %s", '\_transient\_' . $rhythmspeed_like, '\_transient\_timeout\_' . $rhythmspeed_like ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name LIKE %s OR option_name LIKE %s", '\_site\_transient\_' . $rhythmspeed_like, '\_site\_transient\_timeout\_' . $rhythmspeed_like ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name LIKE %s OR option_name LIKE %s", '\_transient\_rso\_beacon\_%', '\_transient\_timeout\_rso\_beacon\_%' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->postmeta} WHERE meta_key IN ( %s, %s, %s )", '_rso_divi_modules', '_rso_lcp', '_rso_page_options' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name LIKE %s OR option_name LIKE %s", '\_transient\_rso\_lcp\_%', '\_transient\_timeout\_rso\_lcp\_%' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery

// Anything still stored under the plugin's old name (RC Rocket, up to 0.13),
// in case it is deleted within a week of updating.
$rhythmspeed_old = $wpdb->esc_like( 'rcrocket_' ) . '%';

$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name LIKE %s OR option_name LIKE %s OR option_name LIKE %s", $rhythmspeed_old, '\_transient\_' . $rhythmspeed_old, '\_transient\_timeout\_' . $rhythmspeed_old ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name LIKE %s OR option_name LIKE %s", '\_transient\_rcr\_%', '\_transient\_timeout\_rcr\_%' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->postmeta} WHERE meta_key IN ( %s, %s, %s )", '_rcr_divi_modules', '_rcr_lcp', '_rcr_page_options' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery

wp_cache_flush();

foreach ( [ 'rhythm-speed/cache/cleanup', 'rhythm-speed/preload/batch', 'rhythm-speed/fonts/refresh', 'rhythm-speed/fonts/localize', 'rhythm-speed/database/cleanup', 'rhythm-speed/host/deferred-purge', 'rhythm-speed/safe-mode/expired', 'rhythm-speed/unused-css/build', 'rhythm-speed/unused-css/cleanup', 'rhythm-speed/legacy/cleanup', 'rhythm-speed/lists/refresh', 'rhythm-speed/speed/test' ] as $rhythmspeed_hook ) {
	wp_unschedule_hook( $rhythmspeed_hook );
}

$rhythmspeed_delete_tree = static function ( string $dir ): void {
	if ( ! is_dir( $dir ) ) {
		return;
	}

	$items = new RecursiveIteratorIterator(
		new RecursiveDirectoryIterator( $dir, FilesystemIterator::SKIP_DOTS ),
		RecursiveIteratorIterator::CHILD_FIRST
	);

	foreach ( $items as $item ) {
		$item->isDir() ? @rmdir( $item->getPathname() ) : @unlink( $item->getPathname() ); // phpcs:ignore
	}

	@rmdir( $dir ); // phpcs:ignore
};

$rhythmspeed_delete_tree( defined( 'RHYTHM_SPEED_CACHE_DIR' ) ? (string) RHYTHM_SPEED_CACHE_DIR : WP_CONTENT_DIR . '/cache/rhythm-speed-optimizer' );

$rhythmspeed_uploads = wp_get_upload_dir();
$rhythmspeed_delete_tree( $rhythmspeed_uploads['basedir'] . '/rhythm-speed-optimizer' );
$rhythmspeed_delete_tree( $rhythmspeed_uploads['basedir'] . '/rc-rocket' );
$rhythmspeed_delete_tree( WP_CONTENT_DIR . '/cache/rc-rocket' );

$rhythmspeed_dropin = WP_CONTENT_DIR . '/advanced-cache.php';

if ( file_exists( $rhythmspeed_dropin ) && preg_match( '/(Rhythm Speed Optimizer|RC Rocket) advanced-cache drop-in/', (string) file_get_contents( $rhythmspeed_dropin ) ) ) {
	@unlink( $rhythmspeed_dropin ); // phpcs:ignore
}
