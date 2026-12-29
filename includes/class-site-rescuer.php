<?php
/**
 * Main plugin class: bootstrap, settings and capability helpers.
 *
 * @package ExZaltedSiteRescuer
 */

defined( 'ABSPATH' ) || exit;

/**
 * Bootstrap.
 */
final class Site_Rescuer {

	const OPT_SETTINGS = 'site_rescuer_settings';

	/**
	 * Singleton instance.
	 *
	 * @var Site_Rescuer|null
	 */
	private static $instance = null;

	/**
	 * Get the plugin instance.
	 *
	 * @return Site_Rescuer
	 */
	public static function instance() {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	/**
	 * Wire up hooks.
	 */
	private function __construct() {
		Site_Rescuer_Scheduler::init();
		Site_Rescuer_Integrations::init();
		if ( is_admin() ) {
			Site_Rescuer_Ajax::init();
			Site_Rescuer_Admin::init();
		}
		/**
		 * Fires when Site Rescuer is loaded. Add-ons should hook here.
		 *
		 * @since 1.0.0
		 */
		add_action( 'plugins_loaded', array( __CLASS__, 'loaded' ), 20 );
	}

	/**
	 * Fire the loaded action.
	 */
	public static function loaded() {
		do_action( 'site_rescuer_loaded', SITE_RESCUER_VERSION );
	}

	/**
	 * Default settings.
	 *
	 * @return array
	 */
	public static function defaults() {
		return apply_filters(
			'site_rescuer_settings_defaults',
			array(
				'schedule'       => 'off',
				'email'          => get_option( 'admin_email' ),
				'email_when'     => 'issues',
				'max_file_mb'    => 4,
				'scan_db'        => 1,
				'scan_media'     => 1,
				'skip_paths'     => '',
				'keep_on_delete' => 0,
			)
		);
	}

	/**
	 * Current settings merged with defaults.
	 *
	 * @param string|null $key Optional single key.
	 * @return mixed
	 */
	public static function settings( $key = null ) {
		$s = wp_parse_args( (array) get_option( self::OPT_SETTINGS, array() ), self::defaults() );
		if ( null !== $key ) {
			return isset( $s[ $key ] ) ? $s[ $key ] : null;
		}
		return $s;
	}

	/**
	 * Capability required to use the plugin.
	 *
	 * @return string
	 */
	public static function cap() {
		return is_multisite() ? 'manage_network_options' : 'manage_options';
	}

	/**
	 * Whether the current user may use the plugin on this screen.
	 *
	 * @return bool
	 */
	public static function can() {
		if ( is_multisite() && ! is_main_site() ) {
			return false;
		}
		return current_user_can( self::cap() );
	}

	/**
	 * Activation.
	 */
	public static function activate() {
		if ( false === get_option( self::OPT_SETTINGS ) ) {
			add_option( self::OPT_SETTINGS, self::defaults(), '', false );
		}
		Site_Rescuer_Scheduler::reschedule();
		Site_Rescuer_Quarantine::harden();
	}

	/**
	 * Deactivation.
	 */
	public static function deactivate() {
		Site_Rescuer_Scheduler::unschedule();
		delete_option( Site_Rescuer_Scanner::STATE );
		delete_option( Site_Rescuer_Cleaner::STATE );
	}
}
