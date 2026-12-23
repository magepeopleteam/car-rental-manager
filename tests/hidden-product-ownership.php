<?php
/**
 * Regression: a car's save, trash and delete handlers only act on the car's own
 * hidden WooCommerce product.
 *
 * MPCRBM_Hidden_Product read the product ID from the car's link_wc_product post
 * meta and then published, retitled, re-slugged, trashed or force-deleted
 * whatever post that ID named. A car's author (a Contributor on their own draft)
 * could set that meta through core's custom-field writers, so before the fix:
 *   M1 core's add-meta request stored link_wc_product on the Contributor's car;
 *   S1-S6 saving the car changed another user's page, post, draft, private or
 *        trashed page, or product, and published the Contributor's pending post;
 *   T1 / D1 trashing and deleting the car trashed and deleted another user's page.
 * It also checks that the car's own product is still created, synced, trashed
 * and deleted, and that a stale link is repaired to the car's own product.
 *
 * Run with WP-CLI on a site with WooCommerce and Car Rental Manager active
 * (use a disposable site, it creates users and posts and removes them):
 *   wp eval-file wp-content/plugins/car-rental-manager/tests/hidden-product-ownership.php
 * CRM_TEST_SOFT=1 reports every check instead of stopping at the end with an error
 * exit (for running against an unpatched copy).
 */
if ( ! defined( 'ABSPATH' ) ) {
	die;
}
if ( ! class_exists( 'MPCRBM_Hidden_Product' ) || ! class_exists( 'WooCommerce' ) ) {
	WP_CLI::error( 'Car Rental Manager and WooCommerce must be active.' );
}

$checks = 0;
$failed = 0;
$assert = static function ( $ok, $label ) use ( &$checks, &$failed ) {
	$checks++;
	if ( ! $ok ) {
		$failed++;
	}
	WP_CLI::log( ( $ok ? 'PASS: ' : 'FAIL: ' ) . $label );
};
$cpt     = MPCRBM_Function::get_cpt();
$created = array( 'users' => array(), 'posts' => array() );
$track   = static function ( $id ) use ( &$created ) {
	$created['posts'][] = (int) $id;
	return (int) $id;
};
$user = static function ( $role ) use ( &$created ) {
	$id                 = wp_insert_user( array( 'user_login' => 'zz_hp_' . $role . '_' . wp_generate_password( 6, false ), 'user_pass' => wp_generate_password( 20 ), 'role' => $role ) );
	$created['users'][] = $id;
	return $id;
};
// Save the car as the edit screen does: the tax box nonce is in the request.
// 1.5.11 re-added the handler as a bare string, so the next save_post in the
// same request was a fatal error. The first save records that (H1), then the
// stray callback is removed so the remaining checks can run on old copies.
$stray_string_cb = null;
$save_car = static function ( $car_id, $title ) use ( &$stray_string_cb ) {
	$_POST['tax_settings_nonce'] = wp_create_nonce( 'save_tax_settings' );
	wp_update_post( array( 'ID' => $car_id, 'post_title' => $title ) );
	unset( $_POST['tax_settings_nonce'] );
	$found = false !== has_action( 'save_post', 'run_link_product_on_save' );
	if ( null === $stray_string_cb ) {
		$stray_string_cb = $found;
	}
	while ( false !== ( $prio = has_action( 'save_post', 'run_link_product_on_save' ) ) ) {
		remove_action( 'save_post', 'run_link_product_on_save', $prio );
	}
};
$own_product = static function ( $car_id ) {
	$ids = get_posts( array( 'post_type' => 'product', 'post_status' => array( 'publish', 'draft', 'pending', 'private', 'trash' ), 'fields' => 'ids', 'posts_per_page' => -1, 'meta_key' => 'link_mpcrbm_id', 'meta_value' => $car_id ) );
	sort( $ids );
	return $ids;
};
$snap = static function ( $id ) {
	clean_post_cache( $id );
	$p = get_post( $id );
	return $p ? array( $p->post_title, $p->post_status, $p->post_name, $p->post_content, get_post_meta( $id, '_stock_status', true ), get_post_meta( $id, '_virtual', true ) ) : null;
};

