<?php
	/*
	   * @Author 		MagePeople Team
	   * Copyright: 	mage-people.com
	   */
	if ( ! defined( 'ABSPATH' ) ) {
		die;
	} // Cannot access pages directly.
	if ( ! class_exists( 'MPCRBM_Price_Settings' ) ) {
		class MPCRBM_Price_Settings {
			public function __construct() {
				add_action( 'mpcrbm_settings_tab_content', [ $this, 'price_settings' ] );
//
				add_action( 'save_post', [ $this, 'save_price_settings' ] );


				add_action( 'wp_ajax_mpcrbm_add_price_discount_rules', array( $this, 'mpcrbm_add_price_discount_rules' ), 10, 1 );
			}

            public function mpcrbm_add_price_discount_rules(){
                if ( ! isset( $_POST['nonce'] ) || ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['nonce'] ) ), 'mpcrbm_extra_service' ) ) {
                    wp_send_json_error([ 'message' => 'Security check failed' ]);
                }
                $success =false;
                $message = 'Update Failed';

                $post_id = isset( $_POST['post_id'] ) ? absint( wp_unslash( $_POST['post_id'] ) ) : 0;
                $enable  =  isset( $_POST['enable'] ) ? intval( wp_unslash( $_POST['enable'] ) ) : 0;
                $metaKey  =  isset( $_POST['metaKey'] ) ? sanitize_text_field( wp_unslash( $_POST['metaKey'] ) ) : '';

                // Authorization: only users who can edit this specific post may change its pricing flags.
                if ( ! $post_id || ! current_user_can( 'edit_post', $post_id ) ) {
                    wp_send_json_error([ 'message' => 'Permission denied' ]);
                }

                // Whitelist the meta keys this endpoint is allowed to write (prevents arbitrary meta writes).
                $allowed_keys = array(
                    'mpcrbm_enable_tired_discount',
                    'mpcrbm_enable_day_wise_discount',
                    'mpcrbm_enable_seasonal_discount',
                );
                if ( ! in_array( $metaKey, $allowed_keys, true ) ) {
                    wp_send_json_error([ 'message' => 'Invalid setting key' ]);
                }

                if( $post_id && $metaKey ){
                    update_post_meta( $post_id, $metaKey, $enable );
                    $success = true;
                    $message = 'Discount setting successfully saved.';
                }

                wp_send_json_success([ 'success' => $success ,'message' => $message ]);
            }

            public function set_price_meta_box( $post_id ) {
                wp_nonce_field( 'mpcrbm_set_price_save', 'mpcrbm_set_price_nonce' );

//                $base_price = get_post_meta( $post_id, 'mpcrbm_base_daily_price', true );
                $daywise    = (array) get_post_meta( $post_id, 'mpcrbm_daywise_pricing', true );
                $tiered     = (array) get_post_meta( $post_id, 'mpcrbm_tiered_discounts', true );
                $seasonal   = (array) get_post_meta( $post_id, 'mpcrbm_seasonal_pricing', true );
                // _text(): every .mpcrbm-season-unit below prints this through
                // esc_html(), which would render WooCommerce's raw "&#36;" entity as
                // literal text. Also gives Custom Payment mode the shop's own
                // configured symbol instead of a hardcoded "$".
                $currency   = MPCRBM_Global_Function::currency_symbol_text();

                $enable_tired       =  (int)get_post_meta( $post_id, 'mpcrbm_enable_tired_discount', true );
                $enable_day_wise    = (int)get_post_meta( $post_id, 'mpcrbm_enable_day_wise_discount', true );
                $enable_seasonal    = (int)get_post_meta( $post_id, 'mpcrbm_enable_seasonal_discount', true );



                if( $enable_tired === 1 ) {
                    $tired_display = 'block';
                    $tired_checked = 'checked';

                    $tired_toggle_class = 'mpcrbm_toggle_class';
                }else{
                    $tired_display = 'none';
                    $tired_checked = '';
                    $tired_toggle_class = '';
                }

                if( $enable_day_wise === 1 ) {
                    $day_wise_display = 'block';
                    $day_wise_checked = 'checked';
                    $day_wise_toggle_class = 'mpcrbm_toggle_class';
                }else{
                    $day_wise_display = 'none';
                    $day_wise_checked = '';
                    $day_wise_toggle_class = '';
                }

                if( $enable_seasonal === 1 ) {
                    $seasonal_display = 'block';
                    $seasonal_checked = 'checked';
                    $seasonal_toggle_class = 'mpcrbm_toggle_class';
                }else{
                    $seasonal_display = 'none';
                    $seasonal_checked = '';
                    $seasonal_toggle_class = '';
                }


                ?>

                <!--<div class="mpcrbm-section">
                    <div class="mpcrbm-heading"><?php /*esc_html_e('Base Daily Price', 'car-rental-manager'); */?></div>
                    <div class="mpcrbm-price-content-container">
                        <input type="number" name="mpcrbm_base_daily_price" step="0.01" value="<?php /*echo esc_attr($base_price); */?>" />
                    </div>
                </div>-->

                <div class="mpcrbm-info-card">
                    <div class="mpcrbm-info-card-header">
                        <i class="fas fa-layer-group"></i>
                        <div>
                            <h3><?php esc_html_e('Tiered Discount Rules', 'car-rental-manager'); ?></h3>
                            <span class="desc"><?php esc_html_e('By default, tiered discount rules are OFF, but you can turn them on by switching this option', 'car-rental-manager'); ?></span>
                        </div>
                        <?php MPCRBM_Custom_Layout::switch_checkbox_button( 'mpcrbm_enable_tired_discount', $tired_checked ); ?>
                    </div>
                    <div class="mpcrbm-info-card-body" id="mpcrbm_enable_tired_discount_holder" style="display: <?php echo esc_attr( $tired_display )?>">
                    <section>

                        <div>
                            <h6><?php esc_html_e('Set discount percentages', 'car-rental-manager'); ?></h6>
                            <span class="desc"><?php esc_html_e( 'Set discount percentages based on rental duration. Longer rentals get better rates.', 'car-rental-manager' ); ?></span>
                        </div>
                        <div id="mpcrbm-tiered-rows" class="mpcrbm-list">
                            <?php
                            if ( isset( $tiered[0] ) && is_array( $tiered[0] ) && ! empty( $tiered[0] ) ) {
                                foreach ( $tiered as $ti => $t ) {
                                    $this->render_tier_row( $ti, $t, $currency );
                                }
                            } else {
                                $this->render_tier_row( 0, array(), $currency );
                            }
                            ?>
                        </div>
                        <button type="button" id="mpcrbm-add-tier" class="_themeButton_xs_mT_xs mpcrbm-price-add-btn"><i class="mi mi-plus"></i> <?php esc_html_e( 'Add Tier', 'car-rental-manager' ); ?></button>
                    </section>
                    </div>
                </div>

                <div class="mpcrbm-info-card">
                    <div class="mpcrbm-info-card-header">
                        <i class="fas fa-calendar-week"></i>
                        <div>
                            <h3><?php esc_html_e('Day-wise Pricing', 'car-rental-manager'); ?></h3>
                            <span class="desc"><?php esc_html_e('By default, day-wise discount rules are OFF, but you can turn them on by switching this option', 'car-rental-manager'); ?></span>
                        </div>
                        <?php MPCRBM_Custom_Layout::switch_checkbox_button( 'mpcrbm_enable_day_wise_discount', $day_wise_checked ); ?>
                    </div>
                    <div class="mpcrbm-info-card-body" id="mpcrbm_enable_day_wise_discount_holder" style="display: <?php echo esc_attr( $day_wise_display )?>">
                    <section>
                        <div>
                            <h6><?php esc_html_e('Specific Rates', 'car-rental-manager'); ?></h6>
                            <span class="desc"><?php esc_html_e( 'Set specific rates for each day of the week. Leave empty to use base daily price.', 'car-rental-manager' ); ?></span>
                        </div>
                        <div class="mpcrbm-grid">
                            <?php
                            $days = [
                                'mon' => 'Monday',
                                'tue' => 'Tuesday',
                                'wed' => 'Wednesday',
                                'thu' => 'Thursday',
                                'fri' => 'Friday',
                                'sat' => 'Saturday',
                                'sun' => 'Sunday'
                            ];
                            foreach ( $days as $k => $label ) :
                                $val = isset($daywise[$k]) ? $daywise[$k] : '';

                                if( $k === 'fri' || $k === 'sat' || $k === 'sun' ){
                                    $weekend_class = 'weekend';
                                }else{
                                    $weekend_class = '';
                                }
                                ?>
                                <div class="mpcrbm-grid-item mpcrbm-price-day-card <?php echo esc_attr( $weekend_class );?>">
                                    <span class="mpcrbm-price-day-label"><?php echo esc_html( $label ); ?></span>
                                    <input type="number" name="mpcrbm_daywise_pricing[<?php echo esc_attr($k); ?>]" step="0.01" value="<?php echo esc_attr($val); ?>" class="mpcrbm-input">
                                </div>
                            <?php endforeach; ?>
                        </div>
                    </section>
                    </div>
                </div>

                <div class="mpcrbm-info-card">
                    <div class="mpcrbm-info-card-header">
                        <i class="fas fa-umbrella-beach"></i>
                        <div>
                            <h3><?php esc_html_e('Seasonal Pricing', 'car-rental-manager'); ?></h3>
                            <span class="desc"><?php esc_html_e('By default, seasonal discount rules are OFF, but you can turn them on by switching this option', 'car-rental-manager'); ?></span>
                        </div>
                        <?php MPCRBM_Custom_Layout::switch_checkbox_button( 'mpcrbm_enable_seasonal_discount', $seasonal_checked ); ?>
                    </div>
                    <div class="mpcrbm-info-card-body" id="mpcrbm_enable_seasonal_discount_holder" style="display: <?php echo esc_attr( $seasonal_display )?>">
                    <section>
                        <div id="mpcrbm-season-rows" class="mpcrbm-list">
                            <?php
                            if ( isset( $seasonal[0] ) && is_array( $seasonal[0] ) && ! empty( $seasonal[0] ) ) {
                                foreach ( $seasonal as $i => $s ) {
                                    $this->render_season_row( $i, $s, $currency );
                                }
                            } else {
                                $this->render_season_row( 0, array(), $currency );
                            }
                            ?>
                        </div>
                        <button type="button" id="mpcrbm-add-season" class="_themeButton_xs_mT_xs mpcrbm-price-add-btn"><i class="mi mi-plus"></i> <?php esc_html_e('Add Season', 'car-rental-manager'); ?></button>
                    </section>
                    </div>
                </div>

                <?php
                // Rendered here so it stays translatable/escaped in PHP, then moved into
                // the persistent right-hand sidebar by mpcrbm-shell.js (same mechanism
                // that relocates the featured image + gallery cards). It stays visible
                // in the Pricing tab as-is if that script never runs.
                $this->render_pricing_priority_card( $enable_day_wise, $enable_seasonal, $enable_tired );
            }

            /**
             * "Pricing Priority" reference card.
             *
             * Mirrors the real order of operations in
             * MPCRBM_Function::mpcrbm_calculate_price() — base ➜ day-wise ➜ seasonal
             * ➜ tiered. Keep the two in sync: this card is the only place an admin is
             * told which rule wins when several are switched on at once.
             *
             * @param int $enable_day_wise Saved state of mpcrbm_enable_day_wise_discount.
             * @param int $enable_seasonal Saved state of mpcrbm_enable_seasonal_discount.
             * @param int $enable_tired    Saved state of mpcrbm_enable_tired_discount.
             */
            private function render_pricing_priority_card( $enable_day_wise, $enable_seasonal, $enable_tired ) {
                // Order here IS the order of application; the "toggle" key ties each row
                // to its switch so the badge can follow it live (see mpcrbm-shell.js).
                $steps = array(
                    array(
                        'toggle' => '',
                        'title'  => __( 'Price/Day', 'car-rental-manager' ),
                        'desc'   => __( 'The starting total: your daily rate multiplied by the number of rental days.', 'car-rental-manager' ),
                        'on'     => true,
                    ),
                    array(
                        'toggle' => 'mpcrbm_enable_day_wise_discount',
                        'title'  => __( 'Day-wise Pricing', 'car-rental-manager' ),
                        'desc'   => __( 'Replaces that total: every date of the stay is charged at its own weekday rate. Weekdays left empty or at 0 fall back to Price/Day.', 'car-rental-manager' ),
                        'on'     => ( 1 === (int) $enable_day_wise ),
                    ),
                    array(
                        'toggle' => 'mpcrbm_enable_seasonal_discount',
                        'title'  => __( 'Seasonal Pricing', 'car-rental-manager' ),
                        'desc'   => __( 'Adjusts the price of each rental day that falls in a season, by a percentage or a fixed amount per day.', 'car-rental-manager' ),
                        'on'     => ( 1 === (int) $enable_seasonal ),
                    ),
                    array(
                        'toggle' => 'mpcrbm_enable_tired_discount',
                        'title'  => __( 'Tiered Discount Rules', 'car-rental-manager' ),
                        'desc'   => __( 'Applied last, to whatever the steps above produced.', 'car-rental-manager' ),
                        'on'     => ( 1 === (int) $enable_tired ),
                    ),
                );

                $notes = array(
                    __( 'Seasonal rules apply to each rental day that falls in the season (start and end dates included). If seasons overlap, the first one is used.', 'car-rental-manager' ),
                    __( 'Tiered rules use the first Min–Max range the rental length falls into.', 'car-rental-manager' ),
                    __( 'Tier types Fixed Price and Price Per Day replace the total outright — everything calculated above them is discarded.', 'car-rental-manager' ),
                    __( 'The total is never allowed to fall below zero.', 'car-rental-manager' ),
                );
                ?>
                <div class="mpcrbm-info-card mpcrbm-pricing-priority-card" id="mpcrbm-pricing-priority-card">
                    <div class="mpcrbm-info-card-header">
                        <i class="fas fa-sort-amount-down"></i>
                        <div>
                            <h3><?php esc_html_e( 'Pricing Priority', 'car-rental-manager' ); ?></h3>
                            <span class="desc"><?php esc_html_e( 'Rules run top to bottom. Each step works on the result of the one above it.', 'car-rental-manager' ); ?></span>
                        </div>
                    </div>
                    <div class="mpcrbm-info-card-body">
                        <ol class="mpcrbm-priority-steps">
                            <?php foreach ( $steps as $index => $step ) : ?>
                                <li class="mpcrbm-priority-step<?php echo $step['on'] ? '' : ' is-off'; ?>"
                                    <?php if ( $step['toggle'] ) : ?>data-mpcrbm-priority-toggle="<?php echo esc_attr( $step['toggle'] ); ?>" data-on-label="<?php esc_attr_e( 'On', 'car-rental-manager' ); ?>" data-off-label="<?php esc_attr_e( 'Off', 'car-rental-manager' ); ?>"<?php endif; ?>>
                                    <span class="mpcrbm-priority-step__num"><?php echo esc_html( $index + 1 ); ?></span>
                                    <div class="mpcrbm-priority-step__body">
                                        <span class="mpcrbm-priority-step__title">
                                            <?php echo esc_html( $step['title'] ); ?>
                                            <?php if ( $step['toggle'] ) : ?>
                                                <em class="mpcrbm-priority-step__state"><?php echo $step['on'] ? esc_html__( 'On', 'car-rental-manager' ) : esc_html__( 'Off', 'car-rental-manager' ); ?></em>
                                            <?php else : ?>
                                                <em class="mpcrbm-priority-step__state mpcrbm-priority-step__state--always"><?php esc_html_e( 'Always', 'car-rental-manager' ); ?></em>
                                            <?php endif; ?>
                                        </span>
                                        <span class="mpcrbm-priority-step__desc"><?php echo esc_html( $step['desc'] ); ?></span>
                                    </div>
                                </li>
                            <?php endforeach; ?>
                        </ol>

                        <div class="mpcrbm-priority-notes">
                            <h6><?php esc_html_e( 'Good to know', 'car-rental-manager' ); ?></h6>
                            <ul>
                                <?php foreach ( $notes as $note ) : ?>
                                    <li><?php echo esc_html( $note ); ?></li>
                                <?php endforeach; ?>
                            </ul>
                        </div>
                    </div>
                </div>
                <?php
            }

            /**
             * Render a single Tiered Discount rule row
             */
            private function render_tier_row( $ti, $t, $currency ) {
                $min             = isset( $t['min'] ) ? $t['min'] : '';
                $max             = isset( $t['max'] ) ? $t['max'] : '';
                $type            = isset( $t['type'] ) ? $t['type'] : 'percent';
                $percent         = isset( $t['percent'] ) ? $t['percent'] : '';
                $fixed_discount  = isset( $t['fixed_discount'] ) ? $t['fixed_discount'] : '';
                $fixed_price     = isset( $t['fixed_price'] ) ? $t['fixed_price'] : '';
                $day_price       = isset( $t['day_price'] ) ? $t['day_price'] : '';
                ?>
                <div class="mpcrbm-item mpcrbm-price-discount-tier mpcrbm-season-row">
                    <div class="mpcrbm-season-badge">
                        <span class="mpcrbm-season-badge-label"><?php esc_html_e('Tier', 'car-rental-manager'); ?></span>
                        <span class="mpcrbm-season-badge-num mpcrbm-tier-badge-num"><?php echo esc_html( str_pad( $ti + 1, 2, '0', STR_PAD_LEFT ) ); ?></span>
                    </div>
                    <div class="mpcrbm-season-fields mpcrbm-tier-fields">
                        <div class="mpcrbm-season-field">
                            <label><?php esc_html_e('Min Days', 'car-rental-manager'); ?></label>
                            <input type="number" name="mpcrbm_tiered_discounts[min][]" value="<?php echo esc_attr($min); ?>" placeholder="<?php esc_attr_e('e.g. 3', 'car-rental-manager'); ?>">
                        </div>
                        <div class="mpcrbm-season-field">
                            <label><?php esc_html_e('Max Days', 'car-rental-manager'); ?></label>
                            <input type="number" name="mpcrbm_tiered_discounts[max][]" value="<?php echo esc_attr($max); ?>" placeholder="<?php esc_attr_e('e.g. 7', 'car-rental-manager'); ?>">
                        </div>
                        <div class="mpcrbm-season-field">
                            <label><?php esc_html_e('Discount Type', 'car-rental-manager'); ?></label>
                            <select name="mpcrbm_tiered_discounts[type][]" class="mpcrbm-discount-type">
                                <option value="percent" <?php selected($type, 'percent'); ?>><?php esc_html_e('Percentage (%)', 'car-rental-manager'); ?></option>
                                <option value="fixed_discount" <?php selected($type, 'fixed_discount'); ?>><?php esc_html_e('Fixed Discount', 'car-rental-manager'); ?></option>
                                <option value="fixed_price" <?php selected($type, 'fixed_price'); ?>><?php esc_html_e('Fixed Total Price', 'car-rental-manager'); ?></option>
                                <option value="day_price" <?php selected($type, 'day_price'); ?>><?php esc_html_e('Day-wise Price', 'car-rental-manager'); ?></option>
                            </select>
                        </div>
                        <div class="mpcrbm-season-field mpcrbm-season-field-adjustment">
                            <label><?php esc_html_e('Value', 'car-rental-manager'); ?></label>
                            <div class="mpcrbm-season-adjustment mpcrbm-field mpcrbm-percent">
                                <input type="number" step="0.01" name="mpcrbm_tiered_discounts[percent][]" value="<?php echo esc_attr($percent); ?>" class="mpcrbm-season-value" placeholder="<?php esc_attr_e('e.g. 15', 'car-rental-manager'); ?>">
                                <span class="mpcrbm-season-unit">%</span>
                            </div>
                            <div class="mpcrbm-season-adjustment mpcrbm-field mpcrbm-fixed-discount" style="display:none;">
                                <input type="number" step="0.01" name="mpcrbm_tiered_discounts[fixed_discount][]" value="<?php echo esc_attr($fixed_discount); ?>" class="mpcrbm-season-value" placeholder="<?php esc_attr_e('e.g. 20', 'car-rental-manager'); ?>">
                                <span class="mpcrbm-season-unit"><?php echo esc_html($currency); ?></span>
                            </div>
                            <div class="mpcrbm-season-adjustment mpcrbm-field mpcrbm-fixed-price" style="display:none;">
                                <input type="number" step="0.01" name="mpcrbm_tiered_discounts[fixed_price][]" value="<?php echo esc_attr($fixed_price); ?>" class="mpcrbm-season-value" placeholder="<?php esc_attr_e('e.g. 100', 'car-rental-manager'); ?>">
                                <span class="mpcrbm-season-unit"><?php echo esc_html($currency); ?></span>
                            </div>
                            <div class="mpcrbm-season-adjustment mpcrbm-field mpcrbm-day-price" style="display:none;">
                                <input type="number" step="0.01" name="mpcrbm_tiered_discounts[day_price][]" value="<?php echo esc_attr($day_price); ?>" class="mpcrbm-season-value" placeholder="<?php esc_attr_e('e.g. 10', 'car-rental-manager'); ?>">
                                <span class="mpcrbm-season-unit"><?php echo esc_html($currency); ?>/<?php esc_html_e('day', 'car-rental-manager'); ?></span>
                            </div>
                        </div>
                    </div>
                    <button type="button" class="mpcrbm-remove-row mpcrbm-season-remove" title="<?php esc_attr_e('Remove', 'car-rental-manager'); ?>">
                        <i class="mi mi-trash"></i>
                    </button>
                </div>
                <?php
            }

            /**
             * Render a single Seasonal Pricing rule row
             */
            private function render_season_row( $i, $s, $currency ) {
                $name  = isset( $s['name'] ) ? $s['name'] : '';
                $start = isset( $s['start'] ) ? $s['start'] : '';
                $end   = isset( $s['end'] ) ? $s['end'] : '';
                $type  = isset( $s['type'] ) ? $s['type'] : 'percentage_increase';
                $value = isset( $s['value'] ) ? $s['value'] : '';

                $is_decrease = strpos( $type, 'decrease' ) !== false;
                $is_percent  = strpos( $type, 'percentage' ) !== false;
                ?>
                <div class="mpcrbm-item mpcrbm-season-row">
                    <div class="mpcrbm-season-badge">
                        <span class="mpcrbm-season-badge-label"><?php esc_html_e('Rule', 'car-rental-manager'); ?></span>
                        <span class="mpcrbm-season-badge-num"><?php echo esc_html( str_pad( $i + 1, 2, '0', STR_PAD_LEFT ) ); ?></span>
                    </div>
                    <div class="mpcrbm-season-fields">
                        <div class="mpcrbm-season-field mpcrbm-season-field-name">
                            <label><?php esc_html_e('Rule Name', 'car-rental-manager'); ?> <span class="mpcrbm-season-req">*</span></label>
                            <input type="text" name="mpcrbm_seasonal_pricing[name][]" value="<?php echo esc_attr($name); ?>" placeholder="<?php esc_attr_e('e.g. Summer Peak Season', 'car-rental-manager'); ?>">
                            <small><?php esc_html_e('Internal identifier for this rule', 'car-rental-manager'); ?></small>
                        </div>
                        <div class="mpcrbm-season-field">
                            <label><?php esc_html_e('Start Date', 'car-rental-manager'); ?></label>
                            <div class="mpcrbm-season-date-wrap">
                                <i class="mi mi-calendar"></i>
                                <input type="date" name="mpcrbm_seasonal_pricing[start][]" value="<?php echo esc_attr($start); ?>">
                            </div>
                        </div>
                        <div class="mpcrbm-season-field">
                            <label><?php esc_html_e('End Date', 'car-rental-manager'); ?></label>
                            <div class="mpcrbm-season-date-wrap">
                                <i class="mi mi-calendar"></i>
                                <input type="date" name="mpcrbm_seasonal_pricing[end][]" value="<?php echo esc_attr($end); ?>">
                            </div>
                        </div>
                        <div class="mpcrbm-season-field mpcrbm-season-field-adjustment">
                            <label><?php esc_html_e('Adjustment', 'car-rental-manager'); ?></label>
                            <div class="mpcrbm-season-adjustment <?php echo $is_decrease ? 'is-decrease' : 'is-increase'; ?>">
                                <i class="mi <?php echo $is_decrease ? 'mi-arrow-down' : 'mi-arrow-up'; ?> mpcrbm-season-arrow"></i>
                                <input type="number" step="0.01" name="mpcrbm_seasonal_pricing[value][]" value="<?php echo esc_attr($value); ?>" class="mpcrbm-season-value" placeholder="15">
                                <span class="mpcrbm-season-unit"><?php echo $is_percent ? '%' : esc_html( $currency ); ?></span>
                                <select name="mpcrbm_seasonal_pricing[type][]" class="mpcrbm-season-type">
                                    <option value="percentage_increase" <?php selected($type, 'percentage_increase'); ?>><?php esc_html_e('% Increase', 'car-rental-manager'); ?></option>
                                    <option value="percentage_decrease" <?php selected($type, 'percentage_decrease'); ?>><?php esc_html_e('% Decrease', 'car-rental-manager'); ?></option>
                                    <option value="fixed_increase" <?php selected($type, 'fixed_increase'); ?>><?php esc_html_e('Fixed Increase', 'car-rental-manager'); ?></option>
                                    <option value="fixed_decrease" <?php selected($type, 'fixed_decrease'); ?>><?php esc_html_e('Fixed Decrease', 'car-rental-manager'); ?></option>
                                </select>
                            </div>
                        </div>
                    </div>
                    <button type="button" class="mpcrbm-remove-row mpcrbm-season-remove" title="<?php esc_attr_e('Remove', 'car-rental-manager'); ?>">
                        <i class="mi mi-trash"></i>
                    </button>
                </div>
                <?php
            }



            public function price_settings( $post_id ) {
				$time_price            = MPCRBM_Global_Function::get_post_info( $post_id, 'mpcrbm_day_price' );
				$manual_prices         = MPCRBM_Global_Function::get_post_info( $post_id, 'mpcrbm_manual_price_info', [] );
				$terms_location_prices = MPCRBM_Global_Function::get_post_info( $post_id, 'mpcrbm_terms_price_info', [] );
				$location_terms        = get_terms( array( 'taxonomy' => 'mpcrbm_locations', 'hide_empty' => false ) );
				?>
                <div class="tabsItem" data-tabs="#mpcrbm_settings_pricing">
                    <div class="mpcrbm-info-card">
                        <div class="mpcrbm-info-card-header">
                            <i class="fas fa-money-bill-wave"></i>
                            <h3><?php esc_html_e( 'Price Settings', 'car-rental-manager' ); ?></h3>
                        </div>
                        <div class="mpcrbm-info-card-body">
                    <section>
                        <label class="label">
                            <div>
                                <h6><?php esc_html_e( 'Price/Day', 'car-rental-manager' ); ?> <span class="mpcrbm-required-mark">*</span></h6>
                                <span class="desc"><?php MPCRBM_Settings::info_text( 'mpcrbm_day_price' ); ?></span>
                            </div>
                            <input class="formControl price_validation" name="mpcrbm_day_price" value="<?php echo esc_attr( $time_price ); ?>" type="text" placeholder="<?php esc_html_e( 'EX:10', 'car-rental-manager' ); ?>" required/>
                        </label>
                    </section>

                        </div>
                    </div>

                    <!-- Manual price: set_price_meta_box() renders its own Tiered/
                         Day-wise/Seasonal cards below, each with its own header. -->
                    <?php echo $this->set_price_meta_box( $post_id ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>

                    <?php
                    // "Extra Service Options" card (MPCRBM_Extra_Service::ex_service_settings())
                    // moved here, after Seasonal Pricing, and out of its own separate tab — see
                    // the removed "Extra Service" <li> in MPCRBM_Settings.php's tab nav. Fired as
                    // its own action (rather than just relocating the class's existing
                    // mpcrbm_settings_tab_content hook) so the card renders at this exact
                    // position within the Pricing tabsItem instead of as a whole separate
                    // tabsItem div of its own.
                    do_action( 'mpcrbm_pricing_tab_after_seasonal', $post_id );
                    ?>
                </div>
				<?php
			}

			public function save_price_settings_new( $post_id ) {
				if (
					! isset( $_POST['mpcrbm_transportation_type_nonce'] ) ||
					! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['mpcrbm_transportation_type_nonce'] ) ), 'mpcrbm_transportation_type_nonce' ) ||
					( defined( 'DOING_AUTOSAVE' ) && DOING_AUTOSAVE ) ||
					! current_user_can( 'edit_post', $post_id )
				) {
					return;
				}
				if ( get_post_type( $post_id ) == MPCRBM_Function::get_cpt() ) {
					$price_based = "manual";
					update_post_meta( $post_id, 'mpcrbm_price_based', $price_based );
					// Security fix: Validate mpcrbm_day_price to prevent PHP Object Injection
					// Only accept numeric values, reject serialized data
					if ( isset( $_POST['mpcrbm_day_price'] ) ) {
						$raw_price = sanitize_text_field( wp_unslash( $_POST['mpcrbm_day_price'] ) );
						// Check if the value is serialized (potential security risk)
						if ( is_serialized( $raw_price ) ) {
							$hour_price = 0;
						} else {
							// Validate and sanitize as numeric value only
							$hour_price = is_numeric( $raw_price ) ? floatval( $raw_price ) : 0;
							// Ensure non-negative price
							$hour_price = max( 0, $hour_price );
						}
					} else {
						$hour_price = 0;
					}
					update_post_meta( $post_id, 'mpcrbm_day_price', $hour_price );

                    if ( ! isset( $_POST['mpcrbm_set_price_nonce'] ) || ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['mpcrbm_set_price_nonce'] ) ), 'mpcrbm_set_price_save' ) ) return;
                    if ( defined( 'DOING_AUTOSAVE' ) && DOING_AUTOSAVE ) return;
                    if ( get_post_type( $post_id ) !== MPCRBM_Function::get_cpt() ) return;

                    // Base price
                    if ( isset( $_POST['mpcrbm_base_daily_price'] ) ) {
                        update_post_meta( $post_id, 'mpcrbm_base_daily_price', floatval($_POST['mpcrbm_base_daily_price']) );
                    }

                    // Day-wise pricing
                    if ( isset( $_POST['mpcrbm_daywise_pricing'] ) && is_array($_POST['mpcrbm_daywise_pricing']) ) {
                        $clean = [];
                        foreach (sanitize_text_field( wp_unslash( $_POST['mpcrbm_daywise_pricing'] ) ) as $day=>$val){
                            $clean[$day] = floatval($val);
                        }
                        update_post_meta( $post_id, 'mpcrbm_daywise_pricing', $clean );
                    }

                    // Tiered Discounts
                    /*if ( isset($_POST['mpcrbm_tiered_discounts']) && is_array($_POST['mpcrbm_tiered_discounts']) ) {
                        $tiers = [];
                        $mins = $_POST['mpcrbm_tiered_discounts']['min'];
                        $maxs = $_POST['mpcrbm_tiered_discounts']['max'];
                        $perc = $_POST['mpcrbm_tiered_discounts']['percent'];
                        for ($i=0; $i < count($mins); $i++){
                            if ($mins[$i] && $maxs[$i] && $perc[$i] !== ''){
                                $tiers[] = [
                                    'min'=>intval($mins[$i]),
                                    'max'=>intval($maxs[$i]),
                                    'percent'=>floatval($perc[$i])
                                ];
                            }
                        }
                        update_post_meta( $post_id, 'mpcrbm_tiered_discounts', $tiers );
                    }*/

                    if ( isset($_POST['mpcrbm_tiered_discounts']) && is_array($_POST['mpcrbm_tiered_discounts']) ) {
                        $tiers = [];

// 1. Get the parent array safely first
$tiered_data = ( isset( $_POST['mpcrbm_tiered_discounts'] ) && is_array( $_POST['mpcrbm_tiered_discounts'] ) ) 
    ? sanitize_text_field( wp_unslash( $_POST['mpcrbm_tiered_discounts'] ) ) 
    : [];

// 2. Extract and sanitize sub-arrays (using map_deep because these are arrays of values)
// phpcs:disable WordPress.Security.NonceVerification.Missing
$mins           = isset( $tiered_data['min'] )            ? map_deep( $tiered_data['min'], 'absint' ) : [];
$maxs           = isset( $tiered_data['max'] )            ? map_deep( $tiered_data['max'], 'absint' ) : [];
$types          = isset( $tiered_data['type'] )           ? map_deep( $tiered_data['type'], 'sanitize_key' ) : [];
$perc           = isset( $tiered_data['percent'] )        ? map_deep( $tiered_data['percent'], 'floatval' ) : [];
$fixed_discount = isset( $tiered_data['fixed_discount'] ) ? map_deep( $tiered_data['fixed_discount'], 'floatval' ) : [];
$fixed_price    = isset( $tiered_data['fixed_price'] )    ? map_deep( $tiered_data['fixed_price'], 'floatval' ) : [];
$day_price      = isset( $tiered_data['day_price'] )      ? map_deep( $tiered_data['day_price'], 'floatval' ) : [];
// phpcs:enable

                        for ( $i = 0; $i < count($mins); $i++ ) {

                            $min  = isset($mins[$i]) ? intval($mins[$i]) : 0;
                            $max  = isset($maxs[$i]) ? intval($maxs[$i]) : 0;
                            $type = isset($types[$i]) ? sanitize_text_field($types[$i]) : 'percent';

                            if ( $min && $max ) {

                                $tier = [
                                    'min'  => $min,
                                    'max'  => $max,
                                    'type' => $type,
                                ];

                                // Percentage
                                if ( $type === 'percent' ) {

                                    if ( isset($perc[$i]) && $perc[$i] !== '' ) {
                                        $tier['percent'] = floatval($perc[$i]);
                                    } else {
                                        continue;
                                    }

                                }
                                // Fixed Discount (subtract amount)
                                elseif ( $type === 'fixed_discount' ) {

                                    if ( isset($fixed_discount[$i]) && $fixed_discount[$i] !== '' ) {
                                        $tier['fixed_discount'] = floatval($fixed_discount[$i]);
                                    } else {
                                        continue;
                                    }

                                }
                                // Fixed Total Price (override total)
                                elseif ( $type === 'fixed_price' ) {

                                    if ( isset($fixed_price[$i]) && $fixed_price[$i] !== '' ) {
                                        $tier['fixed_price'] = floatval($fixed_price[$i]);
                                    } else {
                                        continue;
                                    }

                                }
                                // Day-wise Price (price per day)
                                elseif ( $type === 'day_price' ) {

                                    if ( isset($day_price[$i]) && $day_price[$i] !== '' ) {
                                        $tier['day_price'] = floatval($day_price[$i]);
                                    } else {
                                        continue;
                                    }

                                }

                                $tiers[] = $tier;
                            }
                        }

                        update_post_meta( $post_id, 'mpcrbm_tiered_discounts', $tiers );
                    }

                    // Seasonal Pricing
                    if ( isset($_POST['mpcrbm_seasonal_pricing']) && is_array($_POST['mpcrbm_seasonal_pricing']) ) {
                        $seasons = [];
                    // 1. Safely pull the parent array once
                    $seasonal_data = ( isset( $_POST['mpcrbm_seasonal_pricing'] ) && is_array( $_POST['mpcrbm_seasonal_pricing'] ) ) 
                        ?  sanitize_text_field( wp_unslash( $_POST['mpcrbm_seasonal_pricing'] ) ) 
                        : [];

                    // 2. Extract and sanitize (using map_deep because these are likely arrays)
                    // phpcs:disable WordPress.Security.NonceVerification.Missing
                    $names  = isset( $seasonal_data['name'] )  ? map_deep( $seasonal_data['name'], 'sanitize_text_field' ) : [];
                    $starts = isset( $seasonal_data['start'] ) ? map_deep( $seasonal_data['start'], 'sanitize_text_field' ) : [];
                    $ends   = isset( $seasonal_data['end'] )   ? map_deep( $seasonal_data['end'], 'sanitize_text_field' )   : [];
                    $types  = isset( $seasonal_data['type'] )  ? map_deep( $seasonal_data['type'], 'sanitize_key' )        : [];
                    $values = isset( $seasonal_data['value'] ) ? map_deep( $seasonal_data['value'], 'floatval' )          : [];
                    // phpcs:enable

                        for ($i=0; $i < count($names); $i++){
                            if ($names[$i] && $starts[$i] && $ends[$i]){
                                $seasons[] = [
                                    'name'=>sanitize_text_field($names[$i]),
                                    'start'=>$starts[$i],
                                    'end'=>$ends[$i],
                                    'type'=>$types[$i],
                                    'value'=>floatval($values[$i])
                                ];
                            }
                        }
                        update_post_meta( $post_id, 'mpcrbm_seasonal_pricing', $seasons );
                    }

				}
			}

            public function save_price_settings( $post_id ) {
                if (
                    ! isset( $_POST['mpcrbm_transportation_type_nonce'] ) ||
                    ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['mpcrbm_transportation_type_nonce'] ) ), 'mpcrbm_transportation_type_nonce' ) ||
                    ( defined( 'DOING_AUTOSAVE' ) && DOING_AUTOSAVE ) ||
                    ! current_user_can( 'edit_post', $post_id )
                ) {
                    return;
                }
                if ( get_post_type( $post_id ) == MPCRBM_Function::get_cpt() ) {
                    $price_based = "manual";
                    update_post_meta( $post_id, 'mpcrbm_price_based', $price_based );
                    if ( isset( $_POST['mpcrbm_day_price'] ) ) {
                        $raw_price = sanitize_text_field( wp_unslash( $_POST['mpcrbm_day_price'] ) );
                        if ( is_serialized( $raw_price ) ) {
                            $hour_price = 0;
                        } else {
                            $hour_price = is_numeric( $raw_price ) ? floatval( $raw_price ) : 0;
                            $hour_price = max( 0, $hour_price );
                        }
                    } else {
                        $hour_price = 0;
                    }
                    update_post_meta( $post_id, 'mpcrbm_day_price', $hour_price );

                    if ( isset( $_POST['mpcrbm_set_price_nonce'] ) && wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['mpcrbm_set_price_nonce'] ) ), 'mpcrbm_set_price_save' ) ) {

                        if (defined('DOING_AUTOSAVE') && DOING_AUTOSAVE) return;
                        if (get_post_type($post_id) !== MPCRBM_Function::get_cpt()) return;

                        // Base price
                        if (isset( $_POST['mpcrbm_base_daily_price'] )) {
                            update_post_meta($post_id, 'mpcrbm_base_daily_price', floatval($_POST['mpcrbm_base_daily_price']));
                        }

                        // Day-wise pricing
                        $mpcrbm_daywise_pricing = array_map(
                            'floatval',
                            is_array( $_POST['mpcrbm_daywise_pricing'] ?? null ) ? wp_unslash( $_POST['mpcrbm_daywise_pricing'] ) : []
                        );


                        if ( $mpcrbm_daywise_pricing ) {
                            $clean = [];
                            foreach ( $mpcrbm_daywise_pricing as $day => $val) {
                                $clean[$day] = floatval( $val);
                            }
                            update_post_meta($post_id, 'mpcrbm_daywise_pricing', $clean);
                        }


                        if (isset($_POST['mpcrbm_tiered_discounts']) && is_array($_POST['mpcrbm_tiered_discounts'])) {

                            $tiers = [];
                            /*$mins = $_POST['mpcrbm_tiered_discounts']['min'] ?? [];
                            $maxs = $_POST['mpcrbm_tiered_discounts']['max'] ?? [];
                            $types = $_POST['mpcrbm_tiered_discounts']['type'] ?? [];

                            $perc = $_POST['mpcrbm_tiered_discounts']['percent'] ?? [];
                            $fixed_discount = $_POST['mpcrbm_tiered_discounts']['fixed_discount'] ?? [];
                            $fixed_price = $_POST['mpcrbm_tiered_discounts']['fixed_price'] ?? [];
                            $day_price = $_POST['mpcrbm_tiered_discounts']['day_price'] ?? [];*/

                            // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
                            $raw_discounts = wp_unslash( $_POST['mpcrbm_tiered_discounts'] ?? [] );

                            $mins = array_map( 'absint', $raw_discounts['min'] ?? [] );
                            $maxs = array_map( 'absint', $raw_discounts['max'] ?? [] );

                            $types = array_map( 'sanitize_text_field', $raw_discounts['type'] ?? [] );

                            $perc            = array_map( 'floatval', $raw_discounts['percent'] ?? [] );
                            $fixed_discount  = array_map( 'floatval', $raw_discounts['fixed_discount'] ?? [] );
                            $fixed_price     = array_map( 'floatval', $raw_discounts['fixed_price'] ?? [] );
                            $day_price       = array_map( 'floatval', $raw_discounts['day_price'] ?? [] );



                            for ($i = 0; $i < count($mins); $i++) {

                                $min = isset($mins[$i]) ? intval($mins[$i]) : 0;
                                $max = isset($maxs[$i]) ? intval($maxs[$i]) : 0;
                                $type = isset($types[$i]) ? sanitize_text_field($types[$i]) : 'percent';

                                if ($min && $max) {

                                    $tier = [
                                        'min' => $min,
                                        'max' => $max,
                                        'type' => $type,
                                    ];

                                    // Percentage
                                    if ($type === 'percent') {

                                        if (isset($perc[$i]) && $perc[$i] !== '') {
                                            $tier['percent'] = floatval($perc[$i]);
                                        } else {
                                            continue;
                                        }

                                    } // Fixed Discount (subtract amount)
                                    elseif ($type === 'fixed_discount') {

                                        if (isset($fixed_discount[$i]) && $fixed_discount[$i] !== '') {
                                            $tier['fixed_discount'] = floatval($fixed_discount[$i]);
                                        } else {
                                            continue;
                                        }

                                    } // Fixed Total Price (override total)
                                    elseif ($type === 'fixed_price') {

                                        if (isset($fixed_price[$i]) && $fixed_price[$i] !== '') {
                                            $tier['fixed_price'] = floatval($fixed_price[$i]);
                                        } else {
                                            continue;
                                        }

                                    } // Day-wise Price (price per day)
                                    elseif ($type === 'day_price') {

                                        if (isset($day_price[$i]) && $day_price[$i] !== '') {
                                            $tier['day_price'] = floatval($day_price[$i]);
                                        } else {
                                            continue;
                                        }

                                    }

                                    $tiers[] = $tier;
                                }
                            }

                            update_post_meta($post_id, 'mpcrbm_tiered_discounts', $tiers);
                        }

                        // Seasonal Pricing
                        if (isset($_POST['mpcrbm_seasonal_pricing']) && is_array($_POST['mpcrbm_seasonal_pricing'])) {
                            $seasons = [];

                            // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
                            $raw_seasonal = wp_unslash( $_POST['mpcrbm_seasonal_pricing'] ?? [] );

                            $names  = array_map( 'sanitize_text_field', $raw_seasonal['name'] ?? [] );
                            $starts = array_map( 'sanitize_text_field', $raw_seasonal['start'] ?? [] );
                            $ends   = array_map( 'sanitize_text_field', $raw_seasonal['end'] ?? [] );
                            $types  = array_map( 'sanitize_text_field', $raw_seasonal['type'] ?? [] );
                            $values = array_map( 'floatval', $raw_seasonal['value'] ?? [] );

                            $count = count( $names );

                            for ( $i = 0; $i < $count; $i++ ) {

                                if ( ! empty( $names[$i] ) && ! empty( $starts[$i] ) && ! empty( $ends[$i] ) ) {

                                    $seasons[] = [
                                        'name'  => $names[$i],
                                        'start' => $starts[$i],   // sanitized above
                                        'end'   => $ends[$i],     // sanitized above
                                        'type'  => $types[$i] ?? '',
                                        'value' => $values[$i] ?? 0,
                                    ];
                                }
                            }
                            update_post_meta($post_id, 'mpcrbm_seasonal_pricing', $seasons);
                        }
                    }

                }
            }

		}
		new MPCRBM_Price_Settings();
	}