<?php
declare( strict_types=1 );

namespace RhythmSpeed\Cache;

use RhythmSpeed\Support\Filesystem;
use RhythmSpeed\Support\Legacy;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Manages the advanced-cache.php drop-in and the config file it reads.
 *
 * The drop-in is what lets a cached page be answered before WordPress loads.
 * The generated server rules go one better and answer without PHP at all —
 * this is the fallback for hosts where you cannot touch the vhost.
 */
final class Dropin {

	private const SIGNATURE = 'Rhythm Speed Optimizer advanced-cache drop-in';

	public function __construct( private string $cache_dir ) {}

	public const SECRET_OPTION = 'rhythmspeed_preload_secret';

	public function config_file(): string {
		return $this->cache_dir . '/config.php';
	}

	/**
	 * Shared between the preloader and the drop-in, so a preload request can
	 * prove it is ours. Without it the bypass header is a free cache-buster
	 * for anyone who reads the source.
	 */
	public static function preload_secret(): string {
		$secret = (string) get_option( self::SECRET_OPTION, '' );

		if ( '' === $secret ) {
			$secret = wp_generate_password( 32, false );
			update_option( self::SECRET_OPTION, $secret, false );
		}

		return $secret;
	}

	public function dropin_file(): string {
		return WP_CONTENT_DIR . '/advanced-cache.php';
	}

	public function source_file(): string {
		return RHYTHMSPEED_DIR . 'dropins/advanced-cache.php';
	}

	/**
	 * Persist the subset of settings the drop-in needs. Written on every save,
	 * because a stale config file is a cache that silently stops matching.
	 */
	public const REJECT_AGENTS_FILTER = 'rhythmspeed_cache_reject_user_agents';

	/**
	 * User agents other plugins ask to skip the page cache, through the
	 * rhythmspeed_cache_reject_user_agents filter. Each entry is
	 * [ 'agent' => 'GPTBot', 'by' => 'Scale with AI' ] (a plain string is
	 * accepted, from "another plugin"). Read when the config is written; the
	 * drop-in checks the list on every request, so no purge is needed. A
	 * plugin whose list changes calls do_action( 'rhythmspeed_refresh_cache_config' ).
	 *
	 * @return array<int, array{agent: string, by: string}>
	 */
	public static function extra_agents(): array {
		if ( ! function_exists( 'apply_filters' ) ) {
			return [];
		}

		/**
		 * Extra user agents that skip the page cache (served by WordPress).
		 *
		 * @param array $agents Entries [ 'agent' => string, 'by' => string ].
		 */
		$raw = (array) apply_filters( self::REJECT_AGENTS_FILTER, (array) apply_filters( Legacy::REJECT_AGENTS_FILTER, [] ) );
		$out = [];
		$seen = [];

		foreach ( $raw as $entry ) {
			$agent = is_array( $entry ) ? (string) ( $entry['agent'] ?? '' ) : ( is_string( $entry ) ? $entry : '' );
			$by    = is_array( $entry ) ? (string) ( $entry['by'] ?? '' ) : '';
			$agent = trim( preg_replace( '/[^A-Za-z0-9 ._\/+-]/', '', $agent ) ?? '' );
			$by    = trim( preg_replace( '/[\x00-\x1F<>]/', '', $by ) ?? '' );

			// Too short would match almost every visitor.
			if ( strlen( $agent ) < 4 || strlen( $agent ) > 100 || isset( $seen[ strtolower( $agent ) ] ) ) {
				continue;
			}

			$seen[ strtolower( $agent ) ] = true;
			$out[] = [ 'agent' => $agent, 'by' => '' !== $by ? substr( $by, 0, 80 ) : 'another plugin' ];

			if ( count( $out ) >= 100 ) {
				break;
			}
		}

		return $out;
	}

