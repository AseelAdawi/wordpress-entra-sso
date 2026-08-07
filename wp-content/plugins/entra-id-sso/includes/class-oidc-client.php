<?php
/**
 * OpenID Connect client for the Microsoft identity platform (v2.0 endpoints).
 *
 * Implements the Authorization Code Flow with PKCE (RFC 7636).
 *
 * @package EntraSSO
 */

namespace EntraSSO;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class OIDC_Client {

	const DISCOVERY_TRANSIENT = 'entra_sso_discovery_';
	const JWKS_TRANSIENT      = 'entra_sso_jwks_';
	const CACHE_TTL           = HOUR_IN_SECONDS * 12;
	const HTTP_TIMEOUT        = 15;

	/** @var array */
	private $settings;

	public function __construct( array $settings = null ) {
		$this->settings = null === $settings ? Settings::all() : $settings;
	}

	/**
	 * @return string
	 */
	private function tenant() {
		return trim( (string) $this->settings['tenant_id'] );
	}

	/**
	 * The tenant's OpenID configuration, cached.
	 *
	 * @param bool $force_refresh
	 * @return array|\WP_Error
	 */
	public function discovery( $force_refresh = false ) {
		$tenant = $this->tenant();
		if ( '' === $tenant ) {
			return new \WP_Error( 'entra_sso_no_tenant', 'No Entra tenant ID is configured.' );
		}

		$key = self::DISCOVERY_TRANSIENT . md5( $tenant );

		if ( ! $force_refresh ) {
			$cached = get_transient( $key );
			if ( is_array( $cached ) ) {
				return $cached;
			}
		}

		$url = sprintf(
			'https://login.microsoftonline.com/%s/v2.0/.well-known/openid-configuration',
			rawurlencode( $tenant )
		);

		$body = $this->get_json( $url );
		if ( is_wp_error( $body ) ) {
			return $body;
		}

		foreach ( array( 'authorization_endpoint', 'token_endpoint', 'jwks_uri', 'issuer' ) as $required ) {
			if ( empty( $body[ $required ] ) ) {
				return new \WP_Error(
					'entra_sso_discovery_incomplete',
					sprintf( 'The tenant discovery document is missing "%s".', $required )
				);
			}
		}

		set_transient( $key, $body, self::CACHE_TTL );
		return $body;
	}

	/**
	 * The tenant's signing keys, cached.
	 *
	 * @param bool $force_refresh
	 * @return array|\WP_Error
	 */
	public function jwks( $force_refresh = false ) {
		$discovery = $this->discovery( $force_refresh );
		if ( is_wp_error( $discovery ) ) {
			return $discovery;
		}

		$key = self::JWKS_TRANSIENT . md5( $discovery['jwks_uri'] );

		if ( ! $force_refresh ) {
			$cached = get_transient( $key );
			if ( is_array( $cached ) ) {
				return $cached;
			}
		}

		$body = $this->get_json( $discovery['jwks_uri'] );
		if ( is_wp_error( $body ) ) {
			return $body;
		}

		set_transient( $key, $body, self::CACHE_TTL );
		return $body;
	}

	/**
	 * Drop cached discovery/JWKS documents. Used by the admin "test connection"
	 * button and after a signing key rotation.
	 */
	public function flush_cache() {
		$tenant = $this->tenant();

		// Read the cached discovery document first -- it holds the jwks_uri that
		// keys the second transient, and deleting it first would strand that one.
		$discovery = get_transient( self::DISCOVERY_TRANSIENT . md5( $tenant ) );
		if ( is_array( $discovery ) && ! empty( $discovery['jwks_uri'] ) ) {
			delete_transient( self::JWKS_TRANSIENT . md5( $discovery['jwks_uri'] ) );
		}

		delete_transient( self::DISCOVERY_TRANSIENT . md5( $tenant ) );
	}

