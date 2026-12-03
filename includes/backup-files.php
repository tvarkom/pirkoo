<?php
/**
 * File backups (PIRKOO-178, spec PIRKOO-173 section 2), after the database in the same job:
 * wp-content, wp-config.php and .htaccess, incrementally.
 *
 * Files are read in a fixed order (directory by directory, names sorted), so a step resumes after
 * the last file it wrote. Their contents go into blobs, stored once per store (blobs/<64 hex>,
 * encrypted with the store's key and "blobs/<id>" as additional data, gzip inside): small files
 * (up to PIRKOO_FILES_SMALL) packed together, a bigger file in pieces of PIRKOO_FILES_PACK. Each
 * step writes a manifest part, files/manifest.<n>.json.gz: one JSON line per file, {"p": path,
 * "s": size, "m": modified time, "h": HMAC-SHA256 of the contents with the store's key, "c":
 * [[blob, offset, length], …]} (offsets and lengths in the blob's plain bytes). A file whose path,
 * size and time, or contents, are in the previous backup's manifest reuses its blobs, so a night
 * uploads only what changed; a day's backup is its manifest plus the blobs it names, and the app
 * keeps every blob a kept manifest names.
 *
 * Left out: cache folders, other backup plugins' archives, upgrade folders, .git folders, links
 * and files over PIRKOO_FILES_MAX (counted as skipped). Above PIRKOO_FILES_LIMIT in all, the file
 * backup stops and the app is told.
 *
 * @package Pirkoo
 */

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- a working table of the job's own, uncached.
// phpcs:disable WordPress.WP.AlternativeFunctions -- files are read in pieces with fopen/fread, which WP_Filesystem doesn't offer.

const PIRKOO_FILES_SMALL = 4194304;     // 4 MB: packed with others.
const PIRKOO_FILES_PACK  = 8388608;     // 8 MB: a pack's size, and a big file's pieces.
const PIRKOO_FILES_MAX   = 536870912;   // 512 MB: bigger files are skipped.
const PIRKOO_FILES_LIMIT = 53687091200; // 50 GB in all.
const PIRKOO_FILES_PREV  = 'pirkoo_backup_prev';

/**
 * What is backed up: name in the backup => absolute path.
 *
 * @return array<string, string>
 */
function pirkoo_files_roots() {
	$roots  = array();
	$config = ABSPATH . 'wp-config.php';
	if ( ! file_exists( $config ) && file_exists( dirname( ABSPATH ) . '/wp-config.php' ) && ! file_exists( dirname( ABSPATH ) . '/wp-settings.php' ) ) {
		$config = dirname( ABSPATH ) . '/wp-config.php';
	}
	if ( is_file( $config ) ) {
		$roots['wp-config.php'] = $config;
	}
	if ( is_file( ABSPATH . '.htaccess' ) ) {
		$roots['.htaccess'] = ABSPATH . '.htaccess';
	}
	$roots['wp-content'] = untrailingslashit( WP_CONTENT_DIR );
	/**
	 * Filters what a file backup covers (name in the backup => absolute path).
	 *
	 * @param array<string, string> $roots The roots.
	 */
	return (array) apply_filters( 'pirkoo_backup_file_roots', $roots );
}

/**
 * The folders left out, by their name in the backup ("*" at the end: any name starting so).
 *
 * @return string[]
 */
function pirkoo_files_skipped_dirs() {
	return array(
		'wp-content/cache',
		'wp-content/et-cache',
		'wp-content/litespeed',
		'wp-content/upgrade',
		'wp-content/upgrade-temp-backup',
		'wp-content/updraft',
		'wp-content/ai1wm-backups',
		'wp-content/backups-dup-lite',
		'wp-content/backups-dup-pro',
		'wp-content/wpvividbackups',
		'wp-content/backwpup-*',
		'wp-content/uploads/backwpup*',
		'wp-content/uploads/cache',
		'wp-content/uploads/wp-file-manager-pro/fm_backup',
	);
}

