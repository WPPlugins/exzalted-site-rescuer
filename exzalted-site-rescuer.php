<?php
/**
 * Plugin Name:       ExZalted Site Rescuer
 * Plugin URI:        https://exzalted.com/site-rescuer
 * Description:       Free malware scanner and one-click cleaner. Verifies WordPress core, plugins and themes against wordpress.org, finds backdoors and injected code in files and the database, and repairs the site safely with full restore.
 * Version:           1.0.0
 * Requires at least: 6.3
 * Requires PHP:      7.4
 * Author:            ExZalted
 * Author URI:        https://exzalted.com/
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       exzalted-site-rescuer
 *
 * @package ExZaltedSiteRescuer
 */

defined( 'ABSPATH' ) || exit;

define( 'SITE_RESCUER_VERSION', '1.0.0' );
define( 'SITE_RESCUER_FILE', __FILE__ );
define( 'SITE_RESCUER_DIR', plugin_dir_path( __FILE__ ) );
define( 'SITE_RESCUER_URL', plugin_dir_url( __FILE__ ) );

require_once SITE_RESCUER_DIR . 'includes/class-site-rescuer.php';
require_once SITE_RESCUER_DIR . 'includes/class-site-rescuer-util.php';
require_once SITE_RESCUER_DIR . 'includes/class-site-rescuer-signatures.php';
require_once SITE_RESCUER_DIR . 'includes/class-site-rescuer-quarantine.php';
require_once SITE_RESCUER_DIR . 'includes/class-site-rescuer-scanner.php';
require_once SITE_RESCUER_DIR . 'includes/class-site-rescuer-cleaner.php';
require_once SITE_RESCUER_DIR . 'includes/class-site-rescuer-scheduler.php';
require_once SITE_RESCUER_DIR . 'includes/class-site-rescuer-integrations.php';
require_once SITE_RESCUER_DIR . 'includes/class-site-rescuer-ajax.php';
require_once SITE_RESCUER_DIR . 'includes/class-site-rescuer-admin.php';

register_activation_hook( __FILE__, array( 'Site_Rescuer', 'activate' ) );
register_deactivation_hook( __FILE__, array( 'Site_Rescuer', 'deactivate' ) );

Site_Rescuer::instance();

if ( defined( 'WP_CLI' ) && WP_CLI && class_exists( 'WP_CLI' ) ) {
	require_once SITE_RESCUER_DIR . 'includes/class-site-rescuer-cli.php';
	WP_CLI::add_command( 'site-rescuer', 'Site_Rescuer_CLI' );
}
