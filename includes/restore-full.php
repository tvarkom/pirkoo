<?php
/**
 * Restores the full site from a backup (PIRKOO-183, spec PIRKOO-173 section 4): part "site".
 *
 * Preparing loads every table of the backup under a temporary prefix (pirkoo_rs_) and the file
 * manifest into a working table, then compares each file with the one on disk (size and time) and
 * sends the app a preview: tables, files, files to write. The app takes a fresh backup once someone
 * confirms (typing the store's domain), then asks to apply: the tables are swapped in with one
 * RENAME TABLE, then the files that differ are written from the backup's blobs, each checked
 * against its hash before it replaces the live one.
 *
 * Kept from the live site: Pirkoo's own options (its connection, this job), the site's addresses
 * (siteurl, home), Action Scheduler's tables (this job runs there) and WooCommerce sessions;
 * wp-config.php (the database it names is this one) and Pirkoo's own plugin folder are never
 * written. Files and tables added since the backup are kept.
 *
 * @package Pirkoo
 */

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.SchemaChange -- a restore works on whole tables, uncached; table names come from the backup's object names, checked, or from constants.
// phpcs:disable WordPress.WP.AlternativeFunctions -- files are written in pieces with fopen/fwrite and renamed into place, which WP_Filesystem doesn't offer.

const PIRKOO_FULL_TMP   = 'pirkoo_rs_';
const PIRKOO_FULL_OLD   = 'pirkoo_ro_';
const PIRKOO_FULL_FILES = 'pirkoo_restore_files';

/**
 * The prefix of the tables a full restore puts back: the site's.
 *
 * @return string
 */
function pirkoo_full_prefix() {
	global $wpdb;
	/**
	 * Filters the prefix of the tables a full restore puts back (tests use their own).
	 *
	 * @param string $prefix The site's table prefix.
	 */
	return (string) apply_filters( 'pirkoo_restore_site_prefix', $wpdb->prefix );
}

/**
 * Whether a table (without the prefix) stays as it is live: Action Scheduler runs this restore,
 * and the backup has no sessions.
 *
 * @param string $name The table without the prefix.
 * @return bool
 */
function pirkoo_full_keeps_live( $name ) {
	return 0 === strpos( $name, 'actionscheduler_' ) || 'woocommerce_sessions' === $name;
}

/**
 * The table (without the prefix) a database object of the backup holds, or '' when a full restore
 * leaves it: another prefix, a table kept live, or a name too long for the temporary prefix.
 *
 * @param string $name The object's name, e.g. db/wp_posts.3.sql.gz.
 * @return string
 */
function pirkoo_full_table( $name ) {
	$prefix = pirkoo_full_prefix();
	if ( ! preg_match( '/^db\/([A-Za-z0-9_$]+)\.\d+\.sql\.gz$/', $name, $m ) || 0 !== strpos( $m[1], $prefix ) ) {
		return '';
	}
	$table = (string) substr( $m[1], strlen( $prefix ) );
	if ( '' === $table || pirkoo_full_keeps_live( $table ) || strlen( PIRKOO_FULL_TMP . $table ) > 64 || strlen( $prefix . $table ) > 64 ) {
		return '';
	}
	return $table;
}

/**
 * Drops a full restore's tables: the temporary ones, the old ones a swap left, the manifest.
 *
 * @param string[] $tables The restore's tables without the prefix (temporary tables aren't listed
 *                         by SHOW TABLES).
 * @return void
 */
function pirkoo_full_drop( array $tables = array() ) {
	global $wpdb;
	$names = array( PIRKOO_FULL_FILES );
	foreach ( $tables as $name ) {
		$names[] = PIRKOO_FULL_TMP . $name;
		$names[] = PIRKOO_FULL_OLD . $name;
	}
	foreach ( array( PIRKOO_FULL_TMP, PIRKOO_FULL_OLD ) as $tmp ) {
		$names = array_merge( $names, (array) $wpdb->get_col( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $tmp ) . '%' ) ) );
	}
	foreach ( array_unique( $names ) as $table ) {
		$wpdb->query( 'DROP TABLE IF EXISTS `' . $table . '`' );
	}
}

