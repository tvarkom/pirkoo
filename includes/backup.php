<?php
/**
 * Store backups (PIRKOO-162, spec PIRKOO-173): the database, backed up from the store in short
 * Action Scheduler steps, encrypted with the store's key and uploaded straight to Pirkoo's storage
 * through pre-signed URLs the app hands out. The app starts a job with the signed /backup route;
 * each step asks the app for the store's key (never kept on the store), dumps tables for at most
 * PIRKOO_BACKUP_STEP seconds, uploads what it dumped and schedules the next step.
 *
 * Objects: db/<table>.<n>.sql.gz, the table's CREATE TABLE in its first part, then INSERTs of up
 * to PIRKOO_BACKUP_BATCH rows in primary-key order. Left out: transients, WooCommerce sessions,
 * Action Scheduler logs (their tables' structure is kept) and Pirkoo's own settings (the
 * connection secret). Then, when the app asks for them, the files (includes/backup-files.php).
 *
 * Encryption (the app's internal/backup Frame format): "PKB1", then frames of at most 1 MiB, each
 * the 4-byte big-endian length of its ciphertext, a 24-byte nonce and the XChaCha20-Poly1305
 * ciphertext, with "<name>:<frame number>" (and ":last" on the last frame) as additional data.
 *
 * @package Pirkoo
 */

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.DB.DirectDatabaseQuery -- a backup reads every table of the site as it is, uncached.

const PIRKOO_BACKUP_JOB   = 'pirkoo_backup_job';
const PIRKOO_BACKUP_HOOK  = 'pirkoo_backup_step';
const PIRKOO_BACKUP_STEP  = 15;
const PIRKOO_BACKUP_BATCH = 1000;
const PIRKOO_BACKUP_CHUNK = 8388608; // 8 MB of SQL before an upload.
const PIRKOO_BACKUP_FRAME = 1048576;

add_action( PIRKOO_BACKUP_HOOK, 'pirkoo_backup_step' );

/**
 * REST: POST /pirkoo/v1/backup {"action": "start", "backup_id"}, signed: schedules the job; the
 * restore actions go to pirkoo_restore_action().
 *
 * @param WP_REST_Request $request The request.
 * @return WP_REST_Response|WP_Error
 */
function pirkoo_rest_backup( WP_REST_Request $request ) {
	$params = $request->get_json_params();
	$id     = is_array( $params ) && isset( $params['backup_id'] ) && is_int( $params['backup_id'] ) ? $params['backup_id'] : 0;
	$action = is_array( $params ) && isset( $params['action'] ) && is_string( $params['action'] ) ? $params['action'] : '';
	$verbs  = array( 'start', 'restore_prepare', 'restore_apply', 'restore_cancel' );
	if ( ! is_array( $params ) || ! in_array( $action, $verbs, true ) || ( 'start' === $action && $id <= 0 ) ) {
		return new WP_Error( 'pirkoo_invalid_backup', 'Unknown backup request.', array( 'status' => 400 ) );
	}
	if ( ! function_exists( 'as_enqueue_async_action' ) ) {
		return new WP_Error( 'pirkoo_no_scheduler', 'Backups need WooCommerce (Action Scheduler).', array( 'status' => 400 ) );
	}
	if ( ! function_exists( 'sodium_crypto_aead_xchacha20poly1305_ietf_encrypt' ) || ! function_exists( 'gzencode' ) ) {
		return new WP_Error( 'pirkoo_no_crypto', 'Backups need PHP\'s sodium and zlib.', array( 'status' => 400 ) );
	}
	if ( 'start' !== $action ) {
		return pirkoo_restore_action( $params );
	}
	pirkoo_backup_start( $id );
	return new WP_REST_Response( array( 'started' => true ), 200 );
}

/**
 * Starts job id: a new one replaces any other (the app runs one at a time).
 *
 * @param int $id The app's backup id.
 * @return void
 */
