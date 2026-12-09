<?php
require __DIR__ . '/bootstrap.php';
foreach ( array( 'inc/recipe-helpers.php', 'inc/recipe-query.php', 'inc/recipe-seo.php', 'inc/seo-metadata.php', 'functions-parts/recipe_rating.php', 'functions-parts/favorite_recipes.php', 'recipe_manager.php', 'inc/recipe-conflicts.php', 'recipe_importer.php', 'inc/template-functions.php', 'template-parts/schema.php' ) as $file ) {
	require dirname( __DIR__ ) . '/' . $file;
}
class WP_Term {
	public $term_id; public $parent;
	function __construct( $id, $parent ) { $this->term_id = $id; $this->parent = $parent; }
}
function get_term( $id, $taxonomy ) { return array( 1 => new WP_Term( 1, 0 ), 2 => new WP_Term( 2, 1 ), 3 => new WP_Term( 3, 2 ) )[ $id ] ?? null; }
function get_terms( $args ) {
	return array_values( array_filter( array( get_term( 1, 'recipe_category' ), get_term( 2, 'recipe_category' ), get_term( 3, 'recipe_category' ) ), function ( $term ) use ( $args ) { return $term->parent === $args['parent']; } ) );
}
function wp_generate_uuid4() {
	static $attempt = 0;
	return sprintf( '10000000-2000-4000-8000-%012x', ++$attempt );
}
function wp_date( $format, $timestamp = null ) { return gmdate( $format, $timestamp ?? time() ); }
function current_time( $type ) { return 'mysql' === $type ? '2026-03-02 12:00:00' : null; }
function wp_slash( $text ) { return addslashes( $text ); }
function is_admin() { return ! empty( $GLOBALS['test_recipe_admin'] ); }
test_case( 'Category dropdowns preserve accepted nested and parentless selections', function () {
	expect( wp_list_pluck( cooklook_recipe_category_choices( 0, 2 ), 'term_id' ) === array( 1, 2 ), 'Nested category cannot be selected after reload' );
	expect( wp_list_pluck( cooklook_recipe_category_choices( null, 2 ), 'term_id' ) === array( 2 ), 'Subcategory without parent cannot be restored' );
	expect( wp_list_pluck( cooklook_recipe_category_choices( 1, 3 ), 'term_id' ) === array( 2, 3 ), 'Accepted descendant disappeared from child choices' );
	expect( wp_list_pluck( cooklook_recipe_category_choices( 1, 2 ), 'term_id' ) === array( 2 ), 'Ordinary selected subcategory duplicated' );
	expect( wp_list_pluck( cooklook_recipe_category_choices( 0, 999 ), 'term_id' ) === array( 1 ), 'Unknown term was manufactured' );
	expect( cooklook_recipe_category_choices( null ) === array(), 'Empty subcategory list changed' );
} );
test_case( 'Filter aliases, malformed inputs and bounded ingredient lists', function () {
	$filters = cooklook_recipe_filters( array( 'recipe_category' => '12', 'recipe_subcategory' => '21', 'region' => array( 'bad' ), 'paged' => '-2', 'sort_by' => 'SQL', 'include_ingredients' => array( 'milk', array(), 'milk', 'egg' ) ) );
	expect( $filters['category_id'] === 12 && $filters['subcategory_id'] === 21, 'Legacy aliases lost' );
	expect( $filters['region'] === '' && $filters['paged'] === 1 && $filters['sort_by'] === 'date', 'Malformed scalar input accepted' );
	expect( $filters['include_ingredients'] === array( 'egg', 'milk' ), 'Ingredient normalization failed' );
	expect( count( cooklook_ingredient_slugs( range( 1, 100 ) ) ) === 20, 'Ingredient limit missing' );
} );
test_case( 'Sorting retains category, tag, region, ingredients and page', function () {
	foreach ( array( 'date', 'recipe_views', 'recipe_time' ) as $sort ) {
		$args = cooklook_recipe_query_args( cooklook_recipe_filters( array( 'category_id' => 1, 'subcategory_id' => 2, 'region' => 'Русская', 'include_ingredients' => 'milk,egg', 'exclude_ingredients' => array( 'nuts' ), 'paged' => 3, 'sort_by' => $sort ) ), array( 'current_category' => 9, 'current_tag' => 'soup' ) );
		expect( $args['paged'] === 3 && $args['post_status'] === 'publish' && $args['has_password'] === false, 'Page or visibility lost' );
		expect( count( $args['tax_query'] ) === 7 && $args['cooklook_recipe_region'] === 'Русская', 'Filters lost by sort' );
		expect( $args['tax_query'][3]['terms'] === 'soup' && $args['tax_query'][4]['operator'] === 'AND', 'Tag context or ingredient AND lost' );
	}
} );
test_case( 'Numeric ordering retains recipes with missing metadata', function () {
	$query = new WP_Query( array( 'cooklook_sort_meta' => '_recipe_time' ) );
	$clauses = cooklook_recipe_sort_clauses( array( 'join' => '', 'orderby' => '' ), $query );
	expect( strpos( $clauses['join'], 'LEFT JOIN' ) !== false && strpos( $clauses['orderby'], 'ASC' ) !== false, 'Missing values excluded or wrong order' );
} );
test_case( 'Collection constraints remain in the full paginated catalog with every sort', function () {
	foreach ( array( 'date', 'recipe_views', 'recipe_time' ) as $sort ) {
		$args = cooklook_recipe_query_args( cooklook_recipe_filters( array( 'category_id' => 1, 'include_ingredients' => array( 'egg' ), 'exclude_ingredients' => array( 'nuts' ), 'paged' => 2, 'sort_by' => $sort ) ), array( 'current_collection' => 77 ) );
		$collections = array_values( array_filter( $args['tax_query'], function ( $clause ) { return is_array( $clause ) && 'recipe_collection' === $clause['taxonomy']; } ) );
		expect( count( $collections ) === 1 && $collections[0]['terms'] === 77 && false === $collections[0]['include_children'], 'Collection scope lost or widened to another collection' );
		expect( 'AND' === $args['tax_query']['relation'] && 2 === $args['paged'] && 11 === $args['posts_per_page'], 'Collection became a ten-recipe list or lost pagination' );
		expect( 5 === count( $args['tax_query'] ) && 'publish' === $args['post_status'] && false === $args['has_password'], 'Facets or public visibility lost within collection' );
	}
} );
test_case( 'All cards survive advertising and post data is restored', function () {
	$query = new WP_Query(); $query->posts = range( 1, 11 ); $GLOBALS['test_rendered'] = array(); $GLOBALS['test_reset'] = false;
	cooklook_render_recipes( $query, true );
	$counts = array_count_values( $GLOBALS['test_rendered'] );
	expect( $counts['template-parts/recipe-loop-item'] === 11 && $counts['template-parts/recipe-loop-item-adv'] === 3, 'Ad replaced a recipe' );
	expect( $GLOBALS['test_reset'], 'Post data not restored' );
} );
test_case( 'Empty recipes produce safe descriptions and arrays', function () {
	expect( cooklook_recipe_description( 42 ) === '' && cooklook_recipe_rows( 42, 'recipe_step' ) === array(), 'Empty recipe not safe' );
	$GLOBALS['test_meta'][42]['_recipe_step'] = array( array( 'recipe_step_text' => '<b>First</b> second third' ) );
	expect( cooklook_recipe_description( 42, 2 ) === 'First second …', 'Step fallback failed' );
} );
test_case( 'Vote transitions are idempotent and never become negative', function () {
	expect( cooklook_vote_transition( 'like', 'like', 10, 2 )['likes'] === 10, 'Duplicate like increments counter' );
	expect( cooklook_vote_transition( 'none', 'remove_like', 10, 2 )['likes'] === 10, 'Removing absent vote changes counter' );
	$vote = cooklook_vote_transition( 'like', 'dislike', 10, 2 );
	expect( $vote['likes'] === 9 && $vote['dislikes'] === 3, 'Switching votes corrupts totals' );
	expect( cooklook_vote_transition( 'like', 'remove_like', 0, 0 )['likes'] === 0, 'Negative counter' );
} );
test_case( 'AJAX repeated vote, switch and removal preserve other votes', function () {
	$GLOBALS['test_users'][7]['user_votes'] = array( 99 => 'like' );
	$_POST = array( 'recipe_id' => '42', 'vote_type' => 'like' );
	expect( response_from( 'update_user_vote' )->success, 'Vote failed' );
	expect( response_from( 'update_user_vote' )->data['likes'] === 11, 'Repeat was not idempotent' );
	$_POST['vote_type'] = 'dislike'; $reply = response_from( 'update_user_vote' );
	expect( $reply->data['likes'] === 10 && $reply->data['dislikes'] === 3, 'Switch failed' );
	$_POST['vote_type'] = 'remove_dislike'; $reply = response_from( 'update_user_vote' );
	expect( $reply->data['user_vote'] === 'none' && $reply->data['dislikes'] === 2, 'Remove failed' );
	expect( get_user_meta( 7, 'user_votes', true )[99] === 'like' && ! $GLOBALS['wpdb']->locks, 'Other votes lost or lock leaked' );
} );
test_case( 'Guests, invalid nonces and non-recipes cannot vote', function () {
	$_POST = array( 'recipe_id' => 42, 'vote_type' => 'like' );
	$GLOBALS['test_user_id'] = 0; expect( response_from( 'update_user_vote' )->status === 401, 'Guest vote allowed' );
	$GLOBALS['test_user_id'] = 7; $_REQUEST['nonce'] = array( 'bad' ); expect( response_from( 'update_user_vote' )->status === 403, 'Array nonce accepted' );
	$_REQUEST['nonce'] = 'test-valid'; $GLOBALS['test_posts'][42]->post_type = 'page'; expect( response_from( 'update_user_vote' )->status === 404, 'Non-recipe vote allowed' );
} );
test_case( 'Vote database failure rolls back and releases locks', function () {
	$_POST = array( 'recipe_id' => 42, 'vote_type' => 'like' ); $GLOBALS['test_fail_meta'] = '_recipe_likes';
	expect( response_from( 'update_user_vote' )->status === 500, 'Failure reported as success' );
	expect( get_user_vote_meta( 7, 42 ) === 'none' && get_post_meta( 42, '_recipe_likes' ) === 10 && ! $GLOBALS['wpdb']->locks, 'Rollback failed' );
	$GLOBALS['wpdb']->busy = true; expect( response_from( 'update_user_vote' )->status === 409, 'Busy write not rejected' );
} );
test_case( 'Favorites add/remove is idempotent and isolated by account', function () {
	$GLOBALS['wpdb']->favorites = array();
	$_POST = array( 'recipe_id' => 42, 'favorite' => '1' );
	response_from( 'add_to_favorites' ); response_from( 'add_to_favorites' );
	expect( count( $GLOBALS['wpdb']->favorites ) === 1, 'Duplicate favorite created' );
	$GLOBALS['test_user_id'] = 8; $_POST['favorite'] = '0'; response_from( 'add_to_favorites' );
	expect( count( $GLOBALS['wpdb']->favorites ) === 1, 'Other account favorite removed' );
	$GLOBALS['test_user_id'] = 7; response_from( 'add_to_favorites' );
	expect( ! $GLOBALS['wpdb']->favorites, 'Favorite not removed' );
	expect( cooklook_favorite_ids( 0 ) === array(), 'Guest favorites exposed' );
} );
test_case( 'Step editing preserves images, row types and omitted times', function () {
	$GLOBALS['test_posts'][42]->post_status = 'draft';
	$GLOBALS['test_meta'][42]['_recipe_time'] = 45; $GLOBALS['test_meta'][42]['_recipe_prep'] = 15;
	$GLOBALS['test_meta'][42]['_recipe_step'] = array( array( '_type' => '_', 'recipe_step_text' => 'old', 'recipe_step_image' => 'https://example.test/a.jpg' ) );
	$_POST = array( 'recipe_id' => 42, 'steps_texts' => array( 'New text' ) );
	expect( response_from( 'save_recipe_steps' )->success, 'Save failed' );
	$step = carbon_get_post_meta( 42, 'recipe_step' )[0];
	expect( $step['recipe_step_image'] === 'https://example.test/a.jpg' && $step['_type'] === '_', 'Step image or type lost' );
	expect( carbon_get_post_meta( 42, 'recipe_time' ) === 45 && carbon_get_post_meta( 42, 'recipe_prep' ) === 15, 'Omitted time erased' );
	expect( get_post_status( 42 ) === 'publish', 'Recipe not published' );
} );
test_case( 'Manager validates all fields before writing and blocks stale drafts', function () {
	$GLOBALS['test_posts'][42]->post_status = 'draft';
	$_POST = array( 'recipe_id' => 42, 'steps_texts' => array( 'New text' ), 'recipe_time' => '-1' );
	expect( response_from( 'save_recipe_steps' )->status === 400 && carbon_get_post_meta( 42, 'recipe_step' ) === '', 'Invalid time caused partial write' );
	expect( '' === cooklook_manager_last_publication(), 'Rejected input was recorded as a publication attempt' );
	$GLOBALS['test_caps']['manage_options'] = false; expect( response_from( 'get_random_draft_recipe' )->status === 403, 'Draft disclosed to subscriber' );
	$GLOBALS['test_caps']['manage_options'] = true; $_POST['recipe_time'] = '15'; $GLOBALS['test_posts'][42]->post_status = 'publish'; expect( response_from( 'save_recipe_steps' )->status === 409, 'Published recipe overwritten' );
} );
test_case( 'Manager recovers the previous publication from its saved attempt', function () {
	global $wpdb;
	$draft = $GLOBALS['test_posts'][42];
	$draft->post_title = 'Пирожки с яблоками';
	expect( '' === cooklook_manager_last_publication(), 'Old published recipe was mistaken for a confirmed attempt' );

	$draft->post_status = 'draft';
	$_POST = array( 'recipe_id' => 42, 'steps_texts' => array( 'Bake the pies' ) );
	expect( response_from( 'save_recipe_steps' )->success, 'Publication failed' );

	// A later page load can recover the result without using the POST response.
	$_POST = array();
	$receipt = cooklook_manager_last_publication();
	expect( false !== strpos( $receipt, 'Рецепт опубликован.' ) && false !== strpos( $receipt, '42' ) && false !== strpos( $receipt, $draft->post_title ), 'Publication receipt unavailable on the next page load' );
	$attempt = get_user_meta( 7, $wpdb->prefix . 'cooklook_manager_last_publication', true );
	expect( $attempt['token'] === get_post_meta( 42, '_cooklook_manager_publication_attempt', true ), 'Publication was not linked to the accepted attempt' );

	$GLOBALS['test_user_id'] = 8;
	expect( '' === cooklook_manager_last_publication(), 'Previous attempt was exposed to another account' );
	$GLOBALS['test_user_id'] = 7;
	$GLOBALS['test_caps']['edit_post'] = false;
	expect( '' === cooklook_manager_last_publication(), 'Receipt bypassed the recipe edit permission' );
	$GLOBALS['test_caps']['edit_post'] = true;

	$prefix = $wpdb->prefix;
	try {
		$wpdb->prefix = 'wp_2_';
		expect( '' === cooklook_manager_last_publication(), 'Previous attempt was exposed to another site' );
	} finally {
		$wpdb->prefix = $prefix;
	}

	$draft->post_status = 'draft';
	$receipt = cooklook_manager_last_publication();
	expect( false === strpos( $receipt, 'Рецепт опубликован.' ) && false !== strpos( $receipt, '42' ), 'An unpublished recipe was still reported as confirmed' );
	$draft->post_status = 'publish';
	update_post_meta( 42, '_cooklook_manager_publication_attempt', 'another-attempt' );
	$receipt = cooklook_manager_last_publication();
	expect( false === strpos( $receipt, 'Рецепт опубликован.' ) && false !== strpos( $receipt, '42' ), 'An unrelated publication was attributed to the original attempt' );
} );
test_case( 'Manager loads successive drafts with real ingredients and reports the end of a pass', function () {
	$draft = $GLOBALS['test_posts'][42];
	$draft->post_status = 'draft';
	$GLOBALS['test_meta'][42]['_ingridients'] = array( array( 'ingridient_name' => 'Яйцо', 'ingridient_value' => '1 шт.' ) );
	$GLOBALS['test_terms'][42]['recipe_tags'] = array( (object) array( 'name' => 'Пирожки' ) );
	$GLOBALS['test_query_result'] = function ( $query ) use ( $draft ) {
		expect( 'ID' === $query->get( 'orderby' ) && 'ASC' === $query->get( 'order' ), 'Draft order is unstable' );
		$where = cooklook_manager_draft_after_id( 'WHERE 1=1', $query );
		if ( $query->get( 'cooklook_manager_after_id' ) ) {
			expect( 'WHERE 1=1 AND wp_posts.ID > 42' === $where, 'Query can return the skipped draft' );
			return array();
		}
		expect( 'WHERE 1=1' === $where, 'Initial query incorrectly restricts IDs' );
		return array( $draft );
	};
	$_POST['after_id'] = '0';
	$response = response_from( 'get_random_draft_recipe' );
	expect( $response->success && $response->data['ID'] === 42, 'Initial draft did not load' );
	expect( array( 'Яйцо 1 шт.' ) === $response->data['ingredients'], 'Tags were shown in place of ingredients' );
	$_POST['after_id'] = '42';
	$response = response_from( 'get_random_draft_recipe' );
	expect( $response->success && true === $response->data['pass_complete'], 'Earlier drafts were reported as an empty queue' );
	$GLOBALS['test_query_result'] = function () { return array(); };
	$response = response_from( 'get_random_draft_recipe' );
	expect( ! $response->success && 'Нет подходящих черновиков.' === $response->data, 'Empty queue was not distinguished from end of pass' );
} );
test_case( 'Conflicting drafts leave the review queue, including the legacy random selection', function () {
	$draft = $GLOBALS['test_posts'][42];
	$draft->post_status = 'draft';
	$reason = 'Шаг упоминает отсутствующий ингредиент.';
	$_POST = array( 'recipe_id' => 42, 'decision' => 'flag', 'reason' => $reason );
	expect( response_from( 'cooklook_set_recipe_conflict' )->success, 'Could not flag draft' );
	unset( $GLOBALS['test_meta'][42]['_thumbnail_id'] );
	$GLOBALS['test_query_result'] = function ( $query ) use ( $draft ) {
		$clauses = $query->get( 'meta_query' );
		expect( 'draft' === $query->get( 'post_status' ) && 'recipe' === $query->get( 'post_type' ), 'Queue exposes other posts' );
		expect( '_cooklook_recipe_conflict' === $clauses[0]['key'], 'Query does not filter held recipes' );
		if ( 'NOT EXISTS' === $clauses[0]['compare'] ) {
			expect( 'rand' === $query->get( 'orderby' ) && '_thumbnail_id' === $clauses[1]['key'], 'Legacy draft query lost its ordering or image filter' );
			return array();
		}
		expect( 'EXISTS' === $clauses[0]['compare'] && 1 === count( $clauses ), 'Flagged recipe with no image excluded' );
		return $query->get( 'cooklook_manager_after_id' ) ? array() : array( $draft );
	};
	$_POST = array();
	expect( ! response_from( 'get_random_draft_recipe' )->success, 'Flagged recipe remained in the default queue' );
	$_POST = array( 'queue' => 'conflicts', 'after_id' => 0 );
	$held = response_from( 'get_random_draft_recipe' )->data;
	expect( 42 === $held['ID'] && $reason === $held['conflict_reason'], 'Separate queue omitted the flagged draft or its reason' );
	$_POST['after_id'] = 42;
	expect( true === response_from( 'get_random_draft_recipe' )->data['pass_complete'], 'Conflict queue cannot restart its own pass' );
} );
test_case( 'A hold blocks stale publication before writing and resolving only returns the draft to review', function () {
	$GLOBALS['test_posts'][42]->post_status = 'draft';
	$reason = 'Молоко: «100 мл» или "1 л"?';
	$flag = array( 'recipe_id' => 42, 'decision' => 'flag', 'reason' => wp_slash( '<b>' . $reason . '</b>' ) );
	$_POST = $flag;
	expect( response_from( 'cooklook_set_recipe_conflict' )->success && $reason === cooklook_recipe_conflict_reason( 42 ), 'Sanitized reason was not persisted' );
	expect( response_from( 'cooklook_set_recipe_conflict' )->success, 'Retried flag failed' );
	$_POST['reason'] = 'Другая причина';
	expect( 409 === response_from( 'cooklook_set_recipe_conflict' )->status && $reason === cooklook_recipe_conflict_reason( 42 ), 'Competing flag overwrote the earlier review' );
	$_POST = array( 'recipe_id' => 42, 'steps_texts' => array( 'New text' ), 'recipe_time' => 25 );
	$before = $GLOBALS['test_meta'];
	$reply = response_from( 'save_recipe_steps' );
	expect( 409 === $reply->status && 'conflict_flagged' === $reply->data['code'], 'Held recipe publication was accepted' );
	expect( $before === $GLOBALS['test_meta'] && '' === cooklook_manager_last_publication() && 'draft' === get_post_status( 42 ), 'Rejected publication modified the recipe' );
	$_POST = array( 'recipe_id' => 42, 'decision' => 'resolve', 'expected_reason' => 'Устаревшая причина' );
	expect( 409 === response_from( 'cooklook_set_recipe_conflict' )->status && $reason === cooklook_recipe_conflict_reason( 42 ), 'A stale review cleared the reason' );
	$_POST['expected_reason'] = wp_slash( $reason );
	expect( response_from( 'cooklook_set_recipe_conflict' )->success && response_from( 'cooklook_set_recipe_conflict' )->success, 'Resolving a hold was not idempotent' );
	expect( '' === cooklook_recipe_conflict_reason( 42 ) && 'draft' === get_post_status( 42 ), 'Clearing the mark published a recipe or left it held' );
	$_POST = array( 'recipe_id' => 42, 'steps_texts' => array( 'Corrected text' ) );
	expect( response_from( 'save_recipe_steps' )->success && 'publish' === get_post_status( 42 ), 'Corrected draft no longer publishes normally' );
} );
test_case( 'Holding a recipe requires a current draft, permissions and a persisted change', function () {
	$_POST = array( 'recipe_id' => 42, 'decision' => 'flag' );
	expect( 409 === response_from( 'cooklook_set_recipe_conflict' )->status && 'publish' === get_post_status( 42 ), 'Previously published recipe was held or unpublished' );
	$GLOBALS['test_posts'][42]->post_status = 'draft';
	$GLOBALS['test_caps']['edit_post'] = false;
	expect( 403 === response_from( 'cooklook_set_recipe_conflict' )->status, 'Holding skipped edit permission' );
	$GLOBALS['test_caps']['edit_post'] = true;
	$_REQUEST['nonce'] = 'expired';
	expect( 403 === response_from( 'cooklook_set_recipe_conflict' )->status, 'Holding skipped nonce' );
	$_REQUEST['nonce'] = 'test-valid';
	$GLOBALS['wpdb']->busy = true;
	expect( 409 === response_from( 'cooklook_set_recipe_conflict' )->status, 'Holding ignored content lock' );
	$GLOBALS['wpdb']->busy = false;
	$GLOBALS['test_fail_meta'] = '_cooklook_recipe_conflict';
	expect( 500 === response_from( 'cooklook_set_recipe_conflict' )->status && '' === cooklook_recipe_conflict_reason( 42 ), 'Failed hold reported as successful' );
	expect( response_from( 'cooklook_set_recipe_conflict' )->success && '' !== cooklook_recipe_conflict_reason( 42 ), 'Holding without a note did not store a mark' );
	$_POST['decision'] = 'resolve';
	$GLOBALS['test_fail_meta'] = '_cooklook_recipe_conflict';
	expect( 500 === response_from( 'cooklook_set_recipe_conflict' )->status && '' !== cooklook_recipe_conflict_reason( 42 ), 'Failed removal lost the hold' );
} );
test_case( 'Native publication and scheduling honor an editorial hold without changing other recipes', function () {
	$post = $GLOBALS['test_posts'][42];
	$post->post_status = 'draft';
	$post->post_date = '2026-03-01 10:00:00';
	$post->post_date_gmt = '2026-03-01 07:00:00';
	$guard = $GLOBALS['test_filters']['wp_insert_post_data'][99];
	foreach ( array( false, true ) as $held ) {
		if ( $held ) { update_post_meta( 42, '_cooklook_recipe_conflict', 'Сверить состав' ); }
		foreach ( array( 'publish', 'future' ) as $target ) {
			$data = array( 'post_type' => 'recipe', 'post_status' => $target, 'post_date' => '2027-01-01 12:00:00', 'post_date_gmt' => '2027-01-01 09:00:00', 'post_title' => 'Исправленное название' );
			$expected = $data;
			if ( $held ) {
				$expected['post_status'] = 'draft';
				$expected['post_date'] = $post->post_date;
				$expected['post_date_gmt'] = $post->post_date_gmt;
			}
			expect( $expected === $guard( $data, array( 'ID' => 42 ) ), 'Native ' . $target . ' decision or dates were wrong' );
			$release = $GLOBALS['test_filters']['post_updated'][0];
			$release( 99 );
			expect( ! empty( $GLOBALS['wpdb']->locks ), 'An unrelated update prematurely released the publication lock' );
			$release( 42 );
			expect( ! $GLOBALS['wpdb']->locks && ! isset( $GLOBALS['test_filters']['shutdown'][0] ), 'Post update leaked the native publication lock' );
		}
	}
	$data = array( 'post_type' => 'page', 'post_status' => 'publish' );
	expect( $data === $guard( $data, array( 'ID' => 42 ) ) && ! $GLOBALS['wpdb']->locks, 'Unrelated post type intercepted' );
	$data = array( 'post_type' => 'recipe', 'post_status' => 'trash' );
	expect( $data === $guard( $data, array( 'ID' => 42 ) ) && ! $GLOBALS['wpdb']->locks, 'A held recipe could not be trashed' );
} );
test_case( 'The admin filter preserves existing clauses and sorting includes every recipe in both directions', function () {
	$query = new class extends WP_Query {
		function set( $key, $value ) { $this->query_vars[ $key ] = $value; }
		function is_main_query() { return true; }
	};
	$preset = array( 'relation' => 'OR', array( 'key' => '_foo', 'value' => 'x' ), array( 'key' => '_bar', 'value' => 'y' ) );
	$query->set( 'post_type', 'recipe' );
	$query->set( 'orderby', 'cooklook_review' );
	$query->set( 'meta_query', $preset );
	$GLOBALS['pagenow'] = 'edit.php';
	$_GET['cooklook_review'] = 'conflicts';
	cooklook_recipe_conflict_list_query( $query );
	expect( $preset === $query->get( 'meta_query' ) && '' === $query->get( 'cooklook_sort_by_conflict' ), 'Public query was filtered' );
	$GLOBALS['test_recipe_admin'] = true;
	try {
		cooklook_recipe_conflict_list_query( $query );
		expect( array( array( 'key' => '_cooklook_recipe_conflict', 'compare' => 'EXISTS' ), $preset ) === $query->get( 'meta_query' ), 'Existing OR group was overwritten or widened' );
		expect( true === $query->get( 'cooklook_sort_by_conflict' ), 'Sorting was not enabled in the admin list' );
		foreach ( array( 'ASC' => array( 9, 8, 10, 7 ), 'DESC' => array( 10, 7, 9, 8 ) ) as $order => $ids ) {
			$query->set( 'order', $order );
			$sql = cooklook_recipe_conflict_orderby( '', $query );
			expect( false !== strpos( $sql, 'EXISTS' ) && false !== strpos( $sql, $order . ', wp_posts.ID DESC' ), 'Unstable or inverted sort' );
			if ( class_exists( 'PDO' ) && in_array( 'sqlite', PDO::getAvailableDrivers(), true ) ) {
				$db = new PDO( 'sqlite::memory:' );
				$fixture = "WITH wp_posts (ID) AS (VALUES (7),(8),(9),(10)), wp_postmeta (post_id,meta_key) AS (VALUES (7,'_cooklook_recipe_conflict'),(9,'unrelated'),(10,'_cooklook_recipe_conflict'),(10,'_cooklook_recipe_conflict')) SELECT ID FROM wp_posts ORDER BY ";
				expect( $ids === array_map( 'intval', $db->query( $fixture . $sql )->fetchAll( PDO::FETCH_COLUMN ) ), 'Sorting lost unmarked posts or duplicated rows: ' . $order );
			}
		}
	} finally {
		unset( $GLOBALS['test_recipe_admin'], $GLOBALS['pagenow'] );
	}
} );
test_case( 'CSV parses BOM, quoted commas and rows longer than 1000 bytes', function () {
	$path = tempnam( sys_get_temp_dir(), 'cooklook-test-' );
	try {
		$text = str_repeat( 'Длинный шаг, ', 200 );
		$handle = fopen( $path, 'wb' ); fwrite( $handle, "\xEF\xBB\xBF" ); fputcsv( $handle, array( 'recipe_id', 'steps_texts' ), ',', '"', '' ); fputcsv( $handle, array( 'external-42', $text ), ',', '"', '' ); fclose( $handle );
		$rows = cooklook_read_recipe_csv( $path );
		expect( ! is_wp_error( $rows ) && $rows[0]['steps_texts'] === $text, 'Long quoted row truncated' );
		file_put_contents( $path, "recipe_id,recipe_id\n42,42\n" ); expect( is_wp_error( cooklook_read_recipe_csv( $path ) ), 'Duplicate header accepted' );
		file_put_contents( $path, "recipe_id,steps_texts\n42,text,extra\n" ); expect( is_wp_error( cooklook_read_recipe_csv( $path ) ), 'Malformed row accepted' );
	} finally { unlink( $path ); }
} );
test_case( 'CSV uses production ingredient keys and preserves step images', function () {
	$GLOBALS['test_meta'][42]['_recipe_step'] = array( array( 'recipe_step_image' => 'https://example.test/step.jpg', 'recipe_step_text' => 'old' ) );
	$result = cooklook_import_recipe_row( array( 'recipe_id' => 'external-42', 'ingredients_names' => 'Milk | Egg', 'ingredients_quantities' => '100 ml | 1', 'steps_texts' => 'Mix' ) );
	expect( $result === 42, 'Import failed' );
	expect( carbon_get_post_meta( 42, 'ingridients' )[0]['ingridient_name'] === 'Milk' && carbon_get_post_meta( 42, 'ingredients' ) === '', 'Wrong ingredient schema' );
	expect( carbon_get_post_meta( 42, 'recipe_step' )[0]['recipe_step_image'] === 'https://example.test/step.jpg', 'Image erased on import' );
	$before = $GLOBALS['test_meta'];
	$result = cooklook_import_recipe_row( array( 'recipe_id' => 'external-42', 'ingredients_names' => 'Milk | Egg', 'ingredients_quantities' => '1' ) );
	expect( is_wp_error( $result ) && $GLOBALS['test_meta'] === $before, 'Invalid row partially saved' );
} );
test_case( 'Unauthorized import fails before accessing uploaded files', function () {
	$GLOBALS['test_caps']['manage_options'] = false;
	expect( response_from( 'ajax_recipe_import_from_csv' )->status === 403, 'Unauthorized upload accepted' );
} );
test_case( 'Recipe schema is valid JSON and cannot close the script element', function () {
	$GLOBALS['test_meta'][42]['_recipe_prep'] = 15;
	$GLOBALS['test_meta'][42]['_recipe_step'] = array( array( 'recipe_step_text' => 'Mix "well"\n</script><script>alert(1)</script>' ) );
	$schema = cooklook_recipe_schema( 42 );
	ob_start(); cooklook_print_schema( $schema ); $html = ob_get_clean();
	expect( substr_count( $html, '</script>' ) === 1, 'Unsafe script terminator' );
	$json = substr( $html, strlen( '<script type="application/ld+json">' ), -strlen( '</script>' ) );
	$decoded = json_decode( $json, true );
	expect( json_last_error() === JSON_ERROR_NONE && $decoded['prepTime'] === 'PT15M', 'Invalid schema or literal prepTime' );
	expect( $decoded['aggregateRating']['ratingCount'] === 12, 'Votes missing from schema' );
	$GLOBALS['test_meta'][42]['_recipe_likes'] = 0; $GLOBALS['test_meta'][42]['_recipe_dislikes'] = 0;
	expect( ! isset( cooklook_recipe_schema( 42 )['aggregateRating'] ), 'Fake zero-vote rating included' );
} );
test_case( 'Pending comments are not presented as published and cookie consent is respected', function () {
	$GLOBALS['test_comment'] = (object) array( 'comment_ID' => 5, 'comment_approved' => '0' );
	$response = response_from( 'handle_ajax_comment' );
	expect( $response->success && ! $response->data['approved'] && $response->data['url'] === '', 'Pending comment exposed as published' );
	expect( $GLOBALS['test_actions']['set_comment_cookies'][2] === false, 'Cookies set without consent' );
	$_POST['wp-comment-cookies-consent'] = 'yes'; $GLOBALS['test_comment']->comment_approved = '1';
	$response = response_from( 'handle_ajax_comment' );
	expect( $response->data['approved'] && strpos( $response->data['url'], '#comment-5' ) !== false, 'Approved reply link missing' );
	expect( $GLOBALS['test_actions']['set_comment_cookies'][2] === true, 'Consent ignored' );
} );
require __DIR__ . '/search-moderation.php';

