<?php
/** Keep recipes held for editorial review in draft across WordPress editing paths. */
defined( 'ABSPATH' ) || exit;

/** Only the clicked button on this particular classic editor form submits a decision. */
function cooklook_recipe_editor_decision( $postarr ) {
	if ( ! isset( $postarr['cooklook_conflict_action'] ) || 'editpost' !== ( $postarr['action'] ?? '' )
		|| ( defined( 'DOING_AUTOSAVE' ) && DOING_AUTOSAVE ) || wp_doing_ajax()
		|| (int) $postarr['ID'] !== cooklook_request_id( $postarr, 'post_ID' ) ) {
		return '';
	}
	$post_id = (int) $postarr['ID'];
	if ( ! current_user_can( 'edit_post', $post_id ) || ! wp_verify_nonce( cooklook_request_text( $postarr, 'cooklook_conflict_nonce' ), 'cooklook_edit_conflict_' . $post_id ) ) {
		wp_die( esc_html__( 'Не удалось подтвердить действие. Обновите редактор и повторите попытку.', 'cooklook' ), '', array( 'response' => 403, 'back_link' => true ) );
	}
	$decision = cooklook_request_text( $postarr, 'cooklook_conflict_action' );
	if ( ! in_array( $decision, array( 'flag', 'update', 'resolve' ), true ) ) {
		wp_die( esc_html__( 'Неизвестное действие с отметкой рецепта.', 'cooklook' ), '', array( 'response' => 400, 'back_link' => true ) );
	}
	return $decision;
}

function cooklook_guard_recipe_publication( $data, $postarr ) {
	if ( 'recipe' !== $data['post_type'] || empty( $postarr['ID'] ) || 'trash' === $data['post_status'] ) {
		return $data;
	}
	$post_id = (int) $postarr['ID'];
	$decision = cooklook_recipe_editor_decision( $postarr );
	if ( '' === $decision && in_array( $data['post_status'], array( 'draft', 'auto-draft' ), true ) ) {
		return $data;
	}

	// Serialize native editor and scheduled-status saves with the manager's flag action.
	// Keep the lock until core has written the row, including when a second editor is open.
	$lock = cooklook_acquire_lock( 'recipe-content-' . $post_id, 5 );
	if ( false === $lock ) {
		wp_die( esc_html__( 'Этот рецепт сейчас сохраняет другой проверяющий. Повторите сохранение.', 'cooklook' ), '', array( 'response' => 409, 'back_link' => true ) );
	}
	wp_cache_delete( $post_id, 'posts' );
	wp_cache_delete( $post_id, 'post_meta' );
	$post = get_post( $post_id );
	if ( ! $post || 'recipe' !== $post->post_type ) {
		cooklook_release_lock( $lock );
		wp_die( esc_html__( 'Рецепт недоступен. Обновите редактор.', 'cooklook' ), '', array( 'response' => 409, 'back_link' => true ) );
	}
	$current = cooklook_recipe_conflict_reason( $post_id );
	$next = $current;
	if ( '' !== $decision ) {
		$expected_status = cooklook_request_text( $postarr, 'original_post_status' );
		// WordPress can save a new auto-draft as a draft while this tab is open.
		$same_status = $expected_status === $post->post_status || ( 'auto-draft' === $expected_status && 'draft' === $post->post_status );
		if ( ! $same_status || ! cooklook_recipe_conflict_editable_status( $post->post_status )
			|| $current !== cooklook_request_text( $postarr, 'cooklook_conflict_expected', null )
			|| ( 'flag' === $decision ) !== ( '' === $current ) ) {
			cooklook_release_lock( $lock );
			wp_die( esc_html__( 'Статус или отметка рецепта изменились. Обновите редактор перед повторной проверкой.', 'cooklook' ), '', array( 'response' => 409, 'back_link' => true ) );
		}
		$next = 'resolve' === $decision ? '' : cooklook_recipe_conflict_note( $postarr, 'cooklook_conflict_reason' );
	}
	// post_updated runs after the row is saved. On a failed save, shutdown only unlocks.
	$release = static function ( $updated_id = null ) use ( $post_id, $lock, $current, $next, &$release ) {
		if ( $updated_id && (int) $updated_id !== $post_id ) {
			return;
		}
		remove_action( 'post_updated', $release, 0 );
		remove_action( 'shutdown', $release, 0 );
		$saved = true;
		if ( $updated_id && $next !== $current ) {
			$saved = cooklook_write_recipe_conflict( $post_id, $current, $next );
		}
		cooklook_release_lock( $lock );
		if ( ! $saved ) {
			wp_die( esc_html__( 'Рецепт сохранён как черновик, но запись отметки не удалась. Обновите редактор и повторите действие.', 'cooklook' ), '', array( 'response' => 500, 'back_link' => true ) );
		}
	};
	add_action( 'post_updated', $release, 0 );
	add_action( 'shutdown', $release, 0 );
	if ( '' !== $current || '' !== $decision ) {
		$data['post_status'] = 'draft';
		// Cancel an existing schedule as well as preventing an attempted new one.
		$data['post_date'] = 'future' === $post->post_status ? current_time( 'mysql' ) : $post->post_date;
		$data['post_date_gmt'] = 'future' === $post->post_status ? '0000-00-00 00:00:00' : $post->post_date_gmt;
	}
	return $data;
}
add_filter( 'wp_insert_post_data', 'cooklook_guard_recipe_publication', 99, 2 );

