<?php
defined( 'ABSPATH' ) || exit;
require_once dirname( __DIR__ ) . '/inc/search-query-groups.php';

/** Only create missing tables. Existing production tables are never rebuilt. */
function create_custom_tables() {
	global $wpdb;
	require_once ABSPATH . 'wp-admin/includes/upgrade.php';
	foreach ( array( 'pending_searches', 'rejected_searches', 'popular_searches' ) as $name ) {
		$table = $wpdb->prefix . $name;
		if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) ) === $table ) {
			continue;
		}
		$status = 'pending_searches' === $name ? ", status varchar(20) DEFAULT 'awaiting_approval'" : '';
		$index  = 'pending_searches' === $name ? ",\n\t\t\tKEY queue_order (status,id)" : '';
		if ( 'popular_searches' === $name ) {
			$index = ",\n\t\t\tKEY popular_order (count,id)";
		}
		dbDelta( "CREATE TABLE {$table} (
			id int NOT NULL AUTO_INCREMENT,
			query text NOT NULL,
			count int DEFAULT 1{$status},
			PRIMARY KEY  (id),
			KEY search_query (query(120)){$index}
		) ENGINE=InnoDB " . $wpdb->get_charset_collate() . ';' );
	}
}
add_action( 'after_switch_theme', 'create_custom_tables' );

function cooklook_check_theme_tables() {
	if ( ! current_user_can( 'manage_options' ) || '1' === get_option( 'cooklook_tables_checked' ) ) {
		return;
	}
	create_custom_tables();
	create_favorite_recipes_table();
	global $wpdb;
	foreach ( array( 'pending_searches', 'rejected_searches', 'popular_searches', 'favorite_recipes' ) as $name ) {
		$table = $wpdb->prefix . $name;
		if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) ) !== $table ) {
			return;
		}
	}
	update_option( 'cooklook_tables_checked', '1', false );
}
add_action( 'admin_init', 'cooklook_check_theme_tables' );