function test_recipe_editor_decision( $action, $reason = '', $expected = '' ) {
	return array(
		'action' => 'editpost', 'post_ID' => '42', 'original_post_status' => get_post_status( 42 ),
		'cooklook_conflict_action' => $action,
		'cooklook_conflict_reason' => wp_slash( $reason ), 'cooklook_conflict_expected' => wp_slash( $expected ),
		'cooklook_conflict_nonce' => 'test-cooklook_edit_conflict_42',
	);
}

/** Drive the native filter and the post_updated boundary in the same order as wp_insert_post(). */
function test_recipe_editor_save( $status, $content = 'Исправленная инструкция.', $write = true ) {
	$post = $GLOBALS['test_posts'][42];
	$data = array(
		'post_type' => 'recipe', 'post_status' => $status, 'post_content' => $content,
		'post_date' => $post->post_date, 'post_date_gmt' => $post->post_date_gmt,
	);
	$before = clone $post;
	try {
		$filtered = cooklook_guard_recipe_publication( $data, array( 'ID' => 42 ) + $_POST );
		if ( ! $write ) { return; }
		foreach ( $filtered as $key => $value ) { $post->$key = $value; }
		foreach ( $GLOBALS['test_filters']['post_updated'] ?? array() as $callback ) { $callback( 42, $post, $before ); }
	} finally {
		foreach ( $GLOBALS['test_filters']['shutdown'] ?? array() as $callback ) { $callback(); }
	}
}

