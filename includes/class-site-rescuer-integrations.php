<?php
/**
 * Site Health test and Dashboard widget.
 *
 * @package ExZaltedSiteRescuer
 */

defined( 'ABSPATH' ) || exit;

/**
 * Integrations.
 */
class Site_Rescuer_Integrations {

	/**
	 * Hooks.
	 */
	public static function init() {
		add_filter( 'site_status_tests', array( __CLASS__, 'site_health' ) );
		add_action( 'wp_dashboard_setup', array( __CLASS__, 'dashboard_widget' ) );
	}

	/**
	 * Register the Site Health test.
	 *
	 * @param array $tests Tests.
	 * @return array
	 */
	public static function site_health( $tests ) {
		$tests['direct']['site_rescuer'] = array(
			'label' => __( 'Malware scan status', 'exzalted-site-rescuer' ),
			'test'  => array( __CLASS__, 'site_health_test' ),
		);
		return $tests;
	}

	/**
	 * Site Health test result.
	 *
	 * @return array
	 */
	public static function site_health_test() {
		$r      = Site_Rescuer_Util::results();
		$c      = Site_Rescuer_Util::counts( $r );
		$result = array(
			'label'       => __( 'No malware found in the last scan', 'exzalted-site-rescuer' ),
			'status'      => 'good',
			'badge'       => array(
				'label' => __( 'Security', 'exzalted-site-rescuer' ),
				'color' => 'blue',
			),
			'description' => '<p>' . esc_html__( 'Site Rescuer verified your files and database and found no critical problems.', 'exzalted-site-rescuer' ) . '</p>',
			'actions'     => sprintf( '<p><a href="%s">%s</a></p>', esc_url( Site_Rescuer_Admin::url() ), esc_html__( 'Open Site Rescuer', 'exzalted-site-rescuer' ) ),
			'test'        => 'site_rescuer',
		);
		if ( empty( $r['finished'] ) ) {
			$result['status']      = 'recommended';
			$result['label']       = __( 'Your site has not been scanned for malware yet', 'exzalted-site-rescuer' );
			$result['description'] = '<p>' . esc_html__( 'Run a scan to verify WordPress core, plugins, themes and the database.', 'exzalted-site-rescuer' ) . '</p>';
		} elseif ( $c['critical'] ) {
			$result['status'] = 'critical';
			/* translators: %d: count. */
			$result['label']       = sprintf( _n( 'Site Rescuer found %d critical security problem', 'Site Rescuer found %d critical security problems', $c['critical'], 'exzalted-site-rescuer' ), $c['critical'] );
			$result['description'] = '<p>' . esc_html__( 'Malicious or tampered code was found. Open Site Rescuer and use Fix everything.', 'exzalted-site-rescuer' ) . '</p>';
		} elseif ( $r['finished'] < time() - 30 * DAY_IN_SECONDS ) {
			$result['status']      = 'recommended';
			$result['label']       = __( 'Your last malware scan is more than 30 days old', 'exzalted-site-rescuer' );
			$result['description'] = '<p>' . esc_html__( 'Turn on scheduled scans in Site Rescuer → Settings to stay protected automatically.', 'exzalted-site-rescuer' ) . '</p>';
		}
		return $result;
	}

	/**
	 * Register the Dashboard widget.
	 */
	public static function dashboard_widget() {
		if ( ! Site_Rescuer::can() ) {
			return;
		}
		wp_add_dashboard_widget( 'site_rescuer_widget', esc_html__( 'ExZalted Site Rescuer', 'exzalted-site-rescuer' ), array( __CLASS__, 'render_widget' ) );
	}

	/**
	 * Render the Dashboard widget.
	 */
	public static function render_widget() {
		$r     = Site_Rescuer_Util::results();
		$c     = Site_Rescuer_Util::counts( $r );
		$score = Site_Rescuer_Util::score( $r );
		if ( null === $score ) {
			$status = __( 'Not scanned yet', 'exzalted-site-rescuer' );
			$tone   = '#996800';
		} elseif ( $c['critical'] ) {
			/* translators: %d: count. */
			$status = sprintf( _n( '%d critical problem', '%d critical problems', $c['critical'], 'exzalted-site-rescuer' ), $c['critical'] );
			$tone   = '#b32d2e';
		} else {
			$status = __( 'No critical problems', 'exzalted-site-rescuer' );
			$tone   = '#00701a';
		}
		echo '<p style="font-size:15px;margin:0 0 6px"><strong style="color:' . esc_attr( $tone ) . '">' . esc_html( $status ) . '</strong>';
		if ( null !== $score ) {
			/* translators: %d: score. */
			echo ' &middot; ' . esc_html( sprintf( __( 'Health score %d/100', 'exzalted-site-rescuer' ), $score ) );
		}
		echo '</p>';
		if ( ! empty( $r['finished'] ) ) {
			/* translators: %s: human time difference. */
			echo '<p style="margin:0 0 10px;color:#646970">' . esc_html( sprintf( __( 'Last scan %s ago', 'exzalted-site-rescuer' ), human_time_diff( $r['finished'] ) ) ) . '</p>';
		}
		echo '<a class="button button-primary" href="' . esc_url( Site_Rescuer_Admin::url() ) . '">' . esc_html__( 'Open Site Rescuer', 'exzalted-site-rescuer' ) . '</a>';
	}
}
