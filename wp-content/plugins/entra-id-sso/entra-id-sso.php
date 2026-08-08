<?php
/**
 * Plugin Name:       Entra ID SSO & Directory Sync
 * Description:       Enterprise intranet plugin: OpenID Connect single sign-on against Microsoft Entra ID with directory-driven role mapping, plus a scheduled Microsoft Graph sync into custom database tables with a staff directory shortcode and Gutenberg block.
 * Version:           1.1.0
 * Requires at least: 6.0
 * Requires PHP:      7.4
 * License:           GPL-2.0-or-later
 * Text Domain:       entra-id-sso
 * Domain Path:       /languages
 *
 * @package EntraSSO
 */

/*
 * Domain Path is not optional for a plugin that ships its own translations.
 * WordPress's just-in-time loader only consults WP_LANG_DIR/plugins/ unless this
 * header tells it there is a bundled languages directory to look in. Without it,
 * load_plugin_textdomain() still returns true and a perfectly valid .mo sits in
 * place, translating nothing.
 */

/**
 * ARCHITECTURE
 * ============
 *
 * Three subsystems, deliberately decoupled so each can be reasoned about and
 * tested on its own:
 *
 * 1. Authentication  (class-oidc-client, class-jwt, class-login-handler,
 *                     class-role-mapper, class-user-manager)
 *    OpenID Connect Authorization Code Flow with PKCE. Tokens are validated in
 *    full -- RS256 signature against the tenant's published JWKS, then issuer,
 *    audience, tenant, nonce and expiry. Claims map to WordPress roles on every
 *    sign-in, so the directory stays authoritative.
 *
 * 2. Data           (class-schema, class-directory-repository,
 *                    class-sync-log-repository, class-logger)
 *    All plugin state lives in three custom tables created with dbDelta().
 *    Repositories own every query and use $wpdb->prepare() throughout. Nothing
 *    is stored in post meta: the directory is relational and filtered by
 *    department and name, which meta tables handle badly at scale.
 *
 * 3. Synchronisation (class-graph-client, class-sync-service, class-scheduler)
 *    A WP-Cron job pulls the directory from Microsoft Graph using an app-only
 *    token. The client retries throttled and 5xx responses with exponential
 *    backoff and honours Retry-After. The service uses fetch-then-commit: it
 *    writes nothing until every page has been retrieved, so an API outage
 *    leaves the last good data in place rather than half-replacing it.
 *
 * Presentation (class-directory-display, blocks/) is a thin layer over the
 * repositories. The Gutenberg block is dynamic and shares the shortcode's
 * renderer, so the editor preview and the published page cannot diverge.
 *
 * SECURITY POSTURE
 * ----------------
 * - Every admin write is a POST behind both a nonce and a capability check.
 * - Output is escaped at the point of echo; input is sanitised at the boundary.
 * - Credentials are read from wp-config.php constants in preference to the
 *   database, and are redacted from all logging.
 * - ORDER BY columns come from an allow-list, since identifiers cannot be
 *   parameterised.
 */

namespace EntraSSO;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

define( 'ENTRA_SSO_VERSION', '1.1.0' );
define( 'ENTRA_SSO_FILE', __FILE__ );
define( 'ENTRA_SSO_DIR', plugin_dir_path( __FILE__ ) );
define( 'ENTRA_SSO_URL', plugin_dir_url( __FILE__ ) );

// Data layer.
require_once ENTRA_SSO_DIR . 'includes/class-settings.php';
require_once ENTRA_SSO_DIR . 'includes/class-schema.php';
require_once ENTRA_SSO_DIR . 'includes/class-logger.php';
require_once ENTRA_SSO_DIR . 'includes/class-directory-repository.php';
require_once ENTRA_SSO_DIR . 'includes/class-sync-log-repository.php';

