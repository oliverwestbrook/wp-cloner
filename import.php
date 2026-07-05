<?php
/**
 * Standalone WP Cloner import endpoint.
 *
 * Boots WordPress with SHORTINIT so that only the database layer and path
 * constants are available — full WordPress (themes, plugins, admin) is not
 * loaded. We render our own minimal UI.
 *
 * @package WP_Cloner
 */

define( 'SHORTINIT', true );
define( 'WPCL_STANDALONE', true );

// Locate and load WordPress just enough for $wpdb and the path constants.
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

/**
 * Current site host, from the request.
 */
function wpcl_target_host() {
	$host = isset( $_SERVER['HTTP_HOST'] ) ? (string) $_SERVER['HTTP_HOST'] : '';
	return preg_replace( '/[^a-zA-Z0-9.\-:]/', '', $host );
}

/**
 * Emit a JSON response and stop.
 */
function wpcl_json( $data, $status = 200 ) {
	http_response_code( $status );
	header( 'Content-Type: application/json; charset=utf-8' );
	echo json_encode( $data );
	exit;
}

$wpcl_stored_token = $wpdb->get_var( "SELECT option_value FROM {$wpdb->options} WHERE option_name = 'wpcl_import_token' LIMIT 1" );
$wpcl_host         = wpcl_target_host();

// ---------------------------------------------------------------------------
// Handle the import POST (AJAX).
// ---------------------------------------------------------------------------
if ( 'POST' === ( $_SERVER['REQUEST_METHOD'] ?? '' ) && isset( $_POST['wpcl_action'] ) && 'import' === $_POST['wpcl_action'] ) {
	@set_time_limit( 0 );

	if ( ! $wpcl_stored_token ) {
		wpcl_json( array( 'success' => false, 'message' => 'This site has no import token. Activate WP Cloner on this site first.' ), 403 );
	}

	$submitted = isset( $_POST['wpcl_token'] ) ? (string) $_POST['wpcl_token'] : '';
	if ( ! hash_equals( (string) $wpcl_stored_token, $submitted ) ) {
		wpcl_json( array( 'success' => false, 'message' => 'Invalid import token.' ), 403 );
	}

	if ( ! isset( $_FILES['wpcl_file'] ) || ! is_uploaded_file( $_FILES['wpcl_file']['tmp_name'] ?? '' ) ) {
		wpcl_json( array( 'success' => false, 'message' => 'No archive was uploaded, or it exceeded the server upload limit.' ), 400 );
	}
	if ( UPLOAD_ERR_OK !== (int) $_FILES['wpcl_file']['error'] ) {
		wpcl_json( array( 'success' => false, 'message' => 'The upload failed (error code ' . (int) $_FILES['wpcl_file']['error'] . ').' ), 400 );
	}

	$original = (string) $_FILES['wpcl_file']['name'];
	if ( '.wpcl' !== strtolower( substr( $original, -5 ) ) ) {
		wpcl_json( array( 'success' => false, 'message' => 'Please upload a .wpcl file.' ), 400 );
	}

	$tmp_dir = WP_CONTENT_DIR . '/wp-cloner-import-tmp';
	if ( ! is_dir( $tmp_dir ) && ! mkdir( $tmp_dir, 0755, true ) && ! is_dir( $tmp_dir ) ) {
		wpcl_json( array( 'success' => false, 'message' => 'Could not create a temporary directory for the import.' ), 500 );
	}
	$archive = $tmp_dir . '/import-' . bin2hex( random_bytes( 8 ) ) . '.wpcl';
	if ( ! move_uploaded_file( $_FILES['wpcl_file']['tmp_name'], $archive ) ) {
		wpcl_json( array( 'success' => false, 'message' => 'Could not save the uploaded archive.' ), 500 );
	}

	try {
		$importer = new WPCL_Importer();
		$result   = $importer->run( $archive, $wpcl_host );
		@unlink( $archive );
		wpcl_json(
			array(
				'success'   => true,
				'admin_url' => $result['admin_url'],
				'files'     => $result['files'],
				'tables'    => $result['tables'],
				'log'       => $result['log'],
			)
		);
	} catch ( Throwable $e ) {
		@unlink( $archive );
		wpcl_json( array( 'success' => false, 'message' => $e->getMessage() ), 500 );
	}
}

