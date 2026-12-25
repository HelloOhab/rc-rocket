<?php
declare( strict_types=1 );

namespace RhythmSpeed\Admin;

use RhythmSpeed\Support\Logger;
use RhythmSpeed\Support\Settings;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Speed history: a Google PageSpeed test of the home page once a week, on a
 * phone and on a computer, kept for a year. Shows whether the site is getting
 * faster or slower, and what each plugin update or level change did.
 *
 * Google's PageSpeed Insights API wants a key in practice: keyless requests
 * share one daily quota for the whole world, which is used up most days.
 * A free key (25,000 tests a day) goes in the plugin's settings, once;
 * RHYTHM_SPEED_PSI_KEY in wp-config.php overrides it.
 */
final class SpeedHistory {

	public const OPTION = 'rhythmspeed_speed_history';
	public const HOOK   = 'rhythm-speed/speed/test';

	private const API      = 'https://www.googleapis.com/pagespeedonline/v5/runPagespeed';
	private const KEEP     = 104; // A year of weekly phone and computer tests.
	private const TIMEOUT  = 90;
	private const LOCK     = 'rhythmspeed_speed_running';

	public function __construct( private Settings $settings, private Logger $logger ) {}

	public function hooks(): void {
		add_action( self::HOOK, [ $this, 'run_scheduled' ] );

		add_action(
			'init',
			function (): void {
				if ( ! $this->enabled() || wp_next_scheduled( self::HOOK ) ) {
					return;
				}

				// The first test within the hour, then weekly; spread so a
				// hundred sites updating together do not test together.
				wp_schedule_event( time() + wp_rand( 300, HOUR_IN_SECONDS ), 'weekly', self::HOOK );
			}
		);
	}

	public function enabled(): bool {
		return $this->settings->enabled( 'general.speed_history' );
	}

	public function run_scheduled(): void {
		if ( ! $this->enabled() ) {
			return;
		}

		$this->test( 'mobile' );
		$this->test( 'desktop' );
	}

	/**
	 * Test one page now and keep the result.
	 *
	 * @return array<string, mixed>|\WP_Error The stored entry.
	 */
	public function test( string $strategy = 'mobile', string $url = '' ): array|\WP_Error {
		$strategy = 'desktop' === $strategy ? 'desktop' : 'mobile';
		$url      = '' !== $url ? $url : home_url( '/' );

		// One test at a time: each takes up to a minute of Google's time and ours.
		if ( get_transient( self::LOCK ) ) {
			return new \WP_Error( 'rhythm_speed_busy', __( 'A speed test is already running. Try again in a minute.', 'rhythm-speed-optimizer' ) );
		}

		set_transient( self::LOCK, 1, 2 * MINUTE_IN_SECONDS );

		$query = [
			'url'      => $url,
			'strategy' => $strategy,
			'category' => 'performance',
		];

		if ( '' !== $this->key() ) {
			$query['key'] = $this->key();
		}

		$response = wp_remote_get( add_query_arg( array_map( 'rawurlencode', $query ), self::API ), [ 'timeout' => self::TIMEOUT ] );

		delete_transient( self::LOCK );

		if ( is_wp_error( $response ) ) {
			return $this->failed( $response->get_error_message() );
		}

		$code = (int) wp_remote_retrieve_response_code( $response );
		$data = json_decode( (string) wp_remote_retrieve_body( $response ), true );

		if ( 200 !== $code || ! is_array( $data ) ) {
			$reason = is_array( $data ) ? (string) ( $data['error']['message'] ?? '' ) : '';

			if ( 429 === $code ) {
				return $this->failed( '' === $this->key()
					? 'Google refused the test: tests without a key share one daily limit that is used up. Add a free Google PageSpeed key in Housekeeping → Weekly speed test.'
					: 'Google\'s daily limit for this key was reached. Try again tomorrow.' );
			}

			return $this->failed( '' !== $reason ? $reason : 'HTTP ' . $code );
		}

		$entry = self::entry( $data, $strategy, $url );

		if ( null === $entry ) {
			return $this->failed( 'Google returned no performance score for this page.' );
		}

		$entry['version'] = defined( 'RhythmSpeed\VERSION' ) ? (string) constant( 'RhythmSpeed\VERSION' ) : '';
		$entry['preset']  = (string) $this->settings->get( 'general.preset', '' );

		$history   = $this->history();
		$history[] = $entry;
		$history   = array_slice( $history, -self::KEEP );

		update_option( self::OPTION, $history, false );

		return $entry;
	}

