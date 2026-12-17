<?php
declare( strict_types=1 );

namespace RhythmLicenses;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/** One row per client site: its domain, its key and what it last told us. */
final class Licenses {

	private const DB_VERSION = '1';

	/** No 0/O or 1/I/L: keys get read out over the phone. */
	private const ALPHABET = '23456789ABCDEFGHJKMNPQRSTUVWXYZ';

	/** A copy of a client site on one of these still counts as that client. */
	private const STAGING_HOSTS = [ 'kinsta.cloud', 'wpengine.com', 'wpenginepowered.com', 'flywheelsites.com', 'cloudwaysapps.com', 'local', 'test', 'localhost' ];

	public static function table(): string {
		global $wpdb;

		return $wpdb->prefix . 'rhythm_licenses';
	}

	public static function install(): void {
		global $wpdb;

		require_once ABSPATH . 'wp-admin/includes/upgrade.php';

		$table   = self::table();
		$charset = $wpdb->get_charset_collate();

		dbDelta(
			"CREATE TABLE {$table} (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  domain varchar(190) NOT NULL,
  license_key varchar(40) NOT NULL,
  status varchar(10) NOT NULL DEFAULT 'active',
  test_site tinyint(1) NOT NULL DEFAULT 0,
  version varchar(20) NOT NULL DEFAULT '',
  created_at datetime NOT NULL,
  last_seen datetime DEFAULT NULL,
  PRIMARY KEY  (id),
  UNIQUE KEY domain (domain),
  UNIQUE KEY license_key (license_key)
) {$charset};"
		);

		update_option( 'rsol_db_version', self::DB_VERSION, true );
	}

	public static function maybe_upgrade(): void {
		if ( self::DB_VERSION !== get_option( 'rsol_db_version' ) ) {
			self::install();
		}
	}

	/** "https://www.Example.com/blog" and "example.com" are the same site. */
	public static function normalize( string $value ): string {
		$value = strtolower( trim( $value ) );

		if ( '' === $value ) {
			return '';
		}

		$parts = wp_parse_url( str_contains( $value, '://' ) ? $value : 'https://' . $value );
		$host  = (string) ( $parts['host'] ?? '' );
		$host  = (string) preg_replace( '/^www\./', '', rtrim( $host, '.' ) );

		if ( ! preg_match( '/^[a-z0-9]([a-z0-9.-]*[a-z0-9])?$/', $host ) ) {
			return '';
		}

		$port = (int) ( $parts['port'] ?? 0 );

		return $host . ( $port && ! in_array( $port, [ 80, 443 ], true ) ? ':' . $port : '' );
	}

	/** May a key issued for $licensed be used on $site (both normalized)? */
	public static function covers( string $licensed, string $site ): bool {
		if ( '' === $site || '' === $licensed ) {
			return false;
		}

		if ( $site === $licensed || str_ends_with( $site, '.' . $licensed ) ) {
			return true;
		}

		$host = (string) strtok( $site, ':' );

		/** @param string[] $hosts Domains whose sites count as staging copies. */
		foreach ( (array) apply_filters( 'rhythm_licenses_staging_hosts', self::STAGING_HOSTS ) as $staging ) {
			if ( $host === $staging || str_ends_with( $host, '.' . $staging ) ) {
				return true;
			}
		}

		return false;
	}

	public static function new_key(): string {
		$groups = [];

		for ( $g = 0; $g < 4; $g++ ) {
			$group = '';

			for ( $i = 0; $i < 5; $i++ ) {
				$group .= self::ALPHABET[ random_int( 0, strlen( self::ALPHABET ) - 1 ) ];
			}

			$groups[] = $group;
		}

		return 'RSO-' . implode( '-', $groups );
	}

	/** Creates the license, or returns null when the domain already has one. */
	public static function add( string $domain, bool $test_site ): ?object {
		global $wpdb;

		if ( self::by_domain( $domain ) ) {
			return null;
		}

		$wpdb->insert( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			self::table(),
			[
				'domain'      => $domain,
				'license_key' => self::new_key(),
				'test_site'   => $test_site ? 1 : 0,
				'created_at'  => current_time( 'mysql', true ),
			]
		);

		return self::by_domain( $domain );
	}

	/** @return object[] */
	public static function all( string $search = '' ): array {
		global $wpdb;

		$table = self::table();

		if ( '' !== $search ) {
			$like = '%' . $wpdb->esc_like( $search ) . '%';

			return (array) $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$table} WHERE domain LIKE %s OR license_key LIKE %s ORDER BY domain", $like, $like ) ); // phpcs:ignore
		}

		return (array) $wpdb->get_results( "SELECT * FROM {$table} ORDER BY domain" ); // phpcs:ignore
	}

	public static function get( int $id ): ?object {
		return self::find( 'id', (string) $id );
	}

	public static function by_domain( string $domain ): ?object {
		return self::find( 'domain', $domain );
	}

	public static function by_key( string $key ): ?object {
		$key = strtoupper( trim( $key ) );

		return preg_match( '/^RSO(-[A-Z0-9]{5}){4}$/', $key ) ? self::find( 'license_key', $key ) : null;
	}

	/** @param 'id'|'domain'|'license_key' $column */
	private static function find( string $column, string $value ): ?object {
		global $wpdb;

		$table = self::table();

		return $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$table} WHERE {$column} = %s", $value ) ) ?: null; // phpcs:ignore
	}

	public static function update( int $id, array $data ): void {
		global $wpdb;

		$wpdb->update( self::table(), $data, [ 'id' => $id ] ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
	}

	public static function delete( int $id ): void {
		global $wpdb;

		$wpdb->delete( self::table(), [ 'id' => $id ] ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
	}
}