/**
 * Whether a folder is left out.
 *
 * @param string $name The folder's name in the backup.
 * @return bool
 */
function pirkoo_files_skip_dir( $name ) {
	if ( '.git' === basename( $name ) ) {
		return true;
	}
	foreach ( pirkoo_files_skipped_dirs() as $skip ) {
		if ( '*' === substr( $skip, -1 ) ? 0 === strpos( $name, substr( $skip, 0, -1 ) ) : $name === $skip ) {
			return true;
		}
	}
	return false;
}

/**
 * Compares two names in the walk's order: folder by folder, each level by strcmp.
 *
 * @param string $a A name.
 * @param string $b Another.
 * @return int
 */
function pirkoo_files_cmp( $a, $b ) {
	$x = explode( '/', $a );
	$y = explode( '/', $b );
	$n = min( count( $x ), count( $y ) );
	for ( $i = 0; $i < $n; $i++ ) {
		$c = strcmp( $x[ $i ], $y[ $i ] );
		if ( 0 !== $c ) {
			return $c < 0 ? -1 : 1;
		}
	}
	return count( $x ) <=> count( $y );
}

/**
 * The files after $cursor, in the walk's order: [name, path, size, time].
 *
 * @param array<string, string> $roots  The roots.
 * @param string                $cursor The last name written ('' at the start).
 * @return Generator<int, array{0: string, 1: string, 2: int, 3: int}>
 */
function pirkoo_files_walk( array $roots, $cursor ) {
	uksort( $roots, 'pirkoo_files_cmp' );
	foreach ( $roots as $name => $path ) {
		yield from pirkoo_files_walk_in( (string) $name, $path, $cursor );
	}
}

/**
 * The files of one name (a file or a folder) after $cursor.
 *
 * @param string $name   The name in the backup.
 * @param string $path   Its path.
 * @param string $cursor The last name written.
 * @return Generator<int, array{0: string, 1: string, 2: int, 3: int}>
 */
function pirkoo_files_walk_in( $name, $path, $cursor ) {
	if ( is_link( $path ) ) {
		return;
	}
	if ( is_file( $path ) ) {
		if ( '' === $cursor || pirkoo_files_cmp( $name, $cursor ) > 0 ) {
			yield array( $name, $path, (int) filesize( $path ), (int) filemtime( $path ) );
		}
		return;
	}
	if ( ! is_dir( $path ) || pirkoo_files_skip_dir( $name ) ) {
		return;
	}
	// The folder's files are all before the cursor unless the cursor is inside it or before it.
	if ( '' !== $cursor && 0 !== strpos( $cursor, $name . '/' ) && pirkoo_files_cmp( $name, $cursor ) < 0 ) {
		return;
	}
	$entries = scandir( $path, SCANDIR_SORT_NONE );
	if ( false === $entries ) {
		return;
	}
	usort( $entries, 'strcmp' );
	foreach ( $entries as $entry ) {
		if ( '.' === $entry || '..' === $entry ) {
			continue;
		}
		yield from pirkoo_files_walk_in( $name . '/' . $entry, $path . '/' . $entry, $cursor );
	}
}

/**
 * Drops the working table of the previous backup's manifest.
 *
 * @return void
 */
function pirkoo_files_drop() {
	global $wpdb;
	$table = PIRKOO_FILES_PREV;
	$wpdb->query( "DROP TABLE IF EXISTS `{$table}`" );
}

/**
 * Creates the working table of the previous backup's manifest.
 *
 * @return void
 */
function pirkoo_files_prev_table() {
	global $wpdb;
	$table = PIRKOO_FILES_PREV;
	$wpdb->query( "DROP TABLE IF EXISTS `{$table}`" );
	$wpdb->query( "CREATE TABLE `{$table}` (name_hash CHAR(40) NOT NULL, h CHAR(64) NOT NULL, size BIGINT UNSIGNED NOT NULL, mtime BIGINT NOT NULL, chunks TEXT NOT NULL, PRIMARY KEY (name_hash), KEY h (h))" );
}

