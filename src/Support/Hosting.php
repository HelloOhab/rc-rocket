<?php
declare( strict_types=1 );

namespace RhythmSpeed\Support;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Managed-host detection.
 *
 * Some hosts run a page cache at the server level and forbid PHP ones outright.
 * Kinsta is the strictest: its MU plugin owns advanced-cache.php and blocks
 * caching plugins at install time. Fighting that is not a fixable bug, it is a
 * category error — on those hosts Rhythm Speed Optimizer must switch off its own page cache
 * and become the tuning layer instead, forwarding purges to the host.
 *
 * This is exactly what WP Rocket does to stay off Kinsta's banned list, and it
 * is the only reason it is allowed there.
 */
final class Hosting {

	private ?array $detected = null;

	/**
	 * @return array{id:string, label:string, page_cache:bool, object_cache:bool, editable_server_config:bool}
	 */
	public function detect(): array {
		if ( null !== $this->detected ) {
			return $this->detected;
		}

		$this->detected = $this->resolve();

		return $this->detected;
	}

	public function id(): string {
		return $this->detect()['id'];
	}

	/** True when the host already caches pages and ours must stand down. */
	public function manages_page_cache(): bool {
		return $this->detect()['page_cache'];
	}

	public function can_edit_server_config(): bool {
		return $this->detect()['editable_server_config'];
	}

	private function resolve(): array {
		$known = [
			[
				'id'    => 'kinsta',
				'label' => 'Kinsta',
				'test'  => static fn(): bool => defined( 'KINSTAMU_VERSION' ) || class_exists( '\Kinsta\Cache' ) || ! empty( $_SERVER['KINSTA_CACHE_ZONE'] ),
				'page_cache'   => true,
				'object_cache' => true,
				'editable'     => false,
			],
			[
				'id'    => 'wpengine',
				'label' => 'WP Engine',
				'test'  => static fn(): bool => class_exists( '\WpeCommon' ) || ! empty( $_SERVER['IS_WPE'] ),
				'page_cache'   => true,
				'object_cache' => true,
				'editable'     => false,
			],
			[
				'id'    => 'siteground',
				'label' => 'SiteGround',
				'test'  => static fn(): bool => defined( 'SiteGround_Optimizer\VERSION' ) || function_exists( 'sg_cachepress_purge_cache' ),
				'page_cache'   => true,
				'object_cache' => false,
				'editable'     => false,
			],
			[
				'id'    => 'pressable',
				'label' => 'Pressable',
				'test'  => static fn(): bool => defined( 'IS_PRESSABLE' ),
				'page_cache'   => true,
				'object_cache' => true,
				'editable'     => false,
			],
			[
				'id'    => 'flywheel',
				'label' => 'Flywheel',
				'test'  => static fn(): bool => defined( 'FLYWHEEL_CONFIG_DIR' ),
				'page_cache'   => true,
				'object_cache' => false,
				'editable'     => false,
			],
			[
				'id'    => 'rocketnet',
				'label' => 'Rocket.net',
				// Constants only: a request header is something any visitor can send.
				'test'  => static fn(): bool => defined( 'ROCKET_CDN_URL' ),
				'page_cache'   => true,
				'object_cache' => true,
				'editable'     => false,
			],
			[
				'id'    => 'cloudways',
				'label' => 'Cloudways',
				'test'  => static fn(): bool => defined( 'BREEZE_VERSION' ) || is_dir( '/home/master/applications' ),
				'page_cache'   => true,
				'object_cache' => false,
				'editable'     => true,
			],
		];

		foreach ( $known as $host ) {
			if ( ( $host['test'] )() ) {
				return [
					'id'                     => $host['id'],
					'label'                  => $host['label'],
					'page_cache'             => $host['page_cache'],
					'object_cache'           => $host['object_cache'],
					'editable_server_config' => $host['editable'],
				];
			}
		}

		return [
			'id'                     => 'generic',
			'label'                  => 'Self-managed or unrecognised host',
			'page_cache'             => false,
			'object_cache'           => wp_using_ext_object_cache(),
			'editable_server_config' => true,
		];
	}

	/**
	 * Should an automatic, content-driven purge be forwarded to the host?
	 *
	 * No — and this matters more than it sounds. Managed hosts already purge
	 * their own cache when content changes, and they do it surgically. Our
	 * forwarding is a complete flush, so passing every post save, comment and
	 * term edit through it wipes the entire site cache several times a day.
	 * The result is a cache that is permanently cold and a TTFB that looks
	 * like the host is broken.
	 *
	 * Only an explicit purge — the button, or WP-CLI — is worth forwarding.
	 */
	public function should_forward_automatic_purges(): bool {
		/** @param bool $forward */
		return (bool) apply_filters( 'rhythm-speed/host/forward_automatic_purges', false, $this->id() );
	}

