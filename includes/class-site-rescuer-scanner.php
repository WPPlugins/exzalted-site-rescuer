<?php
/**
 * Step-based scanner. Each step is short, so large sites never hit PHP time limits.
 *
 * @package ExZaltedSiteRescuer
 */

defined( 'ABSPATH' ) || exit;

/**
 * Scanner.
 */
class Site_Rescuer_Scanner {

	const STATE = 'site_rescuer_scan_state';

	/* ================================================================ control */

	/**
	 * Start a scan.
	 *
	 * @param string $type   full|quick.
	 * @param string $origin manual|scheduled.
	 * @return array Progress.
	 */
	public static function start( $type = 'full', $origin = 'manual' ) {
		/**
		 * Filter the allowed scan types. Add-ons can add their own (for example "deep"), then
		 * adjust the steps with site_rescuer_scan_queue.
		 *
		 * @param string[] $types Allowed types.
		 */
		$types = (array) apply_filters( 'site_rescuer_scan_types', array( 'full', 'quick' ) );
		$type  = in_array( $type, $types, true ) ? $type : 'full';

		$prev          = Site_Rescuer_Util::results();
		$r             = Site_Rescuer_Util::empty_results();
		$r['type']     = $type;
		$r['origin']   = $origin;
		$r['started']  = time();
		$r['previous'] = array(
			'finished' => $prev['finished'],
			'counts'   => Site_Rescuer_Util::counts( $prev ),
		);
		Site_Rescuer_Util::save_results( $r );

		$queue = array( 'core' );
		if ( 'full' === $type ) {
			foreach ( array_keys( Site_Rescuer_Util::plugins() ) as $file ) {
				$queue[] = 'plugin:' . $file;
			}
			foreach ( array_keys( wp_get_themes() ) as $slug ) {
				$queue[] = 'theme:' . $slug;
			}
		}
		$queue[] = 'index';
		$queue[] = 'files:0';
		if ( Site_Rescuer::settings( 'scan_db' ) ) {
			$queue = array_merge( $queue, array( 'posts:0', 'postmeta:0', 'options:0' ) );
		}
		$queue = array_merge( $queue, array( 'stored_code', 'tainted', 'users', 'config' ) );

		/**
		 * Filter the scan queue. Add custom step names and handle them with site_rescuer_scan_step_handlers.
		 *
		 * @param string[] $queue Step names.
		 * @param string   $type  full|quick.
		 */
		$queue   = apply_filters( 'site_rescuer_scan_queue', $queue, $type );
		$queue[] = 'finish';

		update_option(
			self::STATE,
			array(
				'queue'       => array_values( $queue ),
				'done'        => 0,
				'type'        => $type,
				'origin'      => $origin,
				'total_files' => 0,
				'core_root'   => array(),
				'updated'     => time(),
			),
			false
		);
		Site_Rescuer_Util::log(
			'quick' === $type
				? __( 'Quick scan started.', 'exzalted-site-rescuer' )
				: ( 'scheduled' === $origin ? __( 'Scheduled full scan started.', 'exzalted-site-rescuer' ) : __( 'Full scan started.', 'exzalted-site-rescuer' ) )
		);
		return self::progress( get_option( self::STATE ), __( 'Starting…', 'exzalted-site-rescuer' ) );
	}

	/**
	 * Is a scan in progress (and recently active)?
	 *
	 * @return bool
	 */
	public static function running() {
		$s = get_option( self::STATE );
		return is_array( $s ) && ! empty( $s['queue'] ) && ( time() - (int) $s['updated'] ) < 15 * MINUTE_IN_SECONDS;
	}

	/**
	 * Cancel the running scan.
	 */
	public static function stop() {
		delete_option( self::STATE );
		Site_Rescuer_Quarantine::clean_tmp();
		Site_Rescuer_Util::log( __( 'Scan stopped.', 'exzalted-site-rescuer' ) );
	}

	/**
	 * Run one step.
	 *
	 * @return array Progress.
	 */
	public static function step() {
		$state = get_option( self::STATE );
		if ( ! is_array( $state ) || empty( $state['queue'] ) ) {
			return array(
				'finished' => true,
				'percent'  => 100,
				'label'    => __( 'Done', 'exzalted-site-rescuer' ),
			);
		}

		$step  = array_shift( $state['queue'] );
		$parts = explode( ':', $step, 2 );
		$name  = $parts[0];
		$arg   = isset( $parts[1] ) ? $parts[1] : '';
		$r     = Site_Rescuer_Util::results();
		$label = '';

		try {
			switch ( $name ) {
				case 'core':
					$label = __( 'Verifying WordPress core files', 'exzalted-site-rescuer' );
					self::scan_core( $r, $state );
					break;
				case 'plugin':
					/* translators: %s: plugin folder. */
					$label = sprintf( __( 'Verifying plugin: %s', 'exzalted-site-rescuer' ), '.' === dirname( $arg ) ? basename( $arg, '.php' ) : dirname( $arg ) );
					self::scan_plugin( $r, $arg );
					break;
				case 'theme':
					/* translators: %s: theme folder. */
					$label = sprintf( __( 'Verifying theme: %s', 'exzalted-site-rescuer' ), $arg );
					self::scan_theme( $r, $arg );
					break;
				case 'index':
					$label = __( 'Listing files to scan', 'exzalted-site-rescuer' );
					self::build_index( $r, $state );
					break;
				case 'files':
					$next  = self::scan_files( $r, $state, (int) $arg );
					$label = sprintf(
						/* translators: 1: files done, 2: total files. */
						__( 'Scanning files for malware (%1$s of %2$s)', 'exzalted-site-rescuer' ),
						number_format_i18n( min( $next, $state['total_files'] ) ),
						number_format_i18n( $state['total_files'] )
					);
					if ( $next < $state['total_files'] ) {
						array_unshift( $state['queue'], 'files:' . $next );
					}
					break;
				case 'posts':
				case 'postmeta':
				case 'options':
					/* translators: %s: database table kind. */
					$label = sprintf( __( 'Scanning database: %s', 'exzalted-site-rescuer' ), $name );
					$next  = self::scan_table( $r, $name, (int) $arg );
					if ( $next ) {
						array_unshift( $state['queue'], $name . ':' . $next );
					}
					break;
				case 'stored_code':
					$label = __( 'Checking PHP stored in the database (snippets and scheduled tasks)', 'exzalted-site-rescuer' );
					self::scan_stored_code( $r );
					break;
				case 'tainted':
					$label = __( 'Finding settings and tasks used by malware', 'exzalted-site-rescuer' );
					self::scan_tainted( $r );
					break;
				case 'users':
					$label = __( 'Checking administrator accounts', 'exzalted-site-rescuer' );
					self::scan_users( $r );
					break;
				case 'config':
					$label = __( 'Checking settings and configuration', 'exzalted-site-rescuer' );
					self::scan_config( $r );
					break;
				case 'finish':
					$label         = __( 'Finished', 'exzalted-site-rescuer' );
					$r['finished'] = time();
					Site_Rescuer_Quarantine::clean_tmp();
					Site_Rescuer_Util::delete( self::index_file() );
					$c = Site_Rescuer_Util::counts( $r );
					Site_Rescuer_Util::log(
						sprintf(
							/* translators: 1: critical count, 2: warning count, 3: info count. */
							__( 'Scan finished: %1$d critical, %2$d warnings, %3$d info.', 'exzalted-site-rescuer' ),
							$c['critical'],
							$c['warning'],
							$c['info']
						)
					);
					break;
				default:
					/**
					 * Custom step handlers: array( 'step_name' => callable( string $arg, array &$results, array &$state ) ).
					 * A handler may return a label string.
					 */
					$handlers = apply_filters( 'site_rescuer_scan_step_handlers', array() );
					if ( isset( $handlers[ $name ] ) && is_callable( $handlers[ $name ] ) ) {
						$out   = call_user_func_array( $handlers[ $name ], array( $arg, &$r, &$state ) );
						$label = is_string( $out ) ? $out : $name;
					}
			}
		} catch ( Throwable $e ) {
			/* translators: 1: step name, 2: error message. */
			Site_Rescuer_Util::log( sprintf( __( 'Scan step "%1$s" failed: %2$s', 'exzalted-site-rescuer' ), $step, $e->getMessage() ) );
		}

		++$state['done'];
		$state['updated'] = time();
		Site_Rescuer_Util::save_results( $r );
		if ( 'finish' === $name ) {
			delete_option( self::STATE );
			/**
			 * Fires when a scan completes.
			 *
			 * @param array $results Scan results.
			 */
			do_action( 'site_rescuer_scan_finished', $r );
		} else {
			update_option( self::STATE, $state, false );
		}
		return self::progress( $state, $label );
	}

