<?php
declare( strict_types=1 );

namespace RhythmSpeed\Support;

use RhythmSpeed\Plugin;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * The plugin was called RC Rocket up to 0.13. Every old name it still has to
 * understand lives in this class, so the rest of the code only knows the new
 * ones:
 *
 *   - wp-config.php constants (RC_ROCKET_*) keep working.
 *   - Other plugins' filters and actions under the old names keep working
 *     (Scale with AI adds user agents through the old filter).
 *   - Settings, page switches, history and safety data are copied to the new
 *     names once; a week later the old copies and folders are removed.
 *   - WordPress is pointed at the new main file, and at the new folder once
 *     an update has moved the plugin there.
 */
final class Legacy {

	/** The folder and main file sites have before the move. */
	public const SLUG      = 'rc-rocket';
	public const BASENAMES = [ 'rc-rocket/rc-rocket.php', 'rc-rocket/rhythm-speed-optimizer.php' ];

	/** Where releases came from before the repository was renamed. */
	public const REPOSITORY = 'HelloOhab/rc-rocket';

	/** The shared exclusion lists under the repository's old name. */
	public const LISTS_SOURCE = 'https://raw.githubusercontent.com/HelloOhab/rc-rocket/main/lists/exclusions.json';

	public const DROPIN_SIGNATURE = 'RC Rocket advanced-cache drop-in';
	public const WP_CONFIG_MARKER = 'Added by RC Rocket';

	/** Set by the old plugin's main file, so its presence means the old copy is loaded. */
	public const OLD_COPY_CONSTANT = 'RCROCKET_FILE';
	private const OLD_BASENAME_CONSTANT = 'RCROCKET_BASENAME';

	public const SAFE_ARG = 'rcr_safe';

	/** Other plugins print this to keep a script on time (Scale with AI does). */
	public const NO_DELAY_ATTRIBUTE = 'data-rcr-no-delay';

	public const REJECT_AGENTS_FILTER  = 'rcrocket_cache_reject_user_agents';
	public const REFRESH_CONFIG_ACTION = 'rcrocket_refresh_cache_config';

	/** Old action names other code may still call, and what they are now. */
	public const ACTIONS = [
		'rc-rocket/purge/all' => 'rhythm-speed/purge/all',
		'rc-rocket/purge/url' => 'rhythm-speed/purge/url',
		'rc-rocket/purge/key' => 'rhythm-speed/purge/key',
	];

	public const CONSTANTS = [ 'SAFE_MODE', 'CACHE_DIR', 'UPDATE_URL', 'UPDATE_GITHUB', 'UPDATE_TOKEN', 'UPDATE_CHANNEL', 'CSS_SERVICE', 'CSS_KEY' ];

	private const OPTION_PREFIX = 'rcrocket_';

	/**
	 * Caches and file indexes: rebuilt under the new names rather than
	 * copied, because they point at the old folders.
	 */
	private const NOT_COPIED = [
		'dropin_version', 'log_key', 'asset_index', 'font_index', 'font_pending', 'font_inline', 'font_inline_pending',
		'embed_posters', 'ucss_queue', 'ucss_index', 'preload_queue', 'preload_state', 'host_purge_at',
		'image_dimensions', 'image_dimensions_v2', 'update_check',
	];

	/** Post meta worth keeping: per-page switches and measured LCP images. */
	private const META = [
		'_rcr_page_options' => '_rso_page_options',
		'_rcr_lcp'          => '_rso_lcp',
	];

	private const OLD_CRON_HOOKS = [
		'rc-rocket/cache/cleanup', 'rc-rocket/preload/batch', 'rc-rocket/fonts/refresh', 'rc-rocket/fonts/localize',
		'rc-rocket/database/cleanup', 'rc-rocket/host/deferred-purge', 'rc-rocket/safe-mode/expired',
		'rc-rocket/unused-css/build', 'rc-rocket/unused-css/cleanup',
	];

	public const DONE_OPTION    = 'rhythmspeed_renamed';
	public const CLEANUP_HOOK   = 'rhythm-speed/legacy/cleanup';
	private const OLD_COPY_OPTION = 'rhythmspeed_remove_old_copy';
	private const CLEANUP_AFTER = 7 * DAY_IN_SECONDS;

	// ------------------------------------------------------------ constants

	/** RC_ROCKET_X in wp-config.php still means RHYTHM_SPEED_X. */
	public static function bridge_constants(): void {
		foreach ( self::CONSTANTS as $name ) {
			if ( ! defined( 'RHYTHM_SPEED_' . $name ) && defined( 'RC_ROCKET_' . $name ) ) {
				define( 'RHYTHM_SPEED_' . $name, constant( 'RC_ROCKET_' . $name ) );
			}
		}
	}

	// ----------------------------------------------------------------- hooks