/**
 * Where a file of the backup goes, or null when a full restore doesn't write it: wp-config.php,
 * Pirkoo's own folder, a name outside what backups cover, or a name trying to leave it.
 *
 * @param string $name The file's name in the backup.
 * @return string|null
 */
function pirkoo_full_path( $name ) {
	if ( '' === $name || false !== strpos( $name, "\0" ) || '/' === $name[0] || false !== strpos( $name, '\\' ) || preg_match( '#(^|/)\.\.?(/|$)#', $name ) ) {
		return null;
	}
	$own = 'wp-content/plugins/' . basename( dirname( PIRKOO_FILE ) );
	if ( 'wp-config.php' === $name || $name === $own || 0 === strpos( $name, $own . '/' ) ) {
		return null;
	}
	foreach ( pirkoo_files_roots() as $root => $path ) {
		$root = (string) $root;
		if ( 'wp-config.php' === $root ) {
			continue;
		}
		if ( $name === $root ) {
			return $path;
		}
		if ( 0 === strpos( $name, $root . '/' ) ) {
			return $path . substr( $name, strlen( $root ) );
		}
	}
	return null;
}

/**
 * Loads a manifest part into the working table.
 *
 * @param string $json The part: one JSON line per file.
 * @return bool
 */
function pirkoo_full_load_manifest( $json ) {
	global $wpdb;
	$rows = array();
	foreach ( explode( "\n", $json ) as $line ) {
		if ( '' === $line ) {
			continue;
		}
		$f = json_decode( $line, true );
		if ( ! is_array( $f ) || ! isset( $f['p'], $f['s'], $f['m'], $f['h'], $f['c'] ) || ! is_string( $f['p'] ) || ! is_int( $f['s'] ) || ! is_int( $f['m'] )
			|| ! is_string( $f['h'] ) || ! preg_match( '/^[0-9a-f]{64}$/', $f['h'] ) || ! is_array( $f['c'] ) ) {
			return false;
		}
		foreach ( $f['c'] as $chunk ) {
			if ( ! is_array( $chunk ) || 3 !== count( $chunk ) || ! is_string( $chunk[0] ) || ! preg_match( '/^[0-9a-f]{64}$/', $chunk[0] ) || ! is_int( $chunk[1] ) || ! is_int( $chunk[2] ) || $chunk[1] < 0 || $chunk[2] < 0 ) {
				return false;
			}
		}
		$rows[] = $wpdb->prepare( '(%s, %d, %d, %s, %s)', $f['p'], $f['s'], $f['m'], $f['h'], (string) wp_json_encode( $f['c'] ) );
	}
	foreach ( array_chunk( $rows, 200 ) as $batch ) {
		if ( false === $wpdb->query( 'INSERT INTO `' . PIRKOO_FULL_FILES . '` (p, s, m, h, c) VALUES ' . implode( ', ', $batch ) ) ) {
			return false;
		}
	}
	return true;
}

/**
 * One step of a full restore, by phase: download, compare, apply.
 *
 * @param array<string, mixed> $job The job.
 * @return void
 */
function pirkoo_full_step( array $job ) {
	if ( 'download' === $job['phase'] ) {
		pirkoo_full_download( $job );
	} elseif ( 'compare' === $job['phase'] ) {
		pirkoo_full_compare( $job );
	} elseif ( 'apply' === $job['phase'] ) {
		if ( 'files' !== $job['stage'] ) {
			$error = pirkoo_full_swap( $job['tables'] );
			if ( '' !== $error ) {
				pirkoo_restore_fail( $job, $error );
				return;
			}
			$job['stage'] = 'files';
			update_option( PIRKOO_RESTORE_JOB, $job, false );
		}
		pirkoo_full_files( $job );
	}
}

/**
 * Downloads the backup's tables into temporary tables and its manifest into the working table, for
 * at most PIRKOO_BACKUP_STEP seconds; then the compare starts.
 *
 * @param array<string, mixed> $job The job.
 * @return void
 */
