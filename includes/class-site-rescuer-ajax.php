<?php
/**
 * AJAX endpoints. Every endpoint checks the capability and a nonce.
 *
 * @package ExZaltedSiteRescuer
 */

defined( 'ABSPATH' ) || exit;

/**
 * AJAX.
 */
class Site_Rescuer_Ajax {

	/**
	 * Register endpoints.
	 */
	public static function init() {
		$actions = array( 'scan_start', 'scan_step', 'scan_stop', 'clean_start', 'clean_step', 'issue', 'view', 'quarantine', 'unignore', 'clear_log' );
		foreach ( $actions as $a ) {
			add_action( 'wp_ajax_site_rescuer_' . $a, array( __CLASS__, $a ) );
		}
	}

	/**
	 * Permission + nonce check.
	 */
	private static function guard() {
		if ( ! Site_Rescuer::can() || ! check_ajax_referer( 'site_rescuer', 'nonce', false ) ) {
			wp_send_json_error( array( 'message' => __( 'Your session expired or you do not have permission. Reload the page and try again.', 'exzalted-site-rescuer' ) ), 403 );
		}
	}

	/**
	 * Read a POST string.
	 *
	 * @param string $key Key.
	 * @return string
	 */
	private static function post( $key ) {
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- verified in guard().
		return isset( $_POST[ $key ] ) ? sanitize_text_field( wp_unslash( $_POST[ $key ] ) ) : '';
	}

	/**
	 * Start a scan.
	 */
	public static function scan_start() {
		self::guard();
		wp_send_json_success( Site_Rescuer_Scanner::start( 'quick' === self::post( 'type' ) ? 'quick' : 'full', 'manual' ) );
	}

	/**
	 * Run a scan step.
	 */
	public static function scan_step() {
		self::guard();
		wp_send_json_success( Site_Rescuer_Scanner::step() );
	}

	/**
	 * Stop the scan.
	 */
	public static function scan_stop() {
		self::guard();
		Site_Rescuer_Scanner::stop();
		wp_send_json_success();
	}

	/**
	 * Start cleanup.
	 */
	public static function clean_start() {
		self::guard();
		$opts = array();
		foreach ( array_keys( Site_Rescuer_Cleaner::option_keys() ) as $k ) {
			$opts[ $k ] = '1' === self::post( $k ) ? 1 : 0;
		}
		$res = Site_Rescuer_Cleaner::start( $opts );
		if ( is_wp_error( $res ) ) {
			wp_send_json_error( array( 'message' => $res->get_error_message() ) );
		}
		wp_send_json_success( $res );
	}

	/**
	 * Run a cleanup step.
	 */
	public static function clean_step() {
		self::guard();
		wp_send_json_success( Site_Rescuer_Cleaner::step() );
	}

	/**
	 * Quarantine or ignore one or more issues.
	 */
	public static function issue() {
		self::guard();
		$do  = self::post( 'do' );
		$ids = array_filter( array_map( 'sanitize_key', explode( ',', self::post( 'ids' ) ) ) );
		$r   = Site_Rescuer_Util::results();
		$ign = (array) get_option( Site_Rescuer_Util::OPT_IGNORED, array() );
		$ok  = array();
		$err = array();

		$paths = array();
		foreach ( $ids as $id ) {
			if ( ! isset( $r['issues'][ $id ] ) ) {
				continue;
			}
			$i = $r['issues'][ $id ];
			if ( 'ignore' === $do ) {
				$ign[ $id ] = $i['path'] ? $i['path'] : $i['title'];
				unset( $r['issues'][ $id ] );
				$ok[] = $id;
			} elseif ( 'quarantine' === $do ) {
				if ( $i['path'] && 'wp-config.php' !== basename( $i['path'] ) && is_file( Site_Rescuer_Util::abs( $i['path'] ) ) ) {
					$paths[ $id ] = $i['path'];
				} else {
					$err[] = $id;
				}
			}
		}
		if ( $paths ) {
			/* translators: %d: count. */
			$label = 1 === count( $paths ) ? reset( $paths ) : sprintf( __( '%d files quarantined by hand', 'exzalted-site-rescuer' ), count( $paths ) );
			$b     = Site_Rescuer_Quarantine::files( array_values( $paths ), $label, true );
			if ( is_wp_error( $b ) ) {
				wp_send_json_error( array( 'message' => $b->get_error_message() ) );
			}
			clearstatcache();
			foreach ( $paths as $id => $p ) {
				$abs = Site_Rescuer_Util::abs( $p );
				// Done only if the file is gone, or was replaced by the harmless stub.
				if ( file_exists( $abs ) && false === strpos( Site_Rescuer_Util::read( $abs, 200 ), 'Neutralised by Site Rescuer' ) ) {
					$err[] = $id;
					continue;
				}
				unset( $r['issues'][ $id ] );
				$ok[] = $id;
				/* translators: %s: path. */
				Site_Rescuer_Util::log( sprintf( __( 'Quarantined by hand: %s', 'exzalted-site-rescuer' ), $p ) );
			}
		}
		if ( 'ignore' === $do && $ok ) {
			update_option( Site_Rescuer_Util::OPT_IGNORED, $ign, false );
			/* translators: %d: count. */
			Site_Rescuer_Util::log( sprintf( _n( 'Ignored %d item.', 'Ignored %d items.', count( $ok ), 'exzalted-site-rescuer' ), count( $ok ) ) );
		}
		Site_Rescuer_Util::save_results( $r );
		wp_send_json_success(
			array(
				'done'   => $ok,
				'failed' => $err,
			)
		);
	}

