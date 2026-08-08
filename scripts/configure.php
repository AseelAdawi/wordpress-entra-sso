<?php
/**
 * Post-install configuration, run through WP-CLI:
 *
 *   docker compose run --rm wpcli wp eval-file scripts/configure.php
 *
 * Idempotent -- safe to re-run after changing .env or the mappings below.
 *
 * @package EntraSSO
 */

if ( ! defined( 'WP_CLI' ) || ! WP_CLI ) {
	fwrite( STDERR, "This script must be run through WP-CLI.\n" );
	exit( 1 );
}

/* -------------------------------------------------------------------------
 * 1. Pretty permalinks.
 *
 * This also decides the redirect URI: with pretty permalinks the plugin uses
 * /entra-sso/callback/, which is the value you register in Entra.
 * ---------------------------------------------------------------------- */

if ( '/%postname%/' !== get_option( 'permalink_structure' ) ) {
	global $wp_rewrite;
	$wp_rewrite->set_permalink_structure( '/%postname%/' );
	$wp_rewrite->flush_rules( true );
	WP_CLI::log( 'Permalinks set to /%postname%/.' );
}

/*
 * Write .htaccess ourselves rather than relying on flush_rules( true ).
 *
 * WordPress only emits the rewrite block when got_mod_rewrite() is true, and
 * that requires $GLOBALS['is_apache'] -- which is derived from SERVER_SOFTWARE.
 * Under WP-CLI there is no SERVER_SOFTWARE, so WordPress decides it is not on
 * Apache and writes the BEGIN/END markers with nothing between them. Apache
 * then has no rule sending pretty URLs to index.php, and every page except the
 * front page returns a bare Apache 404.
 *
 * This is silent: flush_rules() reports success, the rewrite_rules option is
 * populated correctly, and WP_Query resolves the page fine. Only the HTTP layer
 * is broken.
 */
$htaccess = ABSPATH . '.htaccess';
$existing = is_file( $htaccess ) ? (string) file_get_contents( $htaccess ) : '';

if ( false === strpos( $existing, 'RewriteRule . /index.php' ) ) {
	$rules = "# BEGIN WordPress\n"
		. "# The directives (lines) between \"BEGIN WordPress\" and \"END WordPress\" are\n"
		. "# dynamically generated, and should only be modified via WordPress filters.\n"
		. "# Any changes to the directives between these markers will be overwritten.\n"
		. "<IfModule mod_rewrite.c>\n"
		. "RewriteEngine On\n"
		. "RewriteRule .* - [E=HTTP_AUTHORIZATION:%{HTTP:Authorization}]\n"
		. "RewriteBase /\n"
		. "RewriteRule ^index\\.php$ - [L]\n"
		. "RewriteCond %{REQUEST_FILENAME} !-f\n"
		. "RewriteCond %{REQUEST_FILENAME} !-d\n"
		. "RewriteRule . /index.php [L]\n"
		. "</IfModule>\n\n"
		. "# END WordPress\n";

	if ( false === file_put_contents( $htaccess, $rules ) ) {
		WP_CLI::warning( 'Could not write .htaccess. Pretty permalinks will 404 until it exists.' );
	} else {
		WP_CLI::log( 'Wrote .htaccess rewrite rules.' );
	}
} else {
	WP_CLI::log( '.htaccess rewrite rules already present.' );
}

/* -------------------------------------------------------------------------
 * 2. SSO settings.
 *
 * Tenant ID, client ID and client secret are deliberately absent: they arrive
 * as wp-config.php constants from .env, so they never touch the database.
 * ---------------------------------------------------------------------- */

$existing = get_option( 'entra_sso_settings', array() );
if ( ! is_array( $existing ) ) {
	$existing = array();
}

// Keep the emergency password-login key stable across re-runs.
$bypass_key = ! empty( $existing['bypass_key'] )
	? $existing['bypass_key']
	: wp_generate_password( 24, false, false );

$admin_login = getenv( 'WP_ADMIN_USER' ) ? getenv( 'WP_ADMIN_USER' ) : 'admin';

$settings = array_merge(
	$existing,
	array(
		'enabled'              => 1,
		'scopes'               => 'openid profile email',
		'button_text'          => 'Sign in with Microsoft',

		'auto_create_users'    => 1,
		'link_by_email'        => 1,

		// Most privileged first -- the first matching rule wins.
		'role_mappings'        => array(
			array( 'source' => 'role', 'value' => 'WordPress.Administrator', 'role' => 'administrator' ),
			array( 'source' => 'role', 'value' => 'WordPress.Editor',        'role' => 'editor' ),
			array( 'source' => 'role', 'value' => 'WordPress.Author',        'role' => 'author' ),
			array( 'source' => 'role', 'value' => 'WordPress.Subscriber',    'role' => 'subscriber' ),
		),
		'default_role'         => 'subscriber',
		'deny_if_no_match'     => 0,
		'sync_role_on_login'   => 1,

		// The local administrator keeps its password and is never re-roled,
		// so a bad mapping can't lock everyone out.
		'excluded_user_logins' => $admin_login,

		'force_sso'            => 0,
		'bypass_key'           => $bypass_key,
		'logout_from_entra'    => 1,
		'post_login_redirect'  => '',
		'debug_logging'        => 1,
	)
);

