<?php
/**
 * WP-CLI commands.
 *
 * Run them with every other plugin and the theme switched off, so most malware never loads:
 * activate this plugin with "wp --skip-plugins --skip-themes plugin activate exzalted-site-rescuer",
 * then pass --skip-themes and --skip-plugins=<every other active plugin>. See the readme.
 *
 * @package ExZaltedSiteRescuer
 */

defined( 'ABSPATH' ) || exit;

/**
 * Scan and clean a WordPress site for malware from the command line.
 */
class Site_Rescuer_CLI {

	/**
	 * Scan the site for malware and tampering.
	 *
	 * Scanning never changes anything.
	 *
	 * ## OPTIONS
	 *
	 * [--type=<type>]
	 * : full or quick.
	 * ---
	 * default: full
	 * ---
	 *
	 * [--severity=<severity>]
	 * : Lowest severity to list: critical, warning or info.
	 * ---
	 * default: warning
	 * ---
	 *
	 * [--format=<format>]
	 * : table, json, csv, yaml or count.
	 * ---
	 * default: table
	 * ---
	 *
	 * [--fail-on=<severity>]
	 * : Exit with status 1 if anything at this severity or higher is found (critical or warning). Useful for scripts and monitoring.
	 *
	 * ## EXAMPLES
	 *
	 *     # Scan with the theme and two other plugins switched off.
	 *     $ wp --skip-themes --skip-plugins=woocommerce,elementor site-rescuer scan
	 *
	 *     # Quick scan, JSON output, fail when something critical is found.
	 *     $ wp site-rescuer scan --type=quick --format=json --fail-on=critical
	 *
	 * @param array $args       Positional arguments.
	 * @param array $assoc_args Options.
	 */
	public function scan( $args, $assoc_args ) {
		$type   = \WP_CLI\Utils\get_flag_value( $assoc_args, 'type', 'full' );
		$format = \WP_CLI\Utils\get_flag_value( $assoc_args, 'format', 'table' );
		$quiet  = in_array( $format, array( 'json', 'csv', 'yaml', 'count' ), true );

		$p    = Site_Rescuer_Scanner::start( $type, 'cli' );
		$bar  = $quiet ? null : \WP_CLI\Utils\make_progress_bar( __( 'Scanning', 'exzalted-site-rescuer' ), 100 );
		$done = 0;
		while ( empty( $p['finished'] ) ) {
			$p = Site_Rescuer_Scanner::step();
			if ( $bar ) {
				$bar->tick( max( 0, (int) $p['percent'] - $done ) );
				$done = max( $done, (int) $p['percent'] );
			}
		}
		if ( $bar ) {
			$bar->finish();
		}
		$this->show( Site_Rescuer_Util::results(), $assoc_args );
	}

	/**
	 * Show the results of the last scan.
	 *
	 * ## OPTIONS
	 *
	 * [--severity=<severity>]
	 * : Lowest severity to list: critical, warning or info.
	 * ---
	 * default: warning
	 * ---
	 *
	 * [--format=<format>]
	 * : table, json, csv, yaml or count.
	 * ---
	 * default: table
	 * ---
	 *
	 * [--fail-on=<severity>]
	 * : Exit with status 1 if anything at this severity or higher is listed (critical or warning).
	 *
	 * @param array $args       Positional arguments.
	 * @param array $assoc_args Options.
	 */
	public function results( $args, $assoc_args ) {
		$r = Site_Rescuer_Util::results();
		if ( empty( $r['finished'] ) ) {
			WP_CLI::error( __( 'No finished scan yet. Run: wp site-rescuer scan', 'exzalted-site-rescuer' ) );
		}
		$this->show( $r, $assoc_args );
	}