test_case( 'The native editor marks new and existing recipes, shares their reason and requires a separate publication', function () {
	$post = $GLOBALS['test_posts'][42];
	$post->post_date = '2026-03-01 10:00:00';
	$post->post_date_gmt = '2026-03-01 07:00:00';
	$reason = 'Сверить «100 мл» и "1 л".';
	foreach ( array( 'auto-draft', 'draft', 'pending', 'private', 'publish', 'future' ) as $status ) {
		$post->post_status = $status;
		if ( 'future' === $status ) {
			$post->post_date = '2030-01-01 10:00:00';
			$post->post_date_gmt = '2030-01-01 07:00:00';
		}
		$_POST = test_recipe_editor_decision( 'flag', '<b>' . $reason . '</b>' );
		test_recipe_editor_save( 'publish', 'Новый шаг для ' . $status );
		expect( 'draft' === get_post_status( 42 ) && $reason === cooklook_recipe_conflict_reason( 42 ), 'The editor did not hold and identify a ' . $status . ' recipe' );
		expect( 'Новый шаг для ' . $status === $post->post_content, 'Flagging lost edited recipe content' );
		if ( 'future' === $status ) {
			expect( '2030-01-01 07:00:00' !== $post->post_date_gmt, 'A refused schedule left the original future date on the draft' );
		}

		$_POST = test_recipe_editor_decision( 'update', 'Уточнить количество.', $reason );
		test_recipe_editor_save( 'publish' );
		expect( 'draft' === get_post_status( 42 ) && 'Уточнить количество.' === cooklook_recipe_conflict_reason( 42 ), 'Reason update lost the hold or published the recipe' );

		$_POST = test_recipe_editor_decision( 'resolve', '', 'Уточнить количество.' );
		test_recipe_editor_save( 'publish' );
		expect( 'draft' === get_post_status( 42 ) && '' === cooklook_recipe_conflict_reason( 42 ), 'Resolving a hold published the recipe in the same request' );
		$_POST = array( 'action' => 'editpost', 'post_ID' => '42' );
		test_recipe_editor_save( 'publish' );
		expect( 'publish' === get_post_status( 42 ) && ! $GLOBALS['wpdb']->locks, 'Explicit later publication failed or leaked a lock' );
	}
} );

