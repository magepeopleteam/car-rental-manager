<?php
	/*
	* @Author       MagePeople Team
	* Copyright:    mage-people.com
	*/
	if ( ! defined( 'ABSPATH' ) ) {
		die;
	} // Cannot access pages directly.
	if ( ! class_exists( 'MPCRBM_Global_File_Load' ) ) {
		class MPCRBM_Global_File_Load {
			public function __construct() {
				$this->load_global_file();
				add_action( 'admin_enqueue_scripts', array( $this, 'admin_enqueue' ), 80 );
				add_action( 'wp_enqueue_scripts', array( $this, 'frontend_enqueue' ), 80 );
				add_action( 'admin_head', array( $this, 'mpcrbm_admin_head' ), 5 );
				add_action( 'wp_head', array( $this, 'mpcrbm_frontend_head' ), 5 );
			}
			public function load_global_file() {
				require_once MPCRBM_PLUGIN_DIR . '/mp_global/class/MPCRBM_Global_Function.php';
				require_once MPCRBM_PLUGIN_DIR . '/mp_global/class/MPCRBM_Global_Style.php';
				require_once MPCRBM_PLUGIN_DIR . '/mp_global/class/MPCRBM_Custom_Layout.php';
				require_once MPCRBM_PLUGIN_DIR . '/mp_global/class/MPCRBM_Custom_Slider.php';
				require_once MPCRBM_PLUGIN_DIR . '/mp_global/class/MPCRBM_Select_Icon_image.php';
				require_once MPCRBM_PLUGIN_DIR . '/mp_global/class/MPCRBM_Setting_API.php';
			}

			public function global_enqueue() {
				// 1. Core WordPress Scripts (Always use handles)
				wp_enqueue_script( 'jquery' );
				wp_enqueue_script( 'jquery-ui-core' );
				wp_enqueue_script( 'jquery-ui-datepicker' );                

				// 2. Third-party Library Enqueues
				wp_enqueue_style( 'mp_jquery_ui', MPCRBM_PLUGIN_URL . 'mp_global/assets/jquery-ui.min.css', array(), '1.13.2' );
				wp_enqueue_style( 'mp_font_awesome', MPCRBM_PLUGIN_URL . 'mp_global/assets/font_awesome/css/all.min.css', array(), '5.15.4' );
				wp_enqueue_style( 'mp_select_2', MPCRBM_PLUGIN_URL . 'mp_global/assets/select_2/select2.min.css', array(), '4.0.13' );
				wp_enqueue_script( 'mp_select_2', MPCRBM_PLUGIN_URL . 'mp_global/assets/select_2/select2.min.js', array( 'jquery' ), '4.0.13', true );
				
				wp_enqueue_style( 'mp_owl_carousel', MPCRBM_PLUGIN_URL . 'mp_global/assets/owl_carousel/owl.carousel.min.css', array(), '2.3.4' );
				wp_enqueue_script( 'mp_owl_carousel', MPCRBM_PLUGIN_URL . 'mp_global/assets/owl_carousel/owl.carousel.min.js', array( 'jquery' ), '2.3.4', true );

				// 3. Custom Assets with Cache Busting
				// Note: Ensure MPCRBM_PLUGIN_DIR is defined for filemtime (filesystem path, not URL)
				$css_path = MPCRBM_PLUGIN_DIR . 'mp_global/assets/mp_style/mpcrbm_global.css';
				$js_path  = MPCRBM_PLUGIN_DIR . 'mp_global/assets/mp_style/mpcrbm_global.js';

				wp_enqueue_style(
					'mpcrbm_global', 
					MPCRBM_PLUGIN_URL . 'mp_global/assets/mp_style/mpcrbm_global.css', 
					array(), 
					file_exists( $css_path ) ? filemtime( $css_path ) : '1.0.0'
				);

				wp_enqueue_script(
					'mpcrbm_global', 
					MPCRBM_PLUGIN_URL . 'mp_global/assets/mp_style/mpcrbm_global.js', 
					array( 'jquery' ), 
					file_exists( $js_path ) ? filemtime( $js_path ) : '1.0.0',
					true 
				);

				do_action( 'mpcrbm_global_enqueue' );
			}

			/**
			 * True on wp-admin screens that belong to this plugin (or its add-ons): its post
			 * types (mpcrbm_*, crm_extra_services) and taxonomies (mpcrbm_*), and every page
			 * whose screen id or hook carries "mpcrbm" (all of its menu pages are mpcrbm_*).
			 * Filter: mpcrbm_is_plugin_admin_screen.
			 *
			 * @param string $hook_suffix admin_enqueue_scripts hook suffix, when known.
			 * @return bool
			 */
			public static function is_plugin_admin_screen( $hook_suffix = '' ) {
				$screen  = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
				$is_ours = false !== strpos( (string) $hook_suffix, 'mpcrbm' );
				if ( $screen ) {
					$post_type = (string) $screen->post_type;
					$is_ours   = $is_ours
						|| 0 === strpos( $post_type, 'mpcrbm' )
						|| 'crm_extra_services' === $post_type
						|| ( class_exists( 'MPCRBM_Function' ) && MPCRBM_Function::get_cpt() === $post_type )
						|| 0 === strpos( (string) $screen->taxonomy, 'mpcrbm' )
						|| false !== strpos( (string) $screen->id, 'mpcrbm' );
				}
				return (bool) apply_filters( 'mpcrbm_is_plugin_admin_screen', $is_ours, $screen, $hook_suffix );
			}

			public function admin_enqueue( $hook_suffix = '' ) {
				// The media library (and with it the MediaElement player that turns
				// .wp-video-shortcode markup into a player), the editor, CodeMirror and the
				// settings scripts are only used on this plugin's own screens. Loading them on
				// every wp-admin page - Comments included - widened what stored markup there
				// could turn into.
				if ( ! self::is_plugin_admin_screen( $hook_suffix ) ) {
					return;
				}
				$this->global_enqueue();

				// WordPress Core Admin Assets
				wp_enqueue_editor();
				wp_enqueue_media();
				wp_enqueue_script( 'jquery-ui-sortable' );
				wp_enqueue_style( 'wp-color-picker' );
				wp_enqueue_script( 'wp-color-picker' );
				wp_enqueue_style( 'wp-codemirror' );
				wp_enqueue_script( 'wp-codemirror' );

				// 1. FIXED: Separated handles and corrected wp_enqueue_script for timepicker
				wp_enqueue_style( 'jquery-timepicker', MPCRBM_PLUGIN_URL . 'mp_global/assets/admin/jquery.timepicker.min.css', array(), '1.0.0' );
				wp_enqueue_script( 'jquery-timepicker-js', MPCRBM_PLUGIN_URL . 'mp_global/assets/admin/jquery.timepicker.min.js', array( 'jquery' ), '1.0.0', true );

				// 2. Form Field Dependency
				wp_enqueue_script( 'form-field-dependency', MPCRBM_PLUGIN_URL . 'mp_global/assets/admin/form-field-dependency.js', array( 'jquery' ), '1.0.0', false );

				// 3. Admin Settings (Global)
				$settings_js_path  = __DIR__ . '/assets/admin/mpcrbm_admin_settings.js';
				$settings_css_path = __DIR__ . '/assets/admin/mpcrbm_admin_settings.css';

				wp_enqueue_script( 
					'mpcrbm_admin_settings', 
					MPCRBM_PLUGIN_URL . 'mp_global/assets/admin/mpcrbm_admin_settings.js', 
					array( 'jquery' ), 
					file_exists( $settings_js_path ) ? filemtime( $settings_js_path ) : MPCRBM_PLUGIN_VERSION, 
					true 
				);
				
				wp_enqueue_style( 
					'mpcrbm_admin_settings', 
					MPCRBM_PLUGIN_URL . 'mp_global/assets/admin/mpcrbm_admin_settings.css', 
					array(), 
					file_exists( $settings_css_path ) ? filemtime( $settings_css_path ) : MPCRBM_PLUGIN_VERSION 
				);

				// 4. Multi-location support assets
				wp_enqueue_style( 'mpcrbm_multi_location', MPCRBM_PLUGIN_URL . 'assets/admin/mpcrbm_multi_location.css', array(), MPCRBM_PLUGIN_VERSION );
				wp_enqueue_script( 'mpcrbm_multi_location', MPCRBM_PLUGIN_URL . 'assets/admin/mpcrbm_multi_location.js', array( 'jquery' ), MPCRBM_PLUGIN_VERSION, true );

				do_action( 'mpcrbm_admin_enqueue' );
			}

			public function frontend_enqueue() {
				$this->global_enqueue();
				do_action( 'mpcrbm_frontend_enqueue' );
			}

			public function mpcrbm_admin_head() {
				$this->js_constant();
			}

			public function mpcrbm_frontend_head() {
				$this->js_constant();
			}

			public function js_constant() {
				// Register and enqueue your JavaScript file (if you have one)
				wp_register_script( 'mpcrbm-custom-js-constant', MPCRBM_PLUGIN_URL . '/mp_global/assets/mpcr-custom-js-constant.js', array( 'jquery' ), '1.0', true );
				wp_enqueue_script( 'mpcrbm-custom-js-constant' );
				// Prepare inline JavaScript
				$mp_js_constants = '
                let mpcrbm_currency_symbol = "";
                let mpcrbm_currency_position = "";
                let mpcrbm_currency_decimal = "";
                let mpcrbm_currency_thousands_separator = "";
                let mpcrbm_num_of_decimal = "";
                let mpcrbm_ajax_url = "' . esc_url( MPCRBM_Global_Function::ajax_url() ) . '";
                let mpcrbm_site_url = "' . esc_url( site_url() ) . '";
                let mpcrbm_empty_image_url = "' . esc_attr( MPCRBM_PLUGIN_URL . '/mp_global/assets/images/no_image.png' ) . '";
                let mpcrbm_date_format = "' . esc_attr( MPCRBM_Global_Function::get_settings( 'mpcrbm_global_settings', 'date_format', 'D d M , yy' ) ) . '";
                let mpcrbm_date_format_without_year = "' . esc_attr( MPCRBM_Global_Function::get_settings( 'mpcrbm_global_settings', 'date_format_without_year', 'D d M' ) ) . '";
            ';
				// Currency constants for the frontend price formatter. WooCommerce is the
				// source when it's active; otherwise (Custom Payment booking mode) they
				// come from the plugin's own Currency Settings tab. Leaving them empty
				// would make every JS-rendered price on the site lose its symbol and
				// separators, so there is always a source.
				if ( MPCRBM_Global_Function::check_woocommerce() == 1 ) {
					$mp_js_constants .= '
                    mpcrbm_currency_symbol = "' . esc_js( get_woocommerce_currency_symbol() ) . '";
                    mpcrbm_currency_position = "' . esc_attr( get_option( "woocommerce_currency_pos" ) ) . '";
                    mpcrbm_currency_decimal = "' . esc_html( wc_get_price_decimal_separator() ) . '";
                    mpcrbm_currency_thousands_separator = "' . esc_js( wc_get_price_thousand_separator() ) . '";
                    mpcrbm_num_of_decimal = "' . absint( get_option( "woocommerce_price_num_decimals", 2 ) ) . '";
                ';
				} else {
					$mpcrbm_cur = MPCRBM_Global_Function::native_currency_config();
					// WooCommerce names its positions left/right/left_space/right_space —
					// the Currency Settings tab uses the same vocabulary, so the JS
					// formatter needs no branch of its own.
					$mp_js_constants .= '
                    mpcrbm_currency_symbol = "' . esc_js( $mpcrbm_cur['symbol'] ) . '";
                    mpcrbm_currency_position = "' . esc_js( $mpcrbm_cur['position'] ) . '";
                    mpcrbm_currency_decimal = "' . esc_js( $mpcrbm_cur['decimal_separator'] ) . '";
                    mpcrbm_currency_thousands_separator = "' . esc_js( $mpcrbm_cur['thousand_separator'] ) . '";
                    mpcrbm_num_of_decimal = "' . absint( $mpcrbm_cur['decimals'] ) . '";
                ';
				}
				// Add inline script after enqueuing main script
				wp_add_inline_script( 'mpcrbm-custom-js-constant', $mp_js_constants, 'before' );
			}
		}
		new MPCRBM_Global_File_Load();
	}