	/**
	 * Repair every critical item from the last scan, exactly like "Fix everything" in the dashboard.
	 *
	 * Everything removed or changed is saved to quarantine first and can be restored.
	 *
	 * ## OPTIONS
	 *
	 * [--skip=<options>]
	 * : Comma-separated cleanup options to leave out (see CLEANUP OPTIONS below).
	 *
	 * [--yes]
	 * : Do not ask for confirmation.
	 *
	 * ## CLEANUP OPTIONS
	 *
	 * plugins, themes, db, code, users, file_edit, salts (add-ons may add more).
	 *
	 * ## EXAMPLES
	 *
	 *     $ wp site-rescuer clean
	 *     $ wp site-rescuer clean --skip=salts,file_edit --yes
	 *
	 * @param array $args       Positional arguments.
	 * @param array $assoc_args Options.
	 */
	public function clean( $args, $assoc_args ) {
		$r = Site_Rescuer_Util::results();
		if ( empty( $r['finished'] ) ) {
			WP_CLI::error( __( 'Run a complete scan first: wp site-rescuer scan', 'exzalted-site-rescuer' ) );
		}
		$skip = array_filter( array_map( 'trim', explode( ',', (string) \WP_CLI\Utils\get_flag_value( $assoc_args, 'skip', '' ) ) ) );
		$opts = Site_Rescuer_Cleaner::option_keys();
		foreach ( $skip as $k ) {
			if ( ! array_key_exists( $k, $opts ) ) {
				/* translators: 1: option name, 2: valid options. */
				WP_CLI::error( sprintf( __( 'Unknown cleanup option "%1$s". Valid options: %2$s', 'exzalted-site-rescuer' ), $k, implode( ', ', array_keys( $opts ) ) ) );
			}
			$opts[ $k ] = 0;
		}
		$c = Site_Rescuer_Util::counts( $r );
		if ( ! $c['critical'] ) {
			WP_CLI::success( __( 'Nothing critical to clean.', 'exzalted-site-rescuer' ) );
			return;
		}
		/* translators: %d: count. */
		WP_CLI::confirm( sprintf( _n( 'Repair %d critical item? Make sure you have a backup.', 'Repair %d critical items? Make sure you have a backup.', $c['critical'], 'exzalted-site-rescuer' ), $c['critical'] ), $assoc_args );

		$p = Site_Rescuer_Cleaner::start( $opts );
		if ( is_wp_error( $p ) ) {
			WP_CLI::error( $p->get_error_message() );
		}
		while ( empty( $p['finished'] ) ) {
			$p = Site_Rescuer_Cleaner::step();
			if ( ! empty( $p['label'] ) && empty( $p['finished'] ) ) {
				WP_CLI::log( '… ' . $p['label'] );
			}
		}
		$errors = 0;
		foreach ( (array) $p['report'] as $m ) {
			if ( 'ok' === $m[0] ) {
				WP_CLI::log( WP_CLI::colorize( '%G✓%n ' ) . $m[1] );
			} elseif ( 'warn' === $m[0] ) {
				WP_CLI::warning( $m[1] );
			} else {
				++$errors;
				WP_CLI::warning( $m[1] );
			}
		}
		if ( $errors ) {
			WP_CLI::error( __( 'Cleanup finished with errors. Review them above, then scan again.', 'exzalted-site-rescuer' ) );
		}
		WP_CLI::success( __( 'Cleanup finished. Run a new scan to confirm the site is clean.', 'exzalted-site-rescuer' ) );
	}

	/**
	 * Show a short status: health score, counts, last and next scan.
	 *
	 * @param array $args       Positional arguments.
	 * @param array $assoc_args Options.
	 */
	public function status( $args, $assoc_args ) {
		$r     = Site_Rescuer_Util::results();
		$c     = Site_Rescuer_Util::counts( $r );
		$score = Site_Rescuer_Util::score( $r );
		$next  = Site_Rescuer_Scheduler::next_run();
		$rows  = array(
			array(
				'field' => __( 'Health score', 'exzalted-site-rescuer' ),
				'value' => null === $score ? '–' : $score . '/100',
			),
			array(
				'field' => __( 'Critical', 'exzalted-site-rescuer' ),
				'value' => $c['critical'],
			),
			array(
				'field' => __( 'To review', 'exzalted-site-rescuer' ),
				'value' => $c['warning'],
			),
			array(
				'field' => __( 'Last scan', 'exzalted-site-rescuer' ),
				'value' => $r['finished'] ? wp_date( 'Y-m-d H:i', $r['finished'] ) . ' (' . $r['type'] . ')' : __( 'never', 'exzalted-site-rescuer' ),
			),
			array(
				'field' => __( 'Next automatic scan', 'exzalted-site-rescuer' ),
				'value' => $next ? wp_date( 'Y-m-d H:i', $next ) : __( 'off', 'exzalted-site-rescuer' ),
			),
			array(
				'field' => __( 'In quarantine', 'exzalted-site-rescuer' ),
				'value' => count( Site_Rescuer_Quarantine::manifest() ),
			),
		);
		\WP_CLI\Utils\format_items( \WP_CLI\Utils\get_flag_value( $assoc_args, 'format', 'table' ), $rows, array( 'field', 'value' ) );
	}