	public function write_config( array $cache_settings ): bool {
		$defaults = Key::config_defaults();

		// Only what the drop-in reads. Everything else stays in the database.
		$config = array_merge(
			$defaults,
			array_intersect_key( $cache_settings, $defaults ),
			[
				'cache_dir'      => $this->cache_dir,
				'plugin_dir'     => rtrim( RHYTHMSPEED_DIR, '/' ),
				'preload_secret' => self::preload_secret(),
				'extra_agents'   => self::extra_agents(),
				'written'        => time(),
			]
		);

		$php = "<?php\n// Rhythm Speed Optimizer drop-in configuration. Generated; do not edit.\ndefined( 'ABSPATH' ) || exit;\n\nreturn "
			. var_export( $config, true ) // phpcs:ignore WordPress.PHP.DevelopmentFunctions
			. ";\n";

		$written = Filesystem::atomic_write( $this->config_file(), $php );

		$this->protect_directory();

		// Earlier versions wrote a world-readable JSON copy.
		if ( $written && file_exists( $this->cache_dir . '/config.json' ) ) {
			@unlink( $this->cache_dir . '/config.json' ); // phpcs:ignore
		}

		if ( $written && function_exists( 'opcache_invalidate' ) ) {
			@opcache_invalidate( $this->config_file(), true ); // phpcs:ignore
		}

		return $written;
	}

	/**
	 * Apache only: refuse the bookkeeping files outright. Cached HTML has to
	 * stay reachable because the generated rewrite rules serve it directly.
	 * nginx ignores this file, which is why nothing secret is stored in a
	 * format nginx would print.
	 */
	private function protect_directory(): void {
		$file = $this->cache_dir . '/.htaccess';

		if ( file_exists( $file ) ) {
			return;
		}

		Filesystem::atomic_write(
			$file,
			"# Rhythm Speed Optimizer\n<FilesMatch \"\\.(log|meta|php|json)\$\">\n\t<IfModule mod_authz_core.c>\n\t\tRequire all denied\n\t</IfModule>\n\t<IfModule !mod_authz_core.c>\n\t\tDeny from all\n\t</IfModule>\n</FilesMatch>\n"
		);
	}

	public function install( bool $host_manages_cache = false ): bool {
		// A managed host's own drop-in is not a conflict to resolve; it is the
		// correct owner. Overwriting it would break the site's real cache.
		if ( $host_manages_cache || $this->has_foreign_dropin() ) {
			return false;
		}

		$source = @file_get_contents( $this->source_file() ); // phpcs:ignore

		if ( ! is_string( $source ) ) {
			return false;
		}

		if ( ! Filesystem::atomic_write( $this->dropin_file(), $source ) ) {
			return false;
		}

		if ( function_exists( 'opcache_invalidate' ) ) {
			@opcache_invalidate( $this->dropin_file(), true ); // phpcs:ignore
		}

		// Without WP_CACHE the drop-in is never loaded: report it, rather
		// than writing cache files nothing will ever serve.
		return $this->toggle_wp_cache( true );
	}

	/**
	 * The drop-in is copied once, at install. Bring an installed copy up to
	 * date with the one this version ships.
	 */
	public function refresh(): bool {
		if ( ! $this->is_ours() ) {
			return false;
		}

		$source = @file_get_contents( $this->source_file() ); // phpcs:ignore

		if ( ! is_string( $source ) || $source === @file_get_contents( $this->dropin_file() ) ) { // phpcs:ignore
			return false;
		}

		if ( ! Filesystem::atomic_write( $this->dropin_file(), $source ) ) {
			return false;
		}

		if ( function_exists( 'opcache_invalidate' ) ) {
			@opcache_invalidate( $this->dropin_file(), true ); // phpcs:ignore
		}

		return true;
	}

	public function uninstall(): void {
		if ( $this->is_ours() ) {
			@unlink( $this->dropin_file() ); // phpcs:ignore
		}

		$this->toggle_wp_cache( false );
	}

	public function status(): array {
		return [
			'installed'      => $this->is_ours(),
			'foreign_dropin' => $this->has_foreign_dropin(),
			'wp_cache'       => defined( 'WP_CACHE' ) && WP_CACHE,
			'content_writable' => is_writable( WP_CONTENT_DIR ),
			'config_written' => is_readable( $this->config_file() ),
			'wp_config_writable' => (bool) ( $this->wp_config_path() && is_writable( (string) $this->wp_config_path() ) ),
		];
	}

