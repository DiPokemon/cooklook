jQuery(function ($) {
	var form = $('#editable-steps-form'), message = $('#manager-message');
	var publication = $('#manager-publication');
	var retryAction = $('#manager-retry-action'), restartAction = $('#manager-restart-action');
	var queueSelect = $('#manager-queue'), reasonInput = $('#manager-conflict-reason');
	var scope = window.location.pathname + ':' + cooklookManager.user_id;
	var publicationKey = 'cooklook-manager-publication:' + scope;
	var cursorKey = 'cooklook-manager-after-id:' + scope;
	var queueKey = 'cooklook-manager-queue:' + scope;
	var hasServerPublication = typeof cooklookManager.last_publication === 'string';
	var positions = { drafts: 0, conflicts: 0 }, queue = 'drafts', conflictReason = '';
	var busy = false, loaded = false, editedSteps = false;

	function showPublication(receipt) {
		publication.text(receipt).prop('hidden', !receipt);
	}

	if (hasServerPublication) showPublication(cooklookManager.last_publication);
	try {
		if (!hasServerPublication) showPublication(window.sessionStorage.getItem(publicationKey) || '');
		if (window.sessionStorage.getItem(queueKey) === 'conflicts') queue = 'conflicts';
		Object.keys(positions).forEach(function (name) {
			var cursor = Number(window.sessionStorage.getItem(positionKey(name)));
			if (Number.isSafeInteger(cursor) && cursor > 0) positions[name] = cursor;
		});
	} catch (error) {
		// The current tab can still work when session storage is unavailable.
	}

	queueSelect.val(queue);

	function positionKey(name) {
		return name === 'drafts' ? cursorKey : cursorKey + ':conflicts';
	}

	function rememberPosition(recipeId, name) {
		name = name || queue;
		positions[name] = Number(recipeId);
		try {
			window.sessionStorage.setItem(positionKey(name), String(positions[name]));
		} catch (error) {
			// The position remains available until this page is reloaded.
		}
	}

	function setBusy(value) {
		busy = value;
		queueSelect.prop('disabled', value);
		$('#retry-recipe, #restart-recipe-pass').prop('disabled', value);
		$('#skip-recipe').prop('disabled', value || !loaded);
		$('#manager-flag').prop('disabled', value || !loaded || queue === 'conflicts');
		$('#save-steps').prop('disabled', value || !loaded || queue === 'conflicts' || !!reasonInput.val().trim());
		$('#manager-resolve').prop('disabled', value || !loaded || queue !== 'conflicts');
		reasonInput.prop('readOnly', value);
		$('#steps-table-body textarea, #recipe_time input').prop('readOnly', value || queue === 'conflicts');
		$('#manager-publish-action').prop('hidden', queue === 'conflicts');
		$('#manager-flag-fields, #manager-flag-action').prop('hidden', !loaded || queue === 'conflicts');
		$('#manager-resolve-action, #manager-reason-display').prop('hidden', !loaded || queue !== 'conflicts');
	}
	function errorText(data, fallback) { return typeof data === 'string' ? data : data && data.message || fallback; }
	function failure(xhr, fallback) { message.text(errorText(xhr.responseJSON && xhr.responseJSON.data, fallback)); }
	function canLeave(keepReason) {
		if (!keepReason && reasonInput.val().trim()) return window.confirm('Перейти дальше без сохранения причины и правок рецепта?');
		return !editedSteps || window.confirm('Перейти дальше без сохранения изменений шагов и времени?');
	}

	function originalRecipeUrl(url) {
		// Filter the query in place so recipe parameters keep their original encoding and order.
		return url.replace(/^([^?#]*)\?([^#]*)/, function (match, path, query) {
			var parameters = query.split('&').filter(function (parameter) {
				var entry = new URLSearchParams(parameter).entries().next().value;
				if (!entry) return true;
				var name = entry[0], value = entry[1];
				if (/^utm_/i.test(name) || /^(gclid|yclid|fbclid|_gl)$/i.test(name)) return false;
				return !(/^(ref|referer|referrer|source|from)$/i.test(name) && /cook-?look/i.test(value));
			});
			return path + (parameters.length ? '?' + parameters.join('&') : '');
		});
	}

	function load() {
		if (busy) return;
		message.text('Загрузка черновика…');
		retryAction.prop('hidden', true);
		restartAction.prop('hidden', true);
		loaded = false;
		editedSteps = false;
		conflictReason = '';
		reasonInput.val('');
		$('#manager-reason-display').empty();
		$('#current-recipe-id').val('');
		$('#recipe-title, #recipe-ingredients, #steps-table-body, #recipe_time').empty();
		$('#recipe-image').prop('hidden', true);
		setBusy(true);
		$.post(cooklookManager.ajax_url, { action: 'get_random_draft_recipe', nonce: cooklookManager.nonce, after_id: positions[queue], queue: queue }, null, 'json')
			.done(function (response) {
				if (response && response.success === false) { message.text(response.data); return; }
				var recipe = response && response.success === true && response.data;
				if (recipe && recipe.pass_complete) {
					message.text(recipe.message);
					restartAction.prop('hidden', false);
					return;
				}
				if (!recipe || !(Number(recipe.ID) > positions[queue])) {
					message.text('Не удалось подтвердить загрузку следующего черновика.');
					retryAction.prop('hidden', false);
					return;
				}
				loaded = true;
				conflictReason = recipe.conflict_reason || '';
				if (queue === 'conflicts') {
					$('#manager-reason-display').text(conflictReason ? 'Причина: ' + conflictReason : 'Причина не указана.');
				}
				message.empty();
				$('#current-recipe-id').val(recipe.ID);
				$('#recipe-title')
					.append($('<a>', { href: recipe.edit_link, target: '_blank', rel: 'noopener' }).text(recipe.title))
					.append($('<small>').text(' (ID ' + recipe.ID + ')'));
				$('#recipe-ingredients').text(recipe.ingredients.length ? 'Ингредиенты: ' + recipe.ingredients.join(', ') : 'Ингредиенты не указаны.');
				if (recipe.image) $('#recipe-image').attr('src', recipe.image).prop('hidden', false);
				var count = Math.max(recipe.steps.length, recipe.original_steps.length, 1);
				for (var index = 0; index < count; index++) {
					var row = $('<tr>');
					$('<td>').text(recipe.original_steps[index] || '').appendTo(row);
					$('<td>').append($('<textarea>', { name: 'steps_texts[]', rows: 5, required: true, 'aria-label': 'Шаг ' + (index + 1) }).val(recipe.steps[index] || '').prop('readOnly', queue === 'conflicts')).appendTo(row);
					$('#steps-table-body').append(row);
				}
				[['recipe_time', 'Время приготовления', recipe.time], ['recipe_prep', 'Время подготовки', recipe.prep]].forEach(function (field) {
					$('#recipe_time').append($('<label>').text(field[1] + ' (мин.) ').append($('<input>', { type: 'number', name: field[0], min: 0, max: 525600, required: true }).val(field[2]).prop('readOnly', queue === 'conflicts')));
				});
				if (recipe.url) {
					$('#recipe_time').append($('<a>', {
						href: originalRecipeUrl(recipe.url),
						target: '_blank',
						rel: 'noopener noreferrer',
						referrerpolicy: 'no-referrer'
					}).text('Оригинальный рецепт'));
				}
			}).fail(function (xhr) {
				failure(xhr, 'Не удалось загрузить черновик.');
				if (xhr.status !== 401 && xhr.status !== 403) retryAction.prop('hidden', false);
			}).always(function () { setBusy(false); });
	}
	form.on('input', function (event) {
		if (loaded && event.target.name) editedSteps = true;
	});
	reasonInput.on('input', function () { setBusy(busy); });

	queueSelect.on('change', function () {
		var next = queueSelect.val();
		if (busy || (next !== 'drafts' && next !== 'conflicts') || !canLeave()) { queueSelect.val(queue); return; }
		queue = next;
		try { window.sessionStorage.setItem(queueKey, queue); } catch (error) { /* The tab still keeps its queue. */ }
		load();
	});

	function movedRecipe(recipeId, result) {
		var destination = queue === 'conflicts' ? 'drafts' : 'conflicts';
		if (Number(recipeId) <= positions[destination]) rememberPosition(0, destination);
		rememberPosition(recipeId);
		$('#manager-review-result').text(result + ' ID ' + recipeId + ' — ' + $('#recipe-title a').text()).prop('hidden', false);
	}

	function changeConflict(decision) {
		if (busy || !loaded || (decision === 'resolve') !== (queue === 'conflicts') || !canLeave(decision === 'flag')) return;
		var recipeId = $('#current-recipe-id').val();
		var data = { action: 'set_recipe_conflict', nonce: cooklookManager.nonce, recipe_id: recipeId, decision: decision };
		if (decision === 'flag') data.reason = reasonInput.val();
		else data.expected_reason = conflictReason;
		setBusy(true);
		var moved = false;
		$.post(cooklookManager.ajax_url, data, null, 'json').done(function (response) {
			if (!response || !response.success) { message.text(errorText(response && response.data, 'Не удалось сохранить отметку.')); return; }
			movedRecipe(recipeId, response.data);
			moved = true;
		}).fail(function (xhr) {
			failure(xhr, 'Не удалось подтвердить изменение отметки.');
		}).always(function () { setBusy(false); if (moved) load(); });
	}
	$('#manager-flag').on('click', function () { changeConflict('flag'); });
	$('#manager-resolve').on('click', function () { changeConflict('resolve'); });

	form.on('submit', function (event) {
		event.preventDefault();
		if (busy || !loaded || queue === 'conflicts' || reasonInput.val().trim() || !this.reportValidity()) return;
		var recipeId = $('#current-recipe-id').val();
		var recipeTitle = $('#recipe-title a').text();
		var data = form.serializeArray();
		data.push({ name: 'action', value: 'save_recipe_steps' }, { name: 'nonce', value: cooklookManager.nonce });
		message.empty();
		setBusy(true);
		var advance = false;
		function publicationError(data) {
			if (data && data.code === 'conflict_flagged') {
				movedRecipe(recipeId, data.message);
				advance = true;
			} else {
				message.text(errorText(data, 'Не удалось подтвердить публикацию рецепта.'));
			}
		}
		$.post(cooklookManager.ajax_url, data, null, 'json').done(function (response) {
			if (!response || !response.success) { publicationError(response && response.data); return; }
			advance = true;
			var receipt = response.data + ' ID ' + recipeId + ' — ' + recipeTitle;
			showPublication(receipt);
			if (!hasServerPublication) {
				try {
					window.sessionStorage.setItem(publicationKey, receipt);
				} catch (error) {
					// The confirmation is already visible on the page.
				}
			}
			rememberPosition(recipeId);
			$('#manager-draft-count').text(Math.max(0, Number($('#manager-draft-count').text()) - 1));
			$('#manager-published-count').text(Number($('#manager-published-count').text()) + 1);
		}).fail(function (xhr) {
			publicationError(xhr.responseJSON && xhr.responseJSON.data);
		}).always(function () { setBusy(false); if (advance) load(); });
	});
	$('#skip-recipe').on('click', function () {
		if (busy || !loaded || !canLeave()) return;
		rememberPosition($('#current-recipe-id').val());
		load();
	});
	$('#retry-recipe').on('click', load);
	$('#restart-recipe-pass').on('click', function () {
		if (busy) return;
		rememberPosition(0);
		load();
	});
	load();
});
