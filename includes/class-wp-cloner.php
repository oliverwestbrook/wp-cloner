<?php
/**
 * Plugin bootstrap
 *
 * @package WP_Cloner
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class WPCL_Plugin {

	private static $instance = null;

	public static function instance() {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	private function __construct() {
		if ( is_admin() ) {
			require_once WPCL_DIR . 'includes/class-admin.php';
			new WPCL_Admin();
		}
	}

	/**
	 * Set default options on activation.
	 */
	public static function activate() {
		if ( false === get_option( WPCL_OPT_THRESHOLD, false ) ) {
			add_option( WPCL_OPT_THRESHOLD, WPCL_DEFAULT_THRESHOLD_MB );
		}
		if ( ! get_option( WPCL_OPT_TOKEN ) ) {
			add_option( WPCL_OPT_TOKEN, self::generate_token() );
		}
	}

	private static function generate_token() {
		if ( function_exists( 'wp_generate_password' ) ) {
			return wp_generate_password( 32, false );
		}
		return bin2hex( random_bytes( 16 ) );
	}

	/**
	 * Configured large-file threshold, in bytes.
	 */
	public static function threshold_bytes() {
		$mb = (int) get_option( WPCL_OPT_THRESHOLD, WPCL_DEFAULT_THRESHOLD_MB );
		if ( $mb < 1 ) {
			$mb = WPCL_DEFAULT_THRESHOLD_MB;
		}
		return $mb * 1024 * 1024;
	}
}