function pirkoo_full_download( array $job ) {
	global $wpdb;
	list( $status, $answer ) = pirkoo_backup_post( '/api/stores/backup/restore/job', array( 'restore' => $job['id'] ) );
	if ( 409 === $status || 404 === $status ) {
		delete_option( PIRKOO_RESTORE_JOB ); // The app ended it.
		pirkoo_restore_drop();
		return;
	}
	$key = 200 === $status && isset( $answer['key'] ) && is_string( $answer['key'] ) ? base64_decode( $answer['key'], true ) : false; // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- the key.
	if ( false === $key || 32 !== strlen( $key ) || ! isset( $answer['objects'] ) || ! is_array( $answer['objects'] ) ) {
		pirkoo_restore_retry( $job, 'The app couldn\'t be reached.' );
		return;
	}
	if ( array() === $job['done'] ) {
		$wpdb->query( 'DROP TABLE IF EXISTS `' . PIRKOO_FULL_FILES . '`' );
		$wpdb->query( 'CREATE TABLE `' . PIRKOO_FULL_FILES . '` (id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY, p TEXT NOT NULL, s BIGINT NOT NULL, m BIGINT NOT NULL, h CHAR(64) NOT NULL, c LONGTEXT NOT NULL, w TINYINT NOT NULL DEFAULT 0) ' . $wpdb->get_charset_collate() );
	}
	$wanted = array();
	$tables = array();
	foreach ( $answer['objects'] as $object ) {
		if ( ! is_array( $object ) || ! isset( $object['name'], $object['url'] ) || ! is_string( $object['name'] ) || ! is_string( $object['url'] ) ) {
			continue;
		}
		$table = pirkoo_full_table( $object['name'] );
		if ( '' !== $table ) {
			$tables[ $table ] = true;
		} elseif ( ! preg_match( '/^files\/manifest\.\d+\.json\.gz$/', $object['name'] ) ) {
			continue;
		}
		if ( ! in_array( $object['name'], $job['done'], true ) ) {
			$wanted[] = array( $object['name'], $object['url'], $table );
		}
	}
	$started = microtime( true );
	$left    = count( $wanted );
	foreach ( $wanted as $object ) {
		list( $name, $url, $table ) = $object;
		if ( microtime( true ) - $started >= PIRKOO_BACKUP_STEP ) {
			break;
		}
		if ( 0 !== strpos( $url, 'https://' ) ) {
			pirkoo_restore_fail( $job, 'The app sent a bad address.' );
			return;
		}
		$response = wp_remote_get( $url, array( 'timeout' => 120 ) );
		if ( is_wp_error( $response ) || 200 !== (int) wp_remote_retrieve_response_code( $response ) ) {
			pirkoo_restore_retry( $job, 'A download failed.' );
			return;
		}
		$plain = pirkoo_restore_decrypt( (string) wp_remote_retrieve_body( $response ), $key, $name );
		$data  = false === $plain ? false : gzdecode( $plain );
		if ( false === $data ) {
			pirkoo_restore_fail( $job, 'The backup is damaged.' );
			return;
		}
		$ok = '' !== $table ? pirkoo_restore_import( $data, array( $table ), PIRKOO_FULL_TMP, pirkoo_full_prefix() ) : pirkoo_full_load_manifest( $data );
		if ( ! $ok ) {
			pirkoo_restore_fail( $job, '' !== $table ? 'The backup couldn\'t be loaded into the database.' : 'The backup\'s file list is damaged.' );
			return;
		}
		$job['done'][] = $name;
		--$left;
		update_option( PIRKOO_RESTORE_JOB, $job, false );
	}
	sodium_memzero( $key );
	$job['fails'] = 0;
	if ( $left > 0 ) {
		update_option( PIRKOO_RESTORE_JOB, $job, false );
		as_enqueue_async_action( PIRKOO_RESTORE_HOOK, array( (int) $job['id'] ), 'pirkoo' );
		return;
	}
	if ( array() === $tables || ! isset( $tables['options'] ) ) {
		pirkoo_restore_fail( $job, 'The backup has no database to restore.' );
		return;
	}
	$job['tables'] = array_keys( $tables );
	$job['phase']  = 'compare';
	$job['cursor'] = 0;
	update_option( PIRKOO_RESTORE_JOB, $job, false );
	as_enqueue_async_action( PIRKOO_RESTORE_HOOK, array( (int) $job['id'] ), 'pirkoo' );
}

