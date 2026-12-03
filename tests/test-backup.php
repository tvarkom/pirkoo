<?php
/**
 * Store backups (includes/backup.php): the job, the dump and its encryption.
 *
 * @package Pirkoo
 */

/**
 * Backups.
 */
class Pirkoo_Backup_Test extends Pirkoo_Test_Case {

	const SECRET = 'backup-secret-0123456789-0123456789-abcd';

	/**
	 * The store's key, as the fake app hands it out.
	 *
	 * @var string
	 */
	private $key;

	/**
	 * Objects uploaded to the fake bucket, by name.
	 *
	 * @var array<string, string>
	 */
	private $bucket = array();

	/**
	 * What the fake app was told: uploaded objects and the end.
	 *
	 * @var array<int, array<string, mixed>>
	 */
	private $told = array();

	/**
	 * The fake app's status for /api/stores/backup/job.
	 *
	 * @var int
	 */
	private $job_status = 200;

	/**
	 * Whether the fake app asks for files, and the previous backup's manifest parts it offers.
	 *
	 * @var bool
	 */
	private $files = false;

	/**
	 * The previous backup's objects the fake app offers, by name.
	 *
	 * @var array<string, string>
	 */
	private $previous = array();

	/**
	 * A folder of files to back up.
	 *
	 * @var string
	 */
	private $dir = '';

	public function set_up() {
		parent::set_up();
		$this->connect_store( self::SECRET );
		$this->key    = random_bytes( 32 );
		$this->bucket = array();
		$this->told   = array();
		add_filter( 'pre_http_request', array( $this, 'fake_backup_app' ), 0, 3 );
	}

	public function tear_down() {
		remove_filter( 'pre_http_request', array( $this, 'fake_backup_app' ), 0 );
		remove_all_filters( 'pirkoo_backup_file_roots' );
		if ( '' !== $this->dir ) {
			$this->remove_dir( $this->dir );
		}
		delete_option( PIRKOO_BACKUP_JOB );
		parent::tear_down();
	}

	/**
	 * The app's backup API and the bucket.
	 *
	 * @param false|array|WP_Error $pre  Short-circuit value.
	 * @param array                $args Request arguments.
	 * @param string               $url  Request URL.
	 * @return false|array
	 */
	public function fake_backup_app( $pre, $args, $url ) {
		$path   = (string) wp_parse_url( $url, PHP_URL_PATH );
		$answer = null;
		$status = 200;
		if ( 0 === strpos( $path, '/prev/' ) ) {
			$answer = $this->previous[ substr( $path, strlen( '/prev/' ) ) ];
		} elseif ( 0 === strpos( $path, '/bucket/' ) ) {
			$this->bucket[ substr( $path, strlen( '/bucket/' ) ) ] = $args['body'];
			$answer = '';
		} elseif ( 0 === strpos( $path, '/api/stores/backup/' ) ) {
			$body = json_decode( $args['body'], true );
			switch ( substr( $path, strlen( '/api/stores/backup/' ) ) ) {
				case 'job':
					$status = $this->job_status;
					$answer = array(
						'key'   => base64_encode( $this->key ), // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode
						'files' => $this->files,
					);
					if ( ! empty( $body['previous'] ) ) {
						$answer['previous'] = array();
						foreach ( array_keys( $this->previous ) as $name ) {
							$answer['previous'][] = array(
								'name' => $name,
								'url'  => PIRKOO_APP_URL . '/prev/' . $name,
							);
						}
					}
					break;
				case 'upload':
					$answer = array( 'url' => PIRKOO_APP_URL . '/bucket/' . $body['name'] . '?X-Amz-Signature=x' );
					break;
				default:
					$this->told[] = $body + array( 'call' => basename( $path ) );
					$answer       = array( 'ok' => true );
			}
		} else {
			return $pre;
		}
		return array(
			'headers'  => array(),
			'body'     => is_array( $answer ) ? wp_json_encode( $answer ) : $answer,
			'response' => array(
				'code'    => $status,
				'message' => '',
			),
			'cookies'  => array(),
			'filename' => null,
		);
	}

	/**
	 * An object's plain bytes, read as the app does (internal/backup Decrypt).
	 *
	 * @param string $data The encrypted object.
	 * @param string $name Its name.
	 * @return string
	 */
	private function decrypt( $data, $name ) {
		$this->assertSame( 'PKB1', substr( $data, 0, 4 ) );
		$at    = 4;
		$plain = '';
		for ( $n = 0; ; $n++ ) {
			$size   = unpack( 'N', substr( $data, $at, 4 ) )[1];
			$nonce  = substr( $data, $at + 4, 24 );
			$cipher = substr( $data, $at + 28, $size );
			$at    += 28 + $size;
			$frame  = sodium_crypto_aead_xchacha20poly1305_ietf_decrypt( $cipher, $name . ':' . $n, $nonce, $this->key );
			$last   = false;
			if ( false === $frame ) {
				$frame = sodium_crypto_aead_xchacha20poly1305_ietf_decrypt( $cipher, $name . ':' . $n . ':last', $nonce, $this->key );
				$last  = true;
			}
			$this->assertNotFalse( $frame, "frame $n of $name" );
			$plain .= $frame;
			if ( $last ) {
				$this->assertSame( strlen( $data ), $at, 'nothing after the last frame' );
				return $plain;
			}
		}
	}