test_case( 'A stale or unauthorized editor cannot remove a manager hold', function () {
	$post = $GLOBALS['test_posts'][42];
	$post->post_status = 'draft';
	$post->post_date = '2026-03-01 10:00:00';
	$post->post_date_gmt = '2026-03-01 07:00:00';
	update_post_meta( 42, '_cooklook_recipe_conflict', 'Новая причина из менеджера' );
	$form = test_recipe_editor_decision( 'resolve', '', 'Новая причина из менеджера' );
	$save = static function () { test_recipe_editor_save( 'publish' ); };
	foreach ( array( 'missing nonce' => 403, 'other post nonce' => 403, 'no permission' => 403, 'stale reason' => 409, 'stale status' => 409 ) as $case => $expected_status ) {
		$_POST = $form;
		$GLOBALS['test_caps']['edit_post'] = 'no permission' !== $case;
		if ( 'missing nonce' === $case ) { unset( $_POST['cooklook_conflict_nonce'] ); }
		if ( 'other post nonce' === $case ) { $_POST['cooklook_conflict_nonce'] = 'test-cooklook_edit_conflict_99'; }
		if ( 'stale reason' === $case ) { $_POST['cooklook_conflict_expected'] = 'Старая причина'; }
		if ( 'stale status' === $case ) { $_POST['original_post_status'] = 'publish'; }
		expect( $expected_status === response_from( $save )->status, 'Wrong rejection for ' . $case );
		expect( 'Новая причина из менеджера' === cooklook_recipe_conflict_reason( 42 ) && 'draft' === get_post_status( 42 ), 'Editor decision escaped validation: ' . $case );
	}
	$_POST = $form;
	unset( $_POST['cooklook_conflict_action'] );
	test_recipe_editor_save( 'future' );
	expect( 'draft' === get_post_status( 42 ) && 'Новая причина из менеджера' === cooklook_recipe_conflict_reason( 42 ), 'Ordinary edit scheduled the recipe or changed its hold' );
	$_POST = $form;
	$GLOBALS['test_ajax'] = true;
	test_recipe_editor_save( 'draft' );
	expect( 'Новая причина из менеджера' === cooklook_recipe_conflict_reason( 42 ), 'Quick Edit or AJAX autosave removed the mark' );
} );