function pirkoo_backup_start( $id ) {
	global $wpdb;
	$tables = $wpdb->get_col( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $wpdb->prefix ) . '%' ) );
	update_option(
		PIRKOO_BACKUP_JOB,
		array(
			'id'     => (int) $id,
			'tables' => array_values( array_map( 'strval', $tables ) ),
			'table'  => 0,
			'after'  => null, // The last primary key dumped of the current table (or the offset).
			'part'   => 0,
			'rows'   => 0,
			'bytes'  => 0,
			'fails'  => 0,
		),
		false
	);
	as_enqueue_async_action( PIRKOO_BACKUP_HOOK, array( (int) $id ), 'pirkoo' );
}

/**
 * Sends a signed request to the app and returns its status and answer.
 *
 * @param string               $path The app's path, e.g. /api/stores/backup/job.
 * @param array<string, mixed> $data The request.
 * @return array{0: int, 1: array<string, mixed>}
 */
function pirkoo_backup_post( $path, array $data ) {
	$secret = pirkoo_settings()['secret'];
	if ( '' === $secret ) {
		return array( 0, array() );
	}
	$data['store'] = pirkoo_store_origin();
	$data['nonce'] = pirkoo_random_token();
	$body          = (string) wp_json_encode( $data );
	$response      = wp_remote_post(
		PIRKOO_APP_URL . $path,
		array(
			'timeout' => 30,
			'headers' => array_merge( array( 'Content-Type' => 'application/json' ), pirkoo_signature_headers( $secret, 'POST', $path, $body ) ),
			'body'    => $body,
		)
	);
	if ( is_wp_error( $response ) ) {
		return array( 0, array() );
	}
	$answer = json_decode( wp_remote_retrieve_body( $response ), true );
	return array( (int) wp_remote_retrieve_response_code( $response ), is_array( $answer ) ? $answer : array() );
}

/**
 * Whether a table's rows are left out of the backup (its structure is kept).
 *
 * @param string $table The table, with the site's prefix.
 * @return bool
 */
function pirkoo_backup_skips_rows( $table ) {
	global $wpdb;
	return in_array( $table, array( $wpdb->prefix . 'woocommerce_sessions', $wpdb->prefix . 'actionscheduler_logs' ), true );
}

/**
 * The table's single-column primary key, or '' (then rows are read by offset).
 *
 * @param string $table The table.
 * @return string
 */
function pirkoo_backup_key( $table ) {
	global $wpdb;
	// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- a table name from SHOW TABLES.
	$keys = $wpdb->get_results( "SHOW KEYS FROM `{$table}` WHERE Key_name = 'PRIMARY'", ARRAY_A );
	return is_array( $keys ) && 1 === count( $keys ) ? (string) $keys[0]['Column_name'] : '';
}

/**
 * A value as SQL.
 *
 * @param mixed $value The value, as $wpdb reads it.
 * @return string
 */
function pirkoo_backup_value( $value ) {
	global $wpdb;
	if ( null === $value ) {
		return 'NULL';
	}
	return "'" . $wpdb->remove_placeholder_escape( esc_sql( (string) $value ) ) . "'";
}

/**
 * Dumps the next rows of the job's current table into $sql; returns whether the table is done.
 *
 * @param array<string, mixed> $job The job (changed: after, rows).
 * @param string               $sql The SQL so far (appended to).
 * @return bool
 */
