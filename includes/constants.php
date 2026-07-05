<?php
/**
 * Shared constants for both the WordPress-integrated side of the plugin and standalone import.php endpoint.
 */

if ( ! defined( 'ABSPATH' ) && ! defined( 'WPCL_STANDALONE' ) ) {
	exit;
}

if ( ! defined( 'WPCL_VERSION' ) ) {
	define( 'WPCL_VERSION', '1.0.0' );
}

// Bumped when the on-disk .wpcl structure changes in an incompatible way.
if ( ! defined( 'WPCL_FORMAT_VERSION' ) ) {
	define( 'WPCL_FORMAT_VERSION', 1 );
}

// Written into the SQL dump in place of the source host, swapped back on import.
if ( ! defined( 'WPCL_PLACEHOLDER' ) ) {
	define( 'WPCL_PLACEHOLDER', '{{WPCL_DOMAIN}}' );
}

// Separates individual SQL statements in database.sql. Chosen to be a string
// that will not appear inside real column data.
if ( ! defined( 'WPCL_SQL_DELIMITER' ) ) {
	define( 'WPCL_SQL_DELIMITER', "\n-- WPCL_STATEMENT_BOUNDARY_5f3a9c --\n" );
}

// Entry names inside the .wpcl archive.
if ( ! defined( 'WPCL_MANIFEST_NAME' ) ) {
	define( 'WPCL_MANIFEST_NAME', 'manifest.json' );
}
if ( ! defined( 'WPCL_SQL_NAME' ) ) {
	define( 'WPCL_SQL_NAME', 'database.sql' );
}
if ( ! defined( 'WPCL_FILES_PREFIX' ) ) {
	define( 'WPCL_FILES_PREFIX', 'files/' );
}