	/**
	 * Progress payload.
	 *
	 * @param array  $state State.
	 * @param string $label Label.
	 * @return array
	 */
	private static function progress( $state, $label ) {
		$remaining = count( $state['queue'] );
		$total     = $state['done'] + $remaining;
		return array(
			'finished' => 0 === $remaining,
			'percent'  => $total ? (int) floor( $state['done'] / $total * 100 ) : 0,
			'label'    => $label,
		);
	}

	/* =================================================================== core */

	/**
	 * Verify core files.
	 *
	 * @param array $r     Results.
	 * @param array $state State.
	 */
	private static function scan_core( &$r, &$state ) {
		$version = get_bloginfo( 'version' );
		$locale  = get_locale();
		$sums    = self::core_checksums( $version, 'en_US' );
		$lsums   = ( 'en_US' !== $locale ) ? self::core_checksums( $version, $locale ) : array();

		if ( ! $sums ) {
			Site_Rescuer_Util::add_issue(
				$r,
				array(
					'severity' => 'warning',
					'category' => 'core',
					'type'     => 'core_unverified',
					/* translators: %s: WordPress version. */
					'title'    => sprintf( __( 'Could not download official checksums for WordPress %s', 'exzalted-site-rescuer' ), $version ),
					'detail'   => __( 'The server could not reach api.wordpress.org, or this is not an official release. Core files were not verified.', 'exzalted-site-rescuer' ),
				)
			);
			return;
		}

		$r['wporg_ok'] = true;
		foreach ( $sums as $rel => $md5 ) {
			if ( 0 === strpos( $rel, 'wp-content/' ) ) {
				continue; // Bundled themes/plugins are verified separately.
			}
			++$r['stats']['core_checked'];
			$abs = Site_Rescuer_Util::abs( $rel );
			if ( ! file_exists( $abs ) ) {
				$important = 0 === strpos( $rel, 'wp-admin/' ) || 0 === strpos( $rel, 'wp-includes/' );
				Site_Rescuer_Util::add_issue(
					$r,
					array(
						'severity' => $important ? 'critical' : 'info',
						'category' => 'core',
						'type'     => 'missing_core',
						'title'    => __( 'Core file missing', 'exzalted-site-rescuer' ),
						'path'     => $rel,
						'detail'   => __( 'This official WordPress file is missing. It will be restored from wordpress.org.', 'exzalted-site-rescuer' ),
						'fix'      => 'core',
					)
				);
				continue;
			}
			$actual = md5_file( $abs );
			if ( $actual !== $md5 && ( ! isset( $lsums[ $rel ] ) || $lsums[ $rel ] !== $actual ) ) {
				Site_Rescuer_Util::add_issue(
					$r,
					array(
						'severity' => 'critical',
						'category' => 'core',
						'type'     => 'modified_core',
						'title'    => __( 'Core file modified', 'exzalted-site-rescuer' ),
						'path'     => $rel,
						/* translators: %s: WordPress version. */
						'detail'   => sprintf( __( 'This file differs from the official WordPress %s copy. Core files should never be edited.', 'exzalted-site-rescuer' ), $version ),
						'fix'      => 'core',
					)
				);
			}
		}

		// Unknown files inside wp-admin and wp-includes.
		foreach ( array( 'wp-admin', 'wp-includes' ) as $dir ) {
			$abs_dir = Site_Rescuer_Util::abs( $dir );
			if ( ! is_dir( $abs_dir ) ) {
				continue;
			}
			$it = new RecursiveIteratorIterator( new RecursiveDirectoryIterator( $abs_dir, FilesystemIterator::SKIP_DOTS ) );
			foreach ( $it as $f ) {
				if ( ! $f->isFile() ) {
					continue;
				}
				$rel = Site_Rescuer_Util::rel( $f->getPathname() );
				if ( isset( $sums[ $rel ] ) || isset( $lsums[ $rel ] ) || Site_Rescuer_Util::is_excluded( $rel ) ) {
					continue;
				}
				if ( in_array( basename( $rel ), array( 'error_log', '.DS_Store', 'php_errorlog' ), true ) || 0 === strpos( $rel, 'wp-includes/languages/' ) ) {
					continue;
				}
				$has_php = Site_Rescuer_Util::is_php_like( $rel ) || self::contains_php( $f->getPathname() );
				Site_Rescuer_Util::add_issue(
					$r,
					array(
						'severity' => $has_php ? 'critical' : 'warning',
						'category' => 'core',
						'type'     => 'unknown_core',
						'title'    => $has_php ? __( 'Unknown PHP file inside WordPress core', 'exzalted-site-rescuer' ) : __( 'Unknown file inside WordPress core', 'exzalted-site-rescuer' ),
						'path'     => $rel,
						'detail'   => __( 'This file is not part of WordPress. Attackers often hide backdoors in core folders.', 'exzalted-site-rescuer' ),
						'fix'      => 'quarantine',
					)
				);
			}
		}

		// Unknown PHP files in the site root.
		$known = array();
		foreach ( array_keys( $sums ) as $rel ) {
			if ( false === strpos( $rel, '/' ) ) {
				$known[] = $rel;
			}
		}
		$state['core_root'] = $known;
		foreach ( (array) scandir( Site_Rescuer_Util::root() ) as $item ) {
			if ( ! is_file( Site_Rescuer_Util::root() . '/' . $item ) || in_array( $item, $known, true ) || 'wp-config.php' === $item || Site_Rescuer_Util::is_excluded( $item ) ) {
				continue;
			}
			if ( Site_Rescuer_Util::is_php_like( $item ) ) {
				Site_Rescuer_Util::add_issue(
					$r,
					array(
						'severity' => 'warning',
						'category' => 'core',
						'type'     => 'unknown_root',
						'title'    => __( 'Unknown PHP file in the site root', 'exzalted-site-rescuer' ),
						'path'     => $item,
						'detail'   => __( 'Not part of WordPress. It is also checked for malware; if you do not recognise it, quarantine it.', 'exzalted-site-rescuer' ),
						'fix'      => 'quarantine',
					)
				);
			}
		}
	}

	/**
	 * Official core checksums.
	 *
	 * @param string $version Version.
	 * @param string $locale  Locale.
	 * @return array
	 */
	private static function core_checksums( $version, $locale ) {
		$data = Site_Rescuer_Util::http_json( 'https://api.wordpress.org/core/checksums/1.0/?version=' . rawurlencode( $version ) . '&locale=' . rawurlencode( $locale ) );
		if ( empty( $data['checksums'] ) || ! is_array( $data['checksums'] ) ) {
			return array();
		}
		$sums = $data['checksums'];
		if ( isset( $sums[ $version ] ) && is_array( $sums[ $version ] ) ) {
			$sums = $sums[ $version ];
		}
		return $sums;
	}

	/**
	 * Does a non-PHP file contain PHP code?
	 *
	 * @param string $abs Path.
	 * @return bool
	 */
	private static function contains_php( $abs ) {
		$chunk = Site_Rescuer_Util::read( $abs, 2 * MB_IN_BYTES );
		return false !== stripos( $chunk, '<?php' ) || (bool) preg_match( '/<\?=\s*\$|\beval\s*\(/i', $chunk );
	}

	/* ========================================================= plugins/themes */

