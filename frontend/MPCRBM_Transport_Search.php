<?php
if ( ! defined( 'ABSPATH' ) ) {
    die; // Exit if accessed directly
}
/*
 * @Author 		MagePeople Team
 * Copyright: 	mage-people.com
 */
if ( ! class_exists( 'MPCRBM_Transport_Search' ) ) {
    class MPCRBM_Transport_Search {
        public function __construct() {
            add_action( 'mpcrbm_transport_search', [ $this, 'transport_search' ], 10, 2 );
            //add_action('mpcrbm_transport_search_form', [$this, 'transport_search_form'], 10, 2);
            /*******************/
            add_action( 'wp_ajax_mpcrbm_get_map_search_result', [ $this, 'mpcrbm_get_map_search_result' ] );
            add_action( 'wp_ajax_nopriv_mpcrbm_get_map_search_result', [ $this, 'mpcrbm_get_map_search_result' ] );
            add_action( 'wp_ajax_mpcrbm_get_map_search_result_redirect', [ $this, 'mpcrbm_get_map_search_result_redirect' ] );
            add_action( 'wp_ajax_nopriv_mpcrbm_get_map_search_result_redirect', [ $this, 'mpcrbm_get_map_search_result_redirect' ] );
            /*********************/
            add_action( 'wp_ajax_mpcrbm_get_end_place', [ $this, 'mpcrbm_get_end_place' ] );
            add_action( 'wp_ajax_nopriv_mpcrbm_get_end_place', [ $this, 'mpcrbm_get_end_place' ] );
            /**************************/
            add_action( 'wp_ajax_mpcrbm_get_extra_service', [ $this, 'mpcrbm_get_extra_service' ] );
            add_action( 'wp_ajax_nopriv_mpcrbm_get_extra_service', [ $this, 'mpcrbm_get_extra_service' ] );
            /*******************************/
            add_action( 'wp_ajax_mpcrbm_get_extra_service_summary', [ $this, 'mpcrbm_get_extra_service_summary' ] );
            add_action( 'wp_ajax_nopriv_mpcrbm_get_extra_service_summary', [ $this, 'mpcrbm_get_extra_service_summary' ] );

            // Multi-location support
            add_action( 'wp_ajax_mpcrbm_get_dropoff_locations', [ $this, 'mpcrbm_get_dropoff_locations' ] );
            add_action( 'wp_ajax_nopriv_mpcrbm_get_dropoff_locations', [ $this, 'mpcrbm_get_dropoff_locations' ] );

            add_action( 'mpcrbm_left_side_car_filter', [ $this, 'mpcrbm_left_side_car_filter' ], 10 , 1);
        }

        public function mpcrbm_left_side_car_filter( $left_side_filter ){
            // Example data (replace it with your dynamic $left_side_filter)


            // Define nice display titles
            $titles = array(
                'mpcrbm_car_type'         => esc_html__( 'Car Type', 'car-rental-manager' ),
                'mpcrbm_fuel_type'        => esc_html__( 'Fuel Type', 'car-rental-manager' ),
                'mpcrbm_seating_capacity' => esc_html__( 'Seating Capacity', 'car-rental-manager' ),
                'mpcrbm_car_brand'        => esc_html__( 'Car Brand', 'car-rental-manager' ),
                'mpcrbm_make_year'        => esc_html__( 'Make Year', 'car-rental-manager' ),
            ); ?>

            <div class="mpcrbm-left-filter">
                <button class="mpcrbm_filter_btn">
                    <i class="fas fa-sliders-h"></i>
                    <?php esc_attr_e( 'Filter Cars', 'car-rental-manager' );?>
                </button>
                <?php
                foreach ( $left_side_filter as $taxonomy => $values ) {

                    if( is_array( $values ) && !empty( $values ) ){
                        $title = isset( $titles[$taxonomy] ) ? $titles[$taxonomy] : ucfirst( str_replace('mpcrbm_', '', $taxonomy ) ); ?>
                        <div class="mpcrbm-filter-group" data-filter="mpcrbm_car_brand">
                            <h5 class="mpcrbm-filter-title">
                                <span><?php echo esc_attr( $title );?></span>
                                <i class="fas fa-chevron-down mpcrbm-filter-arrow"></i>
                            </h5>
                            <ul class="mpcrbm-filter-list">
                                <?php foreach ( $values as $value ) { ?>
                                    <li><label><input class="mpcrbm-filter-checkbox" type="checkbox" value="<?php echo esc_attr( $value );?>"> <?php echo esc_attr( $value );?></label></li>
                                <?php } ?>
                            </ul>
                        </div>
                    <?php }

                } ?>

            </div>
        <?php }

        public function transport_search( $params, $search_date = [] ) {
            $display_map = MPCRBM_Global_Function::get_settings( 'mpcrbm_map_api_settings', 'display_map', 'enable' );
            $price_based = $params['price_based'] ?: 'dynamic';
            $price_based = $display_map == 'disable' ? 'manual' : $price_based;
            $progressbar = $params['progressbar'] ?: 'yes';
            $form_style  = $params['form'] ?: 'horizontal';
            $map         = $params['map'] ?: 'yes';
            $map         = $display_map == 'disable' ? 'no' : $map;

            $is_title    			= $params['title'] ?: 'no';
            $ajax_search    			= $params['ajax_search'] ?: 'no';
            $search_result_show    		= $params['search_result'] ?: 'no';
            $search_result_same_page    = $params['search_result_same_page'] ?: 'no';

            ob_start();
            do_shortcode( '[shop_messages]' );
            echo wp_kses_post( ob_get_clean() );
            //echo '<pre>';print_r($params);echo '</pre>';
            include( MPCRBM_Function::template_path( 'registration/registration_layout.php' ) );
        }

        public function mpcrbm_get_map_search_result() {
            // Security check - verify nonce BEFORE any state-changing side effect (empty_cart).
            if ( ! isset( $_POST['mpcrbm_transportation_type_nonce'] )
                || ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['mpcrbm_transportation_type_nonce'] ) ), 'mpcrbm_transportation_type_nonce' ) ) {
                wp_die( esc_html__( 'Security check failed', 'car-rental-manager' ) );
            }
            if ( function_exists( 'WC' ) && WC()->cart ) {
                WC()->cart->empty_cart();
            }
            $is_redirect = 'no';
            include( MPCRBM_Function::template_path( 'registration/choose_vehicles.php' ) );
            die(); // Ensure further execution stops after outputting the JavaScript
        }

        public static function is_valid_page_slug( $slug ) {
            if ( empty( $slug ) || ! is_scalar( $slug ) ) {
                return false;
            }
            $slug = sanitize_text_field( (string) $slug );
            if ( '' === $slug || 'no' === strtolower( $slug ) ) {
                return false;
            }
            $page = get_page_by_path( $slug );
            return ( $page instanceof WP_Post && in_array( $page->post_status, array( 'publish', 'private' ), true ) );
        }

        public function mpcrbm_get_map_search_result_redirect() {
            // Security check - verify nonce BEFORE any side effects or output buffering.
            if ( ! isset( $_POST['mpcrbm_transportation_type_nonce'] ) ) {
                wp_die( esc_html__( 'Security check failed', 'car-rental-manager' ) );
            }
            $nonce = sanitize_text_field( wp_unslash( $_POST['mpcrbm_transportation_type_nonce'] ) );
            if ( ! wp_verify_nonce( $nonce, 'mpcrbm_transportation_type_nonce' ) ) {
                wp_die( esc_html__( 'Security check failed', 'car-rental-manager' ) );
            }

            $raw_progress_bar = isset( $_POST['progress_bar'] ) ? sanitize_text_field( wp_unslash( $_POST['progress_bar'] ) ) : '';
            $progress_bar     = in_array( $raw_progress_bar, array( 'yes', 'no' ), true ) ? $raw_progress_bar : '';

            ob_start(); // Output buffering শুরু

            if ( function_exists( 'WC' ) && WC()->cart ) {
                WC()->cart->empty_cart();
            }

            // Cookie থেকে distance/duration
            $distance = isset( $_COOKIE['mpcrbm_distance'] ) ? absint( $_COOKIE['mpcrbm_distance'] ) : '';
            $duration = isset( $_COOKIE['mpcrbm_duration'] ) ? absint( $_COOKIE['mpcrbm_duration'] ) : '';

            $is_redirect = 'yes';
            include( MPCRBM_Function::template_path( 'registration/choose_vehicles.php' ) );

            $content = ob_get_clean(); // Buffer content get & clean
            $content = MPCRBM_Function::neutralize_shortcodes_in_html( $content );

            // Store only whitelisted, sanitised search parameters in the session (never raw $_POST).
            $sanitized_search_data = array(
                'start_place'  => isset( $_POST['start_place'] ) ? MPCRBM_Function::sanitize_location( wp_unslash( $_POST['start_place'] ) ) : '',
                'end_place'    => isset( $_POST['end_place'] ) ? MPCRBM_Function::sanitize_location( wp_unslash( $_POST['end_place'] ) ) : '',
                'start_date'   => isset( $_POST['start_date'] ) ? sanitize_text_field( wp_unslash( $_POST['start_date'] ) ) : '',
                'start_time'   => isset( $_POST['start_time'] ) ? sanitize_text_field( wp_unslash( $_POST['start_time'] ) ) : '',
                'return_date'  => isset( $_POST['return_date'] ) ? sanitize_text_field( wp_unslash( $_POST['return_date'] ) ) : '',
                'return_time'  => isset( $_POST['return_time'] ) ? sanitize_text_field( wp_unslash( $_POST['return_time'] ) ) : '',
                'price_based'  => isset( $_POST['price_based'] ) ? sanitize_text_field( wp_unslash( $_POST['price_based'] ) ) : '',
                'two_way'      => isset( $_POST['two_way'] ) ? absint( wp_unslash( $_POST['two_way'] ) ) : 2,
                'waiting_time' => isset( $_POST['waiting_time'] ) ? absint( wp_unslash( $_POST['waiting_time'] ) ) : 0,
                'fixed_time'   => isset( $_POST['fixed_time'] ) ? sanitize_text_field( wp_unslash( $_POST['fixed_time'] ) ) : '',
                'progress_bar' => $progress_bar,
            );

            if ( session_status() === PHP_SESSION_NONE ) {
                session_start();
            }
            $_SESSION['custom_content'] = $content;
            $_SESSION['progress_bar']   = $progress_bar;
            $_SESSION['search_date']    = $sanitized_search_data;
            session_write_close();

            // Read the search result page slug from plugin settings on the server (never trust $_POST).
            $search_page_slug = MPCRBM_Global_Function::get_settings( 'mpcrbm_general_settings', 'enable_view_search_result_page', 'transport-result' );
            $search_page_slug = is_scalar( $search_page_slug ) ? sanitize_text_field( (string) $search_page_slug ) : '';

            if ( ! self::is_valid_page_slug( $search_page_slug ) ) {
                $search_page_slug = 'transport-result';
            }
            $search_page  = get_page_by_path( $search_page_slug );
            $redirect_url = $search_page ? get_permalink( $search_page ) : home_url( '/' . $search_page_slug . '/' );

            echo wp_json_encode( $redirect_url );
            wp_die();
        }


        public function mpcrbm_get_end_place() {
            include( MPCRBM_Function::template_path( 'registration/get_end_place.php' ) );
            die();
        }

        public function mpcrbm_get_extra_service() {
            include( MPCRBM_Function::template_path( 'registration/extra_service.php' ) );
            die();
        }

        public function mpcrbm_get_extra_service_summary() {
            include( MPCRBM_Function::template_path( 'registration/extra_service_summary.php' ) );
            die();
        }

        public function search_transport() {
            // Verify nonce
            if (
                ! isset( $_POST['mpcrbm_transportation_type_nonce'] ) ||
                ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['mpcrbm_transportation_type_nonce'] ) ), 'mpcrbm_transportation_type_nonce' )
            ) {
                wp_send_json_error( array( 'message' => esc_html__( 'Security check failed', 'car-rental-manager' ) ) );
                wp_die();
            }
            // Store search parameters in session
            if ( isset( $_POST['mpcrbm_start_place'] ) ) {
                $_SESSION['mpcrbm_start_place'] =  MPCRBM_Function::sanitize_location( wp_unslash( $_POST['mpcrbm_start_place'] ) );
            }
            if ( isset( $_POST['mpcrbm_end_place'] ) ) {
                $_SESSION['mpcrbm_end_place'] = MPCRBM_Function::sanitize_location( wp_unslash( $_POST['mpcrbm_end_place'] ) );
            }
            if ( isset( $_POST['mpcrbm_start_date'] ) ) {
                $_SESSION['mpcrbm_start_date'] = sanitize_text_field( wp_unslash( $_POST['mpcrbm_start_date'] ) );
            }
            // Redirect to search results
            $redirect_url = 'mpcrbm-search';
            wp_safe_redirect( home_url( $redirect_url ) );
            exit();
        }

        /**
         * Get available dropoff locations for multi-location support
         */
        public function mpcrbm_get_dropoff_locations() {
            // The only caller (mpcrbm_registration.js) sends mpcrbm_ajax.nonce, which is
            // created for 'mpcrbm_transportation_type_nonce'. Checking it against
            // 'mpcrbm_nonce' (the settings-form nonce, never handed to the front end) failed
            // every request, so the return-location list never followed the pick-up choice.
            if ( ! isset( $_POST['nonce'] ) || ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['nonce'] ) ), 'mpcrbm_transportation_type_nonce' ) ) {
                wp_send_json_error( array( 'message' => esc_html__( 'Security check failed', 'car-rental-manager' ) ) );
            }

            $pickup_location = isset( $_POST['pickup_location'] ) ? MPCRBM_Function::sanitize_location( wp_unslash( $_POST['pickup_location'] ) ) : '';
            $vehicle_ids = isset( $_POST['vehicle_ids'] ) ? array_map( 'intval', $_POST['vehicle_ids'] ) : array();

            if ( empty( $pickup_location ) ) {
                wp_send_json_error( array( 'message' => esc_html__( 'Pickup location is required', 'car-rental-manager' ) ) );
            }

            $available_locations = array();

            // If specific vehicles are provided, check their multi-location settings
            if ( ! empty( $vehicle_ids ) ) {
                foreach ( $vehicle_ids as $vehicle_id ) {
                    $dropoff_locations = MPCRBM_Function::get_vehicle_dropoff_locations( $vehicle_id, $pickup_location );
                    $available_locations = array_merge( $available_locations, $dropoff_locations );
                }
            } else {
                // Get all vehicles and their dropoff locations
                $all_vehicles = MPCRBM_Query::query_transport_list( 'manual' );
                if ( $all_vehicles->found_posts > 0 ) {
                    foreach ( $all_vehicles->posts as $vehicle ) {
                        $dropoff_locations = MPCRBM_Function::get_vehicle_dropoff_locations( $vehicle->ID, $pickup_location );
                        $available_locations = array_merge( $available_locations, $dropoff_locations );
                    }
                }
            }

            // Remove duplicates and get location names
            $available_locations = array_unique( $available_locations );
            $location_data = array();

            foreach ( $available_locations as $location_slug ) {
                $location_name = MPCRBM_Function::get_taxonomy_name_by_slug( $location_slug, 'mpcrbm_locations' );
                if ( $location_name ) {
                    $location_data[] = array(
                        'slug' => $location_slug,
                        'name' => $location_name
                    );
                }
            }

            wp_send_json_success( array( 'locations' => $location_data ) );
        }
    }
    new MPCRBM_Transport_Search();
}
