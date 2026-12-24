<?php
/**
 * Car reviews are plain text, go through WordPress's comment pipeline, and cannot become
 * markup on the admin Comments screen.
 *
 * Regression for the Patchstack report "Car Rental Manager <= 1.5.11 Cross Site Scripting":
 * the public (nopriv) review action cleaned the text with sanitize_textarea_field() only,
 * forced comment_approved = 1 and saved it with wp_insert_comment(). strip_tags() leaves
 * "<\x0Bvideo" - and "< video" with a plain space - alone, while wp_kses_post() on the
 * Comments screen rebuilds both into a real <video><track label="..."> that the media
 * player turned into script.
 *
 * Run: wp eval-file wp-content/plugins/car-rental-manager/tests/review-comment-pipeline.php
 * Self-cleaning: fixture cars, their comments and the moderator user are deleted; the review
 * setting, the cleanup marker, request globals and the current user are restored.
 */
if ( ! defined( 'WP_CLI' ) || ! WP_CLI ) { exit( 1 ); }

$results   = array();
$check     = static function( $ok, $message ) use ( &$results ) { $results[] = array( (bool) $ok, $message ); };
$saved     = array( $_POST, $_REQUEST, $_SERVER['REMOTE_ADDR'] ?? null, get_current_user_id() );
$settings  = get_option( 'mpcrbm_general_settings', '' );
$rule      = get_option( 'mpcrbm_review_text_rule', null );
$cars      = array();
$users     = array();
$no_mail   = static function() { return true; };
$json_exit = static function() { return static function() { throw new UnderflowException( 'json-exit' ); }; };
add_filter( 'pre_wp_mail', $no_mail );
add_filter( 'wp_doing_ajax', '__return_true' );
add_filter( 'wp_die_ajax_handler', $json_exit );

// The report's payloads: a gap between "<" and the tag name that strip_tags() ignores.
$video = static function( $gap ) {
	return "<{$gap}video class=wp-video-shortcode width=300 height=100 src=/x.mp4><{$gap}track kind=subtitles srclang=en src=/x.vtt label=&lt;img/src/onerror=alert(1)&gt;><{$gap}/video>";
};
$markup = static function( $stored ) { return (bool) preg_match( '/<\s*(video|track|img|script)\b/i', wp_kses_post( $stored ) ); };

