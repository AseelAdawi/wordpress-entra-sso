<?php
/**
 * Small ring-buffer logger.
 *
 * Keeps the last N events in an option so they can be shown in the admin screen.
 * That matters for the demo recording: the reviewer can see the flow's decisions
 * on screen rather than having to trust a claim about them.
 *
 * @package EntraSSO
 */

namespace EntraSSO;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Logger {

	const OPTION = 'entra_sso_log';
	const LIMIT  = 100;

	/**
	 * Claim names that must never be written to the log verbatim.
	 */
	const REDACT = array( 'client_secret', 'code', 'code_verifier', 'id_token', 'access_token', 'refresh_token' );

	/**
	 * @param string $level   info|warn|error
	 * @param string $message
	 * @param array  $context
	 */
	public static function log( $level, $message, array $context = array() ) {
		if ( 'error' !== $level && ! Settings::get( 'debug_logging' ) ) {
			return;
		}

		$entries = get_option( self::OPTION, array() );
		if ( ! is_array( $entries ) ) {
			$entries = array();
		}

		$entries[] = array(
			'time'    => time(),
			'level'   => $level,
			'message' => $message,
			'context' => self::redact( $context ),
		);

		if ( count( $entries ) > self::LIMIT ) {
			$entries = array_slice( $entries, -self::LIMIT );
		}

		update_option( self::OPTION, $entries, false );

		if ( defined( 'WP_DEBUG' ) && WP_DEBUG && 'error' === $level ) {
			error_log( '[entra-id-sso] ' . $message ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
		}
	}

	/**
	 * Strip anything credential-shaped out of a context array before storing it.
	 *
	 * @param array $context
	 * @return array
	 */
	private static function redact( array $context ) {
		foreach ( $context as $key => $value ) {
			if ( in_array( strtolower( (string) $key ), self::REDACT, true ) ) {
				$context[ $key ] = '[redacted]';
			} elseif ( is_array( $value ) ) {
				$context[ $key ] = self::redact( $value );
			}
		}
		return $context;
	}

	/**
	 * @return array Newest first.
	 */
	public static function entries() {
		$entries = get_option( self::OPTION, array() );
		if ( ! is_array( $entries ) ) {
			return array();
		}
		return array_reverse( $entries );
	}

	public static function clear() {
		delete_option( self::OPTION );
	}
}
