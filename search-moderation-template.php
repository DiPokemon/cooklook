<?php
defined( 'ABSPATH' ) || exit;

$post_url = admin_url( 'admin-post.php' );
$page     = $args['page'];
$notices  = array(
	'approved' => __( 'Запрос одобрен.', 'cooklook' ),
	'rejected' => __( 'Запрос отклонён.', 'cooklook' ),
	'merged'   => __( 'Исправленный запрос сохранён в очереди. Теперь его можно одобрить.', 'cooklook' ),
	'missing'  => __( 'Запись уже обработана. Очередь обновлена.', 'cooklook' ),
);

$render_request = static function ( $request, $merge_form_id = '' ) use ( $page, $post_url ) {
	?>
	<div class="cooklook-search-row">
		<?php if ( $merge_form_id ) : ?>
			<label class="cooklook-search-query">
				<input type="checkbox" name="fragment_ids[]" value="<?php echo esc_attr( $request->id ); ?>" form="<?php echo esc_attr( $merge_form_id ); ?>">
				<?php echo esc_html( $request->query ); ?>
			</label>
			<input type="hidden" name="fragment_versions[<?php echo esc_attr( $request->id ); ?>]" value="<?php echo esc_attr( cooklook_search_row_version( $request ) ); ?>" form="<?php echo esc_attr( $merge_form_id ); ?>">
		<?php else : ?>
			<strong class="cooklook-search-query"><?php echo esc_html( $request->query ); ?></strong>
		<?php endif; ?>
		<span class="cooklook-search-count"><?php echo esc_html( sprintf( __( 'Поисков — %s', 'cooklook' ), number_format_i18n( (int) $request->count ) ) ); ?></span>
		<div class="cooklook-search-actions">
			<?php foreach ( array( 'approve_search' => __( 'Одобрить', 'cooklook' ), 'reject_search' => __( 'Отклонить', 'cooklook' ) ) as $action => $label ) : ?>
				<form method="post" action="<?php echo esc_url( $post_url ); ?>">
					<input type="hidden" name="action" value="<?php echo esc_attr( $action ); ?>">
					<input type="hidden" name="request_id" value="<?php echo esc_attr( $request->id ); ?>">
					<input type="hidden" name="request_version" value="<?php echo esc_attr( cooklook_search_row_version( $request ) ); ?>">
					<input type="hidden" name="paged" value="<?php echo esc_attr( $page ); ?>">
					<input type="hidden" name="_wpnonce" value="<?php echo esc_attr( wp_create_nonce( $action . '_' . $request->id ) ); ?>">
					<button type="submit" class="button"><?php echo esc_html( $label ); ?><span class="screen-reader-text"> «<?php echo esc_html( $request->query ); ?>»</span></button>
				</form>
			<?php endforeach; ?>
		</div>
	</div>
	<?php
};
?>
<div class="wrap">
	<h1><?php esc_html_e( 'Модерация поисковых запросов', 'cooklook' ); ?></h1>
	<?php if ( isset( $notices[ $args['notice'] ] ) ) : ?>
		<div role="status" class="notice <?php echo 'missing' === $args['notice'] ? 'notice-info' : 'notice-success'; ?> is-dismissible"><p><?php echo esc_html( $notices[ $args['notice'] ] ); ?></p></div>
	<?php endif; ?>
	<?php if ( $args['groups'] ) : ?>
		<p><?php echo esc_html( sprintf( __( 'Записей в очереди — %s', 'cooklook' ), number_format_i18n( $args['total'] ) ) ); ?></p>
		<ul class="widefat cooklook-search-queue">
			<?php foreach ( $args['groups'] as $group ) : ?>
				<?php
				$request        = $group['request'];
				$variants       = $group['variants'];
				$has_suggestion = $group['suggestion'] !== $request->query;
				$merge_form_id  = 'cooklook-merge-' . (int) $request->id;
				?>
				<li>
					<?php if ( $has_suggestion ) : ?>
						<div class="cooklook-search-proposal">
							<span class="description"><?php esc_html_e( 'Возможная формулировка', 'cooklook' ); ?></span>
							<strong class="cooklook-search-query"><?php echo esc_html( $group['suggestion'] ); ?></strong>
						</div>
					<?php else : ?>
						<?php $render_request( $request ); ?>
					<?php endif; ?>
					<details>
						<summary><?php
							echo esc_html( $variants
								? sprintf( __( 'Проверить похожие запросы (%s)', 'cooklook' ), number_format_i18n( 1 + count( $variants ) ) )
								: __( 'Исправить запрос', 'cooklook' ) );
						?></summary>
						<div class="cooklook-search-editor">
							<form id="<?php echo esc_attr( $merge_form_id ); ?>" method="post" action="<?php echo esc_url( $post_url ); ?>">
								<input type="hidden" name="action" value="cooklook_merge_search">
								<input type="hidden" name="request_id" value="<?php echo esc_attr( $request->id ); ?>">
								<input type="hidden" name="request_version" value="<?php echo esc_attr( cooklook_search_row_version( $request ) ); ?>">
								<input type="hidden" name="paged" value="<?php echo esc_attr( $page ); ?>">
								<input type="hidden" name="_wpnonce" value="<?php echo esc_attr( wp_create_nonce( 'cooklook_merge_search_' . $request->id ) ); ?>">
								<label>
									<?php esc_html_e( 'Итоговая формулировка', 'cooklook' ); ?>
									<input type="text" name="canonical_query" value="<?php echo esc_attr( $group['suggestion'] ); ?>" minlength="2" maxlength="120" required>
								</label>
							</form>
							<?php if ( $has_suggestion ) : ?>
								<p class="description"><?php esc_html_e( 'Основная запись в очереди', 'cooklook' ); ?></p>
								<?php $render_request( $request ); ?>
							<?php endif; ?>
							<?php if ( $variants ) : ?>
								<p><?php esc_html_e( 'Отметьте фрагменты, которые относятся к этой фразе. Для самостоятельного запроса можно отдельно выбрать «Одобрить» или «Отклонить».', 'cooklook' ); ?></p>
								<ul class="cooklook-search-variants">
									<?php foreach ( $variants as $variant ) : ?>
										<li><?php $render_request( $variant, $merge_form_id ); ?></li>
									<?php endforeach; ?>
								</ul>
								<p class="description"><?php esc_html_e( 'При объединении сохраняется наибольшее число поисков среди основной фразы и отмеченных вариантов.', 'cooklook' ); ?></p>
							<?php endif; ?>
							<button type="submit" class="button button-primary" form="<?php echo esc_attr( $merge_form_id ); ?>"><?php esc_html_e( 'Сохранить в очереди', 'cooklook' ); ?></button>
						</div>
					</details>
				</li>
			<?php endforeach; ?>
		</ul>
	<?php else : ?>
		<p><?php esc_html_e( 'Нет запросов для модерации.', 'cooklook' ); ?></p>
	<?php endif; ?>
	<?php if ( $args['pages'] > 1 ) : ?>
		<nav class="cooklook-search-pagination" aria-label="<?php esc_attr_e( 'Страницы очереди', 'cooklook' ); ?>">
			<?php $list_url = admin_url( 'admin.php?page=search-moderation' ); ?>
			<?php if ( $page > 1 ) : ?>
				<a class="button" rel="prev" href="<?php echo esc_url( add_query_arg( 'paged', $page - 1, $list_url ) ); ?>"><?php esc_html_e( 'Назад', 'cooklook' ); ?></a>
			<?php endif; ?>
			<span><?php echo esc_html( sprintf( __( 'Страница %1$s из %2$s', 'cooklook' ), number_format_i18n( $page ), number_format_i18n( $args['pages'] ) ) ); ?></span>
			<?php if ( $page < $args['pages'] ) : ?>
				<a class="button" rel="next" href="<?php echo esc_url( add_query_arg( 'paged', $page + 1, $list_url ) ); ?>"><?php esc_html_e( 'Далее', 'cooklook' ); ?></a>
			<?php endif; ?>
		</nav>
	<?php endif; ?>
</div>