	public function test_frames_match_the_apps_format() {
		$plain  = random_bytes( PIRKOO_BACKUP_FRAME + 10 );
		$object = pirkoo_backup_encrypt( $plain, $this->key, 'db/x.0.sql.gz' );
		$this->assertSame( $plain, $this->decrypt( $object, 'db/x.0.sql.gz' ) );
		$this->assertSame( '', $this->decrypt( pirkoo_backup_encrypt( '', $this->key, 'e' ), 'e' ) );
		$this->assertFalse( sodium_crypto_aead_xchacha20poly1305_ietf_decrypt( substr( $object, 32, unpack( 'N', substr( $object, 4, 4 ) )[1] ), 'other:0', substr( $object, 8, 24 ), $this->key ) );
	}

	public function test_only_a_signed_request_starts_a_backup() {
		$body = (string) wp_json_encode(
			array(
				'action'    => 'start',
				'backup_id' => 9,
			)
		);
		$this->assertSame( 401, $this->rest_post( '/pirkoo/v1/backup', $body )->get_status() );
		$this->assertFalse( get_option( PIRKOO_BACKUP_JOB ) );
		$response = $this->rest_post( '/pirkoo/v1/backup', $body, self::SECRET );
		$this->assertSame( 200, $response->get_status() );
		$this->assertTrue( $response->get_data()['started'] );
		$this->assertSame( 9, get_option( PIRKOO_BACKUP_JOB )['id'] );
	}

	public function test_a_backup_dumps_every_table_without_secrets_and_ends() {
		global $wpdb;
		set_transient( 'pirkoo_test_cache', 'throwaway' );
		update_option( 'pirkoo_test_kept', "it's 100% kept" );
		$post = self::factory()->post->create( array( 'post_title' => 'Backed up' ) );
		pirkoo_backup_start( 7 );
		for ( $i = 0; $i < 200; $i++ ) {
			if ( false === get_option( PIRKOO_BACKUP_JOB ) ) {
				break;
			}
			pirkoo_backup_step( 7 );
		}
		$this->assertFalse( get_option( PIRKOO_BACKUP_JOB ), 'the job ended' );
		$end = end( $this->told );
		$this->assertSame( 'done', $end['call'] );
		$this->assertTrue( $end['ok'] );
		$uploaded = array_filter(
			$this->told,
			function ( $t ) {
				return 'uploaded' === $t['call'];
			}
		);
		$this->assertCount( count( $this->bucket ), $uploaded );

		$options = gzdecode( $this->decrypt( $this->bucket[ 'db/' . $wpdb->options . '.0.sql.gz' ], 'db/' . $wpdb->options . '.0.sql.gz' ) );
		$this->assertStringContainsString( 'CREATE TABLE', $options );
		$this->assertStringContainsString( "'siteurl'", $options );
		$this->assertStringContainsString( "it\\'s 100% kept", $options );
		$this->assertStringNotContainsString( 'pirkoo_test_cache', $options );
		$this->assertStringNotContainsString( self::SECRET, $options );
		$posts = gzdecode( $this->decrypt( $this->bucket[ 'db/' . $wpdb->posts . '.0.sql.gz' ], 'db/' . $wpdb->posts . '.0.sql.gz' ) );
		$this->assertStringContainsString( 'Backed up', $posts );
		$this->assertGreaterThan( 0, $post );
	}

	public function test_the_app_ending_a_backup_stops_it() {
		pirkoo_backup_start( 8 );
		$this->job_status = 409;
		pirkoo_backup_step( 8 );
		$this->assertFalse( get_option( PIRKOO_BACKUP_JOB ) );
		$this->assertSame( array(), $this->bucket );
	}