	/**
	 * Build the authorization request URL and the state we need to remember.
	 *
	 * @param string $redirect_to Post-login destination inside WordPress.
	 * @return array|\WP_Error  [ 'url' => string, 'state' => string ]
	 */
	public function build_authorization_request( $redirect_to = '' ) {
		$discovery = $this->discovery();
		if ( is_wp_error( $discovery ) ) {
			return $discovery;
		}

		$state         = self::random_string( 32 );
		$nonce         = self::random_string( 32 );
		$code_verifier = self::random_string( 64 );
		$code_challenge = JWT::base64url_encode( hash( 'sha256', $code_verifier, true ) );

		// Server-side leg of the CSRF binding. The cookie set by the caller is
		// the browser-side leg; both must line up on the callback.
		set_transient(
			'entra_sso_state_' . $state,
			array(
				'nonce'         => $nonce,
				'code_verifier' => $code_verifier,
				'redirect_to'   => $redirect_to,
				'created'       => time(),
			),
			15 * MINUTE_IN_SECONDS
		);

		$params = array(
			'client_id'             => $this->settings['client_id'],
			'response_type'         => 'code',
			'redirect_uri'          => Settings::redirect_uri(),
			'response_mode'         => 'query',
			'scope'                 => trim( (string) $this->settings['scopes'] ),
			'state'                 => $state,
			'nonce'                 => $nonce,
			'code_challenge'        => $code_challenge,
			'code_challenge_method' => 'S256',
		);

		return array(
			'url'   => $discovery['authorization_endpoint'] . '?' . http_build_query( $params, '', '&', PHP_QUERY_RFC3986 ),
			'state' => $state,
		);
	}

	/**
	 * Retrieve and consume the stored state for a callback.
	 *
	 * @param string $state
	 * @return array|\WP_Error
	 */
	public function consume_state( $state ) {
		if ( ! is_string( $state ) || '' === $state || ! preg_match( '/^[A-Za-z0-9_-]{16,128}$/', $state ) ) {
			return new \WP_Error( 'entra_sso_state_malformed', 'The login response carried a malformed state value.' );
		}

		$stored = get_transient( 'entra_sso_state_' . $state );
		if ( ! is_array( $stored ) ) {
			return new \WP_Error(
				'entra_sso_state_unknown',
				'This login request has expired or was already used. Please start the sign-in again.'
			);
		}

		// Single use.
		delete_transient( 'entra_sso_state_' . $state );

		return $stored;
	}

	/**
	 * Exchange an authorization code for tokens.
	 *
	 * @param string $code
	 * @param string $code_verifier
	 * @return array|\WP_Error
	 */
	public function exchange_code( $code, $code_verifier ) {
		$discovery = $this->discovery();
		if ( is_wp_error( $discovery ) ) {
			return $discovery;
		}

		$response = wp_remote_post(
			$discovery['token_endpoint'],
			array(
				'timeout'     => self::HTTP_TIMEOUT,
				'redirection' => 0,
				'headers'     => array(
					'Content-Type' => 'application/x-www-form-urlencoded',
					'Accept'       => 'application/json',
				),
				'body'        => array(
					'client_id'     => $this->settings['client_id'],
					'client_secret' => $this->settings['client_secret'],
					'grant_type'    => 'authorization_code',
					'code'          => $code,
					'redirect_uri'  => Settings::redirect_uri(),
					'code_verifier' => $code_verifier,
					'scope'         => trim( (string) $this->settings['scopes'] ),
				),
			)
		);

		if ( is_wp_error( $response ) ) {
			return new \WP_Error(
				'entra_sso_token_http',
				'Could not reach the Entra ID token endpoint: ' . $response->get_error_message()
			);
		}

		$status = wp_remote_retrieve_response_code( $response );
		$body   = json_decode( wp_remote_retrieve_body( $response ), true );

		if ( 200 !== (int) $status ) {
			$description = is_array( $body ) && ! empty( $body['error_description'] )
				? $body['error_description']
				: 'HTTP ' . $status;

			// Entra prefixes these with a correlation ID and a multi-line trace;
			// the first line is the part a human needs.
			$first_line = trim( strtok( (string) $description, "\r\n" ) );

			return new \WP_Error( 'entra_sso_token_error', 'Entra ID rejected the token request: ' . $first_line );
		}

		if ( ! is_array( $body ) || empty( $body['id_token'] ) ) {
			return new \WP_Error( 'entra_sso_token_body', 'The token response did not contain an ID token.' );
		}

		return $body;
	}