	public static function hooks(): void {
		foreach ( self::ACTIONS as $old => $new ) {
			add_action(
				$old,
				static function ( ...$args ) use ( $new ): void {
					do_action( $new, ...$args );
				},
				10,
				5
			);
		}

		add_action( self::REFRESH_CONFIG_ACTION, static fn () => do_action( 'rhythmspeed_refresh_cache_config' ) );
		add_action( self::CLEANUP_HOOK, [ self::class, 'cleanup' ] );

		// Bookmarks to the old settings page.
		add_action(
			'admin_init',
			static function (): void {
				if ( self::SLUG === ( $_GET['page'] ?? '' ) && function_exists( 'wp_safe_redirect' ) ) { // phpcs:ignore WordPress.Security.NonceVerification
					wp_safe_redirect( admin_url( 'admin.php?page=rhythm-speed-optimizer' ) );
					exit;
				}

				self::remove_old_copy();
			}
		);
	}

	/** The old wp-config.php marker, for code that removes our line. */
	public static function marker_pattern(): string {
		return '/^.*Added by (?:Rhythm Speed Optimizer|RC Rocket).*$\R?/m';
	}

	// --------------------------------------------------------- one-off copy

	/**
	 * Runs once per site, before settings are read. Copies rather than
	 * moves, so a site rolled back to 0.13 within the week still has its
	 * settings.
	 */
	public static function migrate(): void {
		if ( false !== get_option( self::DONE_OPTION, false ) ) {
			return;
		}

		// Marked first: a failure halfway must not repeat on every request.
		update_option( self::DONE_OPTION, time(), true );

		global $wpdb;

		if ( ! isset( $wpdb ) || ! is_object( $wpdb ) ) {
			return;
		}

		$copied = self::copy_options( $wpdb );

		if ( 0 === $copied ) {
			return; // A fresh install: nothing was ever stored under the old names.
		}

		self::copy_meta( $wpdb );

		foreach ( self::OLD_CRON_HOOKS as $hook ) {
			wp_unschedule_hook( $hook );
		}

		self::rename_wp_config_marker();

		// Pages cached by the old version carry the old markup and point at
		// the old upload folder. The drop-in is replaced in this request
		// (Plugin::refresh_dropin), so the old folder serves nothing more.
		$old_cache = WP_CONTENT_DIR . '/cache/' . self::SLUG;

		if ( is_dir( $old_cache ) && realpath( $old_cache ) !== realpath( Paths::cache_dir() ) ) {
			Filesystem::delete_tree( $old_cache, false );
		}

		add_action( 'init', static fn () => do_action( 'rhythm-speed/purge/all', 'renamed' ), 99 );

		if ( function_exists( 'wp_schedule_single_event' ) && ! wp_next_scheduled( self::CLEANUP_HOOK ) ) {
			wp_schedule_single_event( time() + self::CLEANUP_AFTER, self::CLEANUP_HOOK );
		}
	}

	private static function copy_options( object $wpdb ): int {
		$rows = $wpdb->get_results(
			$wpdb->prepare( "SELECT option_name, option_value, autoload FROM {$wpdb->options} WHERE option_name LIKE %s", $wpdb->esc_like( self::OPTION_PREFIX ) . '%' ), // phpcs:ignore WordPress.DB
			ARRAY_A
		);

		$copied = 0;

		foreach ( (array) $rows as $row ) {
			$suffix = substr( (string) $row['option_name'], strlen( self::OPTION_PREFIX ) );
			$new    = 'rhythmspeed_' . $suffix;

			if ( '' === $suffix || in_array( $suffix, self::NOT_COPIED, true ) || false !== get_option( $new, false ) ) {
				continue;
			}

			$autoload = in_array( (string) $row['autoload'], [ 'no', 'off', 'auto-off' ], true ) ? 'no' : 'yes';

			add_option( $new, maybe_unserialize( $row['option_value'] ), '', $autoload );
			++$copied;
		}

		return $copied;
	}

	private static function copy_meta( object $wpdb ): void {
		foreach ( self::META as $old => $new ) {
			$present = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->postmeta} WHERE meta_key = %s", $new ) ); // phpcs:ignore WordPress.DB

			if ( $present > 0 ) {
				continue;
			}

			$wpdb->query( // phpcs:ignore WordPress.DB
				$wpdb->prepare( "INSERT INTO {$wpdb->postmeta} (post_id, meta_key, meta_value) SELECT post_id, %s, meta_value FROM {$wpdb->postmeta} WHERE meta_key = %s", $new, $old ) // phpcs:ignore WordPress.DB
			);
		}

