<?php
/**
 * Standalone WP Cloner import endpoint. Boots WordPress with SHORTINIT (only
 * $wpdb and path constants) with its own minimal UI, then loads the database
 * and extracts files on-disk in resumable batches behind a site-wide lock.
 *
 * @package WP_Cloner
 */

define( 'SHORTINIT', true );
define( 'WPCL_STANDALONE', true );
define( 'WP_INSTALLING', true );

$wpcl_wp_load = dirname( __DIR__, 3 ) . '/wp-load.php';
if ( ! file_exists( $wpcl_wp_load ) ) {
	$wpcl_dir = __DIR__;
	for ( $i = 0; $i < 8; $i++ ) {
		$wpcl_dir = dirname( $wpcl_dir );
		if ( file_exists( $wpcl_dir . '/wp-load.php' ) ) {
			$wpcl_wp_load = $wpcl_dir . '/wp-load.php';
			break;
		}
	}
}
if ( ! file_exists( $wpcl_wp_load ) ) {
	http_response_code( 500 );
	exit( 'WP Cloner: could not locate wp-load.php.' );
}
require $wpcl_wp_load;

require_once __DIR__ . '/includes/constants.php';
require_once __DIR__ . '/includes/class-importer.php';

global $wpdb;

function wpcl_target_host() {
	$host = isset( $_SERVER['HTTP_HOST'] ) ? (string) $_SERVER['HTTP_HOST'] : '';
	return preg_replace( '/[^a-zA-Z0-9.\-:]/', '', $host );
}

function wpcl_json( $data, $status = 200 ) {
	// Drop any buffered notice output so it can't corrupt the JSON reply.
	while ( ob_get_level() > 0 ) {
		ob_end_clean();
	}
	if ( ! headers_sent() ) {
		http_response_code( $status );
		header( 'Content-Type: application/json; charset=utf-8' );
	}
	echo json_encode( $data );
	exit;
}

function wpcl_bytes_from_ini( $val ) {
	$val = trim( (string) $val );
	if ( '' === $val ) {
		return 0;
	}
	$unit = strtolower( substr( $val, -1 ) );
	$num  = (float) $val;
	switch ( $unit ) {
		case 'g':
			$num *= 1024;
			// no break.
		case 'm':
			$num *= 1024;
			// no break.
		case 'k':
			$num *= 1024;
	}
	return (int) $num;
}

function wpcl_format_bytes( $bytes ) {
	$bytes = (float) $bytes;
	$units = array( 'B', 'KB', 'MB', 'GB', 'TB' );
	$i     = 0;
	while ( $bytes >= 1024 && $i < count( $units ) - 1 ) {
		$bytes /= 1024;
		$i++;
	}
	return round( $bytes, ( $i > 1 ? 1 : 0 ) ) . ' ' . $units[ $i ];
}

/**
 * Resolve this site's uploads directory without full WordPress (SHORTINIT).
 */
function wpcl_uploads_dir() {
	if ( defined( 'UPLOADS' ) && UPLOADS ) {
		return rtrim( str_replace( '\\', '/', ABSPATH ), '/' ) . '/' . trim( UPLOADS, '/' );
	}
	global $wpdb;
	$path = trim( (string) $wpdb->get_var( "SELECT option_value FROM {$wpdb->options} WHERE option_name = 'upload_path' LIMIT 1" ) );
	if ( '' !== $path ) {
		$path = str_replace( '\\', '/', $path );
		if ( '/' === $path[0] || preg_match( '#^[A-Za-z]:/#', $path ) ) {
			return rtrim( $path, '/' );
		}
		return rtrim( str_replace( '\\', '/', ABSPATH ), '/' ) . '/' . trim( $path, '/' );
	}
	return rtrim( str_replace( '\\', '/', WP_CONTENT_DIR ), '/' ) . '/uploads';
}

/**
 * Directories scanned for importable .wpcl files: the dedicated exports folder
 * first, then the uploads root as a convenience.
 */
function wpcl_export_dirs() {
	$uploads = wpcl_uploads_dir();
	$out     = array();
	foreach ( array( $uploads . '/wp-cloner', $uploads ) as $dir ) {
		$dir = rtrim( $dir, '/' );
		if ( ! in_array( $dir, $out, true ) ) {
			$out[] = $dir;
		}
	}
	return $out;
}

function wpcl_list_server_exports() {
	$seen  = array();
	$files = array();
	foreach ( wpcl_export_dirs() as $dir ) {
		foreach ( (array) glob( $dir . '/*.wpcl' ) as $path ) {
			$name = basename( $path );
			if ( ! is_file( $path ) || isset( $seen[ $name ] ) ) {
				continue;
			}
			$seen[ $name ] = true;
			$files[]       = array(
				'name'  => $name,
				'size'  => (int) @filesize( $path ),
				'mtime' => (int) @filemtime( $path ),
				'dir'   => $dir,
			);
		}
	}
	usort(
		$files,
		function ( $a, $b ) {
			return $b['mtime'] <=> $a['mtime'];
		}
	);
	return $files;
}

function wpcl_find_server_export( $name ) {
	$name = basename( (string) $name );
	if ( '' === $name || '.wpcl' !== strtolower( substr( $name, -5 ) ) ) {
		return null;
	}
	foreach ( wpcl_list_server_exports() as $file ) {
		if ( $file['name'] === $name ) {
			return $file['dir'] . '/' . $name;
		}
	}
	return null;
}

