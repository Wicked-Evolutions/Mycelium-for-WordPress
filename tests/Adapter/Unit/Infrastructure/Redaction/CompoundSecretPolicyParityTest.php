<?php
/**
 * #51 shared compound-secret corpus across Fluent and adapter boundaries.
 *
 * @package WickedEvolutions\McpAdapter\Tests
 */

declare( strict_types=1 );

namespace WickedEvolutions\McpAdapter\Tests\Unit\Infrastructure\Redaction;

defined( 'ABSPATH' ) || define( 'ABSPATH', dirname( __DIR__, 5 ) . '/' );

use PHPUnit\Framework\TestCase;
use WickedEvolutions\McpAdapter\Infrastructure\Redaction\CompoundSecretPolicy;
use WickedEvolutions\McpAdapter\Infrastructure\Redaction\ResponseRedactor;

require_once dirname( __DIR__, 5 ) . '/includes/abilities/fluent/_shared/security.php';

final class CompoundSecretPolicyParityTest extends TestCase {

	/** @dataProvider fieldPolicyProvider */
	public function test_one_corpus_drives_kernel_fluent_and_adapter( string $field, bool $secret ): void {
		$value   = 'policy-vector-value';
		$fluent = \fluent_abilities_redact_secret_fields( array( $field => $value ) );
		$adapter = ( new ResponseRedactor() )->redact( array( $field => $value ) );

		$this->assertSame( $secret, CompoundSecretPolicy::is_secret_field( $field ), 'kernel: ' . $field );
		$this->assertSame( $secret, \fluent_abilities_is_secret_field( $field ), 'Fluent classifier: ' . $field );
		$this->assertSame( $secret, $value !== $fluent[ $field ], 'Fluent redactor: ' . $field );
		$this->assertSame( $secret, $value !== $adapter[ $field ], 'adapter redactor: ' . $field );
	}

	public static function fieldPolicyProvider(): array {
		return array(
			'API key snake case'          => array( 'api_key', true ),
			'API key compact'             => array( 'stripeapikey', true ),
			'access token camel case'     => array( 'accessToken', true ),
			'authorization header'        => array( 'authorization_header', true ),
			'provider client secret'      => array( 'stripeClientSecretKey', true ),
			'private signing key'         => array( 'private_signing_key', true ),
			'password payload'            => array( 'smtp_password_value', true ),
			'credential value id'         => array( 'credential_value_id', true ),
			'access token value id'       => array( 'access_token_value_id', true ),
			'refresh token label'         => array( 'refresh_token_value_label', true ),
			'authorization method value'  => array( 'authorization_header_method', true ),
			'passphrase'                  => array( 'passphrase', true ),
			'pwd abbreviation'            => array( 'pwd', true ),
			'confusable API key'          => array( "api_k\u{0435}y", true ),
			'fully confusable API key'    => array( "\u{0430}\u{0440}\u{0456}_\u{043a}\u{0435}\u{0443}", true ),
			'confusable token'            => array( "t\u{043e}ken", true ),
			'confusable secret'           => array( "s\u{0435}cret", true ),
			'auth provider metadata'      => array( 'auth_provider', false ),
			'authorization endpoint'      => array( 'authorization_endpoint', false ),
			'credential identifier'       => array( 'credential_id', false ),
			'token display label'         => array( 'token_label', false ),
			'token expiry metadata'       => array( 'token_expires_at', false ),
			'password requirements'       => array( 'passwordRequirements', false ),
			'public verification key'     => array( 'publicKey', false ),
			'generic key metadata'        => array( 'key', false ),
			'generic access metadata'     => array( 'access_level', false ),
		);
	}
}
