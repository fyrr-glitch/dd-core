<?php
/**
 * Plugin Name: DailyDine Core
 * Description: Food library importer, nutrient index and automatic labels for the DailyDine JetEngine setup.
 * Version: 0.5.10
 * Requires PHP: 7.4
 * Author: DailyDine
 * Text Domain: dd-core
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

define( 'DD_CORE_VERSION', '0.5.10' );
define( 'DD_CORE_DIR', plugin_dir_path( __FILE__ ) );
define( 'DD_CORE_DB_VERSION', '2' );

require_once DD_CORE_DIR . 'includes/schema.php';
require_once DD_CORE_DIR . 'includes/store.php';
require_once DD_CORE_DIR . 'includes/csv.php';
require_once DD_CORE_DIR . 'includes/xlsx.php';
require_once DD_CORE_DIR . 'includes/docx.php';
require_once DD_CORE_DIR . 'includes/validator.php';
require_once DD_CORE_DIR . 'includes/importer.php';
require_once DD_CORE_DIR . 'includes/index.php';
require_once DD_CORE_DIR . 'includes/derive.php';
require_once DD_CORE_DIR . 'includes/admin.php';
require_once DD_CORE_DIR . 'includes/blocks.php';
require_once DD_CORE_DIR . 'includes/editor.php';

if ( defined( 'WP_CLI' ) && WP_CLI ) {
	require_once DD_CORE_DIR . 'includes/cli.php';
}

register_activation_hook( __FILE__, array( 'DD_Store', 'install_tables' ) );

add_action( 'plugins_loaded', function () {
	if ( get_option( 'dd_core_db_version' ) !== DD_CORE_DB_VERSION ) {
		DD_Store::install_tables();
	}
} );
