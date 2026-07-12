<?php
/**
 * Fluent integration credentials are removed at the ability source boundary.
 *
 * @package WickedEvolutions\Mycelium\Tests\Unit
 */

use PHPUnit\Framework\TestCase;

require_once dirname( __DIR__, 2 ) . '/includes/abilities/fluent/_shared/security.php';

final class FluentSecretRedactionTest extends TestCase {

	public function test_nested_array_and_camel_case_credentials_are_redacted(): void {
		$input = array(
			'enabled' => true,
			'apiKey'  => 'live-key',
			'oauth'   => array(
				'access_token' => 'access',
				'refreshToken' => 'refresh',
				'expires_at'   => 123,
			),
		);

		$out = fluent_abilities_redact_secret_fields( $input );

		$this->assertTrue( $out['enabled'] );
		$this->assertSame( '[REDACTED]', $out['apiKey'] );
		$this->assertSame( '[REDACTED]', $out['oauth']['access_token'] );
		$this->assertSame( '[REDACTED]', $out['oauth']['refreshToken'] );
		$this->assertSame( 123, $out['oauth']['expires_at'] );
	}

	public function test_empty_credentials_preserve_unconfigured_state(): void {
		$this->assertSame(
			array( 'api_key' => '', 'client_secret' => null ),
			fluent_abilities_redact_secret_fields( array( 'api_key' => '', 'client_secret' => null ) )
		);
	}

	public function test_access_and_consumer_key_variants_are_redacted(): void {
		$input = array(
			'access_key'         => 'access-secret',
			'accessKey'          => 'camel-secret',
			'aws_access_key_id'  => 'aws-secret',
			'consumer_key'       => 'consumer-secret',
			'woocommerce-consumer-key' => 'prefixed-secret',
			'secret_access_key'  => 'paired-secret',
		);

		$out = fluent_abilities_redact_secret_fields( $input );

		foreach ( array_keys( $input ) as $field ) {
			$this->assertSame( '[REDACTED]', $out[ $field ], $field );
		}
	}

	public function test_authorization_and_client_secret_key_variants_are_redacted(): void {
		$input = array(
			'authorization'                  => 'Bearer top-secret',
			'client_secret_key'              => 'normalized-secret',
			'clientSecretKey'                => 'camel-secret',
			'client-secret-key'              => 'hyphen-secret',
			'provider_client_secret_key'     => 'prefixed-normalized-secret',
			'providerClientSecretKey'        => 'prefixed-camel-secret',
			'provider-client-secret-key'     => 'prefixed-hyphen-secret',
		);

		$out = fluent_abilities_redact_secret_fields( $input );

		foreach ( array_keys( $input ) as $field ) {
			$this->assertSame( '[REDACTED]', $out[ $field ], $field );
		}
	}

	/**
	 * @dataProvider secret_field_provider
	 */
	public function test_credential_bearing_semantic_variants_are_redacted( string $field ): void {
		$this->assertTrue( fluent_abilities_is_secret_field( $field ), $field );
		$this->assertSame(
			array( $field => '[REDACTED]' ),
			fluent_abilities_redact_secret_fields( array( $field => 'configured-secret' ) ),
			$field
		);
	}

