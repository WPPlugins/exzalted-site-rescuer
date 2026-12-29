<?php
/**
 * One-click cleanup. Works through the latest scan results in short steps.
 * Everything removed or changed is saved to quarantine first.
 *
 * @package ExZaltedSiteRescuer
 */

defined( 'ABSPATH' ) || exit;

/**
 * Cleaner.
 */
class Site_Rescuer_Cleaner {

	const STATE = 'site_rescuer_clean_state';

	/**
	 * Cleanup option keys and their defaults.
	 *
	 * @return array
	 */
	public static function option_keys() {
		$keys = array();
		foreach ( self::options() as $k => $o ) {
			$keys[ $k ] = $o['default'] ? 1 : 0;
		}
		return $keys;
	}

	/**
	 * Cleanup options shown in the Fix everything dialog.
	 *
	 * @return array key => array( label, default ).
	 */
	public static function options() {
		$opts = array(
			'plugins'   => array(
				'label'   => __( 'Reinstall tampered wordpress.org plugins (settings are kept)', 'exzalted-site-rescuer' ),
				'default' => true,
			),
			'themes'    => array(
				'label'   => __( 'Reinstall tampered wordpress.org themes (settings are kept)', 'exzalted-site-rescuer' ),
				'default' => true,
			),
			'db'        => array(
				'label'   => __( 'Remove injected code from the database', 'exzalted-site-rescuer' ),
				'default' => true,
			),
			'code'      => array(
				'label'   => __( 'Switch off malicious code snippets and PHP scheduled tasks', 'exzalted-site-rescuer' ),
				'default' => true,
			),
			'users'     => array(
				'label'   => __( 'Remove all permissions from hidden administrators', 'exzalted-site-rescuer' ),
				'default' => true,
			),
			'file_edit' => array(
				'label'   => __( 'Disable the theme/plugin code editor', 'exzalted-site-rescuer' ),
				'default' => true,
			),
			'salts'     => array(
				'label'   => __( 'Rotate security keys (logs everyone out, including attackers)', 'exzalted-site-rescuer' ),
				'default' => true,
			),
		);
		/**
		 * Filter the options in the Fix everything dialog. Add-ons add array( 'label' => ..., 'default' => bool )
		 * and read the chosen value in site_rescuer_clean_queue.
		 *
		 * @param array $opts Options.
		 */
		return (array) apply_filters( 'site_rescuer_cleanup_options', $opts );
	}

	/**
	 * Start cleanup.
	 *
	 * @param array $opts Options.
	 * @return array|WP_Error
	 */
	public static function start( array $opts ) {
		$opts = wp_parse_args( $opts, self::option_keys() );
		$r    = Site_Rescuer_Util::results();
		if ( empty( $r['finished'] ) ) {
			return new WP_Error( 'site_rescuer', __( 'Run a complete scan first.', 'exzalted-site-rescuer' ) );
		}
		$fs = Site_Rescuer_Util::fs();
		if ( is_wp_error( $fs ) ) {
			return $fs;
		}

		$fixes = array();
		foreach ( $r['issues'] as $i ) {
			if ( 'critical' === $i['severity'] && $i['fix'] ) {
				$fixes[ $i['fix'] ] = true;
			}
		}
		// Remove malware first, in one step, so it cannot repair itself between steps.
		$queue = array( 'files' );
		if ( isset( $fixes['core'] ) ) {
			$queue[] = 'core';
		}
		foreach ( array_keys( $fixes ) as $f ) {
			if ( ( 0 === strpos( $f, 'plugin:' ) && $opts['plugins'] ) || ( 0 === strpos( $f, 'theme:' ) && $opts['themes'] ) ) {
				$queue[] = $f;
			}
		}
		if ( ( isset( $fixes['db'] ) || isset( $fixes['db_delete'] ) ) && $opts['db'] ) {
			$queue[] = 'db';
		}
		if ( isset( $fixes['cron'] ) ) {
			$queue[] = 'cron';
		}
		if ( ( isset( $fixes['snippet'] ) || isset( $fixes['wpcode'] ) || isset( $fixes['cronevent'] ) ) && ! empty( $opts['code'] ) ) {
			$queue[] = 'stored_code';
		}
		if ( isset( $fixes['settings'] ) ) {
			$queue[] = 'settings';
		}
		if ( isset( $fixes['user'] ) && $opts['users'] ) {
			$queue[] = 'users';
		}
		if ( $opts['file_edit'] ) {
			$queue[] = 'file_edit';
		}
		$queue[] = 'recheck';
		/**
		 * Filter the cleanup queue. Handle custom steps with site_rescuer_clean_step_handlers.
		 *
		 * @param string[] $queue Steps.
		 * @param array    $opts  Options chosen by the user.
		 */
		$queue   = apply_filters( 'site_rescuer_clean_queue', $queue, $opts );
		$queue[] = 'finish';
		if ( $opts['salts'] ) {
			$queue[] = 'salts'; // Last: it logs everyone out.
		}

		update_option(
			self::STATE,
			array(
				'queue'       => array_values( $queue ),
				'done'        => 0,
				'report'      => array(),
				'reinstalled' => array(),
				'removed'     => array(),
			),
			false
		);
		Site_Rescuer_Util::log( __( 'Cleanup started.', 'exzalted-site-rescuer' ) );
		return array(
			'finished' => false,
			'percent'  => 0,
			'label'    => __( 'Starting cleanup…', 'exzalted-site-rescuer' ),
		);
	}

	/**
	 * Run one cleanup step.
	 *
	 * @return array
	 */
	public static function step() {
		$state = get_option( self::STATE );
		if ( ! is_array( $state ) || empty( $state['queue'] ) ) {
			return array(
				'finished' => true,
				'percent'  => 100,
				'label'    => __( 'Done', 'exzalted-site-rescuer' ),
				'report'   => array(),
			);
		}
		$step  = array_shift( $state['queue'] );
		$parts = explode( ':', $step, 2 );
		$arg   = isset( $parts[1] ) ? $parts[1] : '';
		$r     = Site_Rescuer_Util::results();
		$label = '';
		$msg   = null;

		try {
			switch ( $parts[0] ) {
				case 'core':
					$label = __( 'Replacing infected core files with official copies', 'exzalted-site-rescuer' );
					$msg   = self::fix_core( $r );
					break;
				case 'plugin':
				case 'theme':
					/* translators: %s: plugin or theme slug. */
					$label = sprintf( __( 'Reinstalling a clean copy of %s', 'exzalted-site-rescuer' ), $arg );
					$msg   = self::reinstall( $r, $parts[0], $arg, $state );
					break;
				case 'files':
					$label = __( 'Quarantining and repairing malicious files', 'exzalted-site-rescuer' );
					$msg   = self::fix_files( $r, $state );
					break;
				case 'db':
					$label = __( 'Removing injected code from the database', 'exzalted-site-rescuer' );
					$msg   = self::fix_db( $r );
					break;
				case 'cron':
					$label = __( 'Removing scheduled tasks created by malware', 'exzalted-site-rescuer' );
					$msg   = self::fix_cron( $r );
					break;
				case 'stored_code':
					$label = __( 'Switching off malicious snippets and scheduled tasks', 'exzalted-site-rescuer' );
					$msg   = self::fix_stored_code( $r );
					break;
				case 'recheck':
					$label = __( 'Making sure the malware did not restore itself', 'exzalted-site-rescuer' );
					$msg   = self::recheck( $state );
					break;
				case 'settings':
					$label = __( 'Closing administrator self-registration', 'exzalted-site-rescuer' );
					$msg   = self::fix_settings( $r );
					break;
				case 'users':
					$label = __( 'Disabling hidden administrator accounts', 'exzalted-site-rescuer' );
					$msg   = self::fix_users( $r );
					break;
				case 'file_edit':
					$label = __( 'Disabling the theme/plugin code editor', 'exzalted-site-rescuer' );
					$msg   = self::disable_file_edit( $r );
					break;
				case 'finish':
					$label = __( 'Checking that the site still loads', 'exzalted-site-rescuer' );
					$msg   = self::health_check();
					wp_cache_flush();
					Site_Rescuer_Quarantine::clean_tmp();
					$r['cleaned'] = time();
					break;
				case 'salts':
					$label = __( 'Rotating security keys', 'exzalted-site-rescuer' );
					$msg   = self::rotate_salts();
					break;
				default:
					$handlers = apply_filters( 'site_rescuer_clean_step_handlers', array() );
					if ( isset( $handlers[ $parts[0] ] ) && is_callable( $handlers[ $parts[0] ] ) ) {
						$msg   = call_user_func_array( $handlers[ $parts[0] ], array( $arg, &$r, &$state ) );
						$label = $parts[0];
					}
			}
		} catch ( Throwable $e ) {
			/* translators: 1: step, 2: error. */
			$msg = array( 'err', sprintf( __( 'Step "%1$s" failed: %2$s', 'exzalted-site-rescuer' ), $step, $e->getMessage() ) );
		}

		foreach ( self::normalise( $msg ) as $m ) {
			$state['report'][] = $m;
			Site_Rescuer_Util::log( $m[1] );
		}
		++$state['done'];
		Site_Rescuer_Util::save_results( $r );

		$remaining = count( $state['queue'] );
		$total     = $state['done'] + $remaining;
		if ( $remaining ) {
			update_option( self::STATE, $state, false );
		} else {
			delete_option( self::STATE );
			do_action( 'site_rescuer_clean_finished', $state['report'] );
		}
		return array(
			'finished' => 0 === $remaining,
			'percent'  => (int) floor( $state['done'] / max( 1, $total ) * 100 ),
			'label'    => $label,
			'report'   => 0 === $remaining ? $state['report'] : array(),
			'relogin'  => 'salts' === $step,
		);
	}

