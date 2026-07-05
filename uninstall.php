<?php
/**
 * Removes plugin options on uninstall.
 *
 * @package WP_Cloner
 */

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

delete_option( 'wpcl_threshold_mb' );
delete_option( 'wpcl_import_token' );
