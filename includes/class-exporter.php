<?php
/**
 * Scan the site and build .wpcl export archives.
 *
 * @package WP_Cloner
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class WPCL_Exporter {

	/**
	 * Files above threshold for review
	 *
	 * @return array List of array( 'path' => absolute, 'relative' => rel, 'size' => bytes ).
	 */
	public function scan_large_files() {
		$threshold = WPCL_Plugin::threshold_bytes();
		$abspath   = wp_normalize_path( ABSPATH );
		$results   = array();

		try {
			$iterator = new RecursiveIteratorIterator(
				new RecursiveDirectoryIterator( ABSPATH, FilesystemIterator::SKIP_DOTS | FilesystemIterator::FOLLOW_SYMLINKS ),
				RecursiveIteratorIterator::LEAVES_ONLY,
				RecursiveIteratorIterator::CATCH_GET_CHILD
			);
		} catch ( Exception $e ) {
			return $results;
		}

		foreach ( $iterator as $file ) {
			if ( ! $file->isFile() ) {
				continue;
			}
			$size = $file->getSize();
			if ( false === $size || $size < $threshold ) {
				continue;
			}
			$path = wp_normalize_path( $file->getPathname() );
			$rel  = ltrim( substr( $path, strlen( $abspath ) ), '/' );
			if ( $this->is_system_excluded( $rel ) ) {
				continue;
			}
			$results[] = array(
				'path'     => $path,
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

	/**
	 * Every table in the database with an approximate row count.
	 *
	 * @return array List of array( 'name' => string, 'rows' => int ).
	 */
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

	/**
	 * Build the .wpcl archive and stream it to the browser, then exit.
	 *
	 * @param array $included_files  Relative paths of large files to keep.
	 * @param array $included_tables Table names to keep.
	 */
	public function export( array $included_files, array $included_tables ) {
		@set_time_limit( 0 );
		wp_raise_memory_limit( 'admin' );

		$all_large = $this->scan_large_files();
		$all_tables = wp_list_pluck( $this->list_tables(), 'name' );

		$included_files_map = array_flip( $included_files );
		$excluded_files     = array();
		foreach ( $all_large as $large ) {
			if ( ! isset( $included_files_map[ $large['relative'] ] ) ) {
				$excluded_files[] = $large['relative'];
			}
		}
		// Large files the user kept, as a fast lookup for the file walk.
		$kept_large = array();
		foreach ( $all_large as $large ) {
			if ( isset( $included_files_map[ $large['relative'] ] ) ) {
				$kept_large[ $large['relative'] ] = true;
			}
		}
		$large_lookup = array();
		foreach ( $all_large as $large ) {
			$large_lookup[ $large['relative'] ] = true;
		}

		$tables_to_export = array_values( array_intersect( $all_tables, $included_tables ) );
		$excluded_tables  = array_values( array_diff( $all_tables, $tables_to_export ) );

		$work_dir = $this->make_work_dir();
		if ( is_wp_error( $work_dir ) ) {
			$this->fail( $work_dir->get_error_message() );
		}

		$sql_path = $work_dir . '/' . WPCL_SQL_NAME;
		$sql_result = $this->write_sql_dump( $tables_to_export, $sql_path );
		if ( is_wp_error( $sql_result ) ) {
			$this->cleanup( $work_dir );
			$this->fail( $sql_result->get_error_message() );
		}

		$manifest = wp_json_encode(
			array(
				'format_version'   => WPCL_FORMAT_VERSION,
				'generator'        => 'WP Cloner by Oliver ' . WPCL_VERSION,
				'source_domain'    => $this->source_host(),
				'wp_version'       => get_bloginfo( 'version' ),
				'export_timestamp' => gmdate( 'c' ),
				'excluded_files'   => array_values( $excluded_files ),
				'excluded_tables'  => $excluded_tables,
			),
			JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES
		);

		$archive_path = $work_dir . '/export.wpcl';
		$zip = new ZipArchive();
		if ( true !== $zip->open( $archive_path, ZipArchive::CREATE | ZipArchive::OVERWRITE ) ) {
			$this->cleanup( $work_dir );
			$this->fail( __( 'Could not create the export archive.', 'wp-cloner' ) );
		}

		$zip->addFromString( WPCL_MANIFEST_NAME, $manifest );
		$zip->addFile( $sql_path, WPCL_SQL_NAME );

		$this->add_files_to_zip( $zip, $large_lookup, $kept_large, $work_dir, $archive_path );

		if ( true !== $zip->close() ) {
			$this->cleanup( $work_dir );
			$this->fail( __( 'Failed to finalise the export archive.', 'wp-cloner' ) );
		}

		$this->stream_and_exit( $archive_path, $work_dir );
	}

	/**
	 * Walk ABSPATH and add every file to the archive, skipping the export work
	 * directory and any large files the user excluded.
	 */
	private function add_files_to_zip( ZipArchive $zip, array $large_lookup, array $kept_large, $work_dir, $archive_path ) {
		$abspath   = wp_normalize_path( ABSPATH );
		$work_norm = wp_normalize_path( $work_dir );

		$iterator = new RecursiveIteratorIterator(
			new RecursiveDirectoryIterator( ABSPATH, FilesystemIterator::SKIP_DOTS | FilesystemIterator::FOLLOW_SYMLINKS ),
			RecursiveIteratorIterator::LEAVES_ONLY,
			RecursiveIteratorIterator::CATCH_GET_CHILD
		);

		foreach ( $iterator as $file ) {
			if ( ! $file->isFile() ) {
				continue;
			}
			$path = wp_normalize_path( $file->getPathname() );

			// Never bundle our own working files.
			if ( 0 === strpos( $path, $work_norm ) ) {
				continue;
			}

			$rel = ltrim( substr( $path, strlen( $abspath ) ), '/' );
			if ( '' === $rel || $this->is_system_excluded( $rel ) ) {
				continue;
			}

			// A large file that exists in the scan but was not kept: exclude it.
			if ( isset( $large_lookup[ $rel ] ) && ! isset( $kept_large[ $rel ] ) ) {
				continue;
			}

			$zip->addFile( $file->getPathname(), WPCL_FILES_PREFIX . $rel );
		}
	}

	/**
	 * Write a SQL dump of the given tables, rewriting the source host to the
	 * placeholder as it goes.
	 *
	 * @return true|WP_Error
	 */
	private function write_sql_dump( array $tables, $path ) {
		global $wpdb;

		$handle = fopen( $path, 'w' );
		if ( ! $handle ) {
			return new WP_Error( 'wpcl_sql', __( 'Could not open a temporary SQL file for writing.', 'wp-cloner' ) );
		}

		$search  = $this->source_host();
		$replace = WPCL_PLACEHOLDER;

		$header  = "-- WP Cloner SQL dump\n";
		$header .= '-- Generated: ' . gmdate( 'c' ) . "\n";
		$header .= "SET NAMES utf8mb4;\n";
		$header .= "SET FOREIGN_KEY_CHECKS=0;\n";
		fwrite( $handle, $header . WPCL_SQL_DELIMITER );

		foreach ( $tables as $table ) {
			$create_row = $wpdb->get_row( 'SHOW CREATE TABLE `' . str_replace( '`', '', $table ) . '`', ARRAY_N );
			if ( ! $create_row || ! isset( $create_row[1] ) ) {
				continue;
			}

			$this->write_statement( $handle, 'DROP TABLE IF EXISTS `' . $table . '`', $search, $replace );
			$this->write_statement( $handle, $create_row[1], $search, $replace );

			$offset = 0;
			$batch  = 500;
			do {
				$rows = $wpdb->get_results(
					$wpdb->prepare(
						'SELECT * FROM `' . str_replace( '`', '', $table ) . '` LIMIT %d, %d',
						$offset,
						$batch
					),
					ARRAY_A
				);
				if ( $rows ) {
					foreach ( $rows as $row ) {
						$this->write_statement( $handle, $this->build_insert( $table, $row ), $search, $replace );
					}
				}
				$offset += $batch;
			} while ( ! empty( $rows ) && count( $rows ) === $batch );
		}

		$this->write_statement( $handle, 'SET FOREIGN_KEY_CHECKS=1', $search, $replace );
		fclose( $handle );

		return true;
	}

	private function write_statement( $handle, $statement, $search, $replace ) {
		if ( '' !== $search ) {
			$statement = str_replace( $search, $replace, $statement );
		}
		fwrite( $handle, $statement . ';' . WPCL_SQL_DELIMITER );
	}

	private function build_insert( $table, array $row ) {
		global $wpdb;
		$columns = array();
		$values  = array();
		foreach ( $row as $column => $value ) {
			$columns[] = '`' . str_replace( '`', '', $column ) . '`';
			if ( null === $value ) {
				$values[] = 'NULL';
			} else {
				$values[] = "'" . $wpdb->_real_escape( $value ) . "'";
			}
		}
		return 'INSERT INTO `' . $table . '` (' . implode( ', ', $columns ) . ') VALUES (' . implode( ', ', $values ) . ')';
	}

	/**
	 * Paths that are never cloned: wp-config.php (host-specific database
	 * credentials and secret keys) and the plugin's own working directories.
	 */
	private function is_system_excluded( $rel ) {
		if ( 'wp-config.php' === $rel ) {
			return true;
		}
		if ( false !== strpos( $rel, 'wp-cloner-tmp/' ) || false !== strpos( $rel, 'wp-cloner-import-tmp/' ) ) {
			return true;
		}
		return false;
	}

	private function source_host() {
		$host = wp_parse_url( home_url(), PHP_URL_HOST );
		return $host ? $host : '';
	}

	/**
	 * Create a private working directory under uploads.
	 *
	 * @return string|WP_Error
	 */
	private function make_work_dir() {
		$uploads = wp_upload_dir();
		if ( ! empty( $uploads['error'] ) ) {
			return new WP_Error( 'wpcl_uploads', $uploads['error'] );
		}
		$base = trailingslashit( $uploads['basedir'] ) . 'wp-cloner-tmp';
		$dir  = $base . '/' . wp_generate_password( 12, false );
		if ( ! wp_mkdir_p( $dir ) ) {
			return new WP_Error( 'wpcl_mkdir', __( 'Could not create a temporary working directory.', 'wp-cloner' ) );
		}
		// Keep the working area from being served or indexed.
		@file_put_contents( $base . '/index.html', '' );
		@file_put_contents( $base . '/.htaccess', "Require all denied\n" );
		return $dir;
	}

	private function stream_and_exit( $archive_path, $work_dir ) {
		$size     = filesize( $archive_path );
		$filename = 'wp-cloner-' . gmdate( 'Ymd-His' ) . '.wpcl';

		nocache_headers();
		header( 'Content-Type: application/octet-stream' );
		header( 'Content-Disposition: attachment; filename="' . $filename . '"' );
		if ( $size ) {
			header( 'Content-Length: ' . $size );
		}

		$handle = fopen( $archive_path, 'rb' );
		if ( $handle ) {
			while ( ! feof( $handle ) ) {
				echo fread( $handle, 1024 * 512 ); // phpcs:ignore WordPress.Security.EscapeOutput
				flush();
			}
			fclose( $handle );
		}

		$this->cleanup( $work_dir );
		exit;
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

	private function fail( $message ) {
		wp_die(
			esc_html( $message ),
			esc_html__( 'WP Cloner export failed', 'wp-cloner' ),
			array( 'back_link' => true )
		);
	}
}