	/**
	 * Verify a plugin against wordpress.org checksums.
	 *
	 * @param array  $r    Results.
	 * @param string $file Plugin file.
	 */
	private static function scan_plugin( &$r, $file ) {
		$plugins = Site_Rescuer_Util::plugins();
		$slug    = dirname( $file );
		if ( ! isset( $plugins[ $file ] ) || '.' === $slug || Site_Rescuer_Util::is_own_plugin( $file ) ) {
			return;
		}
		$version = $plugins[ $file ]['Version'];
		$name    = $plugins[ $file ]['Name'];
		$data    = Site_Rescuer_Util::http_json( 'https://downloads.wordpress.org/plugin-checksums/' . rawurlencode( $slug ) . '/' . rawurlencode( $version ) . '.json' );
		if ( empty( $data['files'] ) || ! is_array( $data['files'] ) ) {
			$r['stats']['unverifiable'][] = trim( $name . ' ' . $version, " \n\r\t\v\0" );
			$uri                          = (string) $plugins[ $file ]['PluginURI'];
			if ( preg_match( '#WordPress\.org/plugins/([a-z0-9\-]+)#i', $uri, $um ) ) {
				$info = Site_Rescuer_Util::http_json( 'https://api.wordpress.org/plugins/info/1.2/?action=plugin_information&request[slug]=' . rawurlencode( strtolower( $um[1] ) ) );
				if ( ( null === $info && ! empty( $r['wporg_ok'] ) ) || ! empty( $info['error'] ) ) {
					Site_Rescuer_Util::add_issue(
						$r,
						array(
							'severity' => 'warning',
							'category' => 'plugin',
							'type'     => 'fake_wporg',
							'ref'      => $slug,
							/* translators: %s: plugin name. */
							'title'    => sprintf( __( '“%s” claims to come from wordpress.org, but it is not listed there', 'exzalted-site-rescuer' ), $name ),
							'path'     => Site_Rescuer_Util::rel( Site_Rescuer_Util::plugin_path( $file ) ),
							'detail'   => __( 'Fake plugins often copy a wordpress.org address into their header to look trustworthy. If you did not install it yourself, remove it.', 'exzalted-site-rescuer' ),
							'fix'      => 'manual',
						)
					);
				}
			}
			return;
		}
		$remote = array();
		foreach ( $data['files'] as $rel => $h ) {
			$remote[ $rel ] = isset( $h['md5'] ) ? (array) $h['md5'] : array();
		}
		if ( self::compare_tree( $r, Site_Rescuer_Util::plugin_path( $slug ), $remote, 'plugin', $slug, $name, $version ) ) {
			$r['plugins'][ $slug ] = array(
				'file'    => $file,
				'version' => $version,
				'name'    => $name,
			);
		}
	}

	/**
	 * Verify a theme against a fresh wordpress.org download.
	 *
	 * @param array  $r    Results.
	 * @param string $slug Theme stylesheet.
	 */
	private static function scan_theme( &$r, $slug ) {
		$theme = wp_get_theme( $slug );
		if ( ! $theme->exists() ) {
			return;
		}
		$version = $theme->get( 'Version' );
		$name    = $theme->get( 'Name' );
		if ( ! Site_Rescuer_Util::can_write() ) {
			$r['stats']['unverifiable'][] = trim( $name . ' ' . $version, " \n\r\t\v\0" );
			return;
		}
		$tmp = Site_Rescuer_Util::fetch_zip( 'https://downloads.wordpress.org/theme/' . rawurlencode( $slug ) . '.' . rawurlencode( $version ) . '.zip', 'theme-' . $slug );
		if ( is_wp_error( $tmp ) ) {
			$r['stats']['unverifiable'][] = trim( $name . ' ' . $version, " \n\r\t\v\0" );
			return;
		}
		$remote = array();
		foreach ( Site_Rescuer_Util::hash_tree( Site_Rescuer_Util::single_subdir( $tmp ) ) as $rel => $md5 ) {
			$remote[ $rel ] = array( $md5 );
		}
		Site_Rescuer_Util::delete( $tmp );
		if ( self::compare_tree( $r, $theme->get_stylesheet_directory(), $remote, 'theme', $slug, $name, $version ) ) {
			$r['themes'][ $slug ] = array(
				'version' => $version,
				'name'    => $name,
			);
		}
	}

	/**
	 * Compare an installed folder with official hashes.
	 *
	 * @param array  $r       Results.
	 * @param string $dir     Installed folder.
	 * @param array  $remote  Official rel => md5[].
	 * @param string $kind    plugin|theme.
	 * @param string $slug    Slug.
	 * @param string $name    Name.
	 * @param string $version Version.
	 * @return bool Whether the folder was verifiable.
	 */
	private static function compare_tree( &$r, $dir, $remote, $kind, $slug, $name, $version ) {
		$local   = Site_Rescuer_Util::hash_tree( $dir );
		$matches = 0;
		foreach ( $local as $rel => $md5 ) {
			if ( isset( $remote[ $rel ] ) && in_array( $md5, $remote[ $rel ], true ) ) {
				++$matches;
			}
		}
		// Same slug but clearly a different (custom) product.
		if ( $local && $matches < 0.5 * min( count( $local ), count( $remote ) ) ) {
			$r['stats']['unverifiable'][] = trim( $name . ' ' . $version, " \n\r\t\v\0" );
			return false;
		}
		$dir_rel = Site_Rescuer_Util::rel( $dir );
		$fix     = $kind . ':' . $slug;
		foreach ( $local as $rel => $md5 ) {
			$path = $dir_rel . '/' . $rel;
			if ( Site_Rescuer_Util::is_excluded( $path ) ) {
				continue;
			}
			if ( isset( $remote[ $rel ] ) ) {
				if ( ! in_array( $md5, $remote[ $rel ], true ) ) {
					Site_Rescuer_Util::add_issue(
						$r,
						array(
							'severity' => 'critical',
							'category' => $kind,
							'type'     => $kind . '_modified',
							'ref'      => $slug,
							/* translators: %s: plugin or theme name. */
							'title'    => sprintf( 'plugin' === $kind ? __( 'Plugin file modified: %s', 'exzalted-site-rescuer' ) : __( 'Theme file modified: %s', 'exzalted-site-rescuer' ), $name ),
							'path'     => $path,
							/* translators: 1: name, 2: version. */
							'detail'   => sprintf( __( 'Differs from the official %1$s %2$s on wordpress.org. A clean copy will be reinstalled; settings are kept.', 'exzalted-site-rescuer' ), $name, $version ),
							'fix'      => $fix,
						)
					);
				}
				continue;
			}
			if ( Site_Rescuer_Util::is_php_like( $rel ) ) {
				Site_Rescuer_Util::add_issue(
					$r,
					array(
						'severity' => 'critical',
						'category' => $kind,
						'type'     => $kind . '_unknown',
						'ref'      => $slug,
						/* translators: %s: plugin or theme name. */
						'title'    => sprintf( __( 'Extra PHP file added to %s', 'exzalted-site-rescuer' ), $name ),
						'path'     => $path,
						/* translators: 1: name, 2: version. */
						'detail'   => sprintf( __( 'Not part of the official %1$s %2$s package.', 'exzalted-site-rescuer' ), $name, $version ),
						'fix'      => $fix,
					)
				);
			} else {
				self::scan_file( $r, $path );
			}
		}
		$r['verified_dirs'][]     = $dir_rel;
		$r['stats']['verified'][] = trim( $name . ' ' . $version, " \n\r\t\v\0" );
		return true;
	}

	/* ========================================================== file content */

	/**
	 * Path of the file index.
	 *
	 * @return string
	 */
	private static function index_file() {
		return Site_Rescuer_Quarantine::dir() . '/file-index.txt';
	}

	/**
	 * List files that need a content scan.
	 *
	 * @param array $r     Results.
	 * @param array $state State.
	 */
	private static function build_index( &$r, &$state ) {
		$skip  = array_merge( array( 'wp-admin', 'wp-includes', Site_Rescuer_Util::own_dir() ), (array) $r['verified_dirs'] );
		$known = array_flip( (array) $state['core_root'] );
		$out   = array();

		if ( 'quick' === $state['type'] ) {
			// Quick scan: loose files in the root and content folders, plus uploads and must-use plugins.
			$walks = array(
				array( ABSPATH, false ),
				array( Site_Rescuer_Util::content_dir(), false ),
				array( Site_Rescuer_Util::abs( Site_Rescuer_Util::uploads_rel() ), true ),
				array( Site_Rescuer_Util::mu_dir(), true ),
			);
		} else {
			$walks = array();
			foreach ( Site_Rescuer_Util::scan_roots() as $dir ) {
				$walks[] = array( $dir, true );
			}
		}

		foreach ( $walks as $walk ) {
			list( $dir, $deep ) = $walk;
			if ( ! is_dir( $dir ) ) {
				continue;
			}
			if ( $deep ) {
				$iter = new RecursiveIteratorIterator(
					new RecursiveCallbackFilterIterator(
						new RecursiveDirectoryIterator( $dir, FilesystemIterator::SKIP_DOTS ),
						function ( $f ) use ( $skip ) {
							if ( ! $f->isDir() ) {
								return true;
							}
							if ( in_array( $f->getFilename(), array( '.git', '.svn', 'node_modules' ), true ) ) {
								return false;
							}
							$rel = Site_Rescuer_Util::rel( $f->getPathname() );
							return ! in_array( $rel, $skip, true ) && ! Site_Rescuer_Util::is_excluded( $rel );
						}
					)
				);
			} else {
				$iter = new FilesystemIterator( $dir, FilesystemIterator::SKIP_DOTS );
			}
			foreach ( $iter as $f ) {
				if ( ! $f->isFile() ) {
					continue;
				}
				$rel = Site_Rescuer_Util::rel( $f->getPathname() );
				if ( false === strpos( $rel, '/' ) && isset( $known[ $rel ] ) ) {
					continue; // Verified core file in the root.
				}
				if ( ! Site_Rescuer_Util::is_excluded( $rel ) && self::wants_scan( $rel ) ) {
					$out[ $rel ] = true;
				}
			}
		}
		$out = array_keys( $out );
		Site_Rescuer_Util::write( self::index_file(), implode( "\n", $out ) );
		$state['total_files'] = count( $out );
	}