try {
	$handler = ( new ReflectionClass( 'MPCRBM_Manage_Review' ) )->newInstanceWithoutConstructor();
	update_option( 'mpcrbm_general_settings', array( 'car_details_review_section' => 'yes' ) );

	$car = wp_insert_post( array( 'post_type' => MPCRBM_Function::get_cpt(), 'post_status' => 'publish', 'post_title' => 'Review pipeline fixture' ), true );
	if ( is_wp_error( $car ) ) { throw new RuntimeException( 'Fixture car insert failed.' ); }
	$cars[] = $car;

	// ---- 1. The text filter: no gap variant survives as markup; plain text reads the same. ----
	if ( ! method_exists( 'MPCRBM_Manage_Review', 'sanitize_review_text' ) ) {
		$check( false, 'MPCRBM_Manage_Review::sanitize_review_text() exists.' );
	} else {
	foreach ( array( 'vertical tab' => "\x0B", 'space' => ' ', 'tab' => "\t", 'newline' => "\n", 'none' => '' ) as $name => $gap ) {
		$clean = MPCRBM_Manage_Review::sanitize_review_text( 'Hello ' . $video( $gap ) );
		$check( ! $markup( $clean ) && false === strpos( $clean, '<' ), sprintf( 'sanitize_review_text() leaves no tag for the %s variant (got %s).', $name, wp_json_encode( $clean ) ) );
	}
	$plain = "Great car, under 50 < 60 & clean.\nWould rent again.";
	$clean = MPCRBM_Manage_Review::sanitize_review_text( $plain );
	$check( html_entity_decode( $clean, ENT_QUOTES, 'UTF-8' ) === $plain, sprintf( 'Ordinary text, line breaks, "<" and "&" read the same after filtering (got %s).', wp_json_encode( $clean ) ) );
	}

	// ---- 2. The public AJAX action, as a visitor with no account. ----
	wp_set_current_user( 0 );
	$send = static function( array $fields, $ip ) use ( $handler, $car ) {
		$_SERVER['REMOTE_ADDR'] = $ip;
		$_POST = wp_slash( array_merge( array(
			'action'              => 'mpcrbm_review_save',
			'post_id'             => (string) $car,
			'rating'              => '5',
			'author'              => 'Ann Visitor',
			'email'               => 'ann@visitor.test',
			'comment'             => 'Nice car.',
			'mpcrbm_review_nonce' => wp_create_nonce( 'mpcrbm_review_nonce_action' ),
		), $fields ) );
		$_REQUEST = $_POST;
		ob_start();
		try { $handler->mpcrbm_review_save_callback(); } catch ( UnderflowException $e ) { unset( $e ); }
		return json_decode( (string) ob_get_clean(), true );
	};
	$latest = static function() use ( $car ) {
		$list = get_comments( array( 'post_id' => $car, 'status' => 'all', 'orderby' => 'comment_ID', 'order' => 'DESC', 'number' => 1 ) );
		return $list ? $list[0] : null;
	};

	$r = $send( array( 'author' => 'Ann VT', 'email' => 'vt@visitor.test', 'comment' => 'Hello ' . $video( "\x0B" ) ), '203.0.113.10' );
	$c = $latest();
	$check( ! empty( $r['success'] ) && $c && 'Ann VT' === $c->comment_author, 'A visitor can still send a review.' );
	$check( $c && '0' === (string) $c->comment_approved && false === $r['data']['approved'], sprintf( 'With default Discussion settings the visitor\'s review waits for moderation (status %s).', $c ? $c->comment_approved : '-' ) );
	$check( $c && ! $markup( $c->comment_content ), sprintf( 'The vertical-tab review is stored without markup (stored %s).', $c ? wp_json_encode( $c->comment_content ) : '-' ) );
	$check( 'Thank you! Your review is awaiting moderation.' === ( $r['data']['message'] ?? '' ), 'The visitor is told the review awaits moderation.' );
	$check( $c && '5' === (string) get_comment_meta( $c->comment_ID, 'mpcrbm_review_rating', true ), 'The star rating is saved with the review.' );

	$r = $send( array( 'author' => 'Ann Space', 'email' => 'space@visitor.test', 'comment' => 'Hello ' . $video( ' ' ) ), '203.0.113.11' );
	$c = $latest();
	$check( ! empty( $r['success'] ) && $c && 'Ann Space' === $c->comment_author && ! $markup( $c->comment_content ), sprintf( 'The plain-space review is stored without markup (stored %s).', $c ? wp_json_encode( $c->comment_content ) : '-' ) );

	$visible = wp_list_pluck( get_comments( array( 'post_id' => $car, 'status' => 'approve' ) ), 'comment_author' );
	$check( ! in_array( 'Ann VT', $visible, true ) && ! in_array( 'Ann Space', $visible, true ), 'Pending reviews are not listed on the car page (it lists approved reviews only).' );

	$r = $send( array( 'author' => 'Ann Space', 'email' => 'space@visitor.test', 'comment' => 'Hello ' . $video( ' ' ) ), '203.0.113.12' );
	$check( empty( $r['success'] ) && false !== stripos( (string) ( $r['data']['message'] ?? '' ), 'duplicate' ), sprintf( 'WordPress refuses a duplicate review (got %s).', wp_json_encode( $r['data'] ?? null ) ) );

	$r = $send( array( 'post_id' => '999999999' ), '203.0.113.13' );
	$check( empty( $r['success'] ) && 'Invalid car.' === ( $r['data']['message'] ?? '' ), 'A review for a post that is not a published car is refused.' );

	$r = $send( array( 'mpcrbm_review_nonce' => 'bad' ), '203.0.113.14' );
	$check( empty( $r['success'] ), 'A review without a valid nonce is refused.' );

	update_option( 'mpcrbm_general_settings', array( 'car_details_review_section' => 'no' ) );
	$r = $send( array( 'author' => 'Closed', 'email' => 'closed@visitor.test' ), '203.0.113.15' );
	$check( empty( $r['success'] ) && 'Reviews are closed.' === ( $r['data']['message'] ?? '' ), 'No review is accepted while the car page shows no review form.' );
	update_option( 'mpcrbm_general_settings', array( 'car_details_review_section' => 'yes' ) );

	// ---- 3. A moderator's review is published straight away (WordPress's own rule). ----
	$mod = wp_insert_user( array( 'user_login' => 'mpcrbm_mod_' . strtolower( wp_generate_password( 6, false ) ), 'user_pass' => wp_generate_password(), 'role' => 'editor', 'user_email' => 'mod-' . wp_generate_password( 6, false ) . '@example.test' ) );
	if ( is_wp_error( $mod ) ) { throw new RuntimeException( 'Fixture user insert failed.' ); }
	$users[] = $mod;
	wp_set_current_user( $mod );
	$r = $send( array( 'author' => 'Editor Ed', 'email' => 'ed@example.test', 'comment' => 'Checked the car myself.' ), '203.0.113.16' );
	$c = $latest();
	$check( ! empty( $r['success'] ) && true === $r['data']['approved'] && $c && '1' === (string) $c->comment_approved, 'A moderator\'s review is approved at once and the page reloads to show it.' );
	wp_set_current_user( 0 );

	// ---- 4. Reviews an older version already stored are cleaned once. ----
	$legacy = wp_insert_comment( array( 'comment_post_ID' => $car, 'comment_author' => 'Legacy', 'comment_content' => 'Hello ' . $video( "\x0B" ), 'comment_approved' => 1 ) );
	$other  = wp_insert_post( array( 'post_type' => 'post', 'post_status' => 'publish', 'post_title' => 'Review pipeline other post' ) );
	$cars[] = $other;
	$keep   = wp_insert_comment( array( 'comment_post_ID' => $other, 'comment_author' => 'Blog', 'comment_content' => 'Code <code>x</code>', 'comment_approved' => 1 ) );
	delete_option( 'mpcrbm_review_text_rule' );
	if ( method_exists( $handler, 'mpcrbm_clean_stored_reviews' ) ) { $handler->mpcrbm_clean_stored_reviews(); }
	$check( ! $markup( get_comment( $legacy )->comment_content ), sprintf( 'A review stored by an older version is cleaned (now %s).', wp_json_encode( get_comment( $legacy )->comment_content ) ) );
	$check( 'Code <code>x</code>' === get_comment( $keep )->comment_content, 'Comments on posts that are not cars are left alone.' );
	$check( 1 === (int) get_option( 'mpcrbm_review_text_rule' ), 'The cleanup records that it has run.' );

	// ---- 5. Media library and plugin admin assets only on the plugin's own screens. ----
	require_once ABSPATH . 'wp-admin/includes/screen.php';
	require_once ABSPATH . 'wp-admin/includes/class-wp-screen.php';
	$loader = ( new ReflectionClass( 'MPCRBM_Global_File_Load' ) )->newInstanceWithoutConstructor();
	$has_gate = method_exists( 'MPCRBM_Global_File_Load', 'is_plugin_admin_screen' );
	set_current_screen( 'edit-comments' );
	$check( $has_gate && ! MPCRBM_Global_File_Load::is_plugin_admin_screen( 'edit-comments.php' ), 'The Comments screen is not a plugin screen.' );
	$loader->admin_enqueue( 'edit-comments.php' );
	$check( ! wp_script_is( 'media-editor', 'enqueued' ) && ! wp_script_is( 'mpcrbm_global', 'enqueued' ), 'On Comments the plugin loads neither the media library nor its admin scripts.' );
	foreach ( array( 'edit-' . MPCRBM_Function::get_cpt(), MPCRBM_Function::get_cpt(), MPCRBM_Function::get_cpt() . '_page_mpcrbm_settings_page', 'edit-mpcrbm_locations' ) as $screen_id ) {
		set_current_screen( $screen_id );
		$check( $has_gate && MPCRBM_Global_File_Load::is_plugin_admin_screen(), "{$screen_id} is a plugin screen." );
	}
	$loader->admin_enqueue( 'edit.php' );
	$check( wp_script_is( 'media-editor', 'enqueued' ) && wp_script_is( 'mpcrbm_global', 'enqueued' ), 'On a plugin screen the media library and the plugin admin scripts still load.' );
} catch ( Throwable $e ) {
	$check( false, 'Unexpected ' . get_class( $e ) . ': ' . $e->getMessage() );
} finally {
	remove_filter( 'pre_wp_mail', $no_mail );
	remove_filter( 'wp_doing_ajax', '__return_true' );
	remove_filter( 'wp_die_ajax_handler', $json_exit );
	foreach ( $cars as $id ) {
		foreach ( get_comments( array( 'post_id' => $id, 'status' => 'all', 'fields' => 'ids' ) ) as $cid ) { wp_delete_comment( $cid, true ); }
		wp_delete_post( $id, true );
	}
	if ( $users ) {
		require_once ABSPATH . 'wp-admin/includes/user.php';
		foreach ( $users as $uid ) { wp_delete_user( $uid ); }
	}
	update_option( 'mpcrbm_general_settings', $settings );
	null === $rule ? delete_option( 'mpcrbm_review_text_rule' ) : update_option( 'mpcrbm_review_text_rule', $rule );
	list( $_POST, $_REQUEST ) = $saved;
	if ( null === $saved[2] ) { unset( $_SERVER['REMOTE_ADDR'] ); } else { $_SERVER['REMOTE_ADDR'] = $saved[2]; }
	wp_set_current_user( $saved[3] );
}

$failed = 0;
foreach ( $results as $row ) {
	WP_CLI::log( ( $row[0] ? 'PASS  ' : 'FAIL  ' ) . $row[1] );
	$failed += $row[0] ? 0 : 1;
}
if ( $failed ) {
	WP_CLI::error( sprintf( '%d of %d checks failed.', $failed, count( $results ) ) );
}
WP_CLI::success( sprintf( 'All %d checks passed.', count( $results ) ) );