try {
	$admin       = $user( 'administrator' );
	$editor      = $user( 'editor' );
	$contributor = $user( 'contributor' );

	$body = '<p>Visit us Monday to Friday.</p><iframe src="about:blank" title="map"></iframe><form action="#"><input type="text" name="f"></form>';
	kses_remove_filters();
	$targets = array(
		'published page (administrator)' => $track( wp_insert_post( array( 'post_type' => 'page', 'post_status' => 'publish', 'post_title' => 'Contact Us', 'post_author' => $admin, 'post_content' => $body ) ) ),
		'published post (Editor)'        => $track( wp_insert_post( array( 'post_type' => 'post', 'post_status' => 'publish', 'post_title' => 'Opening Hours', 'post_author' => $editor, 'post_content' => $body ) ) ),
		'draft post (administrator)'     => $track( wp_insert_post( array( 'post_type' => 'post', 'post_status' => 'draft', 'post_title' => 'Draft', 'post_author' => $admin ) ) ),
		'private page (administrator)'   => $track( wp_insert_post( array( 'post_type' => 'page', 'post_status' => 'private', 'post_title' => 'Private', 'post_author' => $admin ) ) ),
		'own post waiting for review'    => $track( wp_insert_post( array( 'post_type' => 'post', 'post_status' => 'pending', 'post_title' => 'Pending', 'post_author' => $contributor ) ) ),
	);
	$trashed = $track( wp_insert_post( array( 'post_type' => 'page', 'post_status' => 'publish', 'post_title' => 'Old page', 'post_author' => $admin ) ) );
	wp_trash_post( $trashed );
	$targets['page in the Trash (administrator)'] = $trashed;
	$shop = new WC_Product_Simple();
	$shop->set_name( 'Real product' );
	$shop->set_regular_price( '49' );
	$shop->set_stock_status( 'outofstock' );
	$shop->set_status( 'publish' );
	$targets['out-of-stock product (administrator)'] = $track( $shop->save() );
	$victim_del   = $track( wp_insert_post( array( 'post_type' => 'page', 'post_status' => 'publish', 'post_title' => 'About Us', 'post_author' => $admin ) ) );
	kses_init_filters();

	/* ── M. Core's custom-field writers refuse the link keys ── */
	wp_set_current_user( $contributor );
	$car = $track( wp_insert_post( array( 'post_type' => $cpt, 'post_status' => 'draft', 'post_title' => 'POC car', 'post_author' => $contributor ) ) );
	foreach ( array( 'link_wc_product', 'link_mpcrbm_id', 'check_if_run_once' ) as $key ) {
		$assert( ! current_user_can( 'add_post_meta', $car, $key ) && ! current_user_can( 'edit_post_meta', $car, $key ) && ! current_user_can( 'delete_post_meta', $car, $key ), "Contributor may not write $key through core's custom-field checks" );
	}
	$assert( current_user_can( 'add_post_meta', $car, 'zz_note' ), 'Contributor may still add an ordinary custom field to their car' );
	// The reporter's request: core's "Add Custom Field" with post_id = the car.
	$_POST    = array( 'action' => 'add-meta', 'post_id' => $car, 'metakeyinput' => 'link_wc_product', 'metavalue' => (string) $targets['published page (administrator)'], '_ajax_nonce-add-meta' => wp_create_nonce( 'add-meta' ) );
	$_REQUEST = $_POST;
	$die      = static function () {
		return static function ( $message ) {
			throw new RuntimeException( is_scalar( $message ) ? (string) $message : 'die' );
		};
	};
	add_filter( 'wp_die_ajax_handler', $die );
	add_filter( 'wp_doing_ajax', '__return_true' );
	require_once ABSPATH . 'wp-admin/includes/ajax-actions.php';
	ob_start();
	try {
		wp_ajax_add_meta();
	} catch ( Throwable $e ) {
		unset( $e );
	}
	ob_end_clean();
	remove_filter( 'wp_doing_ajax', '__return_true' );
	remove_filter( 'wp_die_ajax_handler', $die );
	$_POST = $_REQUEST = array();
	$assert( '' === (string) get_post_meta( $car, 'link_wc_product', true ), 'M1 core add-meta request does not store link_wc_product on the car' );

	/* ── S. Saving the car only syncs its own product ── */
	$save_car( $car, 'POC-CRM-CAR' );
	$own = $own_product( $car );
	$assert( 1 === count( $own ), 'first save creates exactly one hidden product for the car' );
	$own_id = (int) ( $own[0] ?? 0 );
	$assert( $own_id && 'POC-CRM-CAR' === get_the_title( $own_id ) && 'publish' === get_post_status( $own_id ), 'the car\'s own product gets the car title and is published' );
	$assert( $own_id === (int) get_post_meta( $car, 'link_wc_product', true ), 'the car links to its own product' );

	$n = 0;
	foreach ( $targets as $label => $target ) {
		$n++;
		// A link that got in before the guard (or by any other route).
		update_post_meta( $car, 'link_wc_product', $target );
		$before = $snap( $target );
		$save_car( $car, 'POC-CRM-CAR ' . $n );
		$assert( $before === $snap( $target ), "S$n save leaves the $label unchanged" );
	}
	$assert( 'POC-CRM-CAR ' . $n === get_the_title( $own_id ) && $own_id === (int) get_post_meta( $car, 'link_wc_product', true ), 'the own product is still synced and the stale link is repaired to it' );
	$assert( array( $own_id ) === $own_product( $car ), 'no duplicate hidden product was created' );

	// The handler must stay registered as the class method, once, at priority 99.
	global $wp_filter;
	$method = 0;
	$string = 0;
	foreach ( ( $wp_filter['save_post']->callbacks ?? array() ) as $priority => $cbs ) {
		foreach ( $cbs as $cb ) {
			if ( 'run_link_product_on_save' === $cb['function'] ) {
				$string++;
			}
			if ( is_array( $cb['function'] ) && 'run_link_product_on_save' === $cb['function'][1] && 99 === $priority ) {
				$method++;
			}
		}
	}
	$assert( false === $stray_string_cb && 1 === $method && 0 === $string, 'H1 save_post handler is unhooked and re-hooked as the class method (no bare-string callback left)' );

	/* ── T / D. Trashing and deleting the car only remove its own product ── */
	$car2 = $track( wp_insert_post( array( 'post_type' => $cpt, 'post_status' => 'draft', 'post_title' => 'POC car 2', 'post_author' => $contributor ) ) );
	$save_car( $car2, 'POC car 2' );
	$own2 = (int) ( $own_product( $car2 )[0] ?? 0 );
	update_post_meta( $car2, 'link_wc_product', $victim_del );
	wp_trash_post( $car2 );
	$assert( 'publish' === get_post_status( $victim_del ), 'T1 trashing the car leaves another user\'s page published' );
	$assert( $own2 && 'trash' === get_post_status( $own2 ), 'T2 trashing the car trashes its own product' );
	wp_delete_post( $car2, true );
	$assert( null !== get_post( $victim_del ), 'D1 deleting the car does not delete another user\'s page' );
	$assert( $own2 && null === get_post( $own2 ), 'D2 deleting the car deletes its own product' );

	/* ── L. Ordinary flows ── */
	wp_set_current_user( $admin );
	$car3 = $track( wp_insert_post( array( 'post_type' => $cpt, 'post_status' => 'publish', 'post_title' => 'Admin car', 'post_author' => $admin ) ) );
	$own3 = (int) get_post_meta( $car3, 'link_wc_product', true );
	$assert( $own3 && 'product' === get_post_type( $own3 ) && $car3 === (int) get_post_meta( $own3, 'link_mpcrbm_id', true ), 'L1 publishing a car creates its linked hidden product' );
	$save_car( $car3, 'Admin car renamed' );
	$assert( 'Admin car renamed' === get_the_title( $own3 ) && array( $own3 ) === $own_product( $car3 ), 'L2 saving the car renames its own product, no duplicate' );
	$assert( $own3 === (int) MPCRBM_Hidden_Product::ensure_hidden_product( $car3 ), 'L3 ensure_hidden_product() returns the car\'s own product' );
	// A link to another car's product is not accepted as this car's product.
	$car4 = $track( wp_insert_post( array( 'post_type' => $cpt, 'post_status' => 'publish', 'post_title' => 'Second car', 'post_author' => $admin ) ) );
	$own4 = (int) get_post_meta( $car4, 'link_wc_product', true );
	update_post_meta( $car4, 'link_wc_product', $own3 );
	$got  = (int) MPCRBM_Hidden_Product::ensure_hidden_product( $car4 );
	$assert( $got && $got !== $own3 && $car4 === (int) get_post_meta( $got, 'link_mpcrbm_id', true ), 'L4 ensure_hidden_product() ignores a link to another car\'s product' );
	$assert( 'Admin car renamed' === get_the_title( $own3 ) && $car3 === (int) get_post_meta( $own3, 'link_mpcrbm_id', true ), 'L5 the other car\'s product is left alone' );
	// Restoring a trashed car and saving it brings back its own product, no duplicate.
	$car5 = $track( wp_insert_post( array( 'post_type' => $cpt, 'post_status' => 'publish', 'post_title' => 'Restored car', 'post_author' => $admin ) ) );
	$own5 = (int) get_post_meta( $car5, 'link_wc_product', true );
	wp_trash_post( $car5 );
	wp_untrash_post( $car5 );
	$save_car( $car5, 'Restored car' );
	$assert( $own5 && 'publish' === get_post_status( $own5 ) && array( $own5 ) === $own_product( $car5 ), 'L6 saving a restored car republishes its own product without a duplicate' );
	foreach ( $own_product( $car5 ) as $pid ) {
		$track( $pid );
	}
	foreach ( $own_product( $car4 ) as $pid ) {
		$track( $pid );
	}
	$track( $own4 );
	foreach ( array( $own_id, $own3 ) as $pid ) {
		$track( $pid );
	}
} finally {
	wp_set_current_user( 0 );
	$_POST = $_REQUEST = array();
	foreach ( array_unique( $created['posts'] ) as $id ) {
		if ( $id && get_post( $id ) ) {
			wp_delete_post( $id, true );
		}
	}
	require_once ABSPATH . 'wp-admin/includes/user.php';
	foreach ( $created['users'] as $id ) {
		if ( $id && ! is_wp_error( $id ) ) {
			wp_delete_user( $id );
		}
	}
}

if ( $failed ) {
	$msg = sprintf( '%d of %d checks failed.', $failed, $checks );
	getenv( 'CRM_TEST_SOFT' ) ? WP_CLI::warning( $msg ) : WP_CLI::error( $msg );
} else {
	WP_CLI::success( sprintf( '%d checks passed.', $checks ) );
}
