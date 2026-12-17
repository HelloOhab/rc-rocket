<?php
declare( strict_types=1 );

namespace RhythmLicenses;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/** The screen on our own site: sites and keys, versions, and setup. */
final class Admin {

	private const PAGE = 'rhythm-licenses';

	public function hooks(): void {
		add_action( 'admin_menu', [ $this, 'menu' ] );

		foreach ( [ 'add_sites', 'site', 'site_zip', 'upload', 'release', 'setup' ] as $action ) {
			add_action( 'admin_post_rsol_' . $action, [ $this, $action ] );
		}
	}

	public function menu(): void {
		add_menu_page(
			__( 'Speed Optimizer Licenses', 'rhythm-speed-optimizer-licenses' ),
			__( 'Optimizer Licenses', 'rhythm-speed-optimizer-licenses' ),
			'manage_options',
			self::PAGE,
			[ $this, 'page' ],
			'dashicons-admin-network',
			67
		);
	}

	// -------------------------------------------------------------- actions

	private function guard( string $action ): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You are not allowed to do this.', 'rhythm-speed-optimizer-licenses' ), 403 );
		}

		check_admin_referer( 'rsol_' . $action );
	}

	private function field( string $name ): string {
		return sanitize_text_field( wp_unslash( (string) ( $_POST[ $name ] ?? '' ) ) ); // phpcs:ignore WordPress.Security.NonceVerification
	}

	private function back( string $tab, string $message, bool $error = false ): never {
		set_transient( 'rsol_notice_' . get_current_user_id(), [ $message, $error ], MINUTE_IN_SECONDS );
		wp_safe_redirect( admin_url( 'admin.php?page=' . self::PAGE . '&tab=' . $tab ) );
		exit;
	}

	public function add_sites(): void {
		$this->guard( 'add_sites' );

		$added   = 0;
		$skipped = [];
		$lines   = preg_split( '/[\s,]+/', sanitize_textarea_field( wp_unslash( (string) ( $_POST['domains'] ?? '' ) ) ), -1, PREG_SPLIT_NO_EMPTY ); // phpcs:ignore WordPress.Security.NonceVerification

		foreach ( (array) $lines as $line ) {
			$domain = Licenses::normalize( $line );

			if ( '' === $domain || ! preg_match( '/[.:]/', $domain ) ) {
				$skipped[] = $line . ' (not a domain)';
			} elseif ( Licenses::add( $domain, '1' === $this->field( 'test_site' ) ) ) {
				++$added;
			} else {
				$skipped[] = $domain . ' (already on the list)';
			}
		}

		$message = sprintf( 1 === $added ? '%d site added.' : '%d sites added.', $added );
		$this->back( 'sites', $message . ( $skipped ? ' Skipped: ' . implode( ', ', $skipped ) . '.' : '' ), ! $added );
	}

	public function site(): void {
		$this->guard( 'site' );

		$license = Licenses::get( absint( $this->field( 'id' ) ) );

		if ( ! $license ) {
			$this->back( 'sites', 'That site is no longer on the list.', true );
		}

		$id = (int) $license->id;

		switch ( $this->field( 'do' ) ) {
			case 'off':
				Licenses::update( $id, [ 'status' => 'off' ] );
				$this->back( 'sites', $license->domain . ' no longer gets updates. The plugin itself keeps working there.' );
			case 'on':
				Licenses::update( $id, [ 'status' => 'active' ] );
				$this->back( 'sites', $license->domain . ' gets updates again.' );
			case 'test':
				Licenses::update( $id, [ 'test_site' => 1 ] );
				$this->back( 'sites', $license->domain . ' is now a test site. Also tick "Get test versions early" in the plugin on that site.' );
			case 'client':
				Licenses::update( $id, [ 'test_site' => 0 ] );
				$this->back( 'sites', $license->domain . ' now only gets versions released to all sites.' );
			case 'new_key':
				Licenses::update( $id, [ 'license_key' => Licenses::new_key(), 'last_seen' => null ] );
				$this->back( 'sites', $license->domain . ' has a new key. The old one stopped working.' );
			case 'delete':
				Licenses::delete( $id );
				$this->back( 'sites', $license->domain . ' was removed and its key stopped working.' );
		}

		$this->back( 'sites', 'Nothing was changed.', true );
	}

	/** The plugin zip with this site's key already in it. */
	public function site_zip(): void {
		$this->guard( 'site_zip' );

		$license = Licenses::get( absint( $this->field( 'id' ) ) );
		$release = $license ? Releases::newest( (bool) (int) $license->test_site ) : null;

		if ( ! $license || ! $release ) {
			$this->back( 'sites', 'There is no version to download for this site yet. Upload one under Versions and release it.', true );
		}

		$temp = Releases::with_key( $release, (string) $license->license_key );

		if ( is_wp_error( $temp ) ) {
			$this->back( 'sites', $temp->get_error_message(), true );
		}

		register_shutdown_function( static fn() => @unlink( $temp ) ); // phpcs:ignore
		Api::send( $temp, 'rhythm-speed-optimizer-' . preg_replace( '/[^a-z0-9.-]/', '-', (string) $license->domain ) . '.zip' );
	}

	public function upload(): void {
		$this->guard( 'upload' );

		$file = $_FILES['zip'] ?? null; // phpcs:ignore WordPress.Security

		if ( ! is_array( $file ) || UPLOAD_ERR_OK !== (int) $file['error'] || ! is_uploaded_file( (string) $file['tmp_name'] ) ) {
			$this->back( 'versions', 'The upload did not arrive. Choose the zip and try again.', true );
		}

		$release = Releases::add( (string) $file['tmp_name'] );

		if ( is_wp_error( $release ) ) {
			$this->back( 'versions', $release->get_error_message(), true );
		}

		$this->back( 'versions', sprintf( 'Version %s is ready for test sites. Client sites do not see it yet.', $release['version'] ) );
	}

	public function release(): void {
		$this->guard( 'release' );

		$version = $this->field( 'version' );

		if ( ! Releases::get( $version ) ) {
			$this->back( 'versions', 'That version is no longer here.', true );
		}

		switch ( $this->field( 'do' ) ) {
			case 'stable':
				Releases::set_stable( $version, true );
				$this->back( 'versions', sprintf( 'Version %s is released to all sites. They see it within about 12 hours, or straight away after Dashboard → Updates → Check again.', $version ) );
			case 'beta':
				Releases::set_stable( $version, false );
				$this->back( 'versions', sprintf( 'Version %s is back to test sites only. Sites that already updated keep it.', $version ) );
			case 'delete':
				Releases::delete( $version );
				$this->back( 'versions', sprintf( 'Version %s was deleted.', $version ) );
		}

		$this->back( 'versions', 'Nothing was changed.', true );
	}

	public function setup(): void {
		$this->guard( 'setup' );

		if ( 'close' === $this->field( 'do' ) ) {
			Setup::close();
			$this->back( 'setup', 'Setup is closed. The link no longer works.' );
		}

		$state = Setup::open();

		if ( is_wp_error( $state ) ) {
			$this->back( 'setup', $state->get_error_message(), true );
		}

		$this->back( 'setup', 'Setup is open for 24 hours.' );
	}

	// --------------------------------------------------------------- screen

	public function page(): void {
		$tab    = sanitize_key( $_GET['tab'] ?? 'sites' ); // phpcs:ignore WordPress.Security.NonceVerification
		$tabs   = [ 'sites' => 'Sites', 'versions' => 'Versions', 'setup' => 'Set up existing sites' ];
		$tab    = isset( $tabs[ $tab ] ) ? $tab : 'sites';
		$notice = get_transient( 'rsol_notice_' . get_current_user_id() );
		?>
		<div class="wrap rsol">
			<h1>Speed Optimizer Licenses</h1>
			<?php
			if ( is_array( $notice ) ) {
				delete_transient( 'rsol_notice_' . get_current_user_id() );
				printf( '<div class="notice notice-%s is-dismissible"><p>%s</p></div>', $notice[1] ? 'error' : 'success', esc_html( (string) $notice[0] ) );
			}
			?>
			<nav class="nav-tab-wrapper">
				<?php foreach ( $tabs as $id => $label ) : ?>
					<a class="nav-tab <?php echo $id === $tab ? 'nav-tab-active' : ''; ?>" href="<?php echo esc_url( admin_url( 'admin.php?page=' . self::PAGE . '&tab=' . $id ) ); ?>"><?php echo esc_html( $label ); ?></a>
				<?php endforeach; ?>
			</nav>
			<?php
			match ( $tab ) {
				'versions' => $this->versions_tab(),
				'setup'    => $this->setup_tab(),
				default    => $this->sites_tab(),
			};
			?>
		</div>
		<style>
			.rsol h2 { margin: 28px 0 8px; }
			.rsol p { max-width: 70ch; }
			.rsol form.rsol-inline { display: inline; }
			.rsol textarea { width: 100%; max-width: 480px; display: block; margin: 4px 0 10px; }
			.rsol-scroll { overflow-x: auto; }
			.rsol-scroll table { min-width: 860px; }
			.rsol td { vertical-align: middle; }
			.rsol td code { white-space: nowrap; }
			.rsol .rsol-muted { color: #646970; }
			.rsol .rsol-off td:not(:last-child) { opacity: .55; }
			.rsol .rsol-tag { display: inline-block; padding: 1px 8px; border-radius: 10px; background: #f0f0f1; font-size: 12px; white-space: nowrap; }
			.rsol .rsol-tag.is-test { background: #fcf0d3; color: #6e4e00; }
			.rsol .rsol-tag.is-all { background: #dff3e4; color: #12512a; }
			.rsol .rsol-actions { white-space: nowrap; }
			.rsol .rsol-actions .button, .rsol .rsol-actions .button-link { vertical-align: middle; }
			.rsol-bar { display: flex; flex-wrap: wrap; gap: 8px 16px; justify-content: space-between; align-items: center; margin: 28px 0 8px; }
			.rsol-bar h2 { margin: 0; }
		</style>
		<script>
			document.addEventListener( 'submit', function ( e ) {
				var button = e.submitter;
				if ( button && button.dataset.confirm && ! window.confirm( button.dataset.confirm ) ) { e.preventDefault(); }
			} );
			document.addEventListener( 'click', function ( e ) {
				var button = e.target.closest( '[data-copy]' );
				if ( ! button ) { return; }
				navigator.clipboard.writeText( button.dataset.copy ).then( function () {
					var label = button.textContent;
					button.textContent = 'Copied';
					setTimeout( function () { button.textContent = label; }, 1500 );
				} );
			} );
		</script>
		<?php
	}

	private function open_form( string $action, array $hidden = [], string $attributes = 'class="rsol-inline"' ): void {
		printf( '<form method="post" action="%s" %s>', esc_url( admin_url( 'admin-post.php' ) ), $attributes ); // phpcs:ignore WordPress.Security.EscapeOutput -- fixed strings below.
		printf( '<input type="hidden" name="action" value="rsol_%s">', esc_attr( $action ) );
		wp_nonce_field( 'rsol_' . $action, '_wpnonce', false );

		foreach ( $hidden as $name => $value ) {
			printf( '<input type="hidden" name="%s" value="%s">', esc_attr( $name ), esc_attr( (string) $value ) );
		}
	}

	private function button( string $do, string $label, string $confirm = '', string $class = 'button button-small' ): void {
		printf(
			'<button class="%s" name="do" value="%s" %s>%s</button> ',
			esc_attr( $class ),
			esc_attr( $do ),
			'' === $confirm ? '' : 'data-confirm="' . esc_attr( $confirm ) . '"', // phpcs:ignore WordPress.Security.EscapeOutput
			esc_html( $label )
		);
	}

	private function sites_tab(): void {
		$search = sanitize_text_field( wp_unslash( (string) ( $_GET['s'] ?? '' ) ) ); // phpcs:ignore WordPress.Security.NonceVerification
		$sites  = Licenses::all( $search );
		?>
		<h2>Add sites</h2>
		<?php $this->open_form( 'add_sites', [], '' ); ?>
			<label for="rsol-domains">One domain per line. Each site gets its own license key.</label>
			<textarea id="rsol-domains" name="domains" rows="4" placeholder="example.com" required></textarea>
			<p><label><input type="checkbox" name="test_site" value="1"> These are test sites: they can get new versions before everyone else</label></p>
			<p><button class="button button-primary">Add sites</button></p>
		</form>

		<div class="rsol-bar">
			<h2><?php echo esc_html( '' === $search ? sprintf( 'Sites (%d)', count( $sites ) ) : sprintf( 'Sites matching "%s" (%d)', $search, count( $sites ) ) ); ?></h2>
			<form method="get">
				<input type="hidden" name="page" value="<?php echo esc_attr( self::PAGE ); ?>">
				<label class="screen-reader-text" for="rsol-search">Search sites</label>
				<input type="search" id="rsol-search" name="s" value="<?php echo esc_attr( $search ); ?>">
				<button class="button">Search sites</button>
			</form>
		</div>

		<?php if ( ! $sites ) : ?>
			<p class="rsol-muted"><?php echo '' === $search ? 'No sites yet. Add the first ones above.' : 'No site matches that search.'; ?></p>
			<?php
			return;
		endif;
		?>
		<div class="rsol-scroll"><table class="widefat striped">
			<thead><tr><th>Site</th><th>License key</th><th>Version</th><th>Last check</th><th>Gets</th><th>Actions</th></tr></thead>
			<tbody>
			<?php
			foreach ( $sites as $site ) :
				$active = 'active' === $site->status;
				?>
				<tr class="<?php echo $active ? '' : 'rsol-off'; ?>">
					<td><strong><?php echo esc_html( $site->domain ); ?></strong></td>
					<td><code><?php echo esc_html( substr( (string) $site->license_key, 0, 9 ) . '…' ); ?></code> <button type="button" class="button-link" data-copy="<?php echo esc_attr( $site->license_key ); ?>" aria-label="<?php echo esc_attr( 'Copy the key for ' . $site->domain ); ?>">Copy</button></td>
					<td><?php echo '' === $site->version ? '<span class="rsol-muted">–</span>' : esc_html( $site->version ); ?></td>
					<td><?php echo $site->last_seen ? esc_html( human_time_diff( (int) strtotime( $site->last_seen . ' UTC' ) ) . ' ago' ) : '<span class="rsol-muted">Not connected yet</span>'; ?></td>
					<td>
					<?php
					if ( ! $active ) {
						echo '<span class="rsol-tag">No updates</span>';
					} elseif ( (int) $site->test_site ) {
						echo '<span class="rsol-tag is-test">Test versions</span>';
					} else {
						echo '<span class="rsol-tag is-all">Released versions</span>';
					}
					?>
					</td>
					<td class="rsol-actions">
						<?php
						$this->open_form( 'site_zip', [ 'id' => $site->id ] );
						echo '<button class="button button-small" title="The plugin with this site\'s key already inside">Download plugin</button></form> ';

						$this->open_form( 'site', [ 'id' => $site->id ] );
						(int) $site->test_site ? $this->button( 'client', 'Make client site' ) : $this->button( 'test', 'Make test site' );
						$active ? $this->button( 'off', 'Switch off', 'Stop updates for ' . $site->domain . '?' ) : $this->button( 'on', 'Switch on' );
						$this->button( 'new_key', 'New key', 'Give ' . $site->domain . ' a new key? Its current key stops working at once.' );
						$this->button( 'delete', 'Delete', 'Remove ' . $site->domain . ' and its key?', 'button-link button-link-delete' );
						echo '</form>';
						?>
					</td>
				</tr>
			<?php endforeach; ?>
			</tbody>
		</table></div>
		<?php
	}

	private function versions_tab(): void {
		$releases = Releases::all();
		$running  = array_count_values( array_filter( array_map( static fn( $s ) => (string) $s->version, Licenses::all() ) ) );
		?>
		<h2>Upload a version</h2>
		<p>Use the file named <code>rc-rocket-X.Y.Z.zip</code>. It goes to test sites first. Client sites get it only after you release it.</p>
		<?php $this->open_form( 'upload', [], 'enctype="multipart/form-data"' ); ?>
			<label class="screen-reader-text" for="rsol-zip">Plugin zip</label>
			<input type="file" id="rsol-zip" name="zip" accept=".zip" required>
			<button class="button button-primary">Upload</button>
		</form>

		<h2>Versions</h2>
		<?php if ( ! $releases ) : ?>
			<p class="rsol-muted">No versions yet.</p>
			<?php
			return;
		endif;
		?>
		<div class="rsol-scroll"><table class="widefat striped">
			<thead><tr><th>Version</th><th>Who gets it</th><th>Sites running it</th><th>Uploaded</th><th>Size</th><th>Actions</th></tr></thead>
			<tbody>
			<?php foreach ( $releases as $version => $release ) : ?>
				<tr>
					<td><strong><?php echo esc_html( (string) $version ); ?></strong></td>
					<td><?php echo empty( $release['stable'] ) ? '<span class="rsol-tag is-test">Test sites only</span>' : '<span class="rsol-tag is-all">All sites</span>'; ?></td>
					<td><?php echo esc_html( (string) ( $running[ $version ] ?? 0 ) ); ?></td>
					<td><?php echo esc_html( wp_date( (string) get_option( 'date_format' ), (int) $release['uploaded'] ) ); ?></td>
					<td><?php echo esc_html( (string) size_format( (int) $release['size'] ) ); ?></td>
					<td class="rsol-actions">
						<?php
						$this->open_form( 'release', [ 'version' => $version ] );
						empty( $release['stable'] )
							? $this->button( 'stable', 'Release to all sites', 'Release version ' . $version . ' to all client sites?', 'button button-small button-primary' )
							: $this->button( 'beta', 'Back to test sites only', 'Stop offering version ' . $version . ' to client sites?' );
						$this->button( 'delete', 'Delete', 'Delete version ' . $version . '?', 'button-link button-link-delete' );
						echo '</form>';
						?>
					</td>
				</tr>
			<?php endforeach; ?>
			</tbody>
		</table></div>
		<?php
	}

	private function setup_tab(): void {
		$state = Setup::state();
		?>
		<h2>Move existing sites to license keys</h2>
		<p>Sites on version 0.12.9 or older cannot use a license key yet. Install this small helper plugin on them once. It fetches the site's own key, makes the update appear in Dashboard → Updates, and removes itself after the update.</p>
		<ol>
			<li>Add the domains under <strong>Sites</strong>. A site that is not on the list gets nothing.</li>
			<li>Upload version 0.13.0 or newer under <strong>Versions</strong>, test it, and release it to all sites.</li>
			<li>Open setup below and install the zip on each site, by hand or on many sites at once through HQ.</li>
			<li>Update Rhythm Speed Optimizer on those sites as usual.</li>
		</ol>
		<?php if ( $state ) : ?>
			<p><strong>Setup is open</strong> for another <?php echo esc_html( human_time_diff( time(), (int) $state['expires'] ) ); ?>. One link for every site:</p>
			<p><input type="text" class="large-text code" readonly value="<?php echo esc_attr( $state['url'] ); ?>" aria-label="Setup zip link" onfocus="this.select()"></p>
			<p>
				<a class="button button-primary" href="<?php echo esc_url( $state['url'] ); ?>">Download the setup zip</a>
				<button type="button" class="button" data-copy="<?php echo esc_attr( $state['url'] ); ?>">Copy link</button>
				<?php
				$this->open_form( 'setup' );
				$this->button( 'close', 'Close setup now', '', 'button' );
				echo '</form>';
				?>
			</p>
		<?php else : ?>
			<?php
			$this->open_form( 'setup', [], '' );
			$this->button( 'open', 'Open setup for 24 hours', '', 'button button-primary' );
			echo '</form>';
		endif;
	}
}