// Authentication.
require_once ENTRA_SSO_DIR . 'includes/class-jwt.php';
require_once ENTRA_SSO_DIR . 'includes/class-oidc-client.php';
require_once ENTRA_SSO_DIR . 'includes/class-role-mapper.php';
require_once ENTRA_SSO_DIR . 'includes/class-user-manager.php';
require_once ENTRA_SSO_DIR . 'includes/class-login-handler.php';

// Synchronisation.
require_once ENTRA_SSO_DIR . 'includes/class-graph-client.php';
require_once ENTRA_SSO_DIR . 'includes/class-sync-service.php';
require_once ENTRA_SSO_DIR . 'includes/class-scheduler.php';

// Presentation.
require_once ENTRA_SSO_DIR . 'includes/class-directory-display.php';
require_once ENTRA_SSO_DIR . 'admin/class-admin.php';
require_once ENTRA_SSO_DIR . 'admin/class-sync-admin.php';
require_once ENTRA_SSO_DIR . 'admin/class-demo-panel.php';

/**
 * Plugin bootstrap.
 */
final class Plugin {

	/** @var Plugin|null */
	private static $instance = null;

	/** @var Login_Handler */
	public $login;

	/** @var Admin */
	public $admin;

	/** @var Sync_Admin */
	public $sync_admin;

	/** @var Demo_Panel */
	public $demo;

	/** @var Scheduler */
	public $scheduler;

	/** @var Directory_Display */
	public $directory;

	public static function instance() {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	private function __construct() {
		$this->login      = new Login_Handler();
		$this->admin      = new Admin();
		$this->sync_admin = new Sync_Admin();
		$this->demo       = new Demo_Panel();
		$this->scheduler  = new Scheduler();
		$this->directory  = new Directory_Display();

		$this->login->register();
		$this->admin->register();
		$this->sync_admin->register();
		$this->demo->register();
		$this->scheduler->register();
		$this->directory->register();

		// Apply pending schema migrations after an update that was installed by
		// overwriting files, where the activation hook never fires.
		add_action( 'plugins_loaded', array( __NAMESPACE__ . '\\Schema', 'maybe_upgrade' ) );

		add_action( 'init', array( $this, 'register_rewrite' ) );
		add_action( 'init', array( $this, 'load_textdomain' ) );
	}

	public function load_textdomain() {
		load_plugin_textdomain( 'entra-id-sso', false, dirname( plugin_basename( ENTRA_SSO_FILE ) ) . '/languages' );
	}

	/**
	 * Pretty callback URL. The handler runs on `init` and does not depend on
	 * this rule having been flushed; the rule only stops the URL 404ing in the
	 * edge case where the handler declines to act.
	 */
	public function register_rewrite() {
		add_rewrite_rule( '^entra-sso/callback/?$', 'index.php?entra_sso=callback', 'top' );
	}

	/**
	 * Activation: create tables, seed settings, schedule the sync.
	 */
	public static function activate() {
		Schema::install();

		$settings = get_option( Settings::OPTION, array() );
		if ( ! is_array( $settings ) ) {
			$settings = array();
		}

		// Generate a one-time emergency bypass key so enabling SSO-only mode can
		// never permanently lock an administrator out of wp-login.php.
		if ( empty( $settings['bypass_key'] ) ) {
			$settings['bypass_key'] = wp_generate_password( 24, false, false );
		}

		update_option( Settings::OPTION, array_merge( Settings::defaults(), $settings ) );

		if ( ! empty( $settings['sync_enabled'] ) ) {
			Scheduler::schedule();
		}

		add_rewrite_rule( '^entra-sso/callback/?$', 'index.php?entra_sso=callback', 'top' );
		flush_rewrite_rules();

		Logger::log( 'info', 'Plugin activated.', array(), 'plugin.activated' );
	}

	/**
	 * Deactivation: stop the scheduled job. Tables and data are left intact --
	 * only uninstall removes them.
	 */
	public static function deactivate() {
		Scheduler::unschedule();
		flush_rewrite_rules();

		Logger::log( 'info', 'Plugin deactivated.', array(), 'plugin.deactivated' );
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
