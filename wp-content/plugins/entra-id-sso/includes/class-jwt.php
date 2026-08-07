<?php
/**
 * Minimal, dependency-free JWS handling for Entra ID's RS256 id_tokens.
 *
 * Deliberately supports exactly one algorithm. `alg: none` and the HMAC family
 * are rejected before any key lookup happens, which closes the classic algorithm
 * confusion attack rather than relying on a library's configuration being right.
 *
 * @package EntraSSO
 */

namespace EntraSSO;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class JWT {

	/**
	 * Clock skew tolerated when checking exp/nbf, in seconds.
	 */
	const LEEWAY = 60;

	/**
	 * @param string $input
	 * @return string|false
	 */
	public static function base64url_decode( $input ) {
		$remainder = strlen( $input ) % 4;
		if ( $remainder ) {
			$input .= str_repeat( '=', 4 - $remainder );
		}
		return base64_decode( strtr( $input, '-_', '+/' ), true );
	}

	/**
	 * @param string $input
	 * @return string
	 */
	public static function base64url_encode( $input ) {
		return rtrim( strtr( base64_encode( $input ), '+/', '-_' ), '=' );
	}

	/**
	 * Split a compact JWS into its parts. Performs no verification.
	 *
	 * @param string $jwt
	 * @return array|\WP_Error
	 */
	public static function parse( $jwt ) {
		if ( ! is_string( $jwt ) || '' === $jwt ) {
			return new \WP_Error( 'entra_sso_jwt_missing', 'No ID token was returned by Entra ID.' );
		}

		$parts = explode( '.', $jwt );
		if ( 3 !== count( $parts ) ) {
			return new \WP_Error( 'entra_sso_jwt_format', 'ID token is not a well-formed JWS (expected three segments).' );
		}

		$header_raw  = self::base64url_decode( $parts[0] );
		$payload_raw = self::base64url_decode( $parts[1] );
		$signature   = self::base64url_decode( $parts[2] );

		if ( false === $header_raw || false === $payload_raw || false === $signature ) {
			return new \WP_Error( 'entra_sso_jwt_base64', 'ID token segments are not valid base64url.' );
		}

		$header  = json_decode( $header_raw, true );
		$payload = json_decode( $payload_raw, true );

		if ( ! is_array( $header ) || ! is_array( $payload ) ) {
			return new \WP_Error( 'entra_sso_jwt_json', 'ID token header or payload is not valid JSON.' );
		}

		return array(
			'header'        => $header,
			'payload'       => $payload,
			'signature'     => $signature,
			'signing_input' => $parts[0] . '.' . $parts[1],
		);
	}

	/**
	 * Verify the RS256 signature of a parsed token against a JWKS document.
	 *
	 * @param array $parsed Output of parse().
	 * @param array $jwks   Decoded JWKS ( [ 'keys' => [ ... ] ] ).
	 * @return true|\WP_Error
	 */
	public static function verify_signature( array $parsed, array $jwks ) {
		$alg = isset( $parsed['header']['alg'] ) ? $parsed['header']['alg'] : '';

		if ( 'RS256' !== $alg ) {
			return new \WP_Error(
				'entra_sso_jwt_alg',
				sprintf( 'Refusing to verify ID token signed with unsupported algorithm "%s". Only RS256 is accepted.', $alg )
			);
		}

		if ( ! function_exists( 'openssl_verify' ) ) {
			return new \WP_Error( 'entra_sso_no_openssl', 'The PHP OpenSSL extension is required to verify ID token signatures.' );
		}

		$kid = isset( $parsed['header']['kid'] ) ? $parsed['header']['kid'] : '';
		$jwk = self::find_key( $jwks, $kid );

		if ( is_wp_error( $jwk ) ) {
			return $jwk;
		}

		$pem = self::jwk_to_pem( $jwk );
		if ( is_wp_error( $pem ) ) {
			return $pem;
		}

		$result = openssl_verify( $parsed['signing_input'], $parsed['signature'], $pem, OPENSSL_ALGO_SHA256 );

		if ( 1 === $result ) {
			return true;
		}
		if ( 0 === $result ) {
			return new \WP_Error( 'entra_sso_jwt_signature', 'ID token signature did not verify against the tenant signing key.' );
		}
		return new \WP_Error( 'entra_sso_jwt_openssl', 'OpenSSL error while verifying the ID token signature.' );
	}