	/**
	 * Normalise step messages to a list of array( status, text ).
	 *
	 * @param mixed $msg Message(s).
	 * @return array
	 */
	private static function normalise( $msg ) {
		if ( ! $msg ) {
			return array();
		}
		if ( isset( $msg[0] ) && is_string( $msg[0] ) && in_array( $msg[0], array( 'ok', 'err', 'warn' ), true ) ) {
			return array( $msg );
		}
		return array_values( array_filter( (array) $msg ) );
	}

	/* ================================================================== core */

	/**
	 * Load WordPress's upgrader classes (and the update API used to find the reinstall offer).
	 */
	private static function load_upgrader() {
		if ( ! class_exists( 'WP_Upgrader' ) ) {
			require_once ABSPATH . 'wp-admin/includes/class-wp-upgrader.php';
		}
	}

	/**
	 * Reinstall the current WordPress version with WordPress's own updater
	 * (the same as Dashboard → Updates → "Re-install version").
	 *
	 * @param array $r Results.
	 * @return array
	 */
	private static function fix_core( &$r ) {
		global $wp_version;
		$todo = array_filter(
			$r['issues'],
			function ( $i ) {
				return 'core' === $i['fix'];
			}
		);
		if ( ! $todo ) {
			return array();
		}
		$existing = array();
		foreach ( $todo as $i ) {
			if ( file_exists( Site_Rescuer_Util::abs( $i['path'] ) ) ) {
				$existing[] = $i['path'];
			}
		}
		if ( $existing ) {
			$saved = Site_Rescuer_Quarantine::files( $existing, __( 'Core files before reinstall', 'exzalted-site-rescuer' ), false );
			if ( is_wp_error( $saved ) ) {
				/* translators: %s: error. */
				return array( 'err', sprintf( __( 'Could not back up the changed core files, so WordPress was not reinstalled: %s', 'exzalted-site-rescuer' ), $saved->get_error_message() ) );
			}
		}

		if ( ! function_exists( 'find_core_update' ) ) {
			require_once ABSPATH . 'wp-admin/includes/update.php';
		}
		wp_version_check( array(), true );
		$update = find_core_update( $wp_version, get_locale() );
		if ( ! $update ) {
			$update = find_core_update( $wp_version, 'en_US' );
		}
		if ( ! $update ) {
			/* translators: %s: WordPress version. */
			return array( 'err', sprintf( __( 'WordPress.org did not offer a reinstall package for version %s. Reinstall it from Dashboard → Updates.', 'exzalted-site-rescuer' ), $wp_version ) );
		}
		$update->response = 'reinstall';

		self::load_upgrader();
		$upgrader = new Core_Upgrader( new WP_Ajax_Upgrader_Skin() );
		add_filter( 'http_request_args', array( 'Site_Rescuer_Util', 'anonymous_request' ), 10, 2 );
		$result = $upgrader->upgrade( $update );
		remove_filter( 'http_request_args', array( 'Site_Rescuer_Util', 'anonymous_request' ), 10 );
		if ( is_wp_error( $result ) || ! $result ) {
			$msg = is_wp_error( $result ) ? $result->get_error_message() : __( 'unknown error', 'exzalted-site-rescuer' );
			/* translators: 1: version, 2: error. */
			return array( 'err', sprintf( __( 'Reinstalling WordPress %1$s failed: %2$s. Try Dashboard → Updates → Re-install.', 'exzalted-site-rescuer' ), $wp_version, $msg ) );
		}
		// Confirm each file now matches the official checksum before clearing its finding.
		$sums = get_core_checksums( $wp_version, get_locale() );
		if ( ! is_array( $sums ) ) {
			$sums = get_core_checksums( $wp_version, 'en_US' );
		}
		$left = array();
		foreach ( $todo as $id => $i ) {
			$abs = Site_Rescuer_Util::abs( $i['path'] );
			$key = ltrim( Site_Rescuer_Util::norm( $i['path'] ), '/' );
			if ( is_array( $sums ) && isset( $sums[ $key ] ) && is_file( $abs ) && md5_file( $abs ) === $sums[ $key ] ) {
				unset( $r['issues'][ $id ] );
			} else {
				$left[] = $i['path'];
			}
		}
		/* translators: %s: WordPress version. */
		$out = array( array( 'ok', sprintf( __( 'Reinstalled WordPress %s from wordpress.org with the built-in updater; tampered and missing core files were replaced.', 'exzalted-site-rescuer' ), $wp_version ) ) );
		if ( $left ) {
			/* translators: %s: file list. */
			$out[] = array( 'warn', sprintf( __( 'These core files are still missing: %s', 'exzalted-site-rescuer' ), implode( ', ', array_slice( $left, 0, 10 ) ) ) );
		}
		return $out;
	}

	/* ======================================================= plugins/themes */