/**
 * Marks the files that differ from the backup (missing, or another size or time), for at most
 * PIRKOO_BACKUP_STEP seconds; then sends the app the preview.
 *
 * @param array<string, mixed> $job The job.
 * @return void
 */
function pirkoo_full_compare( array $job ) {
	global $wpdb;
	$started = microtime( true );
	$done    = false;
	while ( microtime( true ) - $started < PIRKOO_BACKUP_STEP ) {
		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT id, p, s, m FROM `' . PIRKOO_FULL_FILES . '` WHERE id > %d ORDER BY id LIMIT 500', (int) $job['cursor'] ), ARRAY_A );
		if ( array() === $rows || null === $rows ) {
			$done = true;
			break;
		}
		$differ = array();
		clearstatcache();
		foreach ( $rows as $row ) {
			$job['cursor'] = (int) $row['id'];
			++$job['files'];
			$path = pirkoo_full_path( (string) $row['p'] );
			if ( null === $path ) {
				continue;
			}
			if ( ! is_file( $path ) || filesize( $path ) !== (int) $row['s'] || filemtime( $path ) !== (int) $row['m'] ) {
				$differ[] = (int) $row['id'];
			}
		}
		if ( array() !== $differ ) {
			$wpdb->query( 'UPDATE `' . PIRKOO_FULL_FILES . '` SET w = 1 WHERE id IN (' . implode( ',', $differ ) . ')' );
			$job['write'] += count( $differ );
		}
	}
	if ( ! $done ) {
		update_option( PIRKOO_RESTORE_JOB, $job, false );
		as_enqueue_async_action( PIRKOO_RESTORE_HOOK, array( (int) $job['id'] ), 'pirkoo' );
		return;
	}
	$job['phase']  = 'ready';
	$job['cursor'] = 0;
	update_option( PIRKOO_RESTORE_JOB, $job, false );
	pirkoo_backup_post(
		'/api/stores/backup/restore/preview',
		array(
			'restore' => $job['id'],
			'part'    => 'site',
			'preview' => array(
				'tables' => count( $job['tables'] ),
				'files'  => (int) $job['files'],
				'write'  => (int) $job['write'],
			),
		)
	);
}

/**
 * Swaps the backup's tables in: Pirkoo's options and the site's addresses are carried over from
 * the live options, Pirkoo stays active, then one RENAME TABLE puts every table in place and the
 * old ones are dropped. Returns an error, or ''.
 *
 * @param string[] $tables The tables without the prefix.
 * @return string
 */
