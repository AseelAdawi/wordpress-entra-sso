<?php
/**
 * Mock Microsoft Graph API.
 *
 * A stand-in for graph.microsoft.com and login.microsoftonline.com that speaks
 * enough of the real protocol for the plugin's sync to run against it
 * unmodified: the client-credentials token grant, /v1.0/users with $select and
 * $top, and @odata.nextLink paging.
 *
 * It exists for two reasons.
 *
 * 1. The sync can be exercised end to end without an Entra tenant. The plugin
 *    genuinely issues HTTP requests, pages through results and writes rows --
 *    nothing is stubbed inside the plugin itself.
 *
 * 2. Failure handling can be demonstrated on demand. You cannot take Microsoft
 *    Graph offline to prove your retry logic works, and an outage you cannot
 *    reproduce is one you cannot show or test.
 *
 * NOT FOR PRODUCTION. It performs no real authentication: any client ID and
 * secret are accepted. It is bound to the Docker network for local use.
 *
 * Served by:  php -S 0.0.0.0:8081 router.php
 */

declare( strict_types=1 );

const STATE_FILE = '/tmp/mock-graph-state.json';

/** Departments used to generate the fake directory. */
const DEPARTMENTS = array(
	'Engineering',
	'Finance',
	'People & Culture',
	'Marketing',
	'Operations',
	'Customer Support',
);

/* -------------------------------------------------------------------------
 * State
 * ---------------------------------------------------------------------- */

/**
 * @return array
 */
function state(): array {
	$defaults = array(
		'mode'            => 'ok',
		'user_count'      => 57,
		'throttle_budget' => 0,
		'latency_ms'      => 0,
	);

	if ( ! is_file( STATE_FILE ) ) {
		return $defaults;
	}

	$raw = json_decode( (string) file_get_contents( STATE_FILE ), true );

	return is_array( $raw ) ? array_merge( $defaults, $raw ) : $defaults;
}

/**
 * @param array $changes
 * @return array
 */
function set_state( array $changes ): array {
	$next = array_merge( state(), $changes );
	file_put_contents( STATE_FILE, json_encode( $next ) );
	return $next;
}

/**
 * @param int   $status
 * @param array $body
 * @param array $headers
 */
function respond( int $status, array $body, array $headers = array() ): void {
	http_response_code( $status );
	header( 'Content-Type: application/json' );

	foreach ( $headers as $name => $value ) {
		header( $name . ': ' . $value );
	}

	echo json_encode( $body, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES );
	exit;
}

/**
 * Write a line to the server log so the recording can show requests arriving.
 *
 * @param string $message
 */
function log_line( string $message ): void {
	error_log( sprintf( '[mock-graph] %s', $message ) );
}

/* -------------------------------------------------------------------------
 * Fake directory
 * ---------------------------------------------------------------------- */

/**
 * Deterministic set of people. The same input always produces the same
 * directory, so a re-run shows "updated" rather than churn.
 *
 * @param int $count
 * @return array
 */
function directory( int $count ): array {
	$first = array(
		'Ada', 'Grace', 'Katherine', 'Alan', 'Edsger', 'Barbara', 'Donald', 'Margaret',
		'Linus', 'Radia', 'Tim', 'Anita', 'Vint', 'Shafi', 'Ken', 'Frances',
		'Dennis', 'Jean', 'Bjarne', 'Adele',
	);
	$last = array(
		'Lovelace', 'Hopper', 'Johnson', 'Turing', 'Dijkstra', 'Liskov', 'Knuth', 'Hamilton',
		'Torvalds', 'Perlman', 'Berners-Lee', 'Borg', 'Cerf', 'Goldwasser', 'Thompson', 'Allen',
		'Ritchie', 'Bartik', 'Stroustrup', 'Goldberg',
	);
	$titles = array(
		'Software Engineer', 'Senior Engineer', 'Principal Engineer', 'Engineering Manager',
		'Financial Analyst', 'Controller', 'People Partner', 'Recruiter',
		'Marketing Manager', 'Content Strategist', 'Operations Lead', 'Support Specialist',
	);
	$offices = array( 'London', 'Manchester', 'Dublin', 'Remote' );

	$people = array();

	for ( $i = 0; $i < $count; $i++ ) {
		$given   = $first[ $i % count( $first ) ];
		$surname = $last[ (int) ( $i / 3 ) % count( $last ) ];
		$name    = $given . ' ' . $surname;

		// Stable, GUID-shaped identifier derived from the index.
		$hash = md5( 'mock-user-' . $i );
		$oid  = sprintf(
			'%s-%s-%s-%s-%s',
			substr( $hash, 0, 8 ),
			substr( $hash, 8, 4 ),
			substr( $hash, 12, 4 ),
			substr( $hash, 16, 4 ),
			substr( $hash, 20, 12 )
		);

		$upn = strtolower( $given . '.' . str_replace( array( ' ', '-' ), '', $surname ) . $i . '@contoso.example' );

		$people[] = array(
			'id'                => $oid,
			'userPrincipalName' => $upn,
			'displayName'       => $name,
			'givenName'         => $given,
			'surname'           => $surname,
			'mail'              => $upn,
			'jobTitle'          => $titles[ $i % count( $titles ) ],
			'department'        => DEPARTMENTS[ $i % count( DEPARTMENTS ) ],
			'officeLocation'    => $offices[ $i % count( $offices ) ],
			'mobilePhone'       => sprintf( '+44 7700 %06d', 900000 + $i ),
			'businessPhones'    => array( sprintf( '+44 20 7946 %04d', 1000 + $i ) ),
			'accountEnabled'    => true,
		);
	}

	return $people;
}

