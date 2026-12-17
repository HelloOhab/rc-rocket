<?php
declare( strict_types=1 );

namespace RhythmLicenses;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Moving existing sites over without touching each one by hand.
 *
 * While setup is open (24 hours), one zip works for every site on the list:
 * a small helper plugin that fetches that site's own key, offers it the
 * update, and removes itself once the update is in.
 *
 * A site only gets a key if its domain is on the list and its key has never
 * been used, so a leaked link cannot hand out keys for running sites.
 */
final class Setup {

	private const OPTION = 'rsol_setup';

	public static function state(): ?array {
		$state = get_option( self::OPTION );

		if ( ! is_array( $state ) ) {
			return null;
		}

		if ( time() > (int) $state['expires'] ) {
			self::close();

			return null;
		}

		return $state;
	}

	public static function open(): array|\WP_Error {
		self::close();

		$token   = bin2hex( random_bytes( 24 ) );
		$uploads = wp_upload_dir( null, false );
		// Its own random folder, so this link says nothing about the token.
		$folder  = 'rsol-setup-' . bin2hex( random_bytes( 16 ) );
		$dir     = $uploads['basedir'] . '/' . $folder;

		if ( ! wp_mkdir_p( $dir ) || ! class_exists( \ZipArchive::class ) ) {
			return new \WP_Error( 'setup', __( 'The setup zip could not be created. Check that the uploads folder is writable.', 'rhythm-speed-optimizer-licenses' ) );
		}

		file_put_contents( $dir . '/index.html', '' ); // phpcs:ignore WordPress.WP.AlternativeFunctions

		$zip = new \ZipArchive();

		if ( true !== $zip->open( $dir . '/rhythm-speed-optimizer-setup.zip', \ZipArchive::CREATE ) ) {
			return new \WP_Error( 'setup', __( 'The setup zip could not be created.', 'rhythm-speed-optimizer-licenses' ) );
		}

		$zip->addFile( RSOL_DIR . 'setup/rhythm-speed-optimizer-setup.php.txt', 'rhythm-speed-optimizer-setup/rhythm-speed-optimizer-setup.php' );
		$zip->addFromString(
			'rhythm-speed-optimizer-setup/config.php',
			"<?php\nif ( ! defined( 'ABSPATH' ) ) {\n\texit;\n}\n\nreturn " . var_export( // phpcs:ignore WordPress.PHP.DevelopmentFunctions
				[
					'api'   => Api::url(),
					'token' => $token,
				],
				true
			) . ";\n"
		);
		$zip->close();

		$state = [
			'token'   => $token,
			'folder'  => $folder,
			'url'     => $uploads['baseurl'] . '/' . $folder . '/rhythm-speed-optimizer-setup.zip',
			'expires' => time() + DAY_IN_SECONDS,
		];

		update_option( self::OPTION, $state, false );

		return $state;
	}

	public static function close(): void {
		$state = get_option( self::OPTION );

		if ( is_array( $state ) && preg_match( '/^rsol-setup-[0-9a-f]{32}$/', (string) $state['folder'] ) ) {
			$dir = wp_upload_dir( null, false )['basedir'] . '/' . $state['folder'];

			foreach ( [ 'rhythm-speed-optimizer-setup.zip', 'index.html' ] as $file ) {
				wp_delete_file( $dir . '/' . $file );
			}

			@rmdir( $dir ); // phpcs:ignore
		}

		delete_option( self::OPTION );
	}

	/** The key for $domain, or an explanation. */
	public static function key_for( string $token, string $domain ): string|\WP_Error {
		$state = self::state();

		if ( ! $state || ! hash_equals( (string) $state['token'], $token ) ) {
			return new \WP_Error( 'closed', __( 'Setup is closed. Open it again on the license server and use the new zip.', 'rhythm-speed-optimizer-licenses' ) );
		}

		$license = Licenses::by_domain( $domain );

		if ( ! $license || 'active' !== $license->status ) {
			/* translators: %s: domain */
			return new \WP_Error( 'not_listed', sprintf( __( '%s is not on the license server\'s list of sites.', 'rhythm-speed-optimizer-licenses' ), $domain ) );
		}

		if ( null !== $license->last_seen ) {
			return new \WP_Error( 'in_use', __( 'This site\'s key is already in use. Enter it by hand, or give the site a new key on the license server.', 'rhythm-speed-optimizer-licenses' ) );
		}

		return (string) $license->license_key;
	}
}
