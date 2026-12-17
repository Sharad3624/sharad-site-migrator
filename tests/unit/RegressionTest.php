<?php
use PHPUnit\Framework\TestCase;

/** Pure-function regressions; the database ones live in tests/e2e/regression.test.mjs. */
final class RegressionTest extends TestCase {

	protected function tearDown(): void {
		Shm_Database_Utility::set_address_values( array() );
	}

	public function test_addresses_end_where_they_end_but_your_own_pairs_stay_plain_text(): void {
		Shm_Database_Utility::set_address_values( array( 'http://localhost/wp', '@example.com' ) );
		$from = array( 'http://localhost/wp', '@example.com', 'Acme' );
		$to   = array( 'https://shop.test', '@dev.example.com', 'Zed' );

		$this->assertSame(
			'https://shop.test/a http://localhost/wp-old https://shop.test. bob@example.com.au bob@dev.example.com ZedCorp',
			Shm_Database_Utility::replace_values( $from, $to, 'http://localhost/wp/a http://localhost/wp-old http://localhost/wp. bob@example.com.au bob@example.com AcmeCorp' )
		);
	}

	/** @dataProvider badStorage */
	public function test_storage_name_must_be_a_plain_token( $storage ): void {
		$this->expectException( Shm_Storage_Exception::class );
		shm_storage_path( array( 'storage' => $storage ) );
	}

	public static function badStorage(): array {
		return array( array( '..' ), array( '.' ), array( 'a/b' ), array( "ok\n" ), array( array( 'x' ) ) );
	}

	public function test_deleting_a_folder_never_follows_a_link_out_of_it(): void {
		$outside = SHM_TEST_TMP . '/outside';
		$job     = SHM_TEST_TMP . '/job';
		@mkdir( $outside );
		@mkdir( $job );
		file_put_contents( "$outside/keep.txt", 'keep' );
		symlink( $outside, "$job/link" );

		Shm_Directory::delete( $job );

		$this->assertDirectoryDoesNotExist( $job );
		$this->assertFileExists( "$outside/keep.txt" );
	}

	public function test_only_posts_that_are_not_utf8_mean_a_latin1_dump(): void {
		require_once SHM_TEST_PLUGIN . '/lib/model/import/class-shm-import-database.php';
		$file = SHM_TEST_TMP . '/charset.sql';

		file_put_contents( $file, "INSERT INTO `SERVMASK_PREFIX_posts` VALUES (1,'caf\xc3\xa9');\nINSERT INTO `SERVMASK_PREFIX_blobs` VALUES (1,'\xff\x00');\n" );
		$this->assertFalse( Shm_Import_Database::has_non_utf8_posts( $file ) );

		file_put_contents( $file, "INSERT INTO `SERVMASK_PREFIX_posts` VALUES (1,'caf\xe9');\n" );
		$this->assertTrue( Shm_Import_Database::has_non_utf8_posts( $file ) );
	}

	public function test_a_file_that_stops_being_readable_leaves_no_half_entry(): void {
		stream_wrapper_register( 'shmfail', ShmFailingFile::class );
		$archive = SHM_TEST_TMP . '/half.wpress';
		file_put_contents( $archive, 'earlier entries' );

		$compressor = new Shm_Compressor( $archive );
		$written    = $offset = 0;
		try {
			$compressor->add_file( 'shmfail://file', 'a.txt', $written, $offset );
			$this->fail( 'the read error must be reported' );
		} catch ( Shm_Not_Readable_Exception $e ) {
			clearstatcache();
			$this->assertSame( 'earlier entries', file_get_contents( $archive ) );
			$this->assertSame( 0, $written );
		} finally {
			stream_wrapper_unregister( 'shmfail' );
		}
	}
}

/** A file whose second read fails, like a bad sector. */
final class ShmFailingFile {
	public $context;
	private $reads = 0;
	public function stream_open() { return true; }
	public function stream_read() { return $this->reads++ ? false : str_repeat( 'x', 100 ); }
	public function stream_eof() { return false; }
	public function stream_seek() { return true; }
	public function stream_tell() { return 0; }
	public function url_stat() { return array( 'size' => 200, 'mtime' => 1 ); }
}