	public function is_ours(): bool {
		$file = $this->dropin_file();

		if ( ! is_readable( $file ) ) {
			return false;
		}

		$contents = (string) file_get_contents( $file );

		// The copy installed before the rename is ours too, so it is updated
		// rather than mistaken for another plugin's cache.
		return str_contains( $contents, self::SIGNATURE ) || str_contains( $contents, Legacy::DROPIN_SIGNATURE );
	}

	public function has_foreign_dropin(): bool {
		return file_exists( $this->dropin_file() ) && ! $this->is_ours() && ! $this->is_leftover();
	}

	/**
	 * A drop-in nobody is using. WP Rocket empties its drop-in on
	 * deactivation instead of deleting it, and an inactive WP Rocket's file
	 * serves nothing. Treating either as "another plugin's cache" would leave
	 * a site that switched from WP Rocket with no page cache at all.
	 */
	private function is_leftover(): bool {
		$contents = @file_get_contents( $this->dropin_file() ); // phpcs:ignore

		if ( ! is_string( $contents ) ) {
			return false;
		}

		if ( '' === trim( (string) preg_replace( '/^<\?php\s*$/m', '', $contents ) ) ) {
			return true;
		}

		return ! defined( 'WP_ROCKET_VERSION' ) && 1 === preg_match( '/WP[ _-]?Rocket/i', $contents );
	}

	private function wp_config_path(): ?string {
		$candidates = [ ABSPATH . 'wp-config.php', dirname( ABSPATH ) . '/wp-config.php' ];

		foreach ( $candidates as $path ) {
			if ( is_readable( $path ) ) {
				return $path;
			}
		}

		return null;
	}

	/**
	 * WP_CACHE must be true before wp-settings.php runs or the drop-in is never
	 * included. Editing wp-config.php is invasive, so it is done once, marked,
	 * and cleanly reversed on deactivation.
	 */
	private function toggle_wp_cache( bool $enable ): bool {
		$path = $this->wp_config_path();

		if ( null === $path || ! is_writable( $path ) ) {
			return false;
		}

		$contents = (string) file_get_contents( $path );
		$marker   = "define( 'WP_CACHE', true ); // Added by Rhythm Speed Optimizer.\n";

		// Remove any line we previously added, plus any existing WP_CACHE define.
		$contents = (string) preg_replace( Legacy::marker_pattern(), '', $contents );

		if ( $enable ) {
			// Already on for this request: whatever turns it on stays in charge.
			if ( defined( 'WP_CACHE' ) && WP_CACHE ) {
				return true;
			}

			// Live (uncommented) defines only.
			$live = '/^[ \t]*define\s*\(\s*[\'"]WP_CACHE[\'"]\s*,\s*(\w+)\s*\)\s*;.*$/mi';

			// A define whose value is an expression (getenv(), a cast) is not
			// ours to rewrite, and a second define would only raise a warning.
			if ( ! preg_match( $live, $contents ) && preg_match( '/^[ \t]*define\s*\(\s*[\'"]WP_CACHE[\'"]/mi', $contents ) ) {
				return false;
			}

			if ( preg_match( $live, $contents, $define ) ) {
				if ( 'false' !== strtolower( $define[1] ) ) {
					return true; // Host or another plugin already turns it on.
				}

				// WP Rocket switches the cache off on its way out. That one is
				// ours to turn back on; anyone else's "false" is deliberate.
				if ( ! preg_match( '/WP[ _-]?Rocket/i', $define[0] ) ) {
					return false;
				}

				$contents = (string) preg_replace( $live, rtrim( $marker ), $contents, 1 );

				return false !== @file_put_contents( $path, $contents, LOCK_EX ); // phpcs:ignore
			}

			// After the opening tag, whether or not something shares its line.
			$updated = (string) preg_replace( '/^<\?php\b[ \t]*\R?/', "<?php\n" . $marker, $contents, 1 );

			if ( $updated === $contents ) {
				return false;
			}

			$contents = $updated;
		}

		return false !== @file_put_contents( $path, $contents, LOCK_EX ); // phpcs:ignore
	}
}
