<?php
/**
 * Import a .wpcl archive. Run from import.php under SHORTINIT, so it may
 * only rely on $wpdb, the path constants, and plain PHP...no other WordPress
 * functions are loaded.
 *
 * @package WP_Cloner
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class WPCL_Importer {

	/** @var array Human-readable progress notes. */
	private $log = array();

	/**
	 * Extract the archive, load the database, rewrite the domain, unpack files.
	 *
	 * @param string $archive_path Path to the uploaded .wpcl file.
	 * @param string $target_host  Host of the site running the import.
	 * @return array{admin_url:string,tables:int,files:int,log:string[]}
	 * @throws RuntimeException On any unrecoverable error.
	 */
	public function run( $archive_path, $target_host ) {
		if ( ! class_exists( 'ZipArchive' ) ) {
			throw new RuntimeException( 'The PHP ZipArchive extension is required but not available.' );
		}
		if ( ! is_readable( $archive_path ) ) {
			throw new RuntimeException( 'The uploaded archive could not be read.' );
		}

		$zip = new ZipArchive();
		if ( true !== $zip->open( $archive_path ) ) {
			throw new RuntimeException( 'The uploaded file is not a valid .wpcl archive.' );
		}

		$manifest_raw = $zip->getFromName( WPCL_MANIFEST_NAME );
		if ( false === $manifest_raw ) {
			$zip->close();
			throw new RuntimeException( 'The archive is missing its manifest and cannot be imported.' );
		}
		$manifest = json_decode( $manifest_raw, true );
		if ( ! is_array( $manifest ) ) {
			$zip->close();
			throw new RuntimeException( 'The archive manifest is corrupt.' );
		}

		$sql = $zip->getFromName( WPCL_SQL_NAME );
		if ( false === $sql ) {
			$zip->close();
			throw new RuntimeException( 'The archive does not contain a database dump.' );
		}

		$this->log[] = 'Archive opened. Source: ' . ( isset( $manifest['source_domain'] ) ? $manifest['source_domain'] : 'unknown' ) . '.';

		$table_count = $this->import_database( $sql, $target_host );
		$this->log[] = 'Database imported (' . $table_count . ' statements affecting the schema and data).';

		$file_count = $this->extract_files( $zip );
		$zip->close();
		$this->log[] = 'Restored ' . $file_count . ' files.';

		return array(
			'admin_url' => $this->resolve_admin_url( $target_host ),
			'tables'    => $table_count,
			'files'     => $file_count,
			'log'       => $this->log,
		);
	}

	/**
	 * Replace the domain placeholder, then run each statement.
	 *
	 * @return int Number of statements executed.
	 */
	private function import_database( $sql, $target_host ) {
		global $wpdb;

		$sql = str_replace( WPCL_PLACEHOLDER, $target_host, $sql );

		$statements = explode( WPCL_SQL_DELIMITER, $sql );
		$count      = 0;

		$wpdb->query( 'SET FOREIGN_KEY_CHECKS=0' );
		$had_errors = $wpdb->show_errors( false );

		foreach ( $statements as $statement ) {
			$statement = trim( $statement );
			if ( '' === $statement || 0 === strpos( $statement, '--' ) ) {
				continue;
			}
			$result = $wpdb->query( $statement );
			if ( false === $result ) {
				$wpdb->query( 'SET FOREIGN_KEY_CHECKS=1' );
				$wpdb->show_errors( $had_errors );
				throw new RuntimeException( 'A database statement failed: ' . $this->short( $wpdb->last_error ) );
			}
			$count++;
		}

		$wpdb->query( 'SET FOREIGN_KEY_CHECKS=1' );
		$wpdb->show_errors( $had_errors );

		return $count;
	}

	/**
	 * Unpack files/ entries back over ABSPATH.
	 *
	 * @return int Number of files written.
	 */
	private function extract_files( ZipArchive $zip ) {
		$abspath = rtrim( str_replace( '\\', '/', ABSPATH ), '/' ) . '/';
		$prefix  = WPCL_FILES_PREFIX;
		$prefix_len = strlen( $prefix );
		$written = 0;

		for ( $i = 0; $i < $zip->numFiles; $i++ ) {
			$name = $zip->getNameIndex( $i );
			if ( false === $name || 0 !== strpos( $name, $prefix ) ) {
				continue;
			}
			$rel = substr( $name, $prefix_len );
			if ( '' === $rel || '/' === substr( $rel, -1 ) ) {
				continue; // directory entry
			}
			// Reject anything that would escape ABSPATH.
			if ( false !== strpos( $rel, '..' ) || 0 === strpos( $rel, '/' ) ) {
				continue;
			}

			$target = $abspath . $rel;
			$dir    = dirname( $target );
			if ( ! is_dir( $dir ) && ! mkdir( $dir, 0755, true ) && ! is_dir( $dir ) ) {
				throw new RuntimeException( 'Could not create directory: ' . $this->short( $dir ) );
			}

			$stream = $zip->getStream( $name );
			if ( ! $stream ) {
				continue;
			}
			$out = fopen( $target, 'wb' );
			if ( ! $out ) {
				fclose( $stream );
				throw new RuntimeException( 'Could not write file: ' . $this->short( $rel ) );
			}
			stream_copy_to_stream( $stream, $out );
			fclose( $out );
			fclose( $stream );
			$written++;
		}

		return $written;
	}

	/**
	 * Work out the wp-admin URL of the freshly cloned site.
	 */
	private function resolve_admin_url( $target_host ) {
		global $wpdb;

		$siteurl = $wpdb->get_var( "SELECT option_value FROM {$wpdb->options} WHERE option_name = 'siteurl' LIMIT 1" );
		if ( $siteurl ) {
			return rtrim( $siteurl, '/' ) . '/wp-admin/';
		}

		$scheme = ( ! empty( $_SERVER['HTTPS'] ) && 'off' !== $_SERVER['HTTPS'] ) ? 'https' : 'http';
		return $scheme . '://' . $target_host . '/wp-admin/';
	}

	private function short( $text ) {
		$text = (string) $text;
		return strlen( $text ) > 300 ? substr( $text, 0, 300 ) . '…' : $text;
	}
}
