<?php
/** Regression checks for the search moderation queue. */
require_once __DIR__ . '/bootstrap.php';
require_once dirname( __DIR__ ) . '/inc/recipe-helpers.php';
require_once dirname( __DIR__ ) . '/functions-parts/search_moderation_function.php';

function search_queue_row( $id, $query, $count = 1 ) {
	return (object) array( 'id' => $id, 'query' => $query, 'count' => $count, 'status' => 'awaiting_approval' );
}

function search_casserole_rows() {
	$base = 'ТВОРОЖНАЯ ЗАПЕКАНКА С РОМОМ И ЛИМОННОЙ ';
	return array(
		search_queue_row( 56, $base . 'ЦЕДРО %2' ),
		search_queue_row( 55, $base . 'ЦЕДРО 252', 2 ),
		search_queue_row( 54, $base . 'ЦЕДРО 25B' ),
		search_queue_row( 53, $base . 'ЦЕД 258' ),
		search_queue_row( 52, $base . 'ЦЕД %2' ),
		search_queue_row( 51, $base . 'ЦЕД 8' ),
	);
}

test_case( 'Six damaged Cyrillic fragments are offered for review together', function () {
	$rows = search_casserole_rows();
	$before = serialize( $rows );
	$groups = cooklook_group_search_requests( $rows );
	expect( count( $groups ) === 1, 'Expected one moderation group for the casserole' );
	$group = reset( $groups );
	$ids = array_column( $group['variants'], 'id' );
	$ids[] = $group['request']->id;
	sort( $ids );
	expect( $ids === range( 51, 56 ), 'The moderator cannot review all six original entries exactly once' );
	expect( mb_strtolower( $group['suggestion'] ) === 'творожная запеканка с ромом и лимонной цедро', 'The suggestion retained an encoding fragment or invented a missing ending' );
	expect( serialize( $rows ) === $before, 'Displaying the group changed original entries or counts' );
} );

test_case( 'Independent short and branching queries stay available to the moderator', function () {
	$rows = array(
		search_queue_row( 84, 'Салат с курицей' ),
		search_queue_row( 83, 'Салат с креветками' ),
		search_queue_row( 82, 'Салат с к' ),
		search_queue_row( 81, 'Салат', 7 ),
	);
	$groups = cooklook_group_search_requests( $rows );
	$parents = array();
	foreach ( $groups as $group ) {
		$parents[] = $group['request']->id;
	}
	sort( $parents );
	expect( $parents === range( 81, 84 ), 'An independent query or ambiguous prefix was assigned to one branch' );
} );

test_case( 'A number in an ordinary recipe query is preserved', function () {
	$rows = array( search_queue_row( 91, 'торт 8' ) );
	$groups = cooklook_group_search_requests( $rows );
	$group = reset( $groups );
	expect( $group['suggestion'] === 'торт 8' && ! $group['variants'], 'A meaningful digit was removed or turned into a fragment' );
} );

test_case( 'The recorder rejects unfinished encoding and accepts ordinary Cyrillic and percentages', function () {
	foreach ( array( array( 'Суп' ), 'я', str_repeat( 'а', 121 ), 'Цедра %2', 'Лимон %D0', "Суп \xFF" ) as $term ) {
		expect( false === cooklook_record_search_term( $term ), 'An invalid search reached storage' );
	}
	expect( 'Торт 70% какао' === cooklook_valid_search_term( " Торт\u{00A0}70%   какао " ), 'Spaces or a valid percentage changed' );
} );

test_case( 'Incomplete or invalid merge choices leave the queue untouched', function () {
	expect( is_wp_error( cooklook_merge_pending_search( 51, array( 52 ), '' ) ), 'Blank replacement accepted' );
	expect( is_wp_error( cooklook_merge_pending_search( 51, array( 52, 52 ), 'Цедра' ) ), 'An ID was selected twice' );
	expect( is_wp_error( cooklook_merge_pending_search( 51, array( 51 ), 'Цедра' ) ), 'The primary row could also be selected for removal' );
} );

function wp_die( $message, $title = '', $args = array() ) {
	throw new Test_Response( false, $message, $args['response'] ?? 500 );
}
function wp_verify_nonce( $nonce, $action ) {
	return $nonce === 'test-' . $action;
}

test_case( 'Decisions require an administrator, a POST, and a nonce for the requested decision', function () {
	$decision = static function () { cooklook_handle_search_decision( 'reject_search' ); };
	$_SERVER['REQUEST_METHOD'] = 'POST';
	$_POST = array( 'request_id' => '51', '_wpnonce' => 'test-approve_search_51' );
	expect( response_from( $decision )->status === 403, 'An approval nonce was accepted for rejection' );
	$_POST['_wpnonce'] = 'test-reject_search_51';
	$_SERVER['REQUEST_METHOD'] = 'GET';
	expect( response_from( $decision )->status === 405, 'Opening a link could change the queue' );
	$_SERVER['REQUEST_METHOD'] = 'POST';
	$GLOBALS['test_caps']['manage_options'] = false;
	expect( response_from( $decision )->status === 403, 'A non-administrator could moderate search' );
} );

if ( realpath( $_SERVER['SCRIPT_FILENAME'] ) === __FILE__ ) {
	echo $GLOBALS['test_passed'] . " passed, " . $GLOBALS['test_failed'] . " failed.\n";
	exit( $GLOBALS['test_failed'] ? 1 : 0 );
}
