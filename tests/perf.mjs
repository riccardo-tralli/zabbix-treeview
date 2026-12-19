// Benchmark of the Hosts tree module on a large installation.
//
//   python3 scripts/perf.py create      # 10 000 hosts, 60 000 triggers, 1 000 problems
//   cd tests && node perf.mjs
//   python3 scripts/perf.py clean && python3 scripts/seed.py
//
// Measures the API calls made by a refresh, the refresh endpoint (time, payload), the page load, rendering in
// the browser (refresh, expand all, search) and the write actions on many hosts (folder rename, multi-host move).

import { chromium } from 'playwright';

const BASE = process.env.ZBX_BASE || 'http://localhost:8080';
const RUNS = 5;

const USERS = {
	admin: {username: 'Admin', password: 'zabbix'},
	operator: {username: 'operator', password: 'ReadWrite#2026'}
};

async function api(method, params, token = null) {
	const headers = {'Content-Type': 'application/json-rpc'};

	if (token) {
		headers.Authorization = `Bearer ${token}`;
	}

	const response = await fetch(`${BASE}/api_jsonrpc.php`, {method: 'POST', headers,
		body: JSON.stringify({jsonrpc: '2.0', method, params, id: 1})
	});
	const text = await response.text();
	const data = JSON.parse(text);

	if (data.error) {
		throw new Error(`${method}: ${data.error.message} ${data.error.data}`);
	}

	return {result: data.result, bytes: text.length};
}

function stats(values) {
	const sorted = [...values].sort((a, b) => a - b);
	const median = sorted[Math.floor(sorted.length / 2)];

	return `median ${median.toFixed(0)} ms (min ${sorted[0].toFixed(0)}, max ${sorted.at(-1).toFixed(0)})`;
}

function kb(bytes) {
	return `${(bytes / 1024).toFixed(0)} KiB`;
}

async function timeIt(fn) {
	const start = performance.now();
	const result = await fn();

	return [performance.now() - start, result];
}

async function apiCalls(token) {
	console.log('\nAPI calls of one refresh (Admin, measured from outside the frontend)');

	const output = ['hostid', 'name', 'status', 'maintenance_status', 'maintenance_type'];
	const problem_get = {output: ['objectid', 'severity', 'acknowledged'], source: 0, object: 0, suppressed: false};
	const {result: problems} = await api('problem.get', problem_get, token);
	const triggerids = [...new Set(problems.map(problem => problem.objectid))];

	const calls = [
		['host.get (tags)', 'host.get', {output, selectTags: ['tag', 'value'], preservekeys: true}],
		['problem.get', 'problem.get', problem_get],
		[`trigger.get (${triggerids.length} problem triggers)`, 'trigger.get',
			{output: ['triggerid'], selectHosts: ['hostid'], triggerids, preservekeys: true}],
		['for comparison: host.get selectTriggers', 'host.get',
			{output, selectTags: ['tag', 'value'], selectTriggers: ['triggerid'], preservekeys: true}]
	];

	for (const [name, method, params] of calls) {
		const times = [];
		let bytes = 0;

		for (let i = 0; i < RUNS; i++) {
			const [ms, response] = await timeIt(() => api(method, params, token));
			times.push(ms);
			bytes = response.bytes;
		}

		console.log(`  ${name.padEnd(42)} ${stats(times)}, response ${kb(bytes)}`);
	}
}

async function session(browser, user) {
	const context = await browser.newContext({viewport: {width: 1400, height: 1000}});
	const page = await context.newPage();
	const errors = [];

	page.on('pageerror', error => errors.push(String(error)));
	page.on('console', message => message.type() === 'error' && errors.push(message.text()));

	await page.goto(`${BASE}/index.php`);
	await page.fill('#name', user.username);
	await page.fill('#password', user.password);
	await Promise.all([page.waitForURL(/zabbix\.php/), page.click('#enter')]);

	return {context, page, errors};
}

