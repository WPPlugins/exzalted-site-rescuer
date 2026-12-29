<?php
/**
 * Shared helpers: paths, results storage, filesystem, HTTP and logging.
 *
 * @package ExZaltedSiteRescuer
 */

defined( 'ABSPATH' ) || exit;

/**
 * Helpers.
 */
class Site_Rescuer_Util {

	const OPT_RESULTS = 'site_rescuer_results';
	const OPT_LOG     = 'site_rescuer_log';
	const OPT_IGNORED = 'site_rescuer_ignored';

	/* ------------------------------------------------------------------ paths */

	/**
	 * Normalise slashes.
	 *
	 * @param string $path Path.
	 * @return string
	 */
	public static function norm( $path ) {
		return str_replace( '\\', '/', (string) $path );
	}

	/**
	 * WordPress root without trailing slash.
	 *
	 * @return string
	 */
	public static function root() {
		return self::norm( untrailingslashit( ABSPATH ) );
	}

	/**
	 * Is this an absolute filesystem path?
	 *
	 * @param string $path Path.
	 * @return bool
	 */
	public static function is_absolute( $path ) {
		return (bool) preg_match( '#^(?:/|[A-Za-z]:/)#', self::norm( $path ) );
	}

	/**
	 * Absolute path to a short path: relative to the WordPress root when inside it, otherwise
	 * the absolute path is kept (for content, plugin or uploads folders moved outside it).
	 *
	 * @param string $abs Absolute path.
	 * @return string
	 */
	public static function rel( $abs ) {
		$abs  = self::norm( $abs );
		$root = self::root() . '/';
		return ( 0 === strpos( $abs, $root ) ) ? substr( $abs, strlen( $root ) ) : untrailingslashit( $abs );
	}

	/**
	 * Short path (see rel()) to absolute path.
	 *
	 * @param string $rel Short path.
	 * @return string
	 */
	public static function abs( $rel ) {
		$rel = self::norm( $rel );
		return self::is_absolute( $rel ) ? $rel : self::root() . '/' . ltrim( $rel, '/' );
	}

	/**
	 * Is $rel the folder $base or inside it? Both are short paths.
	 *
	 * @param string $rel  Path.
	 * @param string $base Folder.
	 * @return bool
	 */
	public static function is_under( $rel, $base ) {
		$rel  = self::norm( $rel );
		$base = untrailingslashit( self::norm( $base ) );
		return '' !== $base && ( $rel === $base || 0 === strpos( $rel, $base . '/' ) );
	}

	/**
	 * Every folder WordPress may load code or media from, as absolute paths: the WordPress
	 * root, the content, plugins, must-use plugins and uploads folders, and each theme folder,
	 * wherever they are configured.
	 *
	 * @return string[]
	 */
	public static function wp_dirs() {
		$up   = wp_upload_dir( null, false );
		$dirs = array( ABSPATH, self::content_dir(), self::plugins_dir(), self::mu_dir(), $up['basedir'] );
		foreach ( (array) ( isset( $GLOBALS['wp_theme_directories'] ) ? $GLOBALS['wp_theme_directories'] : array( get_theme_root() ) ) as $t ) {
			$dirs[] = $t;
		}
		$out = array();
		foreach ( $dirs as $d ) {
			$d = self::norm( untrailingslashit( (string) $d ) );
			if ( '' !== $d && is_dir( $d ) ) {
				$out[] = $d;
			}
		}
		return array_values( array_unique( $out ) );
	}

	/**
	 * Top-level folders to walk when scanning: wp_dirs() minus folders already inside another.
	 *
	 * @return string[]
	 */
	public static function scan_roots() {
		$dirs = self::wp_dirs();
		$out  = array();
		foreach ( $dirs as $d ) {
			foreach ( $dirs as $other ) {
				if ( $other !== $d && 0 === strpos( $d . '/', $other . '/' ) ) {
					continue 2;
				}
			}
			$out[] = $d;
		}
		return $out;
	}