	/**
	 * Reinstall a clean wordpress.org copy of a plugin or theme with WordPress's own installer.
	 * The current folder is copied to quarantine first and restored if the install fails.
	 *
	 * @param array  $r     Results.
	 * @param string $kind  plugin|theme.
	 * @param string $slug  Slug.
	 * @param array  $state State.
	 * @return array
	 */
	private static function reinstall( &$r, $kind, $slug, &$state ) {
		$list = 'plugin' === $kind ? $r['plugins'] : $r['themes'];
		if ( empty( $list[ $slug ] ) ) {
			return array();
		}
		$info = $list[ $slug ];
		$url  = 'https://downloads.wordpress.org/' . $kind . '/' . rawurlencode( $slug ) . '.' . rawurlencode( $info['version'] ) . '.zip';
		if ( 'plugin' === $kind ) {
			$dest = dirname( Site_Rescuer_Util::plugin_path( $info['file'] ) );
		} else {
			$theme = wp_get_theme( $slug );
			$dest  = $theme->get_stylesheet_directory();
		}
		$files = array();
		if ( is_dir( $dest ) ) {
			$it = new RecursiveIteratorIterator( new RecursiveDirectoryIterator( $dest, FilesystemIterator::SKIP_DOTS ) );
			foreach ( $it as $f ) {
				if ( $f->isFile() ) {
					$files[] = Site_Rescuer_Util::rel( $f->getPathname() );
				}
			}
		}
		/* translators: 1: name, 2: version. */
		$batch = $files ? Site_Rescuer_Quarantine::files( $files, sprintf( __( 'Folder before reinstall: %1$s %2$s', 'exzalted-site-rescuer' ), $info['name'], $info['version'] ), false ) : '';
		if ( is_wp_error( $batch ) ) {
			/* translators: 1: name, 2: error. */
			return array( 'err', sprintf( __( 'Could not back up %1$s before reinstalling it: %2$s', 'exzalted-site-rescuer' ), $info['name'], $batch->get_error_message() ) );
		}

		self::load_upgrader();
		$started  = time();
		$upgrader = 'plugin' === $kind ? new Plugin_Upgrader( new WP_Ajax_Upgrader_Skin() ) : new Theme_Upgrader( new WP_Ajax_Upgrader_Skin() );
		add_filter( 'http_request_args', array( 'Site_Rescuer_Util', 'anonymous_request' ), 10, 2 );
		$result = $upgrader->install(
			$url,
			array(
				'overwrite_package'  => true,
				'clear_update_cache' => false,
			)
		);
		remove_filter( 'http_request_args', array( 'Site_Rescuer_Util', 'anonymous_request' ), 10 );
		if ( is_wp_error( $result ) || ! $result ) {
			if ( $batch ) {
				Site_Rescuer_Quarantine::restore( $batch );
			}
			$msg = is_wp_error( $result ) ? $result->get_error_message() : implode( ' ', (array) $upgrader->skin->get_error_messages() );
			/* translators: 1: name, 2: error. */
			return array( 'err', sprintf( __( 'Could not reinstall %1$s (%2$s). The original was kept.', 'exzalted-site-rescuer' ), $info['name'], $msg ) );
		}

		$rel                    = Site_Rescuer_Util::rel( $dest );
		$state['reinstalled'][] = $rel;
		// A finding is cleared only if its file is gone or was rewritten by the installer and
		// carries no malware signature.
		clearstatcache();
		foreach ( $r['issues'] as $id => $i ) {
			if ( $i['fix'] !== $kind . ':' . $slug && ! ( $i['path'] && Site_Rescuer_Util::is_under( $i['path'], $rel ) ) ) {
				continue;
			}
			$abs = $i['path'] ? Site_Rescuer_Util::abs( $i['path'] ) : '';
			if ( '' === $abs || ! file_exists( $abs ) ) {
				unset( $r['issues'][ $id ] );
				continue;
			}
			if ( is_file( $abs ) && filemtime( $abs ) >= $started - 2 && ! Site_Rescuer_Signatures::has_critical( Site_Rescuer_Signatures::set_for( $abs ), Site_Rescuer_Util::read( $abs ) ) ) {
				unset( $r['issues'][ $id ] );
			}
		}
		/* translators: 1: name, 2: version. */
		return array( 'ok', sprintf( __( 'Reinstalled a clean copy of %1$s %2$s from wordpress.org (settings kept).', 'exzalted-site-rescuer' ), $info['name'], $info['version'] ) );
	}

	/* ================================================================= files */

	/**
	 * Quarantine or surgically repair critical files, and remove fake plugins as a whole.
	 *
	 * @param array $r     Results.
	 * @param array $state State.
	 * @return array
	 */
	private static function fix_files( &$r, &$state ) {
		$plugins = array();
		foreach ( array_keys( Site_Rescuer_Util::plugins() ) as $file ) {
			if ( '.' !== dirname( $file ) ) {
				$plugins[ Site_Rescuer_Util::rel( Site_Rescuer_Util::plugin_path( $file ) ) ] = dirname( $file );
			}
		}
		$own = Site_Rescuer_Util::own_dir();

		// 1. Plugins whose main file is itself malware are fake: remove the whole folder.
		$folders = array();
		foreach ( $r['issues'] as $i ) {
			if ( 'critical' !== $i['severity'] || 'quarantine' !== $i['fix'] || ! isset( $plugins[ $i['path'] ] ) ) {
				continue;
			}
			$dir = Site_Rescuer_Util::rel( Site_Rescuer_Util::plugin_path( $plugins[ $i['path'] ] ) );
			if ( $dir === $own || isset( $r['plugins'][ $plugins[ $i['path'] ] ] ) ) {
				continue; // Never ourselves; wordpress.org plugins are reinstalled instead.
			}
			if ( null === self::strip_injection( Site_Rescuer_Util::read( Site_Rescuer_Util::abs( $i['path'] ) ) ) ) {
				$folders[ $dir ] = $plugins[ $i['path'] ];
			}
		}

		$out        = array();
		$removed    = array();
		$deactivate = array();
		foreach ( $folders as $dir => $slug ) {
			/* translators: %s: plugin folder. */
			$b = Site_Rescuer_Quarantine::directory( $dir, sprintf( __( 'Fake plugin folder: %s', 'exzalted-site-rescuer' ), $slug ) );
			if ( is_wp_error( $b ) ) {
				$out[] = array( 'err', $b->get_error_message() );
				continue;
			}
			$removed[]    = $dir;
			$deactivate[] = $slug . '/';
			/* translators: %s: plugin folder. */
			$out[] = array( 'ok', sprintf( __( 'Removed the fake plugin “%s” completely and deactivated it.', 'exzalted-site-rescuer' ), $slug ) );
		}
		if ( $deactivate ) {
			self::deactivate_prefixes( $deactivate );
		}

		// 2. Remaining critical files: repair if possible, else quarantine.
		$quarantine = array();
		$qids       = array();
		$repaired   = 0;
		foreach ( $r['issues'] as $id => $i ) {
			if ( 'critical' !== $i['severity'] || 'quarantine' !== $i['fix'] || ! $i['path'] || 'wp-config.php' === basename( $i['path'] ) ) {
				continue;
			}
			$abs = Site_Rescuer_Util::abs( $i['path'] );
			clearstatcache( true, $abs );
			if ( ! file_exists( $abs ) ) {
				unset( $r['issues'][ $id ] ); // Removed with its fake plugin folder, or already gone.
				continue;
			}
			$clean = null;
			$base  = strtolower( basename( $i['path'] ) );
			if ( in_array( $base, array( '.htaccess', '.user.ini', 'php.ini' ), true ) ) {
				$clean = self::strip_config_lines( Site_Rescuer_Util::read( $abs ), $i['path'] );
			} elseif ( 'malware_signature' === $i['type'] && Site_Rescuer_Util::is_php_like( $base ) && Site_Rescuer_Util::in_plugin_or_theme( $i['path'] ) ) {
				$clean = self::strip_injection( Site_Rescuer_Util::read( $abs ) );
			}
			if ( null !== $clean ) {
				/* translators: %s: file path. */
				$saved = Site_Rescuer_Quarantine::files( array( $i['path'] ), sprintf( __( 'Original of repaired file: %s', 'exzalted-site-rescuer' ), $i['path'] ), false );
				if ( ! is_wp_error( $saved ) && Site_Rescuer_Util::write( $abs, $clean ) ) {
					clearstatcache( true, $abs );
					if ( Site_Rescuer_Util::read( $abs ) === $clean ) {
						++$repaired;
						unset( $r['issues'][ $id ] );
						continue;
					}
				}
				if ( is_wp_error( $saved ) ) {
					continue; // No backup, no change: the finding stays.
				}
			}
			$quarantine[] = $i['path'];
			$qids[]       = $id;
		}

		if ( $quarantine ) {
			/* translators: %d: count. */
			$batch = Site_Rescuer_Quarantine::files( $quarantine, sprintf( _n( '%d malicious file', '%d malicious files', count( $quarantine ), 'exzalted-site-rescuer' ), count( $quarantine ) ), true );
			if ( is_wp_error( $batch ) ) {
				$out[] = array( 'err', $batch->get_error_message() );
			} else {
				$gone = 0;
				foreach ( $qids as $k => $id ) {
					if ( ! file_exists( Site_Rescuer_Util::abs( $quarantine[ $k ] ) ) ) {
						unset( $r['issues'][ $id ] );
						$removed[] = $quarantine[ $k ];
						++$gone;
					}
				}
				/* translators: %d: count. */
				$out[] = array( 'ok', sprintf( _n( 'Moved %d malicious file to quarantine.', 'Moved %d malicious files to quarantine.', $gone, 'exzalted-site-rescuer' ), $gone ) );
				if ( $gone < count( $quarantine ) ) {
					/* translators: %d: count. */
					$out[] = array( 'warn', sprintf( __( '%d file(s) could not be deleted (permissions) and were neutralised instead.', 'exzalted-site-rescuer' ), count( $quarantine ) - $gone ) );
				}
			}
		}
		if ( $repaired ) {
			/* translators: %d: count. */
			$out[] = array( 'ok', sprintf( _n( 'Removed injected code from %d file and kept its legitimate code.', 'Removed injected code from %d files and kept their legitimate code.', $repaired, 'exzalted-site-rescuer' ), $repaired ) );
		}
		$state['removed'] = $removed;
		return $out;
	}

