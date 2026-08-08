<?php
/**
 * Front-end display of the synced directory.
 *
 * The shortcode and the Gutenberg block share one renderer, so the editor
 * preview and the published page can never drift apart. The block is dynamic
 * (server-rendered through a render_callback) rather than saving markup into
 * post content -- directory data changes on every sync, and markup frozen at
 * save time would go stale immediately.
 *
 * @package EntraSSO
 */

namespace EntraSSO;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Directory_Display {

	const BLOCK_NAME  = 'entra-sso/employee-directory';
	const SCRIPT_HANDLE = 'entra-sso-directory-block';
	const STYLE_HANDLE  = 'entra-sso-directory';

	public function register() {
		add_action( 'init', array( $this, 'register_block' ) );
		add_action( 'wp_enqueue_scripts', array( $this, 'register_styles' ) );
		add_shortcode( 'entra_sso_directory', array( $this, 'render_shortcode' ) );
	}

	public function register_styles() {
		wp_register_style( self::STYLE_HANDLE, ENTRA_SSO_URL . 'assets/directory.css', array(), ENTRA_SSO_VERSION );
	}

	/**
	 * Register the block type and its editor script.
	 */
	public function register_block() {
		if ( ! function_exists( 'register_block_type' ) ) {
			return; // Classic editor only; the shortcode still works.
		}

		wp_register_style( self::STYLE_HANDLE, ENTRA_SSO_URL . 'assets/directory.css', array(), ENTRA_SSO_VERSION );

		// Registered by hand rather than through a build step, so the plugin
		// stays a drop-in with no npm toolchain.
		wp_register_script(
			self::SCRIPT_HANDLE,
			ENTRA_SSO_URL . 'blocks/employee-directory/index.js',
			array( 'wp-blocks', 'wp-element', 'wp-block-editor', 'wp-components', 'wp-server-side-render', 'wp-i18n' ),
			ENTRA_SSO_VERSION,
			true
		);

		register_block_type(
			ENTRA_SSO_DIR . 'blocks/employee-directory',
			array(
				'render_callback' => array( $this, 'render_block' ),
			)
		);
	}

	/**
	 * Default attributes shared by both entry points.
	 *
	 * @return array
	 */
	private function defaults() {
		return array(
			'department'  => '',
			'perPage'     => 24,
			'showSearch'  => true,
			'showFilter'  => true,
			'orderby'     => 'display_name',
			'order'       => 'ASC',
		);
	}

	/**
	 * Shortcode entry point.
	 *
	 * @param array $atts
	 * @return string
	 */
	public function render_shortcode( $atts = array() ) {
		$atts = shortcode_atts(
			array(
				'department'  => '',
				'per_page'    => 24,
				'show_search' => 'yes',
				'show_filter' => 'yes',
				'orderby'     => 'display_name',
				'order'       => 'ASC',
			),
			$atts,
			'entra_sso_directory'
		);

		return $this->render(
			array(
				'department' => (string) $atts['department'],
				'perPage'    => (int) $atts['per_page'],
				'showSearch' => in_array( strtolower( (string) $atts['show_search'] ), array( 'yes', 'true', '1' ), true ),
				'showFilter' => in_array( strtolower( (string) $atts['show_filter'] ), array( 'yes', 'true', '1' ), true ),
				'orderby'    => (string) $atts['orderby'],
				'order'      => (string) $atts['order'],
			)
		);
	}

	/**
	 * Block entry point.
	 *
	 * Wraps the shared output in get_block_wrapper_attributes(), which is what
	 * emits the generated block class and applies the editor's own settings.
	 * Without it the `align` support declared in block.json has nothing to
	 * attach to, and wide/full alignment silently does nothing.
	 *
	 * @param array $attributes
	 * @return string
	 */
	public function render_block( $attributes = array() ) {
		$inner = $this->render( is_array( $attributes ) ? $attributes : array() );

		if ( '' === trim( $inner ) ) {
			return '';
		}

		return sprintf(
			'<div %s>%s</div>',
			get_block_wrapper_attributes(),
			$inner
		);
	}

