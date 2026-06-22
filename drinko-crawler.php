<?php
/**
 * Plugin Name: Drinko Crawler
 * Plugin URI:  https://drinko.com.br
 * Description: Crawla Wine, Evino, Carrefour, Decanter e Descorcha. Detecta produtos novos e atualiza preços.
 * Version:     1.6.3
 * Author:      Drinko
 * Text Domain: drinko-crawler
 */

defined( 'ABSPATH' ) || exit;

define( 'DRINKO_CRAWLER_VERSION', '1.6.3' );
define( 'DRINKO_CRAWLER_DIR',     plugin_dir_path( __FILE__ ) );
define( 'DRINKO_CRAWLER_URL',     plugin_dir_url( __FILE__ ) );
define( 'DRINKO_CRAWLER_TABLE',   'drinko_crawl_results' );

require_once DRINKO_CRAWLER_DIR . 'includes/class-stores.php';
require_once DRINKO_CRAWLER_DIR . 'includes/class-fetcher.php';
require_once DRINKO_CRAWLER_DIR . 'includes/class-parser.php';
require_once DRINKO_CRAWLER_DIR . 'includes/class-importer.php';
require_once DRINKO_CRAWLER_DIR . 'includes/class-feed-importer.php';
require_once DRINKO_CRAWLER_DIR . 'includes/class-admin.php';

register_activation_hook( __FILE__, [ 'Drinko_Crawler_Admin', 'activate' ] );
register_deactivation_hook( __FILE__, [ 'Drinko_Crawler_Admin', 'deactivate' ] );

add_action( 'plugins_loaded', function () {
    Drinko_Crawler_Admin::init();
} );

// AJAX handlers
add_action( 'wp_ajax_drinko_run_crawl',    [ 'Drinko_Crawler_Admin', 'ajax_run_crawl' ] );
add_action( 'wp_ajax_drinko_import_row',   [ 'Drinko_Crawler_Admin', 'ajax_import_row' ] );
add_action( 'wp_ajax_drinko_update_price', [ 'Drinko_Crawler_Admin', 'ajax_update_price' ] );
add_action( 'wp_ajax_drinko_dismiss_row',  [ 'Drinko_Crawler_Admin', 'ajax_dismiss_row' ] );
add_action( 'wp_ajax_drinko_clear_results','Drinko_Crawler_Admin::ajax_clear_results' );
add_action( 'wp_ajax_drinko_bulk_delete',   [ 'Drinko_Crawler_Admin', 'ajax_bulk_delete' ] );
add_action( 'wp_ajax_drinko_bulk_import',   [ 'Drinko_Crawler_Admin', 'ajax_bulk_import' ] );
