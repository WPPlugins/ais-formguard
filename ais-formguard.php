<?php
/**
 * Plugin Name: AIS FormGuard
 * Description: Easy-setup spam protection for Contact Form 7. Blocks bots, auto-blocks attack sources, and tags sales emails instead of blocking them.
 * Version:     1.0.1
 * Requires at least: 7.1
 * Requires PHP: 8.1
 * Author:      AIStream Corporation
 * Author URI:  https://www.aistream.co.jp/
 * Plugin URI:  https://www.aistream.co.jp/ais-form-guard/
 * Requires Plugins: contact-form-7
 * License:     GPL v2 or later
 * License URI: https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain: ais-formguard
 *
 * @package AIS_FormGuard
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

define( 'AISFG_VERSION', '1.0.1' );
define( 'AISFG_DIR', plugin_dir_path( __FILE__ ) );
define( 'AISFG_SLUG', 'ais-formguard' );

require_once AISFG_DIR . 'includes/class-aisfg-settings.php';
require_once AISFG_DIR . 'includes/class-aisfg-ban.php';
require_once AISFG_DIR . 'includes/class-aisfg-logger.php';
require_once AISFG_DIR . 'includes/class-aisfg-cloud.php';
require_once AISFG_DIR . 'includes/class-aisfg-guard.php';
require_once AISFG_DIR . 'includes/class-aisfg-env.php';
require_once AISFG_DIR . 'includes/class-aisfg-report.php';
require_once AISFG_DIR . 'admin/class-aisfg-admin.php';

register_activation_hook( __FILE__, array( 'AISFG_Logger', 'install' ) );
register_deactivation_hook(
	__FILE__,
	function () {
		wp_clear_scheduled_hook( 'aisfg_purge' );
		wp_clear_scheduled_hook( 'aisfg_weekly_report' );
	}
);

add_action(
	'plugins_loaded',
	function () {
		AISFG_Logger::init();
		AISFG_Report::init();
		AISFG_Cloud::init();
		if ( is_admin() ) {
			AISFG_Admin::init();
		}
		// Contact Form 7 が有効な場合のみ防御を有効化.
		if ( defined( 'WPCF7_VERSION' ) ) {
			AISFG_Guard::init();
		}
	}
);