	/**
	 * Remove plugins from the active lists by folder prefix.
	 *
	 * @param string[] $prefixes Folder prefixes such as "bad-plugin/".
	 */
	private static function deactivate_prefixes( array $prefixes ) {
		$keep   = function ( $rel ) use ( $prefixes ) {
			foreach ( $prefixes as $p ) {
				if ( 0 === strpos( (string) $rel, $p ) ) {
					return false;
				}
			}
			return true;
		};
		$active = (array) get_option( 'active_plugins', array() );
		update_option( 'active_plugins', array_values( array_filter( $active, $keep ) ) );
		if ( is_multisite() ) {
			$network = (array) get_site_option( 'active_sitewide_plugins', array() );
			foreach ( array_keys( $network ) as $rel ) {
				if ( ! $keep( $rel ) ) {
					unset( $network[ $rel ] );
				}
			}
			update_site_option( 'active_sitewide_plugins', $network );
		}
	}

	/**
	 * Check that removed malware did not come back, and remove it again if it did.
	 *
	 * @param array $state State.
	 * @return array
	 */
	private static function recheck( $state ) {
		$back = array();
		foreach ( (array) $state['removed'] as $rel ) {
			if ( file_exists( Site_Rescuer_Util::abs( $rel ) ) ) {
				$back[] = $rel;
			}
		}
		if ( ! $back ) {
			return array( 'ok', __( 'Removed malware stayed removed.', 'exzalted-site-rescuer' ) );
		}
		$files = array();
		foreach ( $back as $rel ) {
			if ( is_dir( Site_Rescuer_Util::abs( $rel ) ) ) {
				Site_Rescuer_Quarantine::directory( $rel, __( 'Malware that restored itself', 'exzalted-site-rescuer' ) );
			} else {
				$files[] = $rel;
			}
		}
		if ( $files ) {
			Site_Rescuer_Quarantine::files( $files, __( 'Malware that restored itself', 'exzalted-site-rescuer' ), true );
		}
		clearstatcache();
		$still = 0;
		foreach ( $back as $rel ) {
			if ( file_exists( Site_Rescuer_Util::abs( $rel ) ) ) {
				++$still;
			}
		}
		if ( $still ) {
			/* translators: %d: count. */
			return array( 'err', sprintf( __( '%d item(s) restored themselves and could not be removed again. Something outside WordPress may be recreating them: ask your host to check the server, then run a new scan.', 'exzalted-site-rescuer' ), $still ) );
		}
		/* translators: %d: count. */
		return array( 'warn', sprintf( __( '%d item(s) restored themselves during cleanup and were removed again. Run a new scan to make sure nothing is left.', 'exzalted-site-rescuer' ), count( $back ) ) );
	}

	/**
	 * Remove malicious directives from .htaccess / .user.ini.
	 *
	 * @param string $content Content.
	 * @param string $path    Path.
	 * @return string|null
	 */
	private static function strip_config_lines( $content, $path ) {
		$clean = $content;
		foreach ( Site_Rescuer_Signatures::set_for( $path ) as $sig ) {
			if ( 'critical' !== $sig[0] || is_array( $sig[2] ) ) {
				continue;
			}
			$body  = substr( $sig[2], 1, strrpos( $sig[2], '/' ) - 1 );
			$clean = (string) preg_replace( '/^[^\n]*?' . $body . '[^\n]*\n?/im', '', $clean );
		}
		return $clean !== $content ? $clean : null;
	}

	/**
	 * Is this valid PHP? Uses the PHP tokenizer in parse mode, nothing is executed.
	 *
	 * @param string $code Code.
	 * @return bool
	 */
	public static function valid_php( $code ) {
		if ( ! function_exists( 'token_get_all' ) || ! defined( 'TOKEN_PARSE' ) ) {
			return true;
		}
		try {
			token_get_all( $code, TOKEN_PARSE );
			return true;
		} catch ( Throwable $e ) {
			return false;
		}
	}

	/**
	 * Remove malicious code that was added to an otherwise normal file.
	 *
	 * Handles payloads hidden behind long runs of whitespace, prepended/appended PHP blocks and
	 * one-line payloads after the opening tag. Every candidate must leave valid PHP with no
	 * critical signature; otherwise null is returned and the file is quarantined instead.
	 *
	 * @param string $content Content.
	 * @return string|null Cleaned content, or null if no safe repair exists.
	 */
	public static function strip_injection( $content ) {
		$php = Site_Rescuer_Signatures::php();
		if ( ! Site_Rescuer_Signatures::has_critical( $php, $content ) ) {
			return null;
		}
		$work  = $content;
		$round = 0;
		while ( $round++ < 8 && Site_Rescuer_Signatures::has_critical( $php, $work ) ) {
			$candidates = array();
			/* Payload pushed off-screen with whitespace: keep what precedes the padding. */
			if ( preg_match_all( '/^((?:\s*<\?php)?)((?:\t{20,}|[ \t]{120,})\S[^\n]{100,})$/m', $work, $mm, PREG_SET_ORDER | PREG_OFFSET_CAPTURE ) ) {
				foreach ( $mm as $m ) {
					if ( Site_Rescuer_Signatures::has_critical( $php, $m[2][0] ) ) {
						$candidates[] = substr_replace( $work, '', $m[2][1], strlen( $m[2][0] ) );
					}
				}
			}
			/* A complete PHP block placed before the real file. */
			if ( preg_match( '/^\s*<\?php\b.*?\?>\s*(?=<\?php|<!DOCTYPE|<html|<\?=)/si', $work, $m ) && Site_Rescuer_Signatures::has_critical( $php, $m[0] ) ) {
				$candidates[] = substr( $work, strlen( $m[0] ) );
			}
			/* A long payload on the first line, right after the opening tag. */
			if ( preg_match( '/^(\s*<\?php)[ \t]*([^\n]{80,})\n/i', $work, $m ) && Site_Rescuer_Signatures::has_critical( $php, $m[2] ) ) {
				$candidates[] = $m[1] . "\n" . substr( $work, strlen( $m[0] ) );
			}
			/* A PHP block added after the end of the real file. */
			if ( preg_match( '/\?>\s*(<\?php\b(?:(?!\?>).)*?(?:\?>)?\s*)$/si', $work, $m ) && Site_Rescuer_Signatures::has_critical( $php, $m[1] ) ) {
				$candidates[] = substr( $work, 0, -strlen( $m[1] ) );
			}
			$next = null;
			foreach ( $candidates as $c ) {
				if ( self::valid_php( $c ) ) {
					$next = $c;
					break;
				}
			}
			if ( null === $next ) {
				return null;
			}
			$work = $next;
		}
		if ( Site_Rescuer_Signatures::has_critical( $php, $work ) || ! self::valid_php( $work ) ) {
			return null;
		}
		// Nothing legitimate left (the whole file was malware): quarantine instead.
		$left = trim( (string) preg_replace( '/<\?php|\?>|\/\*.*?\*\/|\/\/[^\n]*|#[^\n]*/s', '', $work ), " \n\r\t\v\0" );
		return strlen( $left ) > 20 ? $work : null;
	}

