<?php
/**
 * wp --require=<file defining WP_ADMIN> eval-file /absolute/path/to/tests/booking-location-plain-text.php
 * Run with WooCommerce and Car Rental Manager active, on a site with at least one
 * published car (for example the plugin's demo cars). Its settings are copied to a
 * fixture car; nothing existing is changed.
 *
 * A booking's pick-up and return places must be branches (mpcrbm_locations terms) the
 * car serves; the order shows the branch name. Distance, duration and delivery /
 * collection addresses are stored as plain text, and orders placed before this check
 * show "<" + whitespace as text on the order screen (WooCommerce prints item meta
 * through wp_kses_post(), which would rebuild "< div ..." into markup).
 *
 * CRM_TEST_SOFT=1 logs every failure and keeps going.
 */
if (!defined('ABSPATH') || !defined('WP_CLI') || !WP_CLI) {
	exit;
}
if (!class_exists('MPCRBM_Woocommerce') || !function_exists('WC')) {
	WP_CLI::error('Activate WooCommerce and Car Rental Manager before running this test.');
}

$checks = 0;
$failed = 0;
$soft = (bool) getenv('CRM_TEST_SOFT');
$assert = static function ($condition, $message) use (&$checks, &$failed, $soft) {
	if (!$condition) {
		if (!$soft) {
			throw new RuntimeException($message);
		}
		$failed++;
		WP_CLI::log('FAIL ' . $message);
		return;
	}
	$checks++;
	WP_CLI::log('PASS ' . $message);
};
$has = static function ($name) {
	return method_exists('MPCRBM_Function', $name);
};

// The researcher's payload: "< div" survives sanitize_text_field(); kses rebuilds it.
$payload = '< div id="tagsdiv-post_tag">< /div>< div class="tagsdiv" id="x&quot;&gt;&lt;img src=x onerror=alert(document.domain)&gt;">< textarea class="the-tags">a< /textarea>< ul class="tagchecklist">< /ul>< /div>';
$is_markup = static function ($html) {
	return false !== stripos($html, '<div') || false !== stripos($html, '<textarea') || false !== stripos($html, '<img');
};

$template = get_posts(array('post_type' => MPCRBM_Function::get_cpt(), 'post_status' => 'publish', 'numberposts' => 1, 'fields' => 'ids', 'meta_key' => 'link_wc_product'));
if (!$template) {
	WP_CLI::error('No published car found. Import the demo cars first (Car Rental > Import Dummy Data).');
}
$template = (int) $template[0];

if (!taxonomy_exists('mpcrbm_locations')) {
	register_taxonomy('mpcrbm_locations', MPCRBM_Function::get_cpt());
}
$terms = array();
$term = static function ($name, $slug = '') use (&$terms) {
	$result = wp_insert_term($name, 'mpcrbm_locations', $slug ? array('slug' => $slug) : array());
	$id = is_wp_error($result) ? (int) $result->get_error_data('term_exists') : (int) $result['term_id'];
	$terms[] = $id;
	return get_term($id, 'mpcrbm_locations')->slug;
};
$posts = array();
$saved_option = get_option('mpcrbm_general_settings', null);
$cookies = $_COOKIE;