update_option( 'entra_sso_settings', $settings );
WP_CLI::log( 'SSO settings written.' );

/* -------------------------------------------------------------------------
 * 3. Demo pages.
 * ---------------------------------------------------------------------- */

/**
 * Create a page once, keyed by slug.
 *
 * @param string $slug
 * @param string $title
 * @param string $content
 * @return int Page ID.
 */
function entra_demo_page( $slug, $title, $content ) {
	$existing = get_page_by_path( $slug );
	if ( $existing ) {
		wp_update_post(
			array(
				'ID'           => $existing->ID,
				'post_title'   => $title,
				'post_content' => $content,
			)
		);
		WP_CLI::log( sprintf( 'Updated page "%s".', $slug ) );
		return $existing->ID;
	}

	$id = wp_insert_post(
		array(
			'post_type'    => 'page',
			'post_name'    => $slug,
			'post_title'   => $title,
			'post_content' => $content,
			'post_status'  => 'publish',
		)
	);

	WP_CLI::log( sprintf( 'Created page "%s".', $slug ) );
	return $id;
}

$home_id = entra_demo_page(
	'home',
	'Contoso Intranet',
	implode(
		"\n\n",
		array(
			'<!-- wp:heading {"level":2} --><h2>Welcome</h2><!-- /wp:heading -->',
			'<!-- wp:paragraph --><p>This site authenticates staff through Microsoft Entra ID. There is no separate WordPress password to remember &mdash; sign in with your work account and your permissions are applied automatically from your directory role.</p><!-- /wp:paragraph -->',
			'<!-- wp:shortcode -->[entra_sso_login_button]<!-- /wp:shortcode -->',
			'<!-- wp:heading {"level":3} --><h3>Your session</h3><!-- /wp:heading -->',
			'<!-- wp:paragraph --><p>Once signed in, the table below shows exactly what Entra ID sent and which WordPress role the site derived from it.</p><!-- /wp:paragraph -->',
			'<!-- wp:shortcode -->[entra_sso_userinfo]<!-- /wp:shortcode -->',
			'<!-- wp:shortcode -->[entra_sso_logout_button]<!-- /wp:shortcode -->',
		)
	)
);

entra_demo_page(
	'my-account',
	'My account',
	implode(
		"\n\n",
		array(
			'<!-- wp:paragraph --><p>Identity and role details for the signed-in user, taken from the most recent Entra ID token.</p><!-- /wp:paragraph -->',
			'<!-- wp:shortcode -->[entra_sso_userinfo]<!-- /wp:shortcode -->',
			'<!-- wp:shortcode -->[entra_sso_login_button]<!-- /wp:shortcode -->',
			'<!-- wp:shortcode -->[entra_sso_logout_button]<!-- /wp:shortcode -->',
		)
	)
);

/*
 * Two directory pages on purpose, because they demonstrate different things.
 *
 * /staff-directory/ uses the Gutenberg BLOCK. That is the one to open when
 * someone asks to see the custom block: it appears in the inserter under
 * Widgets, and selecting it opens the settings panel in the sidebar.
 *
 * The block is self-closing in post content because it is dynamic -- save()
 * returns null, so there is no markup to serialise and the renderer runs on
 * every request instead.
 */
entra_demo_page(
	'staff-directory',
	'Staff directory',
	implode(
		"\n\n",
		array(
			'<!-- wp:paragraph --><p>Everyone in the organisation, synced from Microsoft Entra ID. Rendered by the Employee Directory block.</p><!-- /wp:paragraph -->',
			'<!-- wp:entra-sso/employee-directory {"perPage":24,"showSearch":true,"showFilter":true,"orderby":"display_name","order":"ASC"} /-->',
		)
	)
);

// The same renderer, reached through the shortcode instead, for themes and
// page builders that cannot host a block.
entra_demo_page(
	'staff-directory-shortcode',
	'Staff directory (shortcode)',
	implode(
		"\n\n",
		array(
			/*
			 * Bracket characters are entity-encoded so the shortcode name can be
			 * shown as prose. do_shortcode() scans the whole post content and does
			 * not care that the tag sits inside <code> -- writing it literally
			 * executed it with default attributes, rendering a second, unwanted
			 * directory inside the sentence describing it.
			 */
			'<!-- wp:paragraph --><p>The same directory, rendered by the <code>&#91;entra_sso_directory&#93;</code> shortcode rather than the block.</p><!-- /wp:paragraph -->',
			'<!-- wp:shortcode -->[entra_sso_directory per_page="12"]<!-- /wp:shortcode -->',
		)
	)
);

update_option( 'show_on_front', 'page' );
update_option( 'page_on_front', $home_id );
WP_CLI::log( 'Front page set.' );

/* -------------------------------------------------------------------------
 * 4. Report.
 * ---------------------------------------------------------------------- */

WP_CLI::log( '' );
WP_CLI::log( '-------------------------------------------------------------' );
WP_CLI::log( 'Redirect URI to register in Entra ID:' );
WP_CLI::log( '  ' . \EntraSSO\Settings::redirect_uri() );
WP_CLI::log( '' );
WP_CLI::log( 'Emergency password-login URL (store this somewhere safe):' );
WP_CLI::log( '  ' . add_query_arg( 'entra_sso_bypass', $bypass_key, wp_login_url() ) );
WP_CLI::log( '-------------------------------------------------------------' );