$wpcl_stored_token = $wpdb->get_var( "SELECT option_value FROM {$wpdb->options} WHERE option_name = 'wpcl_import_token' LIMIT 1" );
$wpcl_host         = wpcl_target_host();
$wpcl_importer     = new WPCL_Importer();
$wpcl_action       = isset( $_POST['wpcl_action'] ) ? $_POST['wpcl_action'] : '';
$wpcl_is_post      = ( 'POST' === ( $_SERVER['REQUEST_METHOD'] ?? '' ) );

// The Access Key gates this page; a matching cookie unlocks it.
$wpcl_unlocked    = ( $wpcl_stored_token && isset( $_COOKIE['wpcl_access'] ) && hash_equals( (string) $wpcl_stored_token, (string) $_COOKIE['wpcl_access'] ) );
$wpcl_login_error = '';
$wpcl_json_action = in_array( $wpcl_action, array( 'upload', 'serverfile', 'step', 'discard' ), true );

// A browser that started an in-progress import stays authorised by its per-job
// secret cookie, even after the import overwrites the Access Key in the database.
if ( ! $wpcl_unlocked && isset( $_COOKIE['wpcl_import'] ) && preg_match( '/^([a-f0-9]{16,})\.([a-f0-9]+)$/', (string) $_COOKIE['wpcl_import'], $wpcl_cm ) ) {
	$wpcl_unlocked = $wpcl_importer->verify( $wpcl_cm[1], $wpcl_cm[2] );
}

if ( $wpcl_is_post && ( $wpcl_json_action || ( empty( $_POST ) && empty( $_FILES ) ) ) ) {
	// Buffer output and convert fatals to JSON so replies stay parseable.
	ob_start();
	register_shutdown_function(
		function () {
			$err = error_get_last();
			if ( ! $err || ! in_array( $err['type'], array( E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR ), true ) ) {
				return;
			}
			while ( ob_get_level() > 0 ) {
				ob_end_clean();
			}
			if ( ! headers_sent() ) {
				http_response_code( 500 );
				header( 'Content-Type: application/json; charset=utf-8' );
			}
			echo json_encode(
				array(
					'success' => false,
					'message' => 'The server hit a fatal error (' . preg_replace( '/\s+/', ' ', (string) $err['message'] ) . '). The archive may be too large for this host\'s memory or time limits.',
				)
			);
		}
	);

	// An over-limit upload arrives with empty $_POST/$_FILES; report as JSON.
	if ( empty( $_POST ) && empty( $_FILES ) ) {
		$wpcl_len = isset( $_SERVER['CONTENT_LENGTH'] ) ? (int) $_SERVER['CONTENT_LENGTH'] : 0;
		if ( $wpcl_len > 0 ) {
			$wpcl_max = wpcl_bytes_from_ini( ini_get( 'post_max_size' ) );
			if ( $wpcl_max > 0 && $wpcl_len > $wpcl_max ) {
				wpcl_json(
					array(
						'success' => false,
						'message' => 'The archive (' . wpcl_format_bytes( $wpcl_len ) . ') is larger than this server allows for a single upload (post_max_size is ' . wpcl_format_bytes( $wpcl_max ) . '). Raise post_max_size and upload_max_filesize in php.ini (or ask your host), then try again.',
					),
					413
				);
			}
			wpcl_json(
				array(
					'success' => false,
					'message' => 'The upload did not reach the server intact — it may have exceeded a server upload limit or the connection dropped. Check post_max_size / upload_max_filesize and try again.',
				),
				400
			);
		}
	}
}

// Login: verify the Access Key, set the unlock cookie, render unlocked.
if ( $wpcl_is_post && 'login' === $wpcl_action ) {
	$submitted = isset( $_POST['wpcl_token'] ) ? (string) $_POST['wpcl_token'] : '';
	if ( $wpcl_stored_token && hash_equals( (string) $wpcl_stored_token, $submitted ) ) {
		$wpcl_secure = ( ! empty( $_SERVER['HTTPS'] ) && 'off' !== $_SERVER['HTTPS'] );
		setcookie( 'wpcl_access', (string) $wpcl_stored_token, time() + 86400, '/', '', $wpcl_secure, true );
		$_COOKIE['wpcl_access'] = (string) $wpcl_stored_token;
		$wpcl_unlocked          = true;
	} else {
		$wpcl_login_error = 'Incorrect Access Key. Please try again.';
	}
}

