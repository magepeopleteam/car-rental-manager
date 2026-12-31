<?php
	/*
	* @Author 		MagePeople Team
	* Copyright: 	mage-people.com
	*/
	if ( ! defined( 'ABSPATH' ) ) {
		die;
	} // Cannot access pages directly.
	if ( ! class_exists( 'MPCRBM_Function' ) ) {
		class MPCRBM_Function {
			//**************Support multi Language*********************//
			public static function post_id_multi_language( $post_id ) {
				if ( function_exists( 'wpml_loaded' ) ) {
					global $sitepress;
					$default_language = function_exists( 'wpml_loaded' ) ? $sitepress->get_default_language() : get_locale();

                    // phpcs:ignore WordPress.NamingConventions.ValidHookName.UseUnderscores, WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound
                    return apply_filters( 'wpml_object_id', $post_id, MPCRBM_Function::get_cpt(), true, $default_language );
				}
				if ( function_exists( 'pll_get_post_translations' ) ) {
					$defaultLanguage = function_exists( 'pll_default_language' ) ? pll_default_language() : get_locale();
					$translations    = function_exists( 'pll_get_post_translations' ) ? pll_get_post_translations( $post_id ) : [];

					return sizeof( $translations ) > 0 ? $translations[ $defaultLanguage ] : $post_id;
				}

				return $post_id;
			}

			public static function get_schedule( $post_id ) {
				$days      = MPCRBM_Global_Function::week_day();
				$days_name = array_keys( $days );
				$all_empty = true;
				$schedule  = [];
				foreach ( $days_name as $name ) {
					$start_time = get_post_meta( $post_id, "mpcrbm_" . $name . "_start_time", true );
					$end_time   = get_post_meta( $post_id, "mpcrbm_" . $name . "_end_time", true );
					if ( $start_time !== "" && $end_time !== "" ) {
						$schedule[ $name ] = [ $start_time, $end_time ];
					}
				}
				foreach ( $schedule as $times ) {
					if ( ! empty( $times[0] ) || ! empty( $times[1] ) ) {
						$all_empty = false;
						break;
					}
				}
				if ( $all_empty ) {
					$default_start_time  = get_post_meta( $post_id, "mpcrbm_default_start_time", true );
					$default_end_time    = get_post_meta( $post_id, "mpcrbm_default_end_time", true );
					$schedule['default'] = [ $default_start_time, $default_end_time ];
				}

				return $schedule;
			}

			public static function details_template_path(): string {
				return self::template_path( 'themes/' . self::details_template_name() );
			}

			/**
			 * Single-car layout file to load from templates/themes/.
			 *
			 * The stored mpcrbm_theme_file value is accepted only when it exactly
			 * matches a layout file shipped in the plugin's templates/themes/ folder.
			 * Anything else (path segments such as "../", absolute paths, stream
			 * wrappers, other extensions, missing files) falls back to default.php,
			 * so post meta can never point include at a file outside that folder.
			 *
			 * @param int $post_id Car post ID. Defaults to the current post.
			 */
			public static function details_template_name( $post_id = 0 ): string {
				$post_id       = $post_id ? $post_id : get_the_id();
				$template_name = MPCRBM_Global_Function::get_post_info( $post_id, 'mpcrbm_theme_file', 'default.php' );

				return is_string( $template_name ) && in_array( $template_name, self::details_template_names(), true ) ? $template_name : 'default.php';
			}

			/**
			 * Layout files shipped in templates/themes/ (index.php is a directory
			 * guard, not a layout).
			 *
			 * @return string[]
			 */
			public static function details_template_names(): array {
				static $names = null;
				if ( null === $names ) {
					$names = array();
					$dir   = MPCRBM_PLUGIN_DIR . '/templates/themes';
					$files = scandir( $dir );
					foreach ( is_array( $files ) ? $files : array() as $file ) {
						if ( 'index.php' !== $file && 'php' === pathinfo( $file, PATHINFO_EXTENSION ) && is_file( $dir . '/' . $file ) ) {
							$names[] = $file;
						}
					}
				}

				return $names;
			}

            public static function get_taxonomy_name_by_slug( $slug, $taxonomy ) {
                global $wpdb;

                if ( empty( $slug ) || empty( $taxonomy ) ) {
                    return '';
                }

                $cache_key = 'mpcrbm_term_name_' . md5( $slug . '_' . $taxonomy );
                $cached    = wp_cache_get( $cache_key, 'mpcrbm_taxonomy_terms' );

                if ( false !== $cached ) {
                    return $cached;
                }

                // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
                $term_name = $wpdb->get_var(
                    $wpdb->prepare(
                        "SELECT t.name
                                 FROM {$wpdb->terms} t
                                 INNER JOIN {$wpdb->term_taxonomy} tt ON t.term_id = tt.term_id
                                 WHERE t.slug = %s AND tt.taxonomy = %s
                                 LIMIT 1",
                        $slug,
                        $taxonomy
                    )
                );

                if ( $term_name ) {
                    wp_cache_set( $cache_key, $term_name, 'mpcrbm_taxonomy_terms' );
                    return $term_name;
                }

                if ( is_numeric( $slug ) ) {
                    $term_name = self::get_taxonomy_name_by_id( (int) $slug, $taxonomy );
                }

                if ( ! $term_name ) {
                    $term = get_term_by( 'slug', $slug, $taxonomy );
                    if ( $term && ! is_wp_error( $term ) ) {
                        $term_name = $term->name;
                    }
                }

                // Fixed by Shahnur — blank pickup/dropoff location labels fallback and 2026-05-05 08:00 AM (Asia/Dhaka)
                if ( ! $term_name ) {
                    $fallback_name = sanitize_text_field( urldecode( (string) $slug ) );
                    $fallback_name = str_replace( array( '-', '_' ), ' ', $fallback_name );
                    $term_name     = ucwords( trim( preg_replace( '/\s+/', ' ', $fallback_name ) ) );
                }

                wp_cache_set( $cache_key, $term_name, 'mpcrbm_taxonomy_terms' );

                return $term_name;
            }

            public static function get_taxonomy_name_by_id( $term_id, $taxonomy ) {
                global $wpdb;

                // Validate input
                if ( empty( $term_id ) || empty( $taxonomy ) ) {
                    return null;
                }

                $term_id = (int) $term_id;

                // Create cache key
                $cache_key = 'mpcrbm_term_name_id_' . md5( $term_id . '_' . $taxonomy );
                $cached    = wp_cache_get( $cache_key, 'mpcrbm_taxonomy_name_terms' );

                if ( false !== $cached ) {
                    return $cached;
                }

                // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
                $term_name = $wpdb->get_var(
                    $wpdb->prepare(
                        "SELECT t.name
                         FROM {$wpdb->terms} AS t
                         INNER JOIN {$wpdb->term_taxonomy} AS tt ON t.term_id = tt.term_id
                         WHERE t.term_id = %d AND tt.taxonomy = %s
                         LIMIT 1",
                        $term_id,
                        $taxonomy
                    )
                );

                if ( $term_name ) {
                    wp_cache_set( $cache_key, $term_name, 'mpcrbm_taxonomy_name_terms' );
                    return $term_name;
                }

                return null;
            }

			public static function template_path( $file_name ): string {
				$template_path = get_stylesheet_directory() . '/mpcrbm_templates/';
				$default_dir   = MPCRBM_PLUGIN_DIR . '/templates/';
				$dir           = is_dir( $template_path ) ? $template_path : $default_dir;
				$file_path     = $dir . $file_name;

				return locate_template( array( 'mpcrbm_templates/' . $file_name ) ) ? $file_path : $default_dir . $file_name;
			}

			//************************//
			/**
			 * Is WooCommerce active right now?
			 *
			 * WooCommerce is OPTIONAL: when Booking Mode is "Custom Payment" the plugin
			 * takes bookings through its own standalone checkout instead. Anything that
			 * touches a WC function from always-loaded code must gate on this.
			 *
			 * @see MPCRBM_Booking_Mode
			 */
			public static function is_wc_active(): bool {
				return class_exists( 'MPCRBM_Global_Function' ) && MPCRBM_Global_Function::check_woocommerce() === 1;
			}

			/**
			 * The car's linked hidden WooCommerce product, or 0.
			 *
			 * link_wc_product is plain post meta on the car (its author can edit it), so
			 * it is trusted only when it names a product whose link_mpcrbm_id points
			 * back at this car. Anything else (a page, a post, another car's product)
			 * is ignored. Loaded on every request, unlike MPCRBM_Hidden_Product.
			 */
			public static function own_hidden_product_id( $car_id ): int {
				$car_id     = absint( $car_id );
				$product_id = $car_id ? absint( get_post_meta( $car_id, 'link_wc_product', true ) ) : 0;
				if ( $product_id && 'product' === get_post_type( $product_id )
					&& absint( get_post_meta( $product_id, 'link_mpcrbm_id', true ) ) === $car_id ) {
					return $product_id;
				}
				return 0;
			}

			/**
			 * Is the built-in Offline payment method switched on?
			 *
			 * Offline is a FREE standalone gateway (see MPCRBM_Offline_Checkout) — unlike
			 * PayPal/Stripe, which are Pro-only. Kept here so both the settings screen and
			 * the payment-status checker read the same flag.
			 */
			public static function offline_payment_enabled(): bool {
				return MPCRBM_Global_Function::get_settings( 'mpcrbm_payment_settings', 'mpcrbm_offline_enable', 'off' ) === 'on';
			}

			/**
			 * Statuses a booking can be set to, as slug => label.
			 *
			 * WooCommerce owns this list when it is active, so a WooCommerce booking keeps
			 * offering exactly the statuses its orders support (including any a payment
			 * plugin registered). In Custom Payment mode there are no WooCommerce order
			 * statuses at all — and returning an empty list there left the Booking List's
			 * status dropdown rendering as an empty box with nothing to pick.
			 *
			 * Slugs keep the "wc-" prefix in BOTH modes on purpose: every caller already
			 * does str_replace( 'wc-', '', $slug ) before storing to mpcrbm_order_status,
			 * and existing bookings are stored unprefixed. Matching the shape means the
			 * two modes stay interchangeable and no stored value has to be migrated.
			 *
			 * @return array<string,string>
			 */
			public static function get_booking_statuses(): array {
				if ( self::is_wc_active() && function_exists( 'wc_get_order_statuses' ) ) {
					return (array) wc_get_order_statuses();
				}

				return array(
					'wc-pending'    => __( 'Pending payment', 'car-rental-manager' ),
					'wc-processing' => __( 'Processing', 'car-rental-manager' ),
					'wc-on-hold'    => __( 'On hold', 'car-rental-manager' ),
					'wc-completed'  => __( 'Completed', 'car-rental-manager' ),
					'wc-cancelled'  => __( 'Cancelled', 'car-rental-manager' ),
					'wc-refunded'   => __( 'Refunded', 'car-rental-manager' ),
					'wc-failed'     => __( 'Failed', 'car-rental-manager' ),
				);
			}

			/**
			 * Convert the plugin's decimal clock notation into a real "HH:MM" time.
			 *
			 * Times move through the booking form as decimals — "10.3" or "10.30" meaning
			 * 10:30 — where the fractional part is tenths-of-an-hour-in-minutes normally,
			 * but literal minutes when the pickup interval is 5 or 15. Concatenating that
			 * raw value into a datetime produces strings like "2026-08-09 0.5", which
			 * display as nonsense to the customer AND break the availability queries that
			 * compare `return_date_time` as a MySQL DATETIME.
			 *
			 * @param string $decimal_time e.g. "0.5", "10.30", "14".
			 *
			 * @return string "HH:MM"
			 */
			public static function decimal_time_to_hi( $decimal_time ): string {
				$decimal_time = trim( (string) $decimal_time );
				if ( '' === $decimal_time ) {
					return '00:00';
				}
				// Already a real clock time — leave it alone.
				if ( false !== strpos( $decimal_time, ':' ) ) {
					$parts = array_pad( explode( ':', $decimal_time ), 2, '0' );

					return sprintf( '%02d:%02d', (int) $parts[0], (int) $parts[1] );
				}

				list( $hours, $decimal_part ) = array_pad( explode( '.', $decimal_time ), 2, '0' );

				$interval_time = self::get_general_settings( 'pickup_interval_time' );
				$multiplier    = ( '5' === (string) $interval_time || '15' === (string) $interval_time ) ? 1 : 10;
				$minutes       = (int) $decimal_part * $multiplier;

				// A trailing ".3" means 30 minutes, not 3 — but ".30" already means 30, so
				// the ×10 must not run twice. Clamp rather than overflow into the hour.
				if ( $minutes > 59 ) {
					$minutes = (int) $decimal_part;
				}

				return sprintf( '%02d:%02d', (int) $hours, max( 0, min( 59, $minutes ) ) );
			}

			/**
			 * Mint the random token that guards a booking's public pages.
			 *
			 * The standalone checkout's confirmation page and the payment-gateway return
			 * URLs both have to work for a logged-out customer, so they can only be
			 * protected by something in the URL. That something must be UNGUESSABLE:
			 * `mpcrbm_pin` is derived from user id + order id + car id + post id, all of
			 * which are small sequential integers, so anyone could enumerate other
			 * customers' bookings with it. This mints a real random secret instead.
			 *
			 * Generated once per booking and reused, so a customer can revisit their
			 * confirmation link (or refresh a gateway return) without it breaking.
			 */
			public static function issue_booking_access_token( $booking_id ): string {
				$booking_id = absint( $booking_id );
				if ( ! $booking_id ) {
					return '';
				}
				$token = (string) get_post_meta( $booking_id, '_mpcrbm_access_token', true );
				if ( '' === $token ) {
					$token = wp_generate_password( 32, false, false );
					update_post_meta( $booking_id, '_mpcrbm_access_token', $token );
				}

				return $token;
			}

			/** Constant-time check of a booking access token. */
			public static function verify_booking_access_token( $booking_id, $token ): bool {
				$booking_id = absint( $booking_id );
				$token      = (string) $token;
				if ( ! $booking_id || '' === $token ) {
					return false;
				}
				$stored = (string) get_post_meta( $booking_id, '_mpcrbm_access_token', true );

				return '' !== $stored && hash_equals( $stored, $token );
			}

			public static function get_general_settings( $key, $default = '' ) {
				return MPCRBM_Global_Function::get_settings( 'mpcrbm_general_settings', $key, $default );
			}

			public static function get_cpt(): string {
				return 'mpcrbm_rent';
			}

			public static function get_name() {
				return self::get_general_settings( 'label', esc_html__( 'Car', 'car-rental-manager' ) );
			}

			public static function get_slug() {
				return self::get_general_settings( 'slug', 'Car' );
			}

			public static function get_icon() {
				return self::get_general_settings( 'icon', 'dashicons-car' );
			}

			public static function get_category_label() {
				return self::get_general_settings( 'category_label', esc_html__( 'Category', 'car-rental-manager' ) );
			}

			public static function get_category_slug() {
				return self::get_general_settings( 'category_slug', 'Car-category' );
			}

			public static function get_organizer_label() {
				return self::get_general_settings( 'organizer_label', esc_html__( 'Organizer', 'car-rental-manager' ) );
			}

			public static function get_organizer_slug() {
				return self::get_general_settings( 'organizer_slug', 'Car-organizer' );
			}
			//*************************************************************Full Custom Function******************************//
			//*************Date*********************************//
			public static function get_date( $post_id, $expire = false ) {
				$now           = current_time( 'Y-m-d' );
				$date_type     = MPCRBM_Global_Function::get_post_info( $post_id, 'mpcrbm_date_type', 'repeated' );
				$all_dates     = [];
				$off_days      = MPCRBM_Global_Function::get_post_info( $post_id, 'mpcrbm_off_days' );
				$all_off_days  = explode( ',', $off_days );
				$all_off_dates = MPCRBM_Global_Function::get_post_info( $post_id, 'mpcrbm_off_dates', array() );
				$off_dates     = [];
				foreach ( $all_off_dates as $off_date ) {
					$off_dates[] = gmdate( 'Y-m-d', strtotime( $off_date ) );
				}
				if ( $date_type == 'repeated' ) {
					$start_date = MPCRBM_Global_Function::get_post_info( $post_id, 'mpcrbm_repeated_start_date', $now );
					if ( strtotime( $now ) >= strtotime( $start_date ) && ! $expire ) {
						$start_date = $now;
					}
					$repeated_after = MPCRBM_Global_Function::get_post_info( $post_id, 'mpcrbm_repeated_after', 1 );
					$active_days    = MPCRBM_Global_Function::get_post_info( $post_id, 'mpcrbm_active_days', 10 ) - 1;
					$end_date       = gmdate( 'Y-m-d', strtotime( $start_date . ' +' . $active_days . ' day' ) );
					$dates          = MPCRBM_Global_Function::date_separate_period( $start_date, $end_date, $repeated_after );
					foreach ( $dates as $date ) {
						$date = $date->format( 'Y-m-d' );
						$day  = strtolower( gmdate( 'l', strtotime( $date ) ) );
						if ( ! in_array( $date, $off_dates ) && ! in_array( $day, $all_off_days ) ) {
							$all_dates[] = $date;
						}
					}
				} else {
					$particular_date_lists = MPCRBM_Global_Function::get_post_info( $post_id, 'mpcrbm_particular_dates', array() );
					if ( sizeof( $particular_date_lists ) ) {
						foreach ( $particular_date_lists as $particular_date ) {
							if ( $particular_date && ( $expire || strtotime( $now ) <= strtotime( $particular_date ) ) && ! in_array( $particular_date, $off_dates ) && ! in_array( $particular_date, $all_off_days ) ) {
								$all_dates[] = $particular_date;
							}
						}
					}
				}

				return apply_filters( 'mpcrbm_get_date', $all_dates, $post_id );
			}

			public static function get_all_dates( $price_based = 'dynamic', $expire = false ) {
				$all_posts = MPCRBM_Query::query_transport_list( $price_based );
				$all_dates = [];
				if ( $all_posts->found_posts > 0 ) {
					$posts = $all_posts->posts;
					foreach ( $posts as $post ) {
						$post_id   = $post->ID;
						$dates     = MPCRBM_Function::get_date( $post_id, $expire );
						$all_dates = array_merge( $all_dates, $dates );
					}
				}
				$all_dates = array_unique( $all_dates );
				usort( $all_dates, "MPCRBM_Global_Function::sort_date" );

				return $all_dates;
			}

			//*************Price*********************************//
			public static function get_price( $post_id, $start_place = '', $destination_place = '', $start_date_time = '', $return_date_time = '' ) {
				if ( session_status() !== PHP_SESSION_ACTIVE ) {
					session_start();
				}
				// Create DateTime objects from the input strings
				$startDate  = new DateTime( $start_date_time );
				$returnDate = new DateTime( $return_date_time );
				// Calculate the difference
				$interval = $startDate->diff( $returnDate );
				// Convert the difference to total minutes
				$minutes        = ( $interval->days * 24 * 60 ) + ( $interval->h * 60 ) + $interval->i;
				// A rental is always at least one day. Pick-up and return share the same
				// clock time whenever "Hide Time Input Field From Search Form" is on (and
				// on any same-day booking), which made ceil( 0 / 1440 ) price the whole
				// rental at zero.
				$minutes_to_day = max( 1, ceil( $minutes / 1440 ) );
				$manual_prices  = MPCRBM_Global_Function::get_post_info( $post_id, 'mpcrbm_terms_price_info', [] );
				if ( sizeof( $manual_prices ) > 0 ) {
					foreach ( $manual_prices as $manual_price ) {
						$price_per_day = MPCRBM_Global_Function::get_post_info( $post_id, 'mpcrbm_day_price', 0 );
						$price         = $price_per_day * $minutes_to_day;
					}
				}
				if ( class_exists( 'MPCRBM_Datewise_Discount_Addon' ) ) {
					if ( isset( $_POST['mpcrbm_transportation_type_nonce'] ) ) {
						$nonce = sanitize_text_field( wp_unslash( $_POST['mpcrbm_transportation_type_nonce'] ) );
						if ( ! wp_verify_nonce( $nonce, 'mpcrbm_transportation_type_nonce' ) ) {
							wp_die( esc_html__( 'Nonce verification failed', 'car-rental-manager' ) );
						}
					}
					$selected_start_date = isset( $_POST["start_date"] ) ? sanitize_text_field( wp_unslash( $_POST["start_date"] ) ) : "";
					$selected_start_time = isset( $_POST["start_time"] ) ? sanitize_text_field( wp_unslash( $_POST["start_time"] ) ) : "";
					if ( strlen( $selected_start_time ) == 2 ) {
						$selected_start_time .= ":00";
					}
					$selected_start_date = gmdate( 'Y-m-d', strtotime( $selected_start_date ) );
					$selected_start_time = gmdate( 'H:i', strtotime( $selected_start_time ) );
					$discounts           = MPCRBM_Global_Function::get_post_info( $post_id, 'mpcrbm_discounts', [] );
					if ( ! empty( $discounts ) ) {
						foreach ( $discounts as $discount ) {
							$start_date = isset( $discount['start_date'] ) ? gmdate( 'Y-m-d', strtotime( $discount['start_date'] ) ) : '';
							$end_date   = isset( $discount['end_date'] ) ? gmdate( 'Y-m-d', strtotime( $discount['end_date'] ) ) : '';
							$time_slots = $discount['time_slots'] ?? [];
							if ( $selected_start_date >= $start_date && $selected_start_date <= $end_date ) {
								foreach ( $time_slots as $slot ) {
									$start_time = isset( $slot['start_time'] ) ? gmdate( 'H:i', strtotime( $slot['start_time'] ) ) : '';
									$end_time   = isset( $slot['end_time'] ) ? gmdate( 'H:i', strtotime( $slot['end_time'] ) ) : '';
									$percentage = floatval( rtrim( $slot['percentage'], '%' ) );
									$type       = $slot['type'] ?? 'increase'; // Use default if not set
									if ( $selected_start_time >= $start_time && $selected_start_time <= $end_time ) {
										$discount_amount = ( $percentage / 100 ) * $price;
										if ( $type === 'decrease' ) {
											$price -= abs( $discount_amount );
										} else {
											$price += $discount_amount;
										}
									}
								}
							}
						}
					}
				}
				// Check if session key exists for the specific post_id
				if ( isset( $_SESSION[ 'geo_fence_post_' . $post_id ] ) ) {
					$session_data = sanitize_text_field( $_SESSION[ 'geo_fence_post_' . $post_id ] );
					if ( isset( $session_data[0] ) ) {
						if ( isset( $session_data[1] ) && $session_data[1] == 'geo-fence-fixed-price' ) {
							$price += (float) $session_data[0];
						} else {
							$price += ( (float) $session_data[0] / 100 ) * $price;
						}
					}
				}
				session_write_close();

//                $price = self::mpcrbm_calculate_price( $post_id, $start_date_time, $minutes_to_day, $price );

				//delete_transient('original_price_based');
				return $price;
			}

			public static function calculate_return_discount( $post_id, $price ) {
				$return_discount = MPCRBM_Global_Function::get_post_info( $post_id, 'mpcrbm_return_discount', 0 );
				// Check if the return discount is a percentage or a fixed amount
				if ( strpos( $return_discount, '%' ) !== false ) {
					// It's a percentage discount
					$percentage             = floatval( trim( $return_discount, '%' ) );
					$return_discount_amount = ( $percentage / 100 ) * $price;
				} else {
					// It's a fixed amount discount
					$return_discount_amount = floatval( $return_discount );
				}

				return $return_discount_amount;
			}

			public static function get_extra_service_price_by_name( $post_id, $service_name, $days = 1 ) {
				$display_extra_services = MPCRBM_Global_Function::get_post_info( $post_id, 'display_mpcrbm_extra_services', 'on' );
				$service_id             = MPCRBM_Global_Function::get_post_info( $post_id, 'mpcrbm_extra_services_id', $post_id );
				$extra_services         = MPCRBM_Global_Function::get_post_info( $service_id, 'mpcrbm_extra_service_infos', [] );
				$price                  = 0;
				if ( $display_extra_services == 'on' && is_array( $extra_services ) && sizeof( $extra_services ) > 0 ) {
					foreach ( $extra_services as $service ) {
						$ex_service_name = array_key_exists( 'service_name', $service ) ? $service['service_name'] : '';
						if ( $ex_service_name == $service_name ) {
							$unit_price = array_key_exists( 'service_price', $service ) ? floatval( $service['service_price'] ) : 0;
							$price_type = array_key_exists( 'service_price_type', $service ) ? $service['service_price_type'] : 'flat';
							if ( $price_type === 'day' ) {
								$unit_price = $unit_price * max( 1, (int) $days );
							}

							return $unit_price;
						}
					}
				}

				return $price;
			}

			public static function get_extra_service_price_type_by_name( $post_id, $service_name ) {
				$service_id     = MPCRBM_Global_Function::get_post_info( $post_id, 'mpcrbm_extra_services_id', $post_id );
				$extra_services = MPCRBM_Global_Function::get_post_info( $service_id, 'mpcrbm_extra_service_infos', [] );
				if ( is_array( $extra_services ) ) {
					foreach ( $extra_services as $service ) {
						$ex_service_name = array_key_exists( 'service_name', $service ) ? $service['service_name'] : '';
						if ( $ex_service_name == $service_name ) {
							return array_key_exists( 'service_price_type', $service ) ? $service['service_price_type'] : 'flat';
						}
					}
				}

				return 'flat';
			}

			/**
			 * Sanitize a location / branch value (an mpcrbm_locations term slug).
			 *
			 * A branch whose name is not Latin (Arabic, Cyrillic, Bengali, Chinese ...)
			 * gets a percent-encoded slug such as "%d9%81%d8%b1%d8%b9-...".
			 * sanitize_text_field() deletes every %xx octet, so those slugs collapsed
			 * to "-": a car saved with such a branch matched no search, and every
			 * non-Latin branch looked like the same branch. This keeps the octets and
			 * otherwise sanitizes exactly like sanitize_text_field(). Pass the value
			 * already unslashed.
			 *
			 * @param mixed $value Raw value.
			 *
			 * @return string
			 */
			public static function sanitize_location( $value ) {
				if ( ! is_scalar( $value ) ) {
					return '';
				}
				$value = preg_replace( '/%([a-f0-9]{2})/i', 'mpcrbmpct$1mpcrbmpct', (string) $value );
				$value = sanitize_text_field( $value );

				return preg_replace( '/mpcrbmpct([a-f0-9]{2})mpcrbmpct/i', '%$1', $value );
			}

			/**
			 * Visitor text that is stored for an order or booking, as plain text.
			 *
			 * sanitize_text_field() keeps "<" followed by a space (PHP's strip_tags()
			 * does not treat it as a tag), and WooCommerce prints order item meta
			 * through wp_kses_post(), which turns "< div" back into a real element.
			 * Angle brackets are never part of an address, distance or duration, so
			 * they are removed.
			 *
			 * @param mixed $value     Raw, already unslashed value.
			 * @param bool  $multiline Keep line breaks (addresses).
			 *
			 * @return string
			 */
			public static function plain_text( $value, $multiline = false ) {
				if ( ! is_scalar( $value ) ) {
					return '';
				}
				$value = $multiline ? sanitize_textarea_field( (string) $value ) : sanitize_text_field( (string) $value );

				return trim( str_replace( array( '<', '>' ), '', $value ) );
			}

			/**
			 * The canonical mpcrbm_locations slug for a posted or stored place, or ''.
			 *
			 * Read straight from the term tables, like get_taxonomy_name_by_slug(): the
			 * taxonomy is not registered on every request that books (front-end checkout).
			 * Older data can hold a term id instead of a slug; that is kept as it is.
			 *
			 * @param mixed $place Location slug (or term id).
			 *
			 * @return string
			 */
			public static function location_slug( $place ) {
				global $wpdb;
				$place = self::sanitize_location( $place );
				if ( '' === $place ) {
					return '';
				}
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
				$slug = $wpdb->get_var(
					$wpdb->prepare(
						"SELECT t.slug FROM {$wpdb->terms} t
						 INNER JOIN {$wpdb->term_taxonomy} tt ON t.term_id = tt.term_id
						 WHERE t.slug = %s AND tt.taxonomy = %s
						 LIMIT 1",
						$place,
						'mpcrbm_locations'
					)
				);
				if ( null !== $slug && '' !== (string) $slug ) {
					return (string) $slug;
				}
				if ( ctype_digit( $place ) ) {
					// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
					$term_id = $wpdb->get_var(
						$wpdb->prepare(
							"SELECT term_id FROM {$wpdb->term_taxonomy} WHERE term_id = %d AND taxonomy = %s LIMIT 1",
							(int) $place,
							'mpcrbm_locations'
						)
					);
					if ( $term_id ) {
						return $place;
					}
				}

				return '';
			}

			/**
			 * The pick-up and return places of a booking request, checked against the shop.
			 *
			 * A place must be an existing branch (mpcrbm_locations term) that this car
			 * serves, by the same rule the search uses to list the car
			 * (mpcrbm_check_operation_area_seach_form()). With "Booking Car Without
			 * Location" the form carries no place, so none is kept.
			 *
			 * @param int   $car_id      Car id.
			 * @param mixed $start_place Posted pick-up place.
			 * @param mixed $end_place   Posted return place.
			 *
			 * @return array|WP_Error array( 'start' => slug, 'end' => slug ), '' for no place.
			 */
			public static function validate_booking_locations( $car_id, $start_place, $end_place ) {
				if ( 'yes' === MPCRBM_Global_Function::get_settings( 'mpcrbm_general_settings', 'booking_with_out_location' ) ) {
					return array( 'start' => '', 'end' => '' );
				}
				$raw   = array( 'start' => self::sanitize_location( $start_place ), 'end' => self::sanitize_location( $end_place ) );
				$valid = array();
				foreach ( $raw as $key => $place ) {
					$valid[ $key ] = self::location_slug( $place );
					if ( '' !== $place && '' === $valid[ $key ] ) {
						return new WP_Error( 'mpcrbm_location', __( 'Please choose a pick-up and return location from the list.', 'car-rental-manager' ) );
					}
				}
				if ( '' !== $valid['start'] || '' !== $valid['end'] ) {
					$area_end = '' !== $valid['end'] ? $valid['end'] : $valid['start'];
					if ( ! self::mpcrbm_check_operation_area_seach_form( absint( $car_id ), $valid['start'], $area_end ) ) {
						return new WP_Error( 'mpcrbm_location', __( 'This vehicle is not available at the selected location. Please choose another location or vehicle.', 'car-rental-manager' ) );
					}
				}

				return $valid;
			}

			/**
			 * Escape text for HTML output while neutralising WordPress shortcode brackets.
			 *
			 * esc_html() leaves `[` and `]` intact, so user-supplied values printed inside
			 * markup that may pass through `do_shortcode()` (such as `the_content` filters)
			 * could otherwise be executed as shortcodes. Encoding the brackets after
			 * esc_html() preserves their visible glyphs without double-encoding `&`.
			 *
			 * @param mixed $value Raw text.
			 *
			 * @return string
			 */
			public static function esc_html_no_shortcodes( $value ): string {
				if ( ! is_scalar( $value ) ) {
					return '';
				}

				return str_replace( array( '[', ']' ), array( '&#91;', '&#93;' ), esc_html( (string) $value ) );
			}

			/**
			 * Escape text for an HTML attribute while neutralising WordPress shortcode brackets.
			 *
			 * @param mixed $value Raw attribute value.
			 *
			 * @return string
			 */
			public static function esc_attr_no_shortcodes( $value ): string {
				if ( ! is_scalar( $value ) ) {
					return '';
				}

				return str_replace( array( '[', ']' ), array( '&#91;', '&#93;' ), esc_attr( (string) $value ) );
			}

			/**
			 * Neutralise WordPress shortcode syntax inside rendered HTML without corrupting
			 * script/style blocks or empty array input suffixes such as `name="qty[]"`.
			 *
			 * @param string $html Rendered HTML fragment.
			 *
			 * @return string
			 */
			public static function neutralize_shortcodes_in_html( $html ): string {
				if ( ! is_string( $html ) || '' === $html || false === strpos( $html, '[' ) ) {
					return (string) $html;
				}

				if ( ! function_exists( 'wp_html_split' ) ) {
					return preg_replace( '/\[(?!\])|(?<!\[)\]/', '', $html );
				}

				$parts      = wp_html_split( $html );
				$in_raw_tag = '';

				foreach ( $parts as $index => $part ) {
					if ( 0 === $index % 2 ) {
						// Text node outside HTML tags.
						if ( '' === $in_raw_tag ) {
							$parts[ $index ] = str_replace( array( '[', ']' ), array( '&#91;', '&#93;' ), $part );
						}
						continue;
					}

					// HTML tag / comment node.
					if ( 0 === strpos( $part, '<!--' ) ) {
						continue;
					}

					if ( preg_match( '/^<\s*\/(script|style)\b/i', $part, $close_match ) ) {
						if ( strtolower( $close_match[1] ) === $in_raw_tag ) {
							$in_raw_tag = '';
						}
						continue;
					}

					if ( preg_match( '/^<\s*(script|style)\b/i', $part, $open_match ) ) {
						if ( ! preg_match( '/\/\s*>$/', $part ) ) {
							$in_raw_tag = strtolower( $open_match[1] );
						}
						continue;
					}

					if ( '' === $in_raw_tag && false !== strpos( $part, '[' ) ) {
						// Encode brackets in tag attributes while leaving empty `[]` suffixes intact.
						$parts[ $index ] = preg_replace_callback(
							'/\[(?!\])|(?<!\[)\]/',
							static function ( $match ) {
								return '[' === $match[0] ? '&#91;' : '&#93;';
							},
							$part
						);
					}
				}

				return implode( '', $parts );
			}

			/**
			 * Parse a requested car quantity (mpcrbm_car_quantity).
			 *
			 * The quantity multiplies the server-computed rental price, so it must be a
			 * whole number of at least 1. sanitize_text_field() alone let a fractional
			 * value such as "0.001" through, which cut the booking total to a fraction
			 * of the price or to 0.00.
			 *
			 * A missing or empty value means one car: the single-car page sends no
			 * quantity when the car has a stock of 1. Anything else that is not a
			 * whole number of at least 1 (fractions, zero, negatives, exponents, text,
			 * arrays) returns 0, so callers can reject the request or clamp it with
			 * max( 1, ... ).
			 *
			 * @param mixed $value Raw value, slashed or not.
			 *
			 * @return int Requested quantity, or 0 when the value is invalid.
			 */
			public static function parse_car_quantity( $value ) {
				if ( null === $value ) {
					return 1;
				}
				if ( ! is_scalar( $value ) || is_bool( $value ) ) {
					return 0;
				}
				$value = trim( (string) $value );
				if ( '' === $value ) {
					return 1;
				}
				if ( ! ctype_digit( $value ) ) {
					return 0;
				}
				$quantity = (int) $value;
				// (int) saturates at PHP_INT_MAX: the round trip rejects a value that overflowed.

				return $quantity >= 1 && (string) $quantity === ltrim( $value, '0' ) ? $quantity : 0;
			}

			/**
			 * Pickup and return of a booking request as a period.
			 *
			 * Both dates must parse, and the return date may not be before the pickup
			 * date: a reversed or missing return was priced on the absolute gap (or on
			 * the gap to "now"), stored as a booking that no availability query ever
			 * matches, and so never held the car. A return at or before the pickup
			 * clock time on the same day counts as one day, the same minimum the price
			 * uses (get_days_from_start_end_date()).
			 *
			 * @param mixed $pickup           Pickup date/time, e.g. "2027-03-10 10:00".
			 * @param mixed $return_date_time Return date/time, e.g. "2027-03-20 10:00".
			 *
			 * @return array{start: DateTimeImmutable, end: DateTimeImmutable}|WP_Error
			 */
			public static function parse_booking_period( $pickup, $return_date_time ) {
				$pickup = is_scalar( $pickup ) ? trim( (string) $pickup ) : '';
				$return = is_scalar( $return_date_time ) ? trim( (string) $return_date_time ) : '';
				$tz     = wp_timezone();
				// date_create( '' ) means "now", so empty values must be refused first.
				$start = '' !== $pickup ? date_create_immutable( $pickup, $tz ) : false;
				$end   = '' !== $return ? date_create_immutable( $return, $tz ) : false;
				if ( ! $start || ! $end ) {
					return new WP_Error( 'mpcrbm_dates', __( 'Please choose valid pickup and return dates.', 'car-rental-manager' ) );
				}
				if ( $end->format( 'Y-m-d' ) < $start->format( 'Y-m-d' ) ) {
					return new WP_Error( 'mpcrbm_dates', __( 'The return date must be on or after the pickup date.', 'car-rental-manager' ) );
				}
				if ( $end <= $start ) {
					$end = $start->modify( '+1 day' );
				}

				return array( 'start' => $start, 'end' => $end );
			}

			/**
			 * The rental period of a booking form request (mpcrbm_date,
			 * mpcrbm_return_date, mpcrbm_return_time), with the return time read the
			 * way the cart reads it. Pass sanitized, unslashed values.
			 *
			 * @return array{start: DateTimeImmutable, end: DateTimeImmutable}|WP_Error
			 */
			public static function get_request_rental_period( $pickup, $return_date, $return_time ) {
				$return_date = is_scalar( $return_date ) ? trim( (string) $return_date ) : '';
				$return_time = is_scalar( $return_time ) ? trim( (string) $return_time ) : '';
				$timestamp   = '' !== $return_date ? strtotime( $return_date ) : false;
				if ( false === $timestamp ) {
					return new WP_Error( 'mpcrbm_dates', __( 'Please choose valid pickup and return dates.', 'car-rental-manager' ) );
				}
				$return_date_time = gmdate( 'Y-m-d', $timestamp );
				if ( '' !== $return_time ) {
					$return_date_time .= ' ' . self::decimal_time_to_hi( $return_time );
				}

				return self::parse_booking_period( $pickup, $return_date_time );
			}

			/**
			 * How many units of a car are free for the WHOLE period start -> end.
			 *
			 * Counts every booking that overlaps the period (cancelled / refunded /
			 * failed ones don't count) and takes the PEAK number of vehicles out at the
			 * same time, so two short bookings that never overlap each other don't
			 * over-block. Shared by the admin Add Booking screen and the customer
			 * booking checks.
			 *
			 * @return int
			 */
			public static function get_available_stock_for_period( $car_id, DateTimeInterface $start, DateTimeInterface $end ) {
				$stock = (int) MPCRBM_Global_Function::get_post_info( $car_id, 'mpcrbm_car_stock', 1 );
				if ( $stock <= 0 ) {
					return 0;
				}

				$ids = get_posts( array(
					'post_type'      => 'mpcrbm_booking',
					'post_status'    => 'publish',
					'posts_per_page' => -1,
					'fields'         => 'ids',
					// phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query
					'meta_query'     => array(
						'relation' => 'AND',
						array( 'key' => 'mpcrbm_id', 'value' => $car_id, 'compare' => '=', 'type' => 'NUMERIC' ),
						array( 'key' => 'mpcrbm_date', 'value' => $end->format( 'Y-m-d H:i:s' ), 'compare' => '<', 'type' => 'DATETIME' ),
						array( 'key' => 'return_date_time', 'value' => $start->format( 'Y-m-d H:i:s' ), 'compare' => '>', 'type' => 'DATETIME' ),
						array( 'key' => 'mpcrbm_order_status', 'value' => array( 'cancelled', 'refunded', 'failed' ), 'compare' => 'NOT IN' ),
					),
				) );

				$tz     = wp_timezone();
				$events = array();
				foreach ( $ids as $bid ) {
					$bs = date_create( (string) get_post_meta( $bid, 'mpcrbm_date', true ), $tz );
					$be = date_create( (string) get_post_meta( $bid, 'return_date_time', true ), $tz );
					if ( ! $bs || ! $be ) {
						continue;
					}
					$qty = max( 1, (int) get_post_meta( $bid, 'mpcrbm_car_quantity', true ) );
					// Clip to the requested window.
					$s = max( $bs->getTimestamp(), $start->getTimestamp() );
					$e = min( $be->getTimestamp(), $end->getTimestamp() );
					if ( $e <= $s ) {
						continue;
					}
					$events[] = array( $s, $qty );
					$events[] = array( $e, -$qty );
				}
				// Ends sort before starts at the same instant (back-to-back bookings don't clash).
				usort( $events, static function ( $a, $b ) {
					return $a[0] === $b[0] ? $a[1] <=> $b[1] : $a[0] <=> $b[0];
				} );
				$cur  = 0;
				$peak = 0;
				foreach ( $events as $ev ) {
					$cur += $ev[1];
					$peak = max( $peak, $cur );
				}

				return max( 0, $stock - $peak );
			}

			/**
			 * Cars still free for a customer booking: the whole-period count, and never
			 * more than the pickup-day count the booking form already uses for its
			 * "fully booked" message.
			 *
			 * @return int
			 */
			public static function get_available_car_stock( $car_id, DateTimeInterface $start, DateTimeInterface $end ) {
				$available = self::get_available_stock_for_period( $car_id, $start, $end );
				if ( class_exists( 'MPCRBM_Frontend' ) ) {
					$available = min( $available, (int) MPCRBM_Frontend::mpcrbm_get_available_stock_by_date( $car_id, $start->format( 'Y-m-d H:i' ) ) );
				}

				return $available;
			}

			public static function get_all_start_location( $post_id = '' ) {
				$all_location = [];
				if ( $post_id && $post_id > 0 ) {
					$manual_prices         = MPCRBM_Global_Function::get_post_info( $post_id, 'mpcrbm_manual_price_info', [] );
					$terms_location_prices = MPCRBM_Global_Function::get_post_info( $post_id, 'mpcrbm_terms_start_location', [] );
					if ( sizeof( $manual_prices ) > 0 ) {
						foreach ( $manual_prices as $manual_price ) {
							$start_location = array_key_exists( 'start_location', $manual_price ) ? $manual_price['start_location'] : '';
							if ( $start_location ) {
								$all_location[] = $start_location;
							}
						}
					}
				} else {
					$all_posts = MPCRBM_Query::query_transport_list( 'manual' );
					if ( $all_posts->found_posts > 0 ) {
						$posts = $all_posts->posts;
						foreach ( $posts as $post ) {
							$post_id               = $post->ID;
							$manual_prices         = MPCRBM_Global_Function::get_post_info( $post_id, 'mpcrbm_manual_price_info', [] );
							$terms_location_prices = MPCRBM_Global_Function::get_post_info( $post_id, 'mpcrbm_terms_price_info', [] );
							if ( sizeof( $manual_prices ) > 0 ) {
								foreach ( $manual_prices as $manual_price ) {
									$start_location = array_key_exists( 'start_location', $manual_price ) ? $manual_price['start_location'] : '';
									if ( $start_location ) {
										$all_location[] = $start_location;
									}
								}
							}
							if ( sizeof( $terms_location_prices ) > 0 ) {
								foreach ( $terms_location_prices as $terms_location_price ) {
									$start_location = array_key_exists( 'start_location', $terms_location_price ) ? $terms_location_price['start_location'] : '';
									if ( $start_location ) {
										$all_location[] = $start_location;
									}
								}
							}
						}
					}
				}

				return array_unique( $all_location );
			}

			public static function get_end_location( $start_place, $post_id = '' ) {
				$all_location = [];
				if ( $post_id && $post_id > 0 ) {
					$manual_prices = MPCRBM_Global_Function::get_post_info( $post_id, 'mpcrbm_manual_price_info', [] );
					if ( sizeof( $manual_prices ) > 0 ) {
						foreach ( $manual_prices as $manual_price ) {
							$start_location = array_key_exists( 'start_location', $manual_price ) ? $manual_price['start_location'] : '';
							$end_location   = array_key_exists( 'end_location', $manual_price ) ? $manual_price['end_location'] : '';
							if ( $start_location && $end_location && $start_location == $start_place ) {
								$all_location[] = $end_location;
							}
						}
					}
				} else {
					$all_posts = MPCRBM_Query::query_transport_list( 'manual' );
					if ( $all_posts->found_posts > 0 ) {
						$posts = $all_posts->posts;
						foreach ( $posts as $post ) {
							$post_id               = $post->ID;
							$manual_prices         = MPCRBM_Global_Function::get_post_info( $post_id, 'mpcrbm_manual_price_info', [] );
							$terms_location_prices = MPCRBM_Global_Function::get_post_info( $post_id, 'mpcrbm_terms_price_info', [] );
							if ( sizeof( $manual_prices ) > 0 ) {
								foreach ( $manual_prices as $manual_price ) {
									$start_location = array_key_exists( 'start_location', $manual_price ) ? $manual_price['start_location'] : '';
									$end_location   = array_key_exists( 'end_location', $manual_price ) ? $manual_price['end_location'] : '';
									if ( $start_location && $end_location && $start_location == $start_place ) {
										$all_location[] = $end_location;
									}
								}
							}
							if ( sizeof( $terms_location_prices ) > 0 ) {
								foreach ( $terms_location_prices as $terms_location_price ) {
									$start_location = array_key_exists( 'start_location', $terms_location_price ) ? $terms_location_price['start_location'] : '';
									$end_location   = array_key_exists( 'end_location', $terms_location_price ) ? $terms_location_price['end_location'] : '';
									if ( $start_location && $end_location && $start_location == $start_place ) {
										$all_location[] = $end_location;
									}
								}
							}
						}
					}
				}

				return array_unique( $all_location );
			}

            /**
             * Calculate rental price per day according to priority rules
             *
             * @param int $post_id
             * @param string $start_date YYYY-MM-DD
             * @param int $days Number of rental days
             * @return float Final daily price
             */
            public static function  mpcrbm_calculate_price( $post_id, $start_date, $days, $price ) {

                $base_price = MPCRBM_Global_Function::get_post_info( $post_id, 'mpcrbm_day_price', 0 );
                $daywise    = (array) get_post_meta($post_id, 'mpcrbm_daywise_pricing', true);
                $tiered     = (array) get_post_meta($post_id, 'mpcrbm_tiered_discounts', true);
                $seasonal   = (array) get_post_meta($post_id, 'mpcrbm_seasonal_pricing', true);

                $enable_seasonal    = (int)get_post_meta( $post_id, 'mpcrbm_enable_seasonal_discount', true );
                $enable_day_wise    = (int)get_post_meta( $post_id, 'mpcrbm_enable_day_wise_discount', true );
                $enable_tired       =  (int)get_post_meta( $post_id, 'mpcrbm_enable_tired_discount', true );

                $start_timestamp = strtotime($start_date);
                $day_prices      = array(); // Day-wise rate of each rental day, when that rule is on.

                if ( $enable_day_wise === 1 && is_array( $daywise )  && !empty( $daywise ) ) {
                    $total_price = 0;
                    $current_timestamp = $start_timestamp;

                    for ( $i = 0; $i < (int)$days; $i++ ) {
                        $day_of_week = strtolower(gmdate('D', $current_timestamp));
                        if (isset($daywise[$day_of_week]) && $daywise[$day_of_week] > 0) {
                            $day_price = (float) $daywise[$day_of_week];
                        } else {
                            $day_price = (float) $base_price;
                        }

                        $total_price += $day_price;
                        $day_prices[] = $day_price;
                        $current_timestamp = strtotime('+1 day', $current_timestamp);
                    }

                    $price = $total_price;

                }

                // 1. Seasonal Pricing: every rental day gets the season that day falls in, so a
                // stay running from one season into the next is charged at both rates.
                $rental_start = date_create_immutable( (string) $start_date );
                if ( $enable_seasonal === 1 && $rental_start && (int) $days > 0 && isset( $seasonal[0] ) && is_array( $seasonal[0] ) && !empty($seasonal[0])) {
                    $average_day_price = $price / (int) $days;
                    $adjustment        = 0;
                    // No season can match after the last end date, so a very long period stops there.
                    $season_ends = array_filter( array_map( 'strtotime', array_map( 'strval', array_column( $seasonal, 'end' ) ) ) );
                    $last_day    = $season_ends ? gmdate( 'Y-m-d', max( $season_ends ) + DAY_IN_SECONDS ) : '';

                    for ( $i = 0; $i < (int) $days; $i++ ) {
                        $rental_day = $rental_start->modify( '+' . $i . ' days' )->format( 'Y-m-d' );
                        if ( $rental_day > $last_day ) {
                            break;
                        }
                        $season = self::get_season_for_date( $seasonal, $rental_day );
                        if ( $season ) {
                            $adjustment += self::get_season_day_adjustment( $season, $day_prices[ $i ] ?? $average_day_price );
                        }
                    }

                    $price += $adjustment;
                }

                if (
                    $enable_tired === 1 &&
                    is_array($tiered) &&
                    !empty($tiered) &&
                    isset($tiered[0]) &&
                    is_array($tiered[0]) &&
                    (int)$days > 0
                ) {
                    foreach ( $tiered as $t ) {
                        $min  = isset($t['min']) ? (int)$t['min'] : 0;
                        $max  = isset($t['max']) ? (int)$t['max'] : PHP_INT_MAX;
                        $type = isset($t['type']) ? $t['type'] : 'percent';
                        if ( $days >= $min && $days <= $max ) {

                            if ( $type === 'percent' && isset($t['percent']) ) {
                                $discount = (float)$t['percent'];
                                $price = $price - ( $price * ($discount / 100) );
                            }
                            elseif ( $type === 'fixed_discount' && isset($t['fixed_discount']) ) {
                                $price = $price - (float)$t['fixed_discount'];
                            }
                            elseif ( $type === 'fixed_price' && isset($t['fixed_price']) ) {
                                $price = (float)$t['fixed_price'];
                            }
                            elseif ( $type === 'day_price' && isset($t['day_price']) ) {
                                $price = (float)$t['day_price'] * $days;
                            }
                            if ( $price < 0 ) {
                                $price = 0;
                            }

                            break;
                        }
                    }
                }

                return round( $price, 2 );
            }


            /**
             * First seasonal rule covering a calendar day. Start and end dates are both
             * inclusive for the whole day: comparing timestamps instead made the end date
             * stop at 00:00, so a pick-up at any later hour that day missed its season.
             *
             * @param array  $seasons Saved mpcrbm_seasonal_pricing rows.
             * @param string $date    Calendar day, "Y-m-d".
             * @return array|null
             */
            public static function get_season_for_date( $seasons, $date ) {
                foreach ( (array) $seasons as $season ) {
                    if ( ! is_array( $season ) || empty( $season['start'] ) || empty( $season['end'] ) ) {
                        continue;
                    }
                    $start = date_create_immutable( (string) $season['start'] );
                    $end   = date_create_immutable( (string) $season['end'] );
                    if ( $start && $end && $date >= $start->format( 'Y-m-d' ) && $date <= $end->format( 'Y-m-d' ) ) {
                        return $season;
                    }
                }

                return null;
            }

            /**
             * How much a seasonal rule adds to (or, when negative, takes off) one rental day.
             *
             * @param array $season    Seasonal rule row.
             * @param float $day_price Price of that day before the rule.
             * @return float
             */
            public static function get_season_day_adjustment( $season, $day_price ) {
                $value = (float) ( $season['value'] ?? 0 );
                switch ( $season['type'] ?? '' ) {
                    case 'percentage_increase':
                        return $day_price * ( $value / 100 );
                    case 'percentage_decrease':
                        return - $day_price * ( $value / 100 );
                    case 'fixed_increase':
                        return $value;
                    case 'fixed_decrease':
                        return - $value;
                }

                return 0;
            }

            public static function display_pricing_rules( $post_id ) {

                $is_discount = false;

                $base_price = (float) MPCRBM_Global_Function::get_post_info(
                    $post_id,
                    'mpcrbm_day_price',
                    0
                );

                $enable_seasonal = (int) get_post_meta( $post_id, 'mpcrbm_enable_seasonal_discount', true );
                $enable_day_wise = (int) get_post_meta( $post_id, 'mpcrbm_enable_day_wise_discount', true );
                $enable_tired    = (int) get_post_meta( $post_id, 'mpcrbm_enable_tired_discount', true );

                $seasonal = (array) get_post_meta( $post_id, 'mpcrbm_seasonal_pricing', true );
                $day_wise = (array) get_post_meta( $post_id, 'mpcrbm_daywise_pricing', true );
                $tiered   = (array) get_post_meta( $post_id, 'mpcrbm_tiered_discounts', true );

                ob_start();
                ?>
                <div class="mpcrbm_display_pricing_rules">

                    <?php
                    // Sections below are printed in the exact order
                    // mpcrbm_calculate_price() applies them — base ➜ day-wise ➜
                    // seasonal ➜ tiered — and numbered as the customer reads them, so
                    // the tooltip explains not just WHICH rules exist but which one
                    // wins when several are switched on. Keep the two in sync.
                    $step = 1;
                    ?>
                    <h4><span class="mpcrbm_rule_step"><?php echo esc_html( $step ); ?></span> <?php esc_attr_e( 'Base Price', 'car-rental-manager' );?></h4>
                    <p><?php esc_attr_e( 'Base price starts from', 'car-rental-manager' );?> <strong><?php echo wp_kses_post( MPCRBM_Global_Function::format_price( $base_price ) ); ?></strong> <?php esc_attr_e( 'per day.', 'car-rental-manager' );?></p>

                    <?php if ( $enable_day_wise && ! empty( $day_wise ) ) :
                        $is_discount = true;
                        $step ++;
                        ?>
                        <h4><span class="mpcrbm_rule_step"><?php echo esc_html( $step ); ?></span> <?php esc_attr_e( 'Day-wise Pricing', 'car-rental-manager' );?></h4>
                        <p class="mpcrbm_rule_hint"><?php esc_attr_e( 'Each date of your rental is charged at its own weekday rate instead of the base price.', 'car-rental-manager' );?></p>
                        <ul>
                            <?php
                            foreach ( $day_wise as $day => $day_price ) :

//                                $diff = $day_price - $base_price;

                                if ( $day_price > 0 ) {
                                    $label =  MPCRBM_Global_Function::format_price( abs( $day_price ) );
                                    $class = 'increase';
                                } else {
                                    $label = 'Same as base price';
                                    $class = 'same';
                                }
                                ?>
                                <li>
                                    <span><?php echo esc_attr( ucfirst( $day ) ); ?></span>
                                    <span class="<?php echo esc_attr( $class ); ?>">
                                        <?php echo wp_kses_post( $label ); ?>
                                    </span>
                                </li>
                            <?php endforeach; ?>
                        </ul>
                    <?php endif; ?>

                    <?php if ( $enable_seasonal && ! empty( $seasonal ) ) :
                        $is_discount = true;
                        $step ++;
                        ?>
                        <h4><span class="mpcrbm_rule_step"><?php echo esc_html( $step ); ?></span> <?php esc_attr_e( 'Seasonal Pricing', 'car-rental-manager' );?></h4>
                        <p class="mpcrbm_rule_hint"><?php esc_attr_e( 'Applied to each rental day that falls in the season. If seasons overlap, the first one is used.', 'car-rental-manager' );?></p>
                        <ul>
                            <?php foreach ( $seasonal as $rule ) : ?>
                                <li>
                                    <strong>
                                        <?php echo esc_html( ucfirst( sanitize_text_field( $rule['name'] ?? '' ) ) ); ?>
                                    </strong>
                                    (
                                    <?php
                                    $start = sanitize_text_field( $rule['start'] ?? '' );
                                    $end   = sanitize_text_field( $rule['end'] ?? '' );

                                    echo esc_html( $start ) . ' to ' . esc_html( $end );
                                    ?>
                                    ):
                                    <?php
                                    $type  = sanitize_text_field( $rule['type'] ?? '' );
                                    $value = isset( $rule['value'] ) ? floatval( $rule['value'] ) : 0;

                                    if ( 'percentage_increase' === $type ) {
                                        echo esc_html( '+' . abs( $value ) . '% increase' );

                                    } elseif ( 'percentage_decrease' === $type ) {
                                        echo esc_html( '-' . abs( $value ) . '% discount' );

                                    } elseif ( 'fixed_increase' === $type ) {
                                        echo wp_kses_post( '+' . MPCRBM_Global_Function::format_price( abs( $value ) ) . ' increase' );

                                    } elseif ( 'fixed_decrease' === $type ) {
                                        echo wp_kses_post( '-' . MPCRBM_Global_Function::format_price( abs( $value ) ) . ' discount' );
                                    }
                                    ?>
                                </li>
                            <?php endforeach; ?>
                        </ul>
                    <?php endif; ?>

                    <?php if ( $enable_tired && ! empty( $tiered ) ) :

                        $is_discount = true;
                        $step ++;
                        ?>
                        <h4><span class="mpcrbm_rule_step"><?php echo esc_html( $step ); ?></span> <?php esc_attr_e( 'Tiered Pricing', 'car-rental-manager' );?></h4>
                        <p class="mpcrbm_rule_hint"><?php esc_attr_e( 'Applied last, based on how many days you book. The first matching range is used.', 'car-rental-manager' );?></p>
                        <ul>
                            <?php
                            if( is_array( $tiered ) && !empty( $tiered ) && isset( $tiered[0] ) && !empty( $tiered[0] ) ){
                            foreach ( $tiered as $rule ) :
                                ?>
                                <li>
                                    <?php esc_html_e( 'For', 'car-rental-manager' ); ?>

                                    <strong>
                                        <?php echo esc_html( $rule['min'] ); ?> –
                                        <?php echo esc_html( $rule['max'] ); ?>
                                    </strong>
                                    <?php esc_html_e( 'days:', 'car-rental-manager' ); ?>

                                    <?php

                                    if( !isset( $rule['type'] ) ){
                                        $rule['type'] ='percent';
                                    }
                                    $type = isset( $rule['type'] ) ? sanitize_text_field( $rule['type'] ) : '';

                                    if ( 'percent' === $type && isset( $rule['percent'] ) ) {

                                        $percent = floatval( $rule['percent'] );
                                        echo esc_html( abs( $percent ) . '% ' . __( 'discount', 'car-rental-manager' ) );

                                    } elseif ( 'fixed_discount' === $type && isset( $rule['fixed_discount'] ) ) {

                                        $fixed_discount = floatval( $rule['fixed_discount'] );
                                        echo esc_html__( 'Fixed Discount:', 'car-rental-manager' ) . ' ' . wp_kses_post( MPCRBM_Global_Function::format_price( abs( $fixed_discount ) ) );

                                    } elseif ( 'fixed_price' === $type && isset( $rule['fixed_price'] ) ) {

                                        $fixed_price = floatval( $rule['fixed_price'] );
                                        echo esc_html__( 'Fixed Total Price:', 'car-rental-manager' ) . ' ' . wp_kses_post( MPCRBM_Global_Function::format_price( abs( $fixed_price ) ) );

                                    } elseif ( 'day_price' === $type && isset( $rule['day_price'] ) ) {

                                        $day_price = floatval( $rule['day_price'] );
                                        echo esc_html__( 'Price Per Day:', 'car-rental-manager' ) . ' ' . wp_kses_post( MPCRBM_Global_Function::format_price( abs( $day_price ) ) );

                                    }
                                    ?>
                                </li>
                            <?php endforeach; }?>
                        </ul>
                    <?php endif; ?>

                    <?php if ( $step > 1 ) : ?>
                        <p class="mpcrbm_rule_order_note">
                            <?php esc_attr_e( 'These steps run in order — each one works on the result of the step above it. Your final price depends on the dates you pick.', 'car-rental-manager' );?>
                        </p>
                    <?php endif; ?>

                </div>
                <?php

                $pricing_rules = ob_get_clean();

                return array(
                    'is_discount' => $is_discount,
                    'pricing_rules' => $pricing_rules,
                    'base_price' => $base_price,
                );

            }



            public static function get_seasonal_rate( $post_id, $price_per_day, $start_date, $enable_seasonal,  ){
                $seasonal   = (array) get_post_meta($post_id, 'mpcrbm_seasonal_pricing', true);
                $seasonal_price_per_day = $price_per_day;
                $name = '';
                if ( $enable_seasonal === 1 && !empty($seasonal) && is_array( $seasonal[0] ) && !empty( $seasonal[0] ) ) {
                    $rental_start = date_create_immutable( (string) $start_date );
                    foreach ( $seasonal as $s ) {
                        $name = isset( $s['name'] ) ? $s['name'] : '';
                        if ( $rental_start && self::get_season_for_date( array( $s ), $rental_start->format( 'Y-m-d' ) ) ) {
                            switch ($s['type']) {
                                case 'percentage_increase':
                                    $seasonal_price_per_day += $price_per_day * ($s['value'] / 100);
                                    break;
                                case 'percentage_decrease':
                                    $seasonal_price_per_day -= $price_per_day * ($s['value'] / 100);
                                    break;
                                case 'fixed_increase':
                                    $seasonal_price_per_day =  $price_per_day + $s['value'];
                                    break;
                                case 'fixed_decrease':
                                    $seasonal_price_per_day =  $price_per_day - $s['value'];
                                    break;
                            }
                            break;
                        }
                    }
                }

                return array(
                    'name' => $name,
                    'seasonal_price_per_day' => $seasonal_price_per_day,
                );
            }

            /**
             * Get multi-location pricing for a specific pickup/dropoff combination
             *
             * @param int $post_id
             * @param string $pickup_location
             * @param string $dropoff_location
             * @return array
             */
            /**
             * Get multi-location transfer fee for a specific pickup/dropoff combination
             * No longer returns daily_price - uses base pricing from main settings
             *
             * @param int $post_id
             * @param string $pickup_location
             * @param string $dropoff_location
             * @return float Transfer fee only
             */
            public static function get_multi_location_price( $post_id, $pickup_location, $dropoff_location ) {
                $multi_location_enabled = get_post_meta( $post_id, 'mpcrbm_multi_location_enabled', true );
                
                if ( ! $multi_location_enabled ) {
                    return 0; // No transfer fee for non-multi-location vehicles
                }
                
                $location_prices = get_post_meta( $post_id, 'mpcrbm_location_prices', true );
                
                if ( ! empty( $location_prices ) && is_array( $location_prices ) ) {
                    foreach ( $location_prices as $price_data ) {
                        if ( $price_data['pickup_location'] === $pickup_location && 
                             $price_data['dropoff_location'] === $dropoff_location ) {
                            return floatval( $price_data['transfer_fee'] );
                        }
                    }
                }
                
                // Return 0 if no specific location transfer fee found
                return 0;
            }

            /**
             * Get all available pickup locations for a vehicle
             *
             * @param int $post_id
             * @return array
             */
            public static function get_vehicle_pickup_locations( $post_id ) {
                $pickup_locations = array();

                // Branch assignment: effective branch is always a valid pickup location.
                // Applies when branch management is enabled OR when branch meta is set
                // (e.g. car transferred via Branch Manager without explicit enable toggle).
                $branch_enabled   = get_post_meta( $post_id, 'mpcrbm_branch_enabled', true );
                $current_branch   = get_post_meta( $post_id, 'mpcrbm_current_branch', true );
                $home_branch      = get_post_meta( $post_id, 'mpcrbm_home_branch', true );
                $effective_branch = ! empty( $current_branch ) ? $current_branch : $home_branch;

                if ( ( $branch_enabled === '1' || ! empty( $effective_branch ) ) && ! empty( $effective_branch ) ) {
                    $pickup_locations[] = $effective_branch;
                }

                $multi_location_enabled = get_post_meta( $post_id, 'mpcrbm_multi_location_enabled', true );

                if ( ! $multi_location_enabled ) {
                    return array_unique( array_merge( $pickup_locations, self::get_all_start_location( $post_id ) ) );
                }

                $location_prices = get_post_meta( $post_id, 'mpcrbm_location_prices', true );

                if ( ! empty( $location_prices ) && is_array( $location_prices ) ) {
                    foreach ( $location_prices as $price_data ) {
                        if ( ! empty( $price_data['pickup_location'] ) ) {
                            $pickup_locations[] = $price_data['pickup_location'];
                        }
                    }
                }

                return array_unique( $pickup_locations );
            }

            /**
             * Get only the effective branch location for a vehicle, or empty string if none.
             *
             * @param int $post_id
             * @return array Branch slug, or '' if no branch is assigned/enabled.
             */
            public static function get_vehicle_branch_location( $post_id ) {
                $pickup_locations = array();
                $branch_enabled   = get_post_meta( $post_id, 'mpcrbm_branch_enabled', true );
                $current_branch   = get_post_meta( $post_id, 'mpcrbm_current_branch', true );
                $home_branch      = get_post_meta( $post_id, 'mpcrbm_home_branch', true );
                $effective_branch = ! empty( $current_branch ) ? $current_branch : $home_branch;

                if ( ( $branch_enabled === '1' || ! empty( $effective_branch ) ) && ! empty( $effective_branch ) ) {
                    $pickup_locations[] = $effective_branch;
                }

                return $pickup_locations;
            }

            /**
             * Get available dropoff locations for a specific pickup location
             *
             * @param int $post_id
             * @param string $pickup_location
             * @return array
             */
            public static function get_vehicle_dropoff_locations( $post_id, $pickup_location ) {
                $multi_location_enabled = get_post_meta( $post_id, 'mpcrbm_multi_location_enabled', true );
                
                if ( ! $multi_location_enabled ) {
                    // Return default locations from existing system
                    return self::get_end_location( $pickup_location, $post_id );
                }
                
                $location_prices = get_post_meta( $post_id, 'mpcrbm_location_prices', true );
                $dropoff_locations = array();
                
                if ( ! empty( $location_prices ) && is_array( $location_prices ) ) {
                    foreach ( $location_prices as $price_data ) {
                        if ( $price_data['pickup_location'] === $pickup_location && 
                             ! empty( $price_data['dropoff_location'] ) ) {
                            $dropoff_locations[] = $price_data['dropoff_location'];
                        }
                    }
                }
                
                return array_unique( $dropoff_locations );
            }

            public static function get_days_from_start_end_date( $start_date_time, $return_date_time ){
                $startDate = new DateTime( $start_date_time );
                $returnDate = new DateTime( $return_date_time );
                $interval = $startDate->diff( $returnDate );
                $minutes = ( $interval->days * 24 * 60 ) + ( $interval->h * 60 ) + $interval->i;
                // Always at least one day — see the same guard in get_price(): identical
                // pick-up/return clock times (same-day booking, or any booking made with the
                // time pickers hidden) otherwise yield 0 days and a free rental.
                $days = max( 1, ceil( $minutes / 1440 ) );

                return $days;
            }

            /**
             * Calculate price with multi-location support
             * Uses base pricing from main settings + tiered + seasonal + day pricing + transfer fee
             *
             * @param int $post_id
             * @param string $pickup_location
             * @param string $dropoff_location
             * @param string $start_date_time
             * @param string $return_date_time
             * @return float
             */
            public static function calculate_multi_location_price( $post_id, $pickup_location, $dropoff_location, $start_date_time, $return_date_time ) {

                $days = self::get_days_from_start_end_date( $start_date_time, $return_date_time );
                
                // Get base daily price from main pricing settings
                $base_daily_price = MPCRBM_Global_Function::get_post_info( $post_id, 'mpcrbm_day_price', 0 );
                $base_price = floatval( $base_daily_price ) * $days;
                
                // Apply tiered pricing, seasonal pricing, and day-wise pricing
                $calculated_price = self::mpcrbm_calculate_price( $post_id, $start_date_time, $days, $base_price );
                
                // Add transfer fee if pickup and dropoff are different
                $transfer_fee = 0;
                if ( $pickup_location !== $dropoff_location ) {
                    $transfer_fee = self::get_multi_location_price( $post_id, $pickup_location, $dropoff_location );
                }
                
                $total_price = $calculated_price + $transfer_fee;

                // Lets Pro add-ons (Early Bird discounts, via MPCRBM_Enhanced_Pricing_Pro)
                // adjust the final price before it's returned. That filter has been
                // registered since Early Bird shipped, but nothing ever called
                // apply_filters() for it, so the discount it computes was never
                // actually subtracted from a real booking's price.
                //
                // $start_date_time is NOT reliably a real date here — both real callers
                // (MPCRBM_Woocommerce::cart_item_data() and ::mpcrbm_get_cart_total_price())
                // pass it straight from the "mpcrbm_date" POST field, which only holds the
                // pickup TIME fragment (e.g. "12.3"), not a date. Early Bird needs an actual
                // calendar date to measure "days in advance" against, so derive one from
                // $return_date_time (always a real date here) minus the day count already
                // computed above, rather than trust $start_date_time's content.
                $pickup_date_for_filter = $return_date_time
                    ? gmdate( 'Y-m-d', strtotime( $return_date_time ) - ( $days * DAY_IN_SECONDS ) )
                    : $start_date_time;
                $total_price = apply_filters( 'mpcrbm_calculate_price', $total_price, $post_id, $pickup_date_for_filter, array() );

                return round( $total_price, 2 );
            }

            public static function get_off_days_numbers( $off_days_string ) {
                $days = array_map('trim', explode(',', strtolower($off_days_string)));
                $day_map = [
                    'monday'    => 1,
                    'tuesday'   => 2,
                    'wednesday' => 3,
                    'thursday'  => 4,
                    'friday'    => 5,
                    'saturday'  => 6,
                    'sunday'    => 0,
                ];

                $result = [];
                foreach ($days as $day) {
                    if (isset($day_map[$day])) {
                        $result[] = $day_map[$day];
                    }
                }

                return $result;
            }

            public static function mpcrbm_array_strip( $array_or_string ) {
                if ( is_string( $array_or_string ) ) {
                    $array_or_string = sanitize_text_field( $array_or_string );
                } elseif ( is_array( $array_or_string ) ) {
                    foreach ( $array_or_string as $key => &$value ) {
                        if ( is_array( $value ) ) {
                            $value = self::mpcrbm_array_strip( $value );
                        } else {
                            $value = sanitize_text_field( $value );
                        }
                    }
                }

                return $array_or_string;
            }


            public static function mpcrbm_check_operation_area_seach_form($post_id, $start_place, $end_place)
            {
                // "Booking Car Without Location" hides every location field, so a search
                // never has a pick-up place to match. A car's operation area or branch must
                // not filter it out then; this used to empty the results of every car
                // that still had a location saved.
                if ( MPCRBM_Global_Function::get_settings( 'mpcrbm_general_settings', 'booking_with_out_location' ) === 'yes' ) {
                    return true;
                }

                // 1. Branch check: only when branch assignment is enabled for this car
                $branch_enabled = get_post_meta($post_id, 'mpcrbm_branch_enabled', true);
                if ($branch_enabled === '1') {
                    $home_branch    = get_post_meta($post_id, 'mpcrbm_home_branch', true);
                    $current_branch = get_post_meta($post_id, 'mpcrbm_current_branch', true);
                    $effective_branch = !empty($current_branch) ? $current_branch : $home_branch;
                    if (!empty($effective_branch) && $start_place === $effective_branch) {
                        return true;
                    }
                }

                // 2. Multi-location check
                $multi_location_enabled = get_post_meta($post_id, 'mpcrbm_multi_location_enabled', true);
                $location_prices        = get_post_meta($post_id, 'mpcrbm_location_prices', true);

                if ($multi_location_enabled && !empty($location_prices) && is_array($location_prices)) {
                    foreach ($location_prices as $price_data) {
                        if ($price_data['pickup_location'] === $start_place &&
                            $price_data['dropoff_location'] === $end_place) {
                            return true;
                        }
                    }
                }

                // 3. Old operation area check
                $saved_locations = get_post_meta($post_id, 'mpcrbm_terms_price_info', true);

                if (!is_array($saved_locations) || empty($saved_locations)) {
                    return true;
                }

                $start_place     = strtolower(trim($start_place));
                $end_place       = strtolower(trim($end_place));
                $start_locations = array_unique(array_map(function($value) {
                    return strtolower(trim($value));
                }, array_column($saved_locations, 'start_location')));

                if (in_array($start_place, $start_locations) && in_array($end_place, $start_locations)) {
                    return true;
                }

                return false;
            }
            public static function mpcrbm_get_schedule_search_form($post_id, $days_name, $selected_date, $start_time_schedule, $return_time_schedule, $price_based)
            {
                // Validate inputs
                $post_id = absint($post_id);
                $selected_day = strtolower(gmdate('l', strtotime($selected_date)));
                if (!$post_id || !get_post($post_id)) {
                    return false;
                }

                // Sanitize and validate date/time inputs
                $selected_day = sanitize_text_field($selected_day);
                $start_time_schedule = sanitize_text_field($start_time_schedule);
                $return_time_schedule = $return_time_schedule ? sanitize_text_field($return_time_schedule) : '';

                // Validate coordinates

                // Validate price based
                $price_based = sanitize_text_field($price_based);

                // Check if available for all time
                $available_all_time = get_post_meta($post_id, 'mpcrbm_available_for_all_time', true);
                if ($available_all_time === 'on') {
                    return true;
                }

                // Initialize schedule array
                $schedule = [];

                // Get schedule for each day
                foreach ($days_name as $name) {
                    // Sanitize day name
                    $name = sanitize_text_field($name);

                    // Get start time
                    $start_time = get_post_meta($post_id, "mpcrbm_" . $name . "_start_time", true);
                    if ($start_time === '') {
                        $start_time = get_post_meta($post_id, "mpcrbm_default_start_time", true);
                    }

                    // Get end time
                    $end_time = get_post_meta($post_id, "mpcrbm_" . $name . "_end_time", true);
                    if ($end_time === '') {
                        $end_time = get_post_meta($post_id, "mpcrbm_default_end_time", true);
                    }

                    // Only add to schedule if both times are set
                    if ($start_time !== "" && $end_time !== "") {
                        $schedule[$name] = [
                            sanitize_text_field($start_time),
                            sanitize_text_field($end_time)
                        ];
                    }
                }

                // Check schedule for selected day
                foreach ($schedule as $day => $times) {
                    $day_start_time = $times[0];
                    $day_end_time = $times[1];
//                    $day = ucwords($day);

                    if ($selected_day == $day) {
                        if ($return_time_schedule !== "") {
                            if (
                                $return_time_schedule >= $day_start_time &&
                                $return_time_schedule <= $day_end_time &&
                                $start_time_schedule >= $day_start_time &&
                                $start_time_schedule <= $day_end_time
                            ) {
                                return true;
                            }
                        } else {
                            if ($start_time_schedule >= $day_start_time && $start_time_schedule <= $day_end_time) {
                                return true;
                            }
                        }
                    }
                }

                // Check default times if no schedule found
                $all_empty = true;
                foreach ($schedule as $times) {
                    if (!empty($times[0]) || !empty($times[1])) {
                        $all_empty = false;
                        break;
                    }
                }

                if ($all_empty) {
                    $default_start_time = get_post_meta($post_id, "mpcrbm_default_start_time", true);
                    $default_end_time = get_post_meta($post_id, "mpcrbm_default_end_time", true);

                    if ($default_start_time !== "" && $default_end_time !== "") {
                        if ($return_time_schedule !== "") {
                            if (
                                $return_time_schedule >= $default_start_time &&
                                $return_time_schedule <= $default_end_time &&
                                $start_time_schedule >= $default_start_time &&
                                $start_time_schedule <= $default_end_time
                            ) {
                                return true;
                            }
                        } else {
                            if ($start_time_schedule >= $default_start_time && $start_time_schedule <= $default_end_time) {
                                return true;
                            }
                        }
                    }
                }
                return false;
            }


        }
	}