test_case( 'A failed post update leaves a published recipe and its review status intact', function () {
	$post = $GLOBALS['test_posts'][42];
	$post->post_date = '2026-03-01 10:00:00';
	$post->post_date_gmt = '2026-03-01 07:00:00';
	$_POST = test_recipe_editor_decision( 'flag', 'Сверить состав.' );
	test_recipe_editor_save( 'publish', 'Новый текст', false );
	expect( 'publish' === get_post_status( 42 ) && '' === cooklook_recipe_conflict_reason( 42 ), 'A failed core write incorrectly flagged the live recipe' );
	expect( ! $GLOBALS['wpdb']->locks, 'Failed core write leaked the recipe lock' );

	$GLOBALS['test_fail_meta'] = '_cooklook_recipe_conflict';
	$save = static function () { test_recipe_editor_save( 'publish' ); };
	expect( 500 === response_from( $save )->status && 'draft' === get_post_status( 42 ) && '' === cooklook_recipe_conflict_reason( 42 ), 'Partial hold was presented as successful or left the post live' );
	update_post_meta( 42, '_cooklook_recipe_conflict', 'Сверить состав.' );
	$GLOBALS['test_fail_meta'] = '_cooklook_recipe_conflict';
	$_POST = test_recipe_editor_decision( 'resolve', '', 'Сверить состав.' );
	expect( 500 === response_from( $save )->status && 'draft' === get_post_status( 42 ) && 'Сверить состав.' === cooklook_recipe_conflict_reason( 42 ), 'Failed resolution cleared or published the held draft' );
} );