	/**
	 * Return a file's content for the viewer.
	 */
	public static function view() {
		self::guard();
		$id    = sanitize_key( self::post( 'id' ) );
		$batch = self::post( 'batch' );
		$rel   = '';
		$line  = 0;
		if ( $batch ) {
			$rel     = Site_Rescuer_Util::norm( self::post( 'path' ) );
			$content = Site_Rescuer_Quarantine::read( $batch, $rel );
		} else {
			$r = Site_Rescuer_Util::results();
			if ( empty( $r['issues'][ $id ]['path'] ) ) {
				wp_send_json_error( array( 'message' => __( 'This item has no file to show.', 'exzalted-site-rescuer' ) ) );
			}
			$rel  = $r['issues'][ $id ]['path'];
			$line = (int) $r['issues'][ $id ]['line'];
			$abs  = Site_Rescuer_Util::abs( $rel );
			if ( ! Site_Rescuer_Util::inside_root( $abs ) ) {
				wp_send_json_error( array( 'message' => __( 'File is outside the WordPress folder.', 'exzalted-site-rescuer' ) ) );
			}
			$content = Site_Rescuer_Util::read( $abs, 300 * KB_IN_BYTES );
		}
		if ( '' === $content ) {
			wp_send_json_error( array( 'message' => __( 'The file is empty or could not be read.', 'exzalted-site-rescuer' ) ) );
		}
		// Never send secrets to the browser: key, salt and credential values are masked in
		// every preview, and wp-config.php itself is never shown.
		if ( preg_match( '/^wp-config(?:[._-].*)?\.php$/i', basename( $rel ) ) ) {
			wp_send_json_error( array( 'message' => __( 'wp-config.php holds your security keys and database password, so it is never shown here. Open it with your hosting file manager instead.', 'exzalted-site-rescuer' ) ) );
		}
		wp_send_json_success(
			array(
				'path'    => $rel,
				'line'    => $line,
				'content' => wp_check_invalid_utf8( Site_Rescuer_Util::redact( $content ), true ),
			)
		);
	}

	/**
	 * Restore / delete quarantine batches.
	 */
	public static function quarantine() {
		self::guard();
		$do = self::post( 'do' );
		$id = self::post( 'id' );
		if ( 'restore' === $do ) {
			$res = Site_Rescuer_Quarantine::restore( $id );
			if ( is_wp_error( $res ) ) {
				wp_send_json_error( array( 'message' => $res->get_error_message() ) );
			}
		} elseif ( 'delete' === $do ) {
			Site_Rescuer_Quarantine::delete( $id );
			Site_Rescuer_Util::log( __( 'Deleted a quarantine item permanently.', 'exzalted-site-rescuer' ) );
		} elseif ( 'empty' === $do ) {
			foreach ( array_keys( Site_Rescuer_Quarantine::manifest() ) as $bid ) {
				Site_Rescuer_Quarantine::delete( $bid );
			}
			Site_Rescuer_Util::log( __( 'Emptied the quarantine.', 'exzalted-site-rescuer' ) );
		}
		wp_send_json_success();
	}

	/**
	 * Clear the ignore list.
	 */
	public static function unignore() {
		self::guard();
		delete_option( Site_Rescuer_Util::OPT_IGNORED );
		wp_send_json_success();
	}

	/**
	 * Clear the activity log.
	 */
	public static function clear_log() {
		self::guard();
		delete_option( Site_Rescuer_Util::OPT_LOG );
		wp_send_json_success();
	}
}