// ---------------------------------------------------------------------------
// Render the import page.
// ---------------------------------------------------------------------------
$wpcl_has_token = ! empty( $wpcl_stored_token );
header( 'Content-Type: text/html; charset=utf-8' );
?>
<!doctype html>
<html lang="en">
<head>
<meta charset="utf-8" />
<meta name="viewport" content="width=device-width, initial-scale=1" />
<meta name="robots" content="noindex, nofollow" />
<title>WP Cloner — Import</title>
<style>
	:root { color-scheme: light dark; }
	* { box-sizing: border-box; }
	body {
		margin: 0;
		font: 15px/1.55 -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, Helvetica, Arial, sans-serif;
		background: #f4f5f7;
		color: #1d2327;
		padding: 40px 16px;
	}
	.card {
		max-width: 640px;
		margin: 0 auto;
		background: #fff;
		border: 1px solid #dcdcde;
		border-radius: 10px;
		padding: 32px;
		box-shadow: 0 1px 3px rgba(0,0,0,.06);
	}
	h1 { margin: 0 0 4px; font-size: 22px; }
	.sub { margin: 0 0 24px; color: #646970; }
	.warning {
		background: #fcf0f1;
		border: 1px solid #d63638;
		color: #8a1f21;
		border-radius: 8px;
		padding: 14px 16px;
		margin: 0 0 24px;
		font-size: 14px;
	}
	.warning strong { display: block; margin-bottom: 4px; }
	label { display: block; font-weight: 600; margin: 18px 0 6px; }
	input[type=text], input[type=password], input[type=file] {
		width: 100%;
		padding: 10px 12px;
		border: 1px solid #8c8f94;
		border-radius: 6px;
		font-size: 14px;
		background: #fff;
		color: #1d2327;
	}
	.hint { color: #646970; font-size: 13px; margin: 6px 0 0; }
	button {
		margin-top: 24px;
		width: 100%;
		padding: 13px 18px;
		font-size: 15px;
		font-weight: 600;
		color: #fff;
		background: #2271b1;
		border: 0;
		border-radius: 6px;
		cursor: pointer;
	}
	button:hover { background: #135e96; }
	button:disabled { background: #a7aaad; cursor: not-allowed; }
	.progress-wrap { display: none; margin-top: 24px; }
	.bar { height: 10px; background: #e0e0e0; border-radius: 6px; overflow: hidden; }
	.bar > span {
		display: block; height: 100%; width: 40%;
		background: #2271b1; border-radius: 6px;
		animation: slide 1.2s ease-in-out infinite;
	}
	@keyframes slide {
		0% { margin-left: -40%; } 100% { margin-left: 100%; }
	}
	.status { margin-top: 10px; color: #646970; font-size: 14px; }
	.result { display: none; margin-top: 24px; }
	.result.ok { color: #1d2327; }
	.result .banner {
		background: #edfaef; border: 1px solid #46b450; color: #1a4d2e;
		border-radius: 8px; padding: 16px; margin-bottom: 14px;
	}
	.result .banner.err { background: #fcf0f1; border-color: #d63638; color: #8a1f21; }
	.countdown { font-weight: 600; }
	a { color: #2271b1; }
	.disabled-note { background: #fff8e5; border: 1px solid #dba617; border-radius: 8px; padding: 14px 16px; margin-bottom: 20px; font-size: 14px; }
	@media (prefers-color-scheme: dark) {
		body { background: #101418; color: #e6e8eb; }
		.card { background: #1a1f25; border-color: #333a42; }
		.sub, .hint, .status { color: #a7adb5; }
		input[type=text], input[type=password], input[type=file] { background: #0f1317; border-color: #444b54; color: #e6e8eb; }
		.bar { background: #333a42; }
	}
</style>
</head>
<body>
<div class="card">
	<h1>WP Cloner — Import</h1>
	<p class="sub">Restore a <code>.wpcl</code> archive onto this site (<?php echo htmlspecialchars( $wpcl_host, ENT_QUOTES ); ?>).</p>

	<div class="warning">
		<strong>This is irreversible.</strong>
		Importing overwrites this site's database and files with the contents of the archive. Do not navigate away or close this tab once the import starts.
	</div>

	<?php if ( ! $wpcl_has_token ) : ?>
		<div class="disabled-note">
			No import token was found. Activate <strong>WP Cloner</strong> on this site (Plugins screen), then copy the token from <em>Tools → WP Cloner → Settings</em> before importing.
		</div>
	<?php endif; ?>

	<form id="wpcl-form" autocomplete="off">
		<input type="hidden" name="wpcl_action" value="import" />

		<label for="wpcl_token">Import token</label>
		<input type="password" id="wpcl_token" name="wpcl_token" placeholder="Paste this site's import token" required />
		<p class="hint">Found on this site under Tools → WP Cloner → Settings.</p>

		<label for="wpcl_file">Archive file (.wpcl)</label>
		<input type="file" id="wpcl_file" name="wpcl_file" accept=".wpcl" required />

		<button type="submit" id="wpcl-submit">Start import</button>
	</form>

	<div class="progress-wrap" id="wpcl-progress">
		<div class="bar"><span></span></div>
		<p class="status" id="wpcl-status">Importing… this can take several minutes on large sites. Please keep this tab open.</p>
	</div>

	<div class="result" id="wpcl-result"></div>
</div>

<script>
(function () {
	var form = document.getElementById('wpcl-form');
	var submit = document.getElementById('wpcl-submit');
	var progress = document.getElementById('wpcl-progress');
	var result = document.getElementById('wpcl-result');
	var running = false;

	function beforeUnload(e) {
		e.preventDefault();
		e.returnValue = 'An import is in progress. Leaving now may leave this site in a broken state.';
		return e.returnValue;
	}

	form.addEventListener('submit', function (e) {
		e.preventDefault();
		if (running) return;
		running = true;

		submit.disabled = true;
		form.style.display = 'none';
		progress.style.display = 'block';
		result.style.display = 'none';
		window.addEventListener('beforeunload', beforeUnload);

		var data = new FormData(form);
		fetch(window.location.href, { method: 'POST', body: data })
			.then(function (r) { return r.json().catch(function () { return { success: false, message: 'The server returned an unreadable response (the import may have exceeded a time or memory limit).' }; }); })
			.then(function (res) { finish(res); })
			.catch(function () { finish({ success: false, message: 'The request failed. The import may have exceeded a server time or upload limit.' }); });
	});

	function finish(res) {
		running = false;
		window.removeEventListener('beforeunload', beforeUnload);
		progress.style.display = 'none';
		result.style.display = 'block';

		if (!res || !res.success) {
			var msg = (res && res.message) ? res.message : 'Import failed.';
			result.className = 'result';
			result.innerHTML = '<div class="banner err"><strong>Import failed.</strong><br>' + escapeHtml(msg) + '</div>' +
				'<p><a href="#" onclick="location.reload();return false;">Try again</a></p>';
			return;
		}

		var adminUrl = res.admin_url || '/wp-admin/';
		result.className = 'result ok';
		result.innerHTML =
			'<div class="banner"><strong>Import complete.</strong><br>' +
			'Restored ' + (res.files || 0) + ' files and ' + (res.tables || 0) + ' database statements.</div>' +
			'<p>Redirecting in <span class="countdown" id="wpcl-count">20</span> seconds… ' +
			'if this page does not redirect automatically, <a href="' + escapeAttr(adminUrl) + '">click here</a> to open the cloned site\'s admin.</p>';

		var n = 20;
		var el = document.getElementById('wpcl-count');
		var timer = setInterval(function () {
			n--;
			if (el) el.textContent = n;
			if (n <= 0) { clearInterval(timer); window.location.href = adminUrl; }
		}, 1000);
	}

	function escapeHtml(s) {
		return String(s).replace(/[&<>"']/g, function (c) {
			return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c];
		});
	}
	function escapeAttr(s) { return escapeHtml(s); }
})();
</script>
</body>
</html>
