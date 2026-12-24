<?php
/*
	* @Author 		magePeople
	* Copyright: 	mage-people.com
	*/
if (!defined('ABSPATH')) {
    die;
}
if (!class_exists('MPCRBM_Manage_Review')) {
    class MPCRBM_Manage_Review{
        public function __construct() {

            add_action('wp_ajax_mpcrbm_review_save', [ $this, 'mpcrbm_review_save_callback' ] );
            add_action('wp_ajax_nopriv_mpcrbm_review_save', [ $this, 'mpcrbm_review_save_callback' ] );

            // Edit/delete are privileged actions. They must NOT be exposed to
            // unauthenticated visitors: a guest has get_current_user_id() === 0
            // and guest reviews are stored with user_id === 0, so a "nopriv"
            // handler would let anyone edit/delete guest reviews with only the
            // public frontend nonce (CSRF token, not an authorization check).
            add_action('wp_ajax_mpcrbm_review_delete', [ $this, 'mpcrbm_review_delete_callback' ] );

            add_action('wp_ajax_mpcrbm_review_edit', [ $this, 'mpcrbm_review_edit_callback' ] );

            add_action( 'admin_init', [ $this, 'mpcrbm_clean_stored_reviews' ] );
        }

        /**
         * One-time pass over reviews saved before sanitize_review_text(): a review stored
         * as "< video …>" by an older version still turns into markup on the Comments
         * screen after the update. Reviews are plain text, so re-running the same filter
         * only drops such tags; ordinary text reads the same. Runs in batches of 200 on
         * admin requests until no car review contains "<", then records that it is done.
         */
        public function mpcrbm_clean_stored_reviews() {
            if ( (int) get_option( 'mpcrbm_review_text_rule', 0 ) >= 1 ) {
                return;
            }
            global $wpdb;
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- one-time migration.
            $rows = $wpdb->get_results(
                $wpdb->prepare(
                    "SELECT c.comment_ID, c.comment_content FROM {$wpdb->comments} c
                    INNER JOIN {$wpdb->posts} p ON p.ID = c.comment_post_ID
                    WHERE p.post_type = %s AND c.comment_type IN ('comment', '') AND c.comment_content LIKE %s
                    ORDER BY c.comment_ID ASC LIMIT 200",
                    MPCRBM_Function::get_cpt(),
                    '%' . $wpdb->esc_like( '<' ) . '%'
                )
            );
            $changed = 0;
            foreach ( (array) $rows as $row ) {
                $clean = self::sanitize_review_text( $row->comment_content );
                if ( $clean !== $row->comment_content ) {
                    // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- one-time migration; the comment cache is cleared below.
                    $wpdb->update( $wpdb->comments, array( 'comment_content' => $clean ), array( 'comment_ID' => (int) $row->comment_ID ), array( '%s' ), array( '%d' ) );
                    clean_comment_cache( (int) $row->comment_ID );
                    ++$changed;
                }
            }
            // Done when nothing is left to clean (or a batch changed nothing, so it cannot loop).
            if ( count( (array) $rows ) < 200 || 0 === $changed ) {
                update_option( 'mpcrbm_review_text_rule', 1 );
            }
        }

        /**
         * Review text as plain text, parsed the way WordPress later prints it.
         *
         * sanitize_textarea_field() removes tags with strip_tags(), which leaves "< video" (a
         * space or a control byte after "<") untouched. wp_kses_post(), which the admin
         * Comments screen runs on every comment, reads that as a real <video> tag, so a
         * review could carry markup past the old filter. kses with no allowed tags removes
         * anything kses would ever treat as a tag (and the control bytes) first.
         *
         * @param string $raw Unslashed review text.
         * @return string
         */
        public static function sanitize_review_text( $raw ) {
            return sanitize_textarea_field( wp_kses( (string) $raw, array() ) );
        }

        function mpcrbm_review_save_callback() {

            // Check nonce
            if( ! isset($_POST['mpcrbm_review_nonce']) ||
                ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['mpcrbm_review_nonce'] ) ), 'mpcrbm_review_nonce_action') ) {
                wp_send_json_error( array( 'message' => esc_html__( 'Nonce verification failed.', 'car-rental-manager' ) ) );
            }

            // Reviews are accepted only while car pages show the review form (same
            // setting and rule as templates/car-details/car_details.php).
            if ( 'yes' !== MPCRBM_Global_Function::get_settings( 'mpcrbm_general_settings', 'car_details_review_section' ) ) {
                wp_send_json_error( array( 'message' => esc_html__( 'Reviews are closed.', 'car-rental-manager' ) ) );
            }

            $post_id = isset( $_POST['post_id'] ) ? intval( wp_unslash( $_POST['post_id'] ) ) : '';
            $rating  = isset( $_POST['rating'] ) ? intval( wp_unslash( $_POST['rating'] ) ) : '';

            // Reviews belong to published cars only: this public endpoint must not add
            // comments to private, draft or non-car posts. Ratings are 1-5 stars
            // (0 / missing = no rating), so a crafted value can't skew a car's average.
            if ( ! $post_id || get_post_type( $post_id ) !== MPCRBM_Function::get_cpt() || 'publish' !== get_post_status( $post_id ) ) {
                wp_send_json_error( array( 'message' => esc_html__( 'Invalid car.', 'car-rental-manager' ) ) );
            }
            if ( '' !== $rating && ( $rating < 0 || $rating > 5 ) ) {
                wp_send_json_error( array( 'message' => esc_html__( 'Invalid rating.', 'car-rental-manager' ) ) );
            }

            // Record the author's user ID (0 for guests). This is what the
            // edit/delete ownership check relies on, so a logged-in author can
            // later manage their own review while guests remain non-owners.
            $current_user_id = get_current_user_id();

            $commentdata = [
                'comment_post_ID'      => $post_id,
                'comment_author'       => isset( $_POST['author'] ) ? sanitize_text_field( wp_unslash( $_POST['author'] ) ) : '',
                'comment_author_email' => isset( $_POST['email'] ) ? sanitize_email( wp_unslash( $_POST['email'] ) ) : '',
                'comment_author_url'   => '',
                'comment_content'      => isset( $_POST['comment'] ) ? self::sanitize_review_text( wp_unslash( $_POST['comment'] ) ) : '', // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- sanitize_review_text() is the sanitizer.
                'comment_type'         => 'comment',
                'comment_parent'       => 0,
                'user_id'              => $current_user_id,
            ];

            // WordPress's own comment pipeline, as its comment form uses it:
            // wp_allow_comment() sets the status from Settings > Discussion (manual
            // approval, previously approved author, disallowed words) and refuses
            // duplicates and floods; wp_filter_comment() runs pre_comment_content
            // (wp_filter_kses for anyone without unfiltered_html) before the insert.
            // wp_new_comment() expects slashed data, like wp_insert_comment().
            $comment_id = wp_new_comment( wp_slash( $commentdata ), true );

            if ( is_wp_error( $comment_id ) || ! $comment_id ) {
                $message = is_wp_error( $comment_id ) ? $comment_id->get_error_message() : __( 'Your review could not be saved.', 'car-rental-manager' );
                wp_send_json_error( array( 'message' => html_entity_decode( wp_strip_all_tags( $message ), ENT_QUOTES, 'UTF-8' ) ) );
            }

            if ( $rating ) {
                add_comment_meta( $comment_id, 'mpcrbm_review_rating', $rating );
            }

            $comment  = get_comment( $comment_id );
            $approved = $comment && '1' === (string) $comment->comment_approved;

            wp_send_json_success(
                array(
                    'approved' => $approved,
                    'message'  => $approved
                        ? __( 'Review submitted successfully!', 'car-rental-manager' )
                        : __( 'Thank you! Your review is awaiting moderation.', 'car-rental-manager' ),
                )
            );
        }

        function mpcrbm_review_edit_callback() {

            if(!isset($_POST['mpcrbm_review_nonce']) || !wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['mpcrbm_review_nonce'] ) ), 'mpcrbm_review_nonce_action')){
                wp_send_json_error('Nonce verification failed');
            }

            $comment_id = isset( $_POST['comment_id'] ) ? intval( wp_unslash( $_POST['comment_id'] ) ) : '';
            $new_content = isset( $_POST['comment_content'] ) ? self::sanitize_review_text( wp_unslash( $_POST['comment_content'] ) ) : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- sanitize_review_text() is the sanitizer.
            $comment = get_comment($comment_id);

            if(!$comment) wp_send_json_error('Comment not found');

            if( ! $this->mpcrbm_user_can_manage_review( $comment ) ){
                wp_send_json_error('You are not allowed to edit this review');
            }

            // wp_update_comment() expects slashed data (it unslashes before saving).
            wp_update_comment([
                'comment_ID' => $comment_id,
                'comment_content' => wp_slash( $new_content )
            ]);

            wp_send_json_success('Review updated');
        }
        function mpcrbm_review_delete_callback() {

            // Check nonce
            if(!isset($_POST['mpcrbm_review_nonce']) || !wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['mpcrbm_review_nonce'] ) ), 'mpcrbm_review_nonce_action')){
                wp_send_json_error('Nonce verification failed');
            }

            $comment_id = isset( $_POST['comment_id'] ) ? intval( wp_unslash( $_POST['comment_id'] ) ) : '';
            $comment = get_comment($comment_id);

            if(!$comment) wp_send_json_error('Comment not found');

            // Permission check: author or admin
            if( ! $this->mpcrbm_user_can_manage_review( $comment ) ){
                wp_send_json_error('You are not allowed to delete this review');
            }

            wp_delete_comment( $comment_id, true );

            wp_send_json_success('Review deleted');
        }

        /**
         * Authorization gate for editing/deleting a review comment.
         *
         * Returns true only when the current request comes from:
         *  - a comment moderator/administrator (moderate_comments capability), or
         *  - the logged-in author who actually owns the comment.
         *
         * Guests (user_id === 0) can never be owners: a logged-out visitor has
         * get_current_user_id() === 0, which must NOT be treated as owning the
         * many guest reviews that are also stored with user_id === 0. The public
         * frontend nonce only proves the request is same-origin, not who sent it.
         *
         * @param WP_Comment $comment Comment object being acted upon.
         * @return bool
         */
        private function mpcrbm_user_can_manage_review( $comment ) {

            // Moderators/admins may always manage reviews.
            if ( current_user_can( 'moderate_comments' ) ) {
                return true;
            }

            $current_user_id = get_current_user_id();
            $comment_user_id = isset( $comment->user_id ) ? intval( $comment->user_id ) : 0;

            // Must be a logged-in user who owns a comment that has a real owner.
            return $current_user_id > 0 && $comment_user_id > 0 && $current_user_id === $comment_user_id;
        }

    }

    new MPCRBM_Manage_Review();
}