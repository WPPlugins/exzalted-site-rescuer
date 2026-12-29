<?php
/**
 * Quarantine and backups.
 *
 * Nothing Site Rescuer removes or changes is destroyed. Files are copied into a protected
 * folder under a neutral name (*.bin, so they can never run), database values are stored
 * in the batch manifest, and every batch can be restored with one click.
 *
 * @package ExZaltedSiteRescuer
 */

defined( 'ABSPATH' ) || exit;

/**
 * Quarantine.
 */
class Site_Rescuer_Quarantine {

	const OPT_MANIFEST = 'site_rescuer_quarantine';
	const OPT_DIR      = 'site_rescuer_qdir';

	/**
	 * Quarantine folder (created on demand, with a random name).
	 *
	 * @return string
	 */
	public static function dir() {
		$dir = get_option( self::OPT_DIR );
		if ( ! $dir || ! is_dir( $dir ) ) {
			$up  = wp_upload_dir( null, false );
			$dir = Site_Rescuer_Util::norm( $up['basedir'] ) . '/site-rescuer-' . strtolower( wp_generate_password( 12, false ) );
			wp_mkdir_p( $dir );
			update_option( self::OPT_DIR, $dir, false );
		}
		self::protect( $dir );
		return $dir;
	}

	/**
	 * Block web access to the quarantine folder.
	 *
	 * @param string $dir Folder.
	 */
	private static function protect( $dir ) {
		$files = array(
			'.htaccess'  => "Require all denied\n<IfModule !mod_authz_core.c>\nDeny from all\n</IfModule>\n<IfModule mod_php.c>\nphp_flag engine off\n</IfModule>\n",
			'index.php'  => "<?php\n// Silence is golden.\n",
			'web.config' => '<?xml version="1.0"?><configuration><system.webServer><authorization><deny users="*" /></authorization></system.webServer></configuration>',
		);
		foreach ( $files as $name => $content ) {
			if ( ! file_exists( $dir . '/' . $name ) ) {
				Site_Rescuer_Util::write( $dir . '/' . $name, $content );
			}
		}
	}

	/**
	 * Tidy the quarantine folder: remove wp-config.php copies left by early test versions
	 * (they hold secrets) and make sure every subfolder has an index.php.
	 */
	public static function harden() {
		$dir = get_option( self::OPT_DIR );
		if ( ! $dir || ! is_dir( $dir ) ) {
			return;
		}
		foreach ( (array) glob( $dir . '/wp-config-*.bin' ) as $old ) {
			wp_delete_file( $old );
		}
		$it = new RecursiveIteratorIterator( new RecursiveDirectoryIterator( $dir, FilesystemIterator::SKIP_DOTS ), RecursiveIteratorIterator::SELF_FIRST );
		foreach ( $it as $f ) {
			if ( $f->isDir() ) {
				self::subdir( $f->getPathname() );
			}
		}
	}

	/**
	 * Scratch folder for downloads.
	 *
	 * @return string
	 */
	public static function tmp_dir() {
		$d = self::dir() . '/tmp';
		self::subdir( $d );
		return $d;
	}

	/**
	 * Create a subfolder with an empty index.php, so servers that ignore .htaccess (such as
	 * Nginx) cannot list its contents.
	 *
	 * @param string $d Folder.
	 */
	private static function subdir( $d ) {
		wp_mkdir_p( $d );
		if ( ! file_exists( $d . '/index.php' ) ) {
			Site_Rescuer_Util::write( $d . '/index.php', "<?php\n// Silence is golden.\n" );
		}
	}

	/**
	 * Remove the scratch folder.
	 */
	public static function clean_tmp() {
		Site_Rescuer_Util::delete( self::dir() . '/tmp' );
	}

	/**
	 * All batches.
	 *
	 * @return array
	 */
	public static function manifest() {
		return (array) get_option( self::OPT_MANIFEST, array() );
	}

	/**
	 * Save manifest.
	 *
	 * @param array $m Manifest.
	 */
	private static function save( $m ) {
		update_option( self::OPT_MANIFEST, $m, false );
	}

