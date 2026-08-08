<?php
/**
 * Microsoft Graph REST client.
 *
 * Uses the OAuth 2.0 client credentials grant -- an app-only token, not the
 * signed-in user's. Reading the whole directory is not something an individual
 * user should be able to do on the site's behalf, and the sync runs from cron
 * where there is no user session at all.
 *
 * Requires the Application permission User.Read.All (plus admin consent) on the
 * same app registration used for sign-in. See docs/05-graph-sync.md.
 *
 * @package EntraSSO
 */

namespace EntraSSO;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Graph_Client {

	const TOKEN_TRANSIENT  = 'entra_sso_graph_token_';
	const HTTP_TIMEOUT     = 30;
	const MAX_ATTEMPTS     = 5;
	const BASE_DELAY_MS    = 500;
	const MAX_DELAY_MS     = 32000;
	const MAX_PAGES        = 200;

	/**
	 * Fields pulled for each user. Requesting explicitly rather than taking the
	 * default projection keeps the payload small and the response stable.
	 */
	const USER_FIELDS = 'id,userPrincipalName,displayName,givenName,surname,mail,jobTitle,department,officeLocation,mobilePhone,businessPhones,accountEnabled';

	/** @var array */
	private $settings;

	/** @var int Requests issued, for the sync log. */
	private $request_count = 0;

	/** @var int Retries performed, for the sync log. */
	private $retry_count = 0;

	public function __construct( array $settings = null ) {
		$this->settings = null === $settings ? Settings::all() : $settings;
	}

	/**
	 * Base URL for Graph resources.
	 *
	 * Configurable rather than hard-coded because the sovereign clouds use
	 * different hosts, and because pointing it at a local stub is the only way
	 * to exercise the sync -- including its outage handling -- without a tenant.
	 *
	 * @return string
	 */
	private function graph_base() {
		$base = isset( $this->settings['graph_base_url'] ) ? (string) $this->settings['graph_base_url'] : '';
		return untrailingslashit( $base ? $base : 'https://graph.microsoft.com/v1.0' );
	}

	/**
	 * The resource the token is requested for -- the Graph base with any API
	 * version path removed, since the scope names the service, not a version.
	 *
	 * @return string
	 */
	private function graph_resource() {
		$base = $this->graph_base();

		// Strip a trailing /v1.0 or /beta.
		return preg_replace( '#/(v1\.0|beta)$#', '', $base );
	}

	/**
	 * Base URL for the identity platform.
	 *
	 * @return string
	 */
	private function login_base() {
		$base = isset( $this->settings['login_base_url'] ) ? (string) $this->settings['login_base_url'] : '';
		return untrailingslashit( $base ? $base : 'https://login.microsoftonline.com' );
	}

	/**
	 * @return int
	 */
	public function request_count() {
		return $this->request_count;
	}

	/**
	 * @return int
	 */
	public function retry_count() {
		return $this->retry_count;
	}

	/**
	 * Acquire an app-only access token, cached until shortly before it expires.
	 *
	 * @param bool $force_refresh
	 * @return string|\WP_Error
	 */
	public function access_token( $force_refresh = false ) {
		$tenant = trim( (string) $this->settings['tenant_id'] );
		$key    = self::TOKEN_TRANSIENT . md5( $tenant . '|' . $this->settings['client_id'] );

		if ( ! $force_refresh ) {
			$cached = get_transient( $key );
			if ( is_string( $cached ) && '' !== $cached ) {
				return $cached;
			}
		}

		if ( '' === $tenant || empty( $this->settings['client_id'] ) || empty( $this->settings['client_secret'] ) ) {
			return new \WP_Error( 'entra_sso_graph_unconfigured', 'Graph sync needs the tenant ID, client ID and client secret to be configured.' );
		}

		$url = sprintf( '%s/%s/oauth2/v2.0/token', $this->login_base(), rawurlencode( $tenant ) );

		/*
		 * The token request retries on the same terms as a data request.
		 *
		 * It previously did not, and the asymmetry was invisible whenever a
		 * cached token existed: a sync would back off properly against /users
		 * while an identical outage hit at token-acquisition time failed
		 * instantly, on the first error, with no retry recorded. Which of the
		 * two you got depended purely on transient cache state.
		 *
		 * The token endpoint is throttled and does return transient 5xx --
		 * AADSTS90033 is literally "a transient error has occurred" -- so it
		 * needs the same treatment as everything else.
		 */
		$attempt  = 0;
		$response = null;
		$status   = 0;
		$body     = null;

		while ( true ) {
			++$attempt;
			++$this->request_count;

			$response = wp_remote_post(
				$url,
				array(
					'timeout' => self::HTTP_TIMEOUT,
					'headers' => array( 'Content-Type' => 'application/x-www-form-urlencoded' ),
					'body'    => array(
						'client_id'     => $this->settings['client_id'],
						'client_secret' => $this->settings['client_secret'],
						// .default requests every Application permission already
						// consented for this app, rather than naming scopes here.
						'scope'         => $this->graph_resource() . '/.default',
						'grant_type'    => 'client_credentials',
					),
				)
			);

			// Transport failure: DNS, TLS, timeout.
			if ( is_wp_error( $response ) ) {
				if ( $attempt >= self::MAX_ATTEMPTS ) {
					return new \WP_Error(
						'entra_sso_graph_token_http',
						sprintf( 'Could not reach the token endpoint after %d attempts: %s', $attempt, $response->get_error_message() )
					);
				}

				$this->sleep_before_retry( $attempt, null );
				continue;
			}

			$status = (int) wp_remote_retrieve_response_code( $response );
			$body   = json_decode( wp_remote_retrieve_body( $response ), true );

			if ( 200 === $status && ! empty( $body['access_token'] ) ) {
				break;
			}

			// 400/401 here mean a wrong client ID, a wrong or expired secret, or
			// an unknown tenant. Those are configuration faults; retrying only
			// delays the error message the operator needs to see.
			$retryable = ( 429 === $status || $status >= 500 );

			if ( ! $retryable || $attempt >= self::MAX_ATTEMPTS ) {
				$description = is_array( $body ) && ! empty( $body['error_description'] )
					? trim( strtok( (string) $body['error_description'], "\r\n" ) )
					: 'HTTP ' . $status;

				return new \WP_Error(
					'entra_sso_graph_token',
					sprintf(
						'Entra ID refused the Graph token request%s: %s',
						$attempt > 1 ? sprintf( ' after %d attempts', $attempt ) : '',
						$description
					)
				);
			}

			$retry_after = wp_remote_retrieve_header( $response, 'retry-after' );

			$this->sleep_before_retry( $attempt, is_numeric( $retry_after ) ? (int) $retry_after : null );
		}

		// Renew a minute early so a token cannot expire mid-run.
		$expires = isset( $body['expires_in'] ) ? max( 60, (int) $body['expires_in'] - 60 ) : 3540;
		set_transient( $key, $body['access_token'], $expires );

		return $body['access_token'];
	}

