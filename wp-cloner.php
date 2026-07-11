<?php
/**
 * Plugin Name:       WP Cloner
 * Plugin URI:        https://github.com/oliverwestbrook/wp-cloner
 * Description:        Clone entire WordPress site (files + db) to another domain or for backup/restore
 * Version:           1.0.37
 * Requires at least: 5.6
 * Requires PHP:      7.2
 * Author:            Oliver Westbrook
 * Author URI:        https://github.com/oliverwestbrook
 * License:           GPLv2 or later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       wp-cloner
 *
 * @package WP_Cloner
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

define( 'WPCL_FILE', __FILE__ );
define( 'WPCL_DIR', plugin_dir_path( __FILE__ ) );
define( 'WPCL_URL', plugin_dir_url( __FILE__ ) );
define( 'WPCL_BASENAME', plugin_basename( __FILE__ ) );

// Option keys.
define( 'WPCL_OPT_THRESHOLD', 'wpcl_threshold_mb' );
define( 'WPCL_OPT_TOKEN', 'wpcl_import_token' );
define( 'WPCL_DEFAULT_THRESHOLD_MB', 10 );

require_once WPCL_DIR . 'includes/constants.php';
require_once WPCL_DIR . 'includes/class-wp-cloner.php';

register_activation_hook( __FILE__, array( 'WPCL_Plugin', 'activate' ) );

add_action( 'plugins_loaded', array( 'WPCL_Plugin', 'instance' ) );
