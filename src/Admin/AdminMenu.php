<?php
declare( strict_types=1 );

namespace RhythmSpeed\Admin;

use RhythmSpeed\Container;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class AdminMenu {

	public const SLUG = 'rhythm-speed-optimizer';

	public function __construct( private Container $container ) {}

	public function hooks(): void {
		add_action( 'admin_menu', [ $this, 'register_page' ] );
		add_filter( 'plugin_action_links_' . RHYTHMSPEED_BASENAME, [ $this, 'action_links' ] );
	}

	public function register_page(): void {
		$hook = add_menu_page(
			__( 'Rhythm Speed Optimizer', 'rhythm-speed-optimizer' ),
			__( 'Rhythm Speed Optimizer', 'rhythm-speed-optimizer' ),
			'manage_options',
			self::SLUG,
			[ $this, 'render' ],
			'dashicons-performance',
			66
		);

		add_action( 'load-' . $hook, [ $this, 'enqueue_on_load' ] );
	}

	public function action_links( array $links ): array {
		array_unshift(
			$links,
			sprintf(
				'<a href="%s">%s</a>',
				esc_url( admin_url( 'admin.php?page=' . self::SLUG ) ),
				esc_html__( 'Settings', 'rhythm-speed-optimizer' )
			)
		);

		return $links;
	}

	public function enqueue_on_load(): void {
		add_action( 'admin_enqueue_scripts', [ $this, 'enqueue' ] );
	}

	public function enqueue(): void {
		$script = RHYTHMSPEED_DIR . 'assets/admin/app.js';

		if ( ! file_exists( $script ) ) {
			return;
		}

		wp_enqueue_script(
			'rhythmspeed-admin-panels',
			RHYTHMSPEED_URL . 'assets/admin/panels.js',
			[ 'wp-element', 'wp-components' ],
			(string) filemtime( RHYTHMSPEED_DIR . 'assets/admin/panels.js' ),
			true
		);

		wp_enqueue_script(
			'rhythmspeed-admin',
			RHYTHMSPEED_URL . 'assets/admin/app.js',
			[ 'wp-element', 'wp-components', 'wp-api-fetch', 'wp-i18n', 'rhythmspeed-admin-panels' ],
			(string) filemtime( $script ),
			true
		);

		wp_enqueue_style( 'wp-components' );

		wp_enqueue_style(
			'rhythmspeed-admin',
			RHYTHMSPEED_URL . 'assets/admin/app.css',
			[ 'wp-components' ],
			(string) \RhythmSpeed\VERSION
		);

		wp_add_inline_script(
			'rhythmspeed-admin',
			'window.RhythmSpeedBoot = ' . wp_json_encode(
				[
					'root'    => esc_url_raw( rest_url( 'rhythm-speed/v1' ) ),
					'nonce'   => wp_create_nonce( 'wp_rest' ),
					'version' => \RhythmSpeed\VERSION,
					'siteUrl' => home_url( '/' ),
				]
			) . ';',
			'before'
		);
	}

	public function render(): void {
		if ( ! file_exists( RHYTHMSPEED_DIR . 'assets/admin/app.js' ) ) {
			printf(
				'<div class="wrap"><h1>Rhythm Speed Optimizer</h1><div class="notice notice-error"><p>%s</p></div></div>',
				esc_html__( 'The admin interface files are missing. Reinstall the plugin from its release zip.', 'rhythm-speed-optimizer' )
			);

			return;
		}

		echo '<div class="wrap"><div id="rhythmspeed-root"></div></div>';
	}
}