/**
 * Loads a manifest part of the previous backup into the working table; false when it's damaged.
 *
 * @param string $plain The part's plain bytes (gzip of JSON lines).
 * @return bool
 */
function pirkoo_files_prev_load( $plain ) {
	global $wpdb;
	$lines = gzdecode( $plain );
	if ( false === $lines ) {
		return false;
	}
	$table = PIRKOO_FILES_PREV;
	foreach ( explode( "\n", $lines ) as $line ) {
		$entry = json_decode( $line, true );
		if ( ! is_array( $entry ) || ! isset( $entry['p'], $entry['s'], $entry['m'], $entry['h'], $entry['c'] ) || ! is_array( $entry['c'] ) ) {
			continue;
		}
		$wpdb->query(
			$wpdb->prepare(
				"REPLACE INTO `{$table}` (name_hash, h, size, mtime, chunks) VALUES (%s, %s, %d, %d, %s)",
				sha1( (string) $entry['p'] ),
				(string) $entry['h'],
				(int) $entry['s'],
				(int) $entry['m'],
				(string) wp_json_encode( $entry['c'] )
			)
		);
	}
	return true;
}

/**
 * A file of the previous backup, by name (same size and time) or by contents.
 *
 * @param string      $name  The name in the backup.
 * @param int         $size  Its size.
 * @param int         $mtime Its time.
 * @param string|null $h     Its contents' HMAC, when known.
 * @return array{h: string, c: array<int, array{0: string, 1: int, 2: int}>}|null
 */
function pirkoo_files_prev_find( $name, $size, $mtime, $h = null ) {
	global $wpdb;
	$table = PIRKOO_FILES_PREV;
	if ( ! pirkoo_restore_has( $table ) ) {
		return null;
	}
	if ( null === $h ) {
		$row = $wpdb->get_row( $wpdb->prepare( "SELECT h, chunks FROM `{$table}` WHERE name_hash = %s AND size = %d AND mtime = %d", sha1( $name ), $size, $mtime ), ARRAY_A );
	} else {
		$row = $wpdb->get_row( $wpdb->prepare( "SELECT h, chunks FROM `{$table}` WHERE h = %s AND size = %d LIMIT 1", $h, $size ), ARRAY_A );
	}
	if ( ! is_array( $row ) ) {
		return null;
	}
	$chunks = json_decode( (string) $row['chunks'], true );
	return is_array( $chunks ) ? array(
		'h' => (string) $row['h'],
		'c' => $chunks,
	) : null;
}

/**
 * Uploads plain bytes as a new blob; its id, or false when it couldn't.
 *
 * @param array<string, mixed> $job   The job (changed: bytes, file_bytes).
 * @param string               $plain The blob's plain bytes.
 * @param string               $key   The store's key.
 * @return string|false
 */
function pirkoo_files_put_blob( array &$job, $plain, $key ) {
	$id = bin2hex( random_bytes( 32 ) );
	if ( ! pirkoo_backup_upload( $job, 'blobs/' . $id, $plain, $key ) ) {
		return false;
	}
	$job['file_bytes'] += strlen( $plain );
	return $id;
}

/**
 * One step of the file backup: from the job's cursor, reads, packs and uploads files for at most
 * PIRKOO_BACKUP_STEP seconds, then uploads the step's manifest part and tells the app which blobs
 * it names. Returns 'more', 'done' or an error to retry.
 *
 * @param array<string, mixed> $job     The job (changed: cursor, part, counts).
 * @param string               $key     The store's key.
 * @param float                $started When the step started.
 * @return string
 */