	/**
	 * Locate the signing key by `kid`.
	 *
	 * @param array  $jwks
	 * @param string $kid
	 * @return array|\WP_Error
	 */
	private static function find_key( array $jwks, $kid ) {
		if ( empty( $jwks['keys'] ) || ! is_array( $jwks['keys'] ) ) {
			return new \WP_Error( 'entra_sso_jwks_empty', 'The tenant JWKS document contained no keys.' );
		}

		foreach ( $jwks['keys'] as $key ) {
			if ( ! is_array( $key ) ) {
				continue;
			}
			if ( isset( $key['kid'] ) && hash_equals( (string) $key['kid'], (string) $kid ) ) {
				return $key;
			}
		}

		return new \WP_Error(
			'entra_sso_jwks_kid',
			sprintf( 'No signing key matching kid "%s" was found. The key set may have rotated; clear the plugin cache and retry.', $kid )
		);
	}

	/**
	 * Build a PEM public key from a JWK's modulus and exponent.
	 *
	 * Hand-rolls the ASN.1 DER for SubjectPublicKeyInfo so the plugin stays a
	 * drop-in with no Composer step.
	 *
	 * @param array $jwk
	 * @return string|\WP_Error
	 */
	public static function jwk_to_pem( array $jwk ) {
		if ( ! isset( $jwk['kty'] ) || 'RSA' !== $jwk['kty'] ) {
			return new \WP_Error( 'entra_sso_jwk_kty', 'Signing key is not an RSA key.' );
		}
		if ( empty( $jwk['n'] ) || empty( $jwk['e'] ) ) {
			return new \WP_Error( 'entra_sso_jwk_parts', 'Signing key is missing its modulus or exponent.' );
		}

		$modulus  = self::base64url_decode( $jwk['n'] );
		$exponent = self::base64url_decode( $jwk['e'] );

		if ( false === $modulus || false === $exponent ) {
			return new \WP_Error( 'entra_sso_jwk_b64', 'Signing key components are not valid base64url.' );
		}

		// AlgorithmIdentifier ::= SEQUENCE { OID rsaEncryption, NULL }
		$algorithm_id = self::der_sequence(
			"\x06\x09\x2a\x86\x48\x86\xf7\x0d\x01\x01\x01" . "\x05\x00"
		);

		// RSAPublicKey ::= SEQUENCE { modulus INTEGER, publicExponent INTEGER }
		$rsa_public_key = self::der_sequence(
			self::der_integer( $modulus ) . self::der_integer( $exponent )
		);

		// SubjectPublicKeyInfo ::= SEQUENCE { AlgorithmIdentifier, BIT STRING }
		$spki = self::der_sequence( $algorithm_id . self::der_bit_string( $rsa_public_key ) );

		return "-----BEGIN PUBLIC KEY-----\n"
			. chunk_split( base64_encode( $spki ), 64, "\n" )
			. "-----END PUBLIC KEY-----\n";
	}

	/**
	 * DER definite-length encoding.
	 *
	 * @param int $length
	 * @return string
	 */
	private static function der_length( $length ) {
		if ( $length < 128 ) {
			return chr( $length );
		}
		$bytes = '';
		while ( $length > 0 ) {
			$bytes   = chr( $length & 0xFF ) . $bytes;
			$length >>= 8;
		}
		return chr( 0x80 | strlen( $bytes ) ) . $bytes;
	}

	/**
	 * DER INTEGER. Strips leading zero padding, then re-adds one byte if the
	 * high bit is set so the value is not read as negative.
	 *
	 * @param string $bytes Big-endian unsigned integer.
	 * @return string
	 */
	private static function der_integer( $bytes ) {
		$bytes = ltrim( $bytes, "\x00" );
		if ( '' === $bytes ) {
			$bytes = "\x00";
		}
		if ( ord( $bytes[0] ) > 0x7F ) {
			$bytes = "\x00" . $bytes;
		}
		return "\x02" . self::der_length( strlen( $bytes ) ) . $bytes;
	}