	/**
	 * Removes a folder and what's in it.
	 *
	 * @param string $dir The folder.
	 * @return void
	 */
	private function remove_dir( $dir ) {
		foreach ( (array) scandir( $dir ) as $entry ) {
			if ( '.' === $entry || '..' === $entry ) {
				continue;
			}
			$path = $dir . '/' . $entry;
			if ( is_dir( $path ) && ! is_link( $path ) ) {
				$this->remove_dir( $path );
			} else {
				unlink( $path ); // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink
			}
		}
		rmdir( $dir ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir
	}

	/**
	 * Runs backup id to its end.
	 *
	 * @param int $id The backup.
	 * @return void
	 */
	private function run_backup( $id ) {
		pirkoo_backup_start( $id );
		for ( $i = 0; $i < 300; $i++ ) {
			if ( false === get_option( PIRKOO_BACKUP_JOB ) ) {
				break;
			}
			pirkoo_backup_step( $id );
		}
		$this->assertFalse( get_option( PIRKOO_BACKUP_JOB ), 'the job ended' );
	}

	/**
	 * The manifest of the bucket's backup: its lines by path.
	 *
	 * @return array<string, array<string, mixed>>
	 */
	private function manifest() {
		$files = array();
		foreach ( $this->bucket as $name => $body ) {
			if ( 0 !== strpos( $name, 'files/manifest.' ) ) {
				continue;
			}
			foreach ( explode( "\n", trim( gzdecode( $this->decrypt( $body, $name ) ) ) ) as $line ) {
				$entry                = json_decode( $line, true );
				$files[ $entry['p'] ] = $entry;
			}
		}
		return $files;
	}

	/**
	 * A file's contents as the backup has them, from its blobs.
	 *
	 * @param array<string, mixed>  $entry Its manifest line.
	 * @param array<string, string> $blobs The blobs, by object name.
	 * @return string
	 */
	private function contents( array $entry, array $blobs ) {
		$out = '';
		foreach ( $entry['c'] as $chunk ) {
			$name = 'blobs/' . $chunk[0];
			$this->assertArrayHasKey( $name, $blobs );
			$out .= substr( gzdecode( $this->decrypt( $blobs[ $name ], $name ) ), $chunk[1], $chunk[2] );
		}
		return $out;
	}

	public function test_files_are_backed_up_once_and_a_night_uploads_only_what_changed() {
		$this->dir = get_temp_dir() . 'pirkoo-files-' . wp_generate_password( 8, false );
		mkdir( $this->dir . '/uploads/2026', 0777, true ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir
		mkdir( $this->dir . '/cache' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir
		$big = random_bytes( PIRKOO_FILES_PACK ) . random_bytes( 1000 );
		file_put_contents( $this->dir . '/a.txt', 'first' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
		file_put_contents( $this->dir . '/uploads/2026/photo.jpg', 'jpeg bytes' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
		file_put_contents( $this->dir . '/uploads/2026/copy.jpg', 'jpeg bytes' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
		file_put_contents( $this->dir . '/big.bin', $big ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
		file_put_contents( $this->dir . '/cache/page.html', 'cached' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
		add_filter(
			'pirkoo_backup_file_roots',
			function () {
				return array( 'wp-content' => $this->dir );
			}
		);
		$this->files = true;

		$this->run_backup( 11 );
		$end = end( $this->told );
		$this->assertTrue( $end['ok'] );
		$this->assertSame( 4, $end['summary']['files'] );
		$files = $this->manifest();
		$this->assertSame( array( 'wp-content/a.txt', 'wp-content/big.bin', 'wp-content/uploads/2026/copy.jpg', 'wp-content/uploads/2026/photo.jpg' ), array_keys( $files ), 'in the walk\'s order, without the cache' );
		$blobs = array_filter(
			$this->bucket,
			function ( $name ) {
				return 0 === strpos( $name, 'blobs/' );
			},
			ARRAY_FILTER_USE_KEY
		);
		$this->assertSame( 'first', $this->contents( $files['wp-content/a.txt'], $blobs ) );
		$this->assertSame( $big, $this->contents( $files['wp-content/big.bin'], $blobs ) );
		$this->assertCount( 2, $files['wp-content/big.bin']['c'], 'a big file in pieces' );
		$this->assertSame( $files['wp-content/uploads/2026/photo.jpg']['h'], $files['wp-content/uploads/2026/copy.jpg']['h'] );
		$this->assertSame( hash_hmac( 'sha256', 'first', $this->key ), $files['wp-content/a.txt']['h'] );
		$refs = array();
		foreach ( $this->told as $told ) {
			if ( 'refs' === $told['call'] ) {
				$refs = array_merge( $refs, $told['blobs'] );
			}
		}
		$this->assertEqualsCanonicalizing( array_map( 'basename', array_keys( $blobs ) ), array_unique( $refs ), 'the app is told every blob the manifest names' );

		// The next night: one file changed; the rest reuses the blobs.
		$this->previous = array();
		foreach ( $this->bucket as $name => $body ) {
			if ( 0 === strpos( $name, 'files/' ) ) {
				$this->previous[ $name ] = $body;
			}
		}
		$before       = $blobs;
		$this->bucket = array();
		$this->told   = array();
		file_put_contents( $this->dir . '/a.txt', 'second' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
		$this->run_backup( 12 );
		$new = array_filter(
			array_keys( $this->bucket ),
			function ( $name ) {
				return 0 === strpos( $name, 'blobs/' );
			}
		);
		$this->assertCount( 1, $new, 'only the changed file is uploaded' );
		$files = $this->manifest();
		$this->assertSame( 'second', $this->contents( $files['wp-content/a.txt'], $this->bucket ) );
		$this->assertSame( $big, $this->contents( $files['wp-content/big.bin'], $before ) );
		$this->assertFalse( pirkoo_restore_has( PIRKOO_FILES_PREV ), 'the working table is dropped' );
	}
}
