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
		if ( 0 === strpos( $path, '/bucket/' ) ) {
			$this->bucket[ substr( $path, strlen( '/bucket/' ) ) ] = $args['body'];
			$answer = '';
		} elseif ( 0 === strpos( $path, '/api/stores/backup/' ) ) {
			$body = json_decode( $args['body'], true );
			switch ( substr( $path, strlen( '/api/stores/backup/' ) ) ) {
				case 'job':
					$status = $this->job_status;
					$answer = array( 'key' => base64_encode( $this->key ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode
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
}