		// A persistent object cache still holds each post's meta without the new keys.
		if ( function_exists( 'wp_cache_supports' ) && wp_cache_supports( 'flush_group' ) ) {
			wp_cache_flush_group( 'post_meta' );
		} elseif ( function_exists( 'wp_cache_flush' ) ) {
			wp_cache_flush();
		}
	}

	private static function rename_wp_config_marker(): void {
		foreach ( [ ABSPATH . 'wp-config.php', dirname( ABSPATH ) . '/wp-config.php' ] as $path ) {
			if ( ! is_readable( $path ) ) {
				continue;
			}

			$contents = (string) file_get_contents( $path );

			if ( str_contains( $contents, self::WP_CONFIG_MARKER ) && is_writable( $path ) ) {
				@file_put_contents( $path, str_replace( self::WP_CONFIG_MARKER, 'Added by Rhythm Speed Optimizer', $contents ), LOCK_EX ); // phpcs:ignore
			}

			return;
		}
	}

	/** A week after the copy: remove what the old version left. */
	public static function cleanup(): void {
		global $wpdb;

		if ( isset( $wpdb ) && is_object( $wpdb ) ) {
			$like = $wpdb->esc_like( self::OPTION_PREFIX ) . '%';

			$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name LIKE %s OR option_name LIKE %s OR option_name LIKE %s", $like, '\_transient\_' . $like, '\_transient\_timeout\_' . $like ) ); // phpcs:ignore WordPress.DB
			$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name LIKE %s OR option_name LIKE %s OR option_name LIKE %s OR option_name LIKE %s", '\_transient\_rcr\_%', '\_transient\_timeout\_rcr\_%', '\_site\_transient\_' . $like, '\_site\_transient\_timeout\_' . $like ) ); // phpcs:ignore WordPress.DB
			$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->postmeta} WHERE meta_key IN ( %s, %s, %s )", '_rcr_page_options', '_rcr_lcp', '_rcr_divi_modules' ) ); // phpcs:ignore WordPress.DB

			if ( function_exists( 'wp_cache_flush' ) ) {
				wp_cache_flush();
			}
		}

		foreach ( [ WP_CONTENT_DIR . '/cache/' . self::SLUG, wp_get_upload_dir()['basedir'] . '/' . self::SLUG ] as $dir ) {
			if ( is_dir( $dir ) && realpath( $dir ) !== realpath( Paths::cache_dir() ) ) {
				Filesystem::delete_tree( $dir, false );
			}
		}
	}

	// ------------------------------------------------- which file is active

	/**
	 * Point WordPress at $to wherever it still names an old main file:
	 * active plugins, network-active plugins and the auto-update list.
	 */
	public static function switch_basename( string $to, array $also = [] ): bool {
		$from    = array_values( array_diff( array_unique( array_merge( self::BASENAMES, $also ) ), [ $to ] ) );
		$changed = false;

		$active = (array) get_option( 'active_plugins', [] );
		$next   = array_map( static fn ( $p ) => in_array( $p, $from, true ) ? $to : $p, $active );

		if ( $next !== $active ) {
			$next = array_values( array_unique( $next ) );
			sort( $next );
			update_option( 'active_plugins', $next );
			$changed = true;
		}

		if ( function_exists( 'is_multisite' ) && is_multisite() ) {
			$network = (array) get_site_option( 'active_sitewide_plugins', [] );

			foreach ( $from as $old ) {
				if ( isset( $network[ $old ] ) ) {
					$network[ $to ] = $network[ $old ];
					unset( $network[ $old ] );
					$changed = true;
					update_site_option( 'active_sitewide_plugins', $network );
				}
			}
		}

		$auto = (array) get_site_option( 'auto_update_plugins', [] );

		if ( array_intersect( $from, $auto ) ) {
			$auto = array_values( array_unique( array_map( static fn ( $p ) => in_array( $p, $from, true ) ? $to : $p, $auto ) ) );
			update_site_option( 'auto_update_plugins', $auto );
			$changed = true;
		}

		return $changed;
	}

	// --------------------------------------- an old copy in another folder

	/**
	 * Activation while the old RC Rocket is active in its own folder (this
	 * copy was uploaded beside it). Switch the old one off silently (its
	 * deactivation would remove the cache drop-in this copy takes over),
	 * then activate normally. Its folder goes on the next admin request,
	 * once none of its code is running.
	 */
	public static function replace_old_copy(): void {
		$ours = plugin_basename( RHYTHMSPEED_FILE );
		$old  = defined( self::OLD_BASENAME_CONSTANT ) ? (string) constant( self::OLD_BASENAME_CONSTANT ) : '';

		if ( '' !== $old && '.' !== dirname( $old ) && dirname( $old ) !== dirname( $ours ) ) {
			deactivate_plugins( $old, true );
			update_option( self::OLD_COPY_OPTION, dirname( $old ), false );
		}

		Plugin::activate();
	}

	private static function remove_old_copy(): void {
		$folder = (string) get_option( self::OLD_COPY_OPTION, '' );

		if ( '' === $folder ) {
			return;
		}

		delete_option( self::OLD_COPY_OPTION );

		$dir = WP_PLUGIN_DIR . '/' . $folder;

		// Only our own old copy, only while nothing has it active.
		if ( str_contains( $folder, '/' ) || str_contains( $folder, '..' ) || defined( self::OLD_COPY_CONSTANT ) || realpath( $dir ) === realpath( RHYTHMSPEED_DIR ) ) {
			return;
		}

		$main = $dir . '/' . self::SLUG . '.php';

		if ( ! is_readable( $dir . '/src/Cache/Key.php' ) || ! is_readable( $main ) || ! str_contains( (string) file_get_contents( $main ), 'namespace RCRocket;' ) ) {
			return;
		}

		Filesystem::delete_tree( $dir, false );
	}
}
