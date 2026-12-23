<?php
/**
 * Plugin Name:       Rizamo: Social Media Auto Post and Scheduler for Blogs and WooCommerce
 * Description:       Share your posts and WooCommerce products on Instagram, Facebook, TikTok, Threads, LinkedIn, YouTube, Google Business, X, Bluesky, Telegram and Discord when they go live, with a caption for each network.
 * Version:           1.2.2
 * Requires at least: 6.4
 * Requires PHP:      7.4
 * Author:            Rizamo
 * Author URI:        https://rizamo.com
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       rizamo
 * WC requires at least: 8.0
 * WC tested up to:   11.3
 *
 * @package Rizamo
 */

defined( 'ABSPATH' ) || exit;

define( 'RIZAMO_VERSION', '1.2.2' );
define( 'RIZAMO_FILE', __FILE__ );
define( 'RIZAMO_DIR', plugin_dir_path( __FILE__ ) );
define( 'RIZAMO_URL', plugin_dir_url( __FILE__ ) );

require_once RIZAMO_DIR . 'includes/class-rizamo-networks.php';
require_once RIZAMO_DIR . 'includes/class-rizamo-api.php';
require_once RIZAMO_DIR . 'includes/class-rizamo-settings.php';
require_once RIZAMO_DIR . 'includes/class-rizamo-discord.php';
require_once RIZAMO_DIR . 'includes/class-rizamo-captions.php';
require_once RIZAMO_DIR . 'includes/class-rizamo-post-data.php';
require_once RIZAMO_DIR . 'includes/class-rizamo-queue.php';
require_once RIZAMO_DIR . 'includes/class-rizamo-publisher.php';
require_once RIZAMO_DIR . 'includes/class-rizamo-drafts.php';
require_once RIZAMO_DIR . 'includes/class-rizamo-rest.php';
require_once RIZAMO_DIR . 'includes/class-rizamo-editor.php';
require_once RIZAMO_DIR . 'includes/class-rizamo-meta-box.php';
require_once RIZAMO_DIR . 'includes/class-rizamo-admin-settings.php';
require_once RIZAMO_DIR . 'includes/class-rizamo-list-column.php';
require_once RIZAMO_DIR . 'includes/class-rizamo-woocommerce.php';

register_activation_hook( __FILE__, array( 'Rizamo_Settings', 'activate' ) );
register_deactivation_hook( __FILE__, array( 'Rizamo_Queue', 'deactivate' ) );

add_action( 'plugins_loaded', 'rizamo_boot' );

/**
 * Starts every part of the plugin once WordPress and other plugins are loaded.
 */
function rizamo_boot() {
	Rizamo_Post_Data::init();
	Rizamo_Queue::init();
	Rizamo_Publisher::init();
	Rizamo_Drafts::init();
	Rizamo_Rest::init();
	Rizamo_Editor::init();
	Rizamo_Meta_Box::init();
	Rizamo_Admin_Settings::init();
	Rizamo_List_Column::init();
	Rizamo_WooCommerce::init();
}