	/**
	 * Deactivate malicious snippets (Code Snippets, WPCode) and unschedule PHP cron events.
	 *
	 * @param array $r Results.
	 * @return array
	 */
	private static function fix_stored_code( &$r ) {
		global $wpdb;
		$tables = Site_Rescuer_Scanner::snippet_tables();
		$backup = array();
		$jobs   = array();
		$crons  = _get_cron_array();

		// Pass 1: collect every change and its backup.
		foreach ( $r['issues'] as $id => $i ) {
			if ( 'critical' !== $i['severity'] ) {
				continue;
			}
			if ( 'snippet' === $i['fix'] && preg_match( '/^snippet:(.+):(\d+)$/', $i['ref'], $m ) && in_array( $m[1], $tables, true ) ) {
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- third-party table.
				$old = $wpdb->get_var( $wpdb->prepare( 'SELECT active FROM %i WHERE id = %d', $m[1], (int) $m[2] ) );
				if ( null === $old ) {
					unset( $r['issues'][ $id ] ); // Snippet no longer exists.
					continue;
				}
				$backup[]    = array(
					'table'  => $m[1],
					'pk_col' => 'id',
					'pk'     => (int) $m[2],
					'col'    => 'active',
					'value'  => $old,
				);
				$jobs[ $id ] = array( 'snippet', $m[1], (int) $m[2] );
			} elseif ( 'wpcode' === $i['fix'] && preg_match( '/^wpcode:(\d+)$/', $i['ref'], $m ) ) {
				$post = get_post( (int) $m[1] );
				if ( ! $post || 'wpcode' !== $post->post_type ) {
					unset( $r['issues'][ $id ] );
					continue;
				}
				$backup[]    = array(
					'table'  => $wpdb->posts,
					'pk_col' => 'ID',
					'pk'     => (int) $post->ID,
					'col'    => 'post_status',
					'value'  => $post->post_status,
				);
				$jobs[ $id ] = array( 'wpcode', (int) $post->ID );
			} elseif ( 'cronevent' === $i['fix'] && preg_match( '/^cronevent:(\d+):(.+):([a-f0-9]{32})$/', $i['ref'], $m ) ) {
				$ts = (int) $m[1];
				if ( ! isset( $crons[ $ts ][ $m[2] ][ $m[3] ] ) ) {
					unset( $r['issues'][ $id ] );
					continue;
				}
				$ev          = $crons[ $ts ][ $m[2] ][ $m[3] ];
				$args        = isset( $ev['args'] ) ? $ev['args'] : array();
				$backup[]    = array(
					'op'       => 'cron',
					'table'    => $wpdb->options,
					'pk_col'   => '',
					'pk'       => 0,
					'col'      => '',
					'value'    => '',
					'ts'       => $ts,
					'hook'     => $m[2],
					'args'     => $args,
					'schedule' => isset( $ev['schedule'] ) ? $ev['schedule'] : false,
				);
				$jobs[ $id ] = array( 'cron', $ts, $m[2], $args, $m[3] );
			}
		}
		if ( ! $backup ) {
			return array();
		}
		if ( ! Site_Rescuer_Quarantine::db_rows( $backup, __( 'Snippets and scheduled tasks before cleanup', 'exzalted-site-rescuer' ) ) ) {
			return array( 'err', __( 'Could not save a backup of the code snippets and scheduled tasks, so nothing was changed.', 'exzalted-site-rescuer' ) );
		}

		// Pass 2: apply each change and confirm it before clearing the finding.
		$counts = array(
			'snippet' => 0,
			'cron'    => 0,
			'failed'  => 0,
		);
		foreach ( $jobs as $id => $job ) {
			$done = false;
			if ( 'snippet' === $job[0] ) {
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- third-party table.
				$wpdb->update( $job[1], array( 'active' => 0 ), array( 'id' => $job[2] ) );
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- verifying the change.
				$done = '0' === (string) $wpdb->get_var( $wpdb->prepare( 'SELECT active FROM %i WHERE id = %d', $job[1], $job[2] ) );
				$type = 'snippet';
			} elseif ( 'wpcode' === $job[0] ) {
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- direct update avoids running WPCode save hooks.
				$wpdb->update( $wpdb->posts, array( 'post_status' => 'draft' ), array( 'ID' => $job[1] ) );
				clean_post_cache( $job[1] );
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- verifying the change.
				$done = 'draft' === $wpdb->get_var( $wpdb->prepare( 'SELECT post_status FROM %i WHERE ID = %d', $wpdb->posts, $job[1] ) );
				$type = 'snippet';
			} else {
				wp_unschedule_event( $job[1], $job[2], $job[3] );
				$now  = _get_cron_array();
				$done = ! isset( $now[ $job[1] ][ $job[2] ][ $job[4] ] );
				$type = 'cron';
			}
			if ( $done ) {
				unset( $r['issues'][ $id ] );
				++$counts[ $type ];
			} else {
				++$counts['failed'];
			}
		}
		wp_cache_flush();
		$out = array();
		if ( $counts['snippet'] ) {
			/* translators: %d: count. */
			$out[] = array( 'ok', sprintf( _n( 'Switched off %d malicious code snippet.', 'Switched off %d malicious code snippets.', $counts['snippet'], 'exzalted-site-rescuer' ), $counts['snippet'] ) );
		}
		if ( $counts['cron'] ) {
			/* translators: %d: count. */
			$out[] = array( 'ok', sprintf( _n( 'Unscheduled %d task that ran malicious PHP.', 'Unscheduled %d tasks that ran malicious PHP.', $counts['cron'], 'exzalted-site-rescuer' ), $counts['cron'] ) );
		}
		if ( $counts['failed'] ) {
			/* translators: %d: count. */
			$out[] = array( 'err', sprintf( _n( '%d snippet or task could not be switched off. It is still listed in Scan results.', '%d snippets or tasks could not be switched off. They are still listed in Scan results.', $counts['failed'], 'exzalted-site-rescuer' ), $counts['failed'] ) );
		}
		return $out;
	}

	/**
	 * Unschedule cron events created by malware.
	 *
	 * @param array $r Results.
	 * @return array
	 */
	private static function fix_cron( &$r ) {
		global $wpdb;
		$hooks = array();
		foreach ( $r['issues'] as $id => $i ) {
			if ( 'cron' === $i['fix'] ) {
				$hooks[ $id ] = substr( $i['ref'], 5 );
			}
		}
		if ( ! $hooks ) {
			return array();
		}
		$backup = array();
		foreach ( (array) _get_cron_array() as $ts => $events ) {
			foreach ( (array) $events as $hook => $list ) {
				if ( ! in_array( $hook, $hooks, true ) ) {
					continue;
				}
				foreach ( (array) $list as $ev ) {
					$backup[] = array(
						'op'       => 'cron',
						'table'    => $wpdb->options,
						'pk_col'   => '',
						'pk'       => 0,
						'col'      => '',
						'value'    => '',
						'ts'       => (int) $ts,
						'hook'     => $hook,
						'args'     => isset( $ev['args'] ) ? $ev['args'] : array(),
						'schedule' => isset( $ev['schedule'] ) ? $ev['schedule'] : false,
					);
				}
			}
		}
		if ( $backup && ! Site_Rescuer_Quarantine::db_rows( $backup, __( 'Scheduled tasks before cleanup', 'exzalted-site-rescuer' ) ) ) {
			return array( 'err', __( 'Could not save a backup of the scheduled tasks, so nothing was changed.', 'exzalted-site-rescuer' ) );
		}
		$n      = 0;
		$failed = 0;
		foreach ( $hooks as $id => $hook ) {
			wp_unschedule_hook( $hook );
			if ( false === wp_next_scheduled( $hook ) ) {
				unset( $r['issues'][ $id ] );
				++$n;
			} else {
				++$failed;
			}
		}
		$out = array();
		if ( $n ) {
			/* translators: %d: count. */
			$out[] = array( 'ok', sprintf( _n( 'Removed %d scheduled task created by malware.', 'Removed %d scheduled tasks created by malware.', $n, 'exzalted-site-rescuer' ), $n ) );
		}
		if ( $failed ) {
			/* translators: %d: count. */
			$out[] = array( 'err', sprintf( _n( '%d scheduled task could not be removed. It is still listed in Scan results.', '%d scheduled tasks could not be removed. They are still listed in Scan results.', $failed, 'exzalted-site-rescuer' ), $failed ) );
		}
		return $out;
	}