	/**
	 * Rate limit: even explicit purges should not be able to flush a
	 * production cache in a loop. Callers that are refused defer rather than
	 * drop, so the last change in a burst always lands.
	 */
	public function can_purge_now(): bool {
		return ! get_transient( 'rhythmspeed_host_purge_at' );
	}

	public function mark_purged(): void {
		set_transient( 'rhythmspeed_host_purge_at', time(), MINUTE_IN_SECONDS );
	}

	/**
	 * Forward a purge to whatever the host uses.
	 *
	 * Every branch is guarded, because these are undocumented internals that
	 * can change without notice. A failed forward is logged, never fatal.
	 */
	public function purge_host_cache(): bool {
		$id = $this->id();

		switch ( $id ) {
			case 'kinsta':
				$purger = self::kinsta_purger();

				if ( null !== $purger ) {
					$purger->purge_complete_caches();

					return true;
				}

				return false;

			case 'wpengine':
				if ( class_exists( '\WpeCommon' ) && method_exists( '\WpeCommon', 'purge_varnish_cache' ) ) {
					\WpeCommon::purge_varnish_cache();

					return true;
				}

				return false;

			case 'siteground':
				if ( function_exists( 'sg_cachepress_purge_cache' ) ) {
					sg_cachepress_purge_cache();

					return true;
				}

				return false;

			case 'cloudways':
				do_action( 'breeze_clear_all_cache' );

				return true;

			case 'pressable':
				if ( function_exists( 'wp_cache_clear_cache' ) ) {
					wp_cache_clear_cache();

					return true;
				}

				return false;
		}

		/**
		 * Escape hatch for hosts not covered above.
		 *
		 * @param bool   $handled
		 * @param string $host_id
		 */
		return (bool) apply_filters( 'rhythm-speed/host/purge', false, $id );
	}

	/**
	 * Forward a purge of one page. Returns false when this host has no way to
	 * do that, so the caller can decide whether a full purge is worth it.
	 */
	public function purge_host_url( string $url ): bool {
		$url = strtok( $url, '?#' );

		if ( ! is_string( $url ) || '' === $url ) {
			return false;
		}

		if ( 'kinsta' === $this->id() ) {
			// Kinsta's documented single-URL purge, the same one WP Rocket
			// uses: request the page with kinsta-clear-cache/ appended. The
			// MU plugin answers it and drops that URL from the edge and the
			// server cache. Fire and forget, so the admin never waits on it.
			wp_remote_get(
				trailingslashit( $url ) . 'kinsta-clear-cache/',
				[
					'blocking'  => false,
					'timeout'   => 0.01,
					'sslverify' => false,
				]
			);

			return true;
		}

		/**
		 * Single-URL purge for hosts not covered above.
		 *
		 * @param bool   $handled
		 * @param string $url
		 * @param string $host_id
		 */
		return (bool) apply_filters( 'rhythm-speed/host/purge_url', false, $url, $this->id() );
	}

	/**
	 * Kinsta's MU plugin has moved its purge object between releases. Find it
	 * wherever this version keeps it, and only ever call a method that exists.
	 */
	public static function kinsta_purger(): ?object {
		$candidates = [];

		if ( isset( $GLOBALS['kinsta_cache'] ) && is_object( $GLOBALS['kinsta_cache'] ) ) {
			$candidates[] = $GLOBALS['kinsta_cache']->kinsta_cache_purge ?? null;
		}

		if ( isset( $GLOBALS['kinsta_muplugin'] ) && is_object( $GLOBALS['kinsta_muplugin'] ) ) {
			$cache        = $GLOBALS['kinsta_muplugin']->kinsta_cache ?? null;
			$candidates[] = is_object( $cache ) ? ( $cache->kinsta_cache_purge ?? null ) : null;
		}

		foreach ( $candidates as $candidate ) {
			if ( is_object( $candidate ) && method_exists( $candidate, 'purge_complete_caches' ) ) {
				return $candidate;
			}
		}

		return null;
	}

	public function report(): array {
		$detected = $this->detect();

		return $detected + [
			'our_page_cache_disabled' => $detected['page_cache'],
			'purge_api'               => 'kinsta' !== $detected['id'] || null !== self::kinsta_purger(),
			'reason'                  => $detected['page_cache']
				? sprintf(
					/* translators: %s: host name */
					__( '%s runs its own server-level page cache, which is faster than any PHP cache and does not allow a second one. Rhythm Speed Optimizer has switched its page cache off and now forwards purges to the host instead.', 'rhythm-speed-optimizer' ),
					$detected['label']
				)
				: '',
		];
	}
}