function pirkoo_backup_rows( array &$job, &$sql ) {
	global $wpdb;
	$table = $job['tables'][ $job['table'] ];
	if ( null === $job['after'] ) {
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- a table name from SHOW TABLES.
		$create = $wpdb->get_row( "SHOW CREATE TABLE `{$table}`", ARRAY_N );
		$sql   .= "DROP TABLE IF EXISTS `{$table}`;\n" . ( is_array( $create ) ? $create[1] : '' ) . ";\n";
		if ( pirkoo_backup_skips_rows( $table ) ) {
			return true;
		}
	}
	$key   = pirkoo_backup_key( $table );
	$where = '';
	if ( $wpdb->options === $table ) {
		$where = $wpdb->prepare( 'option_name NOT LIKE %s AND option_name NOT LIKE %s AND option_name <> %s', $wpdb->esc_like( '_transient_' ) . '%', $wpdb->esc_like( '_site_transient_' ) . '%', PIRKOO_OPTION );
	}
	if ( '' !== $key ) {
		if ( null !== $job['after'] ) {
			$where = ( '' !== $where ? $where . ' AND ' : '' ) . $wpdb->prepare( "`{$key}` > %s", (string) $job['after'] ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		}
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared -- names from SHOW, values prepared above.
		$rows = $wpdb->get_results( "SELECT * FROM `{$table}`" . ( '' !== $where ? " WHERE {$where}" : '' ) . " ORDER BY `{$key}` LIMIT " . PIRKOO_BACKUP_BATCH, ARRAY_A );
	} else {
		$offset = null === $job['after'] ? 0 : (int) $job['after'];
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared -- names from SHOW, values prepared above.
		$rows = $wpdb->get_results( "SELECT * FROM `{$table}`" . ( '' !== $where ? " WHERE {$where}" : '' ) . ' LIMIT ' . $offset . ', ' . PIRKOO_BACKUP_BATCH, ARRAY_A );
	}
	if ( ! is_array( $rows ) || array() === $rows ) {
		return true;
	}
	$columns = '`' . implode( '`, `', array_keys( $rows[0] ) ) . '`';
	$values  = array();
	foreach ( $rows as $row ) {
		$values[] = '(' . implode( ', ', array_map( 'pirkoo_backup_value', array_values( $row ) ) ) . ')';
	}
	$sql         .= "INSERT INTO `{$table}` ({$columns}) VALUES\n" . implode( ",\n", $values ) . ";\n";
	$job['rows'] += count( $rows );
	if ( '' !== $key ) {
		$last         = end( $rows );
		$job['after'] = (string) $last[ $key ];
	} else {
		$job['after'] = ( null === $job['after'] ? 0 : (int) $job['after'] ) + count( $rows );
	}
	return count( $rows ) < PIRKOO_BACKUP_BATCH;
}

/**
 * The object name's plain bytes, encrypted with key in the frame format.
 *
 * @param string $plain The plain bytes.
 * @param string $key   The store's 32-byte key.
 * @param string $name  The object's name in the backup.
 * @return string
 */
function pirkoo_backup_encrypt( $plain, $key, $name ) {
	$out    = 'PKB1';
	$length = strlen( $plain );
	$n      = 0;
	$at     = 0;
	do {
		$size   = min( PIRKOO_BACKUP_FRAME, $length - $at );
		$last   = $at + $size >= $length;
		$nonce  = random_bytes( 24 );
		$cipher = sodium_crypto_aead_xchacha20poly1305_ietf_encrypt( (string) substr( $plain, $at, $size ), $name . ':' . $n . ( $last ? ':last' : '' ), $nonce, $key );
		$out   .= pack( 'N', strlen( $cipher ) ) . $nonce . $cipher;
		$at    += $size;
		++$n;
	} while ( ! $last );
	return $out;
}

/**
 * Compresses, encrypts and uploads one object of the job; false when it couldn't.
 *
 * @param array<string, mixed> $job   The job (changed: bytes).
 * @param string               $name  The object's name, e.g. db/wp_posts.3.sql.gz.
 * @param string               $plain The object's SQL.
 * @param string               $key   The store's key.
 * @return bool
 */
function pirkoo_backup_upload( array &$job, $name, $plain, $key ) {
	$body = pirkoo_backup_encrypt( (string) gzencode( $plain, 6 ), $key, $name );

	list( $status, $answer ) = pirkoo_backup_post(
		'/api/stores/backup/upload',
		array(
			'backup' => $job['id'],
			'name'   => $name,
		)
	);
	if ( 200 !== $status || ! isset( $answer['url'] ) || ! is_string( $answer['url'] ) || 0 !== strpos( $answer['url'], 'https://' ) ) {
		return false;
	}
	$response = wp_remote_request(
		$answer['url'],
		array(
			'method'  => 'PUT',
			'timeout' => 120,
			'body'    => $body,
			'headers' => array( 'Content-Type' => 'application/octet-stream' ),
		)
	);
	if ( is_wp_error( $response ) || 200 !== (int) wp_remote_retrieve_response_code( $response ) ) {
		return false;
	}

	list( $status ) = pirkoo_backup_post(
		'/api/stores/backup/uploaded',
		array(
			'backup' => $job['id'],
			'name'   => $name,
			'size'   => strlen( $body ),
			'sha256' => hash( 'sha256', $body ),
		)
	);

	$job['bytes'] += strlen( $body );
	return 200 === $status;
}

/**
 * Ends the job: tells the app how it went and forgets it.
 *
 * @param array<string, mixed> $job   The job.
 * @param bool                 $ok    Whether it worked.
 * @param string               $error Why not.
 * @return void
 */
function pirkoo_backup_end( array $job, $ok, $error = '' ) {
	delete_option( PIRKOO_BACKUP_JOB );
	pirkoo_files_drop();
	$summary = array(
		'tables' => count( $job['tables'] ),
		'rows'   => $job['rows'],
		'bytes'  => $job['bytes'],
	);
	if ( isset( $job['phase'] ) && 'files' === $job['phase'] ) {
		$summary['files']      = $job['files'];
		$summary['file_bytes'] = $job['file_bytes'];
		$summary['skipped']    = $job['skipped'];
		$summary['too_big']    = $job['too_big'];
	}
	pirkoo_backup_post(
		'/api/stores/backup/done',
		array(
			'backup'  => $job['id'],
			'ok'      => $ok,
			'error'   => $error,
			'summary' => $summary,
		)
	);
}

/**
 * One step of the file phase: loads the previous manifest first, then backs files up; ends the
 * job when every file is written.
 *
 * @param array<string, mixed> $job     The job.
 * @param array<string, mixed> $answer  The app's answer to /job.
 * @param string               $key     The store's key.
 * @param float                $started When the step started.
 * @return void
 */
function pirkoo_backup_files_step( array $job, array $answer, $key, $started ) {
	$saved = $job;
	if ( empty( $job['prev_ready'] ) ) {
		$previous = isset( $answer['previous'] ) && is_array( $answer['previous'] ) ? $answer['previous'] : array();
		$result   = pirkoo_files_prev_step( $job, $previous, $key, $started );
		if ( 'more' !== $result && 'done' !== $result ) {
			pirkoo_backup_retry( $saved, $result );
			return;
		}
		$job['prev_ready'] = 'done' === $result;
	}
	$result = $job['prev_ready'] ? pirkoo_files_step( $job, $key, $started ) : 'more';
	if ( 'more' !== $result && 'done' !== $result ) {
		pirkoo_backup_retry( $saved, $result );
		return;
	}
	$job['fails'] = 0;
	if ( 'done' === $result ) {
		pirkoo_backup_end( $job, true );
		return;
	}
	update_option( PIRKOO_BACKUP_JOB, $job, false );
	as_enqueue_async_action( PIRKOO_BACKUP_HOOK, array( (int) $job['id'] ), 'pirkoo' );
}

/**
 * One step of job id (Action Scheduler): dumps and uploads for at most PIRKOO_BACKUP_STEP seconds.
 *
 * @param int $id The app's backup id.
 * @return void
 */
function pirkoo_backup_step( $id ) {
	$job = get_option( PIRKOO_BACKUP_JOB );
	if ( ! is_array( $job ) || (int) $job['id'] !== (int) $id ) {
		return; // Replaced by a newer job, or ended.
	}
	$files = isset( $job['phase'] ) && 'files' === $job['phase'];
	$ask   = array( 'backup' => $job['id'] );
	if ( $files && empty( $job['prev_ready'] ) ) {
		$ask['previous'] = true; // The previous backup's manifest parts.
	}
	list( $status, $answer ) = pirkoo_backup_post( '/api/stores/backup/job', $ask );
	if ( 409 === $status || 404 === $status ) {
		delete_option( PIRKOO_BACKUP_JOB ); // The app ended it.
		pirkoo_files_drop();
		return;
	}
	$key = 200 === $status && isset( $answer['key'] ) && is_string( $answer['key'] ) ? base64_decode( $answer['key'], true ) : false; // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- the key.
	if ( false === $key || 32 !== strlen( $key ) ) {
		pirkoo_backup_retry( $job, 'The app couldn\'t be reached.' );
		return;
	}
	$started = microtime( true );
	if ( $files ) {
		pirkoo_backup_files_step( $job, $answer, $key, $started );
		sodium_memzero( $key );
		return;
	}
	$sql     = '';
	$saved   = $job; // Where this step started: a failed upload starts again from here.
	$tables  = count( $job['tables'] );
	while ( $job['table'] < $tables && microtime( true ) - $started < PIRKOO_BACKUP_STEP ) {
		$done = pirkoo_backup_rows( $job, $sql );
		if ( $done ) {
			$name = 'db/' . $job['tables'][ $job['table'] ] . '.' . $job['part'] . '.sql.gz';
			if ( ! pirkoo_backup_upload( $job, $name, $sql, $key ) ) {
				pirkoo_backup_retry( $saved, 'An upload failed.' );
				return;
			}
			$sql = '';
			++$job['table'];
			$job['after'] = null;
			$job['part']  = 0;
		} elseif ( strlen( $sql ) >= PIRKOO_BACKUP_CHUNK ) {
			break;
		}
	}
	if ( '' !== $sql ) {
		$name = 'db/' . $job['tables'][ $job['table'] ] . '.' . $job['part'] . '.sql.gz';
		if ( ! pirkoo_backup_upload( $job, $name, $sql, $key ) ) {
			pirkoo_backup_retry( $saved, 'An upload failed.' );
			return;
		}
		++$job['part'];
	}
	sodium_memzero( $key );
	$job['fails'] = 0;
	if ( $job['table'] >= count( $job['tables'] ) && ! empty( $answer['files'] ) ) {
		// The database is done; the files next, when the app asks for them.
		$job = array_merge(
			$job,
			array(
				'phase'      => 'files',
				'prev'       => array(),
				'prev_ready' => false,
				'cursor'     => '',
				'manifest'   => 0,
				'files'      => 0,
				'skipped'    => 0,
				'seen'       => 0,
				'file_bytes' => 0,
				'too_big'    => false,
				'big'        => null,
			)
		);
	} elseif ( $job['table'] >= count( $job['tables'] ) ) {
		pirkoo_backup_end( $job, true );
		return;
	}
	update_option( PIRKOO_BACKUP_JOB, $job, false );
	as_enqueue_async_action( PIRKOO_BACKUP_HOOK, array( (int) $job['id'] ), 'pirkoo' );
}

/**
 * Runs the step again in a minute, at most 5 times in a row; then the job fails.
 *
 * @param array<string, mixed> $job    The job as it was at the start of the step.
 * @param string               $reason Why the step failed.
 * @return void
 */
function pirkoo_backup_retry( array $job, $reason ) {
	++$job['fails'];
	if ( $job['fails'] > 5 ) {
		pirkoo_backup_end( $job, false, $reason );
		return;
	}
	update_option( PIRKOO_BACKUP_JOB, $job, false );
	as_schedule_single_action( time() + 60, PIRKOO_BACKUP_HOOK, array( (int) $job['id'] ), 'pirkoo' );
}
