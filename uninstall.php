<?php
/**
 * Removes plugin options and any leftover working files on uninstall.
 *
 * @package WP_Cloner
 */

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

delete_option( 'wpcl_threshold_mb' );
delete_option( 'wpcl_import_token' );

@unlink( WP_CONTENT_DIR . '/mu-plugins/wp-cloner-lock.php' );
@unlink( WP_CONTENT_DIR . '/mu-plugins/wp-cloner-freeze.php' );
@unlink( WP_CONTENT_DIR . '/.wpcl-freeze' );
@unlink( WP_CONTENT_DIR . '/maintenance.php' );
@unlink( ABSPATH . '.maintenance' );

$wpcl_uploads = wp_upload_dir();
$wpcl_dirs    = array(
	WP_CONTENT_DIR . '/wp-cloner-import-tmp',
	trailingslashit( $wpcl_uploads['basedir'] ) . 'wp-cloner-tmp',
	trailingslashit( $wpcl_uploads['basedir'] ) . 'wp-cloner',
);

foreach ( $wpcl_dirs as $wpcl_dir ) {
	if ( ! is_dir( $wpcl_dir ) ) {
		continue;
	}
	$wpcl_items = new RecursiveIteratorIterator(
		new RecursiveDirectoryIterator( $wpcl_dir, FilesystemIterator::SKIP_DOTS ),
		RecursiveIteratorIterator::CHILD_FIRST
	);
	foreach ( $wpcl_items as $wpcl_item ) {
		$wpcl_item->isDir() ? @rmdir( $wpcl_item->getPathname() ) : @unlink( $wpcl_item->getPathname() );
	}
	@rmdir( $wpcl_dir );
}