	/**
	 * Parse, verify and validate an id_token end to end.
	 *
	 * @param string $id_token
	 * @param string $expected_nonce
	 * @return array|\WP_Error Claims on success.
	 */
	public function validate_id_token( $id_token, $expected_nonce ) {
		$parsed = JWT::parse( $id_token );
		if ( is_wp_error( $parsed ) ) {
			return $parsed;
		}

		$jwks = $this->jwks();
		if ( is_wp_error( $jwks ) ) {
			return $jwks;
		}

		$verified = JWT::verify_signature( $parsed, $jwks );

		// A kid miss usually means the tenant rotated keys while our copy was
		// still warm. Refetch once before giving up.
		if ( is_wp_error( $verified ) && 'entra_sso_jwks_kid' === $verified->get_error_code() ) {
			Logger::log( 'warn', 'Signing key not found in cached JWKS; refreshing from the tenant.' );
			$jwks = $this->jwks( true );
			if ( is_wp_error( $jwks ) ) {
				return $jwks;
			}
			$verified = JWT::verify_signature( $parsed, $jwks );
		}

		if ( is_wp_error( $verified ) ) {
			return $verified;
		}

		$discovery = $this->discovery();
		if ( is_wp_error( $discovery ) ) {
			return $discovery;
		}

		$valid = JWT::validate_claims(
			$parsed['payload'],
			$discovery['issuer'],
			$this->settings['client_id'],
			$expected_nonce,
			$this->tenant()
		);

		if ( is_wp_error( $valid ) ) {
			return $valid;
		}

		return $parsed['payload'];
	}

	/**
	 * End the Entra session as well as the WordPress one.
	 *
	 * @param string $post_logout_redirect
	 * @return string|\WP_Error
	 */
	public function logout_url( $post_logout_redirect ) {
		$discovery = $this->discovery();
		if ( is_wp_error( $discovery ) ) {
			return $discovery;
		}
		if ( empty( $discovery['end_session_endpoint'] ) ) {
			return new \WP_Error( 'entra_sso_no_logout', 'The tenant does not advertise an end-session endpoint.' );
		}

		return add_query_arg(
			array( 'post_logout_redirect_uri' => rawurlencode( $post_logout_redirect ) ),
			$discovery['end_session_endpoint']
		);
	}

	/**
	 * GET a URL and decode a JSON body.
	 *
	 * @param string $url
	 * @return array|\WP_Error
	 */
	private function get_json( $url ) {
		$response = wp_remote_get(
			$url,
			array(
				'timeout' => self::HTTP_TIMEOUT,
				'headers' => array( 'Accept' => 'application/json' ),
			)
		);

		if ( is_wp_error( $response ) ) {
			return new \WP_Error(
				'entra_sso_http',
				sprintf( 'Request to %s failed: %s', $url, $response->get_error_message() )
			);
		}

		$status = (int) wp_remote_retrieve_response_code( $response );
		if ( 200 !== $status ) {
			return new \WP_Error(
				'entra_sso_http_status',
				sprintf( 'Request to %s returned HTTP %d.', $url, $status )
			);
		}

		$body = json_decode( wp_remote_retrieve_body( $response ), true );
		if ( ! is_array( $body ) ) {
			return new \WP_Error( 'entra_sso_http_json', sprintf( 'Response from %s was not valid JSON.', $url ) );
		}

		return $body;
	}

	/**
	 * Cryptographically random, URL-safe string.
	 *
	 * @param int $bytes
	 * @return string
	 */
	public static function random_string( $bytes = 32 ) {
		try {
			$raw = random_bytes( $bytes );
		} catch ( \Exception $e ) {
			$raw = wp_generate_password( $bytes * 2, false, false );
		}
		return substr( JWT::base64url_encode( $raw ), 0, $bytes * 2 );
	}
}
