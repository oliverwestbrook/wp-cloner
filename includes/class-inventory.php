<?php
/**
 * Lists plugins/themes and attributes database tables to an owner (plugin,
 * WordPress, or other) for the export screen, using a known-prefix map, a
 * static scan of installed plugins/themes, dynamic-suffix resolution, and an
 * "other" fallback grouped by prefix.
 *
 * @package WP_Cloner
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class WPCL_Inventory {

	const SCAN_MAX_FILES = 1500;
	const SCAN_MAX_BYTES = 12000000;
	const SCAN_MAX_FILE  = 1500000;
	const SCAN_TOTAL_FILES = 6000;
	const SCAN_TOTAL_BYTES = 40000000;

	private $prefix;
	private $files_left = 0;
	private $bytes_left = 0;

	public function __construct() {
		global $wpdb;
		$this->prefix = $wpdb->prefix;
	}

	public function plugins() {
		if ( ! function_exists( 'get_plugins' ) ) {
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
		}
		$out = array();
		foreach ( get_plugins() as $file => $data ) {
			$slug  = ( false !== strpos( $file, '/' ) ) ? dirname( $file ) : basename( $file, '.php' );
			$out[] = array(
				'slug' => $slug,
				'name' => ! empty( $data['Name'] ) ? $data['Name'] : $slug,
			);
		}
		usort(
			$out,
			static function ( $a, $b ) {
				return strcasecmp( $a['name'], $b['name'] );
			}
		);
		return $out;
	}

	public function themes() {
		$out = array();
		foreach ( wp_get_themes() as $slug => $theme ) {
			$name  = $theme->get( 'Name' );
			$out[] = array(
				'slug' => $slug,
				'name' => $name ? $name : $slug,
			);
		}
		usort(
			$out,
			static function ( $a, $b ) {
				return strcasecmp( $a['name'], $b['name'] );
			}
		);
		return $out;
	}

	/**
	 * Group tables by owner. See the class header for the resolution order.
	 *
	 * @param array $tables List of array( 'name' => string, 'rows' => int ).
	 * @return array Ordered list of groups: array( 'type', 'slug', 'name', 'rows', 'tables' ).
	 */
	public function grouped_tables( array $tables ) {
		if ( empty( $tables ) ) {
			return array();
		}

		$installed = array();
		foreach ( $this->plugins() as $plugin ) {
			$installed[ $plugin['slug'] ] = $plugin;
		}

		$known = array();
		foreach ( $this->known_prefixes() as $entry ) {
			$key = $this->normalize( $entry['prefix'] );
			if ( '' === $key || isset( $known[ $key ] ) ) {
				continue;
			}
			$name          = isset( $installed[ $entry['slug'] ] ) ? $installed[ $entry['slug'] ]['name'] : $entry['name'];
			$known[ $key ] = array( 'slug' => $entry['slug'], 'name' => $name );
		}

		$targets = $this->scan_targets();
		$scan    = $this->build_scan_map( $targets );
		$core   = $this->core_suffixes();

		$groups = array();
		foreach ( $tables as $table ) {
			$owner = $this->attribute( $table['name'], $known, $scan, $core );
			$gk    = $owner['type'] . ':' . $owner['slug'];
			if ( ! isset( $groups[ $gk ] ) ) {
				$groups[ $gk ] = array(
					'type'   => $owner['type'],
					'slug'   => $owner['slug'],
					'name'   => $owner['name'],
					'rows'   => 0,
					'tables' => array(),
				);
			}
			$groups[ $gk ]['tables'][] = $table;
			$groups[ $gk ]['rows']    += (int) $table['rows'];
		}

		foreach ( $groups as &$group ) {
			usort(
				$group['tables'],
				static function ( $a, $b ) {
					return $b['rows'] <=> $a['rows'];
				}
			);
		}
		unset( $group );

		uasort( $groups, array( $this, 'sort_groups' ) );
		return array_values( $groups );
	}

	private function attribute( $table, array $known, array $scan, array $core ) {
		$remainder = ( 0 === strpos( $table, $this->prefix ) ) ? substr( $table, strlen( $this->prefix ) ) : $table;
		$remainder = preg_replace( '/^[0-9]+_/', '', $remainder );
		$norm      = $this->normalize( $remainder );

		if ( in_array( $remainder, $core, true ) ) {
			return array( 'type' => 'core', 'slug' => 'core', 'name' => __( 'WordPress core', 'wp-cloner' ) );
		}

		$owner = $this->match_keys( $norm, $known, 'plugin' );
		if ( $owner ) {
			return $owner;
		}

		$owner = $this->scan_match( $norm, $scan );
		if ( $owner ) {
			return $owner;
		}

		$owner = $this->dynamic_match( $norm, $scan );
		if ( $owner ) {
			return $owner;
		}

		$pos = strpos( $remainder, '_' );
		$tok = ( false === $pos ) ? $remainder : substr( $remainder, 0, $pos );
		if ( '' === $tok ) {
			$tok = 'misc';
		}
		/* translators: %s: table-name prefix. */
		return array( 'type' => 'other', 'slug' => $tok, 'name' => sprintf( __( 'Other · %s_', 'wp-cloner' ), $tok ) );
	}

	private function match_keys( $norm, array $keys, $type ) {
		$best     = null;
		$best_len = 0;
		foreach ( $keys as $key => $owner ) {
			if ( ( $norm === $key || 0 === strpos( $norm, $key . '_' ) ) && strlen( $key ) > $best_len ) {
				$best     = $owner;
				$best_len = strlen( $key );
			}
		}
		if ( ! $best ) {
			return null;
		}
		return array( 'type' => $type, 'slug' => $best['slug'], 'name' => $best['name'] );
	}

	private function scan_match( $norm, array $scan ) {
		foreach ( $scan as $owner ) {
			if ( in_array( $norm, $owner['exact'], true ) ) {
				return array( 'type' => $owner['type'], 'slug' => $owner['slug'], 'name' => $owner['name'] );
			}
		}
		foreach ( $scan as $owner ) {
			foreach ( $owner['partial'] as $p ) {
				if ( $norm === $p || 0 === strpos( $norm, $p . '_' ) ) {
					return array( 'type' => $owner['type'], 'slug' => $owner['slug'], 'name' => $owner['name'] );
				}
			}
		}
		return null;
	}

	private function dynamic_match( $norm, array $scan ) {
		foreach ( $scan as $owner ) {
			foreach ( $owner['options'] as $option ) {
				$value = get_option( $option );
				if ( ! is_string( $value ) || '' === $value ) {
					continue;
				}
				if ( 0 === strpos( $value, $this->prefix ) ) {
					$value = substr( $value, strlen( $this->prefix ) );
				}
				$vn = $this->normalize( $value );
				if ( '' !== $vn && ( $norm === $vn || 0 === strpos( $norm, $vn . '_' ) ) ) {
					return array( 'type' => $owner['type'], 'slug' => $owner['slug'], 'name' => $owner['name'] );
				}
			}
		}
		return null;
	}

	private function scan_targets() {
		if ( ! function_exists( 'get_plugins' ) ) {
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
		}
		$plugins = array();
		foreach ( get_plugins() as $file => $data ) {
			$single    = ( false === strpos( $file, '/' ) );
			$slug      = $single ? basename( $file, '.php' ) : dirname( $file );
			$plugins[] = array(
				'slug'    => $slug,
				'name'    => ! empty( $data['Name'] ) ? $data['Name'] : $slug,
				'dir'     => $single ? WP_PLUGIN_DIR . '/' . $file : WP_PLUGIN_DIR . '/' . $slug,
				'version' => isset( $data['Version'] ) ? $data['Version'] : '',
			);
		}
		$themes = array();
		foreach ( wp_get_themes() as $slug => $theme ) {
			$name     = $theme->get( 'Name' );
			$themes[] = array(
				'slug'    => $slug,
				'name'    => $name ? $name : $slug,
				'dir'     => $theme->get_stylesheet_directory(),
				'version' => $theme->get( 'Version' ),
			);
		}
		return array(
			'plugins' => $plugins,
			'themes'  => $themes,
		);
	}

	private function build_scan_map( array $active ) {
		$key    = 'wpcl_scan_' . md5( WPCL_VERSION . '|' . wp_json_encode( $active ) );
		$cached = get_transient( $key );
		if ( is_array( $cached ) ) {
			return $cached;
		}

		$this->files_left = self::SCAN_TOTAL_FILES;
		$this->bytes_left = self::SCAN_TOTAL_BYTES;

		$map = array();
		foreach ( $active['plugins'] as $plugin ) {
			$refs = $this->scan_dir( $plugin['dir'] );
			if ( $refs ) {
				$map[ 'plugin:' . $plugin['slug'] ] = array_merge( array( 'type' => 'plugin', 'slug' => $plugin['slug'], 'name' => $plugin['name'] ), $refs );
			}
		}
		foreach ( $active['themes'] as $theme ) {
			$refs = $this->scan_dir( $theme['dir'] );
			if ( $refs ) {
				$map[ 'theme:' . $theme['slug'] ] = array_merge( array( 'type' => 'theme', 'slug' => $theme['slug'], 'name' => $theme['name'] ), $refs );
			}
		}

		set_transient( $key, $map, 12 * HOUR_IN_SECONDS );
		return $map;
	}

	private function scan_dir( $dir ) {
		if ( is_file( $dir ) ) {
			return $this->scan_files( array( $dir ) );
		}
		if ( ! is_dir( $dir ) ) {
			return null;
		}
		$files = array();
		try {
			$it = new RecursiveIteratorIterator(
				new RecursiveDirectoryIterator( $dir, FilesystemIterator::SKIP_DOTS ),
				RecursiveIteratorIterator::LEAVES_ONLY,
				RecursiveIteratorIterator::CATCH_GET_CHILD
			);
		} catch ( Exception $e ) {
			return null;
		}
		foreach ( $it as $file ) {
			if ( $file->isFile() && '.php' === strtolower( substr( $file->getFilename(), -4 ) ) ) {
				$files[] = $file->getPathname();
				if ( count( $files ) >= self::SCAN_MAX_FILES ) {
					break;
				}
			}
		}
		return $this->scan_files( $files );
	}

	private function scan_files( array $files ) {
		$exact   = array();
		$partial = array();
		$options = array();
		$bytes   = 0;

		foreach ( $files as $file ) {
			if ( $this->files_left <= 0 || $this->bytes_left <= 0 ) {
				break;
			}
			$size = @filesize( $file );
			if ( false === $size || $size > self::SCAN_MAX_FILE ) {
				continue;
			}
			if ( $bytes > self::SCAN_MAX_BYTES ) {
				break;
			}
			$src = @file_get_contents( $file );
			if ( false === $src ) {
				continue;
			}
			$this->files_left--;
			$this->bytes_left -= strlen( $src );
			$bytes += strlen( $src );
			if ( false === strpos( $src, 'wpdb' ) && false === stripos( $src, 'create table' ) ) {
				continue;
			}
			$this->extract_refs( $src, $exact, $partial, $options );
		}

		if ( ! $exact && ! $partial && ! $options ) {
			return null;
		}
		return array(
			'exact'   => array_values( array_unique( $exact ) ),
			'partial' => array_values( array_unique( $partial ) ),
			'options' => array_values( array_unique( $options ) ),
		);
	}

	private function extract_refs( $src, array &$exact, array &$partial, array &$options ) {
		if ( preg_match_all( '/\$wpdb->(?:base_prefix|prefix)\s*\.\s*([\'"])([A-Za-z0-9_]+)\1/', $src, $m ) ) {
			foreach ( $m[2] as $lit ) {
				$this->add_literal( $lit, $exact, $partial );
			}
		}
		if ( preg_match_all( '/\{\$wpdb->(?:base_prefix|prefix)\}([A-Za-z0-9_]+)/', $src, $m ) ) {
			foreach ( $m[1] as $lit ) {
				$this->add_literal( $lit, $exact, $partial );
			}
		}
		if ( preg_match_all( '/\$wpdb->(?:base_prefix|prefix)\s*\.\s*[\'"]([A-Za-z0-9_]*_)[\'"]\s*\./', $src, $m ) ) {
			foreach ( $m[1] as $p ) {
				$n = $this->normalize( $p );
				if ( '' !== $n ) {
					$partial[] = $n;
				}
			}
		}
		if ( preg_match_all( '/\{\$wpdb->(?:base_prefix|prefix)\}([A-Za-z0-9_]*_)(?:\$|\{)/', $src, $m ) ) {
			foreach ( $m[1] as $p ) {
				$n = $this->normalize( $p );
				if ( '' !== $n ) {
					$partial[] = $n;
				}
			}
		}
		if ( preg_match_all( '/\$wpdb->(?:base_prefix|prefix)\s*\.\s*get_option\(\s*[\'"]([A-Za-z0-9_\-]+)[\'"]/', $src, $m ) ) {
			foreach ( $m[1] as $opt ) {
				$options[] = $opt;
			}
		}
	}

	private function add_literal( $lit, array &$exact, array &$partial ) {
		$n = $this->normalize( $lit );
		if ( '' === $n ) {
			return;
		}
		if ( '_' === substr( $lit, -1 ) ) {
			$partial[] = $n;
		} else {
			$exact[] = $n;
		}
	}

	public function sort_groups( $a, $b ) {
		if ( $a['rows'] !== $b['rows'] ) {
			return $b['rows'] <=> $a['rows'];
		}
		return strcasecmp( $a['name'], $b['name'] );
	}

	private function normalize( $value ) {
		$value = preg_replace( '/[^a-z0-9]+/', '_', strtolower( $value ) );
		return trim( $value, '_' );
	}

	private function known_prefixes() {
		return array(
			array( 'prefix' => 'woocommerce_', 'slug' => 'woocommerce', 'name' => 'WooCommerce' ),
			array( 'prefix' => 'wc_', 'slug' => 'woocommerce', 'name' => 'WooCommerce' ),
			array( 'prefix' => 'action_scheduler_', 'slug' => 'woocommerce', 'name' => 'WooCommerce (Action Scheduler)' ),
			array( 'prefix' => 'yoast_', 'slug' => 'wordpress-seo', 'name' => 'Yoast SEO' ),
			array( 'prefix' => 'gf_', 'slug' => 'gravityforms', 'name' => 'Gravity Forms' ),
			array( 'prefix' => 'rg_', 'slug' => 'gravityforms', 'name' => 'Gravity Forms' ),
			array( 'prefix' => 'wpforms_', 'slug' => 'wpforms-lite', 'name' => 'WPForms' ),
			array( 'prefix' => 'nf3_', 'slug' => 'ninja-forms', 'name' => 'Ninja Forms' ),
			array( 'prefix' => 'ninja_forms_', 'slug' => 'ninja-forms', 'name' => 'Ninja Forms' ),
			array( 'prefix' => 'aioseo_', 'slug' => 'all-in-one-seo-pack', 'name' => 'All in One SEO' ),
			array( 'prefix' => 'itsec_', 'slug' => 'better-wp-security', 'name' => 'iThemes Security' ),
			array( 'prefix' => 'jetpack_', 'slug' => 'jetpack', 'name' => 'Jetpack' ),
			array( 'prefix' => 'icl_', 'slug' => 'sitepress-multilingual-cms', 'name' => 'WPML' ),
			array( 'prefix' => 'edd_', 'slug' => 'easy-digital-downloads', 'name' => 'Easy Digital Downloads' ),
			array( 'prefix' => 'mailpoet_', 'slug' => 'mailpoet', 'name' => 'MailPoet' ),
			array( 'prefix' => 'redirection_', 'slug' => 'redirection', 'name' => 'Redirection' ),
			array( 'prefix' => 'bp_', 'slug' => 'buddypress', 'name' => 'BuddyPress' ),
			array( 'prefix' => 'learndash_', 'slug' => 'sfwd-lms', 'name' => 'LearnDash' ),
			array( 'prefix' => 'frm_', 'slug' => 'formidable', 'name' => 'Formidable Forms' ),
			array( 'prefix' => 'wpml_', 'slug' => 'sitepress-multilingual-cms', 'name' => 'WPML' ),
		);
	}

	private function core_suffixes() {
		return array(
			'posts',
			'postmeta',
			'comments',
			'commentmeta',
			'terms',
			'termmeta',
			'term_taxonomy',
			'term_relationships',
			'options',
			'users',
			'usermeta',
			'links',
			'blogs',
			'blogmeta',
			'signups',
			'site',
			'sitemeta',
			'sitecategories',
			'registration_log',
			'blog_versions',
		);
	}
}