	/* ============================================================== database */

	/**
	 * Strip injected code from database rows.
	 *
	 * @param array $r Results.
	 * @return array
	 */
	private static function fix_db( &$r ) {
		global $wpdb;
		$map      = array(
			'posts'    => array( $wpdb->posts, 'ID', 'post_content' ),
			'postmeta' => array( $wpdb->postmeta, 'meta_id', 'meta_value' ),
			'options'  => array( $wpdb->options, 'option_id', 'option_value' ),
		);
		$patterns = array();
		foreach ( Site_Rescuer_Signatures::db() as $s ) {
			if ( 'critical' === $s[0] && ! is_array( $s[2] ) ) {
				$patterns[] = $s[2];
			}
		}

		// Pass 1: work out every change and back it up before anything is touched.
		$backup  = array();
		$deletes = array();
		$updates = array();
		$skipped = 0;
		foreach ( $r['issues'] as $id => $i ) {
			if ( 'critical' !== $i['severity'] ) {
				continue;
			}
			if ( 'db_delete' === $i['fix'] && 0 === strpos( $i['ref'], 'option:' ) ) {
				$name = substr( $i['ref'], 7 );
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- backing up the raw row before deleting it.
				$row = $wpdb->get_row( $wpdb->prepare( 'SELECT option_id, option_name, option_value, autoload FROM %i WHERE option_name = %s', $wpdb->options, $name ) );
				if ( ! $row ) {
					unset( $r['issues'][ $id ] ); // Already gone.
					continue;
				}
				$backup[]       = array(
					'op'       => 'delete',
					'table'    => $wpdb->options,
					'pk_col'   => 'option_id',
					'pk'       => (int) $row->option_id,
					'col'      => 'option_value',
					'value'    => $row->option_value,
					'name'     => $row->option_name,
					'autoload' => $row->autoload,
				);
				$deletes[ $id ] = $name;
				continue;
			}
			if ( 'db' !== $i['fix'] ) {
				continue;
			}
			list( $table, $pk ) = array_pad( explode( ':', $i['ref'] ), 2, 0 );
			if ( ! isset( $map[ $table ] ) ) {
				continue;
			}
			list( $t, $pkc, $col ) = $map[ $table ];
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- reading the raw row to clean it.
			$raw = $wpdb->get_var( $wpdb->prepare( 'SELECT %i FROM %i WHERE %i = %d', $col, $t, $pkc, $pk ) );
			if ( null === $raw ) {
				unset( $r['issues'][ $id ] ); // Row no longer exists.
				continue;
			}
			$new = self::clean_value( $raw, $patterns );
			if ( null === $new || $new === $raw || self::still_infected( $new, $patterns ) ) {
				++$skipped; // Could not clean it completely: leave the value and the finding in place.
				continue;
			}
			$backup[]       = array(
				'table'  => $t,
				'pk_col' => $pkc,
				'pk'     => (int) $pk,
				'col'    => $col,
				'value'  => $raw,
			);
			$updates[ $id ] = array( $t, $pkc, (int) $pk, $col, $new );
		}

		$out = array();
		if ( $backup ) {
			/* translators: %d: count. */
			$batch = Site_Rescuer_Quarantine::db_rows( $backup, sprintf( __( 'Database values before cleanup (%d)', 'exzalted-site-rescuer' ), count( $backup ) ) );
			if ( ! $batch ) {
				return array( 'err', __( 'Could not save a backup of the database values, so nothing was changed.', 'exzalted-site-rescuer' ) );
			}
			// Pass 2: apply each change, then read it back. A finding is only cleared once the
			// database confirms the change; anything that failed stays in Scan results.
			$cleaned = 0;
			$deleted = 0;
			$failed  = 0;
			foreach ( $updates as $id => $u ) {
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- writing the cleaned raw row.
				$wpdb->update( $u[0], array( $u[3] => $u[4] ), array( $u[1] => $u[2] ) );
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- verifying the write.
				$now = $wpdb->get_var( $wpdb->prepare( 'SELECT %i FROM %i WHERE %i = %d', $u[3], $u[0], $u[1], $u[2] ) );
				if ( null === $now || ( $now !== $u[4] && self::still_infected( $now, $patterns ) ) ) {
					++$failed;
					continue;
				}
				unset( $r['issues'][ $id ] );
				++$cleaned;
			}
			foreach ( $deletes as $id => $name ) {
				delete_option( $name );
				wp_cache_delete( $name, 'options' );
				wp_cache_delete( 'alloptions', 'options' );
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- verifying the delete without the object cache.
				$still = $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE option_name = %s', $wpdb->options, $name ) );
				if ( (int) $still ) {
					++$failed;
					continue;
				}
				unset( $r['issues'][ $id ] );
				++$deleted;
			}
			wp_cache_flush();
			if ( $cleaned ) {
				/* translators: %d: count. */
				$out[] = array( 'ok', sprintf( _n( 'Removed injected code from %d database entry.', 'Removed injected code from %d database entries.', $cleaned, 'exzalted-site-rescuer' ), $cleaned ) );
			}
			if ( $deleted ) {
				/* translators: %d: count. */
				$out[] = array( 'ok', sprintf( _n( 'Deleted %d setting that stored a malware payload.', 'Deleted %d settings that stored malware payloads.', $deleted, 'exzalted-site-rescuer' ), $deleted ) );
			}
			if ( $failed ) {
				/* translators: %d: count. */
				$out[] = array( 'err', sprintf( _n( '%d database change could not be saved. It is still listed in Scan results.', '%d database changes could not be saved. They are still listed in Scan results.', $failed, 'exzalted-site-rescuer' ), $failed ) );
			}
		}
		if ( $skipped ) {
			/* translators: %d: count. */
			$out[] = array( 'warn', sprintf( _n( '%d database entry could not be cleaned safely and was left unchanged. Review it in Scan results.', '%d database entries could not be cleaned safely and were left unchanged. Review them in Scan results.', $skipped, 'exzalted-site-rescuer' ), $skipped ) );
		}
		return $out;
	}

	/**
	 * Clean a raw value. Serialized data is edited as text, token by token, so strings
	 * inside arrays and inside objects (of any class, including private and protected
	 * properties and nested serialized strings) are all cleaned, their lengths are
	 * recalculated, and no object is ever created. Returns null when the value cannot be
	 * cleaned safely (a pattern failed, the data is malformed, nested unreasonably deep, or
	 * the payload sits in data that cannot be edited), so the caller leaves it untouched.
	 *
	 * @param string $raw      Raw value.
	 * @param array  $patterns Regexes.
	 * @return string|null
	 */
	public static function clean_value( $raw, $patterns ) {
		$failed = false;
		$clean  = self::clean_text( (string) $raw, $patterns, $failed, 0 );
		return $failed ? null : $clean;
	}

	/**
	 * Clean plain text, or serialized data when the text is serialized.
	 *
	 * @param string $text     Text.
	 * @param array  $patterns Regexes.
	 * @param bool   $failed   Set to true when the text cannot be cleaned safely.
	 * @param int    $depth    Nesting depth of serialized strings.
	 * @return string
	 */
	private static function clean_text( $text, $patterns, &$failed, $depth ) {
		if ( $depth > 8 ) {
			$failed = true;
			return $text;
		}
		if ( is_serialized( $text ) ) {
			return self::clean_serialized( $text, $patterns, $failed, $depth );
		}
		foreach ( $patterns as $p ) {
			$next = preg_replace( $p, '', $text );
			if ( null === $next ) {
				$failed = true; // Regex error (for example a backtrack limit): keep the original.
				return $text;
			}
			$text = $next;
		}
		return $text;
	}