	/**
	 * Should this file be content-scanned?
	 *
	 * @param string $rel Relative path.
	 * @return bool
	 */
	private static function wants_scan( $rel ) {
		$base = strtolower( basename( $rel ) );
		$qdir = Site_Rescuer_Util::rel( Site_Rescuer_Quarantine::dir() );
		if ( Site_Rescuer_Util::is_under( $rel, $qdir ) ) {
			// Our own quarantine: only flag PHP that someone else put there (not our "silence" index files).
			return Site_Rescuer_Util::is_php_like( $base ) && ! ( 'index.php' === $base && filesize( Site_Rescuer_Util::abs( $rel ) ) < 100 );
		}
		if ( Site_Rescuer_Util::is_php_like( $base ) || in_array( $base, array( '.htaccess', '.user.ini', 'php.ini' ), true ) ) {
			return true;
		}
		if ( preg_match( '/\.(?:js|mjs|suspected|ico)$/', $base ) ) {
			return true;
		}
		if ( self::is_disguised_name( $base ) ) {
			return true;
		}
		return Site_Rescuer::settings( 'scan_media' ) && 0 === strpos( $rel, Site_Rescuer_Util::uploads_rel() . '/' ) && preg_match( '/\.(?:png|jpe?g|gif|webp|svg|txt|bmp)$/', $base );
	}

	/**
	 * Hidden, extensionless or backup-style file names that should never hold PHP.
	 *
	 * @param string $base Lower-case file name.
	 * @return bool
	 */
	private static function is_disguised_name( $base ) {
		if ( in_array( $base, array( 'error_log', 'php_errorlog', 'debug.log', '.ds_store', '.gitignore', '.gitattributes', '.editorconfig', '.distignore', '.babelrc', '.npmignore', '.eslintrc', '.prettierrc', '.stylelintrc', '.browserslistrc', '.nvmrc', '.gitkeep', '.keep' ), true ) ) {
			return false;
		}
		if ( '.' === $base[0] ) {
			return true; // Hidden dot-file.
		}
		if ( false === strpos( $base, '.' ) ) {
			return ! in_array( $base, array( 'license', 'readme', 'changelog', 'makefile', 'dockerfile', 'authors', 'copying', 'notice', 'version' ), true );
		}
		return (bool) preg_match( '/\.(?:bak|old|orig|tmp|temp|swp|save|dat|cache|config|conf|log|db)$/', $base );
	}

	/**
	 * Scan a chunk of the index.
	 *
	 * @param array $r      Results.
	 * @param array $state  State.
	 * @param int   $offset Offset.
	 * @return int Next offset.
	 */
	private static function scan_files( &$r, $state, $offset ) {
		if ( ! $state['total_files'] || ! is_file( self::index_file() ) ) {
			return (int) $state['total_files'];
		}
		$started = microtime( true );
		$file    = new SplFileObject( self::index_file() );
		$file->seek( $offset );
		$i = $offset;
		while ( ! $file->eof() && $i < $offset + 600 && ( microtime( true ) - $started ) < 12 ) {
			$rel = trim( (string) $file->current(), " \n\r\t\v\0" );
			$file->next();
			++$i;
			if ( '' !== $rel ) {
				self::scan_file( $r, $rel );
				++$r['stats']['files_scanned'];
			}
		}
		return $file->eof() ? (int) $state['total_files'] : $i;
	}

	/**
	 * Scan one file.
	 *
	 * @param array  $r   Results.
	 * @param string $rel Relative path.
	 */
	public static function scan_file( &$r, $rel ) {
		$abs = Site_Rescuer_Util::abs( $rel );
		if ( ! is_file( $abs ) || ! is_readable( $abs ) ) {
			return;
		}
		$base   = strtolower( basename( $rel ) );
		$is_php = Site_Rescuer_Util::is_php_like( $base );
		$up     = Site_Rescuer_Util::uploads_rel();
		$in_up  = 0 === strpos( $rel, $up . '/' );
		$fix    = ( 'wp-config.php' === $base ) ? '' : 'quarantine';

		if ( '.suspected' === substr( $base, -10 ) ) {
			Site_Rescuer_Util::add_issue(
				$r,
				array(
					'severity' => 'critical',
					'type'     => 'suspected',
					'title'    => __( 'File flagged as malware by your host (.suspected)', 'exzalted-site-rescuer' ),
					'path'     => $rel,
					'fix'      => 'quarantine',
				)
			);
			return;
		}

		if ( ! $is_php && preg_match( '/\.(?:ico|png|jpe?g|gif|webp|svg|txt|bmp)$/', $base ) ) {
			if ( self::contains_php( $abs ) ) {
				Site_Rescuer_Util::add_issue(
					$r,
					array(
						'severity' => 'critical',
						'type'     => 'php_in_media',
						'title'    => __( 'PHP code hidden in a media or text file', 'exzalted-site-rescuer' ),
						'path'     => $rel,
						'detail'   => __( 'Attackers hide backdoor code in fake images and load it with include().', 'exzalted-site-rescuer' ),
						'fix'      => 'quarantine',
					)
				);
			}
			return;
		}

		if ( filesize( $abs ) > (int) Site_Rescuer::settings( 'max_file_mb' ) * MB_IN_BYTES ) {
			return;
		}
		$content = Site_Rescuer_Util::read( $abs );

		if ( ! $is_php && self::is_disguised_name( $base ) ) {
			self::scan_disguised( $r, $rel, $content );
			return;
		}

		if ( $in_up && $is_php ) {
			$code      = preg_replace( '#//[^\n]*|/\*.*?\*/#s', '', $content );
			$is_silent = strlen( $content ) < 200 && ! preg_match( '/\(|`|\$/', (string) $code );
			if ( ! $is_silent ) {
				Site_Rescuer_Util::add_issue(
					$r,
					array(
						'severity' => 'critical',
						'type'     => 'php_in_uploads',
						'title'    => __( 'PHP file in the uploads folder', 'exzalted-site-rescuer' ),
						'path'     => $rel,
						'detail'   => __( 'The uploads folder should only hold media. Executable PHP here is almost always a backdoor.', 'exzalted-site-rescuer' ),
						'snippet'  => Site_Rescuer_Util::snippet( $content, 0 ),
						'line'     => 1,
						'fix'      => 'quarantine',
					)
				);
				return;
			}
		}

		$hits = Site_Rescuer_Signatures::match( Site_Rescuer_Signatures::set_for( $rel ), $content, self::context_path( $rel ) );
		if ( $hits ) {
			$rank   = array(
				'info'     => 0,
				'warning'  => 1,
				'critical' => 2,
			);
			$first  = $hits[0];
			$titles = array();
			foreach ( $hits as $h ) {
				$titles[] = $h[1];
				if ( $rank[ $h[0] ] > $rank[ $first[0] ] ) {
					$first = $h;
				}
			}
			$sev    = $first[0];
			$detail = sprintf(
				/* translators: %s: list of signature names. */
				__( 'Matched: %s.', 'exzalted-site-rescuer' ),
				implode( ', ', array_unique( $titles ) )
			);
			if ( ! $fix ) {
				$detail .= ' ' . __( 'wp-config.php is never changed automatically. Edit it by hand.', 'exzalted-site-rescuer' );
			}
			if ( 'critical' === $sev ) {
				self::taint( $r, $rel, $content );
			}
			Site_Rescuer_Util::add_issue(
				$r,
				array(
					'severity' => $sev,
					'type'     => 'malware_signature',
					'title'    => $first[1],
					'path'     => $rel,
					'detail'   => $detail,
					'snippet'  => Site_Rescuer_Util::snippet( $content, $first[2] ),
					'line'     => Site_Rescuer_Util::line_of( $content, $first[2] ),
					'fix'      => 'critical' === $sev ? $fix : ( $fix ? 'manual' : '' ),
				)
			);
			return;
		}

		$wpc = Site_Rescuer_Util::content_rel();
		if ( $is_php && Site_Rescuer_Util::is_under( $rel, Site_Rescuer_Util::mu_rel() ) ) {
			Site_Rescuer_Util::add_issue(
				$r,
				array(
					'severity' => 'info',
					'type'     => 'mu_plugin',
					'title'    => __( 'Must-use plugin: confirm you recognise it', 'exzalted-site-rescuer' ),
					'path'     => $rel,
					'detail'   => __( 'Must-use plugins always run and are hidden from the normal plugin list, which makes them popular with attackers.', 'exzalted-site-rescuer' ),
					'fix'      => 'manual',
				)
			);
		} elseif ( $is_php && dirname( $rel ) === $wpc && ! in_array( $base, array( 'index.php', 'db.php', 'object-cache.php', 'advanced-cache.php', 'sunrise.php', 'maintenance.php', 'db-error.php', 'install.php', 'php-error.php', 'fatal-error-handler.php', 'blog-deleted.php', 'blog-inactive.php', 'blog-suspended.php' ), true ) ) {
			Site_Rescuer_Util::add_issue(
				$r,
				array(
					'severity' => 'warning',
					'type'     => 'odd_location',
					'title'    => __( 'Unexpected PHP file directly in wp-content', 'exzalted-site-rescuer' ),
					'path'     => $rel,
					'fix'      => 'manual',
				)
			);
		}
	}

