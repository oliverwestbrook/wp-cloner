<?php
/**
 * Scan the site and build .wpcl export archives in resumable batches.
 *
 * @package WP_Cloner
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class WPCL_Exporter {

	const ROW_BATCH      = 200;
	const STEP_SECONDS   = 12;
	const FILE_BYTE_CAP  = 67108864;
	const FILE_COUNT_CAP = 2000;

	public function scan_large_files( &$total = null ) {
		$threshold = WPCL_Plugin::threshold_bytes();
		$abspath   = wp_normalize_path( ABSPATH );
		$results   = array();
		$total     = 0;

		$iterator = $this->tree();
		if ( ! $iterator ) {
			return $results;
		}

		foreach ( $iterator as $file ) {
			if ( ! $file->isFile() ) {
				continue;
			}
			$rel = ltrim( substr( wp_normalize_path( $file->getPathname() ), strlen( $abspath ) ), '/' );
			if ( '' === $rel || $this->is_system_excluded( $rel ) || $this->is_core_path( $rel ) ) {
				continue;
			}
			$total++;
			$size = $file->getSize();
			if ( false === $size || $size < $threshold ) {
				continue;
			}
			$results[] = array(
				'relative' => $rel,
				'size'     => $size,
			);
		}

		usort(
			$results,
			static function ( $a, $b ) {
				return $b['size'] <=> $a['size'];
			}
		);

		return $results;
	}

	public function list_tables() {
		global $wpdb;
		$tables = array();
		$rows   = $wpdb->get_results( 'SHOW TABLE STATUS', ARRAY_A );
		if ( ! $rows ) {
			return $tables;
		}
		foreach ( $rows as $row ) {
			$tables[] = array(
				'name' => $row['Name'],
				'rows' => isset( $row['Rows'] ) ? (int) $row['Rows'] : 0,
			);
		}
		return $tables;
	}

	public function start_job( array $included_files, array $included_tables, array $excluded_plugins = array(), array $excluded_themes = array(), array $structure_only = array(), $freeze = false, $background = false, $include_core = false ) {
		@set_time_limit( 0 );
		wp_raise_memory_limit( 'admin' );

		$base = $this->jobs_base();
		wp_mkdir_p( $base );
		@file_put_contents( $base . '/index.html', '' );
		@file_put_contents( $base . '/.htaccess', "Require all denied\n" );
		$this->gc_old_jobs( $base );
		$this->gc_old_exports();

		$job = bin2hex( random_bytes( 12 ) );
		$dir = $this->job_dir( $job );
		if ( ! wp_mkdir_p( $dir ) ) {
			throw new RuntimeException( __( 'Could not create a temporary working directory.', 'wp-cloner' ) );
		}

		$included_map = array_flip( $included_files );
		$threshold    = WPCL_Plugin::threshold_bytes();
		$abspath      = wp_normalize_path( ABSPATH );
		$excluded     = array();
		$total        = 0;

		$plugin_rel = trim( str_replace( $abspath, '', wp_normalize_path( WP_PLUGIN_DIR ) ), '/' );
		$theme_rel  = trim( str_replace( $abspath, '', wp_normalize_path( get_theme_root() ) ), '/' );
		$skip_prefixes = array();
		$skip_exact    = array();
		foreach ( $excluded_plugins as $slug ) {
			$slug = trim( $slug, '/' );
			if ( '' === $slug ) { continue; }
			$skip_prefixes[] = $plugin_rel . '/' . $slug . '/';
			$skip_exact[]    = $plugin_rel . '/' . $slug . '.php';
		}
		foreach ( $excluded_themes as $slug ) {
			$slug = trim( $slug, '/' );
			if ( '' === $slug ) { continue; }
			$skip_prefixes[] = $theme_rel . '/' . $slug . '/';
		}

		$list = fopen( $dir . '/files.list', 'w' );
		if ( ! $list ) {
			$this->cleanup( $dir );
			throw new RuntimeException( __( 'Could not prepare the file list.', 'wp-cloner' ) );
		}

		$iterator = $this->tree();
		if ( $iterator ) {
			foreach ( $iterator as $file ) {
				if ( ! $file->isFile() ) {
					continue;
				}
				$rel = ltrim( substr( wp_normalize_path( $file->getPathname() ), strlen( $abspath ) ), '/' );
				if ( '' === $rel || $this->is_system_excluded( $rel ) ) {
					continue;
				}
				if ( ! $include_core && $this->is_core_path( $rel ) ) {
					continue;
				}
				if ( $this->under_excluded( $rel, $skip_prefixes, $skip_exact ) ) {
					continue;
				}
				$size = $file->getSize();
				if ( false !== $size && $size >= $threshold && ! isset( $included_map[ $rel ] ) ) {
					$excluded[] = $rel;
					continue;
				}
				fwrite( $list, $rel . "\n" );
				$total++;
			}
		}
		fclose( $list );

		$all_tables      = wp_list_pluck( $this->list_tables(), 'name' );
		$tables          = array_values( array_intersect( $all_tables, $included_tables ) );
		$excluded_tables = array_values( array_diff( $all_tables, $tables ) );

		$manifest = wp_json_encode(
			array(
				'format_version'   => WPCL_FORMAT_VERSION,
				'generator'        => 'WP Cloner ' . WPCL_VERSION,
				'source_domain'    => $this->source_host(),
				'wp_version'       => get_bloginfo( 'version' ),
				'export_timestamp' => gmdate( 'c' ),
				'excluded_files'   => $excluded,
				'excluded_tables'  => $excluded_tables,
				'excluded_plugins' => array_values( $excluded_plugins ),
				'excluded_themes'  => array_values( $excluded_themes ),
				'structure_only_tables' => array_values( array_intersect( $structure_only, $tables ) ),
				'includes_core'    => (bool) $include_core,
			),
			JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES
		);
		file_put_contents( $dir . '/' . WPCL_MANIFEST_NAME, $manifest );
		file_put_contents( $dir . '/' . WPCL_SQL_NAME, '' );

		$state = array(
			'phase'            => 'sql',
			'tables'           => $tables,
			'tables_total'     => count( $tables ),
			'structure_only'   => array_values( array_intersect( $structure_only, $tables ) ),
			'table_index'      => 0,
			'offset'           => 0,
			'files_total'      => $total,
			'file_index'       => 0,
			'file_byte_offset' => 0,
			'search'           => $this->source_host(),
			'name'             => 'wp-cloner-' . gmdate( 'Ymd-His' ) . '.wpcl',
			'created'          => time(),
			'secret'           => bin2hex( random_bytes( 16 ) ),
			'background'       => (bool) $background,
			'excluded_plugins' => array_values( $excluded_plugins ),
		);
		$this->save_state( $dir, $state );

		if ( $freeze && ! empty( $tables ) ) {
			$this->engage_freeze();
		}

		return array(
			'job'      => $job,
			'secret'   => $state['secret'],
			'phase'    => 'sql',
			'progress' => 0,
			'done'     => false,
		);
	}

	public function run_step( $job ) {
		@set_time_limit( 0 );
		$dir = $this->job_dir( $job );
		if ( ! is_dir( $dir ) ) {
			throw new RuntimeException( __( 'This export session has expired. Please start again.', 'wp-cloner' ) );
		}
		$state = $this->load_state( $dir );
		if ( ! $state ) {
			throw new RuntimeException( __( 'The export session could not be read. Please start again.', 'wp-cloner' ) );
		}

		// Resuming clears any error from the previous attempt.
		unset( $state['error'] );

		if ( 'sql' === $state['phase'] ) {
			$this->step_sql( $dir, $state );
		} elseif ( 'files' === $state['phase'] ) {
			$this->step_files( $dir, $state );
		}

		$done = ( 'done' === $state['phase'] );
		$res  = array(
			'phase'    => $state['phase'],
			'progress' => $this->progress( $state ),
			'done'     => $done,
			'current'  => isset( $state['current'] ) ? $state['current'] : '',
		);
		if ( $done ) {
			$this->finalize( $dir, $state );
			$res['download_url'] = $this->download_url( $job, $state['secret'] );
			$res['path']         = $this->final_path( $dir, $state );
		}
		return $res;
	}

	public function verify( $job, $secret ) {
		$state = $this->load_state( $this->job_dir( $job ) );
		return $state && ! empty( $state['secret'] ) && hash_equals( $state['secret'], (string) $secret );
	}

	public function process( $job, $secret ) {
		@set_time_limit( 0 );
		if ( function_exists( 'ignore_user_abort' ) ) {
			ignore_user_abort( true );
		}
		$dir = $this->job_dir( $job );
		if ( ! is_dir( $dir ) || ! $this->verify( $job, $secret ) ) {
			return array( 'ok' => false );
		}
		$state = $this->load_state( $dir );
		if ( 'done' === $state['phase'] ) {
			return array( 'ok' => true, 'done' => true );
		}
		if ( ! $this->acquire_lock( $dir ) ) {
			return array( 'ok' => true, 'busy' => true );
		}
		try {
			$res = $this->run_step( $job );
		} catch ( Throwable $e ) {
			$this->release_lock( $dir );
			$this->release_freeze();
			$state = $this->load_state( $dir );
			if ( $state ) {
				$state['error'] = $e->getMessage();
				$this->save_state( $dir, $state );
			}
			return array( 'ok' => false, 'message' => $e->getMessage() );
		}
		$this->release_lock( $dir );
		if ( empty( $res['done'] ) && ! empty( $state['background'] ) ) {
			$this->kick_background( $job, $secret );
		}
		return array_merge( array( 'ok' => true ), $res );
	}

	public function status( $job ) {
		$dir = $this->job_dir( $job );
		$state = is_dir( $dir ) ? $this->load_state( $dir ) : null;
		if ( ! $state ) {
			return array( 'exists' => false );
		}
		$done = ( 'done' === $state['phase'] );
		$res  = array(
			'exists'   => true,
			'phase'    => $state['phase'],
			'progress' => $this->progress( $state ),
			'done'     => $done,
			'current'  => isset( $state['current'] ) ? $state['current'] : '',
		);
		if ( ! empty( $state['error'] ) ) {
			$res['error'] = $state['error'];
		}
		if ( $done ) {
			$this->finalize( $dir, $state );
			$res['download_url'] = $this->download_url( $job, $state['secret'] );
			$res['path']         = $this->final_path( $dir, $state );
		}
		return $res;
	}

	public function find_job() {
		$newest = null;
		$newest_t = -1;
		foreach ( (array) glob( $this->jobs_base() . '/*', GLOB_ONLYDIR ) as $dir ) {
			$state = $this->load_state( $dir );
			if ( ! $state || empty( $state['secret'] ) ) {
				continue;
			}
			$t = isset( $state['created'] ) ? (int) $state['created'] : 0;
			if ( $t >= $newest_t ) {
				$newest_t = $t;
				$newest   = array( 'job' => basename( $dir ), 'state' => $state );
			}
		}
		if ( ! $newest ) {
			return null;
		}
		$state = $newest['state'];
		$job   = $newest['job'];
		$done  = ( 'done' === $state['phase'] );
		if ( $done ) {
			$this->finalize( $this->job_dir( $job ), $state );
		}
		return array(
			'job'          => $job,
			'secret'       => $state['secret'],
			'phase'        => $state['phase'],
			'progress'     => $this->progress( $state ),
			'done'         => $done,
			'background'   => ! empty( $state['background'] ),
			'download_url' => $done ? $this->download_url( $job, $state['secret'] ) : '',
			'path'         => $done ? $this->final_path( $this->job_dir( $job ), $state ) : '',
		);
	}

	public function kick_background( $job, $secret ) {
		wp_remote_post(
			admin_url( 'admin-ajax.php' ),
			array(
				'timeout'   => 1,
				'blocking'  => false,
				'sslverify' => false,
				'cookies'   => array(),
				'body'      => array(
					'action' => 'wpcl_export_run',
					'job'    => $job,
					'secret' => $secret,
				),
			)
		);
	}

	private function download_url( $job, $secret ) {
		return add_query_arg(
			array(
				'action' => 'wpcl_export_download',
				'job'    => $job,
				'secret' => rawurlencode( $secret ),
			),
			admin_url( 'admin-post.php' )
		);
	}

	private function lock_file( $dir ) {
		return $dir . '/run.lock';
	}

	private function acquire_lock( $dir ) {
		$file = $this->lock_file( $dir );
		if ( is_file( $file ) && ( time() - (int) @filemtime( $file ) ) < 45 ) {
			return false;
		}
		return false !== @file_put_contents( $file, (string) time() );
	}

	private function release_lock( $dir ) {
		@unlink( $this->lock_file( $dir ) );
	}

	private function freeze_lock_file() {
		return WP_CONTENT_DIR . '/.wpcl-freeze';
	}

	private function freeze_mu_file() {
		return WP_CONTENT_DIR . '/mu-plugins/wp-cloner-freeze.php';
	}

	private function engage_freeze() {
		@file_put_contents( $this->freeze_lock_file(), (string) time() );
		$mu = WP_CONTENT_DIR . '/mu-plugins';
		if ( ! is_dir( $mu ) && ! @mkdir( $mu, 0755, true ) && ! is_dir( $mu ) ) {
			return;
		}
		@file_put_contents( $this->freeze_mu_file(), $this->freeze_source() );
	}

	private function refresh_freeze() {
		if ( is_file( $this->freeze_lock_file() ) ) {
			@touch( $this->freeze_lock_file() );
		}
	}

	private function release_freeze() {
		@unlink( $this->freeze_lock_file() );
		@unlink( $this->freeze_mu_file() );
	}

	private function freeze_source() {
		return <<<'PHP'
<?php
/* WP Cloner: makes the site read-only for visitors during a database snapshot (admin area and the export itself stay reachable). Auto-removed. */
$wpcl_freeze = WP_CONTENT_DIR . '/.wpcl-freeze';
if ( ! is_readable( $wpcl_freeze ) ) {
	return;
}
if ( ( time() - (int) @filemtime( $wpcl_freeze ) ) > 120 ) {
	return;
}
$wpcl_action = isset( $_REQUEST['action'] ) ? (string) $_REQUEST['action'] : '';
if ( defined( 'DOING_AJAX' ) && DOING_AJAX && 0 === strpos( $wpcl_action, 'wpcl_' ) ) {
	return;
}
$wpcl_method = isset( $_SERVER['REQUEST_METHOD'] ) ? strtoupper( $_SERVER['REQUEST_METHOD'] ) : 'GET';
if ( defined( 'WP_ADMIN' ) && WP_ADMIN && ( 'GET' === $wpcl_method || 'HEAD' === $wpcl_method ) ) {
	return;
}
if ( defined( 'WP_CLI' ) && WP_CLI ) {
	return;
}
if ( ! headers_sent() ) {
	header( 'HTTP/1.1 503 Service Unavailable' );
	header( 'Retry-After: 120' );
	header( 'Content-Type: text/html; charset=utf-8' );
}
echo '<!doctype html><meta charset="utf-8"><title>Please Stand By</title><body style="font-family:-apple-system,BlinkMacSystemFont,Segoe UI,Roboto,sans-serif;text-align:center;padding:14% 20px;color:#1d2327"><h1 style="font-size:22px">Please Stand By</h1><p style="color:#646970">Thank you for your patience while we perform some maintenance, the site will be back online in a few minutes, refresh to try again.</p></body>';
exit;
PHP;
	}

	public function stream_download( $job, $remove = true ) {
		$dir     = $this->job_dir( $job );
		$state   = $this->load_state( $dir );
		$archive = $this->final_path( $dir, $state );
		if ( ! is_file( $archive ) ) {
			wp_die( esc_html__( 'The export file was not found or has already been downloaded.', 'wp-cloner' ) );
		}
		$name = ( $state && ! empty( $state['name'] ) ) ? $state['name'] : 'wp-cloner-export.wpcl';
		$this->send_file( $archive, $name );
		if ( $remove ) {
			@unlink( $archive );
			$this->cleanup( $dir );
		}
		exit;
	}

	public function stream_file( $name, $remove = false ) {
		$name = basename( (string) $name );
		if ( '' === $name || '.wpcl' !== strtolower( substr( $name, -5 ) ) ) {
			wp_die( esc_html__( 'Invalid file.', 'wp-cloner' ) );
		}
		$archive = $this->exports_dir() . '/' . $name;
		if ( ! is_file( $archive ) ) {
			wp_die( esc_html__( 'The export file was not found.', 'wp-cloner' ) );
		}
		$this->send_file( $archive, $name );
		if ( $remove ) {
			@unlink( $archive );
		}
		exit;
	}

	private function send_file( $archive, $name ) {
		@set_time_limit( 0 );
		@ini_set( 'zlib.output_compression', 'Off' );
		if ( function_exists( 'apache_setenv' ) ) {
			@apache_setenv( 'no-gzip', '1' );
		}
		while ( ob_get_level() > 0 ) {
			@ob_end_clean();
		}

		nocache_headers();
		header( 'Content-Description: File Transfer' );
		header( 'Content-Type: application/octet-stream' );
		header( 'Content-Disposition: attachment; filename="' . $name . '"' );
		header( 'Content-Transfer-Encoding: binary' );
		header( 'Content-Encoding: none' );
		header( 'X-Accel-Buffering: no' );
		$size = filesize( $archive );
		if ( $size ) {
			header( 'Content-Length: ' . $size );
		}

		$fh = fopen( $archive, 'rb' );
		if ( $fh ) {
			while ( ! feof( $fh ) ) {
				echo fread( $fh, 262144 ); // phpcs:ignore WordPress.Security.EscapeOutput
				if ( 0 === ob_get_level() ) {
					flush();
				}
			}
			fclose( $fh );
		}
	}

	public function list_exports() {
		$incomplete = array();
		foreach ( (array) glob( $this->jobs_base() . '/*', GLOB_ONLYDIR ) as $dir ) {
			$state = $this->load_state( $dir );
			if ( ! $state || empty( $state['secret'] ) || 'done' === $state['phase'] ) {
				continue;
			}
			$incomplete[] = array(
				'job'        => basename( $dir ),
				'secret'     => $state['secret'],
				'name'       => ! empty( $state['name'] ) ? $state['name'] : basename( $dir ),
				'phase'      => $state['phase'],
				'progress'   => $this->progress( $state ),
				'background' => ! empty( $state['background'] ),
				'created'    => isset( $state['created'] ) ? (int) $state['created'] : (int) @filemtime( $dir ),
				'size'       => (int) @filesize( $dir . '/export.wpcl' ),
				'error'      => ! empty( $state['error'] ) ? $state['error'] : '',
			);
		}
		$complete = array();
		foreach ( (array) glob( $this->exports_dir() . '/*.wpcl' ) as $file ) {
			if ( ! is_file( $file ) ) {
				continue;
			}
			$complete[] = array(
				'name'    => basename( $file ),
				'size'    => (int) @filesize( $file ),
				'created' => (int) @filemtime( $file ),
			);
		}
		usort( $incomplete, function ( $a, $b ) { return $b['created'] <=> $a['created']; } );
		usort( $complete, function ( $a, $b ) { return $b['created'] <=> $a['created']; } );
		return array( 'incomplete' => $incomplete, 'complete' => $complete );
	}

	public function delete_export( $name ) {
		$name = basename( (string) $name );
		if ( '' === $name || '.wpcl' !== strtolower( substr( $name, -5 ) ) ) {
			return false;
		}
		$file = $this->exports_dir() . '/' . $name;
		return is_file( $file ) ? @unlink( $file ) : false;
	}

	public function discard_job( $job ) {
		$dir = $this->job_dir( $job );
		if ( ! is_dir( $dir ) ) {
			return false;
		}
		$this->release_freeze();
		$this->cleanup( $dir );
		return true;
	}

	private function step_sql( $dir, array &$state ) {
		global $wpdb;

		$this->refresh_freeze();

		$deadline = microtime( true ) + self::STEP_SECONDS;
		$sql_path = $dir . '/' . WPCL_SQL_NAME;
		$handle   = fopen( $sql_path, 'a' );
		while ( microtime( true ) < $deadline ) {
			if ( $state['table_index'] >= $state['tables_total'] ) {
				$this->write_statement( $handle, 'SET FOREIGN_KEY_CHECKS=1' );
				fclose( $handle );
				$handle = null;

				$zip = new ZipArchive();
				if ( true === $zip->open( $dir . '/export.wpcl', ZipArchive::CREATE ) ) {
					$zip->addFile( $dir . '/' . WPCL_MANIFEST_NAME, WPCL_MANIFEST_NAME );
					$zip->addFile( $sql_path, WPCL_SQL_NAME );
					$zip->close();
				}
				$state['phase'] = 'files';
				$this->release_freeze();
				break;
			}

			$table = $state['tables'][ $state['table_index'] ];
			$safe  = str_replace( '`', '', $table );
			$state['current'] = 't' . $table;

			if ( 0 === $state['offset'] ) {
				$create = $wpdb->get_row( 'SHOW CREATE TABLE `' . $safe . '`', ARRAY_N );
				$this->write_statement( $handle, 'DROP TABLE IF EXISTS `' . $table . '`' );
				if ( $create && isset( $create[1] ) ) {
					$this->write_statement( $handle, $create[1] );
				}
				if ( in_array( $table, $state['structure_only'], true ) ) {
					$state['table_index']++;
					$state['offset'] = 0;
					$this->save_state( $dir, $state );
					continue;
				}
			}

			$rows = $wpdb->get_results(
				$wpdb->prepare( 'SELECT * FROM `' . $safe . '` LIMIT %d, %d', $state['offset'], self::ROW_BATCH ),
				ARRAY_A
			);
			if ( ! $rows ) {
				$state['table_index']++;
				$state['offset'] = 0;
				continue;
			}
			$is_options = ( $table === $wpdb->options );
			foreach ( $rows as $row ) {
				if ( $is_options && ! empty( $state['excluded_plugins'] ) && isset( $row['option_name'] )
					&& ( 'active_plugins' === $row['option_name'] || 'active_sitewide_plugins' === $row['option_name'] ) ) {
					$row['option_value'] = $this->filter_active_plugins( $row['option_name'], $row['option_value'], $state['excluded_plugins'] );
				}
				$this->write_statement( $handle, $this->build_insert( $table, $row ) );
			}
			$state['offset'] += count( $rows );
			if ( count( $rows ) < self::ROW_BATCH ) {
				$state['table_index']++;
				$state['offset'] = 0;
			}
		}

		if ( $handle ) {
			fclose( $handle );
		}
		$this->save_state( $dir, $state );
	}

	private function step_files( $dir, array &$state ) {
		$deadline = microtime( true ) + self::STEP_SECONDS;
		$abspath  = trailingslashit( wp_normalize_path( ABSPATH ) );

		$list = fopen( $dir . '/files.list', 'r' );
		if ( ! $list ) {
			$state['phase'] = 'done';
			$this->save_state( $dir, $state );
			return;
		}
		fseek( $list, $state['file_byte_offset'] );

		$zip = new ZipArchive();
		if ( true !== $zip->open( $dir . '/export.wpcl', ZipArchive::CREATE ) ) {
			fclose( $list );
			throw new RuntimeException( __( 'Could not open the export archive.', 'wp-cloner' ) );
		}

		$bytes = 0;
		$count = 0;
		while ( microtime( true ) < $deadline && $bytes < self::FILE_BYTE_CAP && $count < self::FILE_COUNT_CAP ) {
			$line = fgets( $list );
			if ( false === $line ) {
				$state['phase'] = 'done';
				break;
			}
			$state['file_byte_offset'] = ftell( $list );
			$rel = trim( $line );
			if ( '' === $rel ) {
				continue;
			}
			$abs = $abspath . $rel;
			if ( is_file( $abs ) ) {
				$state['current'] = 'f' . $rel;
				$local = WPCL_FILES_PREFIX . $rel;
				if ( $zip->addFile( $abs, $local ) ) {
					$zip->setCompressionName( $local, ZipArchive::CM_STORE );
					$size = filesize( $abs );
					if ( false !== $size ) {
						$bytes += $size;
					}
				}
				$state['file_index']++;
				$count++;
			}
		}
		fclose( $list );
		$zip->close();
		$this->save_state( $dir, $state );
	}

	private function log_item( $dir, $item ) {
		if ( '' === $item ) {
			return;
		}
		@file_put_contents( $dir . '/progress.log', $item . "\n", FILE_APPEND );
	}

	public function drain_log( $job, $logpos ) {
		return $this->read_log( $this->job_dir( $job ), (int) $logpos );
	}

	private function read_log( $dir, $offset ) {
		$path = $dir . '/progress.log';
		if ( ! is_file( $path ) ) {
			return array( 'items' => array(), 'logpos' => $offset );
		}
		$size = (int) filesize( $path );
		if ( $offset < 0 || $offset > $size ) {
			$offset = 0;
		}
		if ( $offset >= $size ) {
			return array( 'items' => array(), 'logpos' => $size );
		}
		$fh = fopen( $path, 'rb' );
		fseek( $fh, $offset );
		$chunk = fread( $fh, $size - $offset );
		fclose( $fh );
		$nl = strrpos( $chunk, "\n" );
		if ( false === $nl ) {
			return array( 'items' => array(), 'logpos' => $offset );
		}
		$complete = substr( $chunk, 0, $nl );
		$lines    = array_values( array_filter( explode( "\n", $complete ), 'strlen' ) );
		return array( 'items' => $lines, 'logpos' => $offset + $nl + 1 );
	}

	private function progress( array $state ) {
		if ( 'done' === $state['phase'] ) {
			return 100;
		}
		if ( 'sql' === $state['phase'] ) {
			$total = max( 1, $state['tables_total'] );
			return min( 20, (int) floor( $state['table_index'] / $total * 20 ) );
		}
		$total = max( 1, $state['files_total'] );
		return min( 98, 20 + (int) floor( $state['file_index'] / $total * 78 ) );
	}

	private function tree() {
		try {
			return new RecursiveIteratorIterator(
				new RecursiveDirectoryIterator( ABSPATH, FilesystemIterator::SKIP_DOTS | FilesystemIterator::FOLLOW_SYMLINKS ),
				RecursiveIteratorIterator::LEAVES_ONLY,
				RecursiveIteratorIterator::CATCH_GET_CHILD
			);
		} catch ( Exception $e ) {
			return null;
		}
	}

	private function write_statement( $handle, $statement ) {
		// Keep the original domain; the importer rewrites it safely on import.
		fwrite( $handle, $statement . ';' . WPCL_SQL_DELIMITER );
	}

	private function build_insert( $table, array $row ) {
		global $wpdb;
		$columns = array();
		$values  = array();
		foreach ( $row as $column => $value ) {
			$columns[] = '`' . str_replace( '`', '', $column ) . '`';
			// _real_escape() also runs add_placeholder_escape(), which turns literal
			// "%" into wpdb's placeholder hash; strip it back out so "50%" stays "50%".
			$values[]  = ( null === $value ) ? 'NULL' : "'" . $wpdb->remove_placeholder_escape( $wpdb->_real_escape( $value ) ) . "'";
		}
		return 'INSERT INTO `' . $table . '` (' . implode( ', ', $columns ) . ') VALUES (' . implode( ', ', $values ) . ')';
	}

	// Drop excluded plugins from the active-plugins list so the clone does not
	// try to load plugins whose folders were left out of the export. The live
	// site's own option is untouched — only the exported value is rewritten.
	private function filter_active_plugins( $option_name, $value, array $excluded ) {
		$list = @unserialize( (string) $value );
		if ( ! is_array( $list ) ) {
			return $value;
		}
		$sitewide = ( 'active_sitewide_plugins' === $option_name );
		$skip     = array_flip( $excluded );
		$out      = array();
		foreach ( $list as $key => $val ) {
			$path = $sitewide ? (string) $key : (string) $val;
			$slug = ( false !== strpos( $path, '/' ) ) ? substr( $path, 0, strpos( $path, '/' ) ) : preg_replace( '/\.php$/', '', $path );
			if ( isset( $skip[ $slug ] ) ) {
				continue;
			}
			if ( $sitewide ) {
				$out[ $key ] = $val;
			} else {
				$out[] = $val;
			}
		}
		return serialize( $out );
	}

	private function source_host() {
		$host = wp_parse_url( home_url(), PHP_URL_HOST );
		return $host ? $host : '';
	}

	private function under_excluded( $rel, array $prefixes, array $exact ) {
		foreach ( $prefixes as $prefix ) {
			if ( 0 === strpos( $rel, $prefix ) ) {
				return true;
			}
		}
		return in_array( $rel, $exact, true );
	}

	private function is_core_path( $rel ) {
		if ( 0 === strpos( $rel, 'wp-admin/' ) || 0 === strpos( $rel, 'wp-includes/' ) ) {
			return true;
		}
		if ( false === strpos( $rel, '/' ) ) {
			$roots = array(
				'index.php', 'wp-activate.php', 'wp-blog-header.php', 'wp-comments-post.php',
				'wp-config-sample.php', 'wp-cron.php', 'wp-links-opml.php', 'wp-load.php',
				'wp-login.php', 'wp-mail.php', 'wp-settings.php', 'wp-signup.php',
				'wp-trackback.php', 'xmlrpc.php', 'readme.html', 'license.txt',
			);
			return in_array( $rel, $roots, true );
		}
		return false;
	}

	private function is_system_excluded( $rel ) {
		if ( 'wp-config.php' === $rel ) {
			return true;
		}
		if ( false !== strpos( $rel, 'wp-cloner-tmp/' ) || false !== strpos( $rel, 'wp-cloner-import-tmp/' ) ) {
			return true;
		}
		if ( '.wpcl-freeze' === $rel || false !== strpos( $rel, 'mu-plugins/wp-cloner-freeze.php' ) || false !== strpos( $rel, 'mu-plugins/wp-cloner-lock.php' ) ) {
			return true;
		}
		return false;
	}

	private function exports_dir() {
		$uploads = wp_upload_dir();
		return trailingslashit( $uploads['basedir'] ) . 'wp-cloner';
	}

	private function final_path( $dir, $state ) {
		if ( is_array( $state ) && ! empty( $state['final_name'] ) ) {
			return $this->exports_dir() . '/' . $state['final_name'];
		}
		return $dir . '/export.wpcl';
	}

	private function finalize( $dir, array &$state ) {
		if ( ! empty( $state['final_name'] ) ) {
			return;
		}
		$src = $dir . '/export.wpcl';
		if ( ! is_file( $src ) ) {
			return;
		}
		$exports = $this->exports_dir();
		wp_mkdir_p( $exports );
		@file_put_contents( $exports . '/index.html', '' );
		@file_put_contents( $exports . '/.htaccess', "Require all denied
" );
		$name = ! empty( $state['name'] ) ? $state['name'] : ( 'wp-cloner-' . gmdate( 'Ymd-His' ) . '.wpcl' );
		$name = $this->unique_name( $exports, $name );
		$dest = $exports . '/' . $name;
		if ( @rename( $src, $dest ) || ( @copy( $src, $dest ) && @unlink( $src ) ) ) {
			$state['final_name'] = $name;
			$this->save_state( $dir, $state );
		}
	}

	private function unique_name( $dir, $name ) {
		if ( ! file_exists( $dir . '/' . $name ) ) {
			return $name;
		}
		$base = preg_replace( '/\.wpcl$/i', '', $name );
		for ( $i = 2; $i < 9999; $i++ ) {
			$try = $base . '-' . $i . '.wpcl';
			if ( ! file_exists( $dir . '/' . $try ) ) {
				return $try;
			}
		}
		return $base . '-' . time() . '.wpcl';
	}

	private function gc_old_exports() {
		foreach ( (array) glob( $this->exports_dir() . '/*.wpcl' ) as $file ) {
			if ( ( time() - (int) @filemtime( $file ) ) > 7 * DAY_IN_SECONDS ) {
				@unlink( $file );
			}
		}
	}

	private function jobs_base() {
		$uploads = wp_upload_dir();
		return trailingslashit( $uploads['basedir'] ) . 'wp-cloner-tmp';
	}

	private function job_dir( $job ) {
		return $this->jobs_base() . '/' . $job;
	}

	private function state_path( $dir ) {
		return $dir . '/job.json';
	}

	private function load_state( $dir ) {
		$raw = @file_get_contents( $this->state_path( $dir ) );
		if ( ! $raw ) {
			return null;
		}
		$state = json_decode( $raw, true );
		return is_array( $state ) ? $state : null;
	}

	private function save_state( $dir, array $state ) {
		file_put_contents( $this->state_path( $dir ), wp_json_encode( $state ) );
	}

	private function gc_old_jobs( $base ) {
		foreach ( (array) glob( $base . '/*', GLOB_ONLYDIR ) as $old ) {
			$state = $this->load_state( $old );
			$when  = ( $state && isset( $state['created'] ) ) ? (int) $state['created'] : (int) @filemtime( $old );
			if ( $when && ( time() - $when ) > 2 * HOUR_IN_SECONDS ) {
				$this->cleanup( $old );
			}
		}
	}

	private function cleanup( $dir ) {
		if ( ! $dir || ! is_dir( $dir ) ) {
			return;
		}
		$items = new RecursiveIteratorIterator(
			new RecursiveDirectoryIterator( $dir, FilesystemIterator::SKIP_DOTS ),
			RecursiveIteratorIterator::CHILD_FIRST
		);
		foreach ( $items as $item ) {
			if ( $item->isDir() ) {
				@rmdir( $item->getPathname() );
			} else {
				@unlink( $item->getPathname() );
			}
		}
		@rmdir( $dir );
	}
}