function my_search_moderation_page_content() {
	if ( ! current_user_can( 'manage_options' ) ) {
		wp_die( esc_html__( 'Недостаточно прав.', 'cooklook' ), '', array( 'response' => 403 ) );
	}
	global $wpdb;
	$table = $wpdb->prefix . 'pending_searches';
	$total = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$table} WHERE status = 'awaiting_approval'" );
	$pages = (int) ceil( $total / 50 );
	$page  = max( 1, min( $pages, cooklook_request_id( $_GET, 'paged' ) ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only pagination.
	$rows  = $wpdb->get_results( $wpdb->prepare( "SELECT id, query, count FROM {$table} WHERE status = 'awaiting_approval' ORDER BY id DESC LIMIT 50 OFFSET %d", ( $page - 1 ) * 50 ) );
	load_template( get_template_directory() . '/search-moderation-template.php', false, array(
		'groups' => cooklook_suggest_recipe_titles( cooklook_group_search_requests( $rows ) ),
		'total'  => $total,
		'page'   => $page,
		'pages'  => $pages,
		'notice' => cooklook_request_text( $_GET, 'search_notice' ), // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- The template maps allowed keys to fixed messages.
	) );
}

function my_custom_admin_menu() {
	add_menu_page( 'Модерация поиска', 'Модерация поиска', 'manage_options', 'search-moderation', 'my_search_moderation_page_content', 'dashicons-search' );
}
add_action( 'admin_menu', 'my_custom_admin_menu' );

function cooklook_search_row_version( $row ) {
	return hash( 'sha256', $row->query );
}

function cooklook_valid_search_term( $term ) {
	// WordPress has already decoded request parameters. Stripping residual %xx here can turn broken URLs into new words.
	if ( ! is_string( $term ) || strlen( $term ) > 2048 || ! preg_match( '//u', $term )
		|| false !== strpos( $term, '�' ) || preg_match( '/%(?:[a-f0-9]{2}|[a-f0-9]$)/i', $term ) ) {
		return '';
	}
	$query  = trim( preg_replace( '/\s+/u', ' ', sanitize_text_field( $term ) ) );
	$length = mb_strlen( $query );
	return $length >= 2 && $length <= 120 ? $query : '';
}

function cooklook_search_stale_error() {
	return new WP_Error( 'changed', __( 'Очередь изменилась. Обновите страницу модерации и проверьте выбранные строки.', 'cooklook' ) );
}

function cooklook_search_save_error() {
	return new WP_Error( 'save_failed', __( 'Не удалось сохранить решение. Повторите попытку.', 'cooklook' ) );
}

/** All moderation writes share the public recorder's lock. Roll back the whole decision on failure. */
function cooklook_search_transaction( $callback, $names = array( 'pending_searches', 'popular_searches', 'rejected_searches' ) ) {
	global $wpdb;
	// Older installations may have MyISAM tables, where a successful START TRANSACTION cannot roll back a write.
	$tables = array_map( static function ( $name ) use ( $wpdb ) { return $wpdb->prefix . $name; }, $names );
	$slots  = implode( ', ', array_fill( 0, count( $tables ), '%s' ) );
	$count  = $wpdb->get_var( $wpdb->prepare(
		"SELECT COUNT(*) FROM information_schema.TABLES t JOIN information_schema.ENGINES e ON e.ENGINE = t.ENGINE
		WHERE t.TABLE_SCHEMA = DATABASE() AND t.TABLE_NAME IN ({$slots}) AND e.TRANSACTIONS = 'YES'", $tables
	) );
	if ( count( $tables ) !== (int) $count ) {
		return new WP_Error( 'storage', __( 'Для сохранения решения нужны таблицы поиска с поддержкой транзакций (InnoDB). Проверьте конфигурацию базы данных.', 'cooklook' ) );
	}
	if ( false === $wpdb->query( 'START TRANSACTION' ) ) {
		return cooklook_search_save_error();
	}
	$committed = false;
	try {
		$result = $callback();
		if ( is_wp_error( $result ) ) {
			return $result;
		}
		$committed = false !== $wpdb->query( 'COMMIT' );
		return $committed ? $result : cooklook_search_save_error();
	} finally {
		if ( ! $committed ) {
			$wpdb->query( 'ROLLBACK' );
		}
	}
}

/** Inside the transaction, re-read only the rows the moderator explicitly selected. */
function cooklook_merge_pending_search( $id, $fragment_ids, $canonical_query, $versions = null ) {
	global $wpdb;
	$canonical = cooklook_valid_search_term( $canonical_query );
	if ( '' === $canonical || ! is_array( $fragment_ids ) || count( $fragment_ids ) > 49 ) {
		return new WP_Error( 'invalid_merge', __( 'Проверьте выбранные строки и введите итоговую фразу длиной от 2 до 120 символов.', 'cooklook' ) );
	}
	$ids = array( $id );
	foreach ( $fragment_ids as $fragment_id ) {
		if ( ! is_scalar( $fragment_id ) || ! ctype_digit( (string) $fragment_id ) || (int) $fragment_id < 1 || in_array( (int) $fragment_id, $ids, true ) ) {
			return cooklook_search_stale_error();
		}
		$ids[] = (int) $fragment_id;
	}
	$table = $wpdb->prefix . 'pending_searches';
	$slots = implode( ', ', array_fill( 0, count( $ids ), '%d' ) );
	$rows  = $wpdb->get_results( $wpdb->prepare( "SELECT id, query, count FROM {$table} WHERE status = 'awaiting_approval' AND id IN ({$slots})", $ids ), OBJECT_K );
	if ( $wpdb->last_error ) {
		return cooklook_search_save_error();
	}
	if ( ! isset( $rows[ $id ] ) ) {
		return 'missing';
	}
	if ( count( $rows ) !== count( $ids ) ) {
		return cooklook_search_stale_error();
	}
	$primary = mb_strtolower( cooklook_search_stem( $rows[ $id ]->query, true ) );
	$count   = 1;
	foreach ( $rows as $row ) {
		if ( null !== $versions && ( $versions[ $row->id ] ?? null ) !== cooklook_search_row_version( $row ) ) {
			return cooklook_search_stale_error();
		}
		$fragment = mb_strtolower( cooklook_search_stem( $row->query, true ) );
		if ( (int) $row->id !== $id && ! cooklook_search_is_prefix( $fragment, $primary ) ) {
			return cooklook_search_stale_error();
		}
		$count = max( $count, (int) $row->count );
	}

	$duplicate = $wpdb->get_var( $wpdb->prepare( "SELECT id FROM {$table} WHERE query = %s AND id NOT IN ({$slots}) LIMIT 1", array_merge( array( $canonical ), $ids ) ) );
	if ( $wpdb->last_error ) {
		return cooklook_search_save_error();
	}
	if ( $duplicate ) {
		return new WP_Error( 'duplicate', __( 'Такая фраза уже есть в очереди. Откройте её и выберите фрагменты для объединения.', 'cooklook' ) );
	}
	if ( false === $wpdb->update( $table, array( 'query' => $canonical, 'count' => $count ), array( 'id' => $id ), array( '%s', '%d' ), array( '%d' ) ) ) {
		return cooklook_search_save_error();
	}
	if ( $fragment_ids ) {
		$slots = implode( ', ', array_fill( 0, count( $fragment_ids ), '%d' ) );
		if ( count( $fragment_ids ) !== $wpdb->query( $wpdb->prepare( "DELETE FROM {$table} WHERE id IN ({$slots}) AND status = 'awaiting_approval'", $fragment_ids ) ) ) {
			return cooklook_search_save_error();
		}
	}
	return 'merged';
}

function cooklook_decide_pending_search( $id, $approve, $version ) {
	global $wpdb;
	$queue   = $wpdb->prefix . 'pending_searches';
	$pending = $wpdb->get_row( $wpdb->prepare( "SELECT query, count FROM {$queue} WHERE id = %d AND status = 'awaiting_approval'", $id ) );
	if ( $wpdb->last_error ) {
		return cooklook_search_save_error();
	}
	if ( ! $pending ) {
		return 'missing';
	}
	if ( $version !== cooklook_search_row_version( $pending ) ) {
		return cooklook_search_stale_error();
	}
	$table    = $wpdb->prefix . ( $approve ? 'popular_searches' : 'rejected_searches' );
	$opposite = $wpdb->prefix . ( $approve ? 'rejected_searches' : 'popular_searches' );
	if ( $wpdb->get_var( $wpdb->prepare( "SELECT id FROM {$opposite} WHERE query = %s LIMIT 1", $pending->query ) ) ) {
		return new WP_Error( 'conflict', __( 'Для этой фразы уже сохранено противоположное решение. Проверьте формулировку.', 'cooklook' ) );
	}
	if ( $wpdb->last_error ) {
		return cooklook_search_save_error();
	}
	$existing = $wpdb->get_var( $wpdb->prepare( "SELECT id FROM {$table} WHERE query = %s LIMIT 1", $pending->query ) );
	if ( $wpdb->last_error ) {
		return cooklook_search_save_error();
	}
	$count = max( 1, (int) $pending->count );
	$saved = $existing
		? $wpdb->query( $wpdb->prepare( "UPDATE {$table} SET count = COALESCE(count, 0) + %d WHERE id = %d", $count, $existing ) )
		: $wpdb->insert( $table, array( 'query' => $pending->query, 'count' => $count ), array( '%s', '%d' ) );
	if ( false === $saved || 1 !== $wpdb->delete( $queue, array( 'id' => $id ), array( '%d' ) ) ) {
		return cooklook_search_save_error();
	}
	return $approve ? 'approved' : 'rejected';
}

function cooklook_handle_search_decision( $action ) {
	if ( ! current_user_can( 'manage_options' ) ) {
		wp_die( esc_html__( 'Недостаточно прав.', 'cooklook' ), '', array( 'response' => 403 ) );
	}
	if ( 'POST' !== cooklook_request_text( $_SERVER, 'REQUEST_METHOD' ) ) {
		wp_die( esc_html__( 'Для этого действия отправьте форму модерации.', 'cooklook' ), '', array( 'response' => 405 ) );
	}
	$id = cooklook_request_id( $_POST, 'request_id' ); // phpcs:ignore WordPress.Security.NonceVerification.Missing -- The record ID is part of the nonce action below.
	if ( ! $id || ! wp_verify_nonce( cooklook_request_text( $_POST, '_wpnonce' ), $action . '_' . $id ) ) {
		wp_die( esc_html__( 'Недопустимый запрос.', 'cooklook' ), '', array( 'response' => 403 ) );
	}
	$version = cooklook_request_text( $_POST, 'request_version' );
	$tables  = array( 'pending_searches' );
	if ( 'cooklook_merge_search' === $action ) {
		$versions = isset( $_POST['fragment_versions'] ) && is_array( $_POST['fragment_versions'] )
			? array_map( 'sanitize_text_field', wp_unslash( $_POST['fragment_versions'] ) ) : array();
		$versions[ $id ] = $version;
		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- The merge validates every ID before preparing its SQL.
		$fragments = wp_unslash( $_POST['fragment_ids'] ?? array() );
		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- The merge checks for broken encoding before sanitizing.
		$canonical = wp_unslash( $_POST['canonical_query'] ?? '' );
		$write = static function () use ( $id, $fragments, $canonical, $versions ) {
			return cooklook_merge_pending_search( $id, $fragments, $canonical, $versions );
		};
	} else {
		$approve  = 'approve_search' === $action;
		$tables[] = $approve ? 'popular_searches' : 'rejected_searches';
		$write = static function () use ( $id, $approve, $version ) {
			return cooklook_decide_pending_search( $id, $approve, $version );
		};
	}
	$result = cooklook_with_lock( 'search-moderation', static function () use ( $write, $tables ) {
		return cooklook_search_transaction( $write, $tables );
	}, 2 );
	if ( is_wp_error( $result ) ) {
		wp_die( esc_html( $result->get_error_message() ), '', array( 'response' => 409, 'back_link' => true ) );
	}
	if ( 'approved' === $result ) {
		delete_transient( 'cooklook_top_searches' );
	}
	wp_safe_redirect( add_query_arg( array( 'page' => 'search-moderation', 'paged' => max( 1, cooklook_request_id( $_POST, 'paged' ) ), 'search_notice' => $result ), admin_url( 'admin.php' ) ), 303 );
	exit;
}
foreach ( array( 'approve_search', 'reject_search', 'cooklook_merge_search' ) as $cooklook_search_action ) {
	add_action( 'admin_post_' . $cooklook_search_action, static function () use ( $cooklook_search_action ) {
		cooklook_handle_search_decision( $cooklook_search_action );
	} );
}

function get_popular_searches( $limit = 6 ) {
	global $wpdb;
	$rows = get_transient( 'cooklook_top_searches' );
	if ( false === $rows ) {
		$rows = $wpdb->get_results( "SELECT query, count FROM {$wpdb->prefix}popular_searches ORDER BY count DESC, id DESC LIMIT 50" );
		if ( ! $wpdb->last_error ) {
			set_transient( 'cooklook_top_searches', $rows, 5 * MINUTE_IN_SECONDS );
		}
	}
	return array_slice( $rows, 0, min( 50, max( 1, (int) $limit ) ) );
}

function cooklook_record_search_term( $term ) {
	$query = cooklook_valid_search_term( $term );
	if ( '' === $query ) {
		return false;
	}
	$address = cooklook_request_text( $_SERVER, 'REMOTE_ADDR' );
	$key     = 'cooklook_search_' . hash_hmac( 'sha256', $address, wp_salt( 'nonce' ) );
	$hash    = hash( 'sha256', mb_strtolower( $query ) );
	return cooklook_with_lock( 'search-moderation', static function () use ( $query, $key, $hash ) {
		global $wpdb;
		$recent = get_transient( $key );
		$recent = is_array( $recent ) ? $recent : array();
		if ( count( $recent ) >= 20 || in_array( $hash, $recent, true ) ) {
			return true;
		}
		// Priority matters when older data contains conflicting rows.
		$match = $wpdb->get_row( $wpdb->prepare(
			"SELECT id, 'rejected_searches' AS source, 1 AS priority FROM {$wpdb->prefix}rejected_searches WHERE query = %s
			UNION ALL SELECT id, 'popular_searches', 2 FROM {$wpdb->prefix}popular_searches WHERE query = %s
			UNION ALL SELECT id, 'pending_searches', 3 FROM {$wpdb->prefix}pending_searches WHERE query = %s AND status = 'awaiting_approval'
			ORDER BY priority, id LIMIT 1", $query, $query, $query
		) );
		if ( $wpdb->last_error ) {
			return cooklook_search_save_error();
		}
		if ( ! $match ) {
			$saved = $wpdb->insert( $wpdb->prefix . 'pending_searches', array( 'query' => $query, 'count' => 1, 'status' => 'awaiting_approval' ), array( '%s', '%d', '%s' ) );
		} elseif ( 'rejected_searches' === $match->source ) {
			$saved = true;
		} else {
			$table = $wpdb->prefix . ( 'popular_searches' === $match->source ? 'popular_searches' : 'pending_searches' );
			$saved = $wpdb->query( $wpdb->prepare( "UPDATE {$table} SET count = COALESCE(count, 0) + 1 WHERE id = %d", $match->id ) );
		}
		if ( ! $saved ) {
			return cooklook_search_save_error();
		}
		$recent[] = $hash;
		set_transient( $key, $recent, 10 * MINUTE_IN_SECONDS );
		return true;
	}, 1 );
}

function cooklook_record_search() {
	if ( is_search() && ! is_paged() && ! is_feed() && 'GET' === cooklook_request_text( $_SERVER, 'REQUEST_METHOD' )
		&& '1' === cooklook_request_text( $_GET, 'cooklook_search_submit' ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Public GET search supports submission without JavaScript.
		cooklook_record_search_term( get_search_query( false ) );
	}
}
add_action( 'template_redirect', 'cooklook_record_search' );