function pirkoo_files_step( array &$job, $key, $started ) {
	$lines   = array();
	$refs    = array();
	$pack    = '';
	$waiting = array(); // Lines whose files are in $pack, by index in $lines.
	$done    = true;
	foreach ( pirkoo_files_walk( pirkoo_files_roots(), (string) $job['cursor'] ) as $file ) {
		list( $name, $path, $size, $mtime ) = $file;
		if ( microtime( true ) - $started >= PIRKOO_BACKUP_STEP ) {
			$done = false;
			break;
		}
		if ( $size > PIRKOO_FILES_MAX || ! is_readable( $path ) ) {
			++$job['skipped'];
			$job['cursor'] = $name;
			continue;
		}
		if ( $job['seen'] + $size > PIRKOO_FILES_LIMIT ) {
			$job['too_big'] = true;
			break;
		}
		$entry = array(
			'p' => $name,
			's' => $size,
			'm' => $mtime,
		);
		$prev  = pirkoo_files_prev_find( $name, $size, $mtime );
		if ( null === $prev && $size <= PIRKOO_FILES_SMALL ) {
			$data = (string) file_get_contents( $path );
			$h    = hash_hmac( 'sha256', $data, $key );
			$prev = pirkoo_files_prev_find( $name, $size, $mtime, $h );
			if ( null === $prev ) {
				$entry['h']   = $h;
				$entry['c']   = array( array( '', strlen( $pack ), strlen( $data ) ) );
				$pack        .= $data;
				$lines[]      = $entry;
				$waiting[]    = count( $lines ) - 1;
				$job['seen'] += $size;
				++$job['files'];
				$job['cursor'] = $name;
				if ( strlen( $pack ) >= PIRKOO_FILES_PACK && ! pirkoo_files_flush( $job, $pack, $waiting, $lines, $refs, $key ) ) {
					return 'An upload failed.';
				}
				continue;
			}
		} elseif ( null === $prev ) {
			$h    = (string) hash_hmac_file( 'sha256', $path, $key );
			$prev = pirkoo_files_prev_find( $name, $size, $mtime, $h );
			if ( null === $prev ) {
				$chunks = pirkoo_files_put_big( $job, $path, $key, $started );
				if ( is_string( $chunks ) ) {
					return $chunks;
				}
				if ( null === $chunks ) {
					$done = false; // Out of time half-way: the next step goes on with this file.
					break;
				}
				$prev = array(
					'h' => $h,
					'c' => $chunks,
				);
			}
		}
		$entry['h'] = $prev['h'];
		$entry['c'] = $prev['c'];
		foreach ( $prev['c'] as $chunk ) {
			$refs[ (string) $chunk[0] ] = true;
		}
		$lines[]       = $entry;
		$job['seen']  += $size;
		$job['cursor'] = $name;
		++$job['files'];
	}
	if ( ! pirkoo_files_flush( $job, $pack, $waiting, $lines, $refs, $key ) ) {
		return 'An upload failed.';
	}
	if ( array() !== $lines ) {
		$json = '';
		foreach ( $lines as $line ) {
			$json .= wp_json_encode( $line ) . "\n";
		}
		if ( ! pirkoo_backup_upload( $job, 'files/manifest.' . $job['manifest'] . '.json.gz', $json, $key ) ) {
			return 'An upload failed.';
		}
		++$job['manifest'];
	}
	foreach ( array_chunk( array_keys( $refs ), 2000 ) as $batch ) {
		list( $status ) = pirkoo_backup_post(
			'/api/stores/backup/refs',
			array(
				'backup' => $job['id'],
				'blobs'  => $batch,
			)
		);
		if ( 200 !== $status ) {
			return 'The app couldn\'t be reached.';
		}
	}
	return $done || ! empty( $job['too_big'] ) ? 'done' : 'more';
}

/**
 * Uploads the pack (the small files read so far) as a blob, and points their lines at it.
 *
 * @param array<string, mixed>             $job     The job.
 * @param string                           $pack    The pack (emptied).
 * @param int[]                            $waiting The lines in the pack (emptied).
 * @param array<int, array<string, mixed>> $lines   The step's manifest lines.
 * @param array<string, bool>              $refs    The blobs the lines name.
 * @param string                           $key     The store's key.
 * @return bool
 */