	/**
	 * Create a batch.
	 *
	 * @param string $label Label.
	 * @param string $kind  quarantine|backup.
	 * @return string
	 */
	private static function new_batch( $label, $kind ) {
		$id       = gmdate( 'Ymd-His' ) . '-' . strtolower( wp_generate_password( 6, false ) );
		$m        = self::manifest();
		$m[ $id ] = array(
			'label' => $label,
			'kind'  => $kind,
			'time'  => time(),
			'files' => array(),
			'db'    => array(),
		);
		self::save( $m );
		return $id;
	}

	/**
	 * Copy files into a batch. With $move the originals are removed.
	 *
	 * @param string[] $rels  Paths relative to the WordPress root.
	 * @param string   $label Label shown in the Quarantine tab.
	 * @param bool     $move  Remove originals.
	 * @return string|WP_Error Batch id.
	 */
	public static function files( array $rels, $label, $move = true ) {
		$fs = Site_Rescuer_Util::fs();
		if ( is_wp_error( $fs ) ) {
			return $fs;
		}
		$id   = self::new_batch( $label, $move ? 'quarantine' : 'backup' );
		$base = self::dir() . '/' . $id;
		self::subdir( $base );
		$saved = array();
		foreach ( array_unique( $rels ) as $rel ) {
			$abs = Site_Rescuer_Util::abs( $rel );
			if ( ! is_file( $abs ) || ! Site_Rescuer_Util::inside_root( $abs ) ) {
				continue;
			}
			$name = sha1( $rel ) . '.bin';
			$body = Site_Rescuer_Util::read( $abs );
			if ( Site_Rescuer_Util::has_secrets( $body ) ) {
				// A stray copy of wp-config.php: keep the evidence, never the keys or password.
				if ( ! Site_Rescuer_Util::write( $base . '/' . $name, Site_Rescuer_Util::redact( $body ) ) ) {
					continue;
				}
			} elseif ( ! Site_Rescuer_Util::copy( $abs, $base . '/' . $name ) ) {
				continue;
			}
			if ( $move && ! Site_Rescuer_Util::delete( $abs ) ) {
				// Cannot delete: neutralise instead so it no longer runs.
				Site_Rescuer_Util::write( $abs, "<?php\n// Neutralised by Site Rescuer. Original saved in quarantine.\n" );
			}
			$saved[ $rel ] = $name;
		}
		$m = self::manifest();
		if ( ! $saved ) {
			unset( $m[ $id ] );
			self::save( $m );
			Site_Rescuer_Util::delete( $base );
			return new WP_Error( 'site_rescuer_q', __( 'No files could be saved to quarantine (check file permissions).', 'exzalted-site-rescuer' ) );
		}
		$m[ $id ]['files'] = $saved;
		self::save( $m );
		return $id;
	}

	/**
	 * Quarantine a whole folder and remove it.
	 *
	 * @param string $rel_dir Relative folder.
	 * @param string $label   Label.
	 * @return string|WP_Error
	 */
	public static function directory( $rel_dir, $label ) {
		$abs = Site_Rescuer_Util::abs( $rel_dir );
		if ( ! is_dir( $abs ) ) {
			return new WP_Error( 'site_rescuer_q', __( 'Folder not found.', 'exzalted-site-rescuer' ) );
		}
		$rels = array();
		$it   = new RecursiveIteratorIterator( new RecursiveDirectoryIterator( $abs, FilesystemIterator::SKIP_DOTS ) );
		foreach ( $it as $f ) {
			if ( $f->isFile() ) {
				$rels[] = Site_Rescuer_Util::rel( $f->getPathname() );
			}
		}
		$id = self::files( $rels, $label, true );
		if ( ! is_wp_error( $id ) ) {
			Site_Rescuer_Util::delete( $abs );
		}
		return $id;
	}

	/**
	 * Back up database values before changing them.
	 *
	 * @param array  $rows  List of array( table, pk_col, pk, col, value ).
	 * @param string $label Label.
	 * @return string
	 */
	public static function db_rows( array $rows, $label ) {
		$id             = self::new_batch( $label, 'backup' );
		$m              = self::manifest();
		$m[ $id ]['db'] = array_values( $rows );
		self::save( $m );
		wp_cache_delete( self::OPT_MANIFEST, 'options' );
		$check = self::manifest();
		return ( isset( $check[ $id ]['db'] ) && count( $check[ $id ]['db'] ) === count( $rows ) ) ? $id : '';
	}