function check_and_publish_future_post( $id ) {
	$GLOBALS['test_cron_checks'][] = array( get_post_type( $id ), ! empty( $GLOBALS['wpdb']->locks ) );
}
function wp_next_scheduled( $hook, $args ) { return $GLOBALS['test_cron_timers'][ $hook ][ $args[0] ] ?? false; }
function wp_schedule_single_event( $time, $hook, $args ) {
	expect( ! wp_next_scheduled( $hook, $args ), 'Duplicate cron retry' );
	$GLOBALS['test_cron_timers'][ $hook ][ $args[0] ] = $time;
	return true;
}
test_case( 'Scheduled publication and editorial decisions use the same lock, with one retry for a busy recipe', function () {
	$post = $GLOBALS['test_posts'][42];
	$post->post_status = 'future';
	$GLOBALS['test_cron_checks'] = array();
	$GLOBALS['test_cron_timers'] = array();
	$GLOBALS['wpdb']->busy = true;
	cooklook_publish_scheduled_recipe( 42 );
	cooklook_publish_scheduled_recipe( 42 );
	expect( wp_next_scheduled( 'publish_future_post', array( 42 ) ) > time() && ! $GLOBALS['test_cron_checks'], 'Lost a schedule or published under a competing lock' );

	$GLOBALS['wpdb']->busy = false;
	update_post_meta( 42, '_cooklook_recipe_conflict', 'Сверить состав.' );
	cooklook_publish_scheduled_recipe( 42 );
	expect( ! $GLOBALS['test_cron_checks'] && ! $GLOBALS['wpdb']->locks, 'Cron forwarded a held recipe or leaked its lock' );
	delete_post_meta( 42, '_cooklook_recipe_conflict' );
	cooklook_publish_scheduled_recipe( 42 );
	$post->post_type = 'page';
	cooklook_publish_scheduled_recipe( 42 );
	expect( array( array( 'recipe', true ), array( 'page', false ) ) === $GLOBALS['test_cron_checks'], 'Normal recipe publication or native scheduling of other posts changed' );
} );

echo $GLOBALS['test_passed'] . " passed, " . $GLOBALS['test_failed'] . " failed.\n";
exit( $GLOBALS['test_failed'] ? 1 : 0 );
