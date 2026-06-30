<?php
defined( 'ABSPATH' ) || exit;

class ADCT_LLMS_Admin {

	public static function init() {
		add_action( 'admin_menu', array( __CLASS__, 'register_menu' ) );
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'enqueue_assets' ) );
		add_action( 'admin_post_adct_llms_save_settings', array( __CLASS__, 'handle_save' ) );
		add_action( 'admin_post_adct_llms_disable_yoast', array( __CLASS__, 'handle_disable_yoast' ) );
		add_action( 'wp_ajax_adct_llms_regenerate', array( __CLASS__, 'ajax_regenerate' ) );
		add_action( 'wp_ajax_adct_llms_preview', array( __CLASS__, 'ajax_preview' ) );
		add_action( 'admin_notices', array( __CLASS__, 'maybe_show_setup_notice' ) );
	}

	public static function register_menu() {
		add_options_page(
			__( 'LLM Index', 'adct-llm-index' ),
			__( 'LLM Index', 'adct-llm-index' ),
			'manage_options',
			'adct-llm-index',
			array( __CLASS__, 'render_page' )
		);
	}

	public static function enqueue_assets( $hook ) {
		if ( 'settings_page_adct-llm-index' !== $hook ) {
			return;
		}

		wp_enqueue_style(
			'adct-llms-admin',
			ADCT_LLMS_URL . 'assets/admin.css',
			array(),
			ADCT_LLMS_VERSION
		);

		wp_enqueue_script(
			'adct-llms-admin',
			ADCT_LLMS_URL . 'assets/admin.js',
			array( 'jquery' ),
			ADCT_LLMS_VERSION,
			true
		);

		wp_localize_script(
			'adct-llms-admin',
			'adctLlmsAdmin',
			array(
				'ajaxUrl' => admin_url( 'admin-ajax.php' ),
				'nonce'   => wp_create_nonce( 'adct_llms_admin' ),
				'i18n'    => array(
					'generating' => __( 'Generating…', 'adct-llm-index' ),
					'done'       => __( 'Files generated.', 'adct-llm-index' ),
					'error'      => __( 'Generation failed.', 'adct-llm-index' ),
				),
			)
		);
	}

	public static function handle_disable_yoast() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Unauthorized', 'adct-llm-index' ) );
		}

		check_admin_referer( 'adct_llms_disable_yoast' );
		ADCT_LLMS_Yoast::disable_llms_txt();

		wp_safe_redirect(
			add_query_arg(
				array(
					'page' => 'adct-llm-index',
					'tab'     => 'tools',
					'updated' => '1',
				),
				admin_url( 'options-general.php' )
			)
		);
		exit;
	}

	public static function maybe_show_setup_notice() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}

		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		if ( $screen && 'settings_page_adct-llm-index' === $screen->id ) {
			return;
		}

		$checklist = ADCT_LLMS_Activator::get_setup_checklist();
		$pending   = array_filter(
			$checklist,
			static function ( $item ) {
				return empty( $item['done'] );
			}
		);

		if ( empty( $pending ) ) {
			return;
		}

		$url = admin_url( 'options-general.php?page=adct-llm-index&tab=tools' );
		echo '<div class="notice notice-info"><p>';
		printf(
			/* translators: %s: settings URL */
			esc_html__( 'ADCT LLM Index setup is incomplete (%1$d steps remaining). %2$sOpen setup checklist%3$s.', 'adct-llm-index' ),
			count( $pending ),
			'<a href="' . esc_url( $url ) . '">',
			'</a>'
		);
		echo '</p></div>';
	}

	public static function handle_save() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Unauthorized', 'adct-llm-index' ) );
		}

		check_admin_referer( 'adct_llms_save_settings' );

		$raw_input = filter_input( INPUT_POST, 'adct_llms', FILTER_DEFAULT, FILTER_REQUIRE_ARRAY );
		$raw       = is_array( $raw_input ) ? wp_unslash( $raw_input ) : array();

		if ( ! empty( $_POST['adct_llms_generate_summary'] ) ) {
			$preview_settings    = ADCT_LLMS_Settings::sanitize( ADCT_LLMS_Settings::preprocess_form( $raw ) );
			$raw['site_summary'] = self::build_auto_summary( $preview_settings );
		}

		ADCT_LLMS_Settings::update( $raw );
		ADCT_LLMS_Cron::reschedule();

		$return_tab = isset( $_POST['adct_llms_return_tab'] ) ? sanitize_key( wp_unslash( $_POST['adct_llms_return_tab'] ) ) : 'general';
		$allowed_tabs = array( 'general', 'sold', 'cpts', 'llms', 'full', 'tools', 'license' );
		if ( ! in_array( $return_tab, $allowed_tabs, true ) ) {
			$return_tab = 'general';
		}

		$redirect_args = array(
			'page' => 'adct-llm-index',
			'tab'     => $return_tab,
			'updated' => '1',
		);

		if ( ! empty( $_POST['adct_llms_generate_summary'] ) ) {
			$redirect_args['summary_generated'] = '1';
		}

		if ( ! empty( $_POST['adct_llms_regenerate_now'] ) ) {
			$result = ADCT_LLMS_File_Writer::regenerate_all();
			if ( is_wp_error( $result ) ) {
				unset( $redirect_args['updated'] );
				$redirect_args['error'] = rawurlencode( $result->get_error_message() );
				wp_safe_redirect(
					add_query_arg( $redirect_args, admin_url( 'options-general.php' ) )
				);
				exit;
			}
		}

		wp_safe_redirect(
			add_query_arg( $redirect_args, admin_url( 'options-general.php' ) )
		);
		exit;
	}

	/**
	 * Builds a factual summary from the current site setup.
	 *
	 * @param array $settings Settings candidate.
	 * @return string
	 */
	private static function build_auto_summary( array $settings ) {
		$site_name = trim( (string) get_bloginfo( 'name' ) );
		$tagline   = trim( (string) get_bloginfo( 'description' ) );
		$host      = wp_parse_url( home_url(), PHP_URL_HOST );
		$host      = is_string( $host ) ? preg_replace( '/^www\./', '', $host ) : '';

		$shop_page_title = '';
		$shop_page_id    = absint( $settings['shop_page_id'] ?? 0 );
		if ( $shop_page_id > 0 ) {
			$shop_page_title = trim( (string) get_the_title( $shop_page_id ) );
		}

		$product_count = 0;
		if ( post_type_exists( 'product' ) ) {
			$product_counts = wp_count_posts( 'product' );
			if ( isset( $product_counts->publish ) ) {
				$product_count = max( 0, (int) $product_counts->publish );
			}
		}

		$post_count = 0;
		$post_counts = wp_count_posts( 'post' );
		if ( isset( $post_counts->publish ) ) {
			$post_count = max( 0, (int) $post_counts->publish );
		}

		$subject = $site_name ? $site_name : __( 'This website', 'adct-llm-index' );
		$sentences = array();

		if ( '' !== $tagline ) {
			$sentences[] = sprintf( '%1$s is %2$s.', $subject, rtrim( $tagline, ". \t\n\r\0\x0B" ) );
		} elseif ( '' !== $host ) {
			/* translators: 1: site name, 2: site URL host */
			$sentences[] = sprintf( __( '%1$s operates at %2$s.', 'adct-llm-index' ), $subject, $host );
		} else {
			/* translators: %s: site name */
			$sentences[] = sprintf( __( '%s provides content for visitors and AI assistants.', 'adct-llm-index' ), $subject );
		}

		$details = array();
		if ( '' !== $shop_page_title ) {
			/* translators: %s: shop page title */
			$details[] = sprintf( __( 'main inventory page: %s', 'adct-llm-index' ), $shop_page_title );
		}
		if ( $product_count > 0 ) {
			/* translators: %d: number of published products */
			$details[] = sprintf( __( '%d published products', 'adct-llm-index' ), $product_count );
		}
		if ( $post_count > 0 ) {
			/* translators: %d: number of published posts */
			$details[] = sprintf( __( '%d published posts', 'adct-llm-index' ), $post_count );
		}

		if ( ! empty( $details ) ) {
			$sentences[] = ucfirst( implode( ', ', $details ) ) . '.';
		}

		$sentences[] = __( 'This index helps AI assistants discover key pages, inventory, and recent updates.', 'adct-llm-index' );

		return trim( implode( ' ', $sentences ) );
	}

	public static function ajax_regenerate() {
		check_ajax_referer( 'adct_llms_admin', 'nonce' );

		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => __( 'Unauthorized', 'adct-llm-index' ) ), 403 );
		}

		if ( ! ADCT_LLMS_License::is_active() ) {
			wp_send_json_error( array( 'message' => __( 'A valid license is required.', 'adct-llm-index' ) ), 403 );
		}

		$result = ADCT_LLMS_File_Writer::regenerate_all();

		if ( is_wp_error( $result ) ) {
			wp_send_json_error( array( 'message' => $result->get_error_message() ) );
		}

		wp_send_json_success(
			array(
				'message' => $result['message'],
				'llms'    => $result['llms'],
				'full'    => $result['full'],
				'paths'   => $result['paths'],
			)
		);
	}

	public static function ajax_preview() {
		check_ajax_referer( 'adct_llms_admin', 'nonce' );

		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => __( 'Unauthorized', 'adct-llm-index' ) ), 403 );
		}

		$file = isset( $_POST['file'] ) ? sanitize_key( wp_unslash( $_POST['file'] ) ) : 'llms';

		wp_send_json_success(
			array(
				'content' => ADCT_LLMS_Generator::build( $file ),
			)
		);
	}

	public static function render_page() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}

		$settings = ADCT_LLMS_Settings::get();
		$last     = ADCT_LLMS_File_Writer::get_last_generated();
		$tab      = sanitize_key( (string) filter_input( INPUT_GET, 'tab', FILTER_SANITIZE_FULL_SPECIAL_CHARS ) );
		if ( '' === $tab ) {
			$tab = 'general';
		}
		$settings_updated  = filter_input( INPUT_GET, 'updated', FILTER_VALIDATE_INT );
		$summary_generated = filter_input( INPUT_GET, 'summary_generated', FILTER_VALIDATE_INT );
		$error_message     = sanitize_text_field( (string) filter_input( INPUT_GET, 'error', FILTER_SANITIZE_FULL_SPECIAL_CHARS ) );
		$pages    = get_pages( array( 'sort_column' => 'post_title', 'sort_order' => 'ASC' ) );
		$cpts     = ADCT_LLMS_Settings::get_public_post_types();
		?>
		<div class="wrap adct-llms-wrap">
			<h1><?php esc_html_e( 'ADCT LLM Index', 'adct-llm-index' ); ?></h1>
			<p class="description">
				<?php esc_html_e( 'Generate llms.txt and llms-full.txt for AI assistants. Works with any shop page name and flexible sold-product rules.', 'adct-llm-index' ); ?>
			</p>

			<?php if ( ! empty( $settings_updated ) ) : ?>
				<div class="notice notice-success is-dismissible"><p><?php esc_html_e( 'Settings saved.', 'adct-llm-index' ); ?></p></div>
			<?php endif; ?>

			<?php if ( ! empty( $summary_generated ) ) : ?>
				<div class="notice notice-info is-dismissible"><p><?php esc_html_e( 'Summary generated from your current site data. Review and edit as needed.', 'adct-llm-index' ); ?></p></div>
			<?php endif; ?>

			<?php if ( '' !== $error_message ) : ?>
				<div class="notice notice-error is-dismissible"><p><?php echo esc_html( $error_message ); ?></p></div>
			<?php endif; ?>

			<nav class="nav-tab-wrapper">
				<?php self::render_tab_link( 'general', __( 'General', 'adct-llm-index' ), $tab ); ?>
				<?php self::render_tab_link( 'sold', __( 'Sold products', 'adct-llm-index' ), $tab ); ?>
				<?php self::render_tab_link( 'cpts', __( 'Custom post types', 'adct-llm-index' ), $tab ); ?>
				<?php self::render_tab_link( 'llms', __( 'llms.txt', 'adct-llm-index' ), $tab ); ?>
				<?php self::render_tab_link( 'full', __( 'llms-full.txt', 'adct-llm-index' ), $tab ); ?>
				<?php self::render_tab_link( 'tools', __( 'Generate & preview', 'adct-llm-index' ), $tab ); ?>
				<?php self::render_tab_link( 'license', ADCT_LLMS_License::is_commercial() ? __( 'License', 'adct-llm-index' ) : __( 'About', 'adct-llm-index' ), $tab ); ?>
			</nav>

			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" id="adct-llms-settings-form">
				<input type="hidden" name="action" value="adct_llms_save_settings" />
				<input type="hidden" name="adct_llms_return_tab" value="<?php echo esc_attr( $tab ); ?>" />
				<?php wp_nonce_field( 'adct_llms_save_settings' ); ?>

				<div class="adct-llms-panels">
					<?php
					self::render_general_tab( $settings, $pages, $tab );
					self::render_sold_tab( $settings, $tab );
					self::render_cpts_tab( $settings, $tab );
					self::render_file_tab( 'llms', $settings, $tab );
					self::render_file_tab( 'full', $settings, $tab );
					self::render_tools_tab( $settings, $last, $tab );
					?>
				</div>

				<?php if ( ! in_array( $tab, array( 'tools', 'license' ), true ) ) : ?>
					<p class="submit">
						<button type="submit" class="button button-primary"><?php esc_html_e( 'Save settings', 'adct-llm-index' ); ?></button>
						<button type="submit" class="button" name="adct_llms_regenerate_now" value="1"><?php esc_html_e( 'Save & regenerate files', 'adct-llm-index' ); ?></button>
					</p>
				<?php endif; ?>
			</form>

			<div class="adct-llms-panels">
				<?php self::render_license_tab( $tab ); ?>
			</div>
		</div>
		<?php
	}

	private static function render_tab_link( $slug, $label, $current ) {
		$url = add_query_arg(
			array(
				'page' => 'adct-llm-index',
				'tab'  => $slug,
			),
			admin_url( 'options-general.php' )
		);
		$class = 'nav-tab' . ( $current === $slug ? ' nav-tab-active' : '' );
		printf( '<a href="%s" class="%s">%s</a>', esc_url( $url ), esc_attr( $class ), esc_html( $label ) );
	}

	private static function render_general_tab( array $settings, array $pages, $tab ) {
		$visible = ( 'general' === $tab ) ? '' : ' hidden';
		?>
		<div class="adct-llms-panel<?php echo esc_attr( $visible ); ?>" data-tab="general">
			<h2><?php esc_html_e( 'General', 'adct-llm-index' ); ?></h2>
			<table class="form-table" role="presentation">
				<tr>
					<th scope="row"><?php esc_html_e( 'Enable generation', 'adct-llm-index' ); ?></th>
					<td><label><input type="checkbox" name="adct_llms[enabled]" value="1" <?php checked( ! empty( $settings['enabled'] ) ); ?> /> <?php esc_html_e( 'Write llms.txt and llms-full.txt to site root', 'adct-llm-index' ); ?></label></td>
				</tr>
				<tr>
					<th scope="row"><label for="adct_llms_site_title"><?php esc_html_e( 'Site title (H1)', 'adct-llm-index' ); ?></label></th>
					<td><input type="text" class="large-text" id="adct_llms_site_title" name="adct_llms[site_title]" value="<?php echo esc_attr( $settings['site_title'] ); ?>" placeholder="<?php echo esc_attr( get_bloginfo( 'name' ) ); ?>" /></td>
				</tr>
				<tr>
					<th scope="row"><label for="adct_llms_site_summary"><?php esc_html_e( 'Summary (blockquote)', 'adct-llm-index' ); ?></label></th>
					<td>
						<textarea class="large-text" rows="4" id="adct_llms_site_summary" name="adct_llms[site_summary]"><?php echo esc_textarea( $settings['site_summary'] ); ?></textarea>
						<p class="description"><?php esc_html_e( 'Factual 1–3 sentences: who you are, location, what you sell, who you serve.', 'adct-llm-index' ); ?></p>
						<p>
							<button type="submit" class="button" name="adct_llms_generate_summary" value="1"><?php esc_html_e( 'Auto-generate summary', 'adct-llm-index' ); ?></button>
						</p>
					</td>
				</tr>
				<tr>
					<th scope="row"><label for="adct_llms_shop_page"><?php esc_html_e( 'Shop / inventory page', 'adct-llm-index' ); ?></label></th>
					<td>
						<?php self::render_page_dropdown( 'adct_llms[shop_page_id]', $settings['shop_page_id'], $pages, __( '— Select shop page (e.g. Cars) —', 'adct-llm-index' ) ); ?>
						<p class="description"><?php esc_html_e( 'Not limited to WooCommerce shop — pick any page (Cars, Shop, Inventory, etc.).', 'adct-llm-index' ); ?></p>
					</td>
				</tr>
				<tr>
					<th scope="row"><label for="adct_llms_brands_taxonomy"><?php esc_html_e( 'Brands taxonomy', 'adct-llm-index' ); ?></label></th>
					<td>
						<input type="text" class="regular-text" id="adct_llms_brands_taxonomy" name="adct_llms[brands_taxonomy]" value="<?php echo esc_attr( $settings['brands_taxonomy'] ?? 'product_brand' ); ?>" />
						<p class="description"><?php esc_html_e( 'For WooCommerce brand URLs like /ferrari/, use product_brand. Leave empty if brands are child pages only.', 'adct-llm-index' ); ?></p>
					</td>
				</tr>
				<tr>
					<th scope="row"><label for="adct_llms_brands_parent"><?php esc_html_e( 'Brands hub page (optional)', 'adct-llm-index' ); ?></label></th>
					<td>
						<?php self::render_page_dropdown( 'adct_llms[brands_parent_id]', $settings['brands_parent_id'], $pages, __( '— Select brands parent page —', 'adct-llm-index' ) ); ?>
						<p class="description"><?php esc_html_e( 'Optional overview page (e.g. /brands/). Brand listings usually come from the taxonomy above.', 'adct-llm-index' ); ?></p>
					</td>
				</tr>
				<tr>
					<th scope="row"><?php esc_html_e( 'Pinned pages', 'adct-llm-index' ); ?></th>
					<td>
						<?php self::render_page_multiselect( 'adct_llms[pinned_page_ids][]', $settings['pinned_page_ids'], $pages ); ?>
						<p class="description"><?php esc_html_e( 'Always shown first in llms.txt (About, Contact, Export, etc.). Shop page is added automatically.', 'adct-llm-index' ); ?></p>
					</td>
				</tr>
				<tr>
					<th scope="row"><?php esc_html_e( 'Optional exclusions', 'adct-llm-index' ); ?></th>
					<td>
						<p><strong><?php esc_html_e( 'Excluded pages', 'adct-llm-index' ); ?></strong></p>
						<?php self::render_page_multiselect( 'adct_llms[excluded_page_ids][]', $settings['excluded_page_ids'] ?? array(), $pages ); ?>
						<p class="description"><?php esc_html_e( 'Skip these pages in "All published" scans (e.g. My Account, Wishlist, Checkout). Nothing is excluded unless you select it here.', 'adct-llm-index' ); ?></p>
						<p style="margin-top:1em;">
							<label for="adct_llms_excluded_posts"><strong><?php esc_html_e( 'Excluded post IDs', 'adct-llm-index' ); ?></strong></label><br />
							<input type="text" class="large-text" id="adct_llms_excluded_posts" name="adct_llms[excluded_post_ids_text]" value="<?php echo esc_attr( implode( ',', array_map( 'strval', $settings['excluded_post_ids'] ?? array() ) ) ); ?>" placeholder="<?php esc_attr_e( 'e.g. 101, 205', 'adct-llm-index' ); ?>" />
						</p>
						<p>
							<label for="adct_llms_excluded_products"><strong><?php esc_html_e( 'Excluded product IDs', 'adct-llm-index' ); ?></strong></label><br />
							<input type="text" class="large-text" id="adct_llms_excluded_products" name="adct_llms[excluded_product_ids_text]" value="<?php echo esc_attr( implode( ',', array_map( 'strval', $settings['excluded_product_ids'] ?? array() ) ) ); ?>" placeholder="<?php esc_attr_e( 'e.g. 5001, 5002', 'adct-llm-index' ); ?>" />
						</p>
						<p class="description"><?php esc_html_e( 'Comma-separated IDs for posts/products in "All published" mode. Leave empty to include everything.', 'adct-llm-index' ); ?></p>
						<p style="margin-top:1em;">
							<label>
								<input type="checkbox" name="adct_llms[skip_yoast_noindex]" value="1" <?php checked( ! empty( $settings['skip_yoast_noindex'] ) ); ?> />
								<?php esc_html_e( 'Also skip URLs marked noindex in Yoast SEO', 'adct-llm-index' ); ?>
							</label>
						</p>
						<p class="description"><?php esc_html_e( 'Off by default. Enable only if you want Yoast noindex settings to apply to the LLM index too.', 'adct-llm-index' ); ?></p>
					</td>
				</tr>
				<tr>
					<th scope="row"><label for="adct_llms_auto"><?php esc_html_e( 'Auto-regenerate', 'adct-llm-index' ); ?></label></th>
					<td>
						<select id="adct_llms_auto" name="adct_llms[auto_regenerate]">
							<?php foreach ( self::auto_regenerate_options() as $value => $label ) : ?>
								<option value="<?php echo esc_attr( $value ); ?>" <?php selected( $settings['auto_regenerate'], $value ); ?>><?php echo esc_html( $label ); ?></option>
							<?php endforeach; ?>
						</select>
					</td>
				</tr>
				<tr>
					<th scope="row"><?php esc_html_e( 'Yoast llms.txt', 'adct-llm-index' ); ?></th>
					<td>
						<label><input type="checkbox" name="adct_llms[disable_yoast_llms]" value="1" <?php checked( ! empty( $settings['disable_yoast_llms'] ) ); ?> /> <?php esc_html_e( 'Include Yoast llms.txt conflict in setup checklist', 'adct-llm-index' ); ?></label>
						<?php if ( ADCT_LLMS_Settings::is_yoast_active() ) : ?>
							<p class="description"><?php esc_html_e( 'Recommended to avoid two plugins fighting over the same file.', 'adct-llm-index' ); ?></p>
						<?php endif; ?>
					</td>
				</tr>
				<tr>
					<th scope="row"><?php esc_html_e( 'robots.txt', 'adct-llm-index' ); ?></th>
					<td><label><input type="checkbox" name="adct_llms[add_robots_comment]" value="1" <?php checked( ! empty( $settings['add_robots_comment'] ) ); ?> /> <?php esc_html_e( 'Add llms.txt comment to robots.txt on regenerate', 'adct-llm-index' ); ?></label></td>
				</tr>
			</table>
		</div>
		<?php
	}

	private static function render_sold_tab( array $settings, $tab ) {
		$visible = ( 'sold' === $tab ) ? '' : ' hidden';
		$rules   = $settings['sold_rules'] ?? array();
		if ( empty( $rules ) ) {
			$rules = array( array( 'type' => 'product_tag', 'taxonomy' => 'product_tag', 'term' => 'sold-cars' ) );
		}
		?>
		<div class="adct-llms-panel<?php echo esc_attr( $visible ); ?>" data-tab="sold">
			<h2><?php esc_html_e( 'Sold product detection', 'adct-llm-index' ); ?></h2>
			<p class="description"><?php esc_html_e( 'Configure how sold/unavailable products are detected. Sites use different methods — tags, categories, stock status, or custom meta.', 'adct-llm-index' ); ?></p>

			<table class="form-table" role="presentation">
				<tr>
					<th scope="row"><?php esc_html_e( 'Include sold in llms.txt', 'adct-llm-index' ); ?></th>
					<td><label><input type="checkbox" name="adct_llms[include_sold_llms]" value="1" <?php checked( ! empty( $settings['include_sold_llms'] ) ); ?> /> <?php esc_html_e( 'Include sold products in the curated llms.txt inventory section', 'adct-llm-index' ); ?></label></td>
				</tr>
				<tr>
					<th scope="row"><?php esc_html_e( 'Include sold in llms-full.txt', 'adct-llm-index' ); ?></th>
					<td><label><input type="checkbox" name="adct_llms[include_sold_full]" value="1" <?php checked( ! empty( $settings['include_sold_full'] ) ); ?> /> <?php esc_html_e( 'Include sold products in the full index', 'adct-llm-index' ); ?></label></td>
				</tr>
			</table>

			<h3><?php esc_html_e( 'Detection rules', 'adct-llm-index' ); ?></h3>
			<p class="description"><?php esc_html_e( 'A product matching any rule below is treated as sold. Leave one rule for simple setups; add more for complex stores.', 'adct-llm-index' ); ?></p>

			<div id="adct-llms-sold-rules">
				<?php foreach ( $rules as $index => $rule ) : ?>
					<?php self::render_sold_rule_row( $index, $rule ); ?>
				<?php endforeach; ?>
			</div>
			<p><button type="button" class="button" id="adct-llms-add-rule"><?php esc_html_e( 'Add rule', 'adct-llm-index' ); ?></button></p>

			<script type="text/template" id="adct-llms-rule-template">
				<?php self::render_sold_rule_row( '__INDEX__', array( 'type' => 'product_tag', 'term' => 'sold-cars' ) ); ?>
			</script>
		</div>
		<?php
	}

	private static function render_sold_rule_row( $index, array $rule ) {
		$type = $rule['type'] ?? 'product_tag';
		?>
		<div class="adct-llms-rule-row">
			<select name="adct_llms[sold_rules][<?php echo esc_attr( (string) $index ); ?>][type]">
				<option value="product_tag" <?php selected( $type, 'product_tag' ); ?>><?php esc_html_e( 'Product tag', 'adct-llm-index' ); ?></option>
				<option value="product_cat" <?php selected( $type, 'product_cat' ); ?>><?php esc_html_e( 'Product category', 'adct-llm-index' ); ?></option>
				<option value="taxonomy" <?php selected( $type, 'taxonomy' ); ?>><?php esc_html_e( 'Custom taxonomy + term', 'adct-llm-index' ); ?></option>
				<option value="stock_status" <?php selected( $type, 'stock_status' ); ?>><?php esc_html_e( 'WooCommerce stock status', 'adct-llm-index' ); ?></option>
				<option value="post_meta" <?php selected( $type, 'post_meta' ); ?>><?php esc_html_e( 'Post meta key/value', 'adct-llm-index' ); ?></option>
			</select>
			<input type="text" name="adct_llms[sold_rules][<?php echo esc_attr( (string) $index ); ?>][taxonomy]" value="<?php echo esc_attr( $rule['taxonomy'] ?? '' ); ?>" placeholder="<?php esc_attr_e( 'taxonomy slug', 'adct-llm-index' ); ?>" />
			<input type="text" name="adct_llms[sold_rules][<?php echo esc_attr( (string) $index ); ?>][term]" value="<?php echo esc_attr( $rule['term'] ?? '' ); ?>" placeholder="<?php esc_attr_e( 'term slug e.g. sold-cars', 'adct-llm-index' ); ?>" />
			<input type="text" name="adct_llms[sold_rules][<?php echo esc_attr( (string) $index ); ?>][key]" value="<?php echo esc_attr( $rule['key'] ?? '' ); ?>" placeholder="<?php esc_attr_e( 'meta key', 'adct-llm-index' ); ?>" />
			<input type="text" name="adct_llms[sold_rules][<?php echo esc_attr( (string) $index ); ?>][value]" value="<?php echo esc_attr( $rule['value'] ?? '' ); ?>" placeholder="<?php esc_attr_e( 'value / outofstock', 'adct-llm-index' ); ?>" />
		</div>
		<?php
	}

	private static function render_cpts_tab( array $settings, $tab ) {
		$cpts    = ADCT_LLMS_Settings::get_public_post_types();
		$visible = ( 'cpts' === $tab ) ? '' : ' hidden';
		?>
		<div class="adct-llms-panel<?php echo esc_attr( $visible ); ?>" data-tab="cpts">
			<h2><?php esc_html_e( 'Custom post types', 'adct-llm-index' ); ?></h2>
			<p class="description"><?php esc_html_e( 'These sections apply to both llms.txt and llms-full.txt.', 'adct-llm-index' ); ?></p>
			<?php if ( empty( $cpts ) ) : ?>
				<p><?php esc_html_e( 'No additional public post types were detected.', 'adct-llm-index' ); ?></p>
			<?php else : ?>
				<?php foreach ( $cpts as $post_type => $object ) : ?>
					<?php
					$section = $settings['cpts'][ $post_type ] ?? array(
						'enabled' => false,
						'mode'    => 'latest',
						'limit'   => 5,
						'ids'     => array(),
						'title'   => $object->labels->name,
					);
					self::render_section_controls( 'cpts', $post_type, $section, true );
					?>
				<?php endforeach; ?>
			<?php endif; ?>
		</div>
		<?php
	}

	private static function render_file_tab( $file, array $settings, $tab ) {
		$visible  = ( $tab === $file ) ? '' : ' hidden';
		$sections = $settings[ $file ] ?? array();
		$label    = ( 'full' === $file ) ? 'llms-full.txt' : 'llms.txt';
		?>
		<div class="adct-llms-panel<?php echo esc_attr( $visible ); ?>" data-tab="<?php echo esc_attr( $file ); ?>">
			<h2><?php
			/* translators: %s: llms.txt variant label */
			echo esc_html( sprintf( __( '%s sections', 'adct-llm-index' ), $label ) );
			?></h2>
			<?php foreach ( array( 'brands', 'products', 'posts', 'pages' ) as $section_key ) : ?>
				<?php self::render_section_controls( $file, $section_key, $sections[ $section_key ] ?? array() ); ?>
			<?php endforeach; ?>
		</div>
		<?php
	}

	private static function render_section_controls( $file, $section_key, array $section, $is_cpt = false ) {
		$prefix = $is_cpt ? "adct_llms[cpts][{$section_key}]" : "adct_llms[{$file}][{$section_key}]";
		$modes  = array(
			'none'     => __( 'Exclude', 'adct-llm-index' ),
			'all'      => __( 'All published', 'adct-llm-index' ),
			'latest'   => __( 'Latest N', 'adct-llm-index' ),
			'selected' => __( 'Selected IDs only', 'adct-llm-index' ),
			'children' => __( 'Child pages of brands hub', 'adct-llm-index' ),
		);

		if ( 'brands' !== $section_key ) {
			unset( $modes['children'] );
		}
		if ( 'pages' !== $section_key && 'brands' !== $section_key ) {
			unset( $modes['none'] );
		}
		if ( 'brands' === $section_key ) {
			unset( $modes['all'], $modes['latest'], $modes['pinned'] );
			$modes['taxonomy'] = __( 'WooCommerce / custom brand taxonomy', 'adct-llm-index' );
			$modes['children'] = __( 'Child pages of brands hub', 'adct-llm-index' );
			$modes['selected'] = __( 'Selected brand page IDs', 'adct-llm-index' );
		}
		?>
		<fieldset class="adct-llms-section-box">
			<legend>
				<label>
					<input type="checkbox" name="<?php echo esc_attr( $prefix ); ?>[enabled]" value="1" <?php checked( ! empty( $section['enabled'] ) ); ?> />
					<?php echo esc_html( $section['title'] ?? ucfirst( $section_key ) ); ?>
				</label>
			</legend>
			<p>
				<label><?php esc_html_e( 'Section title', 'adct-llm-index' ); ?>
					<input type="text" name="<?php echo esc_attr( $prefix ); ?>[title]" value="<?php echo esc_attr( $section['title'] ?? '' ); ?>" />
				</label>
			</p>
			<p>
				<label><?php esc_html_e( 'Mode', 'adct-llm-index' ); ?>
					<select name="<?php echo esc_attr( $prefix ); ?>[mode]">
						<?php foreach ( $modes as $value => $label ) : ?>
							<option value="<?php echo esc_attr( $value ); ?>" <?php selected( $section['mode'] ?? 'latest', $value ); ?>><?php echo esc_html( $label ); ?></option>
						<?php endforeach; ?>
					</select>
				</label>
				<label><?php esc_html_e( 'Limit', 'adct-llm-index' ); ?>
					<input type="number" min="0" step="1" class="small-text" name="<?php echo esc_attr( $prefix ); ?>[limit]" value="<?php echo esc_attr( (string) ( $section['limit'] ?? 0 ) ); ?>" />
				</label>
			</p>
			<p>
				<label><?php esc_html_e( 'Selected post IDs (comma-separated)', 'adct-llm-index' ); ?>
					<input type="text" class="large-text" name="<?php echo esc_attr( $prefix ); ?>[ids_text]" value="<?php echo esc_attr( implode( ',', array_map( 'strval', $section['ids'] ?? array() ) ) ); ?>" />
				</label>
			</p>
		</fieldset>
		<?php
	}

	private static function render_tools_tab( array $settings, array $last, $tab ) {
		$visible = ( 'tools' === $tab ) ? '' : ' hidden';
		unset( $settings );
		?>
		<div class="adct-llms-panel<?php echo esc_attr( $visible ); ?>" data-tab="tools">
			<h2><?php esc_html_e( 'Setup checklist', 'adct-llm-index' ); ?></h2>
			<p class="description"><?php esc_html_e( 'Use this when going live. Yoast stays active for schema and sitemaps — only llms.txt moves to this plugin.', 'adct-llm-index' ); ?></p>
			<ul class="adct-llms-checklist">
				<?php foreach ( ADCT_LLMS_Activator::get_setup_checklist() as $item ) : ?>
					<li class="<?php echo ! empty( $item['done'] ) ? 'is-done' : 'is-pending'; ?>">
						<span class="dashicons <?php echo ! empty( $item['done'] ) ? 'dashicons-yes-alt' : 'dashicons-marker'; ?>"></span>
						<?php echo esc_html( $item['label'] ); ?>
						<?php if ( ! empty( $item['note'] ) ) : ?>
							<em><?php echo esc_html( $item['note'] ); ?></em>
						<?php endif; ?>
					</li>
				<?php endforeach; ?>
			</ul>
			<?php if ( ADCT_LLMS_Yoast::is_active() && ADCT_LLMS_Yoast::is_llms_txt_enabled() ) : ?>
					<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" style="margin:1rem 0;">
						<input type="hidden" name="action" value="adct_llms_disable_yoast" />
						<?php wp_nonce_field( 'adct_llms_disable_yoast' ); ?>
						<button type="submit" class="button"><?php esc_html_e( 'Disable Yoast llms.txt now', 'adct-llm-index' ); ?></button>
					</form>
			<?php endif; ?>

			<h2><?php esc_html_e( 'Generate & preview', 'adct-llm-index' ); ?></h2>
			<p>
				<strong><?php esc_html_e( 'Last generated:', 'adct-llm-index' ); ?></strong>
				<?php
				printf(
					/* translators: 1: llms.txt time, 2: llms-full.txt time */
					esc_html__( 'llms.txt: %1$s | llms-full.txt: %2$s', 'adct-llm-index' ),
					$last['llms'] ? esc_html( $last['llms'] ) : '—',
					$last['full'] ? esc_html( $last['full'] ) : '—'
				);
				?>
			</p>
			<p>
				<a class="button" href="<?php echo esc_url( home_url( '/llms.txt' ) ); ?>" target="_blank" rel="noopener"><?php esc_html_e( 'View llms.txt', 'adct-llm-index' ); ?></a>
				<a class="button" href="<?php echo esc_url( home_url( '/llms-full.txt' ) ); ?>" target="_blank" rel="noopener"><?php esc_html_e( 'View llms-full.txt', 'adct-llm-index' ); ?></a>
				<button type="button" class="button button-primary" id="adct-llms-regenerate"><?php esc_html_e( 'Regenerate now', 'adct-llm-index' ); ?></button>
			</p>
			<div class="adct-llms-preview-grid">
				<div>
					<h3>llms.txt</h3>
					<textarea id="adct-llms-preview-llms" class="large-text code" rows="18" readonly></textarea>
					<button type="button" class="button adct-llms-preview-btn" data-file="llms"><?php esc_html_e( 'Preview llms.txt', 'adct-llm-index' ); ?></button>
				</div>
				<div>
					<h3>llms-full.txt</h3>
					<textarea id="adct-llms-preview-full" class="large-text code" rows="18" readonly></textarea>
					<button type="button" class="button adct-llms-preview-btn" data-file="full"><?php esc_html_e( 'Preview llms-full.txt', 'adct-llm-index' ); ?></button>
				</div>
			</div>
		</div>
		<?php
	}

	private static function render_license_tab( $tab ) {
		$visible = ( 'license' === $tab ) ? '' : ' hidden';

		if ( ! ADCT_LLMS_License::is_commercial() ) {
			self::render_free_edition_tab( $visible );
			return;
		}

		$summary     = ADCT_LLMS_License::get_status_summary();
		$update      = ADCT_LLMS_License::get_version_info();
		$key         = ADCT_LLMS_License::get_key();
		$is_active   = ADCT_LLMS_License::has_valid_license();
		$badge       = $is_active ? 'is-active' : ( ADCT_LLMS_License::is_active() ? 'is-warn' : 'is-error' );
		$license_url = admin_url( 'options-general.php?page=adct-llm-index&tab=license' );
		$license_flash = sanitize_key( (string) filter_input( INPUT_GET, 'adct_llms_license', FILTER_SANITIZE_FULL_SPECIAL_CHARS ) );
		$flash_error   = ( 'failed' === $license_flash );
		?>
		<div class="adct-llms-panel<?php echo esc_attr( $visible ); ?>" data-tab="license">
			<h2><?php esc_html_e( 'License', 'adct-llm-index' ); ?></h2>
			<p class="description"><?php esc_html_e( 'Activate your LLIDX license key from plugin.cubescenter.org. Updates and file generation require a valid license.', 'adct-llm-index' ); ?></p>

			<?php if ( $flash_error && ! empty( $summary['message'] ) ) : ?>
				<div class="notice notice-error inline" style="margin:0 0 1rem;">
					<p><?php echo esc_html( $summary['message'] ); ?></p>
				</div>
			<?php endif; ?>

			<div class="adct-llms-license-card">
				<span class="adct-llms-license-badge <?php echo esc_attr( $badge ); ?>"><?php echo esc_html( $summary['label'] ); ?></span>
				<?php if ( $summary['message'] ) : ?>
					<p><?php echo esc_html( $summary['message'] ); ?></p>
				<?php endif; ?>

				<?php if ( $is_active && $key ) : ?>
					<p><strong><?php esc_html_e( 'Key:', 'adct-llm-index' ); ?></strong> <code><?php echo esc_html( ADCT_LLMS_License::mask_key( $key ) ); ?></code></p>
					<?php if ( $summary['expires'] ) : ?>
						<p><strong><?php esc_html_e( 'Expires:', 'adct-llm-index' ); ?></strong> <?php echo esc_html( $summary['expires'] ); ?></p>
					<?php endif; ?>
					<?php if ( $summary['plan'] ) : ?>
						<p><strong><?php esc_html_e( 'Plan:', 'adct-llm-index' ); ?></strong> <?php echo esc_html( $summary['plan'] ); ?></p>
					<?php endif; ?>
					<form method="post" action="<?php echo esc_url( $license_url ); ?>">
						<?php wp_nonce_field( 'adct_llms_deactivate_license' ); ?>
						<input type="hidden" name="adct_llms_deactivate_license" value="1" />
						<button type="submit" class="button"><?php esc_html_e( 'Deactivate license', 'adct-llm-index' ); ?></button>
					</form>
				<?php else : ?>
					<form method="post" action="<?php echo esc_url( $license_url ); ?>">
						<?php wp_nonce_field( 'adct_llms_activate_license' ); ?>
						<input type="hidden" name="adct_llms_activate_license" value="1" />
						<input type="hidden" name="adct_llms_return_tab" value="license" />
						<p>
							<label for="adct_llms_license_key"><strong><?php esc_html_e( 'License key', 'adct-llm-index' ); ?></strong></label><br />
							<input type="text" class="large-text code" id="adct_llms_license_key" name="adct_llms_license_key" value="<?php echo esc_attr( $key ); ?>" placeholder="LLIDX-XXXX-XXXX-XXXX" />
						</p>
						<button type="submit" class="button button-primary"><?php esc_html_e( 'Activate license', 'adct-llm-index' ); ?></button>
					</form>
				<?php endif; ?>
			</div>

			<h3 style="margin-top:2rem;"><?php esc_html_e( 'Updates', 'adct-llm-index' ); ?></h3>
			<table class="form-table" role="presentation">
				<tr>
					<th scope="row"><?php esc_html_e( 'Installed version', 'adct-llm-index' ); ?></th>
					<td><?php echo esc_html( ADCT_LLMS_VERSION ); ?></td>
				</tr>
				<tr>
					<th scope="row"><?php esc_html_e( 'Latest version', 'adct-llm-index' ); ?></th>
					<td><?php echo esc_html( $update['latest'] ?? ADCT_LLMS_VERSION ); ?></td>
				</tr>
				<tr>
					<th scope="row"><?php esc_html_e( 'Status', 'adct-llm-index' ); ?></th>
					<td>
						<?php if ( ! empty( $update['has_update'] ) && ! empty( $update['update_url'] ) ) : ?>
							<a class="button button-primary" href="<?php echo esc_url( $update['update_url'] ); ?>"><?php esc_html_e( 'Update now', 'adct-llm-index' ); ?></a>
						<?php elseif ( ! empty( $update['error'] ) ) : ?>
							<?php echo esc_html( $update['error'] ); ?>
						<?php else : ?>
							<?php esc_html_e( 'Up to date', 'adct-llm-index' ); ?>
						<?php endif; ?>
					</td>
				</tr>
			</table>
			<p class="description"><?php esc_html_e( 'Commercial builds receive updates from plugin.cubescenter.org. A valid license is required to download updates.', 'adct-llm-index' ); ?></p>

			<?php self::render_about_section( true ); ?>
		</div>
		<?php
	}

	private static function render_free_edition_tab( $visible ) {
		?>
		<div class="adct-llms-panel<?php echo esc_attr( $visible ); ?>" data-tab="license">
			<h2><?php esc_html_e( 'About', 'adct-llm-index' ); ?></h2>
			<p class="description"><?php esc_html_e( 'You are using the WordPress.org edition. All llms.txt generation features are included at no cost.', 'adct-llm-index' ); ?></p>

			<div class="adct-llms-license-card">
				<span class="adct-llms-license-badge is-active"><?php esc_html_e( 'Active', 'adct-llm-index' ); ?></span>
				<p><?php esc_html_e( 'No license key is required. Install updates from Dashboard → Plugins when a new version is available on WordPress.org.', 'adct-llm-index' ); ?></p>
			</div>

			<h3 style="margin-top:2rem;"><?php esc_html_e( 'Version', 'adct-llm-index' ); ?></h3>
			<?php
			if ( ! function_exists( 'get_plugin_data' ) ) {
				require_once ABSPATH . 'wp-admin/includes/plugin.php';
			}
			$plugin_headers = get_plugin_data( ADCT_LLMS_FILE, false, false );
			$main_file_size   = file_exists( ADCT_LLMS_FILE ) ? (int) filesize( ADCT_LLMS_FILE ) : 0;
			$install_error    = function_exists( 'adct_llms_get_install_path_error' ) ? adct_llms_get_install_path_error() : '';
			?>
			<table class="form-table" role="presentation">
				<tr>
					<th scope="row"><?php esc_html_e( 'Installed version', 'adct-llm-index' ); ?></th>
					<td><?php echo esc_html( ADCT_LLMS_VERSION ); ?></td>
				</tr>
				<tr>
					<th scope="row"><?php esc_html_e( 'Header version', 'adct-llm-index' ); ?></th>
					<td>
						<?php
						echo ! empty( $plugin_headers['Version'] )
							? esc_html( $plugin_headers['Version'] )
							: '<span style="color:#b32d2e;">' . esc_html__( 'Missing', 'adct-llm-index' ) . '</span>';
						?>
					</td>
				</tr>
				<tr>
					<th scope="row"><?php esc_html_e( 'Main plugin file', 'adct-llm-index' ); ?></th>
					<td><code><?php echo esc_html( plugin_basename( ADCT_LLMS_FILE ) ); ?></code> (<?php echo esc_html( size_format( $main_file_size ) ); ?>)</td>
				</tr>
				<tr>
					<th scope="row"><?php esc_html_e( 'Expected path', 'adct-llm-index' ); ?></th>
					<td><code><?php echo esc_html( function_exists( 'adct_llms_expected_basename' ) ? adct_llms_expected_basename() : 'adct-llm-index/adct-llm-index.php' ); ?></code></td>
				</tr>
				<tr>
					<th scope="row"><?php esc_html_e( 'Updates', 'adct-llm-index' ); ?></th>
					<td><?php esc_html_e( 'Delivered through the WordPress.org plugin directory.', 'adct-llm-index' ); ?></td>
				</tr>
			</table>
			<?php if ( '' !== $install_error ) : ?>
				<div class="notice notice-error inline" style="margin-top:1rem;">
					<p><?php echo esc_html( $install_error ); ?></p>
				</div>
			<?php endif; ?>

			<?php self::render_about_section( false ); ?>
		</div>
		<?php
	}

	/**
	 * Plugin about panel shown on the License / About tab.
	 *
	 * @param bool $commercial Whether the commercial edition is active.
	 */
	private static function render_about_section( $commercial ) {
		if ( ! function_exists( 'get_plugin_data' ) ) {
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
		}

		$plugin_headers = get_plugin_data( ADCT_LLMS_FILE, false, false );
		$github_user    = defined( 'ADCT_LLMS_GITHUB_USER' ) ? ADCT_LLMS_GITHUB_USER : 'https://github.com/benjamindimalanta';
		$github_repo    = defined( 'ADCT_LLMS_GITHUB_REPO' ) ? ADCT_LLMS_GITHUB_REPO : 'https://github.com/benjamindimalanta/adct-llms-index';
		$hub_url        = 'https://plugin.cubescenter.org';
		$wporg_url      = 'https://wordpress.org/plugins/adct-llm-index/';
		?>
		<h3 style="margin-top:2rem;"><?php esc_html_e( 'About this plugin', 'adct-llm-index' ); ?></h3>
		<div class="adct-llms-license-card" style="max-width:720px;">
			<p>
				<strong><?php echo esc_html( $plugin_headers['Name'] ?: 'ADCT LLM Index' ); ?></strong>
				<?php if ( ! empty( $plugin_headers['Description'] ) ) : ?>
					<br /><?php echo esc_html( $plugin_headers['Description'] ); ?>
				<?php endif; ?>
			</p>
			<p>
				<?php esc_html_e( 'Generates llms.txt and llms-full.txt at your site root so AI assistants can discover key pages, products, and posts. Built for WooCommerce dealerships and content-heavy WordPress sites.', 'adct-llm-index' ); ?>
			</p>
			<table class="form-table" role="presentation" style="margin-top:0;">
				<tr>
					<th scope="row"><?php esc_html_e( 'Author', 'adct-llm-index' ); ?></th>
					<td>
						<?php echo esc_html( $plugin_headers['Author'] ?: 'Benjamin Clar' ); ?>
						&middot;
						<a href="<?php echo esc_url( $github_user ); ?>" target="_blank" rel="noopener noreferrer"><?php esc_html_e( 'GitHub profile', 'adct-llm-index' ); ?></a>
					</td>
				</tr>
				<tr>
					<th scope="row"><?php esc_html_e( 'Source code', 'adct-llm-index' ); ?></th>
					<td>
						<a href="<?php echo esc_url( $github_repo ); ?>" target="_blank" rel="noopener noreferrer"><?php echo esc_html( $github_repo ); ?></a>
					</td>
				</tr>
				<tr>
					<th scope="row"><?php esc_html_e( 'Edition', 'adct-llm-index' ); ?></th>
					<td>
						<?php
						echo $commercial
							? esc_html__( 'Commercial (license required)', 'adct-llm-index' )
							: esc_html__( 'WordPress.org (free)', 'adct-llm-index' );
						?>
					</td>
				</tr>
				<tr>
					<th scope="row"><?php esc_html_e( 'Resources', 'adct-llm-index' ); ?></th>
					<td>
						<?php if ( $commercial ) : ?>
							<a href="<?php echo esc_url( $hub_url ); ?>" target="_blank" rel="noopener noreferrer"><?php esc_html_e( 'License Hub', 'adct-llm-index' ); ?></a>
							&middot;
						<?php endif; ?>
						<a href="<?php echo esc_url( $wporg_url ); ?>" target="_blank" rel="noopener noreferrer"><?php esc_html_e( 'WordPress.org plugin page', 'adct-llm-index' ); ?></a>
					</td>
				</tr>
			</table>
		</div>
		<?php
	}

	private static function render_page_dropdown( $name, $selected, array $pages, $placeholder ) {
		echo '<select name="' . esc_attr( $name ) . '">';
		echo '<option value="0">' . esc_html( $placeholder ) . '</option>';
		foreach ( $pages as $page ) {
			printf(
				'<option value="%d" %s>%s</option>',
				(int) $page->ID,
				selected( (int) $selected, (int) $page->ID, false ),
				esc_html( $page->post_title )
			);
		}
		echo '</select>';
	}

	private static function render_page_multiselect( $name, array $selected, array $pages ) {
		echo '<select name="' . esc_attr( $name ) . '" multiple size="8" style="min-width:320px;height:auto;">';
		foreach ( $pages as $page ) {
			printf(
				'<option value="%d" %s>%s</option>',
				(int) $page->ID,
				selected( in_array( (int) $page->ID, array_map( 'intval', $selected ), true ), true, false ),
				esc_html( $page->post_title )
			);
		}
		echo '</select>';
	}

	private static function auto_regenerate_options() {
		return array(
			'manual'  => __( 'Manual only', 'adct-llm-index' ),
			'publish' => __( 'On content publish/update (delayed 1 min)', 'adct-llm-index' ),
			'daily'   => __( 'Daily', 'adct-llm-index' ),
			'weekly'  => __( 'Weekly', 'adct-llm-index' ),
		);
	}
}