	/**
	 * Clean every string inside serialized data without unserializing it.
	 *
	 * @param string $data     Serialized data.
	 * @param array  $patterns Regexes.
	 * @param bool   $failed   Set to true when the data cannot be cleaned safely.
	 * @param int    $depth    Nesting depth of serialized strings.
	 * @return string
	 */
	private static function clean_serialized( $data, $patterns, &$failed, $depth ) {
		$len    = strlen( $data );
		$pos    = 0;
		$out    = '';
		$nest   = 0;
		$tokens = 0;
		while ( $pos < $len && ! $failed ) {
			$type = $data[ $pos ];
			if ( ++$tokens > 200000 ) {
				$failed = true;
				break;
			}
			if ( '}' === $type ) {
				--$nest;
				$out .= '}';
				++$pos;
				continue;
			}
			if ( 'N' === $type && ';' === substr( $data, $pos + 1, 1 ) ) {
				$out .= 'N;';
				$pos += 2;
				continue;
			}
			if ( ! preg_match( '/\G([bidrRsaOCE]):/', $data, $m, 0, $pos ) ) {
				$failed = true;
				break;
			}
			switch ( $type ) {
				case 'b':
				case 'i':
				case 'd':
				case 'r':
				case 'R':
					$end = strpos( $data, ';', $pos );
					if ( false === $end ) {
						$failed = true;
						break 2;
					}
					$out .= substr( $data, $pos, $end - $pos + 1 );
					$pos  = $end + 1;
					break;
				case 's':
					if ( ! preg_match( '/\Gs:(\d+):"/', $data, $m, 0, $pos ) ) {
						$failed = true;
						break 2;
					}
					$start = $pos + strlen( $m[0] );
					$n     = (int) $m[1];
					if ( '";' !== substr( $data, $start + $n, 2 ) ) {
						$failed = true;
						break 2;
					}
					$value = self::clean_text( substr( $data, $start, $n ), $patterns, $failed, $depth + 1 );
					$out  .= 's:' . strlen( $value ) . ':"' . $value . '";';
					$pos   = $start + $n + 2;
					break;
				case 'a':
					if ( ! preg_match( '/\Ga:\d+:\{/', $data, $m, 0, $pos ) ) {
						$failed = true;
						break 2;
					}
					$out .= $m[0];
					$pos += strlen( $m[0] );
					++$nest;
					break;
				case 'O':
				case 'E':
					// Object or enum header: copied unchanged; the object's properties follow as tokens.
					if ( ! preg_match( '/\G[OE]:(\d+):"/', $data, $m, 0, $pos ) ) {
						$failed = true;
						break 2;
					}
					$after = $pos + strlen( $m[0] ) + (int) $m[1];
					$tail  = 'O' === $type ? '/\G":\d+:\{/' : '/\G";/';
					if ( ! preg_match( $tail, $data, $t, 0, $after ) ) {
						$failed = true;
						break 2;
					}
					$out .= substr( $data, $pos, $after - $pos ) . $t[0];
					$pos  = $after + strlen( $t[0] );
					if ( 'O' === $type ) {
						++$nest;
					}
					break;
				default:
					// C: custom-serialized object; its inner format belongs to the class, so it
					// is never edited. If the payload is inside it, leave the whole value alone.
					if ( ! preg_match( '/\GC:(\d+):"/', $data, $m, 0, $pos ) ) {
						$failed = true;
						break 2;
					}
					$after = $pos + strlen( $m[0] ) + (int) $m[1];
					if ( ! preg_match( '/\G":(\d+):\{/', $data, $t, 0, $after ) ) {
						$failed = true;
						break 2;
					}
					$body_start = $after + strlen( $t[0] );
					$body       = substr( $data, $body_start, (int) $t[1] );
					$probe      = false;
					if ( self::clean_text( $body, $patterns, $probe, $depth + 1 ) !== $body || $probe ) {
						$failed = true;
						break 2;
					}
					$out .= substr( $data, $pos, $body_start - $pos ) . $body . '}';
					$pos  = $body_start + (int) $t[1] + 1;
					break;
			}
			if ( $nest > 64 ) {
				$failed = true; // Too deep: do not touch it.
			}
		}
		if ( $failed || 0 !== $nest ) {
			$failed = true;
			return $data;
		}
		// Parse the result again (still without unserializing) to confirm it is well formed.
		if ( $out !== $data ) {
			$recheck = false;
			if ( self::clean_serialized( $out, array(), $recheck, $depth ) !== $out || $recheck ) {
				$failed = true;
				return $data;
			}
		}
		return $out;
	}

	/**
	 * Whether any critical database pattern still matches a value.
	 *
	 * @param string $value    Raw value.
	 * @param array  $patterns Regexes.
	 * @return bool True if a payload is still there, or if it cannot be checked.
	 */
	private static function still_infected( $value, $patterns ) {
		foreach ( $patterns as $p ) {
			$hit = preg_match( $p, (string) $value );
			if ( false === $hit || $hit ) {
				return true;
			}
		}
		return false;
	}

	/* ============================================================ settings */

	/**
	 * Close open admin registration.
	 *
	 * @param array $r Results.
	 * @return array
	 */
	private static function fix_settings( &$r ) {
		global $wpdb;
		$backup = array();
		foreach ( array( 'default_role', 'users_can_register' ) as $name ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- backing up the raw row.
			$row = $wpdb->get_row( $wpdb->prepare( 'SELECT option_id, option_value FROM %i WHERE option_name = %s', $wpdb->options, $name ) );
			if ( $row ) {
				$backup[] = array(
					'table'  => $wpdb->options,
					'pk_col' => 'option_id',
					'pk'     => (int) $row->option_id,
					'col'    => 'option_value',
					'value'  => $row->option_value,
				);
			}
		}
		if ( $backup && ! Site_Rescuer_Quarantine::db_rows( $backup, __( 'Settings: default user role and registration', 'exzalted-site-rescuer' ) ) ) {
			return array( 'err', __( 'Could not save a backup of the registration settings, so nothing was changed.', 'exzalted-site-rescuer' ) );
		}
		update_option( 'default_role', 'subscriber' );
		update_option( 'users_can_register', 0 );
		if ( 'subscriber' !== get_option( 'default_role' ) || get_option( 'users_can_register' ) ) {
			return array( 'err', __( 'Could not change the registration settings. Set New User Default Role to Subscriber under Settings → General.', 'exzalted-site-rescuer' ) );
		}
		foreach ( $r['issues'] as $id => $i ) {
			if ( 'settings' === $i['fix'] ) {
				unset( $r['issues'][ $id ] );
			}
		}
		return array( 'ok', __( 'New users now get the Subscriber role and open registration is closed.', 'exzalted-site-rescuer' ) );
	}

