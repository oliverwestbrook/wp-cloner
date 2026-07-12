<?php
/**
 * Imports a .wpcl archive in resumable batches from import.php under SHORTINIT
 * (only $wpdb, path constants, and plain PHP). Progress is persisted so an
 * interrupted run can be resumed or safely re-run.
 *
 * @package WP_Cloner
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class WPCL_Importer {

	const STEP_SECONDS   = 12;
	const FILE_BYTE_CAP  = 67108864;
	const FILE_COUNT_CAP = 2000;
	const READ_CHUNK     = 262144;
	const JOB_TTL        = 86400;
	const REWRITE_BATCH  = 300;

	public function jobs_base() {
		return WP_CONTENT_DIR . '/wp-cloner-import-tmp';
	}

	private function begin_job() {
		$base = $this->jobs_base();
		if ( ! is_dir( $base ) && ! mkdir( $base, 0755, true ) && ! is_dir( $base ) ) {
			throw new RuntimeException( 'Could not create the import directory.' );
		}
		@file_put_contents( $base . '/index.html', '' );
		@file_put_contents( $base . '/.htaccess', "Require all denied\n" );
		$this->gc_old_jobs( $base );

		$job = bin2hex( random_bytes( 12 ) );
		$dir = $base . '/' . $job;
		if ( ! mkdir( $dir, 0755, true ) && ! is_dir( $dir ) ) {
			throw new RuntimeException( 'Could not create the import session.' );
		}
		return array( $job, $dir );
	}

	public function receive_upload( $tmp_name, $target_host, $import_path, $mode, $full_replace = false ) {
		list( $job, $dir ) = $this->begin_job();
		$archive = $dir . '/archive.wpcl';
		if ( ! move_uploaded_file( $tmp_name, $archive ) ) {
			$this->cleanup( $dir );
			throw new RuntimeException( 'Could not save the uploaded archive.' );
		}
		return $this->ingest( $job, $dir, $archive, $target_host, $import_path, $mode, $full_replace );
	}

	public function receive_server_file( $src_path, $target_host, $import_path, $mode, $full_replace = false ) {
		if ( ! is_file( $src_path ) ) {
			throw new RuntimeException( 'The selected server file could not be found.' );
		}
		list( $job, $dir ) = $this->begin_job();
		$archive = $dir . '/archive.wpcl';
		if ( ! @copy( $src_path, $archive ) ) {
			$this->cleanup( $dir );
			throw new RuntimeException( 'Could not copy the selected server file into the import session.' );
		}
		return $this->ingest( $job, $dir, $archive, $target_host, $import_path, $mode, $full_replace );
	}

	private function ingest( $job, $dir, $archive, $target_host, $import_path, $mode, $full_replace = false ) {
		$info = $this->prepare( $dir, $target_host, $import_path, $mode, $full_replace );
		return array(
			'job'         => $job,
			'secret'      => $info['secret'],
			'files_total' => $info['files_total'],
		);
	}

	public function step( $job, $resume ) {
		@set_time_limit( 0 );
		if ( function_exists( 'ignore_user_abort' ) ) {
			ignore_user_abort( true );
		}
		$dir = $this->job_dir( $job );
		if ( ! is_dir( $dir ) ) {
			throw new RuntimeException( 'This import session has expired. Please upload the file again.' );
		}
		$state = $this->load_state( $dir );
		if ( ! $state ) {
			throw new RuntimeException( 'The import session could not be read. Please upload the file again.' );
		}

		if ( $resume ) {
			$state['tolerate_next'] = true;
		}

		if ( 'done' !== $state['phase'] ) {
			$this->write_maintenance();
		}

		$deadline = microtime( true ) + self::STEP_SECONDS;
		if ( 'sql' === $state['phase'] ) {
			$this->step_sql( $dir, $state, $deadline );
		} elseif ( 'rewrite' === $state['phase'] ) {
			$this->step_rewrite( $dir, $state, $deadline );
		} elseif ( 'files' === $state['phase'] ) {
			$this->step_files( $dir, $state, $deadline );
		} elseif ( 'purge' === $state['phase'] ) {
			$this->step_purge( $dir, $state, $deadline );
		}

		$done = ( 'done' === $state['phase'] );
		$res  = array(
			'phase'    => $state['phase'],
			'progress' => $this->progress( $state ),
			'done'     => $done,
		);
		if ( $done ) {
			$this->release_lock();
			$res['admin_url'] = $this->resolve_admin_url( $state['target_host'] );
			$this->cleanup( $dir );
		}
		return $res;
	}

	public function find_active_job() {
		foreach ( (array) glob( $this->jobs_base() . '/*', GLOB_ONLYDIR ) as $dir ) {
			$state = $this->load_state( $dir );
			if ( $state && 'done' !== $state['phase'] ) {
				return array(
					'job'      => basename( $dir ),
					'secret'   => isset( $state['secret'] ) ? $state['secret'] : '',
					'phase'    => $state['phase'],
					'progress' => $this->progress( $state ),
				);
			}
		}
		$this->release_lock();
		return null;
	}

	public function verify( $job, $secret ) {
		$state = $this->load_state( $this->job_dir( $job ) );
		return $state && ! empty( $state['secret'] ) && hash_equals( $state['secret'], (string) $secret );
	}

	public function discard( $job ) {
		$this->release_lock();
		$this->cleanup( $this->job_dir( $job ) );
	}

	private function prepare( $dir, $target_host, $import_path, $mode, $full_replace = false ) {
		$mode = ( 'newest' === $mode ) ? 'newest' : 'replace';
		if ( ! class_exists( 'ZipArchive' ) ) {
			throw new RuntimeException( 'The PHP ZipArchive extension is required but not available.' );
		}
		$archive = $dir . '/archive.wpcl';
		$zip     = new ZipArchive();
		if ( true !== $zip->open( $archive ) ) {
			throw new RuntimeException( 'The uploaded file is not a valid .wpcl archive.' );
		}
		$wpcl_manifest_raw = $zip->getFromName( WPCL_MANIFEST_NAME );
		if ( false === $wpcl_manifest_raw ) {
			$zip->close();
			throw new RuntimeException( 'The archive is missing its manifest and cannot be imported.' );
		}
		$wpcl_manifest = json_decode( (string) $wpcl_manifest_raw, true );
		$source_host   = ( is_array( $wpcl_manifest ) && ! empty( $wpcl_manifest['source_domain'] ) ) ? (string) $wpcl_manifest['source_domain'] : '';
		if ( false === $zip->locateName( WPCL_SQL_NAME ) ) {
			$zip->close();
			throw new RuntimeException( 'The archive does not contain a database dump.' );
		}

		$this->extract_sql( $zip, $dir . '/database.sql' );

		$files_total = 0;
		$prefix      = WPCL_FILES_PREFIX;
		for ( $i = 0; $i < $zip->numFiles; $i++ ) {
			$name = $zip->getNameIndex( $i );
			if ( false !== $name && 0 === strpos( $name, $prefix ) && '/' !== substr( $name, -1 ) ) {
				$files_total++;
			}
		}
		$zip->close();

		$this->engage_lock( $import_path );

		$state = array(
			'phase'         => 'sql',
			'mode'          => $mode,
			'full_replace'  => ( 'replace' === $mode && $full_replace ),
			'archive'       => $archive,
			'target_host'   => $target_host,
			'source_host'   => $source_host,
			'sql_offset'    => 0,
			'sql_size'      => (int) @filesize( $dir . '/database.sql' ),
			'zip_cursor'    => 0,
			'files_total'   => $files_total,
			'files_done'    => 0,
			'secret'        => bin2hex( random_bytes( 16 ) ),
			'tolerate_next' => false,
			'created'       => time(),
		);
		$this->save_state( $dir, $state );

		return array(
			'files_total' => $files_total,
			'secret'      => $state['secret'],
		);
	}

	private function extract_sql( ZipArchive $zip, $out_path ) {
		$in = $zip->getStream( WPCL_SQL_NAME );
		if ( ! $in ) {
			throw new RuntimeException( 'Could not read the database dump from the archive.' );
		}
		$out = fopen( $out_path, 'wb' );
		if ( ! $out ) {
			fclose( $in );
			throw new RuntimeException( 'Could not write the database dump to disk.' );
		}
		while ( ! feof( $in ) ) {
			$chunk = fread( $in, self::READ_CHUNK );
			if ( false === $chunk ) {
				break;
			}
			fwrite( $out, $chunk );
		}
		fclose( $out );
		fclose( $in );
	}

	private function step_sql( $dir, array &$state, $deadline ) {
		global $wpdb;

		if ( ! empty( $state['full_replace'] ) && empty( $state['pre_dropped'] ) ) {
			$this->drop_prefix_tables();
			$state['pre_dropped'] = true;
			$this->save_state( $dir, $state );
		}

		$fh = fopen( $dir . '/database.sql', 'rb' );
		if ( ! $fh ) {
			$state['phase'] = 'rewrite';
			$this->save_state( $dir, $state );
			return;
		}
		fseek( $fh, $state['sql_offset'] );

		$delim = WPCL_SQL_DELIMITER;
		$dlen  = strlen( $delim );
		$wpdb->query( 'SET FOREIGN_KEY_CHECKS=0' );

		$buffer = '';
		$eof    = false;
		while ( microtime( true ) < $deadline ) {
			while ( false === strpos( $buffer, $delim ) && ! $eof ) {
				$chunk = fread( $fh, self::READ_CHUNK );
				if ( false === $chunk || '' === $chunk ) {
					$eof = true;
					break;
				}
				$buffer .= $chunk;
				if ( feof( $fh ) ) {
					$eof = true;
				}
			}

			$pos = strpos( $buffer, $delim );
			if ( false === $pos ) {
				if ( $eof ) {
					$stmt = trim( $buffer );
					if ( '' !== $stmt && 0 !== strpos( $stmt, '--' ) ) {
						$this->run_statement( $wpdb, $stmt, $state );
					}
					$state['sql_offset'] += strlen( $buffer );
					$state['phase']       = 'rewrite';
				}
				break;
			}

			$stmt     = trim( substr( $buffer, 0, $pos ) );
			$consumed = $pos + $dlen;
			if ( '' !== $stmt && 0 !== strpos( $stmt, '--' ) ) {
				$this->run_statement( $wpdb, $stmt, $state );
			}
			$buffer               = substr( $buffer, $consumed );
			$state['sql_offset'] += $consumed;
			$this->save_state( $dir, $state );
		}

		fclose( $fh );
		$wpdb->query( 'SET FOREIGN_KEY_CHECKS=1' );
		$this->save_state( $dir, $state );
	}

	private function run_statement( $wpdb, $statement, array &$state ) {
		$statement = $this->transform_statement( $statement, isset( $state['mode'] ) ? $state['mode'] : 'replace' );
		if ( null === $statement ) {
			$state['tolerate_next'] = false;
			return;
		}
		$ok = $wpdb->query( $statement );
		if ( false === $ok ) {
			if ( ! empty( $state['tolerate_next'] ) ) {
				$state['tolerate_next'] = false;
				return;
			}
			throw new RuntimeException( 'A database statement failed: ' . $this->short( $wpdb->last_error ) );
		}
		$state['tolerate_next'] = false;
	}

	private function transform_statement( $statement, $mode ) {
		if ( 'newest' !== $mode ) {
			return $statement;
		}
		$head = strtoupper( substr( $statement, 0, 12 ) );
		if ( 0 === strpos( $head, 'DROP TABLE' ) ) {
			return null;
		}
		if ( 0 === strpos( $head, 'CREATE TABLE' ) ) {
			if ( false === stripos( $statement, 'IF NOT EXISTS' ) ) {
				return preg_replace( '/^CREATE TABLE/i', 'CREATE TABLE IF NOT EXISTS', $statement, 1 );
			}
			return $statement;
		}
		if ( 0 === strpos( $head, 'INSERT INTO' ) ) {
			return preg_replace( '/^INSERT INTO/i', 'INSERT IGNORE INTO', $statement, 1 );
		}
		return $statement;
	}

	private function step_files( $dir, array &$state, $deadline ) {
		$zip = new ZipArchive();
		if ( true !== $zip->open( $state['archive'] ) ) {
			throw new RuntimeException( 'Could not reopen the archive for file extraction.' );
		}
		$abspath = rtrim( str_replace( '\\', '/', ABSPATH ), '/' ) . '/';
		$prefix  = WPCL_FILES_PREFIX;
		$plen    = strlen( $prefix );
		$total   = $zip->numFiles;
		$mode    = isset( $state['mode'] ) ? $state['mode'] : 'replace';
		$bytes   = 0;
		$count   = 0;
		$i       = (int) $state['zip_cursor'];

		while ( $i < $total && microtime( true ) < $deadline && $bytes < self::FILE_BYTE_CAP && $count < self::FILE_COUNT_CAP ) {
			$idx  = $i;
			$name = $zip->getNameIndex( $idx );
			$i    = $idx + 1;
			if ( false === $name || 0 !== strpos( $name, $prefix ) ) {
				continue;
			}
			$rel = substr( $name, $plen );
			if ( '' === $rel || '/' === substr( $rel, -1 ) ) {
				continue;
			}
			if ( false !== strpos( $rel, '..' ) || 0 === strpos( $rel, '/' ) ) {
				continue;
			}
			$target = $abspath . $rel;

			if ( 'newest' === $mode && is_file( $target ) ) {
				$stat      = $zip->statIndex( $idx );
				$in_mtime  = ( $stat && isset( $stat['mtime'] ) ) ? (int) $stat['mtime'] : 0;
				if ( (int) @filemtime( $target ) >= $in_mtime ) {
					$state['files_done']++;
					$count++;
					continue;
				}
			}

			$tdir = dirname( $target );
			if ( ! is_dir( $tdir ) && ! mkdir( $tdir, 0755, true ) && ! is_dir( $tdir ) ) {
				throw new RuntimeException( 'Could not create directory: ' . $this->short( $tdir ) );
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
			$copied = stream_copy_to_stream( $stream, $out );
			fclose( $out );
			fclose( $stream );
			if ( false !== $copied ) {
				$bytes += $copied;
			}
			$state['files_done']++;
			$count++;
		}

		$state['zip_cursor'] = $i;
		$zip->close();
		if ( $i >= $total ) {
			$state['phase'] = empty( $state['full_replace'] ) ? 'done' : 'purge';
		}
		$this->save_state( $dir, $state );
	}

	private function step_rewrite( $dir, array &$state, $deadline ) {
		global $wpdb;

		if ( empty( $state['rw_init'] ) ) {
			$map = $this->domain_map( isset( $state['source_host'] ) ? $state['source_host'] : '', $state['target_host'] );
			if ( empty( $map ) ) {
				$state['phase'] = 'files';
				$this->save_state( $dir, $state );
				return;
			}
			$state['rw_map']    = $map;
			$state['rw_tables'] = array_values( (array) $wpdb->get_col( 'SHOW TABLES' ) );
			$state['rw_index']  = 0;
			$state['rw_offset'] = 0;
			$state['rw_pk']     = '';
			$state['rw_cols']   = array();
			$state['rw_init']   = true;
			$this->save_state( $dir, $state );
		}

		$map    = $state['rw_map'];
		$tables = $state['rw_tables'];

		while ( microtime( true ) < $deadline ) {
			if ( $state['rw_index'] >= count( $tables ) ) {
				$state['phase'] = 'files';
				break;
			}
			$table = $tables[ $state['rw_index'] ];
			$safe  = str_replace( '`', '', $table );

			if ( 0 === (int) $state['rw_offset'] ) {
				$meta             = $this->table_meta( $safe );
				$state['rw_pk']   = $meta['pk'];
				$state['rw_cols'] = $meta['cols'];
			}
			$pk   = $state['rw_pk'];
			$cols = $state['rw_cols'];

			if ( '' === $pk || empty( $cols ) ) {
				$state['rw_index']++;
				$state['rw_offset'] = 0;
				$this->save_state( $dir, $state );
				continue;
			}

			$select = '`' . str_replace( '`', '', $pk ) . '`';
			foreach ( $cols as $c ) {
				$select .= ', `' . str_replace( '`', '', $c ) . '`';
			}
			$rows = $wpdb->get_results(
				$wpdb->prepare( "SELECT {$select} FROM `{$safe}` LIMIT %d, %d", (int) $state['rw_offset'], self::REWRITE_BATCH ),
				ARRAY_A
			);
			if ( ! $rows ) {
				$state['rw_index']++;
				$state['rw_offset'] = 0;
				$this->save_state( $dir, $state );
				continue;
			}

			foreach ( $rows as $row ) {
				$changes = array();
				foreach ( $cols as $c ) {
					if ( ! isset( $row[ $c ] ) || '' === $row[ $c ] ) {
						continue;
					}
					if ( ! $this->maybe_hit( $row[ $c ], $map ) ) {
						continue;
					}
					$new = $this->deep_replace( $map, $row[ $c ] );
					if ( $new !== $row[ $c ] ) {
						$changes[ $c ] = $new;
					}
				}
				if ( $changes ) {
					// Escape by hand (not $wpdb->update, which routes through prepare()).
					// remove_placeholder_escape() undoes the placeholder hash that
					// _real_escape() adds for literal "%", so "50%" is stored as "50%".
					$sets = array();
					foreach ( $changes as $col => $val ) {
						$sets[] = '`' . str_replace( '`', '', $col ) . "` = '" . $wpdb->remove_placeholder_escape( $wpdb->_real_escape( $val ) ) . "'";
					}
					$wpdb->query(
						"UPDATE `{$safe}` SET " . implode( ', ', $sets )
						. " WHERE `" . str_replace( '`', '', $pk ) . "` = '" . $wpdb->remove_placeholder_escape( $wpdb->_real_escape( $row[ $pk ] ) ) . "'"
					);
				}
			}

			$state['rw_offset'] += count( $rows );
			if ( count( $rows ) < self::REWRITE_BATCH ) {
				$state['rw_index']++;
				$state['rw_offset'] = 0;
			}
			$this->save_state( $dir, $state );
		}

		$this->save_state( $dir, $state );
	}

	private function table_meta( $safe ) {
		global $wpdb;
		$pk   = '';
		$keys = $wpdb->get_results( "SHOW KEYS FROM `{$safe}` WHERE Key_name = 'PRIMARY'", ARRAY_A );
		if ( is_array( $keys ) && 1 === count( $keys ) && isset( $keys[0]['Column_name'] ) ) {
			$pk = $keys[0]['Column_name'];
		}
		$cols    = array();
		$columns = $wpdb->get_results( "SHOW COLUMNS FROM `{$safe}`", ARRAY_A );
		if ( is_array( $columns ) ) {
			foreach ( $columns as $col ) {
				$type = isset( $col['Type'] ) ? strtolower( $col['Type'] ) : '';
				if ( preg_match( '/(char|text|enum|set)/', $type ) && ! preg_match( '/binary|blob/', $type ) ) {
					$cols[] = $col['Field'];
				}
			}
		}
		return array( 'pk' => $pk, 'cols' => $cols );
	}

	private function domain_map( $source_host, $target_host ) {
		$source = strtolower( trim( (string) $source_host ) );
		$target = strtolower( trim( (string) $target_host ) );
		if ( '' === $source || '' === $target ) {
			return array();
		}
		$src_bare = preg_replace( '/^www\./', '', $source );
		$src_www  = 'www.' . $src_bare;
		$tgt_bare = preg_replace( '/^www\./', '', $target );

		// Restoring onto the same host (either the bare or www form): nothing to do.
		if ( $target === $src_bare || $target === $src_www ) {
			$map = array();
		} elseif ( $this->root_domain( $src_bare ) === $this->root_domain( $tgt_bare ) ) {
			// Same root domain (subdomain clone): both forms map to the target host.
			$map = array( $src_www => $target, $src_bare => $target );
		} else {
			// Different domain entirely: preserve the www-ness of each URL.
			$map = array( $src_www => 'www.' . $tgt_bare, $src_bare => $tgt_bare );
		}

		// Legacy: archives from older builds stored a placeholder host.
		$map[ WPCL_PLACEHOLDER ] = $target;

		foreach ( $map as $from => $to ) {
			if ( '' === $from || $from === $to ) {
				unset( $map[ $from ] );
			}
		}
		return $map;
	}

	private function root_domain( $host ) {
		$parts = explode( '.', $host );
		$n     = count( $parts );
		if ( $n <= 2 ) {
			return $host;
		}
		return $parts[ $n - 2 ] . '.' . $parts[ $n - 1 ];
	}

	private function maybe_hit( $value, array $map ) {
		foreach ( $map as $from => $to ) {
			if ( false !== strpos( $value, $from ) ) {
				return true;
			}
		}
		return false;
	}

	private function deep_replace( array $map, $value ) {
		if ( is_array( $value ) ) {
			$out = array();
			foreach ( $value as $k => $v ) {
				$out[ $k ] = $this->deep_replace( $map, $v );
			}
			return $out;
		}
		if ( is_string( $value ) && '' !== $value ) {
			if ( $this->is_serialized_str( $value ) ) {
				// Skip serialized objects: their classes aren't loaded under SHORTINIT.
				if ( false === strpos( $value, 'O:' ) ) {
					$un = @unserialize( $value );
					if ( false !== $un || 'b:0;' === $value ) {
						return serialize( $this->deep_replace( $map, $un ) );
					}
				}
				return $value;
			}
			return strtr( $value, $map );
		}
		return $value;
	}

	private function is_serialized_str( $data ) {
		if ( ! is_string( $data ) || strlen( $data ) < 4 ) {
			return false;
		}
		if ( 'N;' === $data ) {
			return true;
		}
		if ( ':' !== substr( $data, 1, 1 ) ) {
			return false;
		}
		return (bool) preg_match( '/^[aOsbid]:/', $data );
	}

	private function drop_prefix_tables() {
		global $wpdb;
		// Built without prepare(); remove_placeholder_escape() undoes the hash that
		// _real_escape() would otherwise leave on the % wildcard (matching no tables).
		$like   = $wpdb->remove_placeholder_escape( $wpdb->_real_escape( $wpdb->esc_like( $wpdb->prefix ) . '%' ) );
		$tables = $wpdb->get_col( "SHOW TABLES LIKE '{$like}'" );
		if ( ! $tables ) {
			return;
		}
		$wpdb->query( 'SET FOREIGN_KEY_CHECKS=0' );
		foreach ( $tables as $table ) {
			$wpdb->query( 'DROP TABLE IF EXISTS `' . str_replace( '`', '', $table ) . '`' );
		}
		$wpdb->query( 'SET FOREIGN_KEY_CHECKS=1' );
	}

	private function step_purge( $dir, array &$state, $deadline ) {
		$list    = $dir . '/purge.list';
		$abspath = rtrim( str_replace( '\\', '/', ABSPATH ), '/' ) . '/';

		if ( ! is_file( $list ) ) {
			$this->build_purge_list( $dir, $list, $abspath );
			$state['purge_offset'] = 0;
			$state['purge_bytes']  = (int) @filesize( $list );
			$this->save_state( $dir, $state );
		}

		$fh = fopen( $list, 'rb' );
		if ( ! $fh ) {
			$state['phase'] = 'done';
			$this->save_state( $dir, $state );
			return;
		}
		fseek( $fh, (int) $state['purge_offset'] );

		$count = 0;
		while ( microtime( true ) < $deadline && $count < self::FILE_COUNT_CAP ) {
			$line = fgets( $fh );
			if ( false === $line ) {
				$this->purge_empty_dirs();
				$state['phase'] = 'done';
				break;
			}
			$state['purge_offset'] = ftell( $fh );
			$rel = trim( $line );
			if ( '' !== $rel ) {
				@unlink( $abspath . $rel );
			}
			$count++;
		}
		fclose( $fh );
		$this->save_state( $dir, $state );
	}

	private function build_purge_list( $dir, $list_path, $abspath ) {
		$zip = new ZipArchive();
		if ( true !== $zip->open( $dir . '/archive.wpcl' ) ) {
			@file_put_contents( $list_path, '' );
			return;
		}
		$out  = fopen( $list_path, 'wb' );
		$root = rtrim( $abspath, '/' ) . '/wp-content';
		if ( $out && is_dir( $root ) ) {
			try {
				$it = new RecursiveIteratorIterator(
					new RecursiveDirectoryIterator( $root, FilesystemIterator::SKIP_DOTS ),
					RecursiveIteratorIterator::LEAVES_ONLY,
					RecursiveIteratorIterator::CATCH_GET_CHILD
				);
				foreach ( $it as $file ) {
					if ( ! $file->isFile() ) {
						continue;
					}
					$rel = ltrim( substr( str_replace( '\\', '/', $file->getPathname() ), strlen( $abspath ) ), '/' );
					if ( '' === $rel || $this->purge_protected( $rel ) ) {
						continue;
					}
					if ( false === $zip->locateName( WPCL_FILES_PREFIX . $rel ) ) {
						fwrite( $out, $rel . "\n" );
					}
				}
			} catch ( Exception $e ) {
				unset( $e );
			}
		}
		if ( $out ) {
			fclose( $out );
		}
		$zip->close();
	}

	private function purge_empty_dirs() {
		$root = rtrim( str_replace( '\\', '/', WP_CONTENT_DIR ), '/' );
		if ( ! is_dir( $root ) ) {
			return;
		}
		$abspath = rtrim( str_replace( '\\', '/', ABSPATH ), '/' ) . '/';
		try {
			$it = new RecursiveIteratorIterator(
				new RecursiveDirectoryIterator( $root, FilesystemIterator::SKIP_DOTS ),
				RecursiveIteratorIterator::CHILD_FIRST
			);
			foreach ( $it as $item ) {
				if ( ! $item->isDir() ) {
					continue;
				}
				$rel = ltrim( substr( str_replace( '\\', '/', $item->getPathname() ), strlen( $abspath ) ), '/' );
				if ( '' === $rel || $this->purge_protected( $rel ) ) {
					continue;
				}
				@rmdir( $item->getPathname() );
			}
		} catch ( Exception $e ) {
			unset( $e );
		}
	}

	private function purge_protected( $rel ) {
		if ( 0 !== strpos( $rel, 'wp-content/' ) ) {
			return true;
		}
		if ( false !== strpos( $rel, 'wp-cloner-import-tmp/' ) || false !== strpos( $rel, 'wp-cloner-tmp/' ) ) {
			return true;
		}
		if ( false !== strpos( $rel, 'uploads/wp-cloner' ) || false !== strpos( $rel, 'mu-plugins/wp-cloner-' ) ) {
			return true;
		}
		$self = $this->self_rel();
		if ( '' !== $self && 0 === strpos( $rel, $self . '/' ) ) {
			return true;
		}
		return false;
	}

	private function self_rel() {
		$plugin  = str_replace( '\\', '/', dirname( __DIR__ ) );
		$abspath = rtrim( str_replace( '\\', '/', ABSPATH ), '/' ) . '/';
		if ( 0 === strpos( $plugin, $abspath ) ) {
			return rtrim( substr( $plugin, strlen( $abspath ) ), '/' );
		}
		return '';
	}

	private function progress( array $state ) {
		if ( 'done' === $state['phase'] ) {
			return 100;
		}
		if ( 'sql' === $state['phase'] ) {
			$size = max( 1, (int) $state['sql_size'] );
			return min( 35, (int) floor( $state['sql_offset'] / $size * 35 ) );
		}
		if ( 'rewrite' === $state['phase'] ) {
			$rt = max( 1, count( isset( $state['rw_tables'] ) ? $state['rw_tables'] : array() ) );
			return min( 45, 35 + (int) floor( ( isset( $state['rw_index'] ) ? (int) $state['rw_index'] : 0 ) / $rt * 10 ) );
		}
		if ( 'purge' === $state['phase'] ) {
			$pb = max( 1, (int) ( isset( $state['purge_bytes'] ) ? $state['purge_bytes'] : 0 ) );
			return min( 98, 90 + (int) floor( ( isset( $state['purge_offset'] ) ? (int) $state['purge_offset'] : 0 ) / $pb * 8 ) );
		}
		$total = max( 1, (int) $state['files_total'] );
		return min( 90, 45 + (int) floor( $state['files_done'] / $total * 45 ) );
	}

	private function lock_file() {
		return $this->jobs_base() . '/.lock';
	}

	private function mu_plugin_file() {
		return WP_CONTENT_DIR . '/mu-plugins/wp-cloner-lock.php';
	}

	private function engage_lock( $import_path ) {
		@file_put_contents( $this->lock_file(), (string) $import_path );
		$this->write_maintenance();
		$mu = WP_CONTENT_DIR . '/mu-plugins';
		if ( ! is_dir( $mu ) && ! @mkdir( $mu, 0755, true ) && ! is_dir( $mu ) ) {
			return;
		}
		@file_put_contents( $this->mu_plugin_file(), $this->lock_plugin_source() );
	}

	private function release_lock() {
		@unlink( $this->lock_file() );
		@unlink( $this->mu_plugin_file() );
		@unlink( ABSPATH . '.maintenance' );
		@unlink( WP_CONTENT_DIR . '/maintenance.php' );
	}

	// WordPress checks .maintenance before its "is installed" test, so this keeps
	// a maintenance/redirect page up while wp_options is being rebuilt (otherwise
	// a mid-import request shows the install wizard). Refreshed each step; the
	// timestamp auto-expires after 10 minutes if a run is abandoned.
	private function write_maintenance() {
		@file_put_contents( ABSPATH . '.maintenance', '<?php $upgrading = ' . time() . ';' );
		@file_put_contents( WP_CONTENT_DIR . '/maintenance.php', $this->maintenance_source() );
	}

	private function maintenance_source() {
		return <<<'PHP'
<?php
/* WP Cloner: shown while an import rebuilds this site; redirects to the import page. Auto-removed. */
if ( ! headers_sent() ) {
	header( 'Cache-Control: no-cache, no-store, must-revalidate, max-age=0' );
	header( 'Pragma: no-cache' );
}
$wpcl_lock   = WP_CONTENT_DIR . '/wp-cloner-import-tmp/.lock';
$wpcl_path   = is_readable( $wpcl_lock ) ? trim( (string) file_get_contents( $wpcl_lock ) ) : '';
$wpcl_scheme = ( ! empty( $_SERVER['HTTPS'] ) && 'off' !== $_SERVER['HTTPS'] ) ? 'https' : 'http';
$wpcl_host   = isset( $_SERVER['HTTP_HOST'] ) ? preg_replace( '/[^a-zA-Z0-9.\-:]/', '', $_SERVER['HTTP_HOST'] ) : '';
if ( '' !== $wpcl_path && '' !== $wpcl_host && ! headers_sent() ) {
	header( 'Location: ' . $wpcl_scheme . '://' . $wpcl_host . $wpcl_path, true, 302 );
	exit;
}
http_response_code( 503 );
header( 'Retry-After: 120' );
header( 'Content-Type: text/html; charset=utf-8' );
echo '<!doctype html><meta charset="utf-8"><title>Please Stand By</title><body style="font-family:-apple-system,BlinkMacSystemFont,Segoe UI,Roboto,sans-serif;text-align:center;padding:14% 20px;color:#1d2327"><h1 style="font-size:22px">Please Stand By</h1><p style="color:#646970">This site is being updated. Please check back in a few minutes.</p></body>';
exit;
PHP;
	}

	private function lock_plugin_source() {
		return <<<'PHP'
<?php
/* WP Cloner: redirects the whole site to the import page while an import is running. Auto-removed on success. */
if ( defined( 'WP_INSTALLING' ) && WP_INSTALLING ) {
	return;
}
$wpcl_lock = WP_CONTENT_DIR . '/wp-cloner-import-tmp/.lock';
if ( ! is_readable( $wpcl_lock ) ) {
	return;
}
$wpcl_path = trim( (string) file_get_contents( $wpcl_lock ) );
if ( '' === $wpcl_path ) {
	return;
}
$wpcl_here = isset( $_SERVER['REQUEST_URI'] ) ? strtok( $_SERVER['REQUEST_URI'], '?' ) : '';
if ( $wpcl_here === $wpcl_path ) {
	return;
}
$wpcl_scheme = ( ! empty( $_SERVER['HTTPS'] ) && 'off' !== $_SERVER['HTTPS'] ) ? 'https' : 'http';
$wpcl_host = isset( $_SERVER['HTTP_HOST'] ) ? preg_replace( '/[^a-zA-Z0-9.\-:]/', '', $_SERVER['HTTP_HOST'] ) : '';
if ( ! headers_sent() && '' !== $wpcl_host ) {
	header( 'Cache-Control: no-cache, no-store, must-revalidate, max-age=0' );
	header( 'Pragma: no-cache' );
	header( 'Location: ' . $wpcl_scheme . '://' . $wpcl_host . $wpcl_path, true, 302 );
}
exit;
PHP;
	}

	private function resolve_admin_url( $target_host ) {
		global $wpdb;
		$siteurl = $wpdb->get_var( "SELECT option_value FROM {$wpdb->options} WHERE option_name = 'siteurl' LIMIT 1" );
		if ( $siteurl ) {
			return rtrim( $siteurl, '/' ) . '/wp-admin/';
		}
		$scheme = ( ! empty( $_SERVER['HTTPS'] ) && 'off' !== $_SERVER['HTTPS'] ) ? 'https' : 'http';
		return $scheme . '://' . $target_host . '/wp-admin/';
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
		file_put_contents( $this->state_path( $dir ), json_encode( $state ) );
	}

	private function gc_old_jobs( $base ) {
		foreach ( (array) glob( $base . '/*', GLOB_ONLYDIR ) as $old ) {
			$state = $this->load_state( $old );
			$when  = ( $state && isset( $state['created'] ) ) ? (int) $state['created'] : (int) @filemtime( $old );
			if ( $when && ( time() - $when ) > self::JOB_TTL ) {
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

	private function short( $text ) {
		$text = (string) $text;
		return strlen( $text ) > 300 ? substr( $text, 0, 300 ) . '…' : $text;
	}
}
