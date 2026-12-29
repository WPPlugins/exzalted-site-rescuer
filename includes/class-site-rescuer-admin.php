<?php
/**
 * Admin screen: menu, assets, settings, report export and page rendering.
 *
 * @package ExZaltedSiteRescuer
 */

defined( 'ABSPATH' ) || exit;

/**
 * Admin UI.
 */
class Site_Rescuer_Admin {

	const SLUG = 'exzalted-site-rescuer';

	/**
	 * Hooks.
	 */
	public static function init() {
		add_action( 'admin_menu', array( __CLASS__, 'menu' ) );
		add_action( 'admin_init', array( __CLASS__, 'register_settings' ) );
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'assets' ) );
		add_action( 'admin_post_site_rescuer_export', array( __CLASS__, 'export' ) );
		add_filter( 'plugin_action_links_' . plugin_basename( SITE_RESCUER_FILE ), array( __CLASS__, 'action_links' ) );
	}

	/**
	 * URL of a tab.
	 *
	 * @param string $tab Tab.
	 * @return string
	 */
	public static function url( $tab = '' ) {
		$url = admin_url( 'admin.php?page=' . self::SLUG );
		return $tab ? add_query_arg( 'tab', $tab, $url ) : $url;
	}

	/**
	 * Admin menu.
	 */
	public static function menu() {
		if ( ! Site_Rescuer::can() ) {
			return;
		}
		$r     = Site_Rescuer_Util::results();
		$c     = Site_Rescuer_Util::counts( $r );
		$title = __( 'ExZalted Site Rescuer', 'exzalted-site-rescuer' );
		$menu  = __( 'Site Rescuer', 'exzalted-site-rescuer' );
		if ( $c['critical'] ) {
			$menu .= ' <span class="awaiting-mod">' . (int) $c['critical'] . '</span>';
		}
		add_menu_page( $title, $menu, Site_Rescuer::cap(), self::SLUG, array( __CLASS__, 'render' ), 'dashicons-shield-alt', 80 );
	}

	/**
	 * Settings link on the Plugins screen.
	 *
	 * @param array $links Links.
	 * @return array
	 */
	public static function action_links( $links ) {
		array_unshift( $links, '<a href="' . esc_url( self::url() ) . '">' . esc_html__( 'Scan & clean', 'exzalted-site-rescuer' ) . '</a>' );
		return $links;
	}

	/**
	 * Tabs.
	 *
	 * @return array
	 */
	public static function tabs() {
		$tabs = array(
			'dashboard'  => array( __( 'Dashboard', 'exzalted-site-rescuer' ), 'dashicons-chart-pie' ),
			'results'    => array( __( 'Scan results', 'exzalted-site-rescuer' ), 'dashicons-search' ),
			'quarantine' => array( __( 'Quarantine', 'exzalted-site-rescuer' ), 'dashicons-archive' ),
			'settings'   => array( __( 'Settings', 'exzalted-site-rescuer' ), 'dashicons-admin-generic' ),
			'activity'   => array( __( 'Activity', 'exzalted-site-rescuer' ), 'dashicons-backup' ),
			'help'       => array( __( 'Help', 'exzalted-site-rescuer' ), 'dashicons-sos' ),
		);
		/**
		 * Filter the admin tabs: slug => array( label, dashicon class ). Render custom tabs with
		 * the site_rescuer_render_tab_{slug} action.
		 */
		return apply_filters( 'site_rescuer_admin_tabs', $tabs );
	}

	/**
	 * Enqueue assets on our screen only.
	 *
	 * @param string $hook Hook suffix.
	 */
	public static function assets( $hook ) {
		if ( 'toplevel_page_' . self::SLUG !== $hook ) {
			return;
		}
		wp_enqueue_style( 'site-rescuer', SITE_RESCUER_URL . 'assets/css/admin.css', array(), SITE_RESCUER_VERSION );
		wp_enqueue_script( 'site-rescuer', SITE_RESCUER_URL . 'assets/js/admin.js', array(), SITE_RESCUER_VERSION, true );
		/**
		 * Fires after Site Rescuer's assets are enqueued on its screen. Depend on the
		 * "site-rescuer" script/style handles to extend the UI.
		 */
		do_action( 'site_rescuer_enqueue_assets' );
		$state = get_option( Site_Rescuer_Scanner::STATE );
		wp_localize_script(
			'site-rescuer',
			'SiteRescuer',
			array(
				'ajax'    => admin_url( 'admin-ajax.php' ),
				'nonce'   => wp_create_nonce( 'site_rescuer' ),
				'login'   => wp_login_url( self::url() ),
				'results' => self::url( 'results' ),
				'resume'  => is_array( $state ) && ! empty( $state['queue'] ) && 'manual' === $state['origin'],
				'i18n'    => array(
					'scanning'        => __( 'Scanning your site', 'exzalted-site-rescuer' ),
					'cleaning'        => __( 'Cleaning your site', 'exzalted-site-rescuer' ),
					'starting'        => __( 'Starting…', 'exzalted-site-rescuer' ),
					'retrying'        => __( 'Connection problem, retrying…', 'exzalted-site-rescuer' ),
					'stopped'         => __( 'Stopped:', 'exzalted-site-rescuer' ),
					'badResponse'     => __( 'The server returned an unexpected response (possibly a PHP error or timeout).', 'exzalted-site-rescuer' ),
					'scanDone'        => __( 'Scan complete. Loading results…', 'exzalted-site-rescuer' ),
					'cleanDone'       => __( 'Cleanup finished', 'exzalted-site-rescuer' ),
					'relogin'         => __( 'Security keys were rotated, so everyone (including any attacker) has been logged out. Log in again, then run a new scan to confirm the site is clean.', 'exzalted-site-rescuer' ),
					'rescan'          => __( 'Run a new scan to confirm the site is clean.', 'exzalted-site-rescuer' ),
					'loginAgain'      => __( 'Log in again', 'exzalted-site-rescuer' ),
					'scanAgain'       => __( 'Run a new scan', 'exzalted-site-rescuer' ),
					'confirmStop'     => __( 'Stop the scan? Results so far will be discarded.', 'exzalted-site-rescuer' ),
					'confirmQ'        => __( 'Move the selected file(s) to quarantine? You can restore them at any time.', 'exzalted-site-rescuer' ),
					'confirmRestore'  => __( 'Put everything in this item back exactly as it was?', 'exzalted-site-rescuer' ),
					'confirmDelete'   => __( 'Delete this item permanently? This cannot be undone.', 'exzalted-site-rescuer' ),
					'confirmEmpty'    => __( 'Permanently delete everything in quarantine? This cannot be undone.', 'exzalted-site-rescuer' ),
					'confirmClearLog' => __( 'Clear the activity log?', 'exzalted-site-rescuer' ),
					'quarantined'     => __( 'Quarantined', 'exzalted-site-rescuer' ),
					'ignored'         => __( 'Ignored', 'exzalted-site-rescuer' ),
					'loading'         => __( 'Loading…', 'exzalted-site-rescuer' ),
					'leave'           => __( 'A task is still running. Leave anyway?', 'exzalted-site-rescuer' ),
					'noneSelected'    => __( 'Select at least one item first.', 'exzalted-site-rescuer' ),
					'line'            => __( 'line', 'exzalted-site-rescuer' ),
				),
			)
		);
	}

	/* =============================================================== settings */

	/**
	 * Register settings.
	 */
	public static function register_settings() {
		register_setting(
			'site_rescuer',
			Site_Rescuer::OPT_SETTINGS,
			array(
				'type'              => 'array',
				'sanitize_callback' => array( __CLASS__, 'sanitize_settings' ),
				'default'           => Site_Rescuer::defaults(),
			)
		);
	}

	/**
	 * Sanitize settings.
	 *
	 * @param mixed $in Input.
	 * @return array
	 */
	public static function sanitize_settings( $in ) {
		$in  = is_array( $in ) ? $in : array();
		$d   = Site_Rescuer::defaults();
		$out = array(
			'schedule'       => isset( $in['schedule'] ) && array_key_exists( $in['schedule'], Site_Rescuer_Scheduler::frequencies() ) ? $in['schedule'] : 'off',
			'email'          => isset( $in['email'] ) && is_email( $in['email'] ) ? sanitize_email( $in['email'] ) : $d['email'],
			'email_when'     => isset( $in['email_when'] ) && 'always' === $in['email_when'] ? 'always' : 'issues',
			'max_file_mb'    => isset( $in['max_file_mb'] ) ? max( 1, min( 50, absint( $in['max_file_mb'] ) ) ) : 4,
			'scan_db'        => empty( $in['scan_db'] ) ? 0 : 1,
			'scan_media'     => empty( $in['scan_media'] ) ? 0 : 1,
			'skip_paths'     => isset( $in['skip_paths'] ) ? sanitize_textarea_field( $in['skip_paths'] ) : '',
			'keep_on_delete' => empty( $in['keep_on_delete'] ) ? 0 : 1,
		);
		return apply_filters( 'site_rescuer_sanitize_settings', $out, $in );
	}

	/* ================================================================= export */

	/**
	 * Download the results as CSV.
	 */
	public static function export() {
		if ( ! Site_Rescuer::can() ) {
			wp_die( esc_html__( 'You do not have permission to do this.', 'exzalted-site-rescuer' ) );
		}
		check_admin_referer( 'site_rescuer_export' );
		$r    = Site_Rescuer_Util::results();
		$rows = array( array( 'severity', 'category', 'title', 'path', 'detail', 'line', 'code' ) );
		foreach ( $r['issues'] as $i ) {
			$rows[] = array( $i['severity'], $i['category'], $i['title'], $i['path'] ? $i['path'] : $i['ref'], $i['detail'], $i['line'] ? $i['line'] : '', $i['snippet'] );
		}
		$csv = '';
		foreach ( $rows as $row ) {
			$cells = array();
			foreach ( $row as $cell ) {
				$cell = (string) $cell;
				if ( preg_match( '/^[=+\-@]/', $cell ) ) {
					$cell = "'" . $cell; // Prevent spreadsheet formula injection.
				}
				$cells[] = '"' . str_replace( '"', '""', $cell ) . '"';
			}
			$csv .= implode( ',', $cells ) . "\r\n";
		}
		nocache_headers();
		header( 'Content-Type: text/csv; charset=utf-8' );
		header( 'Content-Disposition: attachment; filename=site-rescuer-report-' . gmdate( 'Y-m-d' ) . '.csv' );
		echo "\xEF\xBB\xBF" . $csv; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- CSV download, cells are quoted.
		exit;
	}

	/* ================================================================= render */

	/**
	 * Current tab.
	 *
	 * @return string
	 */
	private static function current_tab() {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only navigation.
		$tab = isset( $_GET['tab'] ) ? sanitize_key( wp_unslash( $_GET['tab'] ) ) : 'dashboard';
		return array_key_exists( $tab, self::tabs() ) ? $tab : 'dashboard';
	}

	/**
	 * Render the page.
	 */
	public static function render() {
		if ( ! Site_Rescuer::can() ) {
			wp_die( esc_html__( 'You do not have permission to access this page.', 'exzalted-site-rescuer' ) );
		}
		$tab = self::current_tab();
		$r   = Site_Rescuer_Util::results();
		$c   = Site_Rescuer_Util::counts( $r );
		$q   = count( Site_Rescuer_Quarantine::manifest() );
		?>
		<div class="wrap site-rescuer">
			<div class="sr-header">
				<div class="sr-brand">
					<span class="sr-logo" aria-hidden="true"><span class="dashicons dashicons-shield-alt"></span></span>
					<div>
						<h1><?php esc_html_e( 'ExZalted Site Rescuer', 'exzalted-site-rescuer' ); ?></h1>
						<p><?php esc_html_e( 'Malware scanner & one-click cleaner', 'exzalted-site-rescuer' ); ?> <span class="sr-chip">v<?php echo esc_html( SITE_RESCUER_VERSION ); ?></span></p>
					</div>
				</div>
				<div class="sr-header-actions">
					<?php do_action( 'site_rescuer_header_actions' ); ?>
					<button type="button" class="sr-btn sr-btn-ghost" data-sr-scan="quick" title="<?php esc_attr_e( 'Core files, uploads, must-use plugins, database and accounts. About a minute.', 'exzalted-site-rescuer' ); ?>">
						<span class="dashicons dashicons-performance" aria-hidden="true"></span><?php esc_html_e( 'Quick scan', 'exzalted-site-rescuer' ); ?>
					</button>
					<button type="button" class="sr-btn sr-btn-primary" data-sr-scan="full">
						<span class="dashicons dashicons-search" aria-hidden="true"></span><?php esc_html_e( 'Full scan', 'exzalted-site-rescuer' ); ?>
					</button>
				</div>
			</div>
			<hr class="wp-header-end">

			<nav class="sr-nav" aria-label="<?php esc_attr_e( 'Site Rescuer sections', 'exzalted-site-rescuer' ); ?>">
				<?php
				foreach ( self::tabs() as $slug => $t ) {
					$badge = '';
					if ( 'results' === $slug && ( $c['critical'] + $c['warning'] ) ) {
						$badge = '<span class="sr-count' . ( $c['critical'] ? ' is-critical' : '' ) . '">' . (int) ( $c['critical'] + $c['warning'] ) . '</span>';
					} elseif ( 'quarantine' === $slug && $q ) {
						$badge = '<span class="sr-count">' . (int) $q . '</span>';
					}
					printf(
						'<a href="%1$s" class="%2$s"%3$s><span class="dashicons %4$s" aria-hidden="true"></span>%5$s%6$s</a>',
						esc_url( self::url( $slug ) ),
						$slug === $tab ? 'is-active' : '',
						$slug === $tab ? ' aria-current="page"' : '',
						esc_attr( $t[1] ),
						esc_html( $t[0] ),
						wp_kses_post( $badge )
					);
				}
				?>
			</nav>

			<div class="sr-resume" id="sr-resume" hidden>
				<span class="dashicons dashicons-update" aria-hidden="true"></span>
				<span><?php esc_html_e( 'A scan was interrupted before it finished.', 'exzalted-site-rescuer' ); ?></span>
				<button type="button" class="sr-btn sr-btn-primary sr-btn-sm" id="sr-resume-btn"><?php esc_html_e( 'Resume scan', 'exzalted-site-rescuer' ); ?></button>
			</div>

			<main class="sr-main">
				<?php
				switch ( $tab ) {
					case 'results':
						self::tab_results( $r, $c );
						break;
					case 'quarantine':
						self::tab_quarantine();
						break;
					case 'settings':
						self::tab_settings();
						break;
					case 'activity':
						self::tab_activity();
						break;
					case 'help':
						self::tab_help();
						break;
					case 'dashboard':
						self::tab_dashboard( $r, $c, $q );
						break;
					default:
						do_action( 'site_rescuer_render_tab_' . $tab, $r );
				}
				?>
			</main>
			<?php self::modals(); ?>
		</div>
		<?php
	}

	/**
	 * Dashboard tab.
	 *
	 * @param array $r Results.
	 * @param array $c Counts.
	 * @param int   $q Quarantine count.
	 */
	private static function tab_dashboard( $r, $c, $q ) {
		$score = Site_Rescuer_Util::score( $r );
		$next  = Site_Rescuer_Scheduler::next_run();
		if ( null === $score ) {
			$tone  = 'neutral';
			$title = __( 'Let’s check your site', 'exzalted-site-rescuer' );
			$desc  = __( 'Run a full scan to verify every WordPress file against wordpress.org, hunt for backdoors and injected code, and inspect your database and admin accounts. Nothing is changed during a scan.', 'exzalted-site-rescuer' );
		} elseif ( $c['critical'] ) {
			$tone = 'critical';
			/* translators: %d: count. */
			$title = sprintf( _n( '%d critical problem found', '%d critical problems found', $c['critical'], 'exzalted-site-rescuer' ), $c['critical'] );
			$desc  = __( 'Malicious or tampered code was found. Fix everything repairs it automatically. Every change is backed up first, so you can undo anything.', 'exzalted-site-rescuer' );
		} elseif ( $c['warning'] ) {
			$tone  = 'warning';
			$title = __( 'No malware found, a few items need review', 'exzalted-site-rescuer' );
			$desc  = __( 'Nothing critical was found. Some items look unusual and are worth a quick look in Scan results.', 'exzalted-site-rescuer' );
		} else {
			$tone  = 'good';
			$title = __( 'Your site looks clean', 'exzalted-site-rescuer' );
			$desc  = __( 'No malware, tampered files or injected code were found in the last scan.', 'exzalted-site-rescuer' );
		}
		$dash = null === $score ? 0 : $score;
		?>
		<section class="sr-card sr-hero is-<?php echo esc_attr( $tone ); ?>">
			<div class="sr-ring" style="--sr-score: <?php echo (int) $dash; ?>">
				<svg viewBox="0 0 120 120" aria-hidden="true"><circle class="sr-ring-bg" cx="60" cy="60" r="52"/><circle class="sr-ring-fg" cx="60" cy="60" r="52" pathLength="100" stroke-dasharray="<?php echo (int) $dash; ?> 100"/></svg>
				<div class="sr-ring-label">
					<strong><?php echo null === $score ? '–' : (int) $score; ?></strong>
					<span><?php esc_html_e( 'Health', 'exzalted-site-rescuer' ); ?></span>
				</div>
			</div>
			<div class="sr-hero-body">
				<h2><?php echo esc_html( $title ); ?></h2>
				<p><?php echo esc_html( $desc ); ?></p>
				<div class="sr-hero-actions">
					<?php if ( $c['critical'] ) : ?>
						<button type="button" class="sr-btn sr-btn-danger sr-btn-lg" data-sr-fix><span class="dashicons dashicons-hammer" aria-hidden="true"></span><?php esc_html_e( 'Fix everything', 'exzalted-site-rescuer' ); ?></button>
						<a class="sr-btn sr-btn-ghost sr-btn-lg" href="<?php echo esc_url( self::url( 'results' ) ); ?>"><?php esc_html_e( 'Review results', 'exzalted-site-rescuer' ); ?></a>
					<?php elseif ( null === $score ) : ?>
						<button type="button" class="sr-btn sr-btn-primary sr-btn-lg" data-sr-scan="full"><span class="dashicons dashicons-search" aria-hidden="true"></span><?php esc_html_e( 'Run full scan', 'exzalted-site-rescuer' ); ?></button>
					<?php else : ?>
						<a class="sr-btn sr-btn-ghost sr-btn-lg" href="<?php echo esc_url( self::url( 'results' ) ); ?>"><?php esc_html_e( 'View scan results', 'exzalted-site-rescuer' ); ?></a>
					<?php endif; ?>
				</div>
				<p class="sr-muted">
					<?php
					if ( ! empty( $r['finished'] ) ) {
						printf(
							/* translators: 1: scan type, 2: time ago. */
							esc_html__( 'Last %1$s scan: %2$s ago.', 'exzalted-site-rescuer' ),
							'quick' === $r['type'] ? esc_html__( 'quick', 'exzalted-site-rescuer' ) : esc_html__( 'full', 'exzalted-site-rescuer' ),
							esc_html( human_time_diff( $r['finished'] ) )
						);
						echo ' ';
					}
					if ( $next ) {
						/* translators: %s: date/time. */
						printf( esc_html__( 'Next automatic scan: %s.', 'exzalted-site-rescuer' ), esc_html( wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), $next ) ) );
					} else {
						printf(
							/* translators: %s: link to settings. */
							esc_html__( 'Automatic scans are off. %s', 'exzalted-site-rescuer' ),
							'<a href="' . esc_url( self::url( 'settings' ) ) . '">' . esc_html__( 'Turn them on', 'exzalted-site-rescuer' ) . '</a>'
						);
					}
					if ( ! empty( $r['cleaned'] ) && $r['cleaned'] >= $r['finished'] ) {
						echo ' <strong>' . esc_html__( 'A cleanup ran after this scan. Scan again to confirm.', 'exzalted-site-rescuer' ) . '</strong>';
					}
					?>
				</p>
			</div>
		</section>

		<section class="sr-stats">
			<?php
			$stats = array(
				array( 'critical', $c['critical'], __( 'Critical', 'exzalted-site-rescuer' ), 'dashicons-warning' ),
				array( 'warning', $c['warning'], __( 'To review', 'exzalted-site-rescuer' ), 'dashicons-flag' ),
				array( 'neutral', number_format_i18n( $r['stats']['core_checked'] + $r['stats']['files_scanned'] ), __( 'Files checked', 'exzalted-site-rescuer' ), 'dashicons-media-code' ),
				array( 'neutral', number_format_i18n( $r['stats']['rows_scanned'] ), __( 'Database entries inspected', 'exzalted-site-rescuer' ), 'dashicons-database' ),
				array( 'neutral', (int) $q, __( 'In quarantine', 'exzalted-site-rescuer' ), 'dashicons-archive' ),
			);
			foreach ( $stats as $s ) {
				printf(
					'<div class="sr-card sr-stat is-%1$s"><span class="dashicons %4$s" aria-hidden="true"></span><strong>%2$s</strong><span>%3$s</span></div>',
					esc_attr( $s[0] ),
					esc_html( (string) $s[1] ),
					esc_html( $s[2] ),
					esc_attr( $s[3] )
				);
			}
			?>
		</section>

		<div class="sr-grid-2">
			<section class="sr-card">
				<h3><?php esc_html_e( 'What Site Rescuer checks', 'exzalted-site-rescuer' ); ?></h3>
				<ul class="sr-checklist">
					<?php
					$done  = ! empty( $r['finished'] );
					$items = array(
						array( $done && $r['stats']['core_checked'], __( 'WordPress core', 'exzalted-site-rescuer' ), $done ? sprintf( /* translators: %s: count. */ __( '%s files verified against wordpress.org checksums', 'exzalted-site-rescuer' ), number_format_i18n( $r['stats']['core_checked'] ) ) : __( 'Every file compared with the official release', 'exzalted-site-rescuer' ) ),
						array( $done && $r['stats']['verified'], __( 'Plugins & themes', 'exzalted-site-rescuer' ), ( $done && 'quick' === $r['type'] ) ? __( 'Skipped in a quick scan. Run a full scan to verify them.', 'exzalted-site-rescuer' ) : ( $done ? sprintf( /* translators: 1: verified, 2: unverifiable. */ __( '%1$d verified against wordpress.org, %2$d checked by malware signatures', 'exzalted-site-rescuer' ), count( $r['stats']['verified'] ), count( $r['stats']['unverifiable'] ) ) : __( 'Official copies compared file by file', 'exzalted-site-rescuer' ) ) ),
						array( $done, __( 'Uploads, must-use plugins & other files', 'exzalted-site-rescuer' ), __( 'Web shells, backdoors, PHP hidden in images, .htaccess hijacks', 'exzalted-site-rescuer' ) ),
						array( $done && Site_Rescuer::settings( 'scan_db' ), __( 'Database', 'exzalted-site-rescuer' ), __( 'Injected scripts, hidden iframes and spam in posts and settings', 'exzalted-site-rescuer' ) ),
						array( $done, __( 'Administrator accounts', 'exzalted-site-rescuer' ), __( 'Hidden, new or suspicious admins', 'exzalted-site-rescuer' ) ),
					);
					foreach ( $items as $it ) {
						printf(
							'<li class="%1$s"><span class="dashicons %2$s" aria-hidden="true"></span><div><strong>%3$s</strong><span>%4$s</span></div></li>',
							$it[0] ? 'is-done' : '',
							$it[0] ? 'dashicons-yes-alt' : 'dashicons-marker',
							esc_html( $it[1] ),
							esc_html( $it[2] )
						);
					}
					?>
				</ul>
			</section>
			<section class="sr-card">
				<h3><?php esc_html_e( 'How cleanup keeps you safe', 'exzalted-site-rescuer' ); ?></h3>
				<ol class="sr-steps">
					<li><strong><?php esc_html_e( 'Official copies only', 'exzalted-site-rescuer' ); ?></strong><span><?php esc_html_e( 'Core files, plugins and themes are replaced with fresh copies downloaded from wordpress.org.', 'exzalted-site-rescuer' ); ?></span></li>
					<li><strong><?php esc_html_e( 'Surgical where possible', 'exzalted-site-rescuer' ); ?></strong><span><?php esc_html_e( 'Injected code is cut out of otherwise good files and database content, and the rest is kept.', 'exzalted-site-rescuer' ); ?></span></li>
					<li><strong><?php esc_html_e( 'Everything is reversible', 'exzalted-site-rescuer' ); ?></strong><span><?php esc_html_e( 'Removed files and changed values go to a locked quarantine. Restore any of them with one click.', 'exzalted-site-rescuer' ); ?></span></li>
					<li><strong><?php esc_html_e( 'Locks attackers out', 'exzalted-site-rescuer' ); ?></strong><span><?php esc_html_e( 'Hidden admins lose access, security keys are rotated and the code editor is disabled.', 'exzalted-site-rescuer' ); ?></span></li>
				</ol>
			</section>
		</div>
		<?php
		do_action( 'site_rescuer_dashboard_after', $r );
	}

	/**
	 * Results tab.
	 *
	 * @param array $r Results.
	 * @param array $c Counts.
	 */
	private static function tab_results( $r, $c ) {
		if ( empty( $r['finished'] ) ) {
			self::empty_state( 'dashicons-search', __( 'No scan results yet', 'exzalted-site-rescuer' ), __( 'Run a full scan to see what Site Rescuer finds. Scanning never changes anything on your site.', 'exzalted-site-rescuer' ), true );
			return;
		}
		$issues = $r['issues'];
		$rank   = array(
			'critical' => 0,
			'warning'  => 1,
			'info'     => 2,
		);
		uasort(
			$issues,
			function ( $a, $b ) use ( $rank ) {
				$d = $rank[ $a['severity'] ] - $rank[ $b['severity'] ];
				return $d ? $d : strcmp( $a['path'] . $a['title'], $b['path'] . $b['title'] );
			}
		);
		$cats    = array(
			'core'     => __( 'WordPress core', 'exzalted-site-rescuer' ),
			'plugin'   => __( 'Plugins', 'exzalted-site-rescuer' ),
			'theme'    => __( 'Themes', 'exzalted-site-rescuer' ),
			'file'     => __( 'Other files', 'exzalted-site-rescuer' ),
			'database' => __( 'Database', 'exzalted-site-rescuer' ),
			'user'     => __( 'Accounts', 'exzalted-site-rescuer' ),
			'config'   => __( 'Configuration', 'exzalted-site-rescuer' ),
		);
		$ignored = count( (array) get_option( Site_Rescuer_Util::OPT_IGNORED, array() ) );
		?>
		<?php if ( $c['critical'] ) : ?>
			<div class="sr-banner is-critical">
				<span class="dashicons dashicons-warning" aria-hidden="true"></span>
				<div>
					<strong>
					<?php
					/* translators: %d: count. */
					echo esc_html( sprintf( _n( '%d critical problem can be fixed automatically', '%d critical problems can be fixed automatically', $c['critical'], 'exzalted-site-rescuer' ), $c['critical'] ) );
					?>
					</strong>
					<span><?php esc_html_e( 'Warnings and info items are never changed automatically. Review them below.', 'exzalted-site-rescuer' ); ?></span>
				</div>
				<button type="button" class="sr-btn sr-btn-danger" data-sr-fix><span class="dashicons dashicons-hammer" aria-hidden="true"></span><?php esc_html_e( 'Fix everything', 'exzalted-site-rescuer' ); ?></button>
			</div>
		<?php endif; ?>

		<div class="sr-toolbar">
			<div class="sr-chips" role="group" aria-label="<?php esc_attr_e( 'Filter by severity', 'exzalted-site-rescuer' ); ?>">
				<button type="button" class="sr-chipbtn is-active" data-sev="all"><?php esc_html_e( 'All', 'exzalted-site-rescuer' ); ?> <b><?php echo (int) count( $issues ); ?></b></button>
				<button type="button" class="sr-chipbtn is-critical" data-sev="critical"><?php esc_html_e( 'Critical', 'exzalted-site-rescuer' ); ?> <b><?php echo (int) $c['critical']; ?></b></button>
				<button type="button" class="sr-chipbtn is-warning" data-sev="warning"><?php esc_html_e( 'Review', 'exzalted-site-rescuer' ); ?> <b><?php echo (int) $c['warning']; ?></b></button>
				<button type="button" class="sr-chipbtn is-info" data-sev="info"><?php esc_html_e( 'Info', 'exzalted-site-rescuer' ); ?> <b><?php echo (int) $c['info']; ?></b></button>
			</div>
			<div class="sr-toolbar-right">
				<label class="screen-reader-text" for="sr-cat"><?php esc_html_e( 'Filter by area', 'exzalted-site-rescuer' ); ?></label>
				<select id="sr-cat">
					<option value=""><?php esc_html_e( 'All areas', 'exzalted-site-rescuer' ); ?></option>
					<?php foreach ( $cats as $k => $label ) : ?>
						<option value="<?php echo esc_attr( $k ); ?>"><?php echo esc_html( $label ); ?></option>
					<?php endforeach; ?>
				</select>
				<label class="screen-reader-text" for="sr-search"><?php esc_html_e( 'Search results', 'exzalted-site-rescuer' ); ?></label>
				<input type="search" id="sr-search" placeholder="<?php esc_attr_e( 'Search path or text…', 'exzalted-site-rescuer' ); ?>">
				<a class="sr-btn sr-btn-ghost sr-btn-sm" href="<?php echo esc_url( wp_nonce_url( admin_url( 'admin-post.php?action=site_rescuer_export' ), 'site_rescuer_export' ) ); ?>"><span class="dashicons dashicons-download" aria-hidden="true"></span><?php esc_html_e( 'Export CSV', 'exzalted-site-rescuer' ); ?></a>
			</div>
		</div>

		<?php if ( ! $issues ) : ?>
			<?php self::empty_state( 'dashicons-yes-alt', __( 'Nothing found', 'exzalted-site-rescuer' ), __( 'The last scan found no problems. If your site was hacked recently, still follow the after-cleanup checklist in Help.', 'exzalted-site-rescuer' ), false, 'good' ); ?>
		<?php else : ?>
			<div class="sr-bulk">
				<label><input type="checkbox" id="sr-check-all"> <?php esc_html_e( 'Select all visible', 'exzalted-site-rescuer' ); ?></label>
				<button type="button" class="sr-btn sr-btn-ghost sr-btn-sm" data-sr-bulk="quarantine"><?php esc_html_e( 'Quarantine selected', 'exzalted-site-rescuer' ); ?></button>
				<button type="button" class="sr-btn sr-btn-ghost sr-btn-sm" data-sr-bulk="ignore"><?php esc_html_e( 'Ignore selected', 'exzalted-site-rescuer' ); ?></button>
			</div>
			<ul class="sr-issues">
				<?php foreach ( $issues as $i ) : ?>
					<?php
					$sev_label = array(
						'critical' => __( 'Critical', 'exzalted-site-rescuer' ),
						'warning'  => __( 'Review', 'exzalted-site-rescuer' ),
						'info'     => __( 'Info', 'exzalted-site-rescuer' ),
					);
					$can_q     = $i['path'] && 'wp-config.php' !== basename( $i['path'] ) && in_array( $i['fix'], array( 'quarantine', 'manual' ), true );
					?>
					<li class="sr-issue is-<?php echo esc_attr( $i['severity'] ); ?>" data-id="<?php echo esc_attr( $i['id'] ); ?>" data-sev="<?php echo esc_attr( $i['severity'] ); ?>" data-cat="<?php echo esc_attr( $i['category'] ); ?>">
						<input type="checkbox" class="sr-pick" aria-label="<?php esc_attr_e( 'Select', 'exzalted-site-rescuer' ); ?>">
						<div class="sr-issue-main">
							<div class="sr-issue-head">
								<span class="sr-badge is-<?php echo esc_attr( $i['severity'] ); ?>"><?php echo esc_html( $sev_label[ $i['severity'] ] ); ?></span>
								<strong><?php echo esc_html( $i['title'] ); ?></strong>
								<?php if ( 'critical' === $i['severity'] && $i['fix'] && 'manual' !== $i['fix'] ) : ?>
									<span class="sr-autofix"><span class="dashicons dashicons-yes" aria-hidden="true"></span><?php esc_html_e( 'Auto-fix', 'exzalted-site-rescuer' ); ?></span>
								<?php endif; ?>
							</div>
							<?php if ( $i['path'] ) : ?>
								<code class="sr-path"><?php echo esc_html( $i['path'] ); ?><?php echo $i['line'] ? ':' . (int) $i['line'] : ''; ?></code>
							<?php endif; ?>
							<?php if ( $i['detail'] ) : ?>
								<p class="sr-detail"><?php echo esc_html( $i['detail'] ); ?></p>
							<?php endif; ?>
							<?php if ( $i['snippet'] ) : ?>
								<details class="sr-snippet"><summary><?php esc_html_e( 'Show matched code', 'exzalted-site-rescuer' ); ?></summary><pre><?php echo esc_html( $i['snippet'] ); ?></pre></details>
							<?php endif; ?>
						</div>
						<div class="sr-issue-actions">
							<?php if ( $i['path'] ) : ?>
								<button type="button" class="sr-btn sr-btn-ghost sr-btn-sm" data-sr-view="<?php echo esc_attr( $i['id'] ); ?>"><?php esc_html_e( 'View file', 'exzalted-site-rescuer' ); ?></button>
							<?php endif; ?>
							<?php if ( $can_q ) : ?>
								<button type="button" class="sr-btn sr-btn-ghost sr-btn-sm" data-sr-act="quarantine"><?php esc_html_e( 'Quarantine', 'exzalted-site-rescuer' ); ?></button>
							<?php endif; ?>
							<?php if ( 0 === strpos( $i['ref'], 'user:' ) ) : ?>
								<a class="sr-btn sr-btn-ghost sr-btn-sm" href="<?php echo esc_url( admin_url( 'user-edit.php?user_id=' . (int) substr( $i['ref'], 5 ) ) ); ?>"><?php esc_html_e( 'Open user', 'exzalted-site-rescuer' ); ?></a>
							<?php elseif ( 0 === strpos( $i['ref'], 'posts:' ) ) : ?>
								<a class="sr-btn sr-btn-ghost sr-btn-sm" href="<?php echo esc_url( admin_url( 'post.php?action=edit&post=' . (int) substr( $i['ref'], 6 ) ) ); ?>"><?php esc_html_e( 'Edit post', 'exzalted-site-rescuer' ); ?></a>
							<?php endif; ?>
							<?php
							/**
							 * Add buttons to a result row. Use class "sr-btn sr-btn-ghost sr-btn-sm".
							 *
							 * @param array $i Issue.
							 */
							do_action( 'site_rescuer_issue_actions', $i );
							?>
							<button type="button" class="sr-link" data-sr-act="ignore"><?php esc_html_e( 'Ignore', 'exzalted-site-rescuer' ); ?></button>
						</div>
					</li>
				<?php endforeach; ?>
			</ul>
			<p class="sr-empty-filter" hidden><?php esc_html_e( 'No items match this filter.', 'exzalted-site-rescuer' ); ?></p>
		<?php endif; ?>

		<details class="sr-card sr-coverage">
			<summary><?php esc_html_e( 'Scan coverage', 'exzalted-site-rescuer' ); ?></summary>
			<p><strong><?php esc_html_e( 'Verified against wordpress.org:', 'exzalted-site-rescuer' ); ?></strong> <?php echo esc_html( $r['stats']['verified'] ? implode( ', ', $r['stats']['verified'] ) : __( 'none', 'exzalted-site-rescuer' ) ); ?></p>
			<p><strong><?php esc_html_e( 'Not on wordpress.org (premium or custom), checked with malware signatures instead:', 'exzalted-site-rescuer' ); ?></strong> <?php echo esc_html( $r['stats']['unverifiable'] ? implode( ', ', $r['stats']['unverifiable'] ) : __( 'none', 'exzalted-site-rescuer' ) ); ?></p>
			<p class="sr-muted">
				<?php
				printf(
					/* translators: 1: core files, 2: other files, 3: database rows. */
					esc_html__( 'Core files verified: %1$s · Other files scanned: %2$s · Suspicious database entries inspected: %3$s', 'exzalted-site-rescuer' ),
					esc_html( number_format_i18n( $r['stats']['core_checked'] ) ),
					esc_html( number_format_i18n( $r['stats']['files_scanned'] ) ),
					esc_html( number_format_i18n( $r['stats']['rows_scanned'] ) )
				);
				?>
			</p>
			<?php if ( $ignored ) : ?>
				<p>
					<?php
					/* translators: %d: count. */
					echo esc_html( sprintf( _n( '%d item is ignored and hidden from results.', '%d items are ignored and hidden from results.', $ignored, 'exzalted-site-rescuer' ), $ignored ) );
					?>
					<button type="button" class="sr-link" id="sr-unignore"><?php esc_html_e( 'Show ignored items again after the next scan', 'exzalted-site-rescuer' ); ?></button>
				</p>
			<?php endif; ?>
		</details>
		<?php
	}

	/**
	 * Quarantine tab.
	 */
	private static function tab_quarantine() {
		$m = Site_Rescuer_Quarantine::manifest();
		uasort(
			$m,
			function ( $a, $b ) {
				return $b['time'] - $a['time'];
			}
		);
		?>
		<div class="sr-section-head">
			<div>
				<h2><?php esc_html_e( 'Quarantine & backups', 'exzalted-site-rescuer' ); ?></h2>
				<p class="sr-muted"><?php esc_html_e( 'Files are stored under neutral names in a locked folder where they cannot run. Restore puts everything in an item back exactly as it was.', 'exzalted-site-rescuer' ); ?></p>
			</div>
			<?php if ( $m ) : ?>
				<button type="button" class="sr-btn sr-btn-ghost" id="sr-empty-q"><span class="dashicons dashicons-trash" aria-hidden="true"></span><?php esc_html_e( 'Empty quarantine', 'exzalted-site-rescuer' ); ?></button>
			<?php endif; ?>
		</div>
		<?php
		if ( ! $m ) {
			self::empty_state( 'dashicons-archive', __( 'Quarantine is empty', 'exzalted-site-rescuer' ), __( 'Anything Site Rescuer removes or changes appears here, ready to restore.', 'exzalted-site-rescuer' ) );
			return;
		}
		echo '<ul class="sr-qlist">';
		foreach ( $m as $id => $b ) {
			$files = array_keys( (array) $b['files'] );
			$is_q  = 'quarantine' === $b['kind'];
			?>
			<li class="sr-card sr-qitem" data-id="<?php echo esc_attr( $id ); ?>">
				<div class="sr-qitem-head">
					<span class="sr-badge <?php echo $is_q ? 'is-critical' : 'is-info'; ?>"><?php echo $is_q ? esc_html__( 'Quarantined', 'exzalted-site-rescuer' ) : esc_html__( 'Backup', 'exzalted-site-rescuer' ); ?></span>
					<strong><?php echo esc_html( $b['label'] ); ?></strong>
					<span class="sr-muted">
						<?php
						/* translators: %s: time ago. */
						echo esc_html( sprintf( __( '%s ago', 'exzalted-site-rescuer' ), human_time_diff( $b['time'] ) ) );
						?>
					</span>
					<span class="sr-qitem-actions">
						<button type="button" class="sr-btn sr-btn-ghost sr-btn-sm" data-sr-q="restore"><span class="dashicons dashicons-undo" aria-hidden="true"></span><?php esc_html_e( 'Restore', 'exzalted-site-rescuer' ); ?></button>
						<button type="button" class="sr-link is-danger" data-sr-q="delete"><?php esc_html_e( 'Delete forever', 'exzalted-site-rescuer' ); ?></button>
					</span>
				</div>
				<?php if ( $files ) : ?>
					<details>
						<summary>
							<?php
							/* translators: %d: count. */
							echo esc_html( sprintf( _n( '%d file', '%d files', count( $files ), 'exzalted-site-rescuer' ), count( $files ) ) );
							?>
						</summary>
						<ul class="sr-qfiles">
							<?php foreach ( array_slice( $files, 0, 200 ) as $f ) : ?>
								<li><code><?php echo esc_html( $f ); ?></code> <button type="button" class="sr-link" data-sr-qview="<?php echo esc_attr( $f ); ?>"><?php esc_html_e( 'View', 'exzalted-site-rescuer' ); ?></button></li>
							<?php endforeach; ?>
						</ul>
					</details>
				<?php endif; ?>
				<?php if ( ! empty( $b['db'] ) ) : ?>
					<p class="sr-muted">
						<?php
						/* translators: %d: count. */
						echo esc_html( sprintf( _n( '%d database value saved', '%d database values saved', count( $b['db'] ), 'exzalted-site-rescuer' ), count( $b['db'] ) ) );
						?>
					</p>
				<?php endif; ?>
			</li>
			<?php
		}
		echo '</ul>';
	}

	/**
	 * Settings tab.
	 */
	private static function tab_settings() {
		$s   = Site_Rescuer::settings();
		$opt = Site_Rescuer::OPT_SETTINGS;
		$can = Site_Rescuer_Util::can_write();
		?>
		<?php settings_errors(); ?>
		<form method="post" action="options.php" class="sr-settings">
			<?php settings_fields( 'site_rescuer' ); ?>
			<section class="sr-card">
				<h3><span class="dashicons dashicons-clock" aria-hidden="true"></span><?php esc_html_e( 'Automatic scans', 'exzalted-site-rescuer' ); ?></h3>
				<div class="sr-field">
					<label for="sr-schedule"><?php esc_html_e( 'Run a full scan', 'exzalted-site-rescuer' ); ?></label>
					<select id="sr-schedule" name="<?php echo esc_attr( $opt ); ?>[schedule]">
						<?php foreach ( Site_Rescuer_Scheduler::frequencies() as $key => $label ) : ?>
							<option value="<?php echo esc_attr( $key ); ?>" <?php selected( $s['schedule'], $key ); ?>><?php echo esc_html( $label ); ?></option>
						<?php endforeach; ?>
					</select>
					<p class="sr-help"><?php esc_html_e( 'Scans run in the background around 3 am site time. They only report; they never change anything.', 'exzalted-site-rescuer' ); ?></p>
				</div>
				<div class="sr-field">
					<label for="sr-email"><?php esc_html_e( 'Email results to', 'exzalted-site-rescuer' ); ?></label>
					<input type="email" id="sr-email" class="regular-text" name="<?php echo esc_attr( $opt ); ?>[email]" value="<?php echo esc_attr( $s['email'] ); ?>">
				</div>
				<div class="sr-field">
					<span class="sr-label"><?php esc_html_e( 'Send an email', 'exzalted-site-rescuer' ); ?></span>
					<label class="sr-radio"><input type="radio" name="<?php echo esc_attr( $opt ); ?>[email_when]" value="issues" <?php checked( $s['email_when'], 'issues' ); ?>> <?php esc_html_e( 'Only when something is found', 'exzalted-site-rescuer' ); ?></label>
					<label class="sr-radio"><input type="radio" name="<?php echo esc_attr( $opt ); ?>[email_when]" value="always" <?php checked( $s['email_when'], 'always' ); ?>> <?php esc_html_e( 'After every scheduled scan', 'exzalted-site-rescuer' ); ?></label>
				</div>
			</section>

			<section class="sr-card">
				<h3><span class="dashicons dashicons-search" aria-hidden="true"></span><?php esc_html_e( 'Scanning', 'exzalted-site-rescuer' ); ?></h3>
				<div class="sr-field">
					<label class="sr-toggle"><input type="checkbox" name="<?php echo esc_attr( $opt ); ?>[scan_db]" value="1" <?php checked( $s['scan_db'], 1 ); ?>><span></span><?php esc_html_e( 'Scan the database (posts, post meta and settings)', 'exzalted-site-rescuer' ); ?></label>
				</div>
				<div class="sr-field">
					<label class="sr-toggle"><input type="checkbox" name="<?php echo esc_attr( $opt ); ?>[scan_media]" value="1" <?php checked( $s['scan_media'], 1 ); ?>><span></span><?php esc_html_e( 'Check images and text files in uploads for hidden PHP', 'exzalted-site-rescuer' ); ?></label>
				</div>
				<div class="sr-field">
					<label for="sr-max"><?php esc_html_e( 'Skip files larger than', 'exzalted-site-rescuer' ); ?></label>
					<span class="sr-inline"><input type="number" id="sr-max" min="1" max="50" class="small-text" name="<?php echo esc_attr( $opt ); ?>[max_file_mb]" value="<?php echo (int) $s['max_file_mb']; ?>"> MB</span>
				</div>
				<div class="sr-field">
					<label for="sr-exclude"><?php esc_html_e( 'Exclude folders or files', 'exzalted-site-rescuer' ); ?></label>
					<textarea id="sr-exclude" rows="4" class="large-text code" name="<?php echo esc_attr( $opt ); ?>[skip_paths]" placeholder="wp-content/cache&#10;wp-content/backups"><?php echo esc_textarea( $s['skip_paths'] ); ?></textarea>
					<p class="sr-help"><?php esc_html_e( 'One path per line, relative to the WordPress folder. Use for large cache or backup folders you trust.', 'exzalted-site-rescuer' ); ?></p>
				</div>
			</section>

			<section class="sr-card">
				<h3><span class="dashicons dashicons-database" aria-hidden="true"></span><?php esc_html_e( 'Data', 'exzalted-site-rescuer' ); ?></h3>
				<div class="sr-field">
					<label class="sr-toggle"><input type="checkbox" name="<?php echo esc_attr( $opt ); ?>[keep_on_delete]" value="1" <?php checked( $s['keep_on_delete'], 1 ); ?>><span></span><?php esc_html_e( 'Keep settings, results and quarantine when the plugin is deleted', 'exzalted-site-rescuer' ); ?></label>
				</div>
				<p class="sr-help">
					<?php
					/* translators: %s: folder path. */
					echo esc_html( sprintf( __( 'Quarantine folder: %s', 'exzalted-site-rescuer' ), Site_Rescuer_Util::rel( Site_Rescuer_Quarantine::dir() ) ) );
					?>
				</p>
				<p class="sr-help">
					<?php
					echo $can
						? esc_html__( 'File repairs are available on this server.', 'exzalted-site-rescuer' )
						: esc_html__( 'File repairs are unavailable: PHP cannot write files directly on this server. Scanning still works.', 'exzalted-site-rescuer' );
					?>
				</p>
			</section>
			<?php do_action( 'site_rescuer_settings_after', $s ); ?>
			<p><button type="submit" class="sr-btn sr-btn-primary"><?php esc_html_e( 'Save settings', 'exzalted-site-rescuer' ); ?></button></p>
		</form>
		<?php
	}

	/**
	 * Activity tab.
	 */
	private static function tab_activity() {
		$log = (array) get_option( Site_Rescuer_Util::OPT_LOG, array() );
		?>
		<div class="sr-section-head">
			<div>
				<h2><?php esc_html_e( 'Activity', 'exzalted-site-rescuer' ); ?></h2>
				<p class="sr-muted"><?php esc_html_e( 'Every scan, repair, restore and setting change, newest first.', 'exzalted-site-rescuer' ); ?></p>
			</div>
			<?php if ( $log ) : ?>
				<button type="button" class="sr-btn sr-btn-ghost" id="sr-clear-log"><?php esc_html_e( 'Clear log', 'exzalted-site-rescuer' ); ?></button>
			<?php endif; ?>
		</div>
		<?php
		if ( ! $log ) {
			self::empty_state( 'dashicons-backup', __( 'No activity yet', 'exzalted-site-rescuer' ), __( 'Scans and repairs will be listed here.', 'exzalted-site-rescuer' ) );
			return;
		}
		echo '<div class="sr-card sr-log"><table><tbody>';
		foreach ( $log as $l ) {
			$user = ! empty( $l['u'] ) ? get_userdata( (int) $l['u'] ) : false;
			printf(
				'<tr><td class="sr-log-time">%1$s</td><td>%2$s</td><td class="sr-muted">%3$s</td></tr>',
				esc_html( wp_date( 'Y-m-d H:i', (int) $l['t'] ) ),
				esc_html( $l['m'] ),
				esc_html( $user ? $user->user_login : __( 'system', 'exzalted-site-rescuer' ) )
			);
		}
		echo '</tbody></table></div>';
	}

	/**
	 * Help tab.
	 */
	private static function tab_help() {
		?>
		<div class="sr-grid-2">
			<section class="sr-card">
				<h3><?php esc_html_e( 'Cleaning a hacked site in 4 steps', 'exzalted-site-rescuer' ); ?></h3>
				<ol class="sr-steps">
					<li><strong><?php esc_html_e( 'Back up', 'exzalted-site-rescuer' ); ?></strong><span><?php esc_html_e( 'Take a full backup of files and database, even an infected one. Most hosts offer this in their control panel.', 'exzalted-site-rescuer' ); ?></span></li>
					<li><strong><?php esc_html_e( 'Full scan', 'exzalted-site-rescuer' ); ?></strong><span><?php esc_html_e( 'Click Full scan. Large sites may take a few minutes; you can leave the tab open and wait.', 'exzalted-site-rescuer' ); ?></span></li>
					<li><strong><?php esc_html_e( 'Fix everything', 'exzalted-site-rescuer' ); ?></strong><span><?php esc_html_e( 'Repairs every critical item, then rotates security keys, which logs everyone out.', 'exzalted-site-rescuer' ); ?></span></li>
					<li><strong><?php esc_html_e( 'Scan again', 'exzalted-site-rescuer' ); ?></strong><span><?php esc_html_e( 'Log back in and scan again until no critical items remain, then work through the checklist.', 'exzalted-site-rescuer' ); ?></span></li>
				</ol>
			</section>
			<section class="sr-card">
				<h3><?php esc_html_e( 'After-cleanup checklist', 'exzalted-site-rescuer' ); ?></h3>
				<ul class="sr-ticks">
					<li><?php esc_html_e( 'Change all passwords: WordPress admins, hosting panel, FTP/SFTP, the database user (update DB_PASSWORD in wp-config.php) and the admin email account.', 'exzalted-site-rescuer' ); ?></li>
					<li><?php esc_html_e( 'Delete admin accounts you do not recognise and reassign their content.', 'exzalted-site-rescuer' ); ?></li>
					<li><?php esc_html_e( 'Read wp-config.php yourself. It is only changed for the options you choose during cleanup.', 'exzalted-site-rescuer' ); ?></li>
					<li><?php esc_html_e( 'Reinstall premium or custom plugins and themes from the vendor. They cannot be compared with wordpress.org.', 'exzalted-site-rescuer' ); ?></li>
					<li><?php esc_html_e( 'Delete unused plugins and themes and update everything else. Outdated plugins are the most common way in.', 'exzalted-site-rescuer' ); ?></li>
					<li><?php esc_html_e( 'Check other sites on the same hosting account and any cron jobs in your hosting panel.', 'exzalted-site-rescuer' ); ?></li>
					<li><?php esc_html_e( 'If Google flagged the site, request a review in Google Search Console.', 'exzalted-site-rescuer' ); ?></li>
				</ul>
			</section>
		</div>
		<section class="sr-card">
			<h3><?php esc_html_e( 'Dashboard broken or locked out?', 'exzalted-site-rescuer' ); ?></h3>
			<p><?php esc_html_e( 'If your host offers SSH, run Site Rescuer with WP-CLI from your WordPress folder. Every other plugin and the theme stay switched off, so most malware never loads (must-use plugins always load, but they are still scanned):', 'exzalted-site-rescuer' ); ?></p>
			<pre class="sr-cli"># 1. Activate Site Rescuer without loading any other plugin or theme
wp --skip-plugins --skip-themes plugin activate exzalted-site-rescuer

# 2. Skip every other active plugin and the theme, then scan and clean
OTHERS=$(wp --skip-plugins --skip-themes plugin list --status=active --field=name | grep -vx exzalted-site-rescuer | paste -sd, -)
wp --skip-themes ${OTHERS:+--skip-plugins=$OTHERS} site-rescuer scan
wp --skip-themes ${OTHERS:+--skip-plugins=$OTHERS} site-rescuer clean</pre>
			<p><?php esc_html_e( 'Without SSH: rename wp-content/plugins to plugins-off with SFTP or your host’s file manager, log in, rename it back, then activate Site Rescuer and scan straight away. If your password was changed, reset it from your hosting panel or ask your host.', 'exzalted-site-rescuer' ); ?></p>
		</section>
		<section class="sr-card sr-faq">
			<h3><?php esc_html_e( 'Questions', 'exzalted-site-rescuer' ); ?></h3>
			<?php
			$faq = array(
				array( __( 'Will scanning change anything?', 'exzalted-site-rescuer' ), __( 'No. Scans only read files and the database. Changes happen only when you click Fix everything, Quarantine or Restore.', 'exzalted-site-rescuer' ) ),
				array( __( 'What does Fix everything touch?', 'exzalted-site-rescuer' ), __( 'Only items marked Critical with the Auto-fix label, plus the hardening options you leave ticked. Warnings and info items are never changed automatically.', 'exzalted-site-rescuer' ) ),
				array( __( 'My site broke after cleanup. What now?', 'exzalted-site-rescuer' ), __( 'Open Quarantine and restore the newest item. It goes back exactly as it was. Then scan again and quarantine files one by one to find the one your site needs.', 'exzalted-site-rescuer' ) ),
				array( __( 'Why are some plugins "not verified"?', 'exzalted-site-rescuer' ), __( 'Premium and custom plugins are not hosted on wordpress.org, so there is no official copy to compare with. They are still scanned with malware signatures.', 'exzalted-site-rescuer' ) ),
				array( __( 'Can malware hide from a scanner running inside WordPress?', 'exzalted-site-rescuer' ), __( 'Sophisticated malware can. Site Rescuer reads the database directly and compares files with wordpress.org to limit this. For a second opinion, use WP-CLI: wp core verify-checksums.', 'exzalted-site-rescuer' ) ),
				array( __( 'Does it send my data anywhere?', 'exzalted-site-rescuer' ), __( 'Nothing is sent to ExZalted. The plugin only contacts wordpress.org to fetch official checksums and clean packages, and leaves your site address out of those requests. Reinstalling WordPress, a plugin or a theme uses WordPress’s own updater, which then runs WordPress’s usual update checks with the same information WordPress always sends.', 'exzalted-site-rescuer' ) ),
			);
			foreach ( $faq as $f ) {
				printf( '<details><summary>%1$s</summary><p>%2$s</p></details>', esc_html( $f[0] ), esc_html( $f[1] ) );
			}
			?>
			<p class="sr-muted">
				<a href="https://wordpress.org/support/plugin/exzalted-site-rescuer/" target="_blank" rel="noopener noreferrer"><?php esc_html_e( 'Support forum', 'exzalted-site-rescuer' ); ?></a> ·
				<a href="https://exzalted.com/site-rescuer" target="_blank" rel="noopener noreferrer"><?php esc_html_e( 'Documentation', 'exzalted-site-rescuer' ); ?></a> ·
				<a href="https://wordpress.org/support/plugin/exzalted-site-rescuer/reviews/#new-post" target="_blank" rel="noopener noreferrer"><?php esc_html_e( 'Leave a review', 'exzalted-site-rescuer' ); ?></a>
			</p>
		</section>
		<?php
	}

	/**
	 * Empty state block.
	 *
	 * @param string $icon   Dashicon.
	 * @param string $title  Title.
	 * @param string $text   Text.
	 * @param bool   $button Show scan button.
	 * @param string $tone   Tone class.
	 */
	private static function empty_state( $icon, $title, $text, $button = false, $tone = '' ) {
		?>
		<div class="sr-card sr-empty <?php echo esc_attr( $tone ? 'is-' . $tone : '' ); ?>">
			<span class="dashicons <?php echo esc_attr( $icon ); ?>" aria-hidden="true"></span>
			<h3><?php echo esc_html( $title ); ?></h3>
			<p><?php echo esc_html( $text ); ?></p>
			<?php if ( $button ) : ?>
				<button type="button" class="sr-btn sr-btn-primary" data-sr-scan="full"><?php esc_html_e( 'Run full scan', 'exzalted-site-rescuer' ); ?></button>
			<?php endif; ?>
		</div>
		<?php
	}

	/**
	 * Modals: progress, cleanup confirmation and file viewer.
	 */
	private static function modals() {
		$can = Site_Rescuer_Util::can_write();
		?>
		<div class="sr-modal" id="sr-progress" role="dialog" aria-modal="true" aria-labelledby="sr-progress-title" hidden>
			<div class="sr-modal-box">
				<h2 id="sr-progress-title"></h2>
				<div class="sr-bar"><span></span></div>
				<p class="sr-progress-label" aria-live="polite"></p>
				<ul class="sr-report"></ul>
				<div class="sr-modal-foot">
					<button type="button" class="sr-btn sr-btn-ghost" id="sr-stop"><?php esc_html_e( 'Stop', 'exzalted-site-rescuer' ); ?></button>
				</div>
			</div>
		</div>

		<div class="sr-modal" id="sr-fix" role="dialog" aria-modal="true" aria-labelledby="sr-fix-title" hidden>
			<div class="sr-modal-box">
				<button type="button" class="sr-modal-x" data-sr-close aria-label="<?php esc_attr_e( 'Close', 'exzalted-site-rescuer' ); ?>">&times;</button>
				<h2 id="sr-fix-title"><?php esc_html_e( 'Fix everything', 'exzalted-site-rescuer' ); ?></h2>
				<?php if ( ! $can ) : ?>
					<p class="sr-banner is-warning"><?php echo esc_html( Site_Rescuer_Util::fs()->get_error_message() ); ?></p>
				<?php else : ?>
					<p><?php esc_html_e( 'All critical items are repaired. Nothing is destroyed: originals go to Quarantine and can be restored.', 'exzalted-site-rescuer' ); ?></p>
					<ul class="sr-ticks">
						<li><?php esc_html_e( 'Modified or missing core files are replaced with official copies.', 'exzalted-site-rescuer' ); ?></li>
						<li><?php esc_html_e( 'Backdoors, web shells, unknown core files and PHP in uploads are quarantined.', 'exzalted-site-rescuer' ); ?></li>
						<li><?php esc_html_e( 'Code injected into plugin/theme files or .htaccess is cut out, keeping the rest.', 'exzalted-site-rescuer' ); ?></li>
					</ul>
					<fieldset class="sr-fix-opts">
						<legend><?php esc_html_e( 'Also:', 'exzalted-site-rescuer' ); ?></legend>
						<?php foreach ( Site_Rescuer_Cleaner::options() as $key => $o ) : ?>
							<label><input type="checkbox" name="<?php echo esc_attr( $key ); ?>" <?php checked( ! empty( $o['default'] ) ); ?>> <?php echo esc_html( $o['label'] ); ?></label>
						<?php endforeach; ?>
					</fieldset>
					<label class="sr-confirm"><input type="checkbox" id="sr-backup-ok"> <?php esc_html_e( 'I have a recent backup of my files and database.', 'exzalted-site-rescuer' ); ?></label>
					<div class="sr-modal-foot">
						<button type="button" class="sr-btn sr-btn-ghost" data-sr-close><?php esc_html_e( 'Cancel', 'exzalted-site-rescuer' ); ?></button>
						<button type="button" class="sr-btn sr-btn-danger" id="sr-fix-go" disabled><span class="dashicons dashicons-hammer" aria-hidden="true"></span><?php esc_html_e( 'Start cleanup', 'exzalted-site-rescuer' ); ?></button>
					</div>
				<?php endif; ?>
			</div>
		</div>

		<div class="sr-modal" id="sr-viewer" role="dialog" aria-modal="true" aria-labelledby="sr-viewer-title" hidden>
			<div class="sr-modal-box sr-modal-wide">
				<button type="button" class="sr-modal-x" data-sr-close aria-label="<?php esc_attr_e( 'Close', 'exzalted-site-rescuer' ); ?>">&times;</button>
				<h2 id="sr-viewer-title"><?php esc_html_e( 'File preview', 'exzalted-site-rescuer' ); ?></h2>
				<code class="sr-path sr-viewer-path"></code>
				<div class="sr-code" tabindex="0"></div>
				<p class="sr-help"><?php esc_html_e( 'Read-only preview (first 300 KB). The code is shown as text and never runs.', 'exzalted-site-rescuer' ); ?></p>
			</div>
		</div>
		<?php
	}
}