async function pageMetrics(browser, user, label) {
	console.log(`\nPage (${label})`);

	const {context, page, errors} = await session(browser, user);
	const loads = [];

	for (let i = 0; i < RUNS; i++) {
		const [ms] = await timeIt(async () => {
			await page.goto(`${BASE}/zabbix.php?action=hoststree.view`);
			await page.waitForSelector('#hoststree .hoststree-root');
		});
		loads.push(ms);
	}

	const html = await page.content();
	console.log(`  page load until the tree is shown  ${stats(loads)}, HTML ${kb(html.length)}`);

	const refresh = await page.evaluate(async runs => {
		const times = [];
		let bytes = 0;

		for (let i = 0; i < runs; i++) {
			const start = performance.now();
			const response = await fetch('zabbix.php?action=hoststree.view.refresh');
			const text = await response.text();
			times.push(performance.now() - start);
			bytes = text.length;
		}

		return {times, bytes};
	}, RUNS);
	console.log(`  refresh request (server + transfer) ${stats(refresh.times)}, JSON ${kb(refresh.bytes)}`);

	// Use the public API of the page: refresh() re-renders with fresh data; expand/collapse via the buttons.
	const timings = await page.evaluate(async runs => {
		const tree = document.getElementById('hoststree');
		const settle = () => new Promise(resolve => requestAnimationFrame(() => setTimeout(resolve)));
		const out = {refresh: [], expand_all: [], collapse_all: [], search: [], clear: []};

		const timeSync = (key, fn) => {
			const start = performance.now();
			fn();
			tree.getBoundingClientRect();
			document.body.offsetHeight;
			out[key].push(performance.now() - start);
		};

		for (let i = 0; i < runs; i++) {
			// Refresh = request + setData + render (top-level folders open).
			const start = performance.now();
			await view.refresh();
			tree.getBoundingClientRect();
			out.refresh.push(performance.now() - start);
			await settle();

			timeSync('expand_all', () => document.querySelector('.js-hoststree-expand-all').click());
			out.tiles = tree.querySelectorAll('.hoststree-host').length;
			out.folders = tree.querySelectorAll('.hoststree-folder').length;
			await settle();
			timeSync('collapse_all', () => document.querySelector('.js-hoststree-collapse-all').click());
			await settle();

			const search = document.getElementById('hoststree-filter-search');
			search.value = 'perf-001';
			timeSync('search', () => search.dispatchEvent(new KeyboardEvent('keydown', {key: 'Enter', bubbles: true})));
			out.search_tiles = tree.querySelectorAll('.hoststree-host').length;
			await settle();
			search.value = '';
			timeSync('clear', () => search.dispatchEvent(new KeyboardEvent('keydown', {key: 'Enter', bubbles: true})));
			await settle();
		}

		return out;
	}, RUNS);

	console.log(`  refresh incl. render (top level open) ${stats(timings.refresh)}`);
	console.log(`  expand all (${timings.tiles} tiles, ${timings.folders} folders)  ${stats(timings.expand_all)}`);
	console.log(`  collapse all                        ${stats(timings.collapse_all)}`);
	console.log(`  search "perf-001" (${timings.search_tiles} tiles)        ${stats(timings.search)}`);
	console.log(`  clear search                        ${stats(timings.clear)}`);

	const memory = await page.evaluate(() => performance.memory?.usedJSHeapSize ?? 0);

	if (memory) {
		console.log(`  JS heap after the runs              ${(memory / 1048576).toFixed(0)} MiB`);
	}

	// Leave the saved state collapsed, as found.
	await page.click('.js-hoststree-collapse-all');
	await page.waitForTimeout(600);

	console.log(`  JavaScript errors: ${errors.length}${errors.length ? ` (${errors[0]})` : ''}`);
	await context.close();
}

async function writeMetrics(browser, token) {
	console.log('\nWrite actions (Admin)');

	const {context, page} = await session(browser, USERS.admin);
	await page.goto(`${BASE}/zabbix.php?action=hoststree.view`);
	await page.waitForSelector('#hoststree .hoststree-root');

	const post = (action, data, hosts = []) => page.evaluate(async ({action, data, hosts}) => {
		const token = document.documentElement.innerHTML
			.match(new RegExp(`"${action.replaceAll('.', '\\.')}":"(\\w+)"`))?.[1];
		const body = new URLSearchParams({_csrf_token: token, ...data});

		hosts.forEach((host, i) => {
			body.append(`hosts[${i}][hostid]`, host.hostid);
			body.append(`hosts[${i}][source]`, host.source);
		});

		const start = performance.now();
		const response = await (await fetch(`zabbix.php?action=${action}`, {method: 'POST', body})).json();

		return {ms: performance.now() - start, response};
	}, {action, data, hosts});

	let result = await post('hoststree.folder.move', {source: 'Site-01', target: 'Site-01-renamed'});
	console.log(`  rename a folder with ${result.response.success?.messages?.[0] ?? '?'}  ${result.ms.toFixed(0)} ms`
		+ (result.response.error ? ` ERROR ${JSON.stringify(result.response.error)}` : ''));
	result = await post('hoststree.folder.move', {source: 'Site-01-renamed', target: 'Site-01'});
	console.log(`  rename it back                      ${result.ms.toFixed(0)} ms`);

	const {result: hosts} = await api('host.get', {output: ['hostid', 'host'], search: {host: 'perf-'},
		selectTags: ['tag', 'value'], tags: [{tag: 'tree', value: 'Site-02/', operator: 0}], limit: 200}, token);
	const moves = hosts.map(host => ({hostid: host.hostid, source: host.tags.find(tag => tag.tag === 'tree').value}));

	result = await post('hoststree.host.move', {target: 'Perf-moved'}, moves);
	console.log(`  move ${moves.length} selected hosts               ${result.ms.toFixed(0)} ms`
		+ (result.response.error ? ` ERROR ${JSON.stringify(result.response.error)}` : ` (${result.response.success.title})`));

	result = await post('hoststree.folder.move', {source: 'Perf-moved', target: 'Site-02/Area-01/Moved'});
	console.log(`  move that folder (${moves.length} hosts) back under Site-02  ${result.ms.toFixed(0)} ms`);

	await context.close();
}

const token = (await api('user.login', USERS.admin)).result;
const {result: host_count} = await api('host.get', {countOutput: true}, token);
const {result: problem_count} = await api('problem.get', {countOutput: true}, token);
console.log(`Installation: ${host_count} hosts, ${problem_count} problems`);

await apiCalls(token);

const browser = await chromium.launch();

try {
	await pageMetrics(browser, USERS.admin, 'Admin, Super admin');
	await pageMetrics(browser, USERS.operator, 'operator, Admin user type: host.get editable at page load');
	await writeMetrics(browser, token);
}
finally {
	await browser.close();
}
