'use strict';
const assert = require('node:assert/strict');
const { readFileSync } = require('node:fs');
const { join } = require('node:path');
const { runInNewContext } = require('node:vm');

function element() {
	const listeners = {};
	return {
		addEventListener(name, callback) { listeners[name] = callback; },
		emit(type, props = {}) { listeners[type]?.({ type, ...props }); },
		setAttribute(name, value) { this[name] = value; },
		removeAttribute(name) { delete this[name]; }
	};
}

async function test() {
	const input = element(), results = element(), popular = element(), form = element();
	const document = element();
	document.getElementById = id => ({
		'ajax-search-input': input, search_results: results, popular_queries: popular, 'ajax-search-form': form
	})[id];
	const requests = [];
	let timer;
	runInNewContext(readFileSync(join(__dirname, '../static/js/ajax-search.js'), 'utf8'), {
		document, URLSearchParams, AbortController, cooklookSearch: { ajax_url: '/wp-admin/admin-ajax.php', nonce: 'valid' },
		setTimeout(callback) { timer = callback; }, clearTimeout() { timer = null; },
		fetch(url, options) {
			return new Promise(resolve => requests.push({
				options, finish: html => resolve({ ok: true, text: async () => html })
			}));
		}
	});
	document.emit('DOMContentLoaded');
	const type = text => { input.value = text; input.emit('input'); };
	const flush = () => new Promise(resolve => setImmediate(resolve));
	const link = { closest: selector => selector === 'a.search_result' };
	const full = 'Творожная запеканка с ромом и лимонной цедрой';
	type('Т');
	assert.equal(timer, null);
	type('Тво');
	type('Творожная');
	timer();
	type(full);
	assert.ok(requests[0].options.signal.aborted);
	timer();
	assert.deepEqual(requests.map(r => r.options.body.get('action')), ['ajax_search', 'ajax_search']);
	results.emit('click', { target: link });
	assert.equal(requests.length, 2, 'Never attribute a click while displayed results are stale');
	requests[1].finish('final results');
	await flush();
	requests[0].finish('old results');
	await flush();
	assert.equal(results.innerHTML, 'final results');
	assert.equal(results['aria-busy'], undefined);
	results.emit('auxclick', { target: link, button: 2 });
	form.emit('submit');
	popular.emit('click', { target: link });
	assert.equal(requests.length, 2, 'Native forms and popular links use their own result page');
	results.emit('click', { target: link });
	assert.equal(requests.length, 3);
	const selected = requests[2].options;
	assert.equal(selected.body.get('search'), full);
	assert.equal(selected.body.get('action'), 'cooklook_select_search');
	assert.equal(selected.body.get('nonce'), 'valid');
	assert.equal(selected.method, 'POST');
	assert.equal(selected.keepalive, true);
	type('');
	results.emit('click', { target: link });
	assert.equal(requests.length, 3);
	assert.equal(popular.hidden, false);
}
test().then(() => console.log('PASS: autocomplete, out-of-order results, completed search selection and native navigation.'))
	.catch(error => { console.error(error); process.exitCode = 1; });