	/**
	 * Is the path inside one of WordPress's folders (after resolving symlinks and "..")?
	 *
	 * @param string $abs Absolute path.
	 * @return bool
	 */
	public static function inside_root( $abs ) {
		$real = realpath( $abs );
		if ( false === $real ) {
			$real = realpath( dirname( $abs ) );
		}
		if ( false === $real ) {
			return false;
		}
		$real = self::norm( $real );
		foreach ( self::wp_dirs() as $d ) {
			$base = self::norm( (string) realpath( $d ) );
			if ( '' !== $base && ( $real === $base || 0 === strpos( $real, trailingslashit( $base ) ) ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Short path of the plugins folder.
	 *
	 * @return string
	 */
	public static function plugins_rel() {
		return self::rel( self::plugins_dir() );
	}

	/**
	 * Absolute path of the folder that holds the installed plugins. Worked out from this
	 * plugin's own location (plugin_dir_path()), since every regular plugin, this one
	 * included, lives directly inside it.
	 *
	 * @return string
	 */
	public static function plugins_dir() {
		global $wp_plugin_paths;
		$own = untrailingslashit( wp_normalize_path( SITE_RESCUER_DIR ) );
		// If this plugin folder is a symlink, WordPress records where it is linked from.
		if ( is_array( $wp_plugin_paths ) ) {
			foreach ( $wp_plugin_paths as $link => $real ) {
				if ( untrailingslashit( wp_normalize_path( $real ) ) === $own ) {
					$own = untrailingslashit( wp_normalize_path( $link ) );
					break;
				}
			}
		}
		return self::norm( dirname( $own ) );
	}

	/**
	 * Absolute path of a file of another installed plugin.
	 *
	 * @param string $plugin_file Plugin file relative to the plugins folder, as get_plugins() returns it.
	 * @return string
	 */
	public static function plugin_path( $plugin_file ) {
		return self::plugins_dir() . '/' . ltrim( self::norm( $plugin_file ), '/' );
	}

	/**
	 * Whether a plugin file (as get_plugins() returns it) belongs to this plugin.
	 *
	 * @param string $plugin_file Plugin file.
	 * @return bool
	 */
	public static function is_own_plugin( $plugin_file ) {
		return dirname( self::norm( $plugin_file ) ) === dirname( plugin_basename( SITE_RESCUER_FILE ) );
	}

	/**
	 * Short path of the must-use plugins folder.
	 *
	 * @return string
	 */
	public static function mu_rel() {
		return self::rel( self::mu_dir() );
	}

	/**
	 * Absolute path of the must-use plugins folder. WordPress offers no function for this
	 * location, so the constant is read here, in one place, only to find code to scan.
	 *
	 * @return string
	 */
	public static function mu_dir() {
		return self::norm( untrailingslashit( WPMU_PLUGIN_DIR ) );
	}

	/**
	 * Absolute path of the content folder. WordPress offers no function for this location,
	 * so the constant is read here, in one place, only to find code to scan.
	 *
	 * @return string
	 */
	public static function content_dir() {
		return self::norm( untrailingslashit( WP_CONTENT_DIR ) );
	}

	/**
	 * Short path of the content folder.
	 *
	 * @return string
	 */
	public static function content_rel() {
		return self::rel( self::content_dir() );
	}

	/**
	 * Short paths of every theme folder.
	 *
	 * @return string[]
	 */
	public static function themes_rel() {
		$out = array();
		foreach ( (array) ( isset( $GLOBALS['wp_theme_directories'] ) ? $GLOBALS['wp_theme_directories'] : array( get_theme_root() ) ) as $t ) {
			$out[] = self::rel( $t );
		}
		return array_values( array_unique( $out ) );
	}

	/**
	 * Is the short path inside the plugins or a theme folder?
	 *
	 * @param string $rel Short path.
	 * @return bool
	 */
	public static function in_plugin_or_theme( $rel ) {
		if ( self::is_under( $rel, self::plugins_rel() ) ) {
			return true;
		}
		foreach ( self::themes_rel() as $t ) {
			if ( self::is_under( $rel, $t ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * This plugin's folder, relative.
	 *
	 * @return string
	 */
	public static function own_dir() {
		return self::rel( untrailingslashit( SITE_RESCUER_DIR ) );
	}

	/**
	 * Uploads base dir, relative.
	 *
	 * @return string
	 */
	public static function uploads_rel() {
		static $u = null;
		if ( null === $u ) {
			$d = wp_upload_dir( null, false );
			$u = self::rel( $d['basedir'] );
		}
		return $u;
	}

	/**
	 * Is the file name a PHP-executable type?
	 *
	 * @param string $path Path.
	 * @return bool
	 */
	public static function is_php_like( $path ) {
		return (bool) preg_match( '/\.(?:php\d?|phtml|phar|pht|phps|inc)$/i', $path );
	}

	/* ----------------------------------------------------------- filesystem */

	/**
	 * Installed plugins (loads the admin plugin API only when needed).
	 *
	 * @return array
	 */
	public static function plugins() {
		if ( ! function_exists( 'get_plugins' ) ) {
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
		}
		return get_plugins();
	}

	/**
	 * Initialise WP_Filesystem. Repairs need direct access.
	 *
	 * @return WP_Filesystem_Base|WP_Error
	 */
	public static function fs() {
		global $wp_filesystem;
		if ( ! function_exists( 'get_filesystem_method' ) ) {
			require_once ABSPATH . 'wp-admin/includes/file.php';
		}
		if ( 'direct' !== get_filesystem_method() ) {
			return new WP_Error( 'site_rescuer_fs', __( 'PHP cannot write files on this server directly, so repairs are disabled. Ask your host to fix file ownership, or add define( \'FS_METHOD\', \'direct\' ); to wp-config.php.', 'exzalted-site-rescuer' ) );
		}
		if ( ! $wp_filesystem ) {
			WP_Filesystem();
		}
		return $wp_filesystem ? $wp_filesystem : new WP_Error( 'site_rescuer_fs', __( 'Could not initialise the WordPress filesystem.', 'exzalted-site-rescuer' ) );
	}

	/**
	 * Can this server perform repairs?
	 *
	 * @return bool
	 */
	public static function can_write() {
		return ! is_wp_error( self::fs() );
	}

	/**
	 * Read a local file (optionally only the first $max bytes).
	 *
	 * @param string $abs Absolute path.
	 * @param int    $max Max bytes, 0 for all.
	 * @return string
	 */
	public static function read( $abs, $max = 0 ) {
		if ( ! is_file( $abs ) || ! is_readable( $abs ) ) {
			return '';
		}
		// Reading local files only; WP_Filesystem has no partial read.
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
		$c = $max > 0 ? file_get_contents( $abs, false, null, 0, $max ) : file_get_contents( $abs );
		return false === $c ? '' : $c;
	}

	/**
	 * Write a file.
	 *
	 * @param string $abs     Absolute path.
	 * @param string $content Content.
	 * @return bool
	 */
	public static function write( $abs, $content ) {
		$fs = self::fs();
		if ( is_wp_error( $fs ) ) {
			return false;
		}
		wp_mkdir_p( dirname( $abs ) );
		return (bool) $fs->put_contents( $abs, $content, FS_CHMOD_FILE );
	}

	/**
	 * Copy a file.
	 *
	 * @param string $from Source.
	 * @param string $to   Destination.
	 * @return bool
	 */
	public static function copy( $from, $to ) {
		$fs = self::fs();
		if ( is_wp_error( $fs ) ) {
			return false;
		}
		wp_mkdir_p( dirname( $to ) );
		return (bool) $fs->copy( $from, $to, true, FS_CHMOD_FILE );
	}

	/**
	 * Delete a file or folder (recursive).
	 *
	 * @param string $abs Path.
	 * @return bool
	 */
	public static function delete( $abs ) {
		$fs = self::fs();
		if ( is_wp_error( $fs ) || ! file_exists( $abs ) ) {
			return false;
		}
		return (bool) $fs->delete( $abs, true );
	}

	/**
	 * Map of relative path => md5 for every file under $dir.
	 *
	 * @param string $dir Folder.
	 * @return array
	 */
	public static function hash_tree( $dir ) {
		$out = array();
		if ( ! is_dir( $dir ) ) {
			return $out;
		}
		$dir = self::norm( untrailingslashit( $dir ) );
		$it  = new RecursiveIteratorIterator( new RecursiveDirectoryIterator( $dir, FilesystemIterator::SKIP_DOTS ) );
		foreach ( $it as $f ) {
			if ( $f->isFile() ) {
				$p                                       = self::norm( $f->getPathname() );
				$out[ substr( $p, strlen( $dir ) + 1 ) ] = md5_file( $p );
			}
		}
		return $out;
	}

	/**
	 * If an extracted zip holds a single top folder, return it.
	 *
	 * @param string $dir Folder.
	 * @return string
	 */
	public static function single_subdir( $dir ) {
		$items = array_values( array_diff( (array) scandir( $dir ), array( '.', '..' ) ) );
		if ( 1 === count( $items ) && is_dir( $dir . '/' . $items[0] ) ) {
			return $dir . '/' . $items[0];
		}
		return $dir;
	}

	/* ------------------------------------------------------------------ http */

	/**
	 * GET JSON from wordpress.org.
	 *
	 * @param string $url URL.
	 * @return array|null
	 */
	public static function http_json( $url ) {
		$res = wp_remote_get(
			$url,
			array(
				'timeout'    => 30,
				'user-agent' => self::user_agent(),
			)
		);
		if ( is_wp_error( $res ) || 200 !== (int) wp_remote_retrieve_response_code( $res ) ) {
			return null;
		}
		$data = json_decode( wp_remote_retrieve_body( $res ), true );
		return is_array( $data ) ? $data : null;
	}

	/**
	 * User-agent for requests to wordpress.org: the WordPress version only, without the site
	 * address that WordPress adds by default.
	 *
	 * @return string
	 */
	public static function user_agent() {
		return 'WordPress/' . get_bloginfo( 'version' );
	}

	/**
	 * While attached, strips the site address from the user-agent of wordpress.org requests
	 * made by WordPress's own download and upgrader functions.
	 *
	 * @param array  $args Request arguments.
	 * @param string $url  URL.
	 * @return array
	 */
	public static function anonymous_request( $args, $url ) {
		$host = wp_parse_url( $url, PHP_URL_HOST );
		if ( is_string( $host ) && ( 'wordpress.org' === $host || '.wordpress.org' === substr( $host, -14 ) ) ) {
			$args['user-agent'] = self::user_agent();
		}
		return $args;
	}

	/**
	 * Download and extract a zip from wordpress.org into a temp folder.
	 *
	 * @param string $url   URL.
	 * @param string $label Folder label.
	 * @return string|WP_Error Extracted folder.
	 */
	public static function fetch_zip( $url, $label ) {
		$fs = self::fs();
		if ( is_wp_error( $fs ) ) {
			return $fs;
		}
		add_filter( 'http_request_args', array( __CLASS__, 'anonymous_request' ), 10, 2 );
		$tmp = download_url( $url, 300 );
		remove_filter( 'http_request_args', array( __CLASS__, 'anonymous_request' ), 10 );
		if ( is_wp_error( $tmp ) ) {
			return $tmp;
		}
		$dest = Site_Rescuer_Quarantine::tmp_dir() . '/' . sanitize_file_name( $label ) . '-' . wp_generate_password( 6, false );
		wp_mkdir_p( $dest );
		$ok = unzip_file( $tmp, $dest );
		wp_delete_file( $tmp );
		if ( is_wp_error( $ok ) ) {
			self::delete( $dest );
			return $ok;
		}
		return $dest;
	}

	/* --------------------------------------------------------------- results */

	/**
	 * Empty results skeleton.
	 *
	 * @return array
	 */
	public static function empty_results() {
		return array(
			'type'          => 'full',
			'origin'        => 'manual',
			'started'       => 0,
			'finished'      => 0,
			'cleaned'       => 0,
			'issues'        => array(),
			'plugins'       => array(),
			'themes'        => array(),
			'verified_dirs' => array(),
			'stats'         => array(
				'files_scanned' => 0,
				'rows_scanned'  => 0,
				'core_checked'  => 0,
				'verified'      => array(),
				'unverifiable'  => array(),
			),
		);
	}

	/**
	 * Stored results.
	 *
	 * @return array
	 */
	public static function results() {
		$r = get_option( self::OPT_RESULTS );
		return is_array( $r ) ? array_replace_recursive( self::empty_results(), $r ) : self::empty_results();
	}

	/**
	 * Save results.
	 *
	 * @param array $r Results.
	 */
	public static function save_results( $r ) {
		update_option( self::OPT_RESULTS, $r, false );
	}

	/**
	 * Add an issue.
	 *
	 * @param array $results Results (by reference).
	 * @param array $issue   Issue: severity, category, type, title, path, detail, snippet, fix, ref.
	 */
	public static function add_issue( array &$results, array $issue ) {
		$issue            = wp_parse_args(
			$issue,
			array(
				'severity' => 'warning',
				'category' => 'file',
				'type'     => '',
				'title'    => '',
				'path'     => '',
				'detail'   => '',
				'snippet'  => '',
				'line'     => 0,
				'fix'      => '',
				'ref'      => '',
			)
		);
		$issue['id']      = substr( md5( $issue['type'] . '|' . $issue['path'] . '|' . $issue['ref'] ), 0, 16 );
		$issue['snippet'] = self::redact( $issue['snippet'] );
		$issue['detail']  = self::redact( $issue['detail'] );
		/**
		 * Filter a finding before it is stored. Return false to drop it.
		 *
		 * @param array|false $issue Issue.
		 */
		$issue = apply_filters( 'site_rescuer_issue', $issue );
		if ( ! is_array( $issue ) || empty( $issue['id'] ) ) {
			return;
		}
		$issue['snippet'] = self::redact( isset( $issue['snippet'] ) ? $issue['snippet'] : '' );
		$issue['detail']  = self::redact( isset( $issue['detail'] ) ? $issue['detail'] : '' );
		$ignored          = (array) get_option( self::OPT_IGNORED, array() );
		if ( isset( $ignored[ $issue['id'] ] ) ) {
			return;
		}
		$rank = array(
			'info'     => 0,
			'warning'  => 1,
			'critical' => 2,
		);
		if ( isset( $results['issues'][ $issue['id'] ] ) && $rank[ $results['issues'][ $issue['id'] ]['severity'] ] >= $rank[ $issue['severity'] ] ) {
			return;
		}
		$results['issues'][ $issue['id'] ] = $issue;
	}

	/**
	 * Severity counts.
	 *
	 * @param array $r Results.
	 * @return array
	 */
	public static function counts( $r ) {
		$c = array(
			'critical' => 0,
			'warning'  => 0,
			'info'     => 0,
		);
		foreach ( (array) $r['issues'] as $i ) {
			++$c[ $i['severity'] ];
		}
		return $c;
	}

	/**
	 * Health score 0-100, or null before the first scan.
	 *
	 * @param array $r Results.
	 * @return int|null
	 */
	public static function score( $r ) {
		if ( empty( $r['finished'] ) ) {
			return null;
		}
		$c     = self::counts( $r );
		$score = (int) max( 0, min( 100, 100 - 20 * min( 4, $c['critical'] ) - 3 * min( 5, $c['warning'] ) - ( $c['critical'] > 4 ? 5 : 0 ) ) );
		/**
		 * Filter the health score (0-100).
		 *
		 * @param int   $score   Score.
		 * @param array $results Results.
		 */
		return (int) max( 0, min( 100, (int) apply_filters( 'site_rescuer_score', $score, $r ) ) );
	}

	/* ------------------------------------------------------------------ misc */

	/**
	 * Short single-line excerpt around an offset.
	 *
	 * @param string $content Content.
	 * @param int    $offset  Offset.
	 * @param int    $len     Length.
	 * @return string
	 */
	public static function snippet( $content, $offset, $len = 180 ) {
		$start = max( 0, $offset - 40 );
		$s     = preg_replace( '/\s+/', ' ', substr( self::redact( (string) $content ), $start, $len ) );
		$s     = wp_check_invalid_utf8( (string) $s, true );
		return ( $start > 0 ? '…' : '' ) . self::redact( $s ) . '…';
	}

	/**
	 * Pattern for constant names that hold secrets: the authentication keys and salts,
	 * database credentials and anything named like a key, password, token or secret.
	 *
	 * @return string
	 */
	private static function secret_name_pattern() {
		return '(?:[A-Z0-9_]*(?:_KEY|_SALT|PASSWORD|PASSWD|SECRET|TOKEN|_PASS|CREDENTIAL)[A-Z0-9_]*|DB_USER|DB_NAME|DB_HOST)';
	}

	/**
	 * Hide secret values in text before it is shown, stored or exported. Values of
	 * define( 'AUTH_KEY', '…' ) style constants (keys, salts, database credentials and the
	 * like) and of auth-cookie lookups are replaced, so a snippet or file preview can never
	 * reveal them, even if the file is wp-config.php or a copy of it.
	 *
	 * @param string $text Text.
	 * @return string
	 */
	public static function redact( $text ) {
		$text = (string) $text;
		if ( '' === $text ) {
			return $text;
		}
		$name = self::secret_name_pattern();
		// Constant definitions with a secret-looking name, written with define or const.
		$out = preg_replace(
			array(
				'/(define\s*\(\s*([\'"])' . $name . '\2\s*,\s*)(?:([\'"])(?:\\\\.|(?!\3).)*\3|[^)]*)/is',
				'/(\bconst\s+' . $name . '\s*=\s*)(?:([\'"])(?:\\\\.|(?!\2).)*\2|[^;]*)/is',
				// A cut-off define (snippet edge) or a key/salt left on a line on its own.
				'/(([\'"])(?:AUTH|SECURE_AUTH|LOGGED_IN|NONCE)_(?:KEY|SALT)\2\s*+,\s*+)(?!\'\[hidden\]\')[^\n]*/i',
			),
			array( "$1'[hidden]'", "$1'[hidden]'", "$1'[hidden]' );" ),
			$text
		);
		return null === $out ? __( '[hidden: could not be shown safely]', 'exzalted-site-rescuer' ) : $out;
	}

	/**
	 * Whether text contains WordPress secrets (keys, salts or database password).
	 *
	 * @param string $text Text.
	 * @return bool
	 */
	public static function has_secrets( $text ) {
		return (bool) preg_match( '/[\'"](?:(?:AUTH|SECURE_AUTH|LOGGED_IN|NONCE)_(?:KEY|SALT)|DB_PASSWORD)[\'"]/i', (string) $text );
	}

	/**
	 * Line number of a byte offset.
	 *
	 * @param string $content Content.
	 * @param int    $offset  Offset.
	 * @return int
	 */
	public static function line_of( $content, $offset ) {
		return substr_count( substr( $content, 0, $offset ), "\n" ) + 1;
	}

	/**
	 * Add an entry to the activity log.
	 *
	 * @param string $message Message.
	 */
	public static function log( $message ) {
		$log = (array) get_option( self::OPT_LOG, array() );
		array_unshift(
			$log,
			array(
				't' => time(),
				'm' => $message,
				'u' => get_current_user_id(),
			)
		);
		update_option( self::OPT_LOG, array_slice( $log, 0, 300 ), false );
	}

	/**
	 * Excluded path prefixes from settings.
	 *
	 * @return string[]
	 */
	public static function excluded() {
		static $cache = null;
		if ( null !== $cache ) {
			return $cache;
		}
		$lines = preg_split( '/\r\n|\r|\n/', (string) Site_Rescuer::settings( 'skip_paths' ) );
		/**
		 * Filter the folders and files excluded from scanning, relative to the WordPress root.
		 * Security add-ons should add their own folder here, since their signature files
		 * contain malware patterns as text.
		 *
		 * @param string[] $paths Paths.
		 */
		$lines = array_merge( (array) $lines, (array) apply_filters( 'site_rescuer_excluded_paths', array() ) );
		$out   = array();
		foreach ( $lines as $l ) {
			$l = trim( self::norm( $l ), " /\t" );
			if ( '' !== $l ) {
				$out[] = $l;
			}
		}
		$cache = $out;
		return $out;
	}

	/**
	 * Is a relative path excluded by the user?
	 *
	 * @param string $rel Relative path.
	 * @return bool
	 */
	public static function is_excluded( $rel ) {
		foreach ( self::excluded() as $ex ) {
			if ( $rel === $ex || 0 === strpos( $rel, $ex . '/' ) ) {
				return true;
			}
		}
		return false;
	}
}