/** Core's cron publisher updates the row directly, bypassing wp_insert_post_data. */
function cooklook_publish_scheduled_recipe( $post_id ) {
	if ( $post_id instanceof WP_Post ) {
		$post_id = $post_id->ID;
	}
	if ( 'recipe' !== get_post_type( $post_id ) ) {
		check_and_publish_future_post( $post_id );
		return;
	}
	$result = cooklook_with_lock( 'recipe-content-' . $post_id, static function () use ( $post_id ) {
		wp_cache_delete( $post_id, 'posts' );
		wp_cache_delete( $post_id, 'post_meta' );
		if ( '' === cooklook_recipe_conflict_reason( $post_id ) ) {
			// Core rechecks both the current status and the scheduled date.
			check_and_publish_future_post( $post_id );
		}
	}, 5 );
	if ( is_wp_error( $result ) ) {
		wp_cache_delete( $post_id, 'posts' );
		$args = array( $post_id );
		if ( 'future' === get_post_status( $post_id ) && ! wp_next_scheduled( 'publish_future_post', $args ) ) {
			wp_schedule_single_event( time() + MINUTE_IN_SECONDS, 'publish_future_post', $args );
		}
	}
}
if ( remove_action( 'publish_future_post', 'check_and_publish_future_post' ) ) {
	add_action( 'publish_future_post', 'cooklook_publish_scheduled_recipe' );
}

function cooklook_recipe_conflict_editable_status( $status ) {
	return in_array( $status, array( 'auto-draft', 'draft', 'pending', 'publish', 'future', 'private' ), true );
}

function cooklook_add_recipe_conflict_box( $post ) {
	if ( current_user_can( 'edit_post', $post->ID ) && cooklook_recipe_conflict_editable_status( $post->post_status ) ) {
		add_meta_box( 'cooklook-recipe-conflict', __( 'Проверка рецепта', 'cooklook' ), 'cooklook_recipe_conflict_editor_box', 'recipe', 'side' );
	}
}
add_action( 'add_meta_boxes_recipe', 'cooklook_add_recipe_conflict_box' );

function cooklook_recipe_conflict_editor_box( $post ) {
	if ( 'recipe' !== $post->post_type || ! current_user_can( 'edit_post', $post->ID ) || ! cooklook_recipe_conflict_editable_status( $post->post_status ) ) {
		return;
	}
	$reason = cooklook_recipe_conflict_reason( $post->ID );
	wp_nonce_field( 'cooklook_edit_conflict_' . $post->ID, 'cooklook_conflict_nonce', false );
	?>
	<input type="hidden" name="cooklook_conflict_expected" value="<?php echo esc_attr( $reason ); ?>">
	<?php if ( '' !== $reason ) : ?>
		<p><strong><?php esc_html_e( 'Противоречивый рецепт', 'cooklook' ); ?></strong></p>
	<?php endif; ?>
	<p><label for="cooklook-conflict-reason"><?php esc_html_e( 'Причина противоречия (по желанию)', 'cooklook' ); ?></label>
	<textarea class="widefat" rows="3" id="cooklook-conflict-reason" name="cooklook_conflict_reason"><?php echo esc_textarea( $reason ); ?></textarea></p>
	<p class="description"><?php esc_html_e( 'Кнопки ниже сохраняют также изменения в рецепте.', 'cooklook' ); ?></p>
	<?php if ( '' !== $reason ) : ?>
		<p><?php esc_html_e( 'После снятия отметки рецепт останется черновиком.', 'cooklook' ); ?></p>
		<p><button type="submit" class="button" name="cooklook_conflict_action" value="update"><?php esc_html_e( 'Сохранить причину', 'cooklook' ); ?></button></p>
		<p><button type="submit" class="button" name="cooklook_conflict_action" value="resolve"><?php esc_html_e( 'Снять отметку и сохранить черновик', 'cooklook' ); ?></button></p>
	<?php else : ?>
		<?php if ( 'future' === $post->post_status ) : ?>
			<p><?php esc_html_e( 'При установке отметки запланированная публикация будет отменена. Рецепт станет черновиком.', 'cooklook' ); ?></p>
		<?php elseif ( in_array( $post->post_status, array( 'publish', 'private' ), true ) ) : ?>
			<p><?php esc_html_e( 'При установке отметки рецепт будет снят с публикации и сохранён как черновик.', 'cooklook' ); ?></p>
		<?php endif; ?>
		<p><button type="submit" class="button" name="cooklook_conflict_action" value="flag"><?php esc_html_e( 'Отметить как противоречивый', 'cooklook' ); ?></button></p>
	<?php endif; ?>
	<?php
}