if ( $wpcl_is_post && $wpcl_json_action ) {

	// Starting an import needs the Access Key; step/discard then continue with
	// the per-job secret, since the import replaces the Access Key in the DB.
	if ( in_array( $wpcl_action, array( 'upload', 'serverfile' ), true ) && ! $wpcl_unlocked ) {
		wpcl_json( array( 'success' => false, 'message' => 'Your access session has expired. Reload this page and enter your Access Key again.' ), 403 );
	}

	if ( 'upload' === $wpcl_action ) {
		if ( ! isset( $_FILES['wpcl_file'] ) || ! is_uploaded_file( $_FILES['wpcl_file']['tmp_name'] ?? '' ) ) {
			wpcl_json( array( 'success' => false, 'message' => 'No archive was uploaded, or it exceeded the server upload limit.' ), 400 );
		}
		if ( UPLOAD_ERR_OK !== (int) $_FILES['wpcl_file']['error'] ) {
			wpcl_json( array( 'success' => false, 'message' => 'The upload failed (error code ' . (int) $_FILES['wpcl_file']['error'] . ').' ), 400 );
		}
		if ( '.wpcl' !== strtolower( substr( (string) $_FILES['wpcl_file']['name'], -5 ) ) ) {
			wpcl_json( array( 'success' => false, 'message' => 'Please upload a .wpcl file.' ), 400 );
		}
		$wpcl_path = isset( $_SERVER['REQUEST_URI'] ) ? strtok( (string) $_SERVER['REQUEST_URI'], '?' ) : '';
		$wpcl_mode = ( isset( $_POST['wpcl_mode'] ) && 'newest' === $_POST['wpcl_mode'] ) ? 'newest' : 'replace';
		try {
			$result = $wpcl_importer->receive_upload( $_FILES['wpcl_file']['tmp_name'], $wpcl_host, $wpcl_path, $wpcl_mode, ! empty( $_POST['wpcl_full_replace'] ) );
			setcookie( 'wpcl_import', $result['job'] . '.' . $result['secret'], time() + WPCL_Importer::JOB_TTL, '/' );
			wpcl_json( array( 'success' => true, 'job' => $result['job'], 'secret' => $result['secret'], 'files_total' => $result['files_total'] ) );
		} catch ( Throwable $e ) {
			wpcl_json( array( 'success' => false, 'message' => $e->getMessage() ), 500 );
		}
	}

	if ( 'serverfile' === $wpcl_action ) {
		$chosen = isset( $_POST['wpcl_server_file'] ) ? (string) $_POST['wpcl_server_file'] : '';
		$abs    = wpcl_find_server_export( $chosen );
		if ( ! $abs ) {
			wpcl_json( array( 'success' => false, 'message' => 'That file was not found in this server’s WP Cloner exports folder.' ), 400 );
		}
		$wpcl_path = isset( $_SERVER['REQUEST_URI'] ) ? strtok( (string) $_SERVER['REQUEST_URI'], '?' ) : '';
		$wpcl_mode = ( isset( $_POST['wpcl_mode'] ) && 'newest' === $_POST['wpcl_mode'] ) ? 'newest' : 'replace';
		try {
			$result = $wpcl_importer->receive_server_file( $abs, $wpcl_host, $wpcl_path, $wpcl_mode, ! empty( $_POST['wpcl_full_replace'] ) );
			setcookie( 'wpcl_import', $result['job'] . '.' . $result['secret'], time() + WPCL_Importer::JOB_TTL, '/' );
			wpcl_json( array( 'success' => true, 'job' => $result['job'], 'secret' => $result['secret'], 'files_total' => $result['files_total'] ) );
		} catch ( Throwable $e ) {
			wpcl_json( array( 'success' => false, 'message' => $e->getMessage() ), 500 );
		}
	}

	$job    = isset( $_POST['job'] ) ? (string) $_POST['job'] : '';
	$secret = isset( $_POST['secret'] ) ? (string) $_POST['secret'] : '';
	if ( ! preg_match( '/^[a-f0-9]{16,}$/', $job ) || ! $wpcl_importer->verify( $job, $secret ) ) {
		wpcl_json( array( 'success' => false, 'message' => 'This import session is no longer valid. Please upload the file again.' ), 403 );
	}

	if ( 'step' === $wpcl_action ) {
		try {
			$res            = $wpcl_importer->step( $job, ! empty( $_POST['resume'] ) );
			$res['success'] = true;
			wpcl_json( $res );
		} catch ( Throwable $e ) {
			wpcl_json( array( 'success' => false, 'message' => $e->getMessage() ), 500 );
		}
	}

	if ( 'discard' === $wpcl_action ) {
		$wpcl_importer->discard( $job );
		wpcl_json( array( 'success' => true ) );
	}
}

$wpcl_has_token    = ! empty( $wpcl_stored_token );
// Called on every page load: when no import is active it releases a stale lock
// and clears the maintenance files (import.php itself is maintenance-exempt).
$wpcl_active       = $wpcl_importer->find_active_job();
$wpcl_server_files = array();
$wpcl_exports_hint = '';
$wpcl_upload_limit = 0;
$wpcl_preselect    = '';

if ( $wpcl_unlocked ) {
	$wpcl_server_files = wpcl_list_server_exports();
	if ( isset( $_POST['wpcl_preselect'] ) && wpcl_find_server_export( basename( (string) $_POST['wpcl_preselect'] ) ) ) {
		$wpcl_preselect = basename( (string) $_POST['wpcl_preselect'] );
	}
	$wpcl_exports_hint = str_replace( rtrim( str_replace( '\\', '/', ABSPATH ), '/' ) . '/', '', wpcl_uploads_dir() . '/wp-cloner' );

	$wpcl_u     = wpcl_bytes_from_ini( ini_get( 'upload_max_filesize' ) );
	$wpcl_p     = wpcl_bytes_from_ini( ini_get( 'post_max_size' ) );
	$wpcl_cands = array();
	if ( $wpcl_u > 0 ) {
		$wpcl_cands[] = $wpcl_u;
	}
	if ( $wpcl_p > 0 ) {
		$wpcl_cands[] = $wpcl_p;
	}
	$wpcl_upload_limit = $wpcl_cands ? min( $wpcl_cands ) : 0;
}