function pirkoo_files_flush( array &$job, &$pack, array &$waiting, array &$lines, array &$refs, $key ) {
	if ( '' === $pack ) {
		return true;
	}
	$id = pirkoo_files_put_blob( $job, $pack, $key );
	if ( false === $id ) {
		return false;
	}
	foreach ( $waiting as $i ) {
		$lines[ $i ]['c'][0][0] = $id;
	}
	$refs[ $id ] = true;
	$pack        = '';
	$waiting     = array();
	return true;
}

/**
 * Uploads a big file in pieces of PIRKOO_FILES_PACK, resuming where an earlier step stopped
 * ($job['big']). Returns its chunks; null when the step ran out of time (the job keeps where it
 * is); an error when an upload failed.
 *
 * @param array<string, mixed> $job     The job (changed: big).
 * @param string               $path    The file.
 * @param string               $key     The store's key.
 * @param float                $started When the step started.
 * @return array<int, array{0: string, 1: int, 2: int}>|string|null
 */
function pirkoo_files_put_big( array &$job, $path, $key, $started ) {
	$fresh = array(
		'path'   => $path,
		'offset' => 0,
		'chunks' => array(),
	);

	$big    = isset( $job['big'] ) && is_array( $job['big'] ) && $job['big']['path'] === $path ? $job['big'] : $fresh;
	$handle = fopen( $path, 'rb' );
	if ( false === $handle ) {
		return 'A file couldn\'t be read.';
	}
	fseek( $handle, (int) $big['offset'] );
	while ( ! feof( $handle ) ) {
		if ( microtime( true ) - $started >= PIRKOO_BACKUP_STEP ) {
			fclose( $handle );
			$job['big'] = $big;
			return null;
		}
		$data = (string) fread( $handle, PIRKOO_FILES_PACK );
		if ( '' === $data ) {
			break;
		}
		$id = pirkoo_files_put_blob( $job, $data, $key );
		if ( false === $id ) {
			fclose( $handle );
			return 'An upload failed.';
		}
		$big['chunks'][] = array( $id, 0, strlen( $data ) );
		$big['offset']  += strlen( $data );
	}
	fclose( $handle );
	$job['big'] = null;
	return $big['chunks'];
}

/**
 * Loads the previous backup's manifest parts the app listed, for at most PIRKOO_BACKUP_STEP
 * seconds. Returns 'more', 'done' or an error to retry.
 *
 * @param array<string, mixed>            $job      The job (changed: prev).
 * @param array<int, array<string,mixed>> $previous The parts: name and download URL.
 * @param string                          $key      The store's key.
 * @param float                           $started  When the step started.
 * @return string
 */
function pirkoo_files_prev_step( array &$job, array $previous, $key, $started ) {
	if ( array() === $job['prev'] ) {
		pirkoo_files_prev_table();
	}
	foreach ( $previous as $object ) {
		if ( ! isset( $object['name'], $object['url'] ) || ! is_string( $object['name'] ) || ! is_string( $object['url'] ) || in_array( $object['name'], $job['prev'], true ) ) {
			continue;
		}
		if ( microtime( true ) - $started >= PIRKOO_BACKUP_STEP ) {
			return 'more';
		}
		if ( 0 !== strpos( $object['url'], 'https://' ) || ! preg_match( '/^files\/manifest\.\d+\.json\.gz$/', $object['name'] ) ) {
			continue;
		}
		$response = wp_remote_get( $object['url'], array( 'timeout' => 120 ) );
		if ( is_wp_error( $response ) || 200 !== (int) wp_remote_retrieve_response_code( $response ) ) {
			return 'A download failed.';
		}
		$plain = pirkoo_restore_decrypt( (string) wp_remote_retrieve_body( $response ), $key, $object['name'] );
		if ( false !== $plain ) {
			pirkoo_files_prev_load( $plain ); // A damaged part only means its files are uploaded again.
		}
		$job['prev'][] = $object['name'];
	}
	return 'done';
}
