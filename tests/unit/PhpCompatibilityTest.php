<?php
use PHPUnit\Framework\TestCase;

require_once SHM_TEST_PLUGIN . '/lib/model/class-shm-compatibility.php';
require_once SHM_TEST_PLUGIN . '/lib/model/import/class-shm-import-confirm.php';

final class PhpCompatibilityTest extends TestCase {

	/** @dataProvider olderDestinations */
	public function test_an_older_destination_is_rejected( string $source, string $target ): void {
		$this->expectException( Shm_Compatibility_Exception::class );
		$this->expectExceptionMessage( "Backup PHP: $source. Destination PHP: $target." );
		Shm_Compatibility::check_php_version( $source, $target );
	}

	public static function olderDestinations(): array {
		return array(
			'8.2 to 8.0 regression' => array( '8.2.24', '8.0.30' ),
			'PHP 8 to 7' => array( '8.2.24', '7.4.33' ),
			'two digit minor' => array( '8.10.0', '8.9.0' ),
		);
	}

	public function test_a_newer_destination_is_allowed_with_a_warning(): void {
		foreach ( array( '8.0.30', '7.4.33', '5.6.40' ) as $source ) {
			$this->assertStringContainsString( "Backup PHP: $source.", Shm_Compatibility::check_php_version( $source, '8.2.24' ) );
		}
	}

	public function test_same_branch_allows_patch_and_host_suffix_differences(): void {
		foreach ( array( '8.2', '8.2.4', '8.2.30', '8.2.24-1ubuntu1' ) as $source ) {
			$this->assertNull( Shm_Compatibility::check_php_version( $source, '8.2.24' ) );
		}
	}

	/** An archive as it looks after the first uploaded chunk. */
	private static function head( string $version ): string {
		$json = json_encode( array( 'PHP' => array( 'Version' => $version ) ) );
		$file = tempnam( sys_get_temp_dir(), 'shm' );
		file_put_contents( $file, pack( 'a255a14a12a4096', 'package.json', strlen( $json ), 0, '.' ) . $json . 'more entries' );
		return $file;
	}

	public function test_the_first_bytes_of_an_archive_are_enough_to_reject_it(): void {
		Shm_Compatibility::check_archive_head( self::head( PHP_VERSION ) );
		Shm_Compatibility::check_archive_head( __FILE__ ); // not an archive: left to the confirm step
		$this->expectException( Shm_Compatibility_Exception::class );
		Shm_Compatibility::check_archive_head( self::head( '99.0.0' ) );
	}

	/** @dataProvider unknownVersions */
	public function test_unknown_php_version_is_rejected( $source ): void {
		$this->expectException( Shm_Compatibility_Exception::class );
		$this->expectExceptionMessage( 'does not contain a valid PHP version' );
		Shm_Compatibility::check_php_version( $source, PHP_VERSION );
	}

	public static function unknownVersions(): array {
		return array( array( null ), array( '' ), array( array( '8.2' ) ), array( 8.2 ), array( 'unknown' ), array( '8.2<script>' ) );
	}

	public function test_confirmation_checks_the_package_before_proceeding(): void {
		$params = array( 'storage' => 'php-compat-' . bin2hex( random_bytes( 4 ) ) );
		file_put_contents( shm_package_path( $params ), json_encode( array( 'PHP' => array( 'Version' => '99.0.0' ) ) ) );
		$this->expectException( Shm_Compatibility_Exception::class );
		Shm_Import_Confirm::execute( $params );
	}
}