	/**
	 * Path used for location-specific signatures: must-use plugins are labelled "mu-plugins/"
	 * wherever the must-use plugins folder is.
	 *
	 * @param string $rel Short path.
	 * @return string
	 */
	private static function context_path( $rel ) {
		return Site_Rescuer_Util::is_under( $rel, Site_Rescuer_Util::mu_rel() ) ? 'mu-plugins/' . basename( $rel ) : $rel;
	}

	/**
	 * Check a hidden, extensionless or backup file for PHP code.
	 *
	 * @param array  $r       Results.
	 * @param string $rel     Path.
	 * @param string $content Content.
	 */
	private static function scan_disguised( &$r, $rel, $content ) {
		if ( false !== strpos( substr( $content, 0, 8192 ), "\0" ) ) {
			return; // Binary data (databases, archives, images) is not code.
		}
		$starts_php = (bool) preg_match( '/^\s*<\?(?:php|=)/i', $content );
		$encoded    = (bool) preg_match( '#PD9waHA[A-Za-z0-9+/=]{40,}#', $content, $em, PREG_OFFSET_CAPTURE );
		$hits       = false !== stripos( $content, '<?php' ) ? Site_Rescuer_Signatures::match( Site_Rescuer_Signatures::php(), $content, self::context_path( $rel ) ) : array();
		$crit       = array_values(
			array_filter(
				$hits,
				function ( $h ) {
					return 'critical' === $h[0];
				}
			)
		);
		if ( ! $starts_php && ! $encoded && ! $crit ) {
			return;
		}
		$first = $crit ? $crit[0] : null;
		if ( $first ) {
			$title = $first[1];
		} elseif ( $encoded ) {
			$title = __( 'Encoded PHP file hidden under a harmless name', 'exzalted-site-rescuer' );
		} else {
			$title = __( 'PHP code hidden in a file that is not .php', 'exzalted-site-rescuer' );
		}
		$offset = $first ? $first[2] : ( $encoded ? $em[0][1] : 0 );
		$sev    = ( $first || $encoded ) ? 'critical' : 'warning';
		if ( 'critical' === $sev ) {
			self::taint( $r, $rel, $content );
		}
		Site_Rescuer_Util::add_issue(
			$r,
			array(
				'severity' => $sev,
				'type'     => 'disguised_php',
				'title'    => $title,
				'path'     => $rel,
				'detail'   => __( 'Hidden, extensionless and backup-style files never need PHP code. Malware uses them to store payloads, droppers and lists of other infected files.', 'exzalted-site-rescuer' ),
				'snippet'  => Site_Rescuer_Util::snippet( $content, $offset ),
				'line'     => Site_Rescuer_Util::line_of( $content, $offset ),
				'fix'      => 'critical' === $sev ? 'quarantine' : 'manual',
			)
		);
	}

	/**
	 * Remember the settings and scheduled tasks a malicious file uses, so they can be
	 * found in the database and removed with it.
	 *
	 * @param array  $r       Results.
	 * @param string $rel     Path.
	 * @param string $content Content.
	 * @param bool   $weak    Found only in a neighbouring file (not itself malicious).
	 */
	private static function taint( &$r, $rel, $content, $weak = false ) {
		if ( ! $weak && ( Site_Rescuer_Util::in_plugin_or_theme( $rel ) || Site_Rescuer_Util::is_under( $rel, Site_Rescuer_Util::mu_rel() ) ) ) {
			// Malware often keeps its settings names in neighbouring files: read those too.
			$n = 0;
			foreach ( (array) glob( dirname( Site_Rescuer_Util::abs( $rel ) ) . '/*.php' ) as $sib ) {
				if ( ++$n > 60 ) {
					break;
				}
				if ( Site_Rescuer_Util::abs( $rel ) !== $sib ) {
					self::taint( $r, Site_Rescuer_Util::rel( $sib ), Site_Rescuer_Util::read( $sib, 512 * KB_IN_BYTES ), true );
				}
			}
		}
		if ( preg_match( '/\bglob\s*\(/', $content ) ) {
			// Code assembled from text "parts": read them too (as text only).
			$dir   = dirname( Site_Rescuer_Util::abs( $rel ) );
			$count = 0;
			$it    = new RecursiveIteratorIterator( new RecursiveDirectoryIterator( $dir, FilesystemIterator::SKIP_DOTS ) );
			foreach ( $it as $f ) {
				if ( $f->isFile() && preg_match( '/\.(?:txt|inc|dat|tpl|part|bin)$/i', $f->getFilename() ) && $f->getSize() < MB_IN_BYTES && ++$count <= 200 ) {
					$content .= "\n" . Site_Rescuer_Util::read( $f->getPathname() );
				}
			}
		}
		if ( preg_match_all( '/(?:get_option|update_option|add_option|get_site_option|update_site_option)\s*\(\s*[\'"]([A-Za-z0-9_\-]{3,190})[\'"]|_OPTION\s*=\s*[\'"]([A-Za-z0-9_\-]{3,190})[\'"]|function\s+\w*option\w*\s*\(\s*\)\s*\{\s*return\s*[\'"]([A-Za-z0-9_\-]{3,190})[\'"]/i', $content, $m ) ) {
			foreach ( array_filter( array_merge( $m[1], $m[2], $m[3] ) ) as $name ) {
				if ( ! isset( $r['tainted']['options'][ $name ] ) || ! $weak ) {
					$r['tainted']['options'][ $name ] = array(
						'file' => $rel,
						'weak' => $weak,
					);
				}
			}
		}
		if ( $weak ) {
			return;
		}
		if ( preg_match_all( '/_HOOK\s*=\s*[\'"]([A-Za-z0-9_\-]{3,190})[\'"]|wp_schedule_(?:single_)?event\s*\([^;]{0,160}?[\'"]([A-Za-z0-9_\-]{3,190})[\'"]\s*(?:,|\))/', $content, $m ) ) {
			foreach ( array_filter( array_merge( $m[1], $m[2] ) ) as $name ) {
				if ( ! in_array( $name, array( 'hourly', 'twicedaily', 'daily', 'weekly' ), true ) ) {
					$r['tainted']['hooks'][ $name ] = $rel;
				}
			}
		}
	}

	/**
	 * Core and very common settings that must never be removed automatically.
	 *
	 * @param string $name Option name.
	 * @return bool
	 */
	private static function protected_option( $name ) {
		$core = array( 'siteurl', 'home', 'blogname', 'blogdescription', 'admin_email', 'active_plugins', 'template', 'stylesheet', 'users_can_register', 'default_role', 'cron', 'rewrite_rules', 'sidebars_widgets', 'permalink_structure', 'upload_path', 'db_version', 'wp_user_roles', 'recently_activated', 'uninstall_plugins', 'auto_updater.lock', 'active_sitewide_plugins', 'WPLANG', 'timezone_string', 'gmt_offset', 'date_format', 'time_format', 'start_of_week', 'show_on_front', 'page_on_front', 'page_for_posts', 'blog_public', 'auth_key', 'auth_salt', 'logged_in_key', 'logged_in_salt', 'nonce_key', 'nonce_salt', 'secure_auth_key', 'secure_auth_salt' );
		return in_array( $name, $core, true ) || 0 === strpos( $name, 'widget_' ) || 0 === strpos( $name, 'theme_mods_' ) || 0 === strpos( $name, 'site_rescuer_' );
	}

