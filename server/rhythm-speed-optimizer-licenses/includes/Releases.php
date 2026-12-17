<?php
declare( strict_types=1 );

namespace RhythmLicenses;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * The plugin zips. A new upload only reaches test sites; someone has to press
 * "Release to all sites" before client sites are offered it.
 */
final class Releases {

	private const OPTION = 'rsol_releases';

	/**
	 * Where the zips live. The folder and file names are random because hosts
	 * running nginx ignore .htaccess. Better still, define RSOL_RELEASES_DIR
	 * as a folder outside the web root.
	 */
	public static function dir(): string {
		if ( defined( 'RSOL_RELEASES_DIR' ) ) {
			$dir = untrailingslashit( (string) RSOL_RELEASES_DIR );
		} else {
			$name = (string) get_option( 'rsol_dir', '' );

			if ( '' === $name ) {
				$name = 'rsol-' . bin2hex( random_bytes( 16 ) );
				update_option( 'rsol_dir', $name, false );
			}

			$dir = wp_upload_dir( null, false )['basedir'] . '/' . $name;
		}

		if ( ! is_dir( $dir ) ) {
			wp_mkdir_p( $dir );
			file_put_contents( $dir . '/index.html', '' ); // phpcs:ignore WordPress.WP.AlternativeFunctions
			file_put_contents( $dir . '/.htaccess', "Require all denied\n" ); // phpcs:ignore WordPress.WP.AlternativeFunctions
		}

		return $dir;
	}

	/** @return array<string, array<string, mixed>> Newest first. */
	public static function all(): array {
		$all = get_option( self::OPTION, [] );
		$all = is_array( $all ) ? $all : [];

		uksort( $all, static fn( $a, $b ): int => version_compare( (string) $b, (string) $a ) );

		return $all;
	}

	public static function get( string $version ): ?array {
		return self::all()[ $version ] ?? null;
	}

	/** The newest version a site should have. */
	public static function newest( bool $test_site ): ?array {
		foreach ( self::all() as $release ) {
			if ( $test_site || ! empty( $release['stable'] ) ) {
				return $release;
			}
		}

		return null;
	}

	public static function path( array $release ): string {
		return self::dir() . '/' . basename( (string) $release['file'] );
	}

	/** @return array|\WP_Error The stored release. */
	public static function add( string $zip_path ): array|\WP_Error {
		$info = self::inspect( $zip_path );

		if ( is_wp_error( $info ) ) {
			return $info;
		}

		$all = self::all();

		if ( isset( $all[ $info['version'] ] ) ) {
			/* translators: %s: version number */
			return new \WP_Error( 'exists', sprintf( __( 'Version %s is already here. Raise the version number in the plugin and build a new zip.', 'rhythm-speed-optimizer-licenses' ), $info['version'] ) );
		}

		$info['file'] = $info['version'] . '-' . bin2hex( random_bytes( 12 ) ) . '.zip';

		if ( ! copy( $zip_path, self::path( $info ) ) ) {
			return new \WP_Error( 'copy', __( 'The zip could not be saved. Check that the uploads folder is writable.', 'rhythm-speed-optimizer-licenses' ) );
		}

		$info['size']     = (int) filesize( self::path( $info ) );
		$info['uploaded'] = time();
		$info['stable']   = false;

		$all[ $info['version'] ] = $info;
		update_option( self::OPTION, $all, false );

		return $info;
	}

	public static function set_stable( string $version, bool $stable ): void {
		$all = self::all();

		if ( isset( $all[ $version ] ) ) {
			$all[ $version ]['stable'] = $stable;
			update_option( self::OPTION, $all, false );
		}
	}

	public static function delete( string $version ): void {
		$all = self::all();

		if ( isset( $all[ $version ] ) ) {
			wp_delete_file( self::path( $all[ $version ] ) );
			unset( $all[ $version ] );
			update_option( self::OPTION, $all, false );
		}
	}

	/**
	 * Whatever is stored here gets installed on every client site, so refuse
	 * anything that is not a proper Rhythm Speed Optimizer build.
	 */
	private static function inspect( string $path ): array|\WP_Error {
		if ( ! class_exists( \ZipArchive::class ) ) {
			return new \WP_Error( 'ziparchive', __( 'This server is missing the PHP zip extension.', 'rhythm-speed-optimizer-licenses' ) );
		}

		$zip = new \ZipArchive();

		if ( true !== $zip->open( $path ) ) {
			return new \WP_Error( 'zip', __( 'That file is not a zip.', 'rhythm-speed-optimizer-licenses' ) );
		}

		$wrong = new \WP_Error( 'wrong_zip', __( 'That is not a Rhythm Speed Optimizer build. Use the file named rc-rocket-X.Y.Z.zip, not "Source code (zip)".', 'rhythm-speed-optimizer-licenses' ) );

		for ( $i = 0; $i < $zip->numFiles; $i++ ) {
			$name = (string) $zip->getNameIndex( $i );

			if ( ! str_starts_with( $name, 'rc-rocket/' ) || str_contains( $name, '..' ) ) {
				$zip->close();

				return $wrong;
			}
		}

		$main     = (string) $zip->getFromName( 'rc-rocket/rc-rocket.php' );
		$readme   = (string) $zip->getFromName( 'rc-rocket/readme.txt' );
		$licensed = false !== $zip->locateName( 'rc-rocket/src/Update/License.php' );
		$zip->close();

		$header = static fn( string $name, string $text ): string => preg_match( '/^[ \t\/*#@]*' . preg_quote( $name, '/' ) . ':[ \t]*(.+)$/mi', $text, $m ) ? trim( $m[1] ) : '';

		$version = $header( 'Version', $main );

		if ( ! preg_match( '/^\d+\.\d+\.\d+$/', $version ) ) {
			return $wrong;
		}

		if ( ! $licensed ) {
			/* translators: %s: version number */
			return new \WP_Error( 'too_old', sprintf( __( 'Version %s does not know about license keys. Upload 0.13.0 or newer.', 'rhythm-speed-optimizer-licenses' ), $version ) );
		}

		$changelog = '';

		if ( preg_match( '/^= ' . preg_quote( $version, '/' ) . ' =\s*$(.*?)(?=^= |\z)/ms', $readme, $m ) ) {
			$changelog = trim( $m[1] );
		}

		return [
			'version'      => $version,
			'requires'     => $header( 'Requires at least', $main ),
			'requires_php' => $header( 'Requires PHP', $main ),
			'tested'       => $header( 'Tested up to', $readme ),
			'changelog'    => $changelog,
		];
	}

	/**
	 * A copy of the zip with the site's key inside, so installing it is all
	 * there is to do. The caller deletes the file.
	 */
	public static function with_key( array $release, string $key ): string|\WP_Error {
		require_once ABSPATH . 'wp-admin/includes/file.php';

		$temp = wp_tempnam( 'rhythm-speed-optimizer.zip' );
		$zip  = new \ZipArchive();

		if ( ! copy( self::path( $release ), $temp ) || true !== $zip->open( $temp ) ) {
			return new \WP_Error( 'temp', __( 'The zip could not be prepared.', 'rhythm-speed-optimizer-licenses' ) );
		}

		$zip->addFromString( 'rc-rocket/license-key.php', "<?php\nif ( ! defined( 'ABSPATH' ) ) {\n\texit;\n}\n\nreturn '" . $key . "';\n" );
		$zip->close();

		return $temp;
	}
}