	public static function secret_field_provider(): array {
		return array(
			'lowercase API key'           => array( 'apikey' ),
			'lowercase access key'        => array( 'accesskey' ),
			'lowercase access token'      => array( 'accesstoken' ),
			'lowercase refresh token'     => array( 'refreshtoken' ),
			'lowercase client secret'     => array( 'clientsecret' ),
			'lowercase client secret key' => array( 'clientsecretkey' ),
			'lowercase consumer key'      => array( 'consumerkey' ),
			'lowercase auth header'       => array( 'authorizationheader' ),
			'lowercase bearer token'      => array( 'bearertoken' ),
			'lowercase credential value'  => array( 'credentialvalue' ),
			'lowercase basic auth'        => array( 'basicauth' ),
			'provider-prefixed compact'   => array( 'stripeclientsecretkey' ),
			'provider-suffixed compact'   => array( 'apikeymailchimp' ),
			'opaque auth'                 => array( 'auth' ),
			'auth header'                 => array( 'auth_header' ),
			'basic auth'                  => array( 'basic_auth' ),
			'authentication payload'      => array( 'authenticationPayload' ),
			'opaque credentials'          => array( 'credentials' ),
			'credential value'            => array( 'credential_value' ),
			'provider credential payload' => array( 'stripeCredentialPayload' ),
			'API secret'                  => array( 'api_secret' ),
			'authorization header'        => array( 'authorization_header' ),
			'bearer camel-case token'     => array( 'bearerToken' ),
			'client secret value'         => array( 'clientSecretValue' ),
			'provider token secret'       => array( 'mux_token_secret' ),
			'secret endpoint combination' => array( 'client_secret_endpoint' ),
			'provider API key'            => array( 'stripe_api_key' ),
			'provider client key'         => array( 'mailchimpClientKey' ),
			'provider consumer key'       => array( 'woocommerce-consumer-key' ),
			'provider access credential'  => array( 'aws_access_key_id' ),
			'secret before access key'    => array( 'secret_access_key' ),
			'private key material'        => array( 'privateKeyPem' ),
			'password with provider'      => array( 'smtp_password_value' ),
			'opaque provider token'       => array( 'github_token' ),
			'authorization alone'         => array( 'authorization' ),
		);
	}

	/**
	 * @dataProvider benign_metadata_field_provider
	 */
	public function test_benign_credential_metadata_is_not_redacted( string $field ): void {
		$this->assertFalse( fluent_abilities_is_secret_field( $field ), $field );
		$this->assertSame(
			array( $field => 'visible-metadata' ),
			fluent_abilities_redact_secret_fields( array( $field => 'visible-metadata' ) ),
			$field
		);
	}

	public static function benign_metadata_field_provider(): array {
		return array(
			'auth provider'           => array( 'auth_provider' ),
			'auth enabled'            => array( 'auth_enabled' ),
			'authentication required' => array( 'authentication_required' ),
			'credentials configured'  => array( 'credentials_configured' ),
			'token present'           => array( 'token_present' ),
			'password enabled'        => array( 'password_enabled' ),
			'provider auth enabled'   => array( 'stripeAuthEnabled' ),
			'public key'              => array( 'public_key' ),
			'camel-case public key'   => array( 'publicKey' ),
			'key identifier'          => array( 'key_id' ),
			'key label'               => array( 'key_label' ),
			'client identifier'       => array( 'client_id' ),
			'consumer display name'   => array( 'consumer_name' ),
			'access level'            => array( 'access_level' ),
			'authorization endpoint'  => array( 'authorization_endpoint' ),
			'authorization URL'       => array( 'authorizationUrl' ),
			'authorization status'    => array( 'authorization_status' ),
			'auth method'              => array( 'auth_method' ),
			'auth scheme'              => array( 'auth_scheme' ),
			'authentication type'      => array( 'authentication_type' ),
			'credentials URL'          => array( 'credentials_url' ),
			'credential identifier'    => array( 'credential_id' ),
			'credential display label' => array( 'credential_label' ),
			'token endpoint'          => array( 'token_endpoint' ),
			'token type'              => array( 'token_type' ),
			'token expiry'            => array( 'token_expires_at' ),
			'token identifier'        => array( 'token_id' ),
			'token display label'     => array( 'token_label' ),
			'password policy'         => array( 'password_policy' ),
			'password requirements'   => array( 'passwordRequirements' ),
			'API version'             => array( 'api_version' ),
		);
	}

	public function test_benign_key_and_access_metadata_are_not_redacted(): void {
		$input = array(
			'key'                    => 'row-17',
			'client_id'              => 'public-client-id',
			'public_key'             => 'verification-material',
			'access_level'           => 'administrator',
			'consumer_name'          => 'Storefront',
			'authorization_endpoint' => 'https://example.test/oauth/authorize',
			'authorization_status'   => 'approved',
		);

		$this->assertSame( $input, fluent_abilities_redact_secret_fields( $input ) );
	}
}
