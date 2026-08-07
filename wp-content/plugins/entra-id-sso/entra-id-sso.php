<?php
/**
 * Plugin Name:       Entra ID SSO
 * Description:       Single Sign-On for WordPress via Microsoft Entra ID (Azure AD), using the OpenID Connect Authorization Code Flow with PKCE. Maps Entra app roles and security groups onto WordPress roles on every login.
 * Version:           1.0.0
 * Requires at least: 6.0
 * Requires PHP:      7.4
 * License:           GPL-2.0-or-later
 * Text Domain:       entra-id-sso
 *
 * @package EntraSSO
 */

namespace EntraSSO;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

define( 'ENTRA_SSO_VERSION', '1.0.0' );
define( 'ENTRA_SSO_FILE', __FILE__ );
define( 'ENTRA_SSO_DIR', plugin_dir_path( __FILE__ ) );
define( 'ENTRA_SSO_URL', plugin_dir_url( __FILE__ ) );

require_once ENTRA_SSO_DIR . 'includes/class-settings.php';
require_once ENTRA_SSO_DIR . 'includes/class-logger.php';
require_once ENTRA_SSO_DIR . 'includes/class-jwt.php';
require_once ENTRA_SSO_DIR . 'includes/class-oidc-client.php';
require_once ENTRA_SSO_DIR . 'includes/class-role-mapper.php';
require_once ENTRA_SSO_DIR . 'includes/class-user-manager.php';
require_once ENTRA_SSO_DIR . 'includes/class-login-handler.php';
require_once ENTRA_SSO_DIR . 'admin/class-admin.php';
require_once ENTRA_SSO_DIR . 'admin/class-demo-panel.php';

/**
 * Plugin bootstrap. Wires the pieces together and owns activation/deactivation.
 */
final class Plugin {

	/** @var Plugin|null */
	private static $instance = null;

	/** @var Login_Handler */
	public $login;

	/** @var Admin */
	public $admin;

	/** @var Demo_Panel */
	public $demo;

	public static function instance() {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	private function __construct() {
		$this->login = new Login_Handler();
		$this->admin = new Admin();
		$this->demo  = new Demo_Panel();

		$this->login->register();
		$this->admin->register();
		$this->demo->register();

		add_action( 'init', array( $this, 'register_rewrite' ) );
	}

	/**
	 * Pretty callback URL. The handler itself runs on `init` and does not depend
	 * on this rule having been flushed -- the rule only keeps the URL from 404ing
	 * in the edge case where the handler declines to act.
	 */
	public function register_rewrite() {
		add_rewrite_rule( '^entra-sso/callback/?$', 'index.php?entra_sso=callback', 'top' );
	}

	public static function activate() {
		$settings = get_option( Settings::OPTION, array() );
		if ( ! is_array( $settings ) ) {
			$settings = array();
		}

		// Generate a one-time emergency bypass key so enabling "force SSO" can
		// never permanently lock an administrator out of wp-login.php.
		if ( empty( $settings['bypass_key'] ) ) {
			$settings['bypass_key'] = wp_generate_password( 24, false, false );
		}

		update_option( Settings::OPTION, array_merge( Settings::defaults(), $settings ) );

		add_rewrite_rule( '^entra-sso/callback/?$', 'index.php?entra_sso=callback', 'top' );
		flush_rewrite_rules();

		Logger::log( 'info', 'Plugin activated.' );
	}

	public static function deactivate() {
		flush_rewrite_rules();
		Logger::log( 'info', 'Plugin deactivated.' );
	}
}

add_filter(
	'query_vars',
	function ( $vars ) {
		$vars[] = 'entra_sso';
		return $vars;
	}
);

register_activation_hook( __FILE__, array( __NAMESPACE__ . '\\Plugin', 'activate' ) );
register_deactivation_hook( __FILE__, array( __NAMESPACE__ . '\\Plugin', 'deactivate' ) );

Plugin::instance();