function cooklook_recipe_conflict_column( $columns ) {
	$columns['cooklook_review'] = __( 'Проверка рецепта', 'cooklook' );
	return $columns;
}
add_filter( 'manage_recipe_posts_columns', 'cooklook_recipe_conflict_column' );

function cooklook_recipe_conflict_column_value( $column, $post_id ) {
	if ( 'cooklook_review' === $column && '' !== cooklook_recipe_conflict_reason( $post_id ) ) {
		esc_html_e( 'Противоречивый', 'cooklook' );
	}
}
add_action( 'manage_recipe_posts_custom_column', 'cooklook_recipe_conflict_column_value', 10, 2 );

function cooklook_recipe_conflict_sortable( $columns ) {
	$columns['cooklook_review'] = array( 'cooklook_review', true );
	return $columns;
}
add_filter( 'manage_edit-recipe_sortable_columns', 'cooklook_recipe_conflict_sortable' );

function cooklook_recipe_conflict_filter( $post_type ) {
	if ( 'recipe' !== $post_type ) {
		return;
	}
	?>
	<label for="cooklook-review" class="screen-reader-text"><?php esc_html_e( 'Фильтр по проверке рецепта', 'cooklook' ); ?></label>
	<select name="cooklook_review" id="cooklook-review">
		<option value=""><?php esc_html_e( 'Все рецепты', 'cooklook' ); ?></option>
		<option value="conflicts" <?php selected( 'conflicts', cooklook_request_text( $_GET, 'cooklook_review' ) ); ?>><?php esc_html_e( 'Только противоречивые', 'cooklook' ); ?></option>
	</select>
	<?php
}
add_action( 'restrict_manage_posts', 'cooklook_recipe_conflict_filter' );

function cooklook_recipe_conflict_list_query( $query ) {
	global $pagenow;
	if ( ! is_admin() || 'edit.php' !== $pagenow || ! $query->is_main_query() || 'recipe' !== $query->get( 'post_type' ) ) {
		return;
	}
	if ( 'conflicts' === cooklook_request_text( $_GET, 'cooklook_review' ) ) {
		$meta = array( array( 'key' => '_cooklook_recipe_conflict', 'compare' => 'EXISTS' ) );
		if ( $query->get( 'meta_query' ) ) {
			$meta[] = $query->get( 'meta_query' );
		}
		$query->set( 'meta_query', $meta );
	}
	if ( 'cooklook_review' === $query->get( 'orderby' ) ) {
		$query->set( 'cooklook_sort_by_conflict', true );
	}
}
add_action( 'pre_get_posts', 'cooklook_recipe_conflict_list_query' );

function cooklook_recipe_conflict_orderby( $orderby, $query ) {
	if ( ! $query->get( 'cooklook_sort_by_conflict' ) ) {
		return $orderby;
	}
	global $wpdb;
	$direction = 'ASC' === strtoupper( $query->get( 'order' ) ) ? 'ASC' : 'DESC';
	// Include ordinary recipes, which have no row for this private meta key.
	return "EXISTS (SELECT 1 FROM {$wpdb->postmeta} AS review WHERE review.post_id = {$wpdb->posts}.ID AND review.meta_key = '_cooklook_recipe_conflict') {$direction}, {$wpdb->posts}.ID DESC";
}
add_filter( 'posts_orderby', 'cooklook_recipe_conflict_orderby', 10, 2 );