	/**
	 * Shared renderer.
	 *
	 * @param array $attributes
	 * @return string
	 */
	private function render( array $attributes ) {
		$attributes = wp_parse_args( $attributes, $this->defaults() );

		if ( Settings::get( 'directory_require_login' ) && ! is_user_logged_in() ) {
			return sprintf(
				'<div class="entra-directory entra-directory--notice"><p>%s</p></div>',
				esc_html__( 'Please sign in to view the staff directory.', 'entra-id-sso' )
			);
		}

		if ( ! Schema::tables_exist() ) {
			return $this->notice( __( 'The directory is not available yet.', 'entra-id-sso' ) );
		}

		wp_enqueue_style( self::STYLE_HANDLE );

		$repo = new Directory_Repository();

		// Front-end filter state. Read-only navigation, so no nonce is needed --
		// but everything is still sanitised before it reaches a query.
		// phpcs:disable WordPress.Security.NonceVerification.Recommended
		$search = isset( $_GET['edir_s'] ) ? sanitize_text_field( wp_unslash( $_GET['edir_s'] ) ) : '';
		$dept   = isset( $_GET['edir_dept'] ) ? sanitize_text_field( wp_unslash( $_GET['edir_dept'] ) ) : (string) $attributes['department'];
		$paged  = isset( $_GET['edir_page'] ) ? max( 1, absint( $_GET['edir_page'] ) ) : 1;
		// phpcs:enable WordPress.Security.NonceVerification.Recommended

		$per_page = max( 1, min( 100, (int) $attributes['perPage'] ) );

		$query_args = array(
			'search'       => $search,
			'department'   => $dept,
			'enabled_only' => true,
			'orderby'      => (string) $attributes['orderby'],
			'order'        => (string) $attributes['order'],
			'per_page'     => $per_page,
			'page'         => $paged,
		);

		$people = $repo->query( $query_args );
		$total  = $repo->count( $query_args );

		ob_start();
		?>
		<div class="entra-directory">
			<?php if ( ! empty( $attributes['showSearch'] ) || ! empty( $attributes['showFilter'] ) ) : ?>
				<form class="entra-directory__filters" method="get">
					<?php
					// Preserve any unrelated query args already on the URL.
					foreach ( $this->passthrough_query_args() as $key => $value ) {
						printf(
							'<input type="hidden" name="%s" value="%s">',
							esc_attr( $key ),
							esc_attr( $value )
						);
					}
					?>

					<?php if ( ! empty( $attributes['showSearch'] ) ) : ?>
						<label class="screen-reader-text" for="edir_s"><?php esc_html_e( 'Search the directory', 'entra-id-sso' ); ?></label>
						<input type="search" id="edir_s" name="edir_s" value="<?php echo esc_attr( $search ); ?>"
							placeholder="<?php esc_attr_e( 'Search by name, role or email', 'entra-id-sso' ); ?>">
					<?php endif; ?>

					<?php
					if ( ! empty( $attributes['showFilter'] ) ) :
						$departments = $repo->departments();
						if ( $departments ) :
							?>
							<label class="screen-reader-text" for="edir_dept"><?php esc_html_e( 'Filter by department', 'entra-id-sso' ); ?></label>
							<select id="edir_dept" name="edir_dept">
								<option value=""><?php esc_html_e( 'All departments', 'entra-id-sso' ); ?></option>
								<?php foreach ( $departments as $department ) : ?>
									<option value="<?php echo esc_attr( $department ); ?>" <?php selected( $dept, $department ); ?>>
										<?php echo esc_html( $department ); ?>
									</option>
								<?php endforeach; ?>
							</select>
							<?php
						endif;
					endif;
					?>

					<button type="submit" class="entra-directory__submit"><?php esc_html_e( 'Search', 'entra-id-sso' ); ?></button>
				</form>
			<?php endif; ?>

			<p class="entra-directory__count">
				<?php
				printf(
					/* translators: %s: number of people found. */
					esc_html( _n( '%s person', '%s people', $total, 'entra-id-sso' ) ),
					esc_html( number_format_i18n( $total ) )
				);
				?>
			</p>

			<?php if ( empty( $people ) ) : ?>
				<p class="entra-directory__empty"><?php esc_html_e( 'No one matched that search.', 'entra-id-sso' ); ?></p>
			<?php else : ?>
				<ul class="entra-directory__grid">
					<?php foreach ( $people as $person ) : ?>
						<li class="entra-directory__card">
							<span class="entra-directory__avatar" aria-hidden="true"><?php echo esc_html( $this->initials( $person['display_name'] ) ); ?></span>
							<span class="entra-directory__name"><?php echo esc_html( $person['display_name'] ); ?></span>
							<?php if ( $person['job_title'] ) : ?>
								<span class="entra-directory__title"><?php echo esc_html( $person['job_title'] ); ?></span>
							<?php endif; ?>
							<?php if ( $person['department'] ) : ?>
								<span class="entra-directory__dept"><?php echo esc_html( $person['department'] ); ?></span>
							<?php endif; ?>
							<?php if ( $person['mail'] ) : ?>
								<a class="entra-directory__mail" href="<?php echo esc_url( 'mailto:' . $person['mail'] ); ?>"><?php echo esc_html( $person['mail'] ); ?></a>
							<?php endif; ?>
							<?php if ( $person['office_location'] ) : ?>
								<span class="entra-directory__office"><?php echo esc_html( $person['office_location'] ); ?></span>
							<?php endif; ?>
						</li>
					<?php endforeach; ?>
				</ul>

				<?php $this->render_pagination( $total, $per_page, $paged ); ?>
			<?php endif; ?>
		</div>
		<?php
		return (string) ob_get_clean();
	}

