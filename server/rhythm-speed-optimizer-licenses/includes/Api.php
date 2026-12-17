<?php
declare( strict_types=1 );

namespace RhythmLicenses;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/** What client sites talk to. */
final class Api {

	private const NAMESPACE = 'rhythm-licenses/v1';

	/** WordPress refreshes its update list twice a day; links outlive that. */
	private const LINK_TTL = 3 * DAY_IN_SECONDS;

	public function hooks(): void {
		add_action( 'rest_api_init', [ $this, 'routes' ] );
		// Downloads go through admin-ajax.php because page caches (Kinsta's
		// among them) never store it, whatever headers they choose to ignore.
		add_action( 'wp_ajax_rsol_download', [ $this, 'download' ] );
		add_action( 'wp_ajax_nopriv_rsol_download', [ $this, 'download' ] );
	}

	public static function url(): string {
		return rest_url( self::NAMESPACE );
	}

	public function routes(): void {
		$text = [
			'type'     => 'string',
			'required' => true,
		];

		// Public on purpose: the key in the request is the authentication.
		register_rest_route(
			self::NAMESPACE,
			'/check',
			[
				'methods'             => 'POST',
				'callback'            => [ $this, 'check' ],
				'permission_callback' => '__return_true',
				'args'                => [
					'key'     => $text,
					'url'     => $text,
					'version' => [ 'type' => 'string', 'default' => '' ],
					'channel' => [ 'type' => 'string', 'default' => 'stable' ],
				],
			]
		);

		register_rest_route(
			self::NAMESPACE,
			'/setup',
			[
				'methods'             => 'POST',
				'callback'            => [ $this, 'setup' ],
				'permission_callback' => '__return_true',
				'args'                => [
					'token' => $text,
					'url'   => $text,
				],
			]
		);
	}

	public function check( \WP_REST_Request $request ): \WP_REST_Response {
		$license = Licenses::by_key( (string) $request['key'] );
		$site    = Licenses::normalize( (string) $request['url'] );

		if ( ! $license ) {
			return $this->answer( 'invalid', __( 'This license key does not exist. Check it for typing mistakes.', 'rhythm-speed-optimizer-licenses' ) );
		}

		if ( 'active' !== $license->status ) {
			return $this->answer( 'off', __( 'This license has been switched off.', 'rhythm-speed-optimizer-licenses' ) );
		}

		if ( ! Licenses::covers( (string) $license->domain, $site ) ) {
			/* translators: %s: domain */
			return $this->answer( 'wrong_site', sprintf( __( 'This license key belongs to another site, not %s.', 'rhythm-speed-optimizer-licenses' ), $site ) );
		}

		// A staging copy must not overwrite what the real site reported.
		if ( $site === $license->domain ) {
			$version = (string) $request['version'];

			Licenses::update(
				(int) $license->id,
				[
					'last_seen' => current_time( 'mysql', true ),
					'version'   => preg_match( '/^[0-9.]{1,20}$/', $version ) ? $version : '',
				]
			);
		}

		// Both sides have to agree: the site asks for test versions and the
		// license allows them. Ticking a box on a client site is not enough.
		$beta    = 'beta' === $request['channel'] && (int) $license->test_site;
		$release = Releases::newest( $beta );

		return $this->answer(
			'active',
			'',
			[
				'channel' => $beta ? 'beta' : 'stable',
				'release' => $release ? [
					'version'      => $release['version'],
					'package'      => self::download_url( $license, (string) $release['version'] ),
					'requires'     => $release['requires'],
					'requires_php' => $release['requires_php'],
					'tested'       => $release['tested'],
					'changelog'    => $release['changelog'],
				] : null,
			]
		);
	}

	public function setup( \WP_REST_Request $request ): \WP_REST_Response {
		$key = Setup::key_for( (string) $request['token'], Licenses::normalize( (string) $request['url'] ) );

		return is_wp_error( $key )
			? $this->answer( (string) $key->get_error_code(), $key->get_error_message() )
			: $this->answer( 'active', '', [ 'key' => $key ] );
	}

	private function answer( string $status, string $message, array $more = [] ): \WP_REST_Response {
		$response = new \WP_REST_Response( [ 'status' => $status, 'message' => $message ] + $more );
		$response->header( 'Cache-Control', 'no-store, private' );

		return $response;
	}

	// ------------------------------------------------------------ downloads

	private static function sign( int $id, string $version, int $expires ): string {
		return hash_hmac( 'sha256', "rsol|{$id}|{$version}|{$expires}", wp_salt( 'auth' ) );
	}

	public static function download_url( object $license, string $version ): string {
		$id      = (int) $license->id;
		$expires = time() + self::LINK_TTL;

		return admin_url( 'admin-ajax.php' ) . '?' . http_build_query(
			[
				'action'  => 'rsol_download',
				'site'    => $id,
				'version' => $version,
				'expires' => $expires,
				'sig'     => self::sign( $id, $version, $expires ),
			]
		);
	}

	public function download(): void {
		// phpcs:disable WordPress.Security.NonceVerification -- signed link, no session.
		$id      = absint( $_GET['site'] ?? 0 );
		$version = sanitize_text_field( wp_unslash( (string) ( $_GET['version'] ?? '' ) ) );
		$expires = absint( $_GET['expires'] ?? 0 );
		$sig     = sanitize_text_field( wp_unslash( (string) ( $_GET['sig'] ?? '' ) ) );
		// phpcs:enable

		$license = hash_equals( self::sign( $id, $version, $expires ), $sig ) && time() <= $expires ? Licenses::get( $id ) : null;

		// Checked again here, so switching a license off also stops links
		// that were already handed out.
		if ( ! $license || 'active' !== $license->status ) {
			self::refuse( 403, 'This download link is no longer valid. Check for updates again.' );
		}

		$release = Releases::get( $version );

		if ( ! $release || ! is_readable( Releases::path( $release ) ) || ! ( (int) $license->test_site || ! empty( $release['stable'] ) ) ) {
			self::refuse( 404, 'This version is no longer available. Check for updates again.' );
		}

		self::send( Releases::path( $release ), 'rc-rocket-' . $version . '.zip' );
	}

	private static function refuse( int $status, string $message ): never {
		status_header( $status );
		nocache_headers();
		header( 'Content-Type: text/plain; charset=utf-8' );
		echo esc_html( $message );
		exit;
	}

	public static function send( string $path, string $name ): never {
		while ( ob_get_level() ) {
			ob_end_clean();
		}

		nocache_headers();
		header( 'Content-Type: application/zip' );
		header( 'Content-Disposition: attachment; filename="' . $name . '"' );
		header( 'Content-Length: ' . (string) filesize( $path ) );
		header( 'X-Content-Type-Options: nosniff' );
		readfile( $path ); // phpcs:ignore WordPress.WP.AlternativeFunctions
		exit;
	}
}