function pirkoo_full_swap( array $tables ) {
	global $wpdb;
	$prefix = pirkoo_full_prefix();
	$live   = $prefix . 'options';
	$tmp    = PIRKOO_FULL_TMP . 'options';
	if ( ! pirkoo_restore_has( $tmp ) ) {
		return 'The restore\'s tables are gone. Start the restore again.';
	}
	$keep = $wpdb->prepare( 'option_name LIKE %s OR option_name IN (%s, %s)', $wpdb->esc_like( 'pirkoo' ) . '%', 'siteurl', 'home' );
	if ( pirkoo_restore_has( $live ) ) {
		$wpdb->query( "DELETE FROM `{$tmp}` WHERE {$keep}" );
		if ( false === $wpdb->query( "INSERT INTO `{$tmp}` (option_name, option_value, autoload) SELECT option_name, option_value, autoload FROM `{$live}` WHERE {$keep}" ) ) {
			return 'Pirkoo\'s settings couldn\'t be kept, so nothing was changed.';
		}
	}
	$active = maybe_unserialize( (string) $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM `{$tmp}` WHERE option_name = %s", 'active_plugins' ) ) );
	$own    = plugin_basename( PIRKOO_FILE );
	if ( is_array( $active ) && ! in_array( $own, $active, true ) ) {
		$active[] = $own;
		$wpdb->query( $wpdb->prepare( "UPDATE `{$tmp}` SET option_value = %s WHERE option_name = %s", maybe_serialize( array_values( $active ) ), 'active_plugins' ) );
	}
	$renames = array();
	$old     = array();
	foreach ( $tables as $name ) {
		if ( ! pirkoo_restore_has( PIRKOO_FULL_TMP . $name ) ) {
			return 'The restore\'s tables are gone. Start the restore again.';
		}
		if ( pirkoo_restore_has( $prefix . $name ) ) {
			$wpdb->query( 'DROP TABLE IF EXISTS `' . PIRKOO_FULL_OLD . $name . '`' );
			$renames[] = '`' . $prefix . $name . '` TO `' . PIRKOO_FULL_OLD . $name . '`';
			$old[]     = PIRKOO_FULL_OLD . $name;
		}
		$renames[] = '`' . PIRKOO_FULL_TMP . $name . '` TO `' . $prefix . $name . '`';
	}
	if ( false === $wpdb->query( 'RENAME TABLE ' . implode( ', ', $renames ) ) ) {
		return 'The database couldn\'t be swapped, so nothing was changed.';
	}
	foreach ( $old as $table ) {
		$wpdb->query( "DROP TABLE IF EXISTS `{$table}`" );
	}
	wp_cache_flush();
	return '';
}

/**
 * Writes the files that differ, for at most PIRKOO_BACKUP_STEP seconds, then ends the restore.
 * A file is written next to its place, checked against its hash and renamed into place with the
 * backup's time; a big file can go on in the next step from the piece it stopped at.
 *
 * @param array<string, mixed> $job The job.
 * @return void
 */
function pirkoo_full_files( array $job ) {
	global $wpdb;
	$started = microtime( true );
	$rows    = $wpdb->get_results( $wpdb->prepare( 'SELECT id, p, m, h, c FROM `' . PIRKOO_FULL_FILES . '` WHERE w = 1 AND id > %d ORDER BY id LIMIT 200', (int) $job['cursor'] ), ARRAY_A );
	if ( array() === $rows || null === $rows ) {
		delete_option( PIRKOO_RESTORE_JOB );
		pirkoo_full_drop( $job['tables'] );
		pirkoo_backup_post(
			'/api/stores/backup/restore/done',
			array(
				'restore' => $job['id'],
				'ok'      => true,
				'counts'  => array(
					'tables'  => count( $job['tables'] ),
					'written' => (int) $job['written'],
				),
			)
		);
		return;
	}
	$blobs = array();
	$take  = array();
	foreach ( $rows as $row ) {
		if ( count( $blobs ) >= 1000 && array() !== $take ) {
			break; // The app hands out at most 2000 URLs at a time; the next step goes on.
		}
		$take[] = $row;
		foreach ( (array) json_decode( (string) $row['c'], true ) as $chunk ) {
			$blobs[ $chunk[0] ] = true;
		}
	}
	$rows = $take;

	list( $status, $answer ) = pirkoo_backup_post(
		'/api/stores/backup/restore/blobs',
		array(
			'restore' => $job['id'],
			'blobs'   => array_keys( $blobs ),
		)
	);
	if ( 409 === $status || 404 === $status ) {
		delete_option( PIRKOO_RESTORE_JOB );
		pirkoo_full_drop( $job['tables'] );
		return;
	}
	$key = 200 === $status && isset( $answer['key'] ) && is_string( $answer['key'] ) ? base64_decode( $answer['key'], true ) : false; // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- the key.
	if ( false === $key || 32 !== strlen( $key ) || ! isset( $answer['urls'] ) || ! is_array( $answer['urls'] ) ) {
		pirkoo_restore_retry( $job, 'The app couldn\'t be reached.' );
		return;
	}
	$urls  = $answer['urls'];
	$cache = array();
	foreach ( $rows as $row ) {
		$name = (string) $row['p'];
		$path = pirkoo_full_path( $name );
		if ( null === $path ) {
			$job['cursor'] = (int) $row['id'];
			continue;
		}
		$chunks = (array) json_decode( (string) $row['c'], true );
		$tmp    = $path . '.pirkoo-restore';
		$from   = 0;
		if ( is_array( $job['partial'] ) && (int) $job['partial']['id'] === (int) $row['id'] && is_file( $tmp ) ) {
			$from = (int) $job['partial']['chunk'];
			$fh   = fopen( $tmp, 'ab' );
		} else {
			wp_mkdir_p( dirname( $path ) );
			$fh = fopen( $tmp, 'wb' );
		}
		if ( false === $fh ) {
			pirkoo_restore_fail( $job, 'A file couldn\'t be written: ' . $name );
			return;
		}
		$count = count( $chunks );
		for ( $i = $from; $i < $count; $i++ ) {
			if ( $i > $from && microtime( true ) - $started >= PIRKOO_BACKUP_STEP ) {
				fclose( $fh );
				$job['partial'] = array(
					'id'    => (int) $row['id'],
					'chunk' => $i,
				);
				pirkoo_full_again( $job );
				return;
			}
			list( $blob, $offset, $length ) = $chunks[ $i ];
			if ( ! isset( $cache[ $blob ] ) ) {
				$url = isset( $urls[ $blob ] ) && is_string( $urls[ $blob ] ) ? $urls[ $blob ] : '';
				if ( 0 !== strpos( $url, 'https://' ) ) {
					fclose( $fh );
					pirkoo_restore_fail( $job, 'A piece of the backup is missing.' );
					return;
				}
				$response = wp_remote_get( $url, array( 'timeout' => 120 ) );
				if ( is_wp_error( $response ) || 200 !== (int) wp_remote_retrieve_response_code( $response ) ) {
					fclose( $fh );
					pirkoo_restore_retry( $job, 'A download failed.' );
					return;
				}
				$plain = pirkoo_restore_decrypt( (string) wp_remote_retrieve_body( $response ), $key, 'blobs/' . $blob );
				$data  = false === $plain ? false : gzdecode( $plain );
				if ( false === $data ) {
					fclose( $fh );
					pirkoo_restore_fail( $job, 'The backup is damaged.' );
					return;
				}
				$cache = array( $blob => $data ); // One blob at a time: packs and pieces are 8 MB.
			}
			if ( $length > 0 && false === fwrite( $fh, substr( $cache[ $blob ], $offset, $length ) ) ) {
				fclose( $fh );
				pirkoo_restore_fail( $job, 'A file couldn\'t be written: ' . $name );
				return;
			}
		}
		fclose( $fh );
		if ( ! hash_equals( (string) $row['h'], (string) hash_hmac_file( 'sha256', $tmp, $key ) ) ) {
			wp_delete_file( $tmp );
			pirkoo_restore_fail( $job, 'The backup is damaged: ' . $name );
			return;
		}
		if ( ! rename( $tmp, $path ) ) {
			wp_delete_file( $tmp );
			pirkoo_restore_fail( $job, 'A file couldn\'t be written: ' . $name );
			return;
		}
		touch( $path, (int) $row['m'] );
		++$job['written'];
		$job['cursor']  = (int) $row['id'];
		$job['partial'] = null;
		if ( microtime( true ) - $started >= PIRKOO_BACKUP_STEP ) {
			break;
		}
	}
	sodium_memzero( $key );
	pirkoo_full_again( $job );
}

/**
 * Saves the job and runs its next step.
 *
 * @param array<string, mixed> $job The job.
 * @return void
 */
function pirkoo_full_again( array $job ) {
	$job['fails'] = 0;
	update_option( PIRKOO_RESTORE_JOB, $job, false );
	as_enqueue_async_action( PIRKOO_RESTORE_HOOK, array( (int) $job['id'] ), 'pirkoo' );
}