/* -------------------------------------------------------------------------
 * Routing
 * ---------------------------------------------------------------------- */

$path   = (string) parse_url( $_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH );
$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
$state  = state();

log_line( sprintf( '%s %s (mode=%s)', $method, $_SERVER['REQUEST_URI'] ?? '', $state['mode'] ) );

/* --- Control plane -------------------------------------------------------
 * Not part of Graph. Lets the demo flip the API between healthy and broken
 * without restarting anything.
 */
if ( '/_control' === $path ) {
	$mode = $_GET['mode'] ?? '';

	$allowed = array( 'ok', 'down', 'throttle', 'empty', 'slow' );

	if ( ! in_array( $mode, $allowed, true ) ) {
		respond(
			400,
			array(
				'error'   => 'unknown mode',
				'allowed' => $allowed,
				'current' => state(),
			)
		);
	}

	$changes = array( 'mode' => $mode );

	if ( isset( $_GET['users'] ) ) {
		$changes['user_count'] = max( 0, min( 5000, (int) $_GET['users'] ) );
	}

	// How many requests should be throttled before letting one through, so the
	// backoff can be shown recovering rather than just failing.
	if ( 'throttle' === $mode ) {
		$changes['throttle_budget'] = isset( $_GET['budget'] ) ? max( 1, (int) $_GET['budget'] ) : 2;
	}

	if ( 'slow' === $mode ) {
		$changes['latency_ms'] = isset( $_GET['ms'] ) ? max( 0, (int) $_GET['ms'] ) : 3000;
	}

	respond( 200, array( 'ok' => true, 'state' => set_state( $changes ) ) );
}

if ( '/_state' === $path ) {
	respond( 200, $state );
}

if ( '/_health' === $path ) {
	respond( 200, array( 'ok' => true ) );
}

/* --- Token endpoint ------------------------------------------------------
 * Matches /{tenant}/oauth2/v2.0/token. Accepts anything: this is a stub, and
 * the plugin's own credential handling is not what it is here to exercise.
 */
if ( preg_match( '#^/[^/]+/oauth2/v2\.0/token$#', $path ) ) {
	if ( 'down' === $state['mode'] ) {
		log_line( 'token endpoint refusing: mode=down' );
		respond(
			503,
			array(
				'error'             => 'temporarily_unavailable',
				'error_description' => 'AADSTS90033: A transient error has occurred. Please try again.',
			)
		);
	}

	respond(
		200,
		array(
			'token_type'   => 'Bearer',
			'expires_in'   => 3599,
			'access_token' => 'mock.' . bin2hex( random_bytes( 16 ) ),
		)
	);
}

/* --- Users -------------------------------------------------------------- */

if ( preg_match( '#^/(v1\.0|beta)/users$#', $path ) ) {

	// Authorization is required even though its value is not checked, so a
	// client that forgets the header still fails here rather than silently
	// appearing to work.
	$headers = function_exists( 'getallheaders' ) ? array_change_key_case( getallheaders(), CASE_LOWER ) : array();

	if ( empty( $headers['authorization'] ) ) {
		respond(
			401,
			array(
				'error' => array(
					'code'    => 'InvalidAuthenticationToken',
					'message' => 'Access token is empty.',
				),
			)
		);
	}

	if ( 'down' === $state['mode'] ) {
		log_line( 'users endpoint refusing: mode=down' );
		respond(
			503,
			array(
				'error' => array(
					'code'    => 'serviceNotAvailable',
					'message' => 'Service is temporarily unavailable. Please try again later.',
				),
			),
			array( 'Retry-After' => '1' )
		);
	}

	if ( 'throttle' === $state['mode'] && (int) $state['throttle_budget'] > 0 ) {
		set_state( array( 'throttle_budget' => (int) $state['throttle_budget'] - 1 ) );

		log_line( sprintf( 'throttling, %d left in budget', (int) $state['throttle_budget'] - 1 ) );

		respond(
			429,
			array(
				'error' => array(
					'code'    => 'activityLimitReached',
					'message' => 'Too many requests. Please retry after the specified interval.',
				),
			),
			array( 'Retry-After' => '2' )
		);
	}

	if ( (int) $state['latency_ms'] > 0 ) {
		usleep( (int) $state['latency_ms'] * 1000 );
	}

	$count = 'empty' === $state['mode'] ? 0 : (int) $state['user_count'];
	$all   = directory( $count );

	$top  = isset( $_GET['$top'] ) ? max( 1, min( 999, (int) $_GET['$top'] ) ) : 100;
	$skip = isset( $_GET['$skiptoken'] ) ? max( 0, (int) $_GET['$skiptoken'] ) : 0;

	$page = array_slice( $all, $skip, $top );
	$next = $skip + $top;

	$body = array(
		'@odata.context' => 'https://graph.microsoft.com/v1.0/$metadata#users',
		'value'          => $page,
	);

	// Paging: hand back an absolute URL exactly as Graph does.
	if ( $next < count( $all ) ) {
		$host = $_SERVER['HTTP_HOST'] ?? 'mock-graph:8081';
		$body['@odata.nextLink'] = sprintf(
			'http://%s%s?$top=%d&$skiptoken=%d',
			$host,
			$path,
			$top,
			$next
		);
	}

	log_line( sprintf( 'returning %d user(s), skip=%d, more=%s', count( $page ), $skip, isset( $body['@odata.nextLink'] ) ? 'yes' : 'no' ) );

	respond( 200, $body );
}

/* --- Fallback ----------------------------------------------------------- */

respond(
	404,
	array(
		'error' => array(
			'code'    => 'ResourceNotFound',
			'message' => sprintf( 'The mock Graph API does not implement %s.', $path ),
		),
	)
);
