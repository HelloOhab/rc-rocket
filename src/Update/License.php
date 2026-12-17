<?php
declare( strict_types=1 );

namespace RCRocket\Update;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * This site's license key, and the conversation with our license server.
 *
 * The key decides one thing: whether the site is offered updates. Without a
 * valid one every speed feature keeps working exactly as before, because a
 * licensing problem must never slow down or break a client's site.
 *
 * Normally nobody types it. The zip downloaded from the license server has
 * license-key.php inside, which is read once and saved here.
 */
final class License {

	public const OPTION = 'rcrocket_license';

	/** Our own site, running the "Rhythm Speed Optimizer Licenses" plugin. */
	private const SERVER = 'https://rhythmco.com';

	public function __construct( private string $dir ) {}

	public static function server(): string {
		$server = defined( 'RC_ROCKET_LICENSE_SERVER' ) ? (string) RC_ROCKET_LICENSE_SERVER : self::SERVER;

		return untrailingslashit( $server );
	}

	/**
	 * Whatever the server sends gets installed, so plain HTTP is out. The
	 * exception is a server on this same machine, which is how it is tested.
	 */
	public static function trusted( string $url ): bool {
		$parts = wp_parse_url( $url );

		return is_array( $parts ) && (
			'https' === strtolower( (string) ( $parts['scheme'] ?? '' ) )
			|| in_array( $parts['host'] ?? '', [ '127.0.0.1', 'localhost' ], true )
		);
	}

	/** @return array{key:string, status:string, message:string, checked:int, file:string} */
	private function data(): array {
		$data = get_option( self::OPTION, [] );
		$data = ( is_array( $data ) ? $data : [] ) + [
			'key'     => '',
			'status'  => '',
			'message' => '',
			'checked' => 0,
			'file'    => '',
		];

		// A zip with a key inside was installed. Remember which one was read,
		// so a key changed or removed by hand later is not overwritten by it.
		$path = $this->dir . '/license-key.php';

		if ( is_readable( $path ) ) {
			$key = self::clean( (string) include $path );

			if ( '' !== $key && md5( $key ) !== $data['file'] ) {
				$data = [
					'key'     => $key,
					'status'  => '',
					'message' => '',
					'checked' => 0,
					'file'    => md5( $key ),
				];

				update_option( self::OPTION, $data, false );
				delete_site_transient( Updater::TRANSIENT );
			}
		}

		return $data;
	}

	public static function clean( string $key ): string {
		$key = strtoupper( trim( $key ) );

		return preg_match( '/^RSO(-[A-Z0-9]{5}){4}$/', $key ) ? $key : '';
	}

	public function key(): string {
		return $this->data()['key'];
	}

	/** What screens may show. Never the whole key. */
	public function report(): array {
		$data = $this->data();

		return [
			'key'     => '' === $data['key'] ? '' : 'RSO-•••••-•••••-•••••-' . substr( $data['key'], -5 ),
			'status'  => '' === $data['key'] ? 'missing' : ( $data['status'] ?: 'unchecked' ),
			'message' => $data['message'],
			'checked' => (int) $data['checked'],
		];
	}

	/**
	 * Try a key typed in by hand. A key the server rejects is not saved, so a
	 * typing mistake cannot replace one that works.
	 */
	public function activate( string $key, string $version, string $channel ): bool|\WP_Error {
		$key = self::clean( $key );

		if ( '' === $key ) {
			return new \WP_Error( 'rcrocket_license', __( 'That does not look like a license key. It starts with RSO- and has four groups of five characters.', 'rc-rocket' ), [ 'status' => 400 ] );
		}

		$answer = $this->ask( $key, $version, $channel );

		if ( null === $answer ) {
			return new \WP_Error( 'rcrocket_license', __( 'The license server could not be reached. Try again in a few minutes.', 'rc-rocket' ), [ 'status' => 502 ] );
		}

		if ( 'active' !== $answer['status'] ) {
			return new \WP_Error( 'rcrocket_license', $answer['message'], [ 'status' => 400 ] );
		}

		$this->store( $key, $answer );

		return true;
	}

	public function remove(): void {
		update_option( self::OPTION, [ 'key' => '', 'status' => '', 'message' => '', 'checked' => 0 ] + $this->data(), false );
	}

	/**
	 * The release this site should have.
	 *
	 * @return array<string, mixed>|null Null when there is none, or no valid license.
	 */
	public function release( string $version, string $channel ): ?array {
		$key = $this->key();

		if ( '' === $key ) {
			return null;
		}

		$answer = $this->ask( $key, $version, $channel );

		if ( null === $answer ) {
			return null;
		}

		$this->store( $key, $answer );

		$release = 'active' === $answer['status'] ? ( $answer['release'] ?? null ) : null;

		return is_array( $release )
			&& ! empty( $release['version'] )
			&& self::trusted( (string) ( $release['package'] ?? '' ) ) ? $release : null;
	}

	private function store( string $key, array $answer ): void {
		update_option(
			self::OPTION,
			[
				'key'     => $key,
				'status'  => $answer['status'],
				'message' => $answer['message'],
				'checked' => time(),
			] + $this->data(),
			false
		);
	}

	/** @return array{status:string, message:string}|null Null when there was no usable answer. */
	private function ask( string $key, string $version, string $channel ): ?array {
		$url = self::server() . '/wp-json/rhythm-licenses/v1/check';

		if ( ! self::trusted( $url ) ) {
			return null;
		}

		$response = wp_remote_post(
			$url,
			[
				'timeout' => 10,
				'headers' => [ 'Accept' => 'application/json' ],
				'body'    => [
					'key'     => $key,
					'url'     => home_url( '/' ),
					'version' => $version,
					'channel' => $channel,
				],
			]
		);

		if ( is_wp_error( $response ) || 200 !== (int) wp_remote_retrieve_response_code( $response ) ) {
			return null;
		}

		$data = json_decode( (string) wp_remote_retrieve_body( $response ), true );

		if ( ! is_array( $data ) || ! is_string( $data['status'] ?? null ) ) {
			return null;
		}

		$data['message'] = sanitize_text_field( (string) ( $data['message'] ?? '' ) );

		return $data;
	}
}