	/**
	 * List, restore or permanently delete quarantine items.
	 *
	 * ## OPTIONS
	 *
	 * <action>
	 * : list, restore or delete.
	 *
	 * [<id>]
	 * : Item id (from `list`). Required for restore and delete.
	 *
	 * [--format=<format>]
	 * : For list: table, json, csv or yaml.
	 * ---
	 * default: table
	 * ---
	 *
	 * [--yes]
	 * : Do not ask for confirmation when deleting.
	 *
	 * ## EXAMPLES
	 *
	 *     $ wp site-rescuer quarantine list
	 *     $ wp site-rescuer quarantine restore 20261215-010203-abc123
	 *
	 * @param array $args       Positional arguments.
	 * @param array $assoc_args Options.
	 */
	public function quarantine( $args, $assoc_args ) {
		$action = isset( $args[0] ) ? $args[0] : 'list';
		$id     = isset( $args[1] ) ? $args[1] : '';
		$m      = Site_Rescuer_Quarantine::manifest();
		if ( 'list' === $action ) {
			$rows = array();
			foreach ( $m as $bid => $b ) {
				$rows[] = array(
					'id'    => $bid,
					'kind'  => $b['kind'],
					'label' => $b['label'],
					'files' => count( (array) $b['files'] ),
					'db'    => count( (array) $b['db'] ),
					'time'  => wp_date( 'Y-m-d H:i', $b['time'] ),
				);
			}
			\WP_CLI\Utils\format_items( \WP_CLI\Utils\get_flag_value( $assoc_args, 'format', 'table' ), $rows, array( 'id', 'kind', 'label', 'files', 'db', 'time' ) );
			return;
		}
		if ( ! $id || ! isset( $m[ $id ] ) ) {
			WP_CLI::error( __( 'Give a valid item id. See: wp site-rescuer quarantine list', 'exzalted-site-rescuer' ) );
		}
		if ( 'restore' === $action ) {
			$res = Site_Rescuer_Quarantine::restore( $id );
			if ( is_wp_error( $res ) ) {
				WP_CLI::error( $res->get_error_message() );
			}
			/* translators: %s: item label. */
			WP_CLI::success( sprintf( __( 'Restored: %s', 'exzalted-site-rescuer' ), $m[ $id ]['label'] ) );
		} elseif ( 'delete' === $action ) {
			/* translators: %s: item label. */
			WP_CLI::confirm( sprintf( __( 'Permanently delete "%s"?', 'exzalted-site-rescuer' ), $m[ $id ]['label'] ), $assoc_args );
			Site_Rescuer_Quarantine::delete( $id );
			WP_CLI::success( __( 'Deleted.', 'exzalted-site-rescuer' ) );
		} else {
			WP_CLI::error( __( 'Action must be list, restore or delete.', 'exzalted-site-rescuer' ) );
		}
	}

	/**
	 * Print issues and handle --fail-on.
	 *
	 * @param array $r          Results.
	 * @param array $assoc_args Options.
	 */
	private function show( $r, $assoc_args ) {
		$rank   = array(
			'info'     => 0,
			'warning'  => 1,
			'critical' => 2,
		);
		$min    = \WP_CLI\Utils\get_flag_value( $assoc_args, 'severity', 'warning' );
		$min    = isset( $rank[ $min ] ) ? $rank[ $min ] : 1;
		$format = \WP_CLI\Utils\get_flag_value( $assoc_args, 'format', 'table' );
		$rows   = array();
		foreach ( $r['issues'] as $i ) {
			if ( $rank[ $i['severity'] ] < $min ) {
				continue;
			}
			$rows[] = array(
				'severity' => $i['severity'],
				'area'     => $i['category'],
				'finding'  => $i['title'],
				'location' => $i['path'] ? $i['path'] . ( $i['line'] ? ':' . $i['line'] : '' ) : $i['ref'],
				'auto_fix' => ( 'critical' === $i['severity'] && $i['fix'] && 'manual' !== $i['fix'] ) ? 'yes' : 'no',
			);
		}
		usort(
			$rows,
			function ( $a, $b ) use ( $rank ) {
				return $rank[ $b['severity'] ] - $rank[ $a['severity'] ];
			}
		);
		$c = Site_Rescuer_Util::counts( $r );
		if ( 'table' === $format ) {
			if ( $rows ) {
				\WP_CLI\Utils\format_items( 'table', $rows, array( 'severity', 'area', 'finding', 'location', 'auto_fix' ) );
			}
			/* translators: 1: critical, 2: warnings, 3: info, 4: score. */
			$summary = sprintf( __( '%1$d critical, %2$d to review, %3$d info. Health score %4$s/100.', 'exzalted-site-rescuer' ), $c['critical'], $c['warning'], $c['info'], (string) Site_Rescuer_Util::score( $r ) );
			if ( $c['critical'] ) {
				WP_CLI::warning( $summary . ' ' . __( 'Run: wp site-rescuer clean', 'exzalted-site-rescuer' ) );
			} else {
				WP_CLI::success( $summary );
			}
		} else {
			\WP_CLI\Utils\format_items( $format, $rows, array( 'severity', 'area', 'finding', 'location', 'auto_fix' ) );
		}
		$fail = \WP_CLI\Utils\get_flag_value( $assoc_args, 'fail-on', '' );
		if ( ( 'critical' === $fail && $c['critical'] ) || ( 'warning' === $fail && ( $c['critical'] || $c['warning'] ) ) ) {
			WP_CLI::halt( 1 );
		}
	}
}