	/**
	 * @param string $contents
	 * @return string
	 */
	private static function der_sequence( $contents ) {
		return "\x30" . self::der_length( strlen( $contents ) ) . $contents;
	}

	/**
	 * @param string $contents
	 * @return string
	 */
	private static function der_bit_string( $contents ) {
		$contents = "\x00" . $contents; // Zero unused trailing bits.
		return "\x03" . self::der_length( strlen( $contents ) ) . $contents;
	}

	/**
	 * Validate the registered claims of an id_token.
	 *
	 * @param array  $claims             Token payload.
	 * @param string $expected_issuer    Issuer template from the discovery document.
	 * @param string $expected_audience  Our client_id.
	 * @param string $expected_nonce     Nonce we generated when starting the flow.
	 * @param string $expected_tenant    Configured tenant id, or common/organizations.
	 * @return true|\WP_Error
	 */
	public static function validate_claims( array $claims, $expected_issuer, $expected_audience, $expected_nonce, $expected_tenant ) {
		$now = time();

		// Audience.
		$aud = isset( $claims['aud'] ) ? $claims['aud'] : '';
		$aud = is_array( $aud ) ? $aud : array( $aud );
		if ( ! in_array( $expected_audience, $aud, true ) ) {
			return new \WP_Error( 'entra_sso_claim_aud', 'ID token audience does not match this application\'s client ID.' );
		}

		// Tenant. Guards against a token from another directory when the app is
		// registered multi-tenant.
		$tid = isset( $claims['tid'] ) ? (string) $claims['tid'] : '';
		if ( ! in_array( strtolower( $expected_tenant ), array( 'common', 'organizations', 'consumers' ), true ) ) {
			if ( ! hash_equals( strtolower( $expected_tenant ), strtolower( $tid ) ) ) {
				return new \WP_Error( 'entra_sso_claim_tid', 'ID token was issued by a different Entra tenant than the one configured.' );
			}
		}

		// Issuer. The discovery document uses a {tenantid} placeholder for the
		// multi-tenant endpoints, which we resolve using the token's own tid --
		// safe only because tid was pinned above for single-tenant setups.
		$issuer = str_replace( '{tenantid}', $tid, (string) $expected_issuer );
		$actual = isset( $claims['iss'] ) ? (string) $claims['iss'] : '';
		if ( '' === $actual || ! hash_equals( $issuer, $actual ) ) {
			return new \WP_Error(
				'entra_sso_claim_iss',
				sprintf( 'ID token issuer "%s" did not match the expected issuer "%s".', $actual, $issuer )
			);
		}

		// Nonce -- binds this token to the authorization request we started.
		$nonce = isset( $claims['nonce'] ) ? (string) $claims['nonce'] : '';
		if ( '' === $nonce || ! hash_equals( (string) $expected_nonce, $nonce ) ) {
			return new \WP_Error( 'entra_sso_claim_nonce', 'ID token nonce did not match the login request. The request may have been replayed.' );
		}

		// Expiry.
		if ( ! isset( $claims['exp'] ) || ( (int) $claims['exp'] + self::LEEWAY ) < $now ) {
			return new \WP_Error( 'entra_sso_claim_exp', 'ID token has expired.' );
		}

		// Not-before.
		if ( isset( $claims['nbf'] ) && ( (int) $claims['nbf'] - self::LEEWAY ) > $now ) {
			return new \WP_Error( 'entra_sso_claim_nbf', 'ID token is not yet valid.' );
		}

		// Subject identity must be present, or we cannot key a WordPress account.
		if ( empty( $claims['oid'] ) && empty( $claims['sub'] ) ) {
			return new \WP_Error( 'entra_sso_claim_sub', 'ID token contains no subject identifier (oid/sub).' );
		}

		return true;
	}
}
