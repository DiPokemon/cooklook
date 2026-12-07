document.addEventListener('DOMContentLoaded', function () {
	var input = document.getElementById('ajax-search-input');
	var results = document.getElementById('search_results');
	var popular = document.getElementById('popular_queries');
	if (!input || !results) return;
	var timer, controller, sequence = 0, displayedTerm = '';
	function search(term, current) {
		controller = new AbortController();
		fetch(cooklookSearch.ajax_url, {
			method: 'POST', signal: controller.signal, credentials: 'same-origin',
			body: new URLSearchParams({ action: 'ajax_search', nonce: cooklookSearch.nonce, search: term })
		}).then(function (response) {
			if (!response.ok) throw new Error('search');
			return response.text();
		}).then(function (html) {
			if (current !== sequence) return;
			results.innerHTML = html;
			displayedTerm = term;
		}).catch(function (error) {
			if (error.name !== 'AbortError' && current === sequence) results.textContent = 'Не удалось выполнить поиск. Повторите попытку.';
		}).finally(function () { if (current === sequence) results.removeAttribute('aria-busy'); });
	}
	input.addEventListener('input', function () {
		var term = input.value.trim(), current = ++sequence;
		clearTimeout(timer);
		if (controller) controller.abort();
		displayedTerm = '';
		results.textContent = '';
		var length = Array.from(term).length;
		if (popular) popular.hidden = length >= 2;
		if (length < 2 || length > 120) {
			results.removeAttribute('aria-busy');
			return;
		}
		results.setAttribute('aria-busy', 'true');
		timer = setTimeout(function () { search(term, current); }, 350);
	});
	function recordSelection(event) {
		if (event.defaultPrevented || !displayedTerm || !event.target.closest('a.search_result')) return;
		if (event.type === 'auxclick' && event.button !== 1) return;
		// Keep the native link navigation, including clicks that open a new tab.
		fetch(cooklookSearch.ajax_url, {
			method: 'POST', credentials: 'same-origin', mode: 'same-origin', keepalive: true,
			body: new URLSearchParams({ action: 'cooklook_select_search', nonce: cooklookSearch.nonce, search: displayedTerm })
		}).catch(function () { /* The recipe link also works if recording fails. */ });
	}
	results.addEventListener('click', recordSelection);
	results.addEventListener('auxclick', recordSelection);
});