	/**
	 * Fetch every user in the directory, following Graph's paging.
	 *
	 * Returns the complete set or a WP_Error. It deliberately does not return a
	 * partial list: the caller replaces the stored directory with this result,
	 * and a truncated list would silently delete people.
	 *
	 * @param int $page_size
	 * @return array|\WP_Error Array of normalised records.
	 */
	public function fetch_all_users( $page_size = 999 ) {
		$token = $this->access_token();
		if ( is_wp_error( $token ) ) {
			return $token;
		}

		$url = add_query_arg(
			array(
				'$select' => self::USER_FIELDS,
				'$top'    => max( 1, min( 999, (int) $page_size ) ),
			),
			$this->graph_base() . '/users'
		);

		$records = array();
		$pages   = 0;

		while ( $url ) {
			if ( ++$pages > self::MAX_PAGES ) {
				return new \WP_Error(
					'entra_sso_graph_too_many_pages',
					sprintf( 'Stopped after %d pages of results. Raise Graph_Client::MAX_PAGES if the directory is genuinely this large.', self::MAX_PAGES )
				);
			}

			$body = $this->get_with_retry( $url, $token );

			if ( is_wp_error( $body ) ) {
				return $body;
			}

			if ( empty( $body['value'] ) || ! is_array( $body['value'] ) ) {
				break;
			}

			foreach ( $body['value'] as $user ) {
				if ( is_array( $user ) && ! empty( $user['id'] ) ) {
					$records[] = $this->normalise( $user );
				}
			}

			// Graph returns an absolute URL with its own paging cursor.
			$url = isset( $body['@odata.nextLink'] ) ? (string) $body['@odata.nextLink'] : '';
		}

		return $records;
	}

	/**
	 * GET a Graph URL, retrying transient failures with exponential backoff.
	 *
	 * Retries on 429 (throttled), 5xx, and transport errors. A 401 is retried
	 * exactly once with a fresh token, since the cached one may have been
	 * revoked. 4xx other than 429/401 are permanent and fail immediately --
	 * retrying a 403 just wastes time and makes the throttling worse.
	 *
	 * @param string $url
	 * @param string $token
	 * @return array|\WP_Error
	 */
	private function get_with_retry( $url, $token ) {
		$attempt         = 0;
		$refreshed_token = false;

		while ( true ) {
			++$attempt;
			++$this->request_count;

			$response = wp_remote_get(
				$url,
				array(
					'timeout' => self::HTTP_TIMEOUT,
					'headers' => array(
						'Authorization' => 'Bearer ' . $token,
						'Accept'        => 'application/json',
						// Ask Graph to keep results consistent across pages.
						'ConsistencyLevel' => 'eventual',
					),
				)
			);

			// Transport failure: DNS, TLS, timeout.
			if ( is_wp_error( $response ) ) {
				if ( $attempt >= self::MAX_ATTEMPTS ) {
					return new \WP_Error(
						'entra_sso_graph_unreachable',
						sprintf( 'Graph was unreachable after %d attempts: %s', $attempt, $response->get_error_message() )
					);
				}

				$this->sleep_before_retry( $attempt, null );
				continue;
			}

			$status = (int) wp_remote_retrieve_response_code( $response );

			if ( 200 === $status ) {
				$body = json_decode( wp_remote_retrieve_body( $response ), true );

				if ( ! is_array( $body ) ) {
					return new \WP_Error( 'entra_sso_graph_json', 'Graph returned a response that was not valid JSON.' );
				}

				return $body;
			}

			// The cached token may have been revoked; try once with a new one.
			if ( 401 === $status && ! $refreshed_token ) {
				$refreshed_token = true;

				$fresh = $this->access_token( true );
				if ( is_wp_error( $fresh ) ) {
					return $fresh;
				}

				$token = $fresh;
				++$this->retry_count;
				continue;
			}

			$retryable = ( 429 === $status || $status >= 500 );

			if ( ! $retryable || $attempt >= self::MAX_ATTEMPTS ) {
				return new \WP_Error(
					'entra_sso_graph_http_' . $status,
					sprintf(
						'Graph returned HTTP %d%s. %s',
						$status,
						$attempt > 1 ? sprintf( ' after %d attempts', $attempt ) : '',
						$this->error_detail( $response )
					)
				);
			}

			// Graph tells us how long to wait when it throttles; honour it.
			$retry_after = wp_remote_retrieve_header( $response, 'retry-after' );

			$this->sleep_before_retry( $attempt, is_numeric( $retry_after ) ? (int) $retry_after : null );
		}
	}

