<?php
/**
 * Admin UI: WP Cloner top-level screen, export modal, and export handler.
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
		add_action( 'wp_ajax_wpcl_refresh_files', array( $this, 'ajax_refresh_files' ) );
		add_action( 'wp_ajax_wpcl_export_start', array( $this, 'ajax_export_start' ) );
		add_action( 'wp_ajax_wpcl_export_run', array( $this, 'ajax_export_run' ) );
		add_action( 'wp_ajax_nopriv_wpcl_export_run', array( $this, 'ajax_export_run' ) );
		add_action( 'wp_ajax_wpcl_export_status', array( $this, 'ajax_export_status' ) );
		add_action( 'wp_ajax_wpcl_ping', array( $this, 'ajax_ping' ) );
		add_action( 'wp_ajax_nopriv_wpcl_ping', array( $this, 'ajax_ping' ) );
		add_action( 'wp_ajax_wpcl_delete_export', array( $this, 'ajax_delete_export' ) );
		add_action( 'wp_ajax_wpcl_cancel_export', array( $this, 'ajax_cancel_export' ) );
		add_action( 'wp_ajax_wpcl_list_exports', array( $this, 'ajax_list_exports' ) );
		add_action( 'admin_post_wpcl_export_download', array( $this, 'handle_download' ) );
		add_action( 'admin_post_wpcl_download_file', array( $this, 'handle_download_file' ) );
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue' ) );
	}

	public function register_menu() {
		// FontAwesome "clone" (regular) — two overlapping outlined squares. CC BY 4.0.
		$icon = 'data:image/svg+xml;base64,' . base64_encode(
			'<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 512 512" fill="#a7aaad"><path d="M64 464H288c8.8 0 16-7.2 16-16V384h48v64c0 35.3-28.7 64-64 64H64c-35.3 0-64-28.7-64-64V224c0-35.3 28.7-64 64-64h64v48H64c-8.8 0-16 7.2-16 16V448c0 8.8 7.2 16 16 16zM224 304H448c8.8 0 16-7.2 16-16V64c0-8.8-7.2-16-16-16H224c-8.8 0-16 7.2-16 16V288c0 8.8 7.2 16 16 16zm-64-16V64c0-35.3 28.7-64 64-64H448c35.3 0 64 28.7 64 64V288c0 35.3-28.7 64-64 64H224c-35.3 0-64-28.7-64-64z"/></svg>'
		);
		add_menu_page(
			__( 'WP Cloner', 'wp-cloner' ),
			__( 'WP Cloner', 'wp-cloner' ),
			'manage_options',
			self::PAGE_SLUG,
			array( $this, 'render_page' ),
			$icon,
			3
		);
	}

	public function enqueue( $hook ) {
		if ( 'toplevel_page_' . self::PAGE_SLUG !== $hook ) {
			return;
		}
		wp_enqueue_style( 'wpcl-admin', WPCL_URL . 'assets/css/admin.css', array( 'dashicons' ), WPCL_VERSION );
		wp_enqueue_script( 'wpcl-admin', WPCL_URL . 'assets/js/admin.js', array(), WPCL_VERSION, true );
		require_once WPCL_DIR . 'includes/class-exporter.php';
		$exporter = new WPCL_Exporter();
		wp_localize_script(
			'wpcl-admin',
			'wpclData',
			array(
				'ajaxurl'      => admin_url( 'admin-ajax.php' ),
				'nonce'        => wp_create_nonce( 'wpcl_ajax' ),
				'activeExport' => $exporter->find_job(),
			)
		);
	}

	public function render_page() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You do not have permission to access this page.', 'wp-cloner' ) );
		}

		require_once WPCL_DIR . 'includes/class-exporter.php';
		require_once WPCL_DIR . 'includes/class-inventory.php';
		WPCL_Plugin::ensure_exports_dir();
		$exporter     = new WPCL_Exporter();
		$inventory    = new WPCL_Inventory();
		$plugins      = $inventory->plugins();
		$themes       = $inventory->themes();
		$groups       = $inventory->grouped_tables( $exporter->list_tables() );
		$threshold_mb = (int) get_option( WPCL_OPT_THRESHOLD, WPCL_DEFAULT_THRESHOLD_MB );
		$token        = (string) get_option( WPCL_OPT_TOKEN );
		$import_url   = plugins_url( 'import.php', WPCL_FILE );
		$bg_capable   = $this->background_capable();
		$note         = __( 'This is this site’s Access Key. It unlocks THIS site’s import page. Clicking Import below passes it automatically; keep a copy so you can return to an in-progress import from any browser.', 'wp-cloner' );
		?>
		<div class="wrap wpcl-wrap">
			<h1><?php esc_html_e( 'WP Cloner', 'wp-cloner' ); ?></h1>
			<p class="wpcl-tagline"><?php esc_html_e( 'Clone this WordPress site — files and database — to another domain, or keep a portable backup.', 'wp-cloner' ); ?></p>

			<?php echo $this->token_bar_html( $token, $note, 'wpcl-token-bar' ); ?>

			<div class="wpcl-actions">
				<button type="button" class="wpcl-action wpcl-action-export" id="wpcl-open-export">
					<span class="dashicons dashicons-download"></span>
					<span class="wpcl-action-title"><?php esc_html_e( 'Export', 'wp-cloner' ); ?></span>
					<span class="wpcl-action-sub"><?php esc_html_e( 'Package this site into a .wpcl file', 'wp-cloner' ); ?></span>
				</button>
				<form class="wpcl-action-import-form" method="post" action="<?php echo esc_url( $import_url ); ?>" target="_blank" rel="noopener">
					<input type="hidden" name="wpcl_action" value="login" />
					<input type="hidden" name="wpcl_token" value="<?php echo esc_attr( $token ); ?>" />
					<button type="submit" class="wpcl-action wpcl-action-import">
						<span class="dashicons dashicons-upload"></span>
						<span class="wpcl-action-title"><?php esc_html_e( 'Import', 'wp-cloner' ); ?></span>
						<span class="wpcl-action-sub"><?php esc_html_e( 'Restore a .wpcl file onto this site', 'wp-cloner' ); ?></span>
					</button>
				</form>
			</div>

			<?php echo $this->exports_section_html( $exporter->list_exports() ); ?>
		</div>

		<div class="wpcl-modal" id="wpcl-modal" hidden>
			<div class="wpcl-modal-overlay" data-close="1"></div>
			<div class="wpcl-modal-box" role="dialog" aria-modal="true" aria-label="<?php esc_attr_e( 'Export site', 'wp-cloner' ); ?>">
				<div class="wpcl-modal-head">
					<h2><?php esc_html_e( 'Export site', 'wp-cloner' ); ?></h2>
					<button type="button" class="wpcl-modal-close" id="wpcl-close" aria-label="<?php esc_attr_e( 'Close', 'wp-cloner' ); ?>">
						<span class="dashicons dashicons-no-alt"></span>
					</button>
				</div>

				<form class="wpcl-modal-body" id="wpcl-export-form">
					<div class="wpcl-accordion" id="wpcl-accordion">
						<section class="wpcl-acc is-open" data-acc="files">
							<button type="button" class="wpcl-acc-head" aria-expanded="true"><span class="wpcl-acc-title"><?php esc_html_e( 'Large files', 'wp-cloner' ); ?></span><span class="dashicons dashicons-arrow-right-alt2 wpcl-acc-chevron"></span></button>
							<div class="wpcl-acc-body">
								<div class="wpcl-threshold">
									<label for="wpcl-threshold"><?php esc_html_e( 'List files at or above', 'wp-cloner' ); ?></label>
									<input type="number" id="wpcl-threshold" min="1" step="1" value="<?php echo esc_attr( $threshold_mb ); ?>" />
									<span class="wpcl-threshold-unit"><?php esc_html_e( 'MB', 'wp-cloner' ); ?></span>
									<span class="wpcl-threshold-status" id="wpcl-threshold-status" aria-live="polite"></span>
									<span class="wpcl-threshold-note"><?php esc_html_e( 'Smaller files are always included.', 'wp-cloner' ); ?></span>
								</div>
								<div class="wpcl-scroll" id="wpcl-files-list"><p class="wpcl-empty" id="wpcl-files-loading"><?php esc_html_e( 'Scanning files…', 'wp-cloner' ); ?></p></div>
							</div>
						</section>
						<section class="wpcl-acc" data-acc="db">
							<button type="button" class="wpcl-acc-head" aria-expanded="false"><span class="wpcl-acc-title"><?php esc_html_e( 'Database tables', 'wp-cloner' ); ?></span><span class="dashicons dashicons-arrow-right-alt2 wpcl-acc-chevron"></span></button>
							<div class="wpcl-acc-body">
								<div class="wpcl-db-tools">
									<span class="wpcl-sort"><label for="wpcl-sort"><?php esc_html_e( 'Sort:', 'wp-cloner' ); ?></label> <select id="wpcl-sort"><option value="entries"><?php esc_html_e( 'Entries', 'wp-cloner' ); ?></option><option value="name"><?php esc_html_e( 'Name', 'wp-cloner' ); ?></option></select></span>
									<span class="wpcl-legend"><?php esc_html_e( 'Uncheck “Data” to keep a table’s structure but skip its rows — handy for large log or cache tables.', 'wp-cloner' ); ?></span>
								</div>
								<div class="wpcl-scroll" id="wpcl-tables-list">
									<?php echo $this->grouped_tables_html( $groups ); ?>
								</div>
							</div>
						</section>
						<section class="wpcl-acc" data-acc="plugins">
							<button type="button" class="wpcl-acc-head" aria-expanded="false"><span class="wpcl-acc-title"><?php esc_html_e( 'Plugins', 'wp-cloner' ); ?></span><span class="dashicons dashicons-arrow-right-alt2 wpcl-acc-chevron"></span></button>
							<div class="wpcl-acc-body">
								<p class="wpcl-hint"><?php esc_html_e( 'Unchecking a plugin also deselects its database tables.', 'wp-cloner' ); ?></p>
								<div class="wpcl-scroll">
									<?php echo $this->plugins_list_html( $plugins ); ?>
								</div>
							</div>
						</section>
						<section class="wpcl-acc" data-acc="themes">
							<button type="button" class="wpcl-acc-head" aria-expanded="false"><span class="wpcl-acc-title"><?php esc_html_e( 'Themes', 'wp-cloner' ); ?></span><span class="dashicons dashicons-arrow-right-alt2 wpcl-acc-chevron"></span></button>
							<div class="wpcl-acc-body">
								<div class="wpcl-scroll">
									<?php echo $this->themes_list_html( $themes ); ?>
								</div>
							</div>
						</section>
					</div>

					<div class="wpcl-core-opt">
						<label><input type="checkbox" id="wpcl-include-core" /> <?php esc_html_e( 'Include WordPress core files', 'wp-cloner' ); ?> <span class="dashicons dashicons-info-outline wpcl-tip" tabindex="0" title="<?php esc_attr_e( 'Core is excluded by default, since the destination keeps its own. Tick this to include WordPress core so the destination is restored to this site’s exact version — useful when the two sites are on different versions. Matching WordPress versions on both sites is recommended.', 'wp-cloner' ); ?>"></span></label>
					</div>
					<div class="wpcl-modal-foot">
						<button type="submit" class="button button-primary button-hero"><?php esc_html_e( 'Export site to .wpcl', 'wp-cloner' ); ?></button>
						<span class="wpcl-foot-note"><?php esc_html_e( 'Large sites can take a while.', 'wp-cloner' ); ?></span>
					</div>
				</form>

				<div class="wpcl-progress" id="wpcl-progress" hidden>
					<div class="wpcl-ring">
						<svg viewBox="0 0 120 120" aria-hidden="true">
							<circle class="wpcl-ring-bg" cx="60" cy="60" r="54" />
							<circle class="wpcl-ring-fg" id="wpcl-ring-fg" cx="60" cy="60" r="54" />
						</svg>
						<div class="wpcl-ring-pct">
							<span class="wpcl-ring-num" id="wpcl-ring-num">0%</span>
							<span class="wpcl-ring-eta" id="wpcl-ring-eta"></span>
						</div>
					</div>
					<div class="wpcl-progress-title" id="wpcl-progress-title"><?php esc_html_e( 'Exporting', 'wp-cloner' ); ?><span class="wpcl-dots" aria-hidden="true"><span>.</span><span>.</span><span>.</span></span></div>
					<div class="wpcl-progress-current" id="wpcl-progress-current"></div>
					<div class="wpcl-progress-sub" id="wpcl-progress-sub"><?php esc_html_e( 'Keep this tab open until the export completes.', 'wp-cloner' ); ?></div>
					<div class="wpcl-progress-error" id="wpcl-progress-error" hidden></div>
				</div>
				
				<div class="wpcl-done" id="wpcl-done" hidden>
					<div class="wpcl-done-icon"><span class="dashicons dashicons-yes-alt"></span></div>
					<h2 class="wpcl-done-title"><?php esc_html_e( 'Export complete', 'wp-cloner' ); ?></h2>
					<p class="wpcl-done-sub"><?php esc_html_e( 'Your .wpcl archive has been created on the server.', 'wp-cloner' ); ?></p>

					<div class="wpcl-path-wrap">
						<label class="wpcl-path-label"><?php esc_html_e( 'File location on this server', 'wp-cloner' ); ?></label>
						<div class="wpcl-path-field">
							<code id="wpcl-done-path"></code>
							<button type="button" class="wpcl-copy" id="wpcl-done-copy" data-copy="" aria-label="<?php esc_attr_e( 'Copy server path', 'wp-cloner' ); ?>"><span class="dashicons dashicons-admin-page"></span></button>
							<span class="wpcl-copied" aria-live="polite"></span>
						</div>
						<p class="wpcl-path-hint"><?php esc_html_e( 'Advanced: copy this file to another server’s wp-content/uploads/wp-cloner/ folder to import it there without downloading.', 'wp-cloner' ); ?></p>
					</div>

					<label class="wpcl-remove-opt"><input type="checkbox" id="wpcl-remove-after" checked /> <?php esc_html_e( 'Delete this file from the server after downloading', 'wp-cloner' ); ?></label>

					<div class="wpcl-done-actions">
						<a class="button button-primary button-hero" id="wpcl-download-btn" href="#"><span class="dashicons dashicons-download"></span> <?php esc_html_e( 'Download .wpcl', 'wp-cloner' ); ?></a>
						<button type="button" class="button" id="wpcl-done-close"><?php esc_html_e( 'Close', 'wp-cloner' ); ?></button>
					</div>
				</div>

				<div class="wpcl-sub" id="wpcl-table-warn" hidden>
					<div class="wpcl-sub-box">
						<h3><?php esc_html_e( 'This table belongs to a plugin', 'wp-cloner' ); ?></h3>
						<p id="wpcl-table-warn-text"></p>
						<div class="wpcl-sub-actions">
							<button type="button" class="button" data-choice="keep-table"><?php esc_html_e( 'No, I know what I’m doing', 'wp-cloner' ); ?></button>
							<button type="button" class="button" data-choice="drop-keep-data"><?php esc_html_e( 'Exclude the plugin, keep its data', 'wp-cloner' ); ?></button>
							<button type="button" class="button" data-choice="drop-all"><?php esc_html_e( 'Exclude the plugin &amp; all its data', 'wp-cloner' ); ?></button>
						</div>
					</div>
				</div>
				
				<div class="wpcl-sub" id="wpcl-confirm" hidden>
					<div class="wpcl-sub-box">
						<h3><?php esc_html_e( 'Confirm what will be cloned', 'wp-cloner' ); ?></h3>
						<div class="wpcl-counts" id="wpcl-counts"></div>
						<p class="wpcl-confirm-hint"><?php esc_html_e( 'All files below the size threshold are included automatically.', 'wp-cloner' ); ?></p>
						<div class="wpcl-confirm-note" id="wpcl-confirm-note" hidden></div>
						<div class="wpcl-sub-actions">
							<button type="button" class="button" data-nav="confirm-back"><?php esc_html_e( 'Go back', 'wp-cloner' ); ?></button>
							<button type="button" class="button button-primary" data-nav="confirm-next"><?php esc_html_e( 'Continue', 'wp-cloner' ); ?></button>
						</div>
					</div>
				</div>

				<div class="wpcl-sub" id="wpcl-freeze-choice" hidden>
					<div class="wpcl-sub-box">
						<h3><?php esc_html_e( 'How should the site behave during the clone?', 'wp-cloner' ); ?></h3>
						<div class="wpcl-choices">
							<button type="button" class="wpcl-choice wpcl-choice-orange" data-val="1">
								<span class="wpcl-choice-title"><?php esc_html_e( 'Pause Site &amp; Clone', 'wp-cloner' ); ?></span>
								<span class="wpcl-choice-note"><?php esc_html_e( 'Put the site into maintenance mode while the database is cloned.', 'wp-cloner' ); ?></span>
							</button>
							<button type="button" class="wpcl-choice wpcl-choice-green" data-val="0">
								<span class="wpcl-choice-title"><?php esc_html_e( 'Clone Live', 'wp-cloner' ); ?></span>
								<span class="wpcl-choice-note"><?php esc_html_e( 'Clone without ever putting the site into maintenance mode.', 'wp-cloner' ); ?></span>
							</button>
						</div>
						<div class="wpcl-sub-actions">
							<button type="button" class="button" data-nav="freeze-back"><?php esc_html_e( 'Go Back', 'wp-cloner' ); ?></button>
							<button type="button" class="button button-primary" data-nav="freeze-next" disabled><?php esc_html_e( 'Continue', 'wp-cloner' ); ?></button>
						</div>
					</div>
				</div>

				<div class="wpcl-sub" id="wpcl-mode-choice" hidden>
					<div class="wpcl-sub-box">
						<h3><?php esc_html_e( 'Run the export in the foreground or background?', 'wp-cloner' ); ?></h3>
						<div class="wpcl-choices">
							<button type="button" class="wpcl-choice wpcl-choice-orange<?php echo $bg_capable ? '' : ' wpcl-choice-disabled'; ?>" data-val="1" <?php disabled( ! $bg_capable ); ?>>
								<span class="wpcl-choice-title"><?php esc_html_e( 'Clone in Background', 'wp-cloner' ); ?></span>
								<span class="wpcl-choice-note"><?php esc_html_e( 'Unattended — this browser can be closed while the process completes.', 'wp-cloner' ); ?></span>
								<?php if ( ! $bg_capable ) : ?>
									<span class="wpcl-choice-warn"><?php esc_html_e( 'Unavailable: this server blocks the internal (loopback) requests that background mode needs.', 'wp-cloner' ); ?></span>
								<?php endif; ?>
							</button>
							<button type="button" class="wpcl-choice wpcl-choice-green" data-val="0">
								<span class="wpcl-choice-title"><?php esc_html_e( 'Clone in Foreground', 'wp-cloner' ); ?></span>
								<span class="wpcl-choice-note"><?php esc_html_e( 'Keep this browser page open and online until the process completes.', 'wp-cloner' ); ?></span>
							</button>
						</div>
						<div class="wpcl-sub-actions">
							<button type="button" class="button" data-nav="mode-back"><?php esc_html_e( 'Go Back', 'wp-cloner' ); ?></button>
							<button type="button" class="button button-primary" data-nav="mode-start" disabled><?php esc_html_e( 'Start Clone', 'wp-cloner' ); ?></button>
						</div>
					</div>
				</div>
			</div>
		</div>
		<?php
	}

	public function ajax_refresh_files() {
		check_ajax_referer( 'wpcl_ajax', 'nonce' );
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error();
		}
		$mb = isset( $_POST['threshold'] ) ? absint( $_POST['threshold'] ) : WPCL_DEFAULT_THRESHOLD_MB;
		if ( $mb < 1 ) {
			$mb = WPCL_DEFAULT_THRESHOLD_MB;
		}
		update_option( WPCL_OPT_THRESHOLD, $mb );

		require_once WPCL_DIR . 'includes/class-exporter.php';
		$exporter = new WPCL_Exporter();
		$total = 0;
		$large = $exporter->scan_large_files( $total );
		wp_send_json_success(
			array(
				'html'        => $this->files_list_html( $large ),
				'total_files' => $total,
			)
		);
	}

	private function token_bar_html( $token, $note, $class ) {
		$out  = '<div class="' . esc_attr( $class ) . '">';
		$out .= '<span class="wpcl-token-label">' . esc_html__( 'Access Key', 'wp-cloner' );
		$out .= ' <span class="dashicons dashicons-info-outline wpcl-tip" tabindex="0" title="' . esc_attr( $note ) . '"></span></span>';
		$out .= '<code>' . esc_html( $token ) . '</code>';
		$out .= '<button type="button" class="wpcl-copy" data-copy="' . esc_attr( $token ) . '" aria-label="' . esc_attr__( 'Copy Access Key', 'wp-cloner' ) . '"><span class="dashicons dashicons-admin-page"></span></button>';
		$out .= '<span class="wpcl-copied" aria-live="polite"></span>';
		$out .= '</div>';
		return $out;
	}

	private function files_list_html( array $files ) {
		ob_start();
		if ( empty( $files ) ) {
			echo '<p class="wpcl-empty">' . esc_html__( 'No files reach this size.', 'wp-cloner' ) . '</p>';
			return ob_get_clean();
		}
		?>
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
					<tr data-bytes="<?php echo esc_attr( $file['size'] ); ?>" data-label="<?php echo esc_attr( $file['relative'] ); ?>" data-size="<?php echo esc_attr( size_format( $file['size'], 1 ) ); ?>">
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
		<?php
		return ob_get_clean();
	}

	private function plugins_list_html( array $plugins ) {
		if ( empty( $plugins ) ) {
			return '<p class="wpcl-empty">' . esc_html__( 'No plugins found.', 'wp-cloner' ) . '</p>';
		}
		$out  = '<table class="widefat striped wpcl-table"><thead><tr>';
		$out .= '<td class="check-column"><input type="checkbox" class="wpcl-check-all" data-target="plugins" checked /></td>';
		$out .= '<th>' . esc_html__( 'Plugin', 'wp-cloner' ) . '</th></tr></thead><tbody>';
		foreach ( $plugins as $plugin ) {
			$out .= '<tr><th scope="row" class="check-column"><input type="checkbox" name="included_plugins[]" class="wpcl-plugin-check" data-slug="' . esc_attr( $plugin['slug'] ) . '" value="' . esc_attr( $plugin['slug'] ) . '" checked /></th>';
			$out .= '<td>' . esc_html( $plugin['name'] ) . '</td></tr>';
		}
		$out .= '</tbody></table>';
		return $out;
	}

	private function themes_list_html( array $themes ) {
		if ( empty( $themes ) ) {
			return '<p class="wpcl-empty">' . esc_html__( 'No themes found.', 'wp-cloner' ) . '</p>';
		}
		$out  = '<table class="widefat striped wpcl-table"><thead><tr>';
		$out .= '<td class="check-column"><input type="checkbox" class="wpcl-check-all" data-target="themes" checked /></td>';
		$out .= '<th>' . esc_html__( 'Theme', 'wp-cloner' ) . '</th></tr></thead><tbody>';
		foreach ( $themes as $theme ) {
			$out .= '<tr><th scope="row" class="check-column"><input type="checkbox" name="included_themes[]" class="wpcl-theme-check" data-slug="' . esc_attr( $theme['slug'] ) . '" value="' . esc_attr( $theme['slug'] ) . '" checked /></th>';
			$out .= '<td>' . esc_html( $theme['name'] ) . '</td></tr>';
		}
		$out .= '</tbody></table>';
		return $out;
	}

	private function grouped_tables_html( array $groups ) {
		if ( empty( $groups ) ) {
			return '<p class="wpcl-empty">' . esc_html__( 'No tables found.', 'wp-cloner' ) . '</p>';
		}
		$out = '';
		foreach ( $groups as $group ) {
			$gid  = $group['type'] . ':' . $group['slug'];
			$meta = sprintf(
				/* translators: 1: table count, 2: row count */
				esc_html__( '%1$s tables · %2$s rows', 'wp-cloner' ),
				number_format_i18n( count( $group['tables'] ) ),
				number_format_i18n( $group['rows'] )
			);
			$out .= '<div class="wpcl-group" data-group="' . esc_attr( $gid ) . '" data-rows="' . esc_attr( (int) $group['rows'] ) . '" data-name="' . esc_attr( $group['name'] ) . '">';
			$out .= '<div class="wpcl-group-head">';
			$out .= '<input type="checkbox" class="wpcl-group-check" data-group="' . esc_attr( $gid ) . '" aria-label="' . esc_attr( sprintf( __( 'Select all tables in %s', 'wp-cloner' ), $group['name'] ) ) . '" checked />';
			$out .= '<button type="button" class="wpcl-group-toggle" aria-expanded="false"><span class="dashicons dashicons-arrow-right-alt2 wpcl-group-chevron"></span><span class="wpcl-group-title">' . esc_html( $group['name'] ) . '</span></button>';
			$out .= '<span class="wpcl-group-meta">' . $meta . '</span></div>';
			$out .= '<div class="wpcl-group-body" hidden><table class="widefat striped wpcl-table"><tbody>';
			foreach ( $group['tables'] as $table ) {
				$out .= '<tr data-rows="' . esc_attr( (int) $table['rows'] ) . '">';
				$out .= '<th scope="row" class="check-column"><input type="checkbox" name="included_tables[]" class="wpcl-table-check"';
				$out .= ' data-group="' . esc_attr( $gid ) . '" data-owner-type="' . esc_attr( $group['type'] ) . '"';
				$out .= ' data-owner-slug="' . esc_attr( $group['slug'] ) . '" data-owner-name="' . esc_attr( $group['name'] ) . '"';
				$out .= ' value="' . esc_attr( $table['name'] ) . '" checked /></th>';
				$out .= '<td class="wpcl-tname">' . esc_html( $table['name'] ) . '</td>';
				$out .= '<td class="wpcl-data-cell"><label><input type="checkbox" name="data_tables[]" class="wpcl-data-check" value="' . esc_attr( $table['name'] ) . '" checked /> ' . esc_html__( 'Data', 'wp-cloner' ) . '</label><span class="wpcl-structonly" hidden>' . esc_html__( 'structure only', 'wp-cloner' ) . '</span></td>';
				$out .= '<td class="wpcl-size">' . esc_html( number_format_i18n( $table['rows'] ) ) . '</td></tr>';
			}
			$out .= '</tbody></table></div></div>';
		}
		return $out;
	}

	public function ajax_export_start() {
		check_ajax_referer( 'wpcl_ajax', 'nonce' );
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => __( 'Permission denied.', 'wp-cloner' ) ) );
		}

		$included_files  = isset( $_POST['included_files'] ) ? array_map( 'wp_unslash', (array) $_POST['included_files'] ) : array();
		$included_tables = isset( $_POST['included_tables'] ) ? array_map( 'wp_unslash', (array) $_POST['included_tables'] ) : array();
		$included_files  = array_map( 'sanitize_text_field', $included_files );
		$included_tables = array_map( 'sanitize_text_field', $included_tables );

		$excluded_plugins = isset( $_POST['excluded_plugins'] ) ? array_map( 'sanitize_text_field', array_map( 'wp_unslash', (array) $_POST['excluded_plugins'] ) ) : array();
		$excluded_themes  = isset( $_POST['excluded_themes'] ) ? array_map( 'sanitize_text_field', array_map( 'wp_unslash', (array) $_POST['excluded_themes'] ) ) : array();
		$data_tables      = isset( $_POST['data_tables'] ) ? array_map( 'sanitize_text_field', array_map( 'wp_unslash', (array) $_POST['data_tables'] ) ) : array();
		$structure_only   = array_values( array_diff( $included_tables, $data_tables ) );

		$freeze     = ! empty( $_POST['freeze'] );
		$background = ! empty( $_POST['background'] );
		$include_core = ! empty( $_POST['include_core'] );

		require_once WPCL_DIR . 'includes/class-exporter.php';
		$exporter = new WPCL_Exporter();
		try {
			$res = $exporter->start_job( $included_files, $included_tables, $excluded_plugins, $excluded_themes, $structure_only, $freeze, $background, $include_core );
			if ( $background ) {
				$exporter->kick_background( $res['job'], $res['secret'] );
			}
			wp_send_json_success( $res );
		} catch ( Throwable $e ) {
			wp_send_json_error( array( 'message' => $e->getMessage() ) );
		}
	}

	public function ajax_export_run() {
		$job    = isset( $_POST['job'] ) ? sanitize_text_field( wp_unslash( $_POST['job'] ) ) : '';
		$secret = isset( $_POST['secret'] ) ? sanitize_text_field( wp_unslash( $_POST['secret'] ) ) : '';
		if ( ! preg_match( '/^[a-f0-9]{16,}$/', $job ) ) {
			wp_send_json( array( 'ok' => false ) );
		}
		require_once WPCL_DIR . 'includes/class-exporter.php';
		$exporter = new WPCL_Exporter();
		$res      = $exporter->process( $job, $secret );
		$log      = $exporter->drain_log( $job, isset( $_POST['logpos'] ) ? (int) $_POST['logpos'] : 0 );
		$res['items']  = $log['items'];
		$res['logpos'] = $log['logpos'];
		wp_send_json( $res );
	}

	public function ajax_export_status() {
		check_ajax_referer( 'wpcl_ajax', 'nonce' );
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => __( 'Permission denied.', 'wp-cloner' ) ) );
		}
		$job = isset( $_POST['job'] ) ? sanitize_text_field( wp_unslash( $_POST['job'] ) ) : '';
		if ( ! preg_match( '/^[a-f0-9]{16,}$/', $job ) ) {
			wp_send_json_error( array( 'message' => __( 'Invalid export session.', 'wp-cloner' ) ) );
		}
		require_once WPCL_DIR . 'includes/class-exporter.php';
		$exporter = new WPCL_Exporter();
		$status   = $exporter->status( $job );
		$log      = $exporter->drain_log( $job, isset( $_POST['logpos'] ) ? (int) $_POST['logpos'] : 0 );
		$status['items']  = $log['items'];
		$status['logpos'] = $log['logpos'];
		wp_send_json_success( $status );
	}

	public function ajax_ping() {
		die( 'wpcl_ok' );
	}

	private function exports_section_html( $list ) {
		$inc = ! empty( $list['incomplete'] ) ? $list['incomplete'] : array();
		$com = ! empty( $list['complete'] ) ? $list['complete'] : array();
		$token      = (string) get_option( WPCL_OPT_TOKEN );
		$import_url = plugins_url( 'import.php', WPCL_FILE );
		$out  = '<div class="wpcl-exports" id="wpcl-exports">';
		$out .= '<h2>' . esc_html__( 'Exports on this server', 'wp-cloner' ) . '</h2>';
		if ( empty( $inc ) && empty( $com ) ) {
			$out .= '<p class="wpcl-exports-empty">' . esc_html__( 'No exports yet. Create one with Export above — finished archives are also kept on the server (wp-content/uploads/wp-cloner/) for server-to-server transfers.', 'wp-cloner' ) . '</p></div>';
			return $out;
		}
		$out .= '<table class="widefat striped wpcl-exports-table"><thead><tr>';
		$out .= '<th>' . esc_html__( 'File', 'wp-cloner' ) . '</th>';
		$out .= '<th>' . esc_html__( 'Status', 'wp-cloner' ) . '</th>';
		$out .= '<th class="wpcl-size">' . esc_html__( 'Size', 'wp-cloner' ) . '</th>';
		$out .= '<th>' . esc_html__( 'Created', 'wp-cloner' ) . '</th>';
		$out .= '<th class="wpcl-exports-act">' . esc_html__( 'Actions', 'wp-cloner' ) . '</th>';
		$out .= '</tr></thead><tbody>';
		foreach ( $inc as $r ) {
			if ( ! empty( $r['error'] ) ) {
				$status = sprintf( __( 'Stopped — %d%%', 'wp-cloner' ), (int) $r['progress'] );
			} elseif ( ! empty( $r['background'] ) ) {
				$status = sprintf( __( 'In progress, background — %d%%', 'wp-cloner' ), (int) $r['progress'] );
			} else {
				$status = sprintf( __( 'Interrupted / in progress — %d%%', 'wp-cloner' ), (int) $r['progress'] );
			}
			$out .= '<tr data-kind="incomplete">';
			$out .= '<td>' . esc_html( $r['name'] ) . '</td>';
			$out .= '<td><span class="wpcl-badge wpcl-badge-warn">' . esc_html( $status ) . '</span></td>';
			$out .= '<td class="wpcl-size">' . ( $r['size'] > 0 ? esc_html( size_format( $r['size'], 1 ) ) : '&mdash;' ) . '</td>';
			$out .= '<td>' . esc_html( $this->when( $r['created'] ) ) . '</td>';
			$out .= '<td class="wpcl-exports-act">';
			$out .= '<button type="button" class="button button-small wpcl-exp-resume" data-job="' . esc_attr( $r['job'] ) . '" data-secret="' . esc_attr( $r['secret'] ) . '" data-background="' . ( $r['background'] ? '1' : '0' ) . '" data-progress="' . esc_attr( (int) $r['progress'] ) . '">' . esc_html__( 'Resume', 'wp-cloner' ) . '</button> ';
			$out .= '<button type="button" class="button button-small wpcl-exp-cancel" data-job="' . esc_attr( $r['job'] ) . '">' . esc_html__( 'Cancel', 'wp-cloner' ) . '</button>';
			$out .= '</td></tr>';
		}
		foreach ( $com as $r ) {
			$dl = wp_nonce_url( admin_url( 'admin-post.php?action=wpcl_download_file&file=' . rawurlencode( $r['name'] ) ), 'wpcl_download_file' );
			$out .= '<tr data-kind="complete">';
			$out .= '<td>' . esc_html( $r['name'] ) . '</td>';
			$out .= '<td><span class="wpcl-badge wpcl-badge-ok">' . esc_html__( 'Ready', 'wp-cloner' ) . '</span></td>';
			$out .= '<td class="wpcl-size">' . esc_html( size_format( $r['size'], 1 ) ) . '</td>';
			$out .= '<td>' . esc_html( $this->when( $r['created'] ) ) . '</td>';
			$out .= '<td class="wpcl-exports-act">';
			$out .= '<form method="post" action="' . esc_url( $import_url ) . '" target="_blank" rel="noopener" class="wpcl-exp-import-form">';
			$out .= '<input type="hidden" name="wpcl_action" value="login" />';
			$out .= '<input type="hidden" name="wpcl_token" value="' . esc_attr( $token ) . '" />';
			$out .= '<input type="hidden" name="wpcl_preselect" value="' . esc_attr( $r['name'] ) . '" />';
			$out .= '<button type="submit" class="button button-small button-primary">' . esc_html__( 'Import', 'wp-cloner' ) . '</button>';
			$out .= '</form> ';
			$out .= '<a class="button button-small" href="' . esc_url( $dl ) . '">' . esc_html__( 'Download', 'wp-cloner' ) . '</a> ';
			$out .= '<button type="button" class="button button-small wpcl-exp-delete" data-name="' . esc_attr( $r['name'] ) . '">' . esc_html__( 'Delete', 'wp-cloner' ) . '</button>';
			$out .= '</td></tr>';
		}
		$out .= '</tbody></table></div>';
		return $out;
	}

	private function when( $ts ) {
		$ts = (int) $ts;
		if ( ! $ts ) {
			return '—';
		}
		/* translators: %s: human-readable time difference, e.g. "3 hours" */
		return sprintf( __( '%s ago', 'wp-cloner' ), human_time_diff( $ts, time() ) );
	}

	public function ajax_delete_export() {
		check_ajax_referer( 'wpcl_ajax', 'nonce' );
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error();
		}
		$name = isset( $_POST['name'] ) ? sanitize_file_name( wp_unslash( $_POST['name'] ) ) : '';
		require_once WPCL_DIR . 'includes/class-exporter.php';
		$exporter = new WPCL_Exporter();
		$exporter->delete_export( $name );
		wp_send_json_success();
	}

	public function ajax_cancel_export() {
		check_ajax_referer( 'wpcl_ajax', 'nonce' );
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error();
		}
		$job = isset( $_POST['job'] ) ? sanitize_text_field( wp_unslash( $_POST['job'] ) ) : '';
		if ( ! preg_match( '/^[a-f0-9]{16,}$/', $job ) ) {
			wp_send_json_error();
		}
		require_once WPCL_DIR . 'includes/class-exporter.php';
		$exporter = new WPCL_Exporter();
		$exporter->discard_job( $job );
		wp_send_json_success();
	}

	public function ajax_list_exports() {
		check_ajax_referer( 'wpcl_ajax', 'nonce' );
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error();
		}
		require_once WPCL_DIR . 'includes/class-exporter.php';
		$exporter = new WPCL_Exporter();
		wp_send_json_success( array( 'html' => $this->exports_section_html( $exporter->list_exports() ) ) );
	}

	public function handle_download_file() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You do not have permission to download this export.', 'wp-cloner' ) );
		}
		check_admin_referer( 'wpcl_download_file' );
		$name = isset( $_GET['file'] ) ? sanitize_file_name( wp_unslash( $_GET['file'] ) ) : '';
		require_once WPCL_DIR . 'includes/class-exporter.php';
		$exporter = new WPCL_Exporter();
		$exporter->stream_file( $name, false );
	}

	private function background_capable() {
		$cached = get_transient( 'wpcl_loopback' );
		if ( 'yes' === $cached ) {
			return true;
		}
		if ( 'no' === $cached ) {
			return false;
		}
		$resp = wp_remote_post(
			admin_url( 'admin-ajax.php' ),
			array(
				'timeout'   => 5,
				'blocking'  => true,
				'sslverify' => false,
				'cookies'   => array(),
				'body'      => array( 'action' => 'wpcl_ping' ),
			)
		);
		$ok = ( ! is_wp_error( $resp ) && false !== strpos( (string) wp_remote_retrieve_body( $resp ), 'wpcl_ok' ) );
		set_transient( 'wpcl_loopback', $ok ? 'yes' : 'no', $ok ? DAY_IN_SECONDS : HOUR_IN_SECONDS );
		return $ok;
	}

	public function handle_download() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You do not have permission to download this export.', 'wp-cloner' ) );
		}
		$job    = isset( $_GET['job'] ) ? sanitize_text_field( wp_unslash( $_GET['job'] ) ) : '';
		$secret = isset( $_GET['secret'] ) ? sanitize_text_field( wp_unslash( $_GET['secret'] ) ) : '';
		if ( ! preg_match( '/^[a-f0-9]{16,}$/', $job ) ) {
			wp_die( esc_html__( 'Invalid export session.', 'wp-cloner' ) );
		}

		require_once WPCL_DIR . 'includes/class-exporter.php';
		$exporter = new WPCL_Exporter();
		if ( ! $exporter->verify( $job, $secret ) ) {
			wp_die( esc_html__( 'Invalid or expired download link.', 'wp-cloner' ) );
		}
		$remove = ! isset( $_GET['remove'] ) || '0' !== $_GET['remove'];
		$exporter->stream_download( $job, $remove );
	}
}
