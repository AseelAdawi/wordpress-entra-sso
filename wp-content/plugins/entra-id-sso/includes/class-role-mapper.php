<?php
/**
 * Turns Entra ID token claims into a WordPress role.
 *
 * @package EntraSSO
 */

namespace EntraSSO;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Role_Mapper {

	/**
	 * Claim sources a rule can match against.
	 */
	const SOURCE_APP_ROLE = 'role';
	const SOURCE_GROUP    = 'group';
	const SOURCE_DOMAIN   = 'domain';

	/** @var array */
	private $settings;

	public function __construct( array $settings = null ) {
		$this->settings = null === $settings ? Settings::all() : $settings;
	}

	/**
	 * Decide the WordPress role for a set of claims.
	 *
	 * Rules are evaluated in the order the administrator arranged them and the
	 * first match wins, so "most privileged first" is the intended ordering and
	 * is enforced by the admin UI's sort controls rather than by guessing here.
	 *
	 * @param array $claims
	 * @return array {
	 *     @type string|null $role     WordPress role slug, or null when access is denied.
	 *     @type string      $reason   Human-readable explanation, shown in the log and demo panel.
	 *     @type string      $matched  The claim value that produced the match, if any.
	 * }
	 */
	public function resolve( array $claims ) {
		$rules = $this->rules();

		$app_roles = $this->claim_list( $claims, 'roles' );
		$groups    = $this->claim_list( $claims, 'groups' );
		$domain    = $this->email_domain( $claims );

		foreach ( $rules as $rule ) {
			$value = trim( (string) $rule['value'] );
			if ( '' === $value ) {
				continue;
			}

			$haystack = array();
			switch ( $rule['source'] ) {
				case self::SOURCE_APP_ROLE:
					$haystack = $app_roles;
					break;
				case self::SOURCE_GROUP:
					$haystack = $groups;
					break;
				case self::SOURCE_DOMAIN:
					$haystack = '' === $domain ? array() : array( $domain );
					break;
			}

			foreach ( $haystack as $candidate ) {
				if ( 0 === strcasecmp( trim( (string) $candidate ), $value ) ) {
					return array(
						'role'    => $rule['role'],
						'reason'  => sprintf(
							'Matched %s "%s" -> %s',
							$this->source_label( $rule['source'] ),
							$value,
							$rule['role']
						),
						'matched' => $value,
					);
				}
			}
		}

		if ( ! empty( $this->settings['deny_if_no_match'] ) ) {
			return array(
				'role'    => null,
				'reason'  => 'No role mapping matched and unmatched users are denied access.',
				'matched' => '',
			);
		}

		$default = (string) $this->settings['default_role'];

		return array(
			'role'    => $default,
			'reason'  => sprintf( 'No role mapping matched; assigned the default role "%s".', $default ),
			'matched' => '',
		);
	}

	/**
	 * Normalised, validated rule list.
	 *
	 * @return array
	 */
	public function rules() {
		$raw = isset( $this->settings['role_mappings'] ) ? $this->settings['role_mappings'] : array();
		if ( ! is_array( $raw ) ) {
			return array();
		}

		$valid_roles   = array_keys( self::wp_roles() );
		$valid_sources = array( self::SOURCE_APP_ROLE, self::SOURCE_GROUP, self::SOURCE_DOMAIN );
		$out           = array();

		foreach ( $raw as $rule ) {
			if ( ! is_array( $rule ) || empty( $rule['value'] ) || empty( $rule['role'] ) ) {
				continue;
			}
			$source = isset( $rule['source'] ) ? $rule['source'] : self::SOURCE_APP_ROLE;
			if ( ! in_array( $source, $valid_sources, true ) ) {
				continue;
			}
			if ( ! in_array( $rule['role'], $valid_roles, true ) ) {
				continue;
			}
			$out[] = array(
				'source' => $source,
				'value'  => (string) $rule['value'],
				'role'   => (string) $rule['role'],
			);
		}

		return $out;
	}

	/**
	 * Read a claim that may arrive as a string or an array.
	 *
	 * @param array  $claims
	 * @param string $key
	 * @return array
	 */
	private function claim_list( array $claims, $key ) {
		if ( ! isset( $claims[ $key ] ) ) {
			return array();
		}
		$value = $claims[ $key ];
		if ( is_string( $value ) ) {
			return array( $value );
		}
		if ( is_array( $value ) ) {
			return array_values( array_filter( $value, 'is_scalar' ) );
		}
		return array();
	}

	/**
	 * @param array $claims
	 * @return string
	 */
	private function email_domain( array $claims ) {
		$email = User_Manager::email_from_claims( $claims );
		if ( '' === $email || false === strpos( $email, '@' ) ) {
			return '';
		}
		return strtolower( substr( strrchr( $email, '@' ), 1 ) );
	}

	/**
	 * @param string $source
	 * @return string
	 */
	private function source_label( $source ) {
		switch ( $source ) {
			case self::SOURCE_GROUP:
				return 'group';
			case self::SOURCE_DOMAIN:
				return 'email domain';
			default:
				return 'app role';
		}
	}

	/**
	 * Roles this site can assign, slug => display name.
	 *
	 * @return array
	 */
	public static function wp_roles() {
		if ( ! function_exists( 'wp_roles' ) ) {
			return array();
		}
		$names = wp_roles()->get_names();
		return is_array( $names ) ? $names : array();
	}

	/**
	 * Source options for the admin UI.
	 *
	 * @return array
	 */
	public static function sources() {
		return array(
			self::SOURCE_APP_ROLE => 'Entra app role (roles claim)',
			self::SOURCE_GROUP    => 'Entra group object ID (groups claim)',
			self::SOURCE_DOMAIN   => 'Email domain',
		);
	}
}
