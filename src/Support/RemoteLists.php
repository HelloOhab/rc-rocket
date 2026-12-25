<?php
declare( strict_types=1 );

namespace RhythmSpeed\Support;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Shared exclusion lists, kept in the plugin's repository (lists/exclusions.json)
 * and fetched by every site once a day.
 *
 * When a script turns out to break when delayed, or a class is added by a
 * popular add-on after the page loads, one edit to that file fixes every
 * site within a day, with no release.
 *
 * Safe by construction:
 *   - Entries only ever add exclusions. Nothing in the file can make a site
 *     delay, lazy-load or remove more than it already does.
 *   - Entries are plain text matched with str_contains, never patterns, so a
 *     bad entry cannot hang a request.
 *   - Only HTTPS, only from the addresses below, size- and count-limited.
 *   - A fetch that fails keeps the last good copy; with none, the copy
 *     shipped inside the plugin is used.
 */
final class RemoteLists {

	public const OPTION = 'rhythmspeed_remote_lists';
	public const HOOK   = 'rhythm-speed/lists/refresh';

	/** What each list does, for the admin and the System check. */
	public const KINDS = [
		'delay_js'   => 'Scripts that are never delayed',
		'lazy_load'  => 'Images that are never lazy-loaded',
		'unused_css' => 'CSS classes that are always kept',
	];

	/** The repository under its current name first, then its old name. */
	public const SOURCES = [
		'https://raw.githubusercontent.com/HelloOhab/rhythm-speed-optimizer/main/lists/exclusions.json',
		Legacy::LISTS_SOURCE,
	];

	private const MAX_BYTES   = 65536;
	private const MAX_ENTRIES = 300;
	private const MIN_LENGTH  = 3;
	private const MAX_LENGTH  = 200;

	/** @var array<string, string[]>|null */
	private static ?array $lists = null;

	public function __construct( private ?Settings $settings = null, private ?Logger $logger = null ) {}

	public function hooks(): void {
		add_action( self::HOOK, [ $this, 'refresh' ] );

		add_action(
			'init',
			function (): void {
				if ( ! $this->enabled() || wp_next_scheduled( self::HOOK ) ) {
					return;
				}

				// Spread over the day, so a hundred sites do not ask at once.
				wp_schedule_event( time() + wp_rand( 60, DAY_IN_SECONDS ), 'daily', self::HOOK );
			}
		);
	}

	public function enabled(): bool {
		$on = ! ( $this->settings instanceof Settings ) || $this->settings->enabled( 'general.remote_lists' );

		/** @param bool $on Fetch and use the shared exclusion lists. */
		return (bool) apply_filters( 'rhythm-speed/lists/enabled', $on );
	}

	/**
	 * Entries of one list: the last fetched copy, or the copy shipped with
	 * the plugin. Empty when the feature is off.
	 *
	 * @return string[]
	 */
	public static function get( string $kind ): array {
		if ( null === self::$lists ) {
			self::$lists = self::load();
		}

		return self::$lists[ $kind ] ?? [];
	}

	/** For tests, and after a refresh in the same request. */
	public static function reset(): void {
		self::$lists = null;
	}

	/** @return array<string, string[]> */
	private static function load(): array {
		$self = new self( self::settings_or_null() );

		if ( ! $self->enabled() ) {
			return [];
		}

		$stored = get_option( self::OPTION, [] );

		if ( is_array( $stored ) && isset( $stored['lists'] ) && is_array( $stored['lists'] ) ) {
			return $stored['lists'];
		}

		return self::bundled()['lists'] ?? [];
	}

	private static function settings_or_null(): ?Settings {
		if ( class_exists( \RhythmSpeed\Plugin::class, false ) ) {
			$container = \RhythmSpeed\Plugin::instance()->container();

			if ( $container->has( 'settings' ) ) {
				return $container->get( 'settings' );
			}
		}

		return null;
	}

	/** The copy shipped inside the plugin. */
	public static function bundled(): array {
		$file = defined( 'RHYTHMSPEED_DIR' ) ? RHYTHMSPEED_DIR . 'lists/exclusions.json' : '';
		$raw  = '' !== $file && is_readable( $file ) ? (string) file_get_contents( $file ) : '';
		$data = '' === $raw ? null : json_decode( $raw, true );

		return is_array( $data ) ? ( self::parse( $data ) ?? [] ) : [];
	}

