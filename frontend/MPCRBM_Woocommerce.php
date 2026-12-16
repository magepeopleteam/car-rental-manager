<?php
/*
* @Author 		MagePeople Team
* Copyright: 	mage-people.com
*/
if ( ! defined( 'ABSPATH' ) ) {
    die;
} // Cannot access pages directly.
if ( ! class_exists( 'MPCRBM_Woocommerce' ) ) {
    class MPCRBM_Woocommerce {
        private $custom_order_data = array(); // Property to store the data
        private $ordered_item_name;

        /**
         * Public so the standalone Custom Payment checkout computes the deposit with the
         * exact same rule as the WooCommerce cart. Duplicating the percentage/flat logic
         * there meant the two flows could quietly disagree on what a customer owes.
         *
         * @param float $base_price The VEHICLE rate per car - never the grand total, or a
         *                          percentage deposit would be charged on the extras too.
         */
        public static function calculate_security_deposit( $post_id, $base_price = 0 ) {
            $enable = get_post_meta( $post_id, 'mpcrbm_security_deposit_enable', true );
            if ( $enable !== 'on' ) {
                return 0;
            }
            $amount = get_post_meta( $post_id, 'mpcrbm_security_deposit', true );
            $amount = ( $amount !== '' && $amount !== false ) ? floatval( $amount ) : 0;
            if ( $amount <= 0 ) {
                return 0;
            }
            $type = get_post_meta( $post_id, 'mpcrbm_security_deposit_type', true );
            if ( $type === 'percentage' ) {
                return $base_price > 0 ? round( $base_price * $amount / 100, 2 ) : 0;
            }
            return $amount;
        }

        public function __construct() {
            add_action( 'woocommerce_checkout_update_order_meta', array( $this, 'product_custom_field_to_custom_order_notes' ), 100, 2 );
            add_filter( 'woocommerce_add_cart_item_data', array( $this, 'cart_item_data' ), 90, 3 );
            add_action( 'woocommerce_before_calculate_totals', array( $this, 'before_calculate_totals' ), 90 );
            add_action( 'woocommerce_cart_calculate_fees', array( $this, 'add_security_deposit_fee' ), 90 );
            add_filter( 'woocommerce_cart_item_thumbnail', array( $this, 'cart_item_thumbnail' ), 90, 3 );
            add_filter( 'woocommerce_get_item_data', array( $this, 'get_item_data' ), 90, 2 );
            //************//
            add_action( 'woocommerce_after_checkout_validation', array( $this, 'after_checkout_validation' ) );
            add_action( 'woocommerce_checkout_create_order_line_item', array( $this, 'checkout_create_order_line_item' ), 90, 4 );
            add_filter( 'woocommerce_order_item_display_meta_value', array( $this, 'order_item_display_meta_value' ), 10, 3 );
            // add_action('woocommerce_checkout_order_processed', array($this, 'checkout_order_processed'));
            add_action( 'woocommerce_before_thankyou', array( $this, 'checkout_order_processed' ) );
            add_filter( 'woocommerce_order_status_changed', array( $this, 'order_status_changed' ) );
            /*****************************/
            add_action( 'wp_ajax_mpcrbm_add_to_cart', [ $this, 'mpcrbm_add_to_cart' ] );
            add_action( 'wp_ajax_nopriv_mpcrbm_add_to_cart', [ $this, 'mpcrbm_add_to_cart' ] );
        }

        public function product_custom_field_to_custom_order_notes( $order_id, $data ) {
            foreach ( $data as $key => $value ) {
                if ( strpos( $key, 'order' ) === 0 ) {
                    $this->custom_order_data[ $key ] = $value;
                }
            }
        }

        /**
         * woocommerce_add_cart_item_data FILTER callback.
         *
         * It must always hand back the value it was given. The early exits below
         * used a bare `return;`, which passed NULL down the rest of the filter
         * chain -- and every MagePeople booking plugin hooks this same filter at
         * priority 90, so whichever one ran after this plugin received null
         * instead of the cart-item array and fataled the add-to-cart request
         * ("array_merge(): Argument #1 must be of type array, null given").
         */
        public function cart_item_data( $cart_item_data, $product_id ) {
            $linked_id = MPCRBM_Global_Function::get_post_info( $product_id, 'link_mpcrbm_id', $product_id );
            $post_id = is_string( get_post_status( $linked_id ) ) ? $linked_id : $product_id;
            $is_car  = get_post_type( $post_id ) == MPCRBM_Function::get_cpt();
            // A car's hidden product carries a placeholder price; only a verified booking
            // request may put it in the cart. WooCommerce turns an exception thrown here
            // into a cart notice and refuses the add (any entry point: the plugin's own
            // AJAX action, ?add-to-cart, the Store API).
            if ( ! isset( $_POST['mpcrbm_transportation_type_nonce'] ) ) {
                if ( $is_car ) {
                    throw new Exception( esc_html__( 'Please book this vehicle from its booking form.', 'car-rental-manager' ) );
                }
                return $cart_item_data;
            }
            // Sanitize and verify the nonce
            $nonce = sanitize_text_field( wp_unslash( $_POST['mpcrbm_transportation_type_nonce'] ) );
            if ( ! wp_verify_nonce( $nonce, 'mpcrbm_transportation_type_nonce' ) ) {
                if ( $is_car ) {
                    throw new Exception( esc_html__( 'Please book this vehicle from its booking form.', 'car-rental-manager' ) );
                }
                return $cart_item_data;
            }
            if ( $is_car ) {
                $booking_check = self::validate_booking_request( $post_id );
                if ( is_wp_error( $booking_check ) ) {
                    throw new Exception( esc_html( $booking_check->get_error_message() ) );
                }
                // Only branches this car serves (validate_booking_request() refused anything else).
                $locations = MPCRBM_Function::validate_booking_locations(
                    $post_id,
                    isset( $_POST['mpcrbm_start_place'] ) ? wp_unslash( $_POST['mpcrbm_start_place'] ) : '', // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- validated against the location terms.
                    isset( $_POST['mpcrbm_end_place'] ) ? wp_unslash( $_POST['mpcrbm_end_place'] ) : '' // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- validated against the location terms.
                );
                if ( is_wp_error( $locations ) ) {
                    throw new Exception( esc_html( $locations->get_error_message() ) );
                }
                $start_place      = $locations['start'];
                $end_place        = $locations['end'];
                $return           = isset( $_POST['mpcrbm_taxi_return'] ) ? sanitize_text_field( wp_unslash( $_POST['mpcrbm_taxi_return'] ) ) : 1;
                $start_time       = isset( $_POST['mpcrbm_date'] ) ? sanitize_text_field( wp_unslash( $_POST['mpcrbm_date'] ) ) : '';
                $return_date      = isset( $_POST['mpcrbm_return_date'] ) ? sanitize_text_field( wp_unslash( $_POST['mpcrbm_return_date'] ) ) : '';
                $return_time      = isset( $_POST['mpcrbm_return_time'] ) ? sanitize_text_field( wp_unslash( $_POST['mpcrbm_return_time'] ) ) : '';
                // Whole number of at least 1: it multiplies the price and the deposit below.
                $quantity         = max( 1, MPCRBM_Function::parse_car_quantity( isset( $_POST['mpcrbm_car_quantity'] ) ? wp_unslash( $_POST['mpcrbm_car_quantity'] ) : null ) ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- parse_car_quantity() returns an int.
                $return_date_time = $return_date ? gmdate( "Y-m-d", strtotime( $return_date ) ) : "";
                if ( $return_date && $return_time !== "" ) {
                    if ( $return_time !== "" ) {
                        if ( $return_time !== "0" ) {
                            // Convert start time to hours and minutes
                            list($hours, $decimal_part) = array_pad(explode('.', $return_time), 2, 0);
                            $interval_time = MPCRBM_Function::get_general_settings( 'pickup_interval_time' );
                            if ( $interval_time == "5" || $interval_time == "15" ) {
                                $minutes = isset( $decimal_part ) ? (int) $decimal_part * 1 : 0; // Multiply by 1 to convert to minutes
                            } else {
                                $minutes = isset( $decimal_part ) ? (int) $decimal_part * 10 : 0; // Multiply by 10 to convert to minutes
                            }
                        } else {
                            $hours   = 0;
                            $minutes = 0;
                        }
                    } else {
                        $hours   = 0;
                        $minutes = 0;
                    }
                    $return_time_formatted = sprintf( '%02d:%02d', $hours, $minutes );
                    $return_date_time      .= " " . $return_time_formatted;
                    $cart_item_data['return_date_time'] = $return_date_time;
                }
                $total_price = $this->mpcrbm_get_cart_total_price( $post_id );
                $price     = MPCRBM_Function::calculate_multi_location_price( $post_id, $start_place, $end_place, $start_time, $return_date_time );
                $wc_price  = MPCRBM_Global_Function::wc_price( $post_id, $price );
                $raw_price = MPCRBM_Global_Function::price_convert_raw( $wc_price );
                $cart_item_data['mpcrbm_date'] = isset( $_POST['mpcrbm_date'] ) ? sanitize_text_field( wp_unslash( $_POST['mpcrbm_date'] ) ) : '';
                $cart_item_data['mpcrbm_taxi_return']         = $return;
                $cart_item_data['mpcrbm_car_quantity']         = $quantity;
//					$cart_item_data['mpcrbm_waiting_time']        = $waiting_time;
                $cart_item_data['mpcrbm_start_place']         = $start_place;
                $cart_item_data['mpcrbm_end_place']           = $end_place;
//					$cart_item_data['mpcrbm_distance']            = $distance;
                $cart_item_data['mpcrbm_distance_text']       = isset( $_COOKIE['mpcrbm_distance_text'] ) ? MPCRBM_Function::plain_text( wp_unslash( $_COOKIE['mpcrbm_distance_text'] ) ) : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- plain_text() sanitizes.
//					$cart_item_data['mpcrbm_duration']            = $duration;
//					$cart_item_data['mpcrbm_fixed_hours']         = $fixed_hour;
                $cart_item_data['mpcrbm_duration_text']       = isset( $_COOKIE['mpcrbm_duration_text'] ) ? MPCRBM_Function::plain_text( wp_unslash( $_COOKIE['mpcrbm_duration_text'] ) ) : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- plain_text() sanitizes.
                $cart_item_data['mpcrbm_base_price']          = $raw_price;
                $one_way_enabled = get_post_meta( $post_id, 'mpcrbm_car_one_way_enabled', true );
                $one_way_fee     = 0;
                if ( $one_way_enabled && $start_place !== $end_place ) {
                    $ow_value = floatval( get_post_meta( $post_id, 'mpcrbm_car_one_way_fee', true ) );
                    $ow_type  = get_post_meta( $post_id, 'mpcrbm_car_one_way_fee_type', true );
                    $one_way_fee = ( $ow_type === 'percentage' )
                        ? round( $raw_price * $ow_value / 100, 2 )
                        : $ow_value;
                }
                $cart_item_data['mpcrbm_branch_one_way_fee'] = $one_way_fee;
                foreach ( [ 'delivery', 'collection' ] as $mpcrbm_dc_kind ) {
                    $dc_requested = isset( $_POST[ "mpcrbm_{$mpcrbm_dc_kind}_requested" ] ) && $_POST[ "mpcrbm_{$mpcrbm_dc_kind}_requested" ] === '1';
                    $dc_address   = isset( $_POST[ "mpcrbm_{$mpcrbm_dc_kind}_address" ] ) ? MPCRBM_Function::plain_text( wp_unslash( $_POST[ "mpcrbm_{$mpcrbm_dc_kind}_address" ] ), true ) : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- plain_text() sanitizes.
                    $dc_fee       = ( $dc_requested && class_exists( 'MPCRBM_Delivery_Collection_Settings' ) )
                        ? MPCRBM_Delivery_Collection_Settings::get_fee( $post_id, $mpcrbm_dc_kind, $raw_price )
                        : 0;
                    $cart_item_data[ "mpcrbm_{$mpcrbm_dc_kind}_requested" ] = ( $dc_requested && $dc_fee > 0 ) ? '1' : '';
                    $cart_item_data[ "mpcrbm_{$mpcrbm_dc_kind}_address" ]   = ( $dc_requested && $dc_fee > 0 ) ? $dc_address : '';
                    $cart_item_data[ "mpcrbm_{$mpcrbm_dc_kind}_fee" ]       = $dc_fee;
                }
                $rental_days = $return_date_time ? MPCRBM_Function::get_days_from_start_end_date( $start_time, $return_date_time ) : 1;
                $cart_item_data['mpcrbm_extra_service_info'] = self::cart_extra_service_info( $post_id, $rental_days );
                $security_deposit                            = self::calculate_security_deposit( $post_id, $raw_price );
                $cart_item_data['mpcrbm_security_deposit']   = $security_deposit;
                $total_deposit                               = $security_deposit * intval( $quantity );
                // Security deposit is refundable and must never be taxed, so it is kept out of the
                // taxable product price and charged separately as a non-taxable fee (see add_security_deposit_fee()).
                $cart_item_data['mpcrbm_taxable_price']      = $total_price;
                $cart_item_data['mpcrbm_tp']                  = $total_price + $total_deposit;
                $cart_item_data['line_total']                = $total_price + $total_deposit;
                $cart_item_data['line_subtotal']             = $total_price + $total_deposit;
                $return_target_date                         = isset( $_POST['mpcrbm_return_date'] ) ? sanitize_text_field( wp_unslash( $_POST['mpcrbm_return_date'] ) ) : '';
                $return_target_time                         = isset( $_POST['mpcrbm_return_time'] ) ? sanitize_text_field( wp_unslash( $_POST['mpcrbm_return_time'] ) ) : '';
                $cart_item_data['mpcrbm_return_target_date'] = $return_target_date;
                $cart_item_data['mpcrbm_return_target_time'] = $return_target_time;
                $cart_item_data = apply_filters( 'mpcrbm_add_cart_item', $cart_item_data, $post_id );
            }
            $cart_item_data['mpcrbm_id'] = $post_id;

            //  echo '<pre>';print_r($cart_item_data);echo '</pre>';
            return $cart_item_data;
        }

        public function before_calculate_totals( $cart_object ) {
            foreach ( $cart_object->cart_contents as $value ) {
                $post_id = array_key_exists( 'mpcrbm_id', $value ) ? $value['mpcrbm_id'] : 0;
                if ( get_post_type( $post_id ) == MPCRBM_Function::get_cpt() ) {
                    // Use the deposit-excluded price so WooCommerce only taxes the rental amount.
                    $total_price = array_key_exists( 'mpcrbm_taxable_price', $value ) ? $value['mpcrbm_taxable_price'] : $value['mpcrbm_tp'];
                    if ( isset( $_SESSION[ 'geo_fence_post_' . $post_id ] ) ) {
                        // Extract amount from session
                        $session_key  = 'geo_fence_post_' . intval( $post_id ); // Ensure $post_id is an integer
                        $session_data = isset( $_SESSION[ $session_key ] ) ? sanitize_text_field( $_SESSION[ $session_key ] ) : '';
                        // Check if session data contains the amount
                        if ( isset( $session_data[0] ) ) {
                            // Add the amount to the price
                            $total_price += (float) $session_data[0];
                        }
                    }
                    $value['data']->set_price( $total_price );
                    $value['data']->set_regular_price( $total_price );
                    $value['data']->set_sale_price( $total_price );
                    $value['data']->set_sold_individually( 'yes' );
                    $value['data']->get_price();
                }
            }
        }

        // Charges the refundable security deposit as a separate, non-taxable cart fee
        // instead of folding it into the (taxable) rental price. A deposit SecureHold WP
        // holds on the customer's card is left out: it is authorized, not charged.
        public function add_security_deposit_fee( $cart_object ) {
            $total_deposit = 0;
            foreach ( $cart_object->cart_contents as $value ) {
                $post_id = array_key_exists( 'mpcrbm_id', $value ) ? $value['mpcrbm_id'] : 0;
                if ( get_post_type( $post_id ) == MPCRBM_Function::get_cpt() ) {
                    $deposit  = array_key_exists( 'mpcrbm_security_deposit', $value ) ? floatval( $value['mpcrbm_security_deposit'] ) : 0;
                    $quantity = array_key_exists( 'mpcrbm_car_quantity', $value ) ? intval( $value['mpcrbm_car_quantity'] ) : 1;
                    $total_deposit += $deposit * $quantity - MPCRBM_SecureHold_Compat::cart_item_held_deposit( $value );
                }
            }
            if ( $total_deposit > 0 ) {
                $cart_object->add_fee( esc_html__( 'Security Deposit (Refundable)', 'car-rental-manager' ), $total_deposit, false );
            }
        }

        public function cart_item_thumbnail( $thumbnail, $cart_item ) {
            $mpcrbm_id = array_key_exists( 'mpcrbm_id', $cart_item ) ? $cart_item['mpcrbm_id'] : 0;
            if ( get_post_type( $mpcrbm_id ) == MPCRBM_Function::get_cpt() ) {
                $thumbnail = '<div class="bg_image_area" data-href="' . get_the_permalink( $mpcrbm_id ) . '"><div data-bg-image="' . MPCRBM_Global_Function::get_image_url( $mpcrbm_id ) . '"></div></div>';
            }

            return $thumbnail;
        }

        public function get_item_data( $item_data, $cart_item ) {
            $post_id = array_key_exists( 'mpcrbm_id', $cart_item ) ? $cart_item['mpcrbm_id'] : 0;
            if ( get_post_type( $post_id ) == MPCRBM_Function::get_cpt() ) {
                ob_start();
                $this->show_cart_item( $cart_item, $post_id );
                do_action( 'mpcrbm_show_cart_item', $cart_item, $post_id );
                $item_data[] = array( 'key' => esc_html__( 'Booking Details ', 'car-rental-manager' ), 'value' => ob_get_clean() );
            }

            return $item_data;
        }

        /**
         * Show this plugin's order item meta as text where it was stored as text.
         *
         * Orders placed before the pick-up/return places were checked can hold
         * "< div ..." text. WooCommerce passes every displayed meta value through
         * wp_kses_post() before this filter, which turns "<" followed by whitespace
         * into a real element, so such a value is rebuilt from the stored text with
         * that "<" shown as text. Real markup the plugin stores (prices) never has
         * whitespace after "<" and is left as it is.
         *
         * @param mixed         $display_value Value about to be displayed.
         * @param object        $meta          Meta row.
         * @param WC_Order_Item $item          Order item.
         *
         * @return mixed
         */
        public function order_item_display_meta_value( $display_value, $meta = null, $item = null ) {
            $raw = is_object( $meta ) && isset( $meta->value ) ? $meta->value : null;
            if ( ! is_string( $raw ) || ! preg_match( '/<\s/', $raw ) ) {
                return $display_value;
            }
            if ( ! $item instanceof WC_Order_Item || ! $item->get_meta( '_mpcrbm_id', true ) ) {
                return $display_value;
            }

            return wp_kses_post( preg_replace( '/<(?=\s)/', '&lt;', $raw ) );
        }

        //**************//
        public function after_checkout_validation() {
            global $woocommerce;
            $items = $woocommerce->cart->get_cart();
            foreach ( $items as $values ) {
                $post_id = array_key_exists( 'mpcrbm_id', $values ) ? $values['mpcrbm_id'] : 0;
                if ( get_post_type( $post_id ) == MPCRBM_Function::get_cpt() ) {
                    do_action( 'mpcrbm_validate_cart_item', $values, $post_id );
                }
            }
        }

        public function checkout_create_order_line_item( $item, $cart_item_key, $values ) {
            $this->ordered_item_name = $item->get_name();
            $post_id = array_key_exists( 'mpcrbm_id', $values ) ? $values['mpcrbm_id'] : 0;
            if ( get_post_type( $post_id ) == MPCRBM_Function::get_cpt() ) {
                $date           = $values['mpcrbm_date'] ?? '';
                // Branch slugs and plain text only, also for carts filled before this check.
                $start_location = MPCRBM_Function::location_slug( $values['mpcrbm_start_place'] ?? '' );
                $end_location   = MPCRBM_Function::location_slug( $values['mpcrbm_end_place'] ?? '' );
                $distance       = $values['mpcrbm_distance'] ?? '';
                $distance_text  = MPCRBM_Function::plain_text( $values['mpcrbm_distance_text'] ?? '' );
                $duration       = $values['mpcrbm_duration'] ?? '';
                $duration_text  = MPCRBM_Function::plain_text( $values['mpcrbm_duration_text'] ?? '' );
                $base_price     = $values['mpcrbm_base_price'] ?? '';
                $return         = $values['mpcrbm_taxi_return'] ?? '';
                $waiting_time   = $values['mpcrbm_waiting_time'] ?? '';
                $fixed_time     = $values['mpcrbm_fixed_hours'] ?? 0;
                $extra_service    = $values['mpcrbm_extra_service_info'] ?? [];
                $price            = $values['mpcrbm_tp'] ?? '';
                // Store only a validated whole number on the order and the booking record.
                $car_quantity     = max( 1, MPCRBM_Function::parse_car_quantity( $values['mpcrbm_car_quantity'] ?? null ) );
                $security_deposit = isset( $values['mpcrbm_security_deposit'] ) ? floatval( $values['mpcrbm_security_deposit'] ) : 0;
                $one_way_fee      = isset( $values['mpcrbm_branch_one_way_fee'] ) ? floatval( $values['mpcrbm_branch_one_way_fee'] ) : 0;
                // The branch name, escaped: WooCommerce prints item meta through wp_kses_post().
                $item->add_meta_data( esc_html__( 'Pickup Location ', 'car-rental-manager' ), esc_html( MPCRBM_Function::get_taxonomy_name_by_slug( $start_location, 'mpcrbm_locations' ) ) );
                $item->add_meta_data( esc_html__( 'Return Location ', 'car-rental-manager' ), esc_html( MPCRBM_Function::get_taxonomy_name_by_slug( $end_location, 'mpcrbm_locations' ) ) );
                $price_type = MPCRBM_Global_Function::get_post_info( $post_id, 'mpcrbm_price_based' );
                if ( $price_type !== 'manual' ) {
                    $item->add_meta_data( esc_html__( 'Approximate Distance ', 'car-rental-manager' ), esc_html( $distance_text ) );
                    $item->add_meta_data( esc_html__( 'Approximate Time ', 'car-rental-manager' ), esc_html( $duration_text ) );
                }
                if ( $waiting_time && $waiting_time > 0 ) {
                    $item->add_meta_data( esc_html__( 'Extra Waiting Hours', 'car-rental-manager' ), $waiting_time . ' ' . esc_html__( 'Hour ', 'car-rental-manager' ) );
                }
                if ( $fixed_time && $fixed_time > 0 ) {
                    $item->add_meta_data( esc_html__( 'Service Times', 'car-rental-manager' ), $fixed_time . ' ' . esc_html__( 'Hour ', 'car-rental-manager' ) );
                }
                $item->add_meta_data( esc_html__( 'Date ', 'car-rental-manager' ), esc_html( MPCRBM_Global_Function::date_format( $date ) ) );
                $item->add_meta_data( esc_html__( 'Time ', 'car-rental-manager' ), esc_html( MPCRBM_Global_Function::date_format( $date, 'time' ) ) );
                $item->add_meta_data( esc_html__( 'Transfer Type', 'car-rental-manager' ), esc_html__( 'Return ', 'car-rental-manager' ) );
                $return_date = $values['mpcrbm_return_target_date'] ?? '';
                $return_time = $values['mpcrbm_return_target_time'] ?? '';
                if ( $return_time !== "" ) {
                    if ( $return_time !== "0" ) {
                        // Convert start time to hours and minutes
                        list($hours, $decimal_part) = array_pad(explode('.', $return_time), 2, 0);
                        $interval_time = MPCRBM_Function::get_general_settings( 'pickup_interval_time' );
                        if ( $interval_time == "5" || $interval_time == "15" ) {
                            $minutes = isset( $decimal_part ) ? (int) $decimal_part * 1 : 0; // Multiply by 1 to convert to minutes
                        } else {
                            $minutes = isset( $decimal_part ) ? (int) $decimal_part * 10 : 0; // Multiply by 10 to convert to minutes
                        }
                    } else {
                        $hours   = 0;
                        $minutes = 0;
                    }
                } else {
                    $hours   = 0;
                    $minutes = 0;
                }
                // Format hours and minutes
                $return_time_formatted = sprintf( '%02d:%02d', $hours, $minutes );
                // Combine date and time if both are available
                $return_date_time = $return_date ? gmdate( "Y-m-d", strtotime( $return_date ) ) : "";
                if ( $return_date_time && $return_time !== "" ) {
                    $return_date_time .= " " . $return_time_formatted;
                }
                $item->add_meta_data( esc_html__( 'Return Date', 'car-rental-manager' ), esc_html( MPCRBM_Global_Function::date_format( $return_date_time ) ) );
                $item->add_meta_data( esc_html__( 'Return Time', 'car-rental-manager' ), esc_html( MPCRBM_Global_Function::date_format( $return_date_time, 'time' ) ) );
                $item->add_meta_data( '_mpcrbm_return_date', $return_date );
                $item->add_meta_data( '_mpcrbm_return_time', $return_time );
                $item->add_meta_data( '_return_date_time', $return_date_time );
                $item->add_meta_data( '_mpcrbm_car_quantity', $car_quantity );
                $item->add_meta_data( esc_html__( 'Car Quantity ', 'car-rental-manager' ), wp_kses_post( $car_quantity ) );
                $item->add_meta_data( esc_html__( 'Price ', 'car-rental-manager' ), wp_kses_post( MPCRBM_Global_Function::format_price( $base_price ).' X '.$car_quantity ) );
                if ( $security_deposit > 0 ) {
                    $security_deposit_total = $security_deposit * intval( $car_quantity );
                    // Held on the card by SecureHold WP instead of charged: the order line says
                    // so, records nothing as charged, and keeps the held amount for the hold.
                    $security_deposit_held  = MPCRBM_SecureHold_Compat::cart_item_held_deposit( $values );
                    $security_deposit_label = $security_deposit_held > 0 ? esc_html__( 'Security Deposit (held on card, not charged)', 'car-rental-manager' ) : esc_html__( 'Security Deposit', 'car-rental-manager' );
                    $item->add_meta_data( $security_deposit_label, wp_kses_post( MPCRBM_Global_Function::format_price( $security_deposit ) . ' X ' . intval( $car_quantity ) . ' = ' . MPCRBM_Global_Function::format_price( $security_deposit_total ) ) );
                    $item->add_meta_data( '_mpcrbm_security_deposit_amount', $security_deposit_held > 0 ? 0 : $security_deposit_total );
                    if ( $security_deposit_held > 0 ) {
                        $item->add_meta_data( MPCRBM_SecureHold_Compat::HELD_META, $security_deposit_held );
                        // mpcrbm_tp carries rental + deposit; the booking's total is what was charged.
                        $price = max( 0, (float) $price - $security_deposit_held );
                    }
                } else {
                    $item->add_meta_data( '_mpcrbm_security_deposit_amount', 0 );
                }
                if ( $one_way_fee > 0 ) {
                    $one_way_fee_total = $one_way_fee * intval( $car_quantity );
                    $item->add_meta_data( esc_html__( 'One-Way Return Fee', 'car-rental-manager' ), wp_kses_post( MPCRBM_Global_Function::format_price( $one_way_fee ) . ' X ' . intval( $car_quantity ) . ' = ' . MPCRBM_Global_Function::format_price( $one_way_fee_total ) ) );
                }
                $item->add_meta_data( '_mpcrbm_branch_one_way_fee', $one_way_fee );
                foreach ( [ 'delivery' => __( 'Delivery Fee', 'car-rental-manager' ), 'collection' => __( 'Collection Fee', 'car-rental-manager' ) ] as $mpcrbm_dc_kind => $mpcrbm_dc_label ) {
                    $dc_fee     = isset( $values[ "mpcrbm_{$mpcrbm_dc_kind}_fee" ] ) ? floatval( $values[ "mpcrbm_{$mpcrbm_dc_kind}_fee" ] ) : 0;
                    $dc_address = isset( $values[ "mpcrbm_{$mpcrbm_dc_kind}_address" ] ) ? MPCRBM_Function::plain_text( $values[ "mpcrbm_{$mpcrbm_dc_kind}_address" ], true ) : '';
                    if ( $dc_fee > 0 ) {
                        $dc_fee_total = $dc_fee * intval( $car_quantity );
                        $item->add_meta_data( $mpcrbm_dc_label, wp_kses_post( MPCRBM_Global_Function::format_price( $dc_fee ) . ' X ' . intval( $car_quantity ) . ' = ' . MPCRBM_Global_Function::format_price( $dc_fee_total ) ) );
                        if ( $dc_address ) {
                            $address_label = 'delivery' === $mpcrbm_dc_kind ? __( 'Delivery Address', 'car-rental-manager' ) : __( 'Collection Address', 'car-rental-manager' );
                            $item->add_meta_data( $address_label, esc_html( $dc_address ) );
                        }
                    }
                    $item->add_meta_data( "_mpcrbm_{$mpcrbm_dc_kind}_fee", $dc_fee );
                    $item->add_meta_data( "_mpcrbm_{$mpcrbm_dc_kind}_address", $dc_address );
                }
                if ( sizeof( $extra_service ) > 0 ) {
                    $item->add_meta_data( esc_html__( 'Optional Service ', 'car-rental-manager' ), '' );
                    foreach ( $extra_service as $service ) {
                        $item->add_meta_data( esc_html__( 'Services Name ', 'car-rental-manager' ), $service['service_name'] );
                        $item->add_meta_data( esc_html__( 'Services Quantity ', 'car-rental-manager' ), $service['service_quantity'] );
                        $service_days = $service['service_days'] ?? 1;
                        if ( ( $service['service_price_type'] ?? 'flat' ) === 'day' && $service_days > 1 ) {
                            $unit_per_day = MPCRBM_Global_Function::format_price( $service['service_price'] / $service_days );
                            $price_line   = esc_html( ' ( ' ) . wp_kses_post( $unit_per_day ) . esc_html( '/day X ' . $service_days . ' days X ' . $service['service_quantity'] . ' ) = ' ) . wp_kses_post( MPCRBM_Global_Function::format_price( $service['service_price'] * $service['service_quantity'] ) );
                        } else {
                            $price_line = esc_html( ' ( ' ) . wp_kses_post( MPCRBM_Global_Function::format_price( $service['service_price'] ) ) . esc_html( ' X ' ) . esc_html( $service['service_quantity'] ) . esc_html( ') = ' ) . wp_kses_post( MPCRBM_Global_Function::format_price( $service['service_price'] * $service['service_quantity'] ) );
                        }
                        $item->add_meta_data( esc_html__( 'Price ', 'car-rental-manager' ), $price_line );
                    }
                }
                if ( class_exists( 'MPCRBM_Plugin_Ecab_Calendar_Addon' ) ) {
                    // Prepare date and time for Google Calendar format
                    $formatted_date = MPCRBM_Global_Function::date_format( $date );
                    $formatted_time = MPCRBM_Global_Function::date_format( $date, 'time' );
                    // Combine the provided formatted date and time
                    $date_time_string = $formatted_date . ' ' . $formatted_time; // Combine date and time as a single string
                    // Get the WordPress time zone
                    $timezone = new DateTimeZone( wp_timezone_string() );
                    // Create DateTime object with the combined date and time, and apply WordPress time zone
                    $start_date_time = new DateTime( $date_time_string, $timezone );
                    // Convert to UTC (Google Calendar requires UTC time format)
                    $start_date_time->setTimezone( new DateTimeZone( 'UTC' ) );
                    // Format date and time for Google Calendar
                    $formatted_date_time = $start_date_time->format( 'Ymd\THis\Z' ); // Start time in Google Calendar format
                    // For the event end time (assuming 1 hour duration)
                    $end_date_time = clone $start_date_time;
                    $end_date_time->modify( '+2  hour' ); // Set the end time to 1 hour later
                    $formatted_end_time = $end_date_time->format( 'Ymd\THis\Z' ); // End time in Google Calendar format
                    $driver_id          = get_post_meta( $post_id, 'mpcrbm_selected_driver', true );
                    if ( $driver_id ) {
                        $driver_info  = get_userdata( $driver_id );
                        $driver_name  = $driver_info->display_name;
                        $driver_email = $driver_info->user_email;
                    } else {
                        $driver_name  = '';
                        $driver_email = '';
                    }
                    // Build the details string conditionally
                    $details = "Transport service from " . $start_location . " to " . $end_location;
                    if ( $driver_email ) {
                        $details .= ". Driver email: " . $driver_email;
                    }
                    if ( $driver_name ) {
                        $details .= ". Driver name: " . $driver_name;
                    }
                    // Create Google Calendar link
                    $google_calendar_link = "https://www.google.com/calendar/render?action=TEMPLATE&text="
                        . urlencode( $this->ordered_item_name ) // Event title
                        . "&dates=" . $formatted_date_time . "/" . $formatted_end_time // Start and end times
                        . "&details=" . urlencode( $details )
                        . "&location=" . urlencode( $start_location )
                        . "&sf=true&output=xml";
                    // Add Google Calendar link as meta data
                    $item->add_meta_data(
                        esc_html__( 'Add this event to your Google Calendar', 'car-rental-manager' ),
                        '<a href="' . esc_url( $google_calendar_link ) . '" target="_blank">' . esc_html__( 'Add this event to your Google Calendar', 'car-rental-manager' ) . '</a>'
                    );
                }
                $item->add_meta_data( '_mpcrbm_id', $post_id );
                $item->add_meta_data( '_mpcrbm_date', $date );
                $item->add_meta_data( '_mpcrbm_start_place', $start_location );
                $item->add_meta_data( '_mpcrbm_end_place', $end_location );
                $item->add_meta_data( '_mpcrbm_taxi_return', $return );
                $item->add_meta_data( '_mpcrbm_waiting_time', $waiting_time );
                $item->add_meta_data( '_mpcrbm_fixed_hours', $fixed_time );
                $item->add_meta_data( '_mpcrbm_distance', $distance );
                $item->add_meta_data( '_mpcrbm_distance_text', $distance_text );
                $item->add_meta_data( '_mpcrbm_duration', $duration );
                $item->add_meta_data( '_mpcrbm_duration_text', $duration_text );
                $item->add_meta_data( '_mpcrbm_base_price', $base_price );
                $item->add_meta_data( '_mpcrbm_tp', $price );
                $item->add_meta_data( '_mpcrbm_service_info', $extra_service );
                do_action( 'mpcrbm_checkout_create_order_line_item', $item, $values );
            }
        }

        public function checkout_order_processed( $order_id ) {
            if ( $order_id ) {
                // Hooked on woocommerce_before_thankyou, which fires on every page LOAD
                // of the order-received page — a refresh, a revisit via back button, a
                // duplicate tab, or a bot re-fetching the URL all re-ran this whole
                // method with no check that a booking record already existed, creating
                // one more mpcrbm_booking post per load. That's what produced multi-page
                // "duplicate" booking-confirmation PDFs (MPCRBM_Pro_Pdf loops over every
                // mpcrbm_booking post found for the order, one page each). Skip entirely
                // once this order already has at least one booking post.
                $already_processed = get_posts( array(
                    'post_type'      => 'mpcrbm_booking',
                    'post_status'    => 'any',
                    'posts_per_page' => 1,
                    'fields'         => 'ids',
                    'meta_query'     => array( array( 'key' => 'mpcrbm_order_id', 'value' => $order_id ) ),
                ) );
                if ( ! empty( $already_processed ) ) {
                    return;
                }
                $order = wc_get_order( $order_id );
                // Get all meta data
                $meta_data = $order->get_meta_data();
                // Initialize an associative array to store meta keys and values
                $meta_array = [];
                foreach ( $meta_data as $meta ) {
                    // Get the meta key and value
                    $meta_key   = $meta->get_data()['key'];
                    $meta_value = $meta->get_data()['value'];
                    // Store the key-value pair in the associative array
                    $meta_array[ $meta_key ] = $meta_value;
                }
                // Unset any meta keys you don't want to include
                unset( $meta_array['_billing_address_index'] );
                unset( $meta_array['_shipping_address_index'] );
                unset( $meta_array['is_vat_exempt'] );
                // Add the filtered custom order data to the meta array
                if ( ! empty( $this->custom_order_data ) ) {
                    foreach ( $this->custom_order_data as $key => $value ) {
                        $meta_array[ $key ] = $value;
                    }
                }
                $order_status   = $order->get_status();
                $order_meta     = get_post_meta( $order_id );
                $payment_method = $order_meta['_payment_method_title'][0] ?? '';
                $user_id        = $order_meta['_customer_user'][0] ?? '';
                if ( $order_status != 'failed' ) {
                    foreach ( $order->get_items() as $item_id => $item ) {
                        $post_id = MPCRBM_Global_Function::get_order_item_meta( $item_id, '_mpcrbm_id' );
                        if ( get_post_type( $post_id ) == MPCRBM_Function::get_cpt() ) {
                            $date = MPCRBM_Global_Function::get_order_item_meta( $item_id, '_mpcrbm_date' );
                            $date = $date ? MPCRBM_Global_Function::data_sanitize( $date ) : '';
                            $return_date_time = MPCRBM_Global_Function::get_order_item_meta( $item_id, '_return_date_time' );
                            $return_date_time = $return_date_time ? MPCRBM_Global_Function::data_sanitize( $return_date_time ) : '';
                            $start_place  = MPCRBM_Global_Function::get_order_item_meta( $item_id, '_mpcrbm_start_place' );
                            $start_place  = $start_place ? MPCRBM_Global_Function::data_sanitize( $start_place ) : '';
                            $end_place    = MPCRBM_Global_Function::get_order_item_meta( $item_id, '_mpcrbm_end_place' );
                            $end_place    = $end_place ? MPCRBM_Global_Function::data_sanitize( $end_place ) : '';
                            $waiting_time = MPCRBM_Global_Function::get_order_item_meta( $item_id, '_mpcrbm_waiting_time' );
                            $waiting_time = $waiting_time ? MPCRBM_Global_Function::data_sanitize( $waiting_time ) : '';
                            $return       = MPCRBM_Global_Function::get_order_item_meta( $item_id, '_mpcrbm_taxi_return' );
                            $return       = $return ? MPCRBM_Global_Function::data_sanitize( $return ) : '';
                            $return_target_date = MPCRBM_Global_Function::get_order_item_meta( $item_id, '_mpcrbm_return_date' );
                            $return_target_time = MPCRBM_Global_Function::get_order_item_meta( $item_id, '_mpcrbm_return_time' );
                            $fixed_time   = MPCRBM_Global_Function::get_order_item_meta( $item_id, '_mpcrbm_fixed_hours' );
                            $fixed_time   = $fixed_time ? MPCRBM_Global_Function::data_sanitize( $fixed_time ) : '';
                            $distance     = MPCRBM_Global_Function::get_order_item_meta( $item_id, '_mpcrbm_distance' );
                            $distance     = $distance ? MPCRBM_Global_Function::data_sanitize( $distance ) : '';
                            $duration     = MPCRBM_Global_Function::get_order_item_meta( $item_id, '_mpcrbm_duration' );
                            $duration     = $duration ? MPCRBM_Global_Function::data_sanitize( $duration ) : '';
                            $base_price   = MPCRBM_Global_Function::get_order_item_meta( $item_id, '_mpcrbm_base_price' );
                            $base_price   = $base_price ? MPCRBM_Global_Function::data_sanitize( $base_price ) : '';
                            $service      = MPCRBM_Global_Function::get_order_item_meta( $item_id, '_mpcrbm_service_info' );
                            $service_info = $service ? MPCRBM_Global_Function::data_sanitize( $service ) : [];
                            $price        = MPCRBM_Global_Function::get_order_item_meta( $item_id, '_mpcrbm_tp' );
                            $price        = $price ? MPCRBM_Global_Function::data_sanitize( $price ) : [];
                            $car_quantity = MPCRBM_Global_Function::get_order_item_meta( $item_id, '_mpcrbm_car_quantity' );
                            $car_quantity = $car_quantity ? MPCRBM_Global_Function::data_sanitize( $car_quantity ) : 1;
                            $security_deposit_order = MPCRBM_Global_Function::get_order_item_meta( $item_id, '_mpcrbm_security_deposit_amount' );
                            $security_deposit_order = $security_deposit_order ? floatval( MPCRBM_Global_Function::data_sanitize( $security_deposit_order ) ) : 0;
                            $security_deposit_held  = (float) MPCRBM_Global_Function::get_order_item_meta( $item_id, MPCRBM_SecureHold_Compat::HELD_META );
                            $one_way_fee_order = MPCRBM_Global_Function::get_order_item_meta( $item_id, '_mpcrbm_branch_one_way_fee' );
                            $one_way_fee_order = $one_way_fee_order !== '' && $one_way_fee_order !== false ? floatval( $one_way_fee_order ) : 0;
                            $mpcrbm_dc_meta = [];
                            foreach ( [ 'delivery', 'collection' ] as $mpcrbm_dc_kind ) {
                                $dc_fee_order = MPCRBM_Global_Function::get_order_item_meta( $item_id, "_mpcrbm_{$mpcrbm_dc_kind}_fee" );
                                $mpcrbm_dc_meta[ "mpcrbm_{$mpcrbm_dc_kind}_fee" ]     = ( $dc_fee_order !== '' && $dc_fee_order !== false ) ? floatval( $dc_fee_order ) : 0;
                                $mpcrbm_dc_meta[ "mpcrbm_{$mpcrbm_dc_kind}_address" ] = MPCRBM_Global_Function::get_order_item_meta( $item_id, "_mpcrbm_{$mpcrbm_dc_kind}_address" );
                            }
                            // Add meta array data to the $data array
                            $data = array_merge( $meta_array, [
                                'mpcrbm_id'                          => $post_id,
                                'mpcrbm_date'                        => $date,
                                'return_date_time'                  => $return_date_time,
                                'mpcrbm_return_target_date'          => $return_target_date,
                                'mpcrbm_return_target_time'          => $return_target_time,
                                'mpcrbm_start_place'                 => $start_place,
                                'mpcrbm_end_place'                   => $end_place,
                                'mpcrbm_waiting_time'                => $waiting_time,
                                'mpcrbm_taxi_return'                 => $return,
                                'mpcrbm_fixed_hours'                 => $fixed_time,
                                'mpcrbm_distance'                    => $distance,
                                'mpcrbm_duration'                    => $duration,
                                'mpcrbm_base_price'                  => $base_price,
                                'mpcrbm_order_id'                    => $order_id,
                                'mpcrbm_order_status'                => $order_status,
                                'mpcrbm_payment_method'              => $order->get_payment_method_title(),
                                'mpcrbm_user_id'                     => $user_id,
                                'mpcrbm_tp'                          => $price,
                                'mpcrbm_service_info'                => $service_info,
                                'mpcrbm_billing_name'                => $order->get_billing_first_name() . ' ' . $order->get_billing_last_name(),
                                'mpcrbm_billing_email'               => $order->get_billing_email(),
                                'mpcrbm_billing_phone'               => $order->get_billing_phone(),
                                'mpcrbm_car_quantity'                => $car_quantity,
                                'mpcrbm_security_deposit_amount'     => $security_deposit_order,
                                'mpcrbm_security_deposit_held'       => $security_deposit_held,
                                'mpcrbm_branch_one_way_fee'          => $one_way_fee_order,
                                'mpcrbm_target_pickup_interval_time' => MPCRBM_Function::get_general_settings( 'pickup_interval_time', '30' )
                            ], $mpcrbm_dc_meta );
                            $booking_data = apply_filters( 'mpcrbm_add_booking_data', $data, $post_id );
                            self::mpcrbm_cpt_data( 'mpcrbm_booking', $booking_data['mpcrbm_billing_name'], $booking_data );
                            if ( sizeof( $service_info ) > 0 ) {
                                foreach ( $service_info as $service ) {
                                    $ex_data = [
                                        'mpcrbm_id'               => $post_id,
                                        'mpcrbm_date'             => $date,
                                        'mpcrbm_order_id'         => $order_id,
                                        'mpcrbm_order_status'     => $order_status,
                                        'mpcrbm_service_name'     => $service['service_name'],
                                        'mpcrbm_service_quantity' => $service['service_quantity'],
                                        'mpcrbm_service_price'    => $service['service_price'],
                                        'mpcrbm_payment_method'   => $payment_method,
                                        'mpcrbm_user_id'          => $user_id
                                    ];
                                    self::mpcrbm_cpt_data( 'mpcrbm_service_booking', '#' . $order_id . $ex_data['mpcrbm_service_name'], $ex_data );
                                }
                            }
                        }
                    }
                }
                $data['mpcrbm_item_name'] = $this->ordered_item_name;
                $driver_id = get_post_meta( $post_id, 'mpcrbm_selected_driver', true );
                if ( $driver_id ) {
                    $driver_info                     = get_userdata( $driver_id );
                    $data['mpcrbm_item_driver_name']  = $driver_info->display_name;
                    $data['mpcrbm_item_driver_email'] = $driver_info->user_email;
                    $data['mpcrbm_item_driver_phone'] = get_user_meta( $driver_id, 'user_phone', true );
                }
                do_action( 'mpcrbm_checkout_order_processed', $data );
            }
        }

        public function order_status_changed( $order_id ) {
            $order        = wc_get_order( $order_id );
            $order_status = $order->get_status();
            foreach ( $order->get_items() as $item_id => $item_values ) {
                $post_id = MPCRBM_Global_Function::get_order_item_meta( $item_id, '_mpcrbm_id' );
                if ( get_post_type( $post_id ) == MPCRBM_Function::get_cpt() ) {
                    if ( $order->has_status( 'processing' ) || $order->has_status( 'pending' ) || $order->has_status( 'on-hold' ) || $order->has_status( 'completed' ) || $order->has_status( 'cancelled' ) || $order->has_status( 'refunded' ) || $order->has_status( 'failed' ) || $order->has_status( 'requested' ) ) {
                        $this->wc_order_status_change( $order_status, $post_id, $order_id );
                    }
                }
            }
        }

        //**************************//
        public function show_cart_item( $cart_item, $post_id ) {
            $date = array_key_exists( 'mpcrbm_date', $cart_item ) ? $cart_item['mpcrbm_date'] : '';
            $start_location = array_key_exists( 'mpcrbm_start_place', $cart_item ) ? $cart_item['mpcrbm_start_place'] : '';
            $end_location   = array_key_exists( 'mpcrbm_end_place', $cart_item ) ? $cart_item['mpcrbm_end_place'] : '';
            $base_price     = array_key_exists( 'mpcrbm_base_price', $cart_item ) ? $cart_item['mpcrbm_base_price'] : '';
            $return         = array_key_exists( 'mpcrbm_taxi_return', $cart_item ) ? $cart_item['mpcrbm_taxi_return'] : '';
            $waiting_time   = array_key_exists( 'mpcrbm_waiting_time', $cart_item ) ? $cart_item['mpcrbm_waiting_time'] : '';
            $fixed_time     = array_key_exists( 'mpcrbm_fixed_hours', $cart_item ) ? $cart_item['mpcrbm_fixed_hours'] : '';
            $car_quantity     = array_key_exists( 'mpcrbm_car_quantity', $cart_item ) ? $cart_item['mpcrbm_car_quantity'] : '';
            $extra_service  = array_key_exists( 'mpcrbm_extra_service_info', $cart_item ) ? $cart_item['mpcrbm_extra_service_info'] : [];
            ?>
            <div class="mpcrbm">
                <?php do_action( 'mpcrbm_before_cart_item_display', $cart_item, $post_id ); ?>
                <div class="dLayout_xs">
                    <ul class="cart_list">
                        <li>
                            <span class="fas fa-map-marker-alt"></span>
                            <h6 class="_mR_xs"><?php esc_html_e( 'Pickup Location', 'car-rental-manager' ); ?> :</h6>
                            <span><?php echo esc_html( MPCRBM_Function::get_taxonomy_name_by_slug( $start_location, 'mpcrbm_locations' ) ); ?></span>
                        </li>
                        <li>
                            <span class="fas fa-map-marker-alt"></span>
                            <h6 class="_mR_xs"><?php esc_html_e( 'Return Location', 'car-rental-manager' ); ?> :</h6>
                            <span><?php echo esc_html( MPCRBM_Function::get_taxonomy_name_by_slug( $end_location, 'mpcrbm_locations' ) ); ?></span>
                        </li>
                        <?php
                        $price_type = MPCRBM_Global_Function::get_post_info( $post_id, 'mpcrbm_price_based' );
                        if ( $price_type !== 'manual' ) {
                            ?>
                            <li>
                                <span class="fas fa-route"></span>
                                <h6 class="_mR_xs"><?php esc_html_e( 'Approximate Distance', 'car-rental-manager' ); ?> :</h6>
                                <span><?php echo esc_html( $cart_item['mpcrbm_distance_text'] ); ?></span>
                            </li>
                            <li>
                                <span class="far fa-clock"></span>
                                <h6 class="_mR_xs"><?php esc_html_e( 'Approximate Time', 'car-rental-manager' ); ?> :</h6>
                                <span><?php echo esc_html( $cart_item['mpcrbm_duration_text'] ); ?></span>
                            </li>
                        <?php } ?>
                        <li>
                            <span class="far fa-calendar-alt"></span>
                            <h6 class="_mR_xs"><?php esc_html_e( 'Date', 'car-rental-manager' ); ?> :</h6>
                            <span><?php echo esc_html( MPCRBM_Global_Function::date_format( $date ) ); ?></span>
                        </li>
                        <li>
                            <span class="far fa-clock"></span>
                            <h6 class="_mR_xs"><?php esc_html_e( 'Time : ', 'car-rental-manager' ); ?></h6>
                            <span><?php echo esc_html( MPCRBM_Global_Function::date_format( $date, 'time' ) ); ?></span>
                        </li>
                        <?php
                        $return_date = array_key_exists( 'mpcrbm_return_target_date', $cart_item ) ? $cart_item['mpcrbm_return_target_date'] : '';
                        $return_time = array_key_exists( 'mpcrbm_return_target_time', $cart_item ) ? $cart_item['mpcrbm_return_target_time'] : '';
                        if ( $return_time !== "" ) {
                            if ( $return_time !== "0" ) {
                                // Convert start time to hours and minutes
                                if ( MPCRBM_Global_Function::hasDecimal( $return_time ) ) {
                                    list($hours, $decimal_part) = array_pad(explode('.', $return_time), 2, 0);
                                } else {
                                    $hours        = $return_time;
                                    $decimal_part = 0;
                                }
                                $interval_time = MPCRBM_Function::get_general_settings( 'pickup_interval_time' );
                                if ( $interval_time == "5" || $interval_time == "15" ) {
                                    $minutes = isset( $decimal_part ) ? (int) $decimal_part * 1 : 0; // Multiply by 1 to convert to minutes
                                } else {
                                    $minutes = isset( $decimal_part ) ? (int) $decimal_part * 10 : 0; // Multiply by 10 to convert to minutes
                                }
                            } else {
                                $hours   = 0;
                                $minutes = 0;
                            }
                        } else {
                            $hours   = 0;
                            $minutes = 0;
                        }
                        // Format hours and minutes
                        $return_time_formatted = sprintf( '%02d:%02d', $hours, $minutes );
                        // Combine date and time if both are available
                        $return_date_time = $return_date ? gmdate( "Y-m-d", strtotime( $return_date ) ) : "";
                        if ( $return_date_time && $return_time !== "" ) {
                            $return_date_time .= " " . $return_time_formatted;
                        }
                        ?>
                        <li>
                            <span class="far fa-calendar-alt"></span>
                            <h6 class="_mR_xs"><?php esc_html_e( 'Return Date', 'car-rental-manager' ); ?> :</h6>
                            <span><?php echo esc_html( MPCRBM_Global_Function::date_format( $return_date_time ) ); ?></span>
                        </li>
                        <li>
                            <span class="far fa-clock"></span>
                            <h6 class="_mR_xs"><?php esc_html_e( 'Return Time', 'car-rental-manager' ); ?> :</h6>
                            <span><?php echo esc_html( MPCRBM_Global_Function::date_format( $return_date_time, 'time' ) ); ?></span>
                        </li>
                        <?php if ( $waiting_time && $waiting_time > 0 ) { ?>
                            <li>
                                <h6 class="_mR_xs"><?php esc_html_e( 'Extra Waiting Hours', 'car-rental-manager' ); ?> :</h6>
                                <span><?php echo esc_html( $waiting_time ); ?><?php esc_html_e( 'Hours', 'car-rental-manager' ); ?></span>
                            </li>
                        <?php } ?>
                        <?php if ( $fixed_time && $fixed_time > 0 ) { ?>
                            <li>
                                <h6 class="_mR_xs"><?php esc_html_e( 'Service Times', 'car-rental-manager' ); ?> :</h6>
                                <span><?php echo esc_html( $fixed_time ); ?><?php esc_html_e( 'Hours', 'car-rental-manager' ); ?></span>
                            </li>
                        <?php } ?>
                        <?php if ( $car_quantity > 0 ) { ?>
                            <li>
                                <h6 class="_mR_xs"><?php esc_html_e( 'Car Quantity ', 'car-rental-manager' ); ?> :</h6>
                                <span><?php echo esc_html( $car_quantity ); ?></span>
                            </li>
                        <?php } ?>
                        <li>
                            <span class="fa fa-tag"></span>
                            <h6 class="_mR_xs"><?php esc_html_e( 'Base Price : ', 'car-rental-manager' ); ?></h6>
                            <span>(<?php echo wp_kses_post( MPCRBM_Global_Function::format_price( $base_price ).' X '.$car_quantity ); ?>) = <?php echo wp_kses_post( MPCRBM_Global_Function::format_price( $base_price * $car_quantity ) )?></span>
                        </li>
                        <?php
                        $security_deposit = array_key_exists( 'mpcrbm_security_deposit', $cart_item ) ? floatval( $cart_item['mpcrbm_security_deposit'] ) : 0;
                        if ( $security_deposit > 0 ) {
                            $security_deposit_total = $security_deposit * intval( $car_quantity );
                            $security_deposit_held  = MPCRBM_SecureHold_Compat::cart_item_held_deposit( $cart_item ) > 0;
                            ?>
                            <li>
                                <span class="fa <?php echo esc_attr( $security_deposit_held ? 'fa-lock' : 'fa-shield-alt' ); ?>"></span>
                                <h6 class="_mR_xs"><?php $security_deposit_held ? esc_html_e( 'Security Deposit (held on card, not charged) : ', 'car-rental-manager' ) : esc_html_e( 'Security Deposit : ', 'car-rental-manager' ); ?></h6>
                                <span>(<?php echo wp_kses_post( MPCRBM_Global_Function::format_price( $security_deposit ) . ' X ' . intval( $car_quantity ) ); ?>) = <?php echo wp_kses_post( MPCRBM_Global_Function::format_price( $security_deposit_total ) ); ?></span>
                            </li>
                        <?php } ?>
                        <?php
                        $one_way_fee = array_key_exists( 'mpcrbm_branch_one_way_fee', $cart_item ) ? floatval( $cart_item['mpcrbm_branch_one_way_fee'] ) : 0;
                        if ( $one_way_fee > 0 ) {
                            $one_way_fee_total = $one_way_fee * intval( $car_quantity );
                            ?>
                            <li>
                                <span class="fa fa-exchange-alt"></span>
                                <h6 class="_mR_xs"><?php esc_html_e( 'One-Way Return Fee : ', 'car-rental-manager' ); ?></h6>
                                <span>(<?php echo wp_kses_post( MPCRBM_Global_Function::format_price( $one_way_fee ) . ' X ' . intval( $car_quantity ) ); ?>) = <?php echo wp_kses_post( MPCRBM_Global_Function::format_price( $one_way_fee_total ) ); ?></span>
                            </li>
                        <?php } ?>
                        <?php foreach ( [ 'delivery' => [ 'fa fa-truck', __( 'Delivery Fee : ', 'car-rental-manager' ) ], 'collection' => [ 'fa fa-truck-loading', __( 'Collection Fee : ', 'car-rental-manager' ) ] ] as $mpcrbm_dc_kind => $mpcrbm_dc_row ) :
                            $dc_fee = array_key_exists( "mpcrbm_{$mpcrbm_dc_kind}_fee", $cart_item ) ? floatval( $cart_item[ "mpcrbm_{$mpcrbm_dc_kind}_fee" ] ) : 0;
                            if ( $dc_fee > 0 ) :
                                $dc_fee_total = $dc_fee * intval( $car_quantity );
                                ?>
                                <li>
                                    <span class="<?php echo esc_attr( $mpcrbm_dc_row[0] ); ?>"></span>
                                    <h6 class="_mR_xs"><?php echo esc_html( $mpcrbm_dc_row[1] ); ?></h6>
                                    <span>(<?php echo wp_kses_post( MPCRBM_Global_Function::format_price( $dc_fee ) . ' X ' . intval( $car_quantity ) ); ?>) = <?php echo wp_kses_post( MPCRBM_Global_Function::format_price( $dc_fee_total ) ); ?></span>
                                </li>
                            <?php endif; ?>
                        <?php endforeach; ?>
                        <?php do_action( 'mpcrbm_cart_item_display', $cart_item, $post_id ); ?>
                    </ul>
                </div>
                <?php if ( sizeof( $extra_service ) > 0 ) { ?>
                    <h5 class="_mB_xs"><?php esc_html_e( 'Extra Services', 'car-rental-manager' ); ?></h5>
                    <?php foreach ( $extra_service as $service ) { ?>
                        <div class="dLayout_xs">
                            <ul class="cart_list">
                                <li>
                                    <h6 class="_mR_xs"><?php esc_html_e( 'Name : ', 'car-rental-manager' ); ?></h6>
                                    <span><?php echo esc_html( $service['service_name'] ); ?></span>
                                </li>
                                <li>
                                    <h6 class="_mR_xs"><?php esc_html_e( 'Quantity : ', 'car-rental-manager' ); ?></h6>
                                    <span><?php echo esc_html( $service['service_quantity'] ); ?></span>
                                </li>
                                <li>
                                    <h6 class="_mR_xs"><?php esc_html_e( 'Price : ', 'car-rental-manager' ); ?></h6>
                                    <span>
                                        <?php if ( ( $service['service_price_type'] ?? 'flat' ) === 'day' && ( $service['service_days'] ?? 1 ) > 1 ) {
                                            $unit_per_day = $service['service_quantity'] > 0 ? $service['service_price'] / $service['service_days'] : 0;
                                            echo esc_html( ' ( ' ) . wp_kses_post( MPCRBM_Global_Function::format_price( $unit_per_day ) ) . esc_html( '/day X ' . $service['service_days'] . ' days X ' . $service['service_quantity'] . ' ) =' ) . wp_kses_post( MPCRBM_Global_Function::format_price( $service['service_price'] * $service['service_quantity'] ) );
                                        } else {
                                            echo esc_html( ' ( ' ) . wp_kses_post( MPCRBM_Global_Function::format_price( $service['service_price'] ) ) . esc_html( ' X ' ) . esc_html( $service['service_quantity'] ) . esc_html( ' ) =' ) . wp_kses_post( MPCRBM_Global_Function::format_price( $service['service_price'] * $service['service_quantity'] ) );
                                        } ?>
                                    </span>
                                </li>
                            </ul>
                        </div>
                    <?php } ?>
                <?php } ?>
                <?php do_action( 'mpcrbm_after_cart_item_display', $cart_item, $post_id ); ?>
            </div>
            <?php
        }

        public function wc_order_status_change( $order_status, $post_id, $order_id ) {
            $args = array(
                'post_type'      => 'mpcrbm_booking',
                'posts_per_page' => - 1,
                // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query
                'meta_query'     => array(
                    'relation' => 'AND',
                    array(
                        array(
                            'key'     => 'mpcrbm_id',
                            'value'   => $post_id,
                            'compare' => '='
                        ),
                        array(
                            'key'     => 'mpcrbm_order_id',
                            'value'   => $order_id,
                            'compare' => '='
                        )
                    )
                )
            );
            $loop = new WP_Query( $args );
            foreach ( $loop->posts as $user ) {
                $user_id = $user->ID;
                update_post_meta( $user_id, 'mpcrbm_order_status', $order_status );
            }
            $args = array(
                'post_type'      => 'mpcrbm_service_booking',
                'posts_per_page' => - 1,
                // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query
                'meta_query'     => array(
                    'relation' => 'AND',
                    array(
                        array(
                            'key'     => 'mpcrbm_id',
                            'value'   => $post_id,
                            'compare' => '='
                        ),
                        array(
                            'key'     => 'mpcrbm_order_id',
                            'value'   => $order_id,
                            'compare' => '='
                        )
                    )
                )
            );
            $loop = new WP_Query( $args );
            foreach ( $loop->posts as $user ) {
                $user_id = $user->ID;
                update_post_meta( $user_id, 'mpcrbm_order_status', $order_status );
            }
        }

        //**********************//
        public static function cart_extra_service_info( $post_id, $days = 1 ): array {
            if ( ! isset( $_POST['mpcrbm_transportation_type_nonce'] ) ) {
                return [];
            }
            // Sanitize and verify the nonce
            $nonce = sanitize_text_field( wp_unslash( $_POST['mpcrbm_transportation_type_nonce'] ) );
            if ( ! wp_verify_nonce( $nonce, 'mpcrbm_transportation_type_nonce' ) ) {
                return [];
            }
            $start_date       = isset( $_POST['mpcrbm_date'] ) ? sanitize_text_field( wp_unslash( $_POST['mpcrbm_date'] ) ) : '';
            $service_name     = isset( $_POST['mpcrbm_extra_service'] ) ? array_map( 'sanitize_text_field', wp_unslash( $_POST['mpcrbm_extra_service'] ) ) : [];
            $service_quantity = isset( $_POST['mpcrbm_extra_service_qty'] ) ? array_map( 'absint', wp_unslash( $_POST['mpcrbm_extra_service_qty'] ) ) : [];
            $extra_service    = array();
            if ( sizeof( $service_name ) > 0 ) {
                for ( $i = 0; $i < count( $service_name ); $i ++ ) {
                    $quantity = array_key_exists( $i, $service_quantity ) ? $service_quantity[ $i ] : 0;
                    if ( $service_name[ $i ] && $quantity > 0 ) {
                        $price                                     = MPCRBM_Function::get_extra_service_price_by_name( $post_id, $service_name[ $i ], $days );
                        $wc_price                                  = MPCRBM_Global_Function::wc_price( $post_id, $price );
                        $raw_price                                 = MPCRBM_Global_Function::price_convert_raw( $wc_price );
                        $extra_service[ $i ]['service_name']       = $service_name[ $i ];
                        $extra_service[ $i ]['service_quantity']   = $quantity;
                        $extra_service[ $i ]['service_price']      = $raw_price;
                        $extra_service[ $i ]['service_price_type'] = MPCRBM_Function::get_extra_service_price_type_by_name( $post_id, $service_name[ $i ] );
                        $extra_service[ $i ]['service_days']       = $days;
                        $extra_service[ $i ]['mpcrbm_date']         = $start_date ?? '';
                    }
                }
            }

            return $extra_service;
        }

        /**
         * Server-side check of the booking form request in $_POST before anything is
         * priced or reserved: a whole-number quantity of at least 1, a real pickup and a
         * return on or after it, and enough cars free for the WHOLE rental period.
         * Callers verify mpcrbm_transportation_type_nonce first.
         *
         * @param int $car_id The car (mpcrbm_rent) being booked.
         *
         * @return true|WP_Error Error codes: mpcrbm_quantity, mpcrbm_dates,
         *                       mpcrbm_location (not a branch this car serves),
         *                       mpcrbm_unavailable (none left), mpcrbm_stock (too many).
         */
        public static function validate_booking_request( $car_id ) {
            // phpcs:disable WordPress.Security.NonceVerification.Missing -- callers verify the booking form nonce.
            $quantity = MPCRBM_Function::parse_car_quantity( isset( $_POST['mpcrbm_car_quantity'] ) ? wp_unslash( $_POST['mpcrbm_car_quantity'] ) : null ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- parse_car_quantity() returns an int.
            if ( $quantity < 1 ) {
                return new WP_Error( 'mpcrbm_quantity', __( 'Please choose a valid number of vehicles.', 'car-rental-manager' ) );
            }
            $period = MPCRBM_Function::get_request_rental_period(
                isset( $_POST['mpcrbm_date'] ) ? sanitize_text_field( wp_unslash( $_POST['mpcrbm_date'] ) ) : '',
                isset( $_POST['mpcrbm_return_date'] ) ? sanitize_text_field( wp_unslash( $_POST['mpcrbm_return_date'] ) ) : '',
                isset( $_POST['mpcrbm_return_time'] ) ? sanitize_text_field( wp_unslash( $_POST['mpcrbm_return_time'] ) ) : ''
            );
            // phpcs:enable WordPress.Security.NonceVerification.Missing
            if ( is_wp_error( $period ) ) {
                return $period;
            }
            // phpcs:disable WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- callers verify the nonce; places are validated against the location terms.
            $locations = MPCRBM_Function::validate_booking_locations(
                $car_id,
                isset( $_POST['mpcrbm_start_place'] ) ? wp_unslash( $_POST['mpcrbm_start_place'] ) : '',
                isset( $_POST['mpcrbm_end_place'] ) ? wp_unslash( $_POST['mpcrbm_end_place'] ) : ''
            );
            // phpcs:enable WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
            if ( is_wp_error( $locations ) ) {
                return $locations;
            }
            $available = MPCRBM_Function::get_available_car_stock( absint( $car_id ), $period['start'], $period['end'] );
            if ( $available < 1 ) {
                return new WP_Error( 'mpcrbm_unavailable', __( 'This vehicle is not available for the selected dates. Please choose another date or vehicle.', 'car-rental-manager' ) );
            }
            if ( $quantity > $available ) {
                return new WP_Error(
                    'mpcrbm_stock',
                    sprintf(
                        /* translators: %d: number of vehicles still available for the selected dates */
                        _n( 'Only %d vehicle is available for the selected dates. Please choose a lower quantity.', 'Only %d vehicles are available for the selected dates. Please choose a lower quantity.', $available, 'car-rental-manager' ),
                        $available
                    )
                );
            }

            return true;
        }

        /**
         * Server-side total for the booking described by the current $_POST.
         *
         * Static so the standalone Custom Payment checkout
         * (MPCRBM_Offline_Checkout) can reuse the exact same calculation without
         * instantiating this class — a second `new MPCRBM_Woocommerce()` would
         * re-register every WooCommerce hook in the constructor and double-apply
         * cart pricing. The body never touched $this, so existing `$this->`
         * callers keep working unchanged.
         */
        public static function mpcrbm_get_cart_total_price( $post_id, &$breakdown = null ) {
            // $breakdown is an optional out-param exposing the parts this method already
            // works out internally (base rate per car, one-way fee, delivery/collection
            // fees, extra-service total). The standalone checkout needs the BASE rate to
            // store as mpcrbm_base_price - storing the grand total there instead made the
            // vehicle line on the PDF/order list show the whole booking's price, so the
            // itemised subtotal came out higher than the real total. Recomputing it at the
            // call site would have been a second copy of this arithmetic, free to drift.
            $breakdown = array(
                'base_per_car' => 0.0,
                'one_way_fee'  => 0.0,
                'delivery_fee' => 0.0,
                'collection_fee' => 0.0,
                'services'     => 0.0,
                'rental_days'  => 1,
                'total'        => 0.0,
            );
            //Validate nonce before processing
            if ( ! isset( $_POST['mpcrbm_transportation_type_nonce'] ) ) {
                return;
            }
            // Sanitize and verify the nonce
            $nonce = sanitize_text_field( wp_unslash( $_POST['mpcrbm_transportation_type_nonce'] ) );
            if ( ! wp_verify_nonce( $nonce, 'mpcrbm_transportation_type_nonce' ) ) {
                return;
            }
            $start_place = isset( $_POST['mpcrbm_start_place'] ) ? MPCRBM_Function::sanitize_location( wp_unslash( $_POST['mpcrbm_start_place'] ) ) : '';
            $end_place       = isset( $_POST['mpcrbm_end_place'] ) ? MPCRBM_Function::sanitize_location( wp_unslash( $_POST['mpcrbm_end_place'] ) ) : '';
            $start_date_time = isset( $_POST['mpcrbm_start_date'] ) ? sanitize_text_field( wp_unslash( $_POST['mpcrbm_start_date'] ) ) : '';
            $start_time      = isset( $_POST['mpcrbm_date'] ) ? sanitize_text_field( wp_unslash( $_POST['mpcrbm_date'] ) ) : '';
            $return_date     = isset( $_POST['mpcrbm_return_date'] ) ? sanitize_text_field( wp_unslash( $_POST['mpcrbm_return_date'] ) ) : '';
            $return_time     = isset( $_POST['mpcrbm_return_time'] ) ? sanitize_text_field( wp_unslash( $_POST['mpcrbm_return_time'] ) ) : '';
            // Whole number of at least 1. A fractional quantity multiplied the rental
            // price down to a fraction of itself, and every caller (WooCommerce cart,
            // Custom Payment checkout, admin Add Booking) takes its total from here.
            $car_quantity     = max( 1, MPCRBM_Function::parse_car_quantity( isset( $_POST['mpcrbm_car_quantity'] ) ? wp_unslash( $_POST['mpcrbm_car_quantity'] ) : null ) ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- parse_car_quantity() returns an int.
            $return_date_time = $return_date ? gmdate( "Y-m-d", strtotime( $return_date ) ) : "";
            if ( $return_date && $return_time !== "" ) {
                if ( $return_time !== "" ) {
                    if ( $return_time !== "0" ) {
                        // Convert start time to hours and minutes
                        list($hours, $decimal_part) = array_pad(explode('.', $return_time), 2, 0);
                        $interval_time = MPCRBM_Function::get_general_settings( 'pickup_interval_time' );
                        if ( $interval_time == "5" || $interval_time == "15" ) {
                            $minutes = isset( $decimal_part ) ? (int) $decimal_part * 1 : 0; // Multiply by 1 to convert to minutes
                        } else {
                            $minutes = isset( $decimal_part ) ? (int) $decimal_part * 10 : 0; // Multiply by 10 to convert to minutes
                        }
                    } else {
                        $hours   = 0;
                        $minutes = 0;
                    }
                } else {
                    $hours   = 0;
                    $minutes = 0;
                }
                $return_time_formatted = sprintf( '%02d:%02d', $hours, $minutes );
                $return_date_time      .= " " . $return_time_formatted;
            }
            $price            = MPCRBM_Function::calculate_multi_location_price( $post_id, $start_place, $end_place, $start_time, $return_date_time );
            $wc_price         = MPCRBM_Global_Function::wc_price( $post_id, $price );
            $raw_price        = MPCRBM_Global_Function::price_convert_raw( $wc_price ) * $car_quantity ;
            $base_per_car = $raw_price / max( 1, intval( $car_quantity ) );
            $breakdown['base_per_car'] = (float) $base_per_car;
            $one_way_enabled = get_post_meta( $post_id, 'mpcrbm_car_one_way_enabled', true );
            if ( $one_way_enabled && $start_place !== $end_place ) {
                $ow_value    = floatval( get_post_meta( $post_id, 'mpcrbm_car_one_way_fee', true ) );
                $ow_type     = get_post_meta( $post_id, 'mpcrbm_car_one_way_fee_type', true );
                $one_way_fee  = ( $ow_type === 'percentage' )
                    ? round( $base_per_car * $ow_value / 100, 2 )
                    : $ow_value;
                if ( $one_way_fee > 0 ) {
                    $raw_price += $one_way_fee * intval( $car_quantity );
                    $breakdown['one_way_fee'] = (float) $one_way_fee;
                }
            }
            // Delivery/Collection — flat or % fee per car, requested via checkboxes
            // on the single car booking page (registration/delivery_collection_display.php).
            foreach ( [ 'delivery', 'collection' ] as $mpcrbm_dc_kind ) {
                $requested = isset( $_POST[ "mpcrbm_{$mpcrbm_dc_kind}_requested" ] ) && $_POST[ "mpcrbm_{$mpcrbm_dc_kind}_requested" ] === '1';
                if ( $requested && class_exists( 'MPCRBM_Delivery_Collection_Settings' ) ) {
                    $dc_fee = MPCRBM_Delivery_Collection_Settings::get_fee( $post_id, $mpcrbm_dc_kind, $base_per_car );
                    if ( $dc_fee > 0 ) {
                        $raw_price += $dc_fee * intval( $car_quantity );
                        $breakdown[ $mpcrbm_dc_kind . '_fee' ] = (float) $dc_fee;
                    }
                }
            }
            $service_name     = isset( $_POST['mpcrbm_extra_service'] ) ? array_map( 'sanitize_text_field', wp_unslash( $_POST['mpcrbm_extra_service'] ) ) : [];
            $service_quantity = isset( $_POST['mpcrbm_extra_service_qty'] ) ? array_map( 'absint', $_POST['mpcrbm_extra_service_qty'] ) : [];
            $rental_days      = $return_date_time ? MPCRBM_Function::get_days_from_start_end_date( $start_time, $return_date_time ) : 1;
            $breakdown['rental_days'] = $rental_days;

            if ( sizeof( $service_name ) > 0 ) {
                for ( $i = 0; $i < count( $service_name ); $i ++ ) {
                    if ( $service_name[ $i ] ) {
                        if ( array_key_exists( $i, $service_quantity ) && isset( $service_quantity[ $i ] ) ) {
                            $mpcrbm_service_amount = MPCRBM_Function::get_extra_service_price_by_name( $post_id, $service_name[ $i ], $rental_days ) * $service_quantity[ $i ];
                        } else {
                            $mpcrbm_service_amount = MPCRBM_Function::get_extra_service_price_by_name( $post_id, $service_name[ $i ], $rental_days );
                        }
                        $raw_price               = $raw_price + $mpcrbm_service_amount;
                        $breakdown['services'] += (float) $mpcrbm_service_amount;
                    }
                }
            }

            $wc_price = MPCRBM_Global_Function::wc_price( $post_id, $raw_price );

            $mpcrbm_total       = MPCRBM_Global_Function::price_convert_raw( $wc_price );
            $breakdown['total'] = (float) $mpcrbm_total;

            return $mpcrbm_total;
        }

        public static function mpcrbm_cpt_data( $cpt_name, $title, $meta_data = array(), $status = 'publish', $cat = array() ) {
            $new_post = array(
                'post_title'    => $title,
                'post_content'  => '',
                'post_category' => $cat,
                'tags_input'    => array(),
                'post_status'   => $status,
                'post_type'     => $cpt_name
            );
            $post_id = wp_insert_post( $new_post );
            // wp_insert_post() returns WP_Error on failure; passing that straight into
            // update_post_meta() below would throw. Bail with the error so callers (which
            // all check is_wp_error) can report a real failure instead of half-writing a
            // booking whose meta silently went nowhere.
            if ( is_wp_error( $post_id ) || ! $post_id ) {
                return $post_id;
            }
            if ( sizeof( $meta_data ) > 0 ) {
                foreach ( $meta_data as $key => $value ) {
                    update_post_meta( $post_id, $key, $value );
                }
            }
            if ( $cpt_name == 'mpcrbm_booking' ) {
                $mpcrbm_pin = $meta_data['mpcrbm_user_id'] . $meta_data['mpcrbm_order_id'] . $meta_data['mpcrbm_id'] . $post_id;
                update_post_meta( $post_id, 'mpcrbm_pin', $mpcrbm_pin );
                update_post_meta( $post_id, 'mpcrbm_order_post_id', $post_id );
            }

            // Returning the id lets callers act on the record they just created (the
            // standalone checkout needs it for the confirmation URL and the customer
            // email). Existing callers ignore the return value, so this is additive.
            return $post_id;
        }

        public static function mpcrbm_find_bookings_by_date( $given_date, $post_id = null ) {

            $args = [
                'post_type'      => 'mpcrbm_booking',
                'post_status'    => 'publish',
                'posts_per_page' => -1,
                // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query
                'meta_query'     => [
                    [
                        'key'     => 'mpcrbm_id',
                        'value'   => $post_id,
                        'compare' => '=',
                    ],
                    [
                        'key'     => 'mpcrbm_order_status',
                        'value'   => ['cancelled', 'refunded', 'failed'],
                        'compare' => 'NOT IN',
                    ],
                ],
            ];
            $bookings = get_posts( $args );

            if ( empty( $bookings ) ) {
                return false;
            }

            $given_ts = strtotime( $given_date );
            if ( ! $given_ts ) return false;

            foreach ( $bookings as $b_id ) {
                $start_date = get_post_meta( $b_id ->ID, 'mpcrbm_date', true );
                $end_date   = get_post_meta( $b_id ->ID, 'return_date_time', true );

                $start_ts = strtotime( $start_date );
                $end_ts   = strtotime( $end_date );

                if ( ! $start_ts || ! $end_ts ) continue;

                if ( $given_ts >= $start_ts && $given_ts <= $end_ts ) {
                    return 'booked';
                }
            }

            return false;
        }




        /**
         * The single reply "Book Now" is allowed to produce, and the end of the request.
         *
         * The frontend contract (assets/frontend/mpcrbm_registration.js) is strict: a
         * response starting with "<" is HTML to render in place, "0" means "unavailable",
         * and anything else is a URL to navigate to. Any incidental output — a PHP notice,
         * or wpdb printing a query error while WP_DEBUG is on — used to be prepended to
         * that body, which turned a valid checkout URL into unparseable HTML and left
         * "Book Now" doing nothing at all. Discarding everything this handler buffered
         * guarantees the client only ever sees the payload we meant to send. Nothing is
         * lost: PHP and wpdb still record their own errors in the debug log.
         *
         * @param string $payload      Already-escaped response body.
         * @param int    $buffer_level ob_get_level() as it was before this handler started buffering.
         */
        protected static function mpcrbm_send_cart_response( $payload, $buffer_level ) {
            while ( ob_get_level() > $buffer_level ) {
                ob_end_clean();
            }
            // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- every caller escapes with esc_url_raw()/wp_kses_post() before handing the payload over.
            echo $payload;
            die();
        }

        /**
         * Error block shown in place when a booking cannot be added to the cart, so the
         * customer gets a reason instead of a button that silently does nothing.
         *
         * @param string $message Fallback text when WooCommerce itself said nothing useful.
         * @return string
         */
        protected static function mpcrbm_cart_error_html( $message ) {
            // Prefer WooCommerce's own wording ("out of stock", a failed
            // woocommerce_add_to_cart_validation rule, ...) — it is far more specific
            // than anything this plugin could guess at. Guarded three ways because this
            // also runs in Custom Payment mode, where WooCommerce may be active but its
            // session was never started for this request (wc_get_notices() would then
            // dereference a null WC()->session).
            if ( function_exists( 'wc_get_notices' ) && did_action( 'woocommerce_init' ) && ! empty( WC()->session ) ) {
                $notices = wc_get_notices( 'error' );
                if ( ! empty( $notices ) ) {
                    $collected = array();
                    foreach ( $notices as $notice ) {
                        $text = is_array( $notice ) && isset( $notice['notice'] ) ? $notice['notice'] : $notice;
                        if ( is_string( $text ) && '' !== trim( $text ) ) {
                            $collected[] = wp_strip_all_tags( $text );
                        }
                    }
                    if ( ! empty( $collected ) ) {
                        $message = implode( ' ', $collected );
                    }

                    // Consume only the errors we just rendered. wc_clear_notices() empties
                    // the whole bag, so anything else queued is put straight back — the
                    // customer should not lose an unrelated success/info message just
                    // because their booking could not be added.
                    $keep = wc_get_notices();
                    unset( $keep['error'] );
                    wc_clear_notices();
                    foreach ( $keep as $keep_type => $keep_notices ) {
                        foreach ( $keep_notices as $keep_notice ) {
                            wc_add_notice(
                                is_array( $keep_notice ) && isset( $keep_notice['notice'] ) ? $keep_notice['notice'] : $keep_notice,
                                $keep_type,
                                is_array( $keep_notice ) && isset( $keep_notice['data'] ) ? $keep_notice['data'] : array()
                            );
                        }
                    }
                }
            }

            ob_start();
            ?>
            <div class="dLayout mpcrbm-cart-error">
                <p class="mpcrbm-error-message"><?php echo esc_html( $message ); ?></p>
            </div>
            <?php
            return ob_get_clean();
        }

        /****************************/
        public function mpcrbm_add_to_cart() {
            if ( ! isset( $_POST['mpcrbm_transportation_type_nonce'] ) ) {
                return;
            }
            // Sanitize and verify the nonce
            $nonce = sanitize_text_field( wp_unslash( $_POST['mpcrbm_transportation_type_nonce'] ) );
            if ( ! wp_verify_nonce( $nonce, 'mpcrbm_transportation_type_nonce' ) ) {
                return;
            }

            // Remember where the output stack stood, then capture everything from here on
            // so only mpcrbm_send_cart_response()'s payload can reach the browser. See that
            // method for why. Every exit path below goes through it, so this buffer is
            // always closed.
            $mpcrbm_buffer_level = ob_get_level();
            ob_start();

            $link_id           = isset( $_POST['link_id'] ) ? absint( $_POST['link_id'] ) : 0;
            $post_id           = isset( $_POST['post_id'] ) ? absint( $_POST['post_id'] ) : 0;

//                $already_booked = self::mpcrbm_find_bookings_by_date( $_POST['mpcrbm_date'], $post_id );
            $mpcrbm_date = isset($_POST['mpcrbm_date']) ? sanitize_text_field( wp_unslash( $_POST['mpcrbm_date'] ) ) : '';
            $already_booked = MPCRBM_Frontend::mpcrbm_get_available_stock_by_date( $post_id, $mpcrbm_date );

            if( $already_booked === 0 ){
                // "0" is the frontend's agreed signal for "fully booked"; it shows the
                // "choose another date or vehicle" message. Sent explicitly rather than
                // returning and letting admin-ajax print it, so the buffer above is
                // discarded instead of being flushed ahead of it at shutdown.
                self::mpcrbm_send_cart_response( '0', $mpcrbm_buffer_level );
            }

            // Quantity, dates and stock for the whole rental period are checked before the
            // Booking Mode branch, so the Custom Payment checkout gets the same guard as the
            // WooCommerce cart. "0" is the frontend's agreed "not available" signal.
            $booking_check = self::validate_booking_request( $post_id );
            if ( is_wp_error( $booking_check ) ) {
                if ( 'mpcrbm_unavailable' === $booking_check->get_error_code() ) {
                    self::mpcrbm_send_cart_response( '0', $mpcrbm_buffer_level );
                }
                self::mpcrbm_send_cart_response(
                    wp_kses_post( self::mpcrbm_cart_error_html( $booking_check->get_error_message() ) ),
                    $mpcrbm_buffer_level
                );
            }
            $quantity = MPCRBM_Function::parse_car_quantity( isset( $_POST['mpcrbm_car_quantity'] ) ? wp_unslash( $_POST['mpcrbm_car_quantity'] ) : null ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- parse_car_quantity() returns an int.

            // The explicit Booking Mode setting (MPCRBM_Booking_Mode) is the single
            // source of truth for which flow owns a booking, so a booking has one
            // deterministic path instead of two handlers racing for it.
            $use_wc_payment = class_exists( 'MPCRBM_Booking_Mode' ) && MPCRBM_Booking_Mode::is_woocommerce();

            if ( ! $use_wc_payment ) {
                // WooCommerce doesn't own this booking: hand off to whichever custom
                // payment flow is registered (the free Offline checkout, or Pro's
                // richer native checkout). If nothing handles it, return a visible
                // error rather than an empty response, so the frontend shows a message
                // instead of hanging on a spinner forever.
                $response = apply_filters( 'mpcrbm_custom_payment_add_to_cart', '', $_POST ); // phpcs:ignore WordPress.Security.NonceVerification.Missing -- nonce verified at the top of this method.
                if ( '' === $response ) {
                    $response = self::mpcrbm_cart_error_html(
                        __( 'No payment method is currently available. Please contact the site admin.', 'car-rental-manager' )
                    );
                }

                // A handler returns EITHER a redirect URL or an HTML block, and the two
                // need opposite escaping: running a URL through wp_kses_post() turns every
                // "&" into "&#038;", which silently breaks a multi-parameter checkout link.
                if ( 0 === strpos( ltrim( $response ), '<' ) ) {
                    self::mpcrbm_send_cart_response( wp_kses_post( $response ), $mpcrbm_buffer_level );
                }

                self::mpcrbm_send_cart_response( esc_url_raw( $response ), $mpcrbm_buffer_level );
            }

            // A car published while WooCommerce was inactive (Custom Payment mode) has
            // no hidden mirror product, so $link_id arrives empty or points at a post
            // that no longer exists — add_to_cart() would then silently fail and the
            // customer would just see "Cart error". Self-heal the link instead of dying.
            if ( class_exists( 'MPCRBM_Hidden_Product' ) && $post_id
                && ( ! $link_id || 'product' !== get_post_type( $link_id ) ) ) {
                $link_id = MPCRBM_Hidden_Product::ensure_hidden_product( $post_id );
            }

            // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WooCommerce core hook
            $product_id = apply_filters('woocommerce_add_to_cart_product_id', $link_id);

            // Empty the cart BEFORE validating the new add: otherwise, when a customer goes
            // back and re-books with a changed selection, WooCommerce's own "already in your
            // cart" check still sees the previous booking sitting in the cart and rejects the
            // new add_to_cart() call outright, silently leaving the old selection in place.
            WC()->cart->empty_cart();

            // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound
            $passed_validation = apply_filters('woocommerce_add_to_cart_validation', true, $product_id, $quantity);
            $product_status = get_post_status($product_id);

            if ($passed_validation && 'publish' === $product_status && WC()->cart->add_to_cart($product_id, $quantity)) {
                // esc_url_raw(), not esc_url(): esc_url() encodes "&" as "&#038;", which
                // the browser then follows literally and drops every query argument after
                // the first — checkout URLs on stores that use them arrived broken.
                self::mpcrbm_send_cart_response( esc_url_raw( wc_get_checkout_url() ), $mpcrbm_buffer_level );
            }

            // Reaching here means WooCommerce refused the add — an unpublished or deleted
            // mirror product, a product with no price, an out-of-stock item, or a
            // woocommerce_add_to_cart_validation rule from another plugin. Say so instead
            // of returning an empty body, which the frontend could only render as a
            // "Book Now" button that appears to do nothing.
            self::mpcrbm_send_cart_response(
                wp_kses_post(
                    self::mpcrbm_cart_error_html(
                        __( 'Sorry, this vehicle could not be added to your cart. Please try another vehicle or contact us.', 'car-rental-manager' )
                    )
                ),
                $mpcrbm_buffer_level
            );
        }
    }
    new MPCRBM_Woocommerce();
}