	/**
	 * Remove all roles from hidden administrator accounts.
	 *
	 * @param array $r Results.
	 * @return array
	 */
	private static function fix_users( &$r ) {
		global $wpdb;
		$cap    = $wpdb->get_blog_prefix() . 'capabilities';
		$n      = 0;
		$failed = 0;
		foreach ( $r['issues'] as $id => $i ) {
			if ( 'user' !== $i['fix'] ) {
				continue;
			}
			$uid = (int) substr( $i['ref'], 5 );
			if ( get_current_user_id() === $uid ) {
				continue;
			}
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- bypassing filters malware uses to hide the account.
			$row = $wpdb->get_row( $wpdb->prepare( 'SELECT umeta_id, meta_value FROM %i WHERE user_id = %d AND meta_key = %s', $wpdb->usermeta, $uid, $cap ) );
			if ( ! $row ) {
				unset( $r['issues'][ $id ] ); // Account has no role here any more.
				continue;
			}
			if ( $row ) {
				$saved = Site_Rescuer_Quarantine::db_rows(
					array(
						array(
							'table'  => $wpdb->usermeta,
							'pk_col' => 'umeta_id',
							'pk'     => (int) $row->umeta_id,
							'col'    => 'meta_value',
							'value'  => $row->meta_value,
						),
					),
					/* translators: %s: issue title. */
					sprintf( __( 'Role removed from hidden account: %s', 'exzalted-site-rescuer' ), $i['title'] )
				);
				if ( ! $saved ) {
					++$failed;
					continue;
				}
				update_user_meta( $uid, $cap, array() );
				clean_user_cache( $uid );
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- verifying without filters malware may add.
				$now = $wpdb->get_var( $wpdb->prepare( 'SELECT meta_value FROM %i WHERE user_id = %d AND meta_key = %s', $wpdb->usermeta, $uid, $cap ) );
				if ( null !== $now && array() !== maybe_unserialize( $now ) ) {
					++$failed;
					continue;
				}
				WP_Session_Tokens::get_instance( $uid )->destroy_all();
				++$n;
				unset( $r['issues'][ $id ] );
			}
		}
		$out = array();
		if ( $failed ) {
			/* translators: %d: count. */
			$out[] = array( 'err', sprintf( _n( 'Could not remove the permissions of %d hidden administrator. It is still listed in Scan results.', 'Could not remove the permissions of %d hidden administrators. They are still listed in Scan results.', $failed, 'exzalted-site-rescuer' ), $failed ) );
		}
		if ( ! $n ) {
			return $out;
		}
		/* translators: %d: count. */
		$out[] = array( 'ok', sprintf( _n( 'Removed every permission from %d hidden administrator and logged it out. Delete it under Users once the site is clean.', 'Removed every permission from %d hidden administrators and logged them out. Delete them under Users once the site is clean.', $n, 'exzalted-site-rescuer' ), $n ) );
		return $out;
	}

	/* ============================================================ wp-config */

	/**
	 * Location of wp-config.php.
	 *
	 * @return string
	 */
	public static function wpconfig_path() {
		if ( file_exists( ABSPATH . 'wp-config.php' ) ) {
			return ABSPATH . 'wp-config.php';
		}
		$up = dirname( untrailingslashit( ABSPATH ) );
		return ( file_exists( $up . '/wp-config.php' ) && ! file_exists( $up . '/wp-settings.php' ) ) ? $up . '/wp-config.php' : '';
	}

	/**
	 * Write wp-config.php only if the new content is still valid PHP.
	 * No copy of the file is ever stored, because it holds the database password and security keys.
	 *
	 * @param string $path    Path.
	 * @param string $content New content.
	 * @return bool
	 */
	private static function write_wpconfig( $path, $content ) {
		if ( ! self::valid_php( $content ) ) {
			return false;
		}
		return Site_Rescuer_Util::write( $path, $content );
	}

	/**
	 * Add DISALLOW_FILE_EDIT to wp-config.php.
	 *
	 * @param array $r Results.
	 * @return array
	 */
	private static function disable_file_edit( &$r ) {
		if ( defined( 'DISALLOW_FILE_EDIT' ) && DISALLOW_FILE_EDIT ) {
			return array();
		}
		$path = self::wpconfig_path();
		$c    = $path ? Site_Rescuer_Util::read( $path ) : '';
		if ( ! $c || ! wp_is_writable( $path ) ) {
			return array( 'warn', __( 'wp-config.php is not writable. Add define( \'DISALLOW_FILE_EDIT\', true ); to it by hand.', 'exzalted-site-rescuer' ) );
		}
		if ( preg_match( '/define\s*\(\s*[\'"]DISALLOW_FILE_EDIT[\'"]/', $c ) ) {
			return array();
		}
		$line = "define( 'DISALLOW_FILE_EDIT', true ); // Added by Site Rescuer.\n";
		if ( preg_match( "/\/\*\s*That's all, stop editing/i", $c, $m, PREG_OFFSET_CAPTURE ) || preg_match( '/require_once\s*\(?\s*ABSPATH\s*\.\s*[\'"]wp-settings\.php/', $c, $m, PREG_OFFSET_CAPTURE ) ) {
			if ( ! self::write_wpconfig( $path, substr_replace( $c, $line, $m[0][1], 0 ) ) ) {
				return array( 'warn', __( 'wp-config.php was left unchanged because the edit could not be verified. Add define( \'DISALLOW_FILE_EDIT\', true ); to it by hand.', 'exzalted-site-rescuer' ) );
			}
			foreach ( $r['issues'] as $id => $i ) {
				if ( 'file_edit' === $i['type'] ) {
					unset( $r['issues'][ $id ] );
				}
			}
			return array( 'ok', __( 'Disabled the built-in theme/plugin code editor.', 'exzalted-site-rescuer' ) );
		}
		return array( 'warn', __( 'Could not find where to add DISALLOW_FILE_EDIT in wp-config.php.', 'exzalted-site-rescuer' ) );
	}

	/**
	 * Replace the security keys and salts in wp-config.php.
	 *
	 * @return array
	 */
	public static function rotate_salts() {
		$path = self::wpconfig_path();
		$c    = $path ? Site_Rescuer_Util::read( $path ) : '';
		if ( ! $c || ! wp_is_writable( $path ) ) {
			return array( 'warn', __( 'wp-config.php is not writable, so the security keys were not changed. Generate new ones at https://api.wordpress.org/secret-key/1.1/salt/ and paste them in by hand.', 'exzalted-site-rescuer' ) );
		}
		$new   = $c;
		$count = 0;
		foreach ( array( 'AUTH_KEY', 'SECURE_AUTH_KEY', 'LOGGED_IN_KEY', 'NONCE_KEY', 'AUTH_SALT', 'SECURE_AUTH_SALT', 'LOGGED_IN_SALT', 'NONCE_SALT' ) as $k ) {
			$new = (string) preg_replace_callback(
				'/define\s*\(\s*([\'"])' . $k . '\1\s*,\s*([\'"])(?:\\\\.|(?!\2).)*\2\s*\)\s*;/s',
				function () use ( $k, &$count ) {
					++$count;
					$salt = str_replace( array( "'", '\\' ), '', wp_generate_password( 80, true, true ) );
					return "define( '" . $k . "', '" . substr( $salt, 0, 64 ) . "' );";
				},
				$new
			);
		}
		if ( ! $count ) {
			return array( 'warn', __( 'No security keys were found in wp-config.php to rotate.', 'exzalted-site-rescuer' ) );
		}
		if ( ! self::write_wpconfig( $path, $new ) ) {
			return array( 'warn', __( 'wp-config.php was left unchanged because the edit could not be verified. Generate new keys at https://api.wordpress.org/secret-key/1.1/salt/ and paste them in by hand.', 'exzalted-site-rescuer' ) );
		}
		/* translators: %d: count. */
		return array( 'ok', sprintf( __( 'Rotated %d security keys. Every stolen login cookie is now invalid, and you will need to log in again.', 'exzalted-site-rescuer' ), $count ) );
	}

	/* ================================================================ health */

	/**
	 * Check the homepage still loads.
	 *
	 * @return array
	 */
	private static function health_check() {
		$res  = wp_remote_get(
			home_url( '/' ),
			array(
				'timeout'     => 25,
				'redirection' => 3,
				// Loopback to this same site.
				'sslverify'   => apply_filters( 'https_local_ssl_verify', false ), // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- core filter.
			)
		);
		$code = is_wp_error( $res ) ? 0 : (int) wp_remote_retrieve_response_code( $res );
		if ( $code >= 500 ) {
			/* translators: %d: HTTP status. */
			return array( 'err', sprintf( __( 'The homepage now returns error %d. A removed file may have been needed: restore the newest item in the Quarantine tab, then scan again.', 'exzalted-site-rescuer' ), $code ) );
		}
		if ( $code >= 200 && $code < 400 ) {
			/* translators: %d: HTTP status. */
			return array( 'ok', sprintf( __( 'The homepage loads normally (HTTP %d).', 'exzalted-site-rescuer' ), $code ) );
		}
		return array();
	}
}
