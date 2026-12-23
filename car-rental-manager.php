<?php
	/**
	 * Plugin Name:       Car Rental Manager – Online Vehicle Booking System
	 * Plugin URI:        https://wordpress.org/plugins/car-rental-manager
	 * Description:       A complete car rental solution for WordPress by MagePeople. Manage bookings, vehicles, pricing, and availability with ease.
	 * Version:           1.5.10
	 * Author:            MagePeople Team
	 * Author URI:        https://www.mage-people.com/
	 * License:           GPL v2 or later
	 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
	 * Text Domain:       car-rental-manager
	 * Domain Path:       /languages
	 */
	if ( ! defined( 'ABSPATH' ) ) {
		die;
	} // Cannot access pages directly.

	require_once __DIR__ . '/vendor/appneck/wordpress-sdk/appneck-wordpress-sdk/appneck-sdk.php';
	appneck_sdk_load_latest();

	$GLOBALS['car_rental_manager_appneck_sdk'] = \Appneck\Sdk\Sdk::bootstrap(
		'pk_Ajs91mhdDxdcf0Oty5lTlnChNpipSoFT',  // your API key
		'sk_1bwg37phLHBmiWDkW5I3C9LdISkAotuHnaWpuvQY1Mo2svmU', // your product secret
		'https://appneck.com',                  // the Appneck server URL
		__FILE__                                // so the SDK can hook activation/deactivation
	);

	if ( ! class_exists( 'MPCRBM_Plugin' ) ) {
		class MPCRBM_Plugin {
			public function __construct() {
				$this->load_plugin();
				add_filter( 'theme_page_templates', array( $this, 'activation_template_create' ), 10, 3 );
				add_filter( 'template_include', array( $this, 'change_page_template' ), 99 );
				add_action( 'admin_init', array( $this, 'assign_template_to_page' ) );
                add_action('wp_enqueue_scripts', array($this, 'enqueue_frontend_assets'));
				add_filter( 'map_meta_cap', array( $this, 'protect_plugin_meta' ), 10, 4 );
			}

			/**
			 * Keep the plugin's own post meta out of WordPress' generic custom-field
			 * writers: the Custom Fields box, wp_ajax_add_meta, XML-RPC custom_fields
			 * and REST meta. All of them check these capabilities. Without this, any
			 * user who can edit a post (a Contributor on their own draft) could store
			 * raw values in mpcrbm_* keys that the plugin trusts when it renders a car,
			 * or in the hidden-product links (link_wc_product, link_mpcrbm_id,
			 * check_if_run_once) that the car save, trash and delete handlers follow.
			 *
			 * The plugin saves car settings with update_post_meta(), which does not
			 * check capabilities, so its own handlers are unaffected. map_meta_cap is
			 * used rather than is_protected_meta so translation plugins that copy only
			 * non-protected meta keep copying car settings.
			 */
			public function protect_plugin_meta( $caps, $cap, $user_id, $args ) {
				if ( in_array( $cap, array( 'add_post_meta', 'edit_post_meta', 'delete_post_meta' ), true )
					&& isset( $args[1] ) && is_string( $args[1] )
					&& ( preg_match( '/^_?mpcrbm_/', $args[1] ) || in_array( $args[1], array( 'link_wc_product', 'link_mpcrbm_id', 'check_if_run_once' ), true ) ) ) {
					$caps[] = 'do_not_allow';
				}

				return $caps;
			}

			private function load_plugin(): void {
				include_once( ABSPATH . 'wp-admin/includes/plugin.php' );
				
				if ( ! defined( 'MPCRBM_PLUGIN_DIR' ) ) {
					define( 'MPCRBM_PLUGIN_DIR', dirname( __FILE__ ) );
				}
				if ( ! defined( 'MPCRBM_PLUGIN_URL' ) ) {
					define( 'MPCRBM_PLUGIN_URL', plugin_dir_url( __FILE__ ) );
				}
				if ( ! defined( 'MPCRBM_PLUGIN_VERSION' ) ) {
					define( 'MPCRBM_PLUGIN_VERSION', '1.5.10' );
				}
                if (!defined('MPCRBM_PRO_PLUGIN_NAME')) {
                    define('MPCRBM_PRO_PLUGIN_NAME', 'car-rental-manager-pro/MPCRBM_Plugin_Pro.php');
                }
				require_once MPCRBM_PLUGIN_DIR . '/mp_global/MPCRBM_Global_File_Load.php';

				// WooCommerce is OPTIONAL. The plugin always boots: the CPT, settings,
				// search and pricing engine work either way. Which flow actually takes a
				// booking is decided by the explicit Booking Mode setting
				// (inc/MPCRBM_Booking_Mode.php) — WooCommerce cart/checkout, or the
				// plugin's own standalone "Custom Payment" checkout.
				//
				// The installer is only offered while WooCommerce is genuinely missing,
				// and it is non-blocking: an admin who intends to run Custom Payment can
				// dismiss it and never see it again.
				if ( is_admin() && MPCRBM_Global_Function::check_woocommerce() !== 1 ) {
					require_once MPCRBM_PLUGIN_DIR . '/inc/MPCRBM_Woo_Installer.php';
				}

				self::on_activation_page_create();
				require_once MPCRBM_PLUGIN_DIR . '/inc/MPCRBM_Dependencies.php';
				add_action( 'init', array( $this, 'mpcrbm_register_cpt' ) );
			}

			/**
			 * Runs on plugin activation. Flags the activation so the WooCommerce
			 * installer popup can redirect to the car list once WooCommerce is active.
			 */
			public static function on_activation(): void {
				set_transient( 'mpcrbm_plugin_activated', true, 60 );
			}

			public static function on_activation_page_create(): void {
				if ( did_action( 'wp_loaded' ) ) {
					self::create_pages();
				} else {
					add_action( 'wp_loaded', array( __CLASS__, 'create_pages' ) );
				}
			}

			public static function create_pages() {
				// Create pages only if they don't exist
				if ( ! MPCRBM_Global_Function::get_page_by_slug( 'mpcrbm-search' ) ) {
					$search_page = array(
						'post_type'    => 'page',
						'post_name'    => 'mpcrbm-search',
						'post_title'   => 'Search Transport',
						'post_content' => '[mpcrbm_booking]',
						'post_status'  => 'publish'
					);
					wp_insert_post( $search_page );
				}

				if ( ! MPCRBM_Global_Function::get_page_by_slug( 'mpcrbm-search-inline' ) ) {
					$search_page = array(
						'post_type'    => 'page',
						'post_name'    => 'mpcrbm-search-inline',
						'post_title'   => 'Search Transport Inline',
						'post_content' => '[mpcrbm_booking form="inline"]',
						'post_status'  => 'publish'
					);
					wp_insert_post( $search_page );
				}

				if ( ! MPCRBM_Global_Function::get_page_by_slug( 'transport-result' ) ) {
					$search_page = array(
						'post_type'    => 'page',
						'post_name'    => 'transport-result',
						'post_title'   => 'Car Search Result',
						'post_status'  => 'publish'
					);
					wp_insert_post( $search_page );
				}
			}

			public function activation_template_create( $templates ) {
				$template_path                    = 'transport_result.php';
				$page_templates[ $template_path ] = 'Car Result';
				foreach ( $page_templates as $tk => $tv ) {
					$templates[ $tk ] = $tv;
				}
				flush_rewrite_rules();

				return $templates;
			}

			public function change_page_template( $template ) {
				$page_temp_slug                   = get_page_template_slug( get_the_ID() );
				$template_path                    = 'transport_result.php';
				$page_templates[ $template_path ] = 'Car Result';
				if ( isset( $page_templates[ $page_temp_slug ] ) ) {
					$template = plugin_dir_path( __FILE__ ) . '/' . $page_temp_slug;
				}

				return $template;
			}

			public function assign_template_to_page() {
				// Check if the page 'transport-result' exists
				$page = get_page_by_path( 'transport-result' );
				if ( $page ) {
					// Update the page meta to assign the template
					update_post_meta( $page->ID, '_wp_page_template', 'transport_result.php' );
				}
			}

            public function enqueue_frontend_assets() {
                if (is_page_template('transport-result.php')) {
                    wp_enqueue_style(
                        'mpcrbm-file-upload',
                        MPCRBM_PLUGIN_URL . '/assets/css/file-upload.css',
                        array(),
	                    MPCRBM_PLUGIN_VERSION
                    );
                }
            }

			function mpcrbm_register_cpt() {
				$cpt   = MPCRBM_Function::get_cpt();
				$label = MPCRBM_Function::get_name();
				$slug  = MPCRBM_Function::get_slug();
				$icon  = MPCRBM_Function::get_icon();

				$labels = [
								'name'                  => $label,
								'singular_name'         => $label,
								'menu_name'             => $label,
								'name_admin_bar'        => $label,
								'archives'              => $label . ' ' . esc_html__( ' List', 'car-rental-manager' ),
								'attributes'            => $label . ' ' . esc_html__( ' List', 'car-rental-manager' ),
								'parent_item_colon'     => $label . ' ' . esc_html__( ' Item:', 'car-rental-manager' ),
								'all_items'             => esc_html__( 'All ', 'car-rental-manager' ) . ' ' . $label,
								'add_new_item'          => esc_html__( 'Add New ', 'car-rental-manager' ) . ' ' . $label,
								'add_new'               => esc_html__( 'Add New ', 'car-rental-manager' ) . ' ' . $label,
								'new_item'              => esc_html__( 'New ', 'car-rental-manager' ) . ' ' . $label,
								'edit_item'             => esc_html__( 'Edit ', 'car-rental-manager' ) . ' ' . $label,
								'update_item'           => esc_html__( 'Update ', 'car-rental-manager' ) . ' ' . $label,
								'view_item'             => esc_html__( 'View ', 'car-rental-manager' ) . ' ' . $label,
								'view_items'            => esc_html__( 'View ', 'car-rental-manager' ) . ' ' . $label,
								'search_items'          => esc_html__( 'Search ', 'car-rental-manager' ) . ' ' . $label,
								'not_found'             => $label . ' ' . esc_html__( ' Not found', 'car-rental-manager' ),
								'not_found_in_trash'    => $label . ' ' . esc_html__( ' Not found in Trash', 'car-rental-manager' ),
								'featured_image'        => $label . ' ' . esc_html__( ' Feature Image', 'car-rental-manager' ),
								'set_featured_image'    => esc_html__( 'Set ', 'car-rental-manager' ) . ' ' . $label . ' ' . esc_html__( ' featured image', 'car-rental-manager' ),
								'remove_featured_image' => esc_html__( 'Remove ', 'car-rental-manager' ) . ' ' . $label . ' ' . esc_html__( ' featured image', 'car-rental-manager' ),
								'use_featured_image'    => esc_html__( 'Use as featured image', 'car-rental-manager' ) . ' ' . $label . ' ' . esc_html__( ' featured image', 'car-rental-manager' ),
								'insert_into_item'      => esc_html__( 'Insert into ', 'car-rental-manager' ) . ' ' . $label,
								'uploaded_to_this_item' => esc_html__( 'Uploaded to this ', 'car-rental-manager' ) . ' ' . $label,
								'items_list'            => $label . ' ' . esc_html__( ' list', 'car-rental-manager' ),
								'items_list_navigation' => $label . ' ' . esc_html__( ' list navigation', 'car-rental-manager' ),
								'filter_items_list'     => esc_html__( 'Filter ', 'car-rental-manager' ) . ' ' . $label . ' ' . esc_html__( ' list', 'car-rental-manager' )
				];

				$args = [
					'public'              => true,
					'labels'              => $labels,
					'menu_icon'           => $icon,
					'supports'            => [ 'title', 'editor', 'thumbnail' ],
					'show_in_rest'        => true,
					'capability_type'     => 'post',
					'publicly_queryable'  => true,
					'show_ui'             => true,
					'exclude_from_search' => false,  // try enabling this
					'show_in_nav_menus'   => true,
					'has_archive'         => true,   // this helps with single pages too
					'rewrite'             => [ 'slug' => $slug, 'with_front' => false ],
				];

				register_post_type( $cpt, $args );

				// Booking records. Both post types have been written to since long before
				// they were registered (see MPCRBM_Woocommerce::mpcrbm_cpt_data()) —
				// registering them makes the data a first-class post type that
				// get_post_type() checks and capability mapping can rely on.
				//
				// Registered HERE rather than in MPCRBM_CPT because that class only loads
				// in wp-admin, while the standalone Custom Payment checkout creates and
				// reads bookings on the frontend. In Custom Payment mode
				// MPCRBM_Offline_Checkout (free) / MPCRBM_Native_Checkout (Pro) write the
				// SAME meta schema the WooCommerce bridge does, so one booking list covers
				// both flows.
				$booking_args = [
					'label'               => esc_html__( 'Car Rental Bookings', 'car-rental-manager' ),
					'public'              => false,
					'publicly_queryable'  => false,
					'show_ui'             => false,
					'show_in_menu'        => false,
					'show_in_rest'        => false,
					'exclude_from_search' => true,
					'show_in_nav_menus'   => false,
					'has_archive'         => false,
					'supports'            => [ 'title' ],
					'capability_type'     => 'post',
					'rewrite'             => false,
				];
				register_post_type( 'mpcrbm_booking', $booking_args );

				// The sibling extra-service records use the post type "mpcrbm_service_booking",
				// which is 22 characters — over WordPress's 20-character limit, so
				// register_post_type() rejects it with a _doing_it_wrong() notice. It is
				// deliberately NOT registered: every existing site already has rows stored
				// under that exact name, and renaming it would orphan their historical
				// extra-service data. wp_insert_post()/WP_Query both work fine with an
				// unregistered type, which is how those records have always been read and
				// written (see MPCRBM_Woocommerce::checkout_order_processed()).
			}

		}
		register_activation_hook( __FILE__, array( 'MPCRBM_Plugin', 'on_activation' ) );
		new MPCRBM_Plugin();
	}