	/**
	 * Tables whose rows may be restored.
	 *
	 * @return string[]
	 */
	private static function restorable_tables() {
		global $wpdb;
		$tables = array_merge( array( $wpdb->posts, $wpdb->postmeta, $wpdb->options, $wpdb->usermeta, $wpdb->comments ), Site_Rescuer_Scanner::snippet_tables() );
		/**
		 * Filter the database tables whose backed-up values may be restored.
		 *
		 * @param string[] $tables Table names.
		 */
		return (array) apply_filters( 'site_rescuer_restorable_tables', $tables );
	}

	/**
	 * Restore a batch exactly as it was, then remove it.
	 *
	 * @param string $id Batch id.
	 * @return true|WP_Error
	 */
	public static function restore( $id ) {
		global $wpdb;
		$m = self::manifest();
		if ( ! isset( $m[ $id ] ) ) {
			return new WP_Error( 'site_rescuer_q', __( 'Unknown quarantine item.', 'exzalted-site-rescuer' ) );
		}
		$b    = $m[ $id ];
		$base = self::dir() . '/' . $id;
		$fail = 0;
		foreach ( (array) $b['files'] as $rel => $name ) {
			$dest = Site_Rescuer_Util::abs( $rel );
			wp_mkdir_p( dirname( $dest ) );
			if ( ! Site_Rescuer_Util::inside_root( $dest ) || ! Site_Rescuer_Util::copy( $base . '/' . $name, $dest ) ) {
				++$fail;
			}
		}
		foreach ( (array) $b['db'] as $r ) {
			if ( isset( $r['op'] ) && 'cron' === $r['op'] ) {
				$when = max( (int) $r['ts'], time() + 60 );
				if ( $r['schedule'] ) {
					wp_schedule_event( $when, $r['schedule'], $r['hook'], (array) $r['args'] );
				} else {
					wp_schedule_single_event( $when, $r['hook'], (array) $r['args'] );
				}
				continue;
			}
			if ( ! in_array( $r['table'], self::restorable_tables(), true ) ) {
				continue;
			}
			if ( isset( $r['op'] ) && 'delete' === $r['op'] ) {
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- re-inserting a deleted setting exactly as it was.
				$wpdb->replace(
					$wpdb->options,
					array(
						'option_name'  => $r['name'],
						'option_value' => $r['value'],
						'autoload'     => $r['autoload'],
					)
				);
				continue;
			}
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- restoring a backed-up row.
			$wpdb->update( $r['table'], array( $r['col'] => $r['value'] ), array( $r['pk_col'] => $r['pk'] ) );
		}
		wp_cache_flush();
		if ( $fail ) {
			return new WP_Error( 'site_rescuer_q', __( 'Some files could not be restored (check file permissions).', 'exzalted-site-rescuer' ) );
		}
		self::delete( $id );
		/* translators: %s: quarantine item label. */
		Site_Rescuer_Util::log( sprintf( __( 'Restored: %s', 'exzalted-site-rescuer' ), $b['label'] ) );
		return true;
	}

	/**
	 * Permanently delete a batch.
	 *
	 * @param string $id Batch id.
	 */
	public static function delete( $id ) {
		$m = self::manifest();
		if ( isset( $m[ $id ] ) && preg_match( '/^[0-9a-z\-]+$/', $id ) ) {
			Site_Rescuer_Util::delete( self::dir() . '/' . $id );
		}
		unset( $m[ $id ] );
		self::save( $m );
	}

	/**
	 * Read a quarantined file's content (for preview).
	 *
	 * @param string $id  Batch.
	 * @param string $rel Original path.
	 * @return string
	 */
	public static function read( $id, $rel ) {
		$m = self::manifest();
		if ( empty( $m[ $id ]['files'][ $rel ] ) ) {
			return '';
		}
		return Site_Rescuer_Util::read( self::dir() . '/' . $id . '/' . $m[ $id ]['files'][ $rel ], 300 * 1024 );
	}
}
