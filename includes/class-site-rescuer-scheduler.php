<?php
/**
 * Scheduled scans (WP-Cron) and email reports.
 *
 * @package ExZaltedSiteRescuer
 */

defined( 'ABSPATH' ) || exit;

/**
 * Scheduler.
 */
class Site_Rescuer_Scheduler {

	const HOOK          = 'site_rescuer_scheduled_scan';
	const HOOK_CONTINUE = 'site_rescuer_continue_scan';

	/**
	 * Hooks.
	 */
	public static function init() {
		add_action( self::HOOK, array( __CLASS__, 'run' ) );
		add_action( self::HOOK_CONTINUE, array( __CLASS__, 'process' ) );
		add_action( 'site_rescuer_scan_finished', array( __CLASS__, 'maybe_email' ) );
		add_action( 'update_option_' . Site_Rescuer::OPT_SETTINGS, array( __CLASS__, 'reschedule' ) );
	}

	/**
	 * (Re)create the recurring event from settings.
	 */
	public static function reschedule() {
		self::unschedule();
		$freq = Site_Rescuer::settings( 'schedule' );
		if ( 'off' !== $freq && array_key_exists( $freq, self::frequencies() ) && array_key_exists( $freq, wp_get_schedules() ) ) {
			// Run at a quiet hour: 03:00 site time tomorrow.
			$first = new DateTime( 'tomorrow 03:00', wp_timezone() );
			wp_schedule_event( $first->getTimestamp(), $freq, self::HOOK );
		}
	}

	/**
	 * Scan frequencies offered in Settings. Keys must be WP-Cron schedule names (or "off").
	 *
	 * @return array key => label.
	 */
	public static function frequencies() {
		/**
		 * Filter the automatic scan frequencies. Register the matching WP-Cron schedule with the
		 * cron_schedules filter when adding one (for example "hourly" already exists in core).
		 *
		 * @param array $freq key => label.
		 */
		return (array) apply_filters(
			'site_rescuer_scan_frequencies',
			array(
				'off'    => __( 'Never (manual only)', 'exzalted-site-rescuer' ),
				'daily'  => __( 'Every day', 'exzalted-site-rescuer' ),
				'weekly' => __( 'Every week', 'exzalted-site-rescuer' ),
			)
		);
	}

	/**
	 * Remove all events.
	 */
	public static function unschedule() {
		wp_clear_scheduled_hook( self::HOOK );
		wp_clear_scheduled_hook( self::HOOK_CONTINUE );
	}

	/**
	 * Next scheduled run (timestamp) or 0.
	 *
	 * @return int
	 */
	public static function next_run() {
		return (int) wp_next_scheduled( self::HOOK );
	}

	/**
	 * Start a scheduled scan.
	 */
	public static function run() {
		if ( Site_Rescuer_Scanner::running() ) {
			return; // Someone is scanning right now.
		}
		Site_Rescuer_Scanner::start( 'full', 'scheduled' );
		self::process();
	}

	/**
	 * Run scan steps for up to ~20 seconds, then continue in a later cron request.
	 */
	public static function process() {
		$state = get_option( Site_Rescuer_Scanner::STATE );
		if ( ! is_array( $state ) || 'scheduled' !== $state['origin'] ) {
			return;
		}
		$start = microtime( true );
		do {
			$p = Site_Rescuer_Scanner::step();
		} while ( ! $p['finished'] && ( microtime( true ) - $start ) < 20 );

		if ( ! $p['finished'] && ! wp_next_scheduled( self::HOOK_CONTINUE ) ) {
			wp_schedule_single_event( time() + 30, self::HOOK_CONTINUE );
		}
	}

	/**
	 * Email the result of a scheduled scan.
	 *
	 * @param array $r Results.
	 */
	public static function maybe_email( $r ) {
		if ( 'scheduled' !== $r['origin'] ) {
			return;
		}
		/**
		 * Fires after every scheduled scan, before the email is considered. Use it for other
		 * alert channels (Slack, webhooks, SMS).
		 *
		 * @param array $results Results.
		 * @param array $counts  Severity counts.
		 */
		do_action( 'site_rescuer_scheduled_report', $r, Site_Rescuer_Util::counts( $r ) );
		$to = sanitize_email( (string) Site_Rescuer::settings( 'email' ) );
		$c  = Site_Rescuer_Util::counts( $r );
		if ( ! $to || ( 'issues' === Site_Rescuer::settings( 'email_when' ) && ! $c['critical'] && ! $c['warning'] ) ) {
			return;
		}
		$site = wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES );
		if ( $c['critical'] ) {
			/* translators: 1: site name, 2: count. */
			$subject = sprintf( _n( '[%1$s] Site Rescuer found %2$d critical security problem', '[%1$s] Site Rescuer found %2$d critical security problems', $c['critical'], 'exzalted-site-rescuer' ), $site, $c['critical'] );
		} elseif ( $c['warning'] ) {
			/* translators: 1: site name, 2: count. */
			$subject = sprintf( _n( '[%1$s] Site Rescuer: %2$d item needs review', '[%1$s] Site Rescuer: %2$d items need review', $c['warning'], 'exzalted-site-rescuer' ), $site, $c['warning'] );
		} else {
			/* translators: %s: site name. */
			$subject = sprintf( __( '[%s] Site Rescuer: no problems found', 'exzalted-site-rescuer' ), $site );
		}

		$lines   = array();
		$lines[] = sprintf(
			/* translators: 1: site URL, 2: critical, 3: warnings. */
			__( 'The scheduled scan of %1$s finished: %2$d critical, %3$d warnings.', 'exzalted-site-rescuer' ),
			home_url(),
			$c['critical'],
			$c['warning']
		);
		$lines[] = '';
		$n       = 0;
		foreach ( $r['issues'] as $i ) {
			if ( 'info' === $i['severity'] || ++$n > 25 ) {
				continue;
			}
			$lines[] = '• [' . strtoupper( $i['severity'] ) . '] ' . $i['title'] . ( $i['path'] ? ' — ' . $i['path'] : '' );
		}
		$lines[] = '';
		$lines[] = __( 'Review and fix:', 'exzalted-site-rescuer' ) . ' ' . Site_Rescuer_Admin::url( 'results' );
		$lines[] = '';
		$lines[] = __( 'You receive this because scheduled scans are on in Site Rescuer → Settings.', 'exzalted-site-rescuer' );

		/**
		 * Filter the scan report email. Return false to send nothing.
		 *
		 * @param array|false $mail    array( to, subject, message, headers ).
		 * @param array       $results Results.
		 */
		$mail = apply_filters(
			'site_rescuer_report_email',
			array(
				'to'      => $to,
				'subject' => $subject,
				'message' => implode( "\n", $lines ),
				'headers' => array(),
			),
			$r
		);
		if ( is_array( $mail ) ) {
			wp_mail( $mail['to'], $mail['subject'], $mail['message'], $mail['headers'] );
		}
	}
}
