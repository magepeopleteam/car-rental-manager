<?php
/**
 * Regression: seasonal pricing follows each rental day.
 *
 * A season's end date was compared as 00:00 of that day and only the pick-up
 * moment was looked at. A 12:00 pick-up on the last day of a season was charged
 * the base rate for the whole stay, and a stay running into a second season
 * never reached that season's rate.
 *
 * Run with WP-CLI (creates one car and removes it):
 *   wp eval-file wp-content/plugins/car-rental-manager/tests/seasonal-price-per-day.php
 */
if ( ! defined( 'ABSPATH' ) ) {
	die;
}

$checks = 0;
$failed = 0;
$same   = static function ( $expected, $actual, $label ) use ( &$checks, &$failed ) {
	$checks++;
	$ok = abs( (float) $expected - (float) $actual ) < 0.005;
	if ( ! $ok ) {
		$failed++;
	}
	WP_CLI::log( ( $ok ? 'PASS: ' : 'FAIL: ' ) . $label . ' (expected ' . $expected . ', got ' . $actual . ')' );
};
$rule = static function ( $start, $end, $type, $value ) {
	return array( 'name' => 'S', 'start' => $start, 'end' => $end, 'type' => $type, 'value' => $value );
};

$car = wp_insert_post( array( 'post_type' => MPCRBM_Function::get_cpt(), 'post_status' => 'publish', 'post_title' => 'Seasonal test car' ) );
try {
	$price = static function ( $from, $to ) use ( $car ) {
		return MPCRBM_Function::calculate_multi_location_price( $car, 'a', 'a', $from, $to );
	};
	$seasons = static function ( ...$rows ) use ( $car ) {
		update_post_meta( $car, 'mpcrbm_seasonal_pricing', $rows );
	};
	update_post_meta( $car, 'mpcrbm_day_price', 50 );
	update_post_meta( $car, 'mpcrbm_enable_seasonal_discount', 1 );

	// The reported car: +200% in January, +100% up to 31 December.
	$jan = $rule( '2027-01-01', '2027-02-15', 'percentage_increase', 200 );
	$dec = $rule( '2026-11-22', '2026-12-31', 'percentage_increase', 100 );
	$seasons( $jan, $dec );
	$same( 550, $price( '2026-12-31 12:00', '2027-01-04 12:00' ), 'Reported booking: 1 day at 100 + 3 days at 150' );
	$same( 550, $price( '2026-12-31 00:00', '2027-01-04 00:00' ), 'Same stay picked up at midnight' );
	$same( 100, $price( '2026-12-31 23:30', '2027-01-01 10:00' ), 'Late pick-up on the last day of a season' );
	$same( 400, $price( '2026-12-20 12:00', '2026-12-24 12:00' ), 'Stay inside one season is unchanged' );
	$same( 200, $price( '2026-10-01 12:00', '2026-10-05 12:00' ), 'Stay outside every season is unchanged' );
	$same( 300, $price( '2026-11-20 12:00', '2026-11-24 12:00' ), 'Pick-up before a season, 2 of 4 days inside' );
	$same( 400, $price( '2027-02-14 12:00', '2027-02-18 12:00' ), 'Season ends mid-stay, 2 of 4 days inside' );
	$same( 100, $price( '2026-12-31 12:00', '2026-12-31 12:00' ), 'Same-day booking on the last day of a season' );
	$seasons( $dec, $jan );
	$same( 550, $price( '2026-12-31 12:00', '2027-01-04 12:00' ), 'Rule order does not matter without an overlap' );

	$seasons( $rule( '2026-12-01', '2026-12-31', 'fixed_increase', 10 ), $rule( '2027-01-01', '2027-01-31', 'fixed_decrease', 5 ) );
	$same( 195, $price( '2026-12-31 12:00', '2027-01-04 12:00' ), 'Fixed increase then fixed decrease, per day' );
	$seasons( $rule( '2026-12-01', '2026-12-31', 'percentage_decrease', 10 ) );
	$same( 180, $price( '2026-12-10 12:00', '2026-12-14 12:00' ), 'Percentage decrease' );
	$seasons( $rule( '2026-12-10', '2026-12-10', 'percentage_increase', 100 ), $rule( '2026-12-01', '2026-12-31', 'percentage_increase', 10 ) );
	$same( 155, $price( '2026-12-10 12:00', '2026-12-12 12:00' ), 'Overlap: first matching rule wins for each day' );
	$seasons( $rule( '', '', 'percentage_increase', 100 ), $dec );
	$same( 100, $price( '2026-12-31 12:00', '2027-01-01 12:00' ), 'A rule without dates is ignored' );

	// 31 Dec 2026 is a Thursday: weekday rates feed the season of the same day.
	$seasons( $jan, $dec );
	update_post_meta( $car, 'mpcrbm_enable_day_wise_discount', 1 );
	update_post_meta( $car, 'mpcrbm_daywise_pricing', array( 'thu' => 60, 'sat' => 80 ) );
	$same( 660, $price( '2026-12-31 12:00', '2027-01-04 12:00' ), 'Day-wise rates: 60x2 + (50+80+50)x3' );
	delete_post_meta( $car, 'mpcrbm_enable_day_wise_discount' );

	update_post_meta( $car, 'mpcrbm_enable_tired_discount', 1 );
	update_post_meta( $car, 'mpcrbm_tiered_discounts', array( array( 'min' => 3, 'max' => 7, 'type' => 'percent', 'percent' => 10 ) ) );
	$same( 495, $price( '2026-12-31 12:00', '2027-01-04 12:00' ), 'Tiered discount still runs last' );
	delete_post_meta( $car, 'mpcrbm_enable_tired_discount' );

	// The real totals used by the WooCommerce cart, Custom Payment and admin bookings.
	$_POST = array(
		'mpcrbm_transportation_type_nonce' => wp_create_nonce( 'mpcrbm_transportation_type_nonce' ),
		'mpcrbm_date'         => '2026-12-31 12:00',
		'mpcrbm_return_date'  => '2027-01-04',
		'mpcrbm_return_time'  => '12',
		'mpcrbm_car_quantity' => '2',
	);
	$breakdown = array();
	$same( 1100, MPCRBM_Woocommerce::mpcrbm_get_cart_total_price( $car, $breakdown ), 'Checkout total for 2 cars' );
	$_POST['mpcrbm_transportation_type_nonce'] = 'bad';
	$same( 0, (float) MPCRBM_Woocommerce::mpcrbm_get_cart_total_price( $car, $breakdown ), 'Checkout total refuses an invalid nonce' );
	$_POST = array();

	update_post_meta( $car, 'mpcrbm_enable_seasonal_discount', 0 );
	$same( 200, $price( '2026-12-31 12:00', '2027-01-04 12:00' ), 'Seasonal pricing switched off' );
} finally {
	$_POST = array();
	wp_delete_post( $car, true );
}

if ( $failed ) {
	WP_CLI::error( sprintf( '%d of %d checks failed.', $failed, $checks ) );
}
WP_CLI::success( sprintf( '%d checks passed.', $checks ) );