	/**
	 * Exponential backoff with full jitter.
	 *
	 * Jitter matters when several sites share a tenant: without it, every client
	 * throttled at the same moment retries at the same moment and the spike
	 * repeats. A Retry-After header always wins over the computed delay.
	 *
	 * @param int      $attempt          1-based.
	 * @param int|null $retry_after_secs Value of the Retry-After header.
	 */
	private function sleep_before_retry( $attempt, $retry_after_secs = null ) {
		++$this->retry_count;

		if ( null !== $retry_after_secs && $retry_after_secs > 0 ) {
			$delay_ms = min( self::MAX_DELAY_MS, $retry_after_secs * 1000 );
		} else {
			$ceiling  = min( self::MAX_DELAY_MS, self::BASE_DELAY_MS * pow( 2, $attempt - 1 ) );
			$delay_ms = wp_rand( (int) ( $ceiling / 2 ), (int) $ceiling );
		}

		Logger::log(
			'warn',
			sprintf( 'Graph request failed; retrying in %d ms (attempt %d of %d).', $delay_ms, $attempt, self::MAX_ATTEMPTS ),
			array( 'delay_ms' => $delay_ms ),
			'sync.retry'
		);

		usleep( $delay_ms * 1000 );
	}

	/**
	 * Pull the human-readable part out of a Graph error body.
	 *
	 * @param array $response
	 * @return string
	 */
	private function error_detail( $response ) {
		$body = json_decode( wp_remote_retrieve_body( $response ), true );

		if ( is_array( $body ) && ! empty( $body['error']['message'] ) ) {
			return trim( strtok( (string) $body['error']['message'], "\r\n" ) );
		}

		return '';
	}

	/**
	 * Map a Graph user onto the directory table's shape.
	 *
	 * @param array $user
	 * @return array
	 */
	private function normalise( array $user ) {
		return array(
			'object_id'           => (string) $user['id'],
			'user_principal_name' => isset( $user['userPrincipalName'] ) ? (string) $user['userPrincipalName'] : '',
			'display_name'        => isset( $user['displayName'] ) ? (string) $user['displayName'] : '',
			'given_name'          => isset( $user['givenName'] ) ? (string) $user['givenName'] : '',
			'surname'             => isset( $user['surname'] ) ? (string) $user['surname'] : '',
			'mail'                => isset( $user['mail'] ) ? (string) $user['mail'] : '',
			'job_title'           => isset( $user['jobTitle'] ) ? (string) $user['jobTitle'] : '',
			'department'          => isset( $user['department'] ) ? (string) $user['department'] : '',
			'office_location'     => isset( $user['officeLocation'] ) ? (string) $user['officeLocation'] : '',
			'mobile_phone'        => isset( $user['mobilePhone'] ) ? (string) $user['mobilePhone'] : '',
			'business_phones'     => isset( $user['businessPhones'] ) ? (array) $user['businessPhones'] : array(),
			'account_enabled'     => ! isset( $user['accountEnabled'] ) || (bool) $user['accountEnabled'],
			'raw'                 => $user,
		);
	}

	/**
	 * Lightweight connectivity check for the admin screen.
	 *
	 * @return array|\WP_Error
	 */
	public function test_connection() {
		$token = $this->access_token( true );
		if ( is_wp_error( $token ) ) {
			return $token;
		}

		$url  = add_query_arg( array( '$top' => 1, '$select' => 'id,displayName' ), $this->graph_base() . '/users' );
		$body = $this->get_with_retry( $url, $token );

		if ( is_wp_error( $body ) ) {
			return $body;
		}

		return array(
			'ok'      => true,
			'message' => 'Graph responded and the application permission is in place.',
		);
	}
}