try {
	$suffix = strtolower(wp_generate_password(5, false));
	$north = $term('North & Co ' . $suffix, 'zz-north-' . $suffix);
	$south = $term('South ' . $suffix, 'zz-south-' . $suffix);
	$east = $term('East ' . $suffix, 'zz-east-' . $suffix);
	$airport = $term('مطار ' . $suffix);

	wp_set_current_user(1);
	$car = wp_insert_post(array('post_type' => MPCRBM_Function::get_cpt(), 'post_status' => 'draft', 'post_title' => 'Location fixture car'));
	$posts[] = $car;
	foreach (get_post_meta($template) as $key => $values) {
		if (in_array($key, array('link_wc_product', '_edit_lock', '_edit_last', '_thumbnail_id'), true)) {
			continue;
		}
		update_post_meta($car, $key, maybe_unserialize($values[0]));
	}
	delete_post_meta($car, 'mpcrbm_branch_enabled');
	delete_post_meta($car, 'mpcrbm_multi_location_enabled');
	update_post_meta($car, 'mpcrbm_terms_price_info', array(
		array('start_location' => $north, 'end_location' => $north),
		array('start_location' => $south, 'end_location' => $south),
		array('start_location' => $airport, 'end_location' => $airport),
	));
	$GLOBALS['wpdb']->update($GLOBALS['wpdb']->posts, array('post_status' => 'publish'), array('ID' => $car));
	clean_post_cache($car);
	$product = new WC_Product_Simple();
	$product->set_name('Location fixture car');
	$product->set_status('publish');
	$product->set_regular_price('0');
	$product->set_virtual(true);
	$product_id = $product->save();
	$posts[] = $product_id;
	update_post_meta($product_id, 'link_mpcrbm_id', $car);
	update_post_meta($car, 'link_wc_product', $product_id);

	/* ── 1. Places must be branches this car serves ─────────────────────────────── */
	if ($has('validate_booking_locations')) {
		$ok = MPCRBM_Function::validate_booking_locations($car, $north, $south);
		$assert(is_array($ok) && $north === $ok['start'] && $south === $ok['end'], 'places: two branches the car serves are accepted');
		$ok = MPCRBM_Function::validate_booking_locations($car, $airport, $airport);
		$assert(is_array($ok) && $airport === $ok['start'], 'places: a non-Latin (percent-encoded) branch slug is accepted');
		$ok = MPCRBM_Function::validate_booking_locations($car, '', '');
		$assert(is_array($ok) && '' === $ok['start'] && '' === $ok['end'], 'places: a booking without places stays possible');
		$ok = MPCRBM_Function::validate_booking_locations($car, $north, '');
		$assert(is_array($ok) && $north === $ok['start'] && '' === $ok['end'], 'places: a pick-up branch with no separate return is accepted');
		foreach (array('pick-up' => array($payload, $north), 'return' => array($north, $payload)) as $label => $pair) {
			$res = MPCRBM_Function::validate_booking_locations($car, $pair[0], $pair[1]);
			$assert(is_wp_error($res) && 'mpcrbm_location' === $res->get_error_code(), "places: markup as the $label place is refused");
		}
		$res = MPCRBM_Function::validate_booking_locations($car, 'no-such-branch', 'no-such-branch');
		$assert(is_wp_error($res), 'places: text that is not a branch is refused');
		$res = MPCRBM_Function::validate_booking_locations($car, $east, $east);
		$assert(is_wp_error($res), 'places: a branch this car does not serve is refused');
		update_option('mpcrbm_general_settings', array_merge((array) $saved_option, array('booking_with_out_location' => 'yes')));
		$ok = MPCRBM_Function::validate_booking_locations($car, $payload, $payload);
		$assert(is_array($ok) && '' === $ok['start'] && '' === $ok['end'], 'places: with "Booking Car Without Location" no place is kept');
		null === $saved_option ? delete_option('mpcrbm_general_settings') : update_option('mpcrbm_general_settings', $saved_option);
	} else {
		$assert(false, 'places: the plugin checks booking places against its branches');
	}

	/* ── 2. The booking request and the real cart (guest) ───────────────────────── */
	wp_set_current_user(0);
	wc_load_cart();
	$form = static function ($start, $end) use ($car, $product_id) {
		return array(
			'link_id' => $product_id,
			'post_id' => $car,
			'mpcrbm_date' => gmdate('Y-m-d', strtotime('+40 days')) . ' 10:00',
			'mpcrbm_return_date' => gmdate('Y-m-d', strtotime('+42 days')),
			'mpcrbm_return_time' => '10',
			'mpcrbm_car_quantity' => '1',
			'mpcrbm_start_place' => $start,
			'mpcrbm_end_place' => $end,
			'mpcrbm_transportation_type_nonce' => wp_create_nonce('mpcrbm_transportation_type_nonce'),
		);
	};
	$add = static function ($start, $end) use ($form, $product_id) {
		WC()->cart->empty_cart();
		wc_clear_notices();
		$_POST = $_REQUEST = $form($start, $end);
		try {
			$key = WC()->cart->add_to_cart($product_id, 1);
		} catch (Exception $e) {
			$key = false;
		}
		$_POST = $_REQUEST = array();
		return $key;
	};
	$_POST = $form($payload, $payload);
	$check = MPCRBM_Woocommerce::validate_booking_request($car);
	$_POST = array();
	$assert(is_wp_error($check) && 'mpcrbm_location' === $check->get_error_code(), 'request: the booking check refuses markup as a place (all booking modes run it)');
	$_POST = $form($north, $north);
	$check = MPCRBM_Woocommerce::validate_booking_request($car);
	$_POST = array();
	$assert(true === $check, 'request: a branch the car serves passes the booking check');

	$assert(false === $add($payload, $north), 'cart: a guest cannot add the car with markup as the pick-up place');
	$assert(false === $add($north, $payload), 'cart: a guest cannot add the car with markup as the return place');
	$_COOKIE['mpcrbm_distance_text'] = $payload;
	$_COOKIE['mpcrbm_duration_text'] = $payload;
	$key = $add($north, $south);
	$_COOKIE = $cookies;
	$line = $key ? WC()->cart->get_cart_item($key) : array();
	$assert($key && $north === $line['mpcrbm_start_place'] && $south === $line['mpcrbm_end_place'], 'cart: a booking between two branches is added with their slugs');
	$assert($key && false === strpos($line['mpcrbm_distance_text'] . $line['mpcrbm_duration_text'], '<'), 'cart: distance and duration cookies are stored as plain text');
	WC()->cart->empty_cart();

	/* ── 3. The order line, also for a cart filled before this check ───────────── */
	$wc = new MPCRBM_Woocommerce();
	if (method_exists($wc, 'order_item_display_meta_value')) {
		remove_filter('woocommerce_order_item_display_meta_value', array($wc, 'order_item_display_meta_value'), 10);
	}
	$order = wc_create_order();
	$posts[] = $order->get_id();
	$order_line = static function (array $values) use ($wc, $order, $product_id) {
		$item = new WC_Order_Item_Product();
		$item->set_product_id($product_id);
		$item->set_name('Location fixture car');
		$wc->checkout_create_order_line_item($item, 'k', $values, $order);
		$order->add_item($item);
		$order->save();
		return $item;
	};
	$shown = static function (WC_Order_Item $item) {
		$out = array();
		foreach ($item->get_all_formatted_meta_data() as $meta) {
			$out[trim(wp_strip_all_tags($meta->display_key))] = wp_kses_post(force_balance_tags($meta->display_value)); // As html-order-item-meta.php prints it.
		}
		return $out;
	};
	update_post_meta($car, 'mpcrbm_price_based', 'dynamic'); // Shows the distance/time rows too.
	$old_cart = array(
		'mpcrbm_id' => $car,
		'mpcrbm_date' => gmdate('Y-m-d', strtotime('+40 days')) . ' 10:00',
		'mpcrbm_start_place' => $payload,
		'mpcrbm_end_place' => $payload,
		'mpcrbm_distance_text' => $payload,
		'mpcrbm_duration_text' => $payload,
		'mpcrbm_delivery_fee' => 5,
		'mpcrbm_delivery_address' => $payload,
		'mpcrbm_car_quantity' => 1,
		'mpcrbm_tp' => 10,
		'mpcrbm_base_price' => 10,
	);
	$item = $order_line($old_cart);
	$display = $shown($item);
	$bad = array_filter($display, $is_markup);
	$assert(empty($bad), 'order line from an old cart: no meta value becomes markup on the order screen (' . implode(', ', array_keys($bad)) . ')');
	$assert('' === (string) $item->get_meta('_mpcrbm_start_place') && '' === (string) $item->get_meta('_mpcrbm_end_place'), 'order line from an old cart: a place that is not a branch is not stored');

	$good = $order_line(array_merge($old_cart, array('mpcrbm_start_place' => $north, 'mpcrbm_end_place' => $south, 'mpcrbm_distance_text' => '12 km', 'mpcrbm_duration_text' => '20 mins', 'mpcrbm_delivery_address' => "1 Main St & Co\nFlat 2")));
	$display = $shown($good);
	$pickup = '';
	foreach ($display as $label => $value) {
		if (0 === strpos($label, 'Pickup Location')) {
			$pickup = $value;
		}
	}
	$assert(false !== strpos($pickup, 'North &amp; Co') && false === strpos($pickup, $north), 'order line: the pick-up row shows the branch name');
	$assert($north === $good->get_meta('_mpcrbm_start_place') && $south === $good->get_meta('_mpcrbm_end_place'), 'order line: the branch slugs are kept for the booking record');
	$assert('12 km' === wp_strip_all_tags(implode('', array_intersect_key($display, array_flip(preg_grep('/^Approximate Distance/', array_keys($display)))))), 'order line: distance text is kept');
	update_post_meta($car, 'mpcrbm_price_based', 'manual');

	/* ── 4. Orders saved before the fix ───────────────────────────────────────── */
	$guard = method_exists($wc, 'order_item_display_meta_value');
	if ($guard) {
		add_filter('woocommerce_order_item_display_meta_value', array($wc, 'order_item_display_meta_value'), 10, 3);
	}
	$legacy = new WC_Order_Item_Product();
	$legacy->set_product_id($product_id);
	$legacy->set_name('Location fixture car');
	$legacy->add_meta_data('Pickup Location ', $payload);
	$legacy->add_meta_data('Price ', '<span class="woocommerce-Price-amount amount">10</span>');
	$legacy->add_meta_data('_mpcrbm_id', $car);
	$order->add_item($legacy);
	$order->save();
	$display = $shown($legacy);
	$assert(!$is_markup($display['Pickup Location'] ?? ''), 'saved order: stored "< div" text is shown as text');
	$assert(false !== strpos($display['Price'] ?? '', '<span class="woocommerce-Price-amount amount">'), 'saved order: the plugin\'s own price markup is unchanged');
	$other = new WC_Order_Item_Product();
	$other->set_name('Other product');
	$other->add_meta_data('Note', '< b>x');
	$order->add_item($other);
	$order->save();
	$assert($guard && 'kept' === $wc->order_item_display_meta_value('kept', (object) array('value' => '< b>x'), $other), 'saved order: lines of other products are left alone');
} finally {
	$_POST = $_REQUEST = array();
	$_COOKIE = $cookies;
	if (WC()->cart) {
		WC()->cart->empty_cart();
	}
	null === $saved_option ? delete_option('mpcrbm_general_settings') : update_option('mpcrbm_general_settings', $saved_option);
	wp_set_current_user(1);
	foreach ($posts as $id) {
		$order_obj = wc_get_order($id);
		if ($order_obj) {
			$order_obj->delete(true);
		} else {
			wp_delete_post($id, true);
		}
	}
	foreach ($terms as $id) {
		wp_delete_term($id, 'mpcrbm_locations');
	}
}

WP_CLI::log(sprintf('%d checks, %d passed, %d failed.', $checks + $failed, $checks, $failed));
if ($failed) {
	WP_CLI::error('Booking location checks failed.');
}
WP_CLI::success('Booking location checks passed.');