	/**
	 * What kind of encoded program, if any, does a stored value hold?
	 *
	 * @param mixed $value Value (possibly serialized).
	 * @return string "php" (decodes to PHP code), "binary" (large encrypted-looking blob) or "".
	 */
	public static function encoded_kind( $value ) {
		$raw = is_string( $value ) ? $value : (string) wp_json_encode( $value );
		if ( preg_match( '#PD9waHA[A-Za-z0-9+/=]{40,}#', $raw ) ) {
			return 'php';
		}
		$kind = '';
		if ( preg_match_all( '#[A-Za-z0-9+/]{200,}={0,2}#', $raw, $m ) ) {
			foreach ( $m[0] as $blob ) {
				$dec = base64_decode( $blob, true ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- inspecting stored data, nothing is executed.
				if ( false === $dec ) {
					continue;
				}
				if ( preg_match( '/<\?php|\beval\s*\(|function\s+\w+\s*\(/i', $dec ) ) {
					return 'php';
				}
				if ( ! preg_match( '//u', $dec ) ) {
					$kind = 'binary';
				}
			}
		}
		return $kind;
	}

	/**
	 * Option names that may hold credentials (API keys, tokens, passwords, connector secrets).
	 * Site Rescuer never reads these, even when malicious code mentions them.
	 *
	 * @param string $name Option name.
	 * @return bool
	 */
	private static function secret_option( $name ) {
		return (bool) preg_match( '/api[_-]?key|secret|token|passw|credential|auth|private[_-]?key|license[_-]?key|connector|oauth|salt/i', $name );
	}

	/**
	 * Settings and scheduled tasks used by malicious files.
	 *
	 * @param array $r Results.
	 */
	private static function scan_tainted( &$r ) {
		foreach ( (array) ( isset( $r['tainted']['options'] ) ? $r['tainted']['options'] : array() ) as $name => $src ) {
			if ( self::protected_option( (string) $name ) ) {
				continue;
			}
			if ( self::secret_option( (string) $name ) ) {
				continue; // Never read settings that may hold credentials.
			}
			$value = get_option( $name, null );
			if ( null === $value ) {
				continue;
			}
			$file = is_array( $src ) ? $src['file'] : (string) $src;
			$weak = is_array( $src ) && $src['weak'];
			$kind = self::encoded_kind( $value );
			if ( $weak && 'php' !== $kind ) {
				continue; // Only named in a neighbouring file: report it only if it clearly holds PHP.
			}
			// Delete automatically only when the evidence is strong: the setting holds encoded PHP,
			// or it holds an encrypted blob and the malicious file itself reads it.
			$encoded = 'php' === $kind || ( 'binary' === $kind && ! $weak );
			Site_Rescuer_Util::add_issue(
				$r,
				array(
					'severity' => $encoded ? 'critical' : 'warning',
					'category' => 'database',
					'type'     => 'tainted_option',
					/* translators: %s: option name. */
					'title'    => sprintf( $encoded ? __( 'Malware payload stored in setting “%s”', 'exzalted-site-rescuer' ) : __( 'Setting “%s” is used by malware', 'exzalted-site-rescuer' ), $name ),
					'ref'      => 'option:' . $name,
					/* translators: %s: file path. */
					'detail'   => sprintf( __( 'Read or written by %s.', 'exzalted-site-rescuer' ), $file ) . ' ' . ( $encoded ? __( 'It holds an encoded program that can reinstall the malware, so it will be deleted (a backup is kept).', 'exzalted-site-rescuer' ) : __( 'It is kept, because it may also be used by legitimate code. Delete it if you do not recognise it.', 'exzalted-site-rescuer' ) ),
					'snippet'  => Site_Rescuer_Util::snippet( is_string( $value ) ? $value : (string) wp_json_encode( $value ), 0, 200 ),
					'fix'      => $encoded ? 'db_delete' : '',
				)
			);
		}
		$hooks = (array) ( isset( $r['tainted']['hooks'] ) ? $r['tainted']['hooks'] : array() );
		foreach ( (array) _get_cron_array() as $events ) {
			foreach ( array_keys( (array) $events ) as $hook ) {
				if ( isset( $hooks[ $hook ] ) ) {
					Site_Rescuer_Util::add_issue(
						$r,
						array(
							'severity' => 'critical',
							'category' => 'config',
							'type'     => 'tainted_cron',
							/* translators: %s: hook. */
							'title'    => sprintf( __( 'Scheduled task created by malware: %s', 'exzalted-site-rescuer' ), $hook ),
							'ref'      => 'cron:' . $hook,
							/* translators: %s: file path. */
							'detail'   => sprintf( __( 'Scheduled by %s to re-run or reinstall itself. It will be unscheduled.', 'exzalted-site-rescuer' ), $hooks[ $hook ] ),
							'fix'      => 'cron',
						)
					);
				}
			}
		}
	}

	/* ========================================================= stored code */

	/**
	 * Tables used by Code Snippets.
	 *
	 * @return string[]
	 */
	public static function snippet_tables() {
		global $wpdb;
		$tables = array( $wpdb->prefix . 'snippets' );
		if ( is_multisite() ) {
			$tables[] = $wpdb->base_prefix . 'ms_snippets';
		}
		$out = array();
		foreach ( array_unique( $tables ) as $t ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- checking whether a third-party table exists.
			if ( $t === $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $t ) ) ) ) {
				$out[] = $t;
			}
		}
		return $out;
	}

	/**
	 * Highest-severity signature hit for a piece of PHP stored as text.
	 *
	 * @param string $code Code (with or without the opening tag).
	 * @return array|null array( severity, title, offset, all titles ).
	 */
	private static function judge_code( $code ) {
		$code = (string) $code;
		if ( '' === trim( $code, " \n\r\t\v\0" ) ) {
			return null;
		}
		$text = preg_match( '/^\s*<\?php/i', $code ) ? $code : "<?php\n" . $code;
		$hits = Site_Rescuer_Signatures::match( Site_Rescuer_Signatures::php(), $text );
		if ( ! $hits ) {
			return null;
		}
		$rank   = array(
			'info'     => 0,
			'warning'  => 1,
			'critical' => 2,
		);
		$best   = $hits[0];
		$titles = array();
		foreach ( $hits as $h ) {
			$titles[] = $h[1];
			if ( $rank[ $h[0] ] > $rank[ $best[0] ] ) {
				$best = $h;
			}
		}
		$best[3] = array_unique( $titles );
		$best[4] = $text;
		return $best;
	}

	/**
	 * Scan PHP that lives in the database: Code Snippets, WPCode and PHP cron events.
	 *
	 * @param array $r Results.
	 */
	private static function scan_stored_code( &$r ) {
		global $wpdb;

		// Code Snippets.
		foreach ( self::snippet_tables() as $t ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- reading snippet code to scan it.
			$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT id, name, code, active FROM %i ORDER BY id ASC LIMIT 5000', $t ) );
			foreach ( (array) $rows as $row ) {
				++$r['stats']['rows_scanned'];
				$j = self::judge_code( $row->code );
				if ( ! $j || 'info' === $j[0] ) {
					continue;
				}
				$active = (int) $row->active > 0;
				$crit   = 'critical' === $j[0];
				Site_Rescuer_Util::add_issue(
					$r,
					array(
						'severity' => $crit ? ( $active ? 'critical' : 'warning' ) : 'warning',
						'category' => 'database',
						'type'     => 'snippet',
						/* translators: 1: problem, 2: snippet name, 3: id. */
						'title'    => sprintf( __( '%1$s in code snippet “%2$s” (#%3$d)', 'exzalted-site-rescuer' ), $j[1], wp_trim_words( (string) $row->name, 8, '…' ), (int) $row->id ),
						'ref'      => 'snippet:' . $t . ':' . (int) $row->id,
						'snippet'  => Site_Rescuer_Util::snippet( $j[4], $j[2] ),
						'detail'   => $crit
							? ( $active
								? __( 'This active Code Snippets snippet contains malware. It will be deactivated (not deleted); delete it under Snippets once the site is clean.', 'exzalted-site-rescuer' )
								: __( 'This snippet is inactive, so it cannot run right now, but an attacker can switch it back on. Delete it under Snippets.', 'exzalted-site-rescuer' ) )
							: __( 'Review this snippet. Snippets run PHP on every page load, so make sure you recognise it.', 'exzalted-site-rescuer' ),
						'fix'      => ( $crit && $active ) ? 'snippet' : '',
					)
				);
			}
		}

		// WPCode (Insert Headers and Footers) stores snippets as posts.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- reading snippet code to scan it.
		$posts = $wpdb->get_results( $wpdb->prepare( 'SELECT ID, post_title, post_content, post_status FROM %i WHERE post_type = %s LIMIT 5000', $wpdb->posts, 'wpcode' ) );
		foreach ( (array) $posts as $row ) {
			++$r['stats']['rows_scanned'];
			$j = self::judge_code( $row->post_content );
			if ( ! $j || 'info' === $j[0] ) {
				continue;
			}
			$active = 'publish' === $row->post_status;
			$crit   = 'critical' === $j[0];
			Site_Rescuer_Util::add_issue(
				$r,
				array(
					'severity' => $crit ? ( $active ? 'critical' : 'warning' ) : 'warning',
					'category' => 'database',
					'type'     => 'wpcode',
					/* translators: 1: problem, 2: snippet name, 3: id. */
					'title'    => sprintf( __( '%1$s in WPCode snippet “%2$s” (#%3$d)', 'exzalted-site-rescuer' ), $j[1], wp_trim_words( (string) $row->post_title, 8, '…' ), (int) $row->ID ),
					'ref'      => 'wpcode:' . (int) $row->ID,
					'snippet'  => Site_Rescuer_Util::snippet( $j[4], $j[2] ),
					'detail'   => $crit
						? ( $active ? __( 'This active WPCode snippet contains malware. It will be switched to draft (not deleted).', 'exzalted-site-rescuer' ) : __( 'This snippet is inactive, but an attacker can switch it back on. Delete it in WPCode.', 'exzalted-site-rescuer' ) )
						: __( 'Review this snippet and make sure you recognise it.', 'exzalted-site-rescuer' ),
					'fix'      => ( $crit && $active ) ? 'wpcode' : '',
				)
			);
		}

		// Scheduled tasks that carry PHP code (WP Crontrol "PHP Cron" events and look-alikes).
		foreach ( (array) _get_cron_array() as $ts => $hooks ) {
			foreach ( (array) $hooks as $hook => $events ) {
				foreach ( (array) $events as $key => $ev ) {
					$args = isset( $ev['args'] ) ? $ev['args'] : array();
					$code = '';
					if ( 'crontrol_cron_job' === $hook ) {
						$code = isset( $args[0]['code'] ) ? (string) $args[0]['code'] : ( isset( $args['code'] ) ? (string) $args['code'] : '' );
					}
					$j = $code ? self::judge_code( $code ) : null;
					if ( ! $j ) {
						// Any other event whose arguments smuggle PHP code.
						$flat = (string) wp_json_encode( $args );
						if ( strlen( $flat ) > 40 && preg_match( '/<\?php|eval|base64_decode|\$_(?:POST|GET|REQUEST|COOKIE)/i', $flat ) ) {
							$j = self::judge_code( implode( "\n", self::strings_in( $args ) ) );
							if ( $j && 'critical' !== $j[0] ) {
								$j = null;
							}
						}
					}
					if ( ! $j && $code ) {
						$j = array( 'warning', __( 'Scheduled task that runs PHP code', 'exzalted-site-rescuer' ), 0, array(), "<?php\n" . $code );
					}
					if ( ! $j || 'info' === $j[0] ) {
						continue;
					}
					$crit = 'critical' === $j[0];
					$name = ( 'crontrol_cron_job' === $hook && ! empty( $args[0]['name'] ) ) ? (string) $args[0]['name'] : $hook;
					Site_Rescuer_Util::add_issue(
						$r,
						array(
							'severity' => $crit ? 'critical' : 'warning',
							'category' => 'config',
							'type'     => 'cron_code',
							/* translators: 1: problem, 2: task name. */
							'title'    => sprintf( __( '%1$s in scheduled task “%2$s”', 'exzalted-site-rescuer' ), $j[1], $name ),
							'ref'      => 'cronevent:' . (int) $ts . ':' . $hook . ':' . $key,
							'snippet'  => Site_Rescuer_Util::snippet( $j[4], $j[2] ),
							'detail'   => $crit
								? __( 'This scheduled task runs malicious PHP code. It will be unscheduled (a backup is kept).', 'exzalted-site-rescuer' )
								: __( 'This task runs PHP code on a schedule (for example a WP Crontrol "PHP Cron" event). Make sure you created it.', 'exzalted-site-rescuer' ),
							'fix'      => $crit ? 'cronevent' : '',
						)
					);
				}
			}
		}
	}

	/**
	 * All strings inside a nested value.
	 *
	 * @param mixed $v Value.
	 * @return string[]
	 */
	private static function strings_in( $v ) {
		if ( is_string( $v ) ) {
			return array( $v );
		}
		$out = array();
		if ( is_array( $v ) || is_object( $v ) ) {
			foreach ( (array) $v as $x ) {
				$out = array_merge( $out, self::strings_in( $x ) );
			}
		}
		return $out;
	}

	/* ============================================================== database */

	/**
	 * Scan a chunk of posts, postmeta or options.
	 *
	 * @param array  $r     Results.
	 * @param string $table posts|postmeta|options.
	 * @param int    $last  Last primary key seen.
	 * @return int Next key, or 0 when done.
	 */
	private static function scan_table( &$r, $table, $last ) {
		global $wpdb;
		$limit                       = 300;
		$like                        = array( '%<script%', '%<iframe%', '%<?php%', '%fromCharCode%', '%display:none%', '%display: none%', '%eval(%', '%base64_decode%', '%PD9waHA%' );
		$map                         = array(
			'posts'    => array( $wpdb->posts, 'ID', 'post_content', 'post_title' ),
			'postmeta' => array( $wpdb->postmeta, 'meta_id', 'meta_value', 'meta_key' ),
			'options'  => array( $wpdb->options, 'option_id', 'option_value', 'option_name' ),
		);
		list( $t, $pk, $col, $name ) = $map[ $table ];

		$where = implode( ' OR ', array_fill( 0, count( $like ), '%i LIKE %s' ) );
		$args  = array( $pk, $col, $name, $t, $pk, $last );
		foreach ( $like as $l ) {
			$args[] = $col;
			$args[] = $l;
		}
		$args[] = $pk;
		$args[] = $limit;
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- $where only holds placeholders; scanning raw rows on purpose.
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT %i AS pk, %i AS val, %i AS label FROM %i WHERE %i > %d AND ( $where ) ORDER BY %i ASC LIMIT %d", $args ) );
		// phpcs:enable

		$kinds = array(
			'posts'    => __( 'post', 'exzalted-site-rescuer' ),
			'postmeta' => __( 'post meta', 'exzalted-site-rescuer' ),
			'options'  => __( 'option', 'exzalted-site-rescuer' ),
		);
		foreach ( (array) $rows as $row ) {
			++$r['stats']['rows_scanned'];
			if ( 'options' === $table && 0 === strpos( (string) $row->label, 'site_rescuer_' ) ) {
				continue;
			}
			if ( 'options' === $table && preg_match( '/^_(?:site_)?transient_/', (string) $row->label ) ) {
				continue;
			}
			if ( 'posts' === $table && 'revision' === get_post_type( (int) $row->pk ) ) {
				continue;
			}
			$val  = (string) $row->val;
			$hits = Site_Rescuer_Signatures::match( Site_Rescuer_Signatures::db(), $val );
			if ( 'options' === $table && preg_match( '/\b(?:eval|assert)\s*\(|base64_decode\s*\(\s*[\'"]?[A-Za-z0-9+\/=]{200,}/i', $val, $m, PREG_OFFSET_CAPTURE ) ) {
				$hits[] = array( 'warning', __( 'PHP code stored in an option', 'exzalted-site-rescuer' ), $m[0][1] );
			}
			if ( ! $hits ) {
				continue;
			}
			$crit = array_values(
				array_filter(
					$hits,
					function ( $h ) {
						return 'critical' === $h[0];
					}
				)
			);
			$h    = $crit ? $crit[0] : $hits[0];
			if ( 'options' === $table && $crit && preg_match( '#PD9waHA[A-Za-z0-9+/=]{40,}#', $val ) && ! self::protected_option( (string) $row->label ) ) {
				Site_Rescuer_Util::add_issue(
					$r,
					array(
						'severity' => 'critical',
						'category' => 'database',
						'type'     => 'tainted_option',
						/* translators: %s: option name. */
						'title'    => sprintf( __( 'Malware payload stored in setting “%s”', 'exzalted-site-rescuer' ), $row->label ),
						'ref'      => 'option:' . $row->label,
						'detail'   => __( 'It holds an encoded PHP program that can reinstall the malware, so it will be deleted (a backup is kept).', 'exzalted-site-rescuer' ),
						'snippet'  => Site_Rescuer_Util::snippet( $val, $h[2], 200 ),
						'fix'      => 'db_delete',
					)
				);
				continue;
			}
			Site_Rescuer_Util::add_issue(
				$r,
				array(
					'severity' => $crit ? 'critical' : 'warning',
					'category' => 'database',
					'type'     => 'db_injection',
					/* translators: 1: problem, 2: content kind, 3: name, 4: id. */
					'title'    => sprintf( __( '%1$s in %2$s “%3$s” (#%4$d)', 'exzalted-site-rescuer' ), $h[1], $kinds[ $table ], wp_trim_words( (string) $row->label, 8, '…' ), (int) $row->pk ),
					'ref'      => $table . ':' . (int) $row->pk,
					'snippet'  => Site_Rescuer_Util::snippet( $val, $h[2], 240 ),
					'detail'   => $crit ? __( 'The malicious code will be removed; the rest of the content is kept.', 'exzalted-site-rescuer' ) : __( 'Review this content. Legitimate tracking or embed codes can trigger this.', 'exzalted-site-rescuer' ),
					'fix'      => $crit ? 'db' : '',
				)
			);
		}
		return count( (array) $rows ) === $limit ? (int) end( $rows )->pk : 0;
	}

	/**
	 * Check administrator accounts straight from the database.
	 *
	 * @param array $r Results.
	 */
	private static function scan_users( &$r ) {
		global $wpdb;
		$cap = $wpdb->get_blog_prefix() . 'capabilities';
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- must bypass user query filters that malware uses to hide accounts.
		$admins = $wpdb->get_results( $wpdb->prepare( "SELECT u.ID, u.user_login, u.user_email, u.user_registered FROM {$wpdb->users} u INNER JOIN {$wpdb->usermeta} m ON m.user_id = u.ID WHERE m.meta_key = %s AND m.meta_value LIKE %s", $cap, '%"administrator"%' ) );
		// Ask WordPress the same way the Users screen does, so filters that hide accounts there show up.
		$base    = array(
			'role'   => 'administrator',
			'fields' => 'ID',
			'number' => -1,
		);
		$args    = apply_filters( 'users_list_table_query_args', $base ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- core filter.
		$visible = array_map( 'intval', (array) get_users( is_array( $args ) ? array_merge( $args, array( 'fields' => 'ID' ) ) : array() ) );

		foreach ( (array) $admins as $a ) {
			$recent = strtotime( $a->user_registered ) > time() - 30 * DAY_IN_SECONDS;
			$hidden = ! in_array( (int) $a->ID, $visible, true );
			$odd    = (bool) preg_match( '/^(?:wp[-_]?(?:admin|support|update|system)?\d*|adm[i1]n\d+|admin[-_]\w+|support[-_]?\w*|WordPress\w*|[a-f0-9]{10,}|system|root|test\d*)$/i', $a->user_login );
			$why    = array();
			if ( $hidden ) {
				$why[] = __( 'it is HIDDEN from the Users screen by code (a classic backdoor account)', 'exzalted-site-rescuer' );
			}
			if ( $recent ) {
				$why[] = __( 'it was created in the last 30 days', 'exzalted-site-rescuer' );
			}
			if ( $odd ) {
				$why[] = __( 'its username matches names attackers often use', 'exzalted-site-rescuer' );
			}
			$detail = sprintf(
				/* translators: %s: registration date. */
				__( 'Registered %s.', 'exzalted-site-rescuer' ),
				$a->user_registered
			);
			if ( $why ) {
				/* translators: %s: reasons. */
				$detail .= ' ' . sprintf( __( 'Flagged because %s.', 'exzalted-site-rescuer' ), implode( '; ', $why ) );
			}
			$detail .= ' ' . __( 'If you do not recognise this account, delete it and reset all other admin passwords.', 'exzalted-site-rescuer' );
			Site_Rescuer_Util::add_issue(
				$r,
				array(
					'severity' => $hidden ? 'critical' : ( ( $recent || $odd ) ? 'warning' : 'info' ),
					'category' => 'user',
					'type'     => 'admin_user',
					'ref'      => 'user:' . (int) $a->ID,
					/* translators: 1: username, 2: email. */
					'title'    => sprintf( __( 'Administrator: %1$s (%2$s)', 'exzalted-site-rescuer' ), $a->user_login, $a->user_email ),
					'detail'   => $detail,
					'fix'      => $hidden ? 'user' : '',
				)
			);
		}
	}

	/**
	 * Configuration checks.
	 *
	 * @param array $r Results.
	 */
	private static function scan_config( &$r ) {
		if ( get_option( 'users_can_register' ) && 'administrator' === get_option( 'default_role' ) ) {
			Site_Rescuer_Util::add_issue(
				$r,
				array(
					'severity' => 'critical',
					'category' => 'config',
					'type'     => 'open_admin_registration',
					'title'    => __( 'Anyone can register as an Administrator', 'exzalted-site-rescuer' ),
					'detail'   => __( 'Registration is open and new users become Administrators, a common hack. The fix sets the default role to Subscriber and closes registration.', 'exzalted-site-rescuer' ),
					'fix'      => 'settings',
				)
			);
		}
		$siteurl = wp_parse_url( (string) get_option( 'siteurl' ), PHP_URL_HOST );
		$home    = wp_parse_url( (string) get_option( 'home' ), PHP_URL_HOST );
		if ( $siteurl && $home && $siteurl !== $home ) {
			Site_Rescuer_Util::add_issue(
				$r,
				array(
					'severity' => 'warning',
					'category' => 'config',
					'type'     => 'url_mismatch',
					'title'    => __( 'WordPress Address and Site Address use different domains', 'exzalted-site-rescuer' ),
					/* translators: 1: siteurl, 2: home. */
					'detail'   => sprintf( __( 'WordPress Address: %1$s, Site Address: %2$s. Attackers change these to redirect visitors. Correct them under Settings → General if wrong.', 'exzalted-site-rescuer' ), get_option( 'siteurl' ), get_option( 'home' ) ),
				)
			);
		}
		if ( ! defined( 'DISALLOW_FILE_EDIT' ) || ! DISALLOW_FILE_EDIT ) {
			Site_Rescuer_Util::add_issue(
				$r,
				array(
					'severity' => 'info',
					'category' => 'config',
					'type'     => 'file_edit',
					'title'    => __( 'The theme/plugin code editor is enabled', 'exzalted-site-rescuer' ),
					'detail'   => __( 'A stolen admin login can write PHP through the built-in editor. Fix everything can disable it.', 'exzalted-site-rescuer' ),
				)
			);
		}
		if ( username_exists( 'admin' ) ) {
			Site_Rescuer_Util::add_issue(
				$r,
				array(
					'severity' => 'info',
					'category' => 'config',
					'type'     => 'admin_username',
					'title'    => __( 'A user named "admin" exists', 'exzalted-site-rescuer' ),
					'detail'   => __( '"admin" is the first username attackers try. Consider creating a new administrator and deleting this one.', 'exzalted-site-rescuer' ),
				)
			);
		}
		foreach ( (array) _get_cron_array() as $events ) {
			foreach ( (array) $events as $hook => $e ) {
				if ( preg_match( '/^(?:[a-f0-9]{16,}|wp_[a-z0-9]{12,}|.*(?:eval|base64|shell|backdoor).*)$/i', (string) $hook ) ) {
					Site_Rescuer_Util::add_issue(
						$r,
						array(
							'severity' => 'warning',
							'category' => 'config',
							'type'     => 'odd_cron',
							/* translators: %s: cron hook. */
							'title'    => sprintf( __( 'Suspicious scheduled task: %s', 'exzalted-site-rescuer' ), $hook ),
							'ref'      => 'cron:' . $hook,
							'detail'   => __( 'Malware often re-infects sites with scheduled tasks. Check it with a cron manager plugin.', 'exzalted-site-rescuer' ),
						)
					);
				}
			}
		}
	}
}
