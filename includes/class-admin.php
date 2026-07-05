<?php
/**
 * Admin UI: Tools > WP Cloner review screen, settings, and export handler.
 *
 * @package WP_Cloner
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class WPCL_Admin {

	const PAGE_SLUG = 'wp-cloner';

	public function __construct() {
		add_action( 'admin_menu', array( $this, 'register_menu' ) );
		add_action( 'admin_init', array( $this, 'register_settings' ) );
		add_action( 'admin_post_wpcl_export', array( $this, 'handle_export' ) );
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue' ) );
	}

	public function register_menu() {
		add_management_page(
			__( 'WP Cloner', 'wp-cloner' ),
			__( 'WP Cloner', 'wp-cloner' ),
			'manage_options',
			self::PAGE_SLUG,
			array( $this, 'render_page' )
		);
	}

	public function register_settings() {
		register_setting(
			'wpcl_settings',
			WPCL_OPT_THRESHOLD,
			array(
				'type'              => 'integer',
				'sanitize_callback' => array( $this, 'sanitize_threshold' ),
				'default'           => WPCL_DEFAULT_THRESHOLD_MB,
			)
		);
	}

	public function sanitize_threshold( $value ) {
		$value = (int) $value;
		return $value < 1 ? WPCL_DEFAULT_THRESHOLD_MB : $value;
	}

	public function enqueue( $hook ) {
		if ( 'tools_page_' . self::PAGE_SLUG !== $hook ) {
			return;
		}
		wp_enqueue_style( 'wpcl-admin', WPCL_URL . 'assets/css/admin.css', array(), WPCL_VERSION );
		wp_enqueue_script( 'wpcl-admin', WPCL_URL . 'assets/js/admin.js', array(), WPCL_VERSION, true );
	}

	public function render_page() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You do not have permission to access this page.', 'wp-cloner' ) );
		}
		$tab = isset( $_GET['tab'] ) ? sanitize_key( wp_unslash( $_GET['tab'] ) ) : 'export';
		?>
		<div class="wrap wpcl-wrap">
			<h1><?php esc_html_e( 'WP Cloner', 'wp-cloner' ); ?></h1>
			<h2 class="nav-tab-wrapper">
				<a href="<?php echo esc_url( $this->tab_url( 'export' ) ); ?>" class="nav-tab <?php echo 'settings' === $tab ? '' : 'nav-tab-active'; ?>"><?php esc_html_e( 'Export', 'wp-cloner' ); ?></a>
				<a href="<?php echo esc_url( $this->tab_url( 'settings' ) ); ?>" class="nav-tab <?php echo 'settings' === $tab ? 'nav-tab-active' : ''; ?>"><?php esc_html_e( 'Settings', 'wp-cloner' ); ?></a>
			</h2>
			<?php
			if ( 'settings' === $tab ) {
				$this->render_settings_tab();
			} else {
				$this->render_export_tab();
			}
			?>
		</div>
		<?php
	}

	private function tab_url( $tab ) {
		return add_query_arg(
			array(
				'page' => self::PAGE_SLUG,
				'tab'  => $tab,
			),
			admin_url( 'tools.php' )
		);
	}

	private function render_export_tab() {
		require_once WPCL_DIR . 'includes/class-exporter.php';
		$exporter = new WPCL_Exporter();
		$files    = $exporter->scan_large_files();
		$tables   = $exporter->list_tables();
		$threshold_mb = (int) get_option( WPCL_OPT_THRESHOLD, WPCL_DEFAULT_THRESHOLD_MB );
		$import_url   = plugins_url( 'import.php', WPCL_FILE );
		?>
		<p class="wpcl-intro">
			<?php esc_html_e( 'Review what will be exported, then generate a portable .wpcl archive of this site.', 'wp-cloner' ); ?>
		</p>

		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
			<input type="hidden" name="action" value="wpcl_export" />
			<?php wp_nonce_field( 'wpcl_export' ); ?>

			<h2><?php esc_html_e( 'Large files', 'wp-cloner' ); ?></h2>
			<p class="description">
				<?php
				printf(
					/* translators: %d: size threshold in megabytes. */
					esc_html__( 'Files at or above %d MB. Uncheck any you want to exclude. Everything below this size is always included.', 'wp-cloner' ),
					(int) $threshold_mb
				);
				?>
			</p>
			<?php if ( empty( $files ) ) : ?>
				<p class="wpcl-empty"><?php esc_html_e( 'No files reach the threshold.', 'wp-cloner' ); ?></p>
			<?php else : ?>
				<table class="widefat striped wpcl-table">
					<thead>
						<tr>
							<td class="check-column"><input type="checkbox" class="wpcl-check-all" data-target="files" checked /></td>
							<th><?php esc_html_e( 'File', 'wp-cloner' ); ?></th>
							<th><?php esc_html_e( 'Path', 'wp-cloner' ); ?></th>
							<th class="wpcl-size"><?php esc_html_e( 'Size', 'wp-cloner' ); ?></th>
						</tr>
					</thead>
					<tbody>
						<?php foreach ( $files as $file ) : ?>
							<tr>
								<th scope="row" class="check-column">
									<input type="checkbox" name="included_files[]" class="wpcl-file-check" value="<?php echo esc_attr( $file['relative'] ); ?>" checked />
								</th>
								<td><?php echo esc_html( basename( $file['relative'] ) ); ?></td>
								<td class="wpcl-path"><?php echo esc_html( $file['relative'] ); ?></td>
								<td class="wpcl-size"><?php echo esc_html( size_format( $file['size'], 1 ) ); ?></td>
							</tr>
						<?php endforeach; ?>
					</tbody>
				</table>
			<?php endif; ?>

			<h2><?php esc_html_e( 'Database tables', 'wp-cloner' ); ?></h2>
			<p class="description"><?php esc_html_e( 'Uncheck any table you want to exclude from the export.', 'wp-cloner' ); ?></p>
			<?php if ( empty( $tables ) ) : ?>
				<p class="wpcl-empty"><?php esc_html_e( 'No tables found.', 'wp-cloner' ); ?></p>
			<?php else : ?>
				<table class="widefat striped wpcl-table">
					<thead>
						<tr>
							<td class="check-column"><input type="checkbox" class="wpcl-check-all" data-target="tables" checked /></td>
							<th><?php esc_html_e( 'Table', 'wp-cloner' ); ?></th>
							<th class="wpcl-size"><?php esc_html_e( 'Rows (approx.)', 'wp-cloner' ); ?></th>
						</tr>
					</thead>
					<tbody>
						<?php foreach ( $tables as $table ) : ?>
							<tr>
								<th scope="row" class="check-column">
									<input type="checkbox" name="included_tables[]" class="wpcl-table-check" value="<?php echo esc_attr( $table['name'] ); ?>" checked />
								</th>
								<td><?php echo esc_html( $table['name'] ); ?></td>
								<td class="wpcl-size"><?php echo esc_html( number_format_i18n( $table['rows'] ) ); ?></td>
							</tr>
						<?php endforeach; ?>
					</tbody>
				</table>
			<?php endif; ?>

			<p class="submit">
				<button type="submit" class="button button-primary button-hero"><?php esc_html_e( 'Export site to .wpcl', 'wp-cloner' ); ?></button>
			</p>
			<p class="description wpcl-note">
				<?php esc_html_e( 'Large sites can take a while. Keep this tab open until the download begins.', 'wp-cloner' ); ?>
			</p>
		</form>

		<hr />
		<h2><?php esc_html_e( 'Importing on another site', 'wp-cloner' ); ?></h2>
		<p><?php esc_html_e( 'Install and activate WP Cloner on the destination site, then open its standalone import page:', 'wp-cloner' ); ?></p>
		<p><code><?php echo esc_html( $import_url ); ?></code></p>
		<p class="description"><?php esc_html_e( 'The import page asks for the destination site\'s import token, shown under Settings on that site.', 'wp-cloner' ); ?></p>
		<?php
	}

	private function render_settings_tab() {
		?>
		<form method="post" action="options.php">
			<?php settings_fields( 'wpcl_settings' ); ?>
			<table class="form-table" role="presentation">
				<tr>
					<th scope="row"><label for="wpcl_threshold"><?php esc_html_e( 'Large file threshold (MB)', 'wp-cloner' ); ?></label></th>
					<td>
						<input name="<?php echo esc_attr( WPCL_OPT_THRESHOLD ); ?>" id="wpcl_threshold" type="number" min="1" step="1" value="<?php echo esc_attr( get_option( WPCL_OPT_THRESHOLD, WPCL_DEFAULT_THRESHOLD_MB ) ); ?>" class="small-text" />
						<p class="description"><?php esc_html_e( 'Files at or above this size are listed on the export screen so you can choose to exclude them.', 'wp-cloner' ); ?></p>
					</td>
				</tr>
				<tr>
					<th scope="row"><?php esc_html_e( 'Import token', 'wp-cloner' ); ?></th>
					<td>
						<code class="wpcl-token"><?php echo esc_html( get_option( WPCL_OPT_TOKEN ) ); ?></code>
						<p class="description"><?php esc_html_e( 'Required by this site\'s import page to authorise an import. Treat it like a password.', 'wp-cloner' ); ?></p>
					</td>
				</tr>
			</table>
			<?php submit_button(); ?>
		</form>
		<?php
	}

	/**
	 * Validate the request and continue to the exporter
	 */
	public function handle_export() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You do not have permission to export.', 'wp-cloner' ) );
		}
		check_admin_referer( 'wpcl_export' );

		$included_files  = isset( $_POST['included_files'] ) ? array_map( 'wp_unslash', (array) $_POST['included_files'] ) : array();
		$included_tables = isset( $_POST['included_tables'] ) ? array_map( 'wp_unslash', (array) $_POST['included_tables'] ) : array();

		$included_files  = array_map( 'sanitize_text_field', $included_files );
		$included_tables = array_map( 'sanitize_text_field', $included_tables );

		require_once WPCL_DIR . 'includes/class-exporter.php';
		$exporter = new WPCL_Exporter();
		$exporter->export( $included_files, $included_tables );
	}
}