	/**
	 * Fetch, check, store. Clears the page cache when a list changed, since
	 * cached pages were built with the old one.
	 *
	 * @return array{ok: bool, changed: bool, error: string}
	 */
	public function refresh(): array {
		if ( ! $this->enabled() ) {
			return [ 'ok' => false, 'changed' => false, 'error' => 'off' ];
		}

		$stored = get_option( self::OPTION, [] );
		$stored = is_array( $stored ) ? $stored : [];
		$error  = 'no source answered';
		$parsed = null;

		foreach ( $this->sources() as $url ) {
			if ( ! str_starts_with( strtolower( $url ), 'https://' ) ) {
				$error = 'source is not HTTPS';
				continue;
			}

			$response = wp_remote_get( $url, [ 'timeout' => 10, 'limit_response_size' => self::MAX_BYTES, 'headers' => [ 'Accept' => 'application/json' ] ] );

			if ( is_wp_error( $response ) ) {
				$error = $response->get_error_message();
				continue;
			}

			if ( 200 !== (int) wp_remote_retrieve_response_code( $response ) ) {
				$error = 'HTTP ' . (int) wp_remote_retrieve_response_code( $response );
				continue;
			}

			$body = (string) wp_remote_retrieve_body( $response );
			$data = strlen( $body ) <= self::MAX_BYTES ? json_decode( $body, true ) : null;

			$parsed = is_array( $data ) ? self::parse( $data ) : null;

			if ( null === $parsed ) {
				$error = 'the file is not a valid list';
				continue;
			}

			break;
		}

		if ( null === $parsed ) {
			$stored['checked'] = time();
			$stored['error']   = $error;
			update_option( self::OPTION, $stored, false );

			if ( $this->logger ) {
				$this->logger->error( 'Shared exclusion lists could not be fetched; the last good copy stays in use', [ 'error' => $error ] );
			}

			return [ 'ok' => false, 'changed' => false, 'error' => $error ];
		}

		$before  = isset( $stored['lists'] ) && is_array( $stored['lists'] ) ? $stored['lists'] : ( self::bundled()['lists'] ?? [] );
		$changed = $before !== $parsed['lists'];

		update_option(
			self::OPTION,
			[
				'version' => $parsed['version'],
				'lists'   => $parsed['lists'],
				'fetched' => time(),
				'checked' => time(),
				'error'   => '',
			],
			false
		);

		self::reset();

		if ( $changed ) {
			/**
			 * A shared list changed.
			 *
			 * @param array $before Lists before, by kind.
			 * @param array $after  Lists now, by kind.
			 */
			do_action( 'rhythm-speed/lists/changed', $before, $parsed['lists'] );
			do_action( 'rhythm-speed/purge/all', 'exclusion-lists' );
		}

		return [ 'ok' => true, 'changed' => $changed, 'error' => '' ];
	}

	/** @return string[] */
	private function sources(): array {
		$sources = defined( 'RHYTHM_SPEED_LISTS_URL' ) ? [ (string) RHYTHM_SPEED_LISTS_URL ] : self::SOURCES;

		/** @param string[] $sources Where the lists are fetched from, in order. */
		return array_values( array_filter( array_map( 'strval', (array) apply_filters( 'rhythm-speed/lists/sources', $sources ) ) ) );
	}

	/**
	 * Check a decoded file. Anything unexpected is dropped, not trusted.
	 *
	 * @return array{version: string, lists: array<string, string[]>}|null
	 */
	public static function parse( array $data ): ?array {
		if ( 1 !== ( $data['schema'] ?? null ) ) {
			return null;
		}

		$lists = [];

		foreach ( array_keys( self::KINDS ) as $kind ) {
			$entries = [];

			foreach ( (array) ( $data[ $kind ] ?? [] ) as $entry ) {
				if ( ! is_string( $entry ) ) {
					continue;
				}

				// Text that could close an attribute or tag is never a sensible entry.
				$entry = trim( $entry );

				if ( strlen( $entry ) < self::MIN_LENGTH || strlen( $entry ) > self::MAX_LENGTH || preg_match( '/[\x00-\x1F<>"\'`]/', $entry ) ) {
					continue;
				}

				$entries[ $entry ] = true;

				if ( count( $entries ) >= self::MAX_ENTRIES ) {
					break;
				}
			}

			$lists[ $kind ] = array_keys( $entries );
		}

		return [
			'version' => substr( preg_replace( '/[^0-9A-Za-z._-]/', '', (string) ( $data['version'] ?? '' ) ) ?? '', 0, 32 ),
			'lists'   => $lists,
		];
	}

	/** For the admin, the System check and the AI abilities. */
	public function report(): array {
		$stored = get_option( self::OPTION, [] );
		$stored = is_array( $stored ) ? $stored : [];
		$using  = isset( $stored['lists'] ) ? 'fetched' : 'bundled';
		$lists  = 'fetched' === $using ? (array) $stored['lists'] : ( self::bundled()['lists'] ?? [] );

		return [
			'enabled' => $this->enabled(),
			'using'   => $using,
			'version' => (string) ( 'fetched' === $using ? ( $stored['version'] ?? '' ) : ( self::bundled()['version'] ?? '' ) ),
			'fetched' => (int) ( $stored['fetched'] ?? 0 ),
			'checked' => (int) ( $stored['checked'] ?? 0 ),
			'error'   => (string) ( $stored['error'] ?? '' ),
			'counts'  => array_map( static fn ( $kind ) => count( (array) ( $lists[ $kind ] ?? [] ) ), array_combine( array_keys( self::KINDS ), array_keys( self::KINDS ) ) ),
			'lists'   => $lists,
		];
	}
}