	/**
	 * The parts of Google's answer worth keeping.
	 *
	 * @return array<string, mixed>|null
	 */
	public static function entry( array $data, string $strategy, string $url ): ?array {
		$score = $data['lighthouseResult']['categories']['performance']['score'] ?? null;

		if ( ! is_numeric( $score ) ) {
			return null;
		}

		$audit = static function ( string $id ) use ( $data ): ?float {
			$value = $data['lighthouseResult']['audits'][ $id ]['numericValue'] ?? null;

			return is_numeric( $value ) ? round( (float) $value, 3 ) : null;
		};

		// Real visitors over the last 28 days (Chrome UX Report), when Google
		// has enough of them; most small sites only have it for the whole origin.
		$field = null;

		foreach ( [ 'loadingExperience', 'originLoadingExperience' ] as $source ) {
			$metrics = $data[ $source ]['metrics'] ?? null;

			if ( ! is_array( $metrics ) || [] === $metrics ) {
				continue;
			}

			$percentile = static fn ( string $id ): ?float => is_numeric( $metrics[ $id ]['percentile'] ?? null ) ? (float) $metrics[ $id ]['percentile'] : null;
			$cls        = $percentile( 'CUMULATIVE_LAYOUT_SHIFT_SCORE' );

			$field = [
				'scope'    => 'loadingExperience' === $source ? 'page' : 'site',
				'lcp'      => $percentile( 'LARGEST_CONTENTFUL_PAINT_MS' ),
				'inp'      => $percentile( 'INTERACTION_TO_NEXT_PAINT' ),
				'cls'      => null === $cls ? null : round( $cls / 100, 3 ),
				'category' => (string) ( $data[ $source ]['overall_category'] ?? '' ),
			];
			break;
		}

		return [
			'at'       => time(),
			'strategy' => 'desktop' === $strategy ? 'desktop' : 'mobile',
			'url'      => $url,
			'score'    => (int) round( (float) $score * 100 ),
			'lab'      => [
				'fcp' => $audit( 'first-contentful-paint' ),
				'lcp' => $audit( 'largest-contentful-paint' ),
				'tbt' => $audit( 'total-blocking-time' ),
				'cls' => $audit( 'cumulative-layout-shift' ),
				'si'  => $audit( 'speed-index' ),
			],
			'field'    => $field,
		];
	}

	private function failed( string $reason ): \WP_Error {
		$this->logger->error( 'Speed test failed', [ 'reason' => $reason ] );

		return new \WP_Error( 'rhythm_speed_test_failed', $reason );
	}

	private function key(): string {
		$key = defined( 'RHYTHM_SPEED_PSI_KEY' ) ? (string) RHYTHM_SPEED_PSI_KEY : trim( (string) $this->settings->get( 'general.psi_key', '' ) );

		/** @param string $key Google PageSpeed Insights API key. */
		return (string) apply_filters( 'rhythm-speed/speed/key', $key );
	}

	/** @return array<int, array<string, mixed>> Oldest first. */
	public function history(): array {
		$history = get_option( self::OPTION, [] );

		return is_array( $history ) ? array_values( array_filter( $history, 'is_array' ) ) : [];
	}

	/** For the admin and the AI abilities. */
	public function report(): array {
		$history = $this->history();
		$latest  = [];

		foreach ( array_reverse( $history ) as $entry ) {
			$latest[ $entry['strategy'] ] ??= $entry;
		}

		return [
			'enabled' => $this->enabled(),
			'has_key' => '' !== $this->key(),
			'running' => (bool) get_transient( self::LOCK ),
			'next'    => (int) wp_next_scheduled( self::HOOK ),
			'latest'  => $latest,
			'history' => $history,
		];
	}
}
