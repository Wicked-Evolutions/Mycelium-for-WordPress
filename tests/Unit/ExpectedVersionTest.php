<?php
/**
 * Shared expected-version contract tests.
 *
 * @package WickedEvolutions\Mycelium\Tests\Unit
 */

use PHPUnit\Framework\TestCase;
use WickedEvolutions\AbilitiesForAI\Knowledge\ExpectedVersion;

final class ExpectedVersionTest extends TestCase {

	public function test_accepts_positive_numeric_values(): void {
		$this->assertSame( 7, ExpectedVersion::from_input( array( 'expected_version' => 7 ) ) );
		$this->assertSame( 8, ExpectedVersion::from_input( array( 'expected_version' => '8' ) ) );
	}

	/**
	 * @dataProvider invalid_input_provider
	 */
	public function test_rejects_missing_or_invalid_values( $input ): void {
		$result = ExpectedVersion::from_input( $input );

		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertSame( 'missing_expected_version', $result->get_error_code() );
		$this->assertSame( 428, $result->get_error_data()['status'] );
	}

	public static function invalid_input_provider(): array {
		return array(
			'null body'    => array( null ),
			'missing key'  => array( array() ),
			'zero'         => array( array( 'expected_version' => 0 ) ),
			'negative'     => array( array( 'expected_version' => -1 ) ),
			'float'        => array( array( 'expected_version' => 1.9 ) ),
			'decimal text' => array( array( 'expected_version' => '1.9' ) ),
			'exponent'     => array( array( 'expected_version' => '1e3' ) ),
			'plus sign'    => array( array( 'expected_version' => '+2' ) ),
			'whitespace'   => array( array( 'expected_version' => ' 2 ' ) ),
			'overflow'     => array( array( 'expected_version' => '999999999999999999999999999999' ) ),
			'non-numeric'  => array( array( 'expected_version' => 'current' ) ),
		);
	}
}