	/**
	 * Query args to carry through the filter form, so submitting it does not
	 * drop the visitor off a paginated archive or lose unrelated parameters.
	 *
	 * @return array
	 */
	private function passthrough_query_args() {
		$skip = array( 'edir_s', 'edir_dept', 'edir_page' );
		$out  = array();

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		foreach ( (array) $_GET as $key => $value ) {
			$key = sanitize_key( $key );

			if ( in_array( $key, $skip, true ) || ! is_scalar( $value ) ) {
				continue;
			}

			$out[ $key ] = sanitize_text_field( wp_unslash( $value ) );
		}

		return $out;
	}

	/**
	 * @param int $total
	 * @param int $per_page
	 * @param int $current
	 */
	private function render_pagination( $total, $per_page, $current ) {
		$pages = (int) ceil( $total / max( 1, $per_page ) );

		if ( $pages < 2 ) {
			return;
		}

		$links = paginate_links(
			array
			(
				'base'      => add_query_arg( 'edir_page', '%#%' ),
				'format'    => '',
				'current'   => $current,
				'total'     => $pages,
				'prev_text' => __( 'Previous', 'entra-id-sso' ),
				'next_text' => __( 'Next', 'entra-id-sso' ),
				'type'      => 'array',
			)
		);

		if ( empty( $links ) ) {
			return;
		}

		echo '<nav class="entra-directory__pagination" aria-label="' . esc_attr__( 'Directory pages', 'entra-id-sso' ) . '"><ul>';
		foreach ( $links as $link ) {
			// paginate_links() returns pre-escaped anchor markup.
			echo '<li>' . wp_kses_post( $link ) . '</li>';
		}
		echo '</ul></nav>';
	}

	/**
	 * @param string $message
	 * @return string
	 */
	private function notice( $message ) {
		return sprintf(
			'<div class="entra-directory entra-directory--notice"><p>%s</p></div>',
			esc_html( $message )
		);
	}

	/**
	 * Initials for the placeholder avatar.
	 *
	 * Graph photos are a per-user request and would mean thousands of calls per
	 * sync, so the directory shows initials instead.
	 *
	 * @param string $name
	 * @return string
	 */
	private function initials( $name ) {
		$name = trim( (string) $name );

		if ( '' === $name ) {
			return '?';
		}

		$parts    = preg_split( '/\s+/', $name );
		$initials = '';

		foreach ( $parts as $part ) {
			$first = mb_substr( $part, 0, 1 );
			if ( '' !== $first ) {
				$initials .= mb_strtoupper( $first );
			}
			if ( mb_strlen( $initials ) >= 2 ) {
				break;
			}
		}

		return $initials;
	}
}
