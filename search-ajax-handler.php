<?php
defined( 'ABSPATH' ) || exit;

function cooklook_mark_search_form( $form ) {
	return str_ireplace( '</form>', '<input type="hidden" name="cooklook_search_submit" value="1"></form>', $form );
}
add_filter( 'get_search_form', 'cooklook_mark_search_form' );

function cooklook_relevanssi_log_search( $log ) {
	// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read the AJAX route only to suppress preview logging.
	if ( wp_doing_ajax() && in_array( cooklook_request_text( $_REQUEST, 'action' ), array( 'ajax_search', 'relevanssi_live_search' ), true ) ) {
		return false;
	}
	return $log;
}
add_filter( 'relevanssi_ok_to_log', 'cooklook_relevanssi_log_search' );

function my_ajax_search() {
	cooklook_verify_ajax_nonce( 'cooklook_search' );
	$term = cooklook_request_text( $_POST, 'search' );
	if ( mb_strlen( $term ) < 2 || mb_strlen( $term ) > 120 ) {
		wp_die();
	}
	$args = array( 's' => $term, 'post_type' => 'recipe', 'post_status' => 'publish', 'has_password' => false, 'posts_per_page' => 5, 'no_found_rows' => true );
	if ( function_exists( 'relevanssi_do_query' ) ) {
		$query = new WP_Query();
		$query->parse_query( $args );
		relevanssi_do_query( $query );
	} else {
		$query = new WP_Query( $args );
	}
	$has_results = false;
	while ( $query->have_posts() ) {
		$query->the_post();
		$post = get_post();
		// Recheck visibility even when a search plugin changes the query.
		if ( 'recipe' === $post->post_type && 'publish' === $post->post_status && '' === $post->post_password ) {
			$has_results = true;
			get_template_part( 'template-parts/ajax-search-result-item' );
		}
	}
	if ( ! $has_results ) {
		echo '<p>' . esc_html__( 'Рецепты не найдены.', 'cooklook' ) . '</p>';
	}
	wp_reset_postdata();
	wp_die();
}
add_action( 'wp_ajax_ajax_search', 'my_ajax_search' );
add_action( 'wp_ajax_nopriv_ajax_search', 'my_ajax_search' );

function cooklook_record_search_selection() {
	if ( 'POST' !== cooklook_request_text( $_SERVER, 'REQUEST_METHOD' ) ) {
		wp_send_json_error( null, 405 );
	}
	cooklook_verify_ajax_nonce( 'cooklook_search' );
	// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- The recorder checks the original UTF-8 before sanitizing.
	$result = cooklook_record_search_term( wp_unslash( $_POST['search'] ?? '' ) );
	if ( false === $result ) {
		wp_send_json_error( null, 400 );
	}
	if ( is_wp_error( $result ) ) {
		wp_send_json_error( null, 503 );
	}
	wp_send_json_success( null );
}
add_action( 'wp_ajax_cooklook_select_search', 'cooklook_record_search_selection' );
add_action( 'wp_ajax_nopriv_cooklook_select_search', 'cooklook_record_search_selection' );