header( 'Content-Type: text/html; charset=utf-8' );
?>
<!doctype html>
<html lang="en">
<head>
<meta charset="utf-8" />
<meta name="viewport" content="width=device-width, initial-scale=1" />
<meta name="robots" content="noindex, nofollow" />
<title><?php echo $wpcl_unlocked ? 'WP Cloner — Import' : 'Access Required'; ?></title>
<style>
	:root { color-scheme: light dark; }
	* { box-sizing: border-box; }
	body { margin: 0; font: 15px/1.55 -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, Helvetica, Arial, sans-serif; background: #f4f5f7; color: #1d2327; padding: 40px 16px; }
	.card { max-width: 640px; margin: 0 auto; background: #fff; border: 1px solid #dcdcde; border-radius: 10px; padding: 32px; box-shadow: 0 1px 3px rgba(0,0,0,.06); }
	h1 { margin: 0 0 4px; font-size: 22px; }
	.sub { margin: 0 0 24px; color: #646970; }
	.warning { background: #fcf0f1; border: 1px solid #d63638; color: #8a1f21; border-radius: 8px; padding: 14px 16px; margin: 0 0 24px; font-size: 14px; }
	.warning strong { display: block; margin-bottom: 4px; }
	.resume { background: #fff8e5; border: 1px solid #dba617; border-radius: 8px; padding: 16px; margin: 0 0 24px; font-size: 14px; }
	.resume h2 { margin: 0 0 6px; font-size: 16px; }
	.resume .actions { margin-top: 12px; display: flex; gap: 10px; flex-wrap: wrap; }
	label { display: block; font-weight: 600; margin: 18px 0 6px; }
	input[type=password], input[type=file], select { width: 100%; padding: 10px 12px; border: 1px solid #8c8f94; border-radius: 6px; font-size: 14px; background: #fff; color: #1d2327; }
	.hint { color: #646970; font-size: 13px; margin: 6px 0 0; }
	.hint code, .warning code { background: rgba(0,0,0,.06); padding: 1px 5px; border-radius: 4px; font-size: 12px; }
	[hidden] { display: none !important; }
	.modes { display: flex; flex-direction: column; gap: 8px; margin-top: 6px; }
	.mode { display: flex; align-items: flex-start; gap: 8px; font-weight: 400; margin: 0; cursor: pointer; }
	.mode input { margin-top: 3px; }
	.mode span { font-size: 14px; }
	.mode-note { margin-top: 12px; border-radius: 8px; padding: 12px 14px; font-size: 13px; }
	.mode-note.warn { background: #fcf0f1; border: 1px solid #d63638; color: #8a1f21; }
	.mode-note.info { background: #eef4fb; border: 1px solid #2271b1; color: #14496f; }
	.source-cols { display: flex; gap: 14px; margin-top: 6px; align-items: stretch; }
	.source-col { flex: 1 1 0; min-width: 0; border: 2px solid #dcdcde; border-radius: 8px; padding: 14px; cursor: pointer; transition: border-color .15s, background .15s; }
	.source-col.is-active { border-color: #2271b1; background: #f3f8fc; }
	.source-col.is-disabled { opacity: .55; cursor: not-allowed; }
	.source-col-head { display: flex; align-items: center; gap: 8px; font-weight: 600; margin: 0 0 10px; cursor: pointer; }
	.source-col-head input { margin: 0; width: auto; }
	.source-col .hint { margin-top: 8px; }
	@media (max-width: 560px) { .source-cols { flex-direction: column; } }
	.full-replace { margin-top: 12px; border: 1px solid #d63638; background: #fcf0f1; border-radius: 8px; padding: 12px 14px; }
	.fr-check { display: flex; align-items: center; gap: 8px; margin: 0; font-weight: 400; cursor: pointer; }
	.fr-check input { margin: 0; width: auto; }
	.fr-note { margin: 8px 0 0; font-size: 13px; color: #8a1f21; }
	@media (prefers-color-scheme: dark) { .full-replace { background: #3a1a1c; border-color: #d63638; } .fr-note { color: #f3b7b8; } }
	.accesskey { background: #f6f7f7; border: 1px solid #dcdcde; border-radius: 8px; padding: 14px 16px; margin: 0 0 24px; }
	.accesskey-row { display: flex; align-items: center; gap: 12px; }
	.accesskey-val { flex: 1; min-width: 0; }
	.accesskey-label { display: block; font-weight: 600; font-size: 13px; margin-bottom: 4px; }
	.accesskey code { display: block; overflow-x: auto; white-space: nowrap; font-size: 12px; padding: 2px 0; }
	.accesskey .ghost { margin: 0; flex: 0 0 auto; padding: 8px 14px; }
	.accesskey .hint { margin-top: 10px; }
	button { margin-top: 24px; padding: 12px 18px; font-size: 15px; font-weight: 600; color: #fff; background: #2271b1; border: 0; border-radius: 6px; cursor: pointer; }
	button.full { width: 100%; }
	button.ghost { margin: 0; background: #fff; color: #2271b1; border: 1px solid #2271b1; }
	button:hover { background: #135e96; }
	button.ghost:hover { background: #f0f6fc; }
	button:disabled { background: #a7aaad; cursor: not-allowed; }
	.stage { display: none; margin-top: 8px; text-align: center; }
	.ring { position: relative; width: 150px; height: 150px; margin: 8px auto 0; }
	.ring svg { width: 150px; height: 150px; transform: rotate(-90deg); }
	.ring-bg { fill: none; stroke: #e2e4e7; stroke-width: 10; }
	.ring-fg { fill: none; stroke: #2271b1; stroke-width: 10; stroke-linecap: round; transition: stroke-dashoffset .35s ease; }
	.ring-pct { position: absolute; inset: 0; display: flex; align-items: center; justify-content: center; font-size: 28px; font-weight: 700; }
	.stage-title { font-size: 20px; font-weight: 600; margin-top: 14px; }
	.dots { display: inline-block; }
	.dots span { opacity: 0; animation: dot 1.4s infinite; }
	.dots span:nth-child(2) { animation-delay: .2s; }
	.dots span:nth-child(3) { animation-delay: .4s; }
	@keyframes dot { 0%,60%,100% { opacity: 0; } 30% { opacity: 1; } }
	.stage-sub { color: #646970; font-size: 14px; margin-top: 8px; }
	.result { display: none; margin-top: 24px; }
	.result .banner { background: #edfaef; border: 1px solid #46b450; color: #1a4d2e; border-radius: 8px; padding: 16px; margin-bottom: 14px; }
	.result .banner.err { background: #fcf0f1; border-color: #d63638; color: #8a1f21; }
	.countdown { font-weight: 600; }
	a { color: #2271b1; }
	.disabled-note { background: #fff8e5; border: 1px solid #dba617; border-radius: 8px; padding: 14px 16px; margin-bottom: 20px; font-size: 14px; }
	@media (prefers-color-scheme: dark) {
		body { background: #101418; color: #e6e8eb; }
		.card { background: #1a1f25; border-color: #333a42; }
		.sub, .hint, .stage-sub { color: #a7adb5; }
		input[type=password], input[type=file], select { background: #0f1317; border-color: #444b54; color: #e6e8eb; }
		.ring-bg { stroke: #333a42; }
		.ring-pct { color: #e6e8eb; }
		.mode span { color: #e6e8eb; }
		.mode-note.warn { background: #3a1a1c; border-color: #d63638; color: #f3b7b8; }
		.mode-note.info { background: #16283a; border-color: #2271b1; color: #bcd7f2; }
		.source-col { border-color: #444b54; }
		.source-col.is-active { border-color: #2271b1; background: #16283a; }
		.accesskey { background: #0f1317; border-color: #333a42; }
	}
</style>
</head>
<body>
<div class="card">
<?php if ( ! $wpcl_unlocked ) : ?>
	<h1>Access Required</h1>
	<p class="sub">Please enter your Access Key to continue.</p>
	<?php if ( $wpcl_login_error ) : ?>
		<div class="warning"><?php echo htmlspecialchars( $wpcl_login_error, ENT_QUOTES ); ?></div>
	<?php endif; ?>
	<?php if ( ! $wpcl_has_token ) : ?>
		<p class="hint">Access is not configured on this site yet.</p>
	<?php endif; ?>
	<form method="post" action="" autocomplete="off">
		<input type="hidden" name="wpcl_action" value="login" />
		<label for="wpcl_key">Access Key</label>
		<input type="password" id="wpcl_key" name="wpcl_token" placeholder="Enter your Access Key" autofocus required />
		<button type="submit" class="full">Continue</button>
	</form>
<?php else : ?>
	<h1>WP Cloner — Import</h1>
	<p class="sub">Restore a <code>.wpcl</code> archive onto this site (<?php echo htmlspecialchars( $wpcl_host, ENT_QUOTES ); ?>).</p>

	<div class="warning">
		<strong>This is irreversible.</strong>
		Importing overwrites this site's database and files with the contents of the archive. While it runs the whole site is locked — every page redirects back here — until the import finishes. Do not navigate away or close this tab once the import starts.
	</div>

	<div class="accesskey">
		<div class="accesskey-row">
			<div class="accesskey-val"><span class="accesskey-label">Your Access Key</span><code id="wpcl-access-key"><?php echo htmlspecialchars( $wpcl_stored_token, ENT_QUOTES ); ?></code></div>
			<button type="button" class="ghost" id="wpcl-copy-key">Copy</button>
		</div>
		<p class="hint">Be sure to copy your Access Key in case you close this tab and need to return to check on the import — or if your connection is disrupted. You can re-enter it here from any browser to resume or cancel the import.</p>
	</div>

	<?php if ( $wpcl_active ) : ?>
		<div class="resume" id="wpcl-resume" data-job="<?php echo htmlspecialchars( $wpcl_active['job'], ENT_QUOTES ); ?>" data-secret="<?php echo htmlspecialchars( isset( $wpcl_active['secret'] ) ? $wpcl_active['secret'] : '', ENT_QUOTES ); ?>" data-progress="<?php echo (int) $wpcl_active['progress']; ?>">
			<h2>An import is in progress or was interrupted (<?php echo (int) $wpcl_active['progress']; ?>%).</h2>
			<p>This site is locked and every page redirects here until the import finishes. Resume it from this browser, or simply upload the same file again below to re-run it safely from the start.</p>
			<div class="actions">
				<button type="button" class="ghost" id="wpcl-resume-btn">Resume import</button>
				<button type="button" class="ghost" id="wpcl-discard-btn">Discard &amp; unlock site</button>
			</div>
		</div>
	<?php endif; ?>

	<?php if ( ! $wpcl_has_token ) : ?>
		<div class="disabled-note">
			No import token was found. Activate <strong>WP Cloner</strong> on this site (Plugins screen), then copy the token from the <em>WP Cloner → Export</em> screen before importing.
		</div>
	<?php endif; ?>

	<form id="wpcl-form" autocomplete="off">
		<label>Import mode</label>
		<div class="modes">
			<label class="mode"><input type="radio" name="wpcl_mode" value="replace" checked /> <span><strong>Replace</strong> — overwrite this site with the import (faster)</span></label>
			<label class="mode"><input type="radio" name="wpcl_mode" value="newest" /> <span><strong>Keep newest</strong> — merge; keep whichever files are newer and your existing content</span></label>
		</div>
		<div class="mode-note" id="wpcl-mode-note"></div>
		<div class="full-replace" id="wpcl-full-replace-box" hidden>
			<label class="fr-check"><input type="checkbox" id="wpcl_full_replace" name="wpcl_full_replace" value="1" /> <strong>Full Replace</strong> — make this site an exact clone</label>
			<p class="fr-note"><strong>Destructive.</strong> Deletes everything on this site that is not in the archive — existing posts, pages, categories, users, comments, settings, media, plugins and themes are all removed — so the site becomes a true clone of the import. This cannot be undone.</p>
		</div>

		<label>Archive source</label>
		<div class="source-cols">
			<div class="source-col is-active" id="wpcl-col-upload" data-source="upload">
				<label class="source-col-head"><input type="radio" name="wpcl_source" value="upload" checked /> <strong>Upload from my computer</strong></label>
				<div id="wpcl-source-upload">
					<input type="file" id="wpcl_file" name="wpcl_file" accept=".wpcl" required />
					<p class="hint">Max upload size on this server: <strong><?php echo $wpcl_upload_limit ? htmlspecialchars( wpcl_format_bytes( $wpcl_upload_limit ), ENT_QUOTES ) : 'unlimited'; ?></strong>. Larger archives will fail — use the server option instead.</p>
				</div>
			</div>
			<div class="source-col<?php echo empty( $wpcl_server_files ) ? ' is-disabled' : ''; ?>" id="wpcl-col-server" data-source="server">
				<label class="source-col-head"><input type="radio" name="wpcl_source" value="server" <?php echo empty( $wpcl_server_files ) ? 'disabled' : ''; ?> /> <strong>Use a file already on this server</strong></label>
				<div id="wpcl-source-server">
					<?php if ( empty( $wpcl_server_files ) ) : ?>
						<p class="hint">No <code>.wpcl</code> files found in <code><?php echo htmlspecialchars( $wpcl_exports_hint, ENT_QUOTES ); ?>/</code>. Copy one there (or into the uploads root) via SFTP/SSH, then reload.</p>
					<?php else : ?>
						<select id="wpcl_server_file" name="wpcl_server_file">
							<?php foreach ( $wpcl_server_files as $wpcl_f ) : ?>
								<option value="<?php echo htmlspecialchars( $wpcl_f['name'], ENT_QUOTES ); ?>"><?php echo htmlspecialchars( $wpcl_f['name'] . ' — ' . wpcl_format_bytes( $wpcl_f['size'] ), ENT_QUOTES ); ?></option>
							<?php endforeach; ?>
						</select>
						<p class="hint">No size limit — read straight from disk. Scanned from <code><?php echo htmlspecialchars( $wpcl_exports_hint, ENT_QUOTES ); ?>/</code> and the uploads root.</p>
					<?php endif; ?>
				</div>
			</div>
		</div>

		<button type="submit" class="full" id="wpcl-submit">Upload &amp; start import</button>
	</form>

	<div class="stage" id="wpcl-stage">
		<div class="ring">
			<svg viewBox="0 0 120 120" aria-hidden="true">
				<circle class="ring-bg" cx="60" cy="60" r="54" />
				<circle class="ring-fg" id="wpcl-ring" cx="60" cy="60" r="54" />
			</svg>
			<div class="ring-pct" id="wpcl-pct">0%</div>
		</div>
		<div class="stage-title" id="wpcl-stage-title">Uploading<span class="dots"><span>.</span><span>.</span><span>.</span></span></div>
		<div class="stage-sub" id="wpcl-stage-sub">Please keep this tab open and don’t navigate away.</div>
	</div>

	<div class="result" id="wpcl-result"></div>
<?php endif; ?>
</div>

<?php if ( $wpcl_unlocked ) : ?>
<script>window.wpclPreselect = <?php echo json_encode( $wpcl_preselect ); ?>;</script>
<script>
(function () {
	var form = document.getElementById('wpcl-form');
	var submit = document.getElementById('wpcl-submit');
	var stage = document.getElementById('wpcl-stage');
	var stageTitle = document.getElementById('wpcl-stage-title');
	var stageSub = document.getElementById('wpcl-stage-sub');
	var ring = document.getElementById('wpcl-ring');
	var pct = document.getElementById('wpcl-pct');
	var result = document.getElementById('wpcl-result');
	var resume = document.getElementById('wpcl-resume');

	var CIRC = 2 * Math.PI * 54;
	var running = false;
	var job = null;
	var secret = null;

	ring.style.strokeDasharray = CIRC;
	setRing(0);

	var noteEl = document.getElementById('wpcl-mode-note');
	var modeNotes = {
		replace: { cls: 'mode-note warn', text: 'Replace overwrites this site’s existing files, content, themes, plugins, and settings with the versions in the import. Anything also present in the import is replaced. Nothing on this site is deleted.' },
		newest: { cls: 'mode-note info', text: 'Keep newest merges the import into this site and applies to everything — files, themes, plugins, and database. For anything on both sides the newer file (by date) is kept; your existing database content is preserved and only new records are added. Nothing is deleted.' }
	};
	function selectedMode() {
		var checked = document.querySelector('input[name="wpcl_mode"]:checked');
		return checked ? checked.value : 'replace';
	}
	var frBox = document.getElementById('wpcl-full-replace-box');
	var frCheck = document.getElementById('wpcl_full_replace');
	function renderModeNote() {
		var m = modeNotes[selectedMode()] || modeNotes.replace;
		noteEl.className = m.cls;
		noteEl.textContent = m.text;
		var isReplace = ('replace' === selectedMode());
		if (frBox) { frBox.hidden = !isReplace; }
		if (frCheck && !isReplace) { frCheck.checked = false; }
	}
	function fullReplace() { return !!(frCheck && frCheck.checked && 'replace' === selectedMode()); }
	Array.prototype.forEach.call(document.querySelectorAll('input[name="wpcl_mode"]'), function (r) {
		r.addEventListener('change', renderModeNote);
	});
	renderModeNote();

	function selectedSource() {
		var c = document.querySelector('input[name="wpcl_source"]:checked');
		return c ? c.value : 'upload';
	}
	function renderSource() {
		var s = selectedSource();
		var colU = document.getElementById('wpcl-col-upload');
		var colS = document.getElementById('wpcl-col-server');
		var fileInput = document.getElementById('wpcl_file');
		var serverSel = document.getElementById('wpcl_server_file');
		if (colU) { colU.classList.toggle('is-active', 'upload' === s); }
		if (colS) { colS.classList.toggle('is-active', 'server' === s); }
		if (fileInput) { fileInput.required = ('upload' === s); fileInput.disabled = ('upload' !== s); }
		if (serverSel) { serverSel.disabled = ('server' !== s); }
		if (submit) { submit.textContent = ('server' === s) ? 'Import from server file' : 'Upload & start import'; }
	}
	Array.prototype.forEach.call(document.querySelectorAll('input[name="wpcl_source"]'), function (r) {
		r.addEventListener('change', renderSource);
	});
	Array.prototype.forEach.call(document.querySelectorAll('.source-col'), function (col) {
		col.addEventListener('click', function () {
			if (col.classList.contains('is-disabled')) { return; }
			var radio = col.querySelector('input[name="wpcl_source"]');
			if (radio && !radio.checked) { radio.checked = true; renderSource(); }
		});
	});
	renderSource();

	if (window.wpclPreselect) {
		var preSel = document.getElementById('wpcl_server_file');
		var preRadio = document.querySelector('input[name="wpcl_source"][value="server"]');
		if (preSel && preRadio && !preRadio.disabled) {
			var has = Array.prototype.some.call(preSel.options, function (o) { return o.value === window.wpclPreselect; });
			if (has) { preRadio.checked = true; preSel.value = window.wpclPreselect; renderSource(); }
		}
	}

	function setRing(p) {
		p = Math.max(0, Math.min(100, Math.round(p)));
		ring.style.strokeDashoffset = CIRC * (1 - p / 100);
		pct.textContent = p + '%';
	}

	function beforeUnload(e) {
		e.preventDefault();
		e.returnValue = 'An import is in progress. If you leave, the site stays locked until you return and finish it.';
		return e.returnValue;
	}

	function showStage(title) {
		if (form) { form.style.display = 'none'; }
		if (resume) { resume.style.display = 'none'; }
		result.style.display = 'none';
		stage.style.display = 'block';
		stageTitle.innerHTML = title + '<span class="dots"><span>.</span><span>.</span><span>.</span></span>';
		stageSub.textContent = 'Please keep this tab open and don’t navigate away.';
	}

	form.addEventListener('submit', function (e) {
		e.preventDefault();
		if (running) { return; }
		if ('server' === selectedSource()) { return startServerImport(); }
		var fileInput = document.getElementById('wpcl_file');
		if (!fileInput.files.length) { return; }
		running = true;
		window.addEventListener('beforeunload', beforeUnload);
		showStage('Uploading');
		setRing(0);

		var data = new FormData();
		data.append('wpcl_action', 'upload');
		data.append('wpcl_mode', selectedMode());
		data.append('wpcl_full_replace', fullReplace() ? '1' : '0');
		data.append('wpcl_file', fileInput.files[0]);

		var xhr = new XMLHttpRequest();
		xhr.open('POST', window.location.href);
		xhr.upload.addEventListener('progress', function (ev) {
			if (ev.lengthComputable) { setRing(ev.loaded / ev.total * 100); }
		});
		xhr.addEventListener('load', function () {
			var res;
			try { res = JSON.parse(xhr.responseText); } catch (err) { res = { success: false, message: 'The server returned an unreadable response during upload.' }; }
			if (!res.success) { return fail(res.message); }
			job = res.job;
			secret = res.secret;
			stageTitle.innerHTML = 'Importing<span class="dots"><span>.</span><span>.</span><span>.</span></span>';
			setRing(0);
			stepLoop(false);
		});
		xhr.addEventListener('error', function () { fail('The upload failed. The network may have dropped or a server limit was exceeded.'); });
		xhr.send(data);
	});

	function startServerImport() {
		var sel = document.getElementById('wpcl_server_file');
		if (!sel || !sel.value) { return; }
		running = true;
		window.addEventListener('beforeunload', beforeUnload);
		showStage('Preparing');
		setRing(0);
		post({ wpcl_action: 'serverfile', wpcl_mode: selectedMode(), wpcl_full_replace: fullReplace() ? '1' : '0', wpcl_server_file: sel.value })
			.then(function (res) {
				if (!res.success) { return fail(res.message); }
				job = res.job;
				secret = res.secret;
				stageTitle.innerHTML = 'Importing<span class="dots"><span>.</span><span>.</span><span>.</span></span>';
				setRing(0);
				stepLoop(false);
			})
			.catch(function () { fail('The server could not start the import from the selected file.'); });
	}

	if (resume) {
		document.getElementById('wpcl-resume-btn').addEventListener('click', function () {
			job = resume.getAttribute('data-job');
			secret = resume.getAttribute('data-secret');
			if (!job || !secret) {
				fail('This import session could not be found. Upload the file again to re-run it safely.');
				return;
			}
			running = true;
			window.addEventListener('beforeunload', beforeUnload);
			showStage('Importing');
			setRing(parseInt(resume.getAttribute('data-progress'), 10) || 0);
			stepLoop(true);
		});
		document.getElementById('wpcl-discard-btn').addEventListener('click', function () {
			var djob = resume.getAttribute('data-job');
			var dsecret = resume.getAttribute('data-secret');
			if (!djob || !dsecret) { fail('This import session could not be found.'); return; }
			post({ wpcl_action: 'discard', job: djob, secret: dsecret }).then(function () { window.location.reload(); });
		});
	}

	function stepLoop(isResume) {
		post({ wpcl_action: 'step', job: job, secret: secret, resume: isResume ? 1 : '' })
			.then(function (res) {
				if (!res.success) { return fail(res.message); }
				setRing(res.progress);
				if (res.done) { complete(res.admin_url); } else { stepLoop(false); }
			})
			.catch(function () { fail('The connection was interrupted. Re-open this page to resume, or upload the file again to re-run safely.'); });
	}

	function complete(url) {
		running = false;
		window.removeEventListener('beforeunload', beforeUnload);
		setRing(100);
		stage.style.display = 'none';
		result.style.display = 'block';
		var adminUrl = url || '/wp-admin/';
		result.innerHTML =
			'<div class="banner"><strong>Import complete.</strong><br>This site now mirrors the archive and the site lock has been lifted.</div>' +
			'<p>Redirecting in <span class="countdown" id="wpcl-count">20</span> seconds… if this page does not redirect automatically, <a href="' + escapeAttr(adminUrl) + '">click here</a> to open the cloned site\'s admin.</p>';
		var n = 20;
		var el = document.getElementById('wpcl-count');
		var timer = setInterval(function () {
			n--;
			if (el) { el.textContent = n; }
			if (n <= 0) { clearInterval(timer); window.location.href = adminUrl; }
		}, 1000);
	}

	function fail(message) {
		running = false;
		window.removeEventListener('beforeunload', beforeUnload);
		stage.style.display = 'none';
		result.style.display = 'block';
		result.innerHTML =
			'<div class="banner err"><strong>Import stopped.</strong><br>' + escapeHtml(message || 'The import failed.') + '</div>' +
			'<p><a href="#" onclick="location.reload();return false;">Reload this page</a></p>';
	}

	function cookieCreds(activeJob) {
		var m = document.cookie.match(/(?:^|;\s*)wpcl_import=([a-f0-9]+)\.([a-f0-9]+)/);
		if (!m || m[1] !== activeJob) { return null; }
		return { job: m[1], secret: m[2] };
	}

	function post(fields) {
		var body = new URLSearchParams();
		Object.keys(fields).forEach(function (k) { body.set(k, fields[k]); });
		return fetch(window.location.href, {
			method: 'POST',
			credentials: 'same-origin',
			headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
			body: body.toString()
		}).then(function (r) { return r.json().catch(function () { return { success: false, message: 'The server returned an unreadable response (a time or memory limit may have been hit).' }; }); });
	}

	function escapeHtml(s) {
		return String(s).replace(/[&<>"']/g, function (c) { return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]; });
	}
	function escapeAttr(s) { return escapeHtml(s); }

	var keyBtn = document.getElementById('wpcl-copy-key');
	if (keyBtn) {
		keyBtn.addEventListener('click', function () {
			var code = document.getElementById('wpcl-access-key');
			var text = code ? code.textContent : '';
			function flash() { keyBtn.textContent = 'Copied'; setTimeout(function () { keyBtn.textContent = 'Copy'; }, 1500); }
			function legacyCopy(t) { var ta = document.createElement('textarea'); ta.value = t; ta.style.position = 'fixed'; ta.style.opacity = '0'; document.body.appendChild(ta); ta.select(); try { document.execCommand('copy'); } catch (e) {} document.body.removeChild(ta); }
			if (navigator.clipboard && navigator.clipboard.writeText) { navigator.clipboard.writeText(text).then(flash, function () { legacyCopy(text); flash(); }); } else { legacyCopy(text); flash(); }
		});
	}
})();
</script>
<?php endif; ?>
</body>
</html>
