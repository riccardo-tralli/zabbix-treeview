// End-to-end checks for the Hosts tree module: Zabbix API + headless Chromium + PHP log scan.
//
//   cd tests && npm install && node e2e.mjs [--screenshots]
//
// Requires the docker stack running, scripts/seed.py and scripts/enable-module.py applied.

import { chromium } from 'playwright';
import { execFileSync } from 'node:child_process';
import { mkdirSync } from 'node:fs';

const BASE = process.env.ZBX_BASE || 'http://localhost:8080';
const SCREENSHOTS = process.argv.includes('--screenshots');
const SHOT_DIR = new URL('../docs/screenshots/', import.meta.url).pathname;

export const USERS = {
	admin: {username: 'Admin', password: 'zabbix'},
	viewer: {username: 'viewer', password: 'ReadOnly#2026'},
	operator: {username: 'operator', password: 'ReadWrite#2026'}
};

let passed = 0;
let failed = 0;
const started_at = new Date();

function check(name, condition, details = '') {
	if (condition) {
		passed++;
		console.log(`  ok   ${name}`);
	}
	else {
		failed++;
		console.log(`  FAIL ${name}${details ? `\n       ${details}` : ''}`);
	}
}

async function api(method, params = {}, token = null) {
	const headers = {'Content-Type': 'application/json-rpc'};

	if (token) {
		headers.Authorization = `Bearer ${token}`;
	}

	const response = await fetch(`${BASE}/api_jsonrpc.php`, {
		method: 'POST',
		headers,
		body: JSON.stringify({jsonrpc: '2.0', method, params, id: 1})
	});
	const data = await response.json();

	if (data.error) {
		throw new Error(`${method}: ${data.error.message} ${data.error.data}`);
	}

	return data.result;
}

async function apiLogin(user) {
	return api('user.login', {username: user.username, password: user.password});
}

async function newSession(browser, user) {
	const context = await browser.newContext({viewport: {width: 1400, height: 1000}});
	const page = await context.newPage();
	const errors = [];

	page.on('console', message => message.type() === 'error' && errors.push(message.text()));
	page.on('pageerror', error => errors.push(String(error)));

	await page.goto(`${BASE}/index.php`);
	await page.fill('#name', user.username);
	await page.fill('#password', user.password);
	await Promise.all([page.waitForURL(/zabbix\.php/), page.click('#enter')]);

	return {context, page, errors};
}

async function openTree(page) {
	await page.goto(`${BASE}/zabbix.php?action=hoststree.view`);
	await page.waitForSelector('#hoststree .hoststree-root');
}

/** Folder <li> by path. */
function folder(page, path) {
	return page.locator(`.hoststree-folder[data-path="${path}"]`);
}

async function expandPath(page, path) {
	const parts = path.split('/');

	for (let i = 1; i <= parts.length; i++) {
		const node = folder(page, parts.slice(0, i).join('/'));

		if (!(await node.evaluate(el => el.classList.contains('is-open')))) {
			await node.locator(':scope > .hoststree-row .hoststree-toggle').click();
		}
	}
}

async function hostNamesIn(page, path) {
	return folder(page, path).locator(':scope > ul > .hoststree-hosts .hoststree-host-name').allInnerTexts();
}

/** Start from a known state: everything collapsed (saved in the profile). */
async function resetState(page) {
	await page.click('.js-hoststree-collapse-all');
	await page.waitForTimeout(700);
}

async function shot(page, name) {
	if (SCREENSHOTS) {
		mkdirSync(SHOT_DIR, {recursive: true});
		await page.screenshot({path: `${SHOT_DIR}${name}.png`});
	}
}

// ---------------------------------------------------------------------------------------------------------------------

async function phase1(browser) {
	console.log('\nPhase 1 – read-only tree (Admin)');

	const token = await apiLogin(USERS.admin);
	const api_hosts = await api('host.get', {output: ['hostid', 'name'], selectTags: ['tag', 'value']}, token);
	const expected_srv = api_hosts
		.filter(h => h.tags.some(t => t.tag === 'tree' && t.value === 'Milano/LAN/Server'))
		.map(h => h.name).sort();
	const expected_unclassified = api_hosts
		.filter(h => !h.tags.some(t => t.tag === 'tree' && t.value.replaceAll('/', '').trim() !== ''))
		.map(h => h.name).sort((a, b) => a.localeCompare(b, undefined, {numeric: true, sensitivity: 'base'}));

	const {context, page, errors} = await newSession(browser, USERS.admin);

	const monitoring = await page.locator('a', {hasText: 'Monitoring'}).first().locator('xpath=..')
		.locator('ul li a').allInnerTexts();
	check('menu: Monitoring → Hosts tree right after Hosts',
		monitoring.indexOf('Hosts tree') === monitoring.indexOf('Hosts') + 1, JSON.stringify(monitoring));

	await openTree(page);
	check('page title', (await page.title()).endsWith('Hosts tree'));
	check('menu item is selected', await page.locator('li.is-selected > a', {hasText: 'Hosts tree'}).count() > 0);

	await resetState(page);
	const top = await page.locator('.hoststree-root > .hoststree-folder > .hoststree-row .hoststree-folder-name')
		.allInnerTexts();
	check('top-level folders sorted, Unclassified last',
		JSON.stringify(top) === JSON.stringify(['Milano', 'Napoli', 'Roma', 'Torino', 'Unclassified']),
		JSON.stringify(top));

	await expandPath(page, 'Milano/LAN/Server');
	const srv = await hostNamesIn(page, 'Milano/LAN/Server');
	check('Milano/LAN/Server hosts match host.get', JSON.stringify(srv) === JSON.stringify(expected_srv),
		`${JSON.stringify(srv)} vs ${JSON.stringify(expected_srv)}`);

	const milano_count = await folder(page, 'Milano').locator(':scope > .hoststree-row .hoststree-count').innerText();
	check('folder count is recursive (Milano = 11)', milano_count === '(11)', milano_count);

	await folder(page, '/').locator(':scope > .hoststree-row .hoststree-toggle').click();
	const unclassified = await hostNamesIn(page, '/');
	check('Unclassified holds hosts without a valid tree tag',
		JSON.stringify(unclassified) === JSON.stringify(expected_unclassified),
		`${JSON.stringify(unclassified)} vs ${JSON.stringify(expected_unclassified)}`);

	// Profile persistence.
	await page.waitForTimeout(800);
	await page.reload();
	await page.waitForSelector('#hoststree .hoststree-root');
	check('expanded state survives reload (Milano/LAN/Server open)',
		await folder(page, 'Milano/LAN/Server').evaluate(el => el.classList.contains('is-open')));
	check('collapsed state survives reload (Roma closed)',
		!(await folder(page, 'Roma').evaluate(el => el.classList.contains('is-open'))));

	// Standard host context menu.
	await page.locator('.hoststree-host-name', {hasText: 'mi-srv-01'}).first().click();
	const menu = page.locator('.menu-popup-top');
	await menu.waitFor({timeout: 5000});
	const menu_text = (await menu.innerText()).toLowerCase();
	check('click on host opens the standard host menu',
		['inventory', 'latest data', 'problems', 'configuration', 'scripts'].every(label => menu_text.includes(label)),
		menu_text.replace(/\s+/g, ' '));
	await shot(page, 'host-menu');
	await page.keyboard.press('Escape');

	// Expand all / collapse all.
	await page.click('.js-hoststree-expand-all');
	const open_all = await page.locator('.hoststree-folder:not(.is-open)').count();
	check('Expand all opens every folder', open_all === 0, `${open_all} closed`);
	await shot(page, 'tree-expanded');
	await page.click('.js-hoststree-collapse-all');
	check('Collapse all closes every folder', await page.locator('.hoststree-folder.is-open').count() === 0);

	// State endpoint security and validation.
	const no_csrf = await page.evaluate(async () => {
		const response = await fetch('zabbix.php?action=hoststree.state.update', {
			method: 'POST', body: new URLSearchParams({'expanded[]': 'Milano'})
		});
		return response.json();
	});
	check('state update without CSRF token is rejected', no_csrf.error?.title === 'Access denied',
		JSON.stringify(no_csrf));

	const csrf = await page.evaluate(() => document.documentElement.innerHTML.match(/"hoststree\.state\.update":"(\w+)"/)?.[1]);
	const invalid = await page.evaluate(async csrf => {
		const body = new URLSearchParams({_csrf_token: csrf});
		body.append('expanded[]', 'Milano//LAN');
		const response = await fetch('zabbix.php?action=hoststree.state.update', {method: 'POST', body});
		return response.json();
	}, csrf);
	check('state update rejects non-normalized paths', invalid.error?.messages?.[0] === 'Invalid folder list.',
		JSON.stringify(invalid));

	await page.click('.js-hoststree-expand-all');
	await page.waitForTimeout(700);
	await shot(page, 'tree');

	check('no JavaScript errors', errors.length === 0, errors.join('\n       '));
	await context.close();
}

async function phase1ReadOnly(browser) {
	console.log('\nPhase 1 – read-only user (viewer)');

	const token = await apiLogin(USERS.viewer);
	const api_hosts = await api('host.get', {output: ['hostid', 'name']}, token);

	const {context, page, errors} = await newSession(browser, USERS.viewer);
	await openTree(page);
	await page.click('.js-hoststree-expand-all');

	const names = await page.locator('.hoststree-host-name').allInnerTexts();
	check('viewer sees exactly the hosts host.get returns for them',
		JSON.stringify([...new Set(names)].sort()) === JSON.stringify(api_hosts.map(h => h.name).sort()),
		`${names.length} in tree, ${api_hosts.length} from API`);
	check('viewer does not see "Zabbix server" (no permission)', !names.includes('Zabbix server'));

	await page.locator('.hoststree-host-name', {hasText: 'rm-web-01'}).click();
	const menu = page.locator('.menu-popup-top');
	await menu.waitFor({timeout: 5000});
	const menu_text = (await menu.innerText()).toLowerCase();
	check('viewer gets the host menu without configuration links',
		menu_text.includes('latest data') && !menu_text.includes('configuration'),
		menu_text.replace(/\s+/g, ' '));
	await page.keyboard.press('Escape');

	check('no JavaScript errors', errors.length === 0, errors.join('\n       '));
	await context.close();
}

// ---------------------------------------------------------------------------------------------------------------------

const PROBLEMS_SH = new URL('../scripts/problems.sh', import.meta.url).pathname;

function problems(...args) {
	execFileSync(PROBLEMS_SH, args, {stdio: 'pipe'});
}

/** Wait until the server has (un)registered the problems we expect. */
async function waitFor(predicate, timeout = 20000, step = 500) {
	const until = Date.now() + timeout;

	while (Date.now() < until) {
		if (await predicate()) {
			return true;
		}

		await new Promise(resolve => setTimeout(resolve, step));
	}

	return false;
}

/**
 * Expected worst severity and per-severity counts per folder path, computed independently from the module:
 * problem.get + trigger.get selectHosts (instead of host.get selectTriggers).
 */
async function expectedFolderStats(token) {
	const hosts = await api('host.get', {output: ['hostid', 'status'], selectTags: ['tag', 'value']}, token);
	const problems_list = await api('problem.get', {output: ['objectid', 'severity'], suppressed: false}, token);
	const triggers = problems_list.length > 0
		? await api('trigger.get', {output: ['triggerid'], selectHosts: ['hostid'],
			triggerids: [...new Set(problems_list.map(p => p.objectid))]}, token)
		: [];
	const trigger_hosts = Object.fromEntries(triggers.map(t => [t.triggerid, t.hosts.map(h => h.hostid)]));
	const host_counts = {};

	for (const problem of problems_list) {
		for (const hostid of trigger_hosts[problem.objectid] || []) {
			host_counts[hostid] ??= [0, 0, 0, 0, 0, 0];
			host_counts[hostid][problem.severity]++;
		}
	}

	const folders = {};
	const add = (path, hostid) => {
		folders[path] ??= new Set();
		folders[path].add(hostid);
	};

	for (const host of hosts) {
		const paths = host.tags.filter(t => t.tag === 'tree')
			.map(t => t.value.split('/').map(x => x.trim()).filter(Boolean).join('/')).filter(Boolean);

		if (paths.length == 0) {
			add('/', host.hostid);
		}

		for (const path of paths) {
			const parts = path.split('/');

			for (let i = 1; i <= parts.length; i++) {
				add(parts.slice(0, i).join('/'), host.hostid);
			}
		}
	}

	const status = Object.fromEntries(hosts.map(h => [h.hostid, h.status]));
	const result = {};

	for (const [path, hostids] of Object.entries(folders)) {
		const counts = [0, 0, 0, 0, 0, 0];

		for (const hostid of hostids) {
			if (status[hostid] == 0 && host_counts[hostid]) {
				host_counts[hostid].forEach((count, severity) => counts[severity] += count);
			}
		}

		result[path] = {counts, severity: counts.findLastIndex(count => count > 0)};
	}

	return {folders: result, host_counts};
}

/**
 * Severity and badge counts of every folder, each read while the folder is closed (open folders have no badge):
 * starting from everything collapsed, read one level, open it, read the next level, and so on.
 */
async function closedFolderStats(page) {
	await page.click('.js-hoststree-collapse-all');

	const result = {};

	for (let level = 1; ; level++) {
		const stats = await treeFolderStats(page, level);

		if (Object.keys(stats).length == 0) {
			return result;
		}

		Object.assign(result, stats);

		for (const path of Object.keys(stats)) {
			await folder(page, path).locator(':scope > .hoststree-row .hoststree-toggle').click();
		}
	}
}

async function treeFolderStats(page, level) {
	return page.evaluate(level => Object.fromEntries([...document.querySelectorAll(
		`.hoststree-folder[aria-level="${level}"]`
	)].map(el => {
		const counts = [0, 0, 0, 0, 0, 0];

		el.querySelectorAll(':scope > .hoststree-row .hoststree-badge').forEach(badge => {
			counts[badge.dataset.severity] = Number(badge.textContent);
		});

		return [el.dataset.path, {counts, severity: Number(el.dataset.severity)}];
	})), level);
}

async function setModuleConfig(token, config) {
	const [module] = await api('module.get', {output: ['moduleid'], filter: {id: 'hoststree'}}, token);
	await api('module.update', {moduleid: module.moduleid, config}, token);
}

async function phase2(browser) {
	console.log('\nPhase 2 – colours, badges, refresh (Admin)');

	const token = await apiLogin(USERS.admin);

	problems('clear');
	problems('demo');
	await waitFor(async () => (await api('problem.get', {countOutput: true}, token)) >= 11);

	const {context, page, errors} = await newSession(browser, USERS.admin);
	await openTree(page);

	const expected = await expectedFolderStats(token);
	const actual = await closedFolderStats(page);
	const mismatches = Object.keys(expected.folders).filter(path =>
		JSON.stringify(expected.folders[path]) !== JSON.stringify(actual[path]));
	check('every closed folder: worst severity and badge counts match problem.get + trigger.get',
		mismatches.length == 0 && Object.keys(actual).length == Object.keys(expected.folders).length,
		mismatches.map(p => `${p}: expected ${JSON.stringify(expected.folders[p])}, got ${JSON.stringify(actual[p])}`)
			.join('\n       '));

	check('folder inherits the worst child severity (Milano = Disaster)', actual['Milano']?.severity === 5);
	check('folder without problems has no badge (Napoli)', actual['Napoli']?.severity === -1
		&& JSON.stringify(actual['Napoli'].counts) === '[0,0,0,0,0,0]');

	await page.click('.js-hoststree-expand-all');
	check('open folders show no badge (problems are shown on their hosts)',
		await page.locator('.hoststree-folder.is-open > .hoststree-row .hoststree-badges').count() === 0);
	await folder(page, 'Torino').locator(':scope > .hoststree-row .hoststree-toggle').click();
	check('closing a folder shows its badge again (Torino)',
		await folder(page, 'Torino').locator(':scope > .hoststree-row .hoststree-badges').count() === 1);
	await page.click('.js-hoststree-expand-all');

	const tile = name => page.locator('.hoststree-host', {has: page.locator('.hoststree-host-name', {hasText: name})})
		.first();
	check('host tile is not coloured, its badge carries the severity (mi-srv-02 = Average)',
		await tile('mi-srv-02').evaluate(el => el.dataset.severity === '3' && !el.classList.contains('average-bg')));
	check('folder names are not coloured', await page.locator('.hoststree-folder-name[class*="-bg"]').count() === 0);
	await folder(page, 'Milano').locator(':scope > .hoststree-row .hoststree-toggle').click();
	check('badges use the Zabbix joined badge style (problem-icon-link, white text, no gap)',
		await page.locator('.hoststree-folder[data-path="Milano"] > .hoststree-row .hoststree-badges').evaluate(el => {
			const items = [...el.querySelectorAll('.problem-icon-list-item')];
			const gap = items.length > 1
				? items[1].getBoundingClientRect().left - items[0].getBoundingClientRect().right : 0;
			return el.classList.contains('problem-icon-link') && items.length === 5 && Math.abs(gap) < 0.5
				&& getComputedStyle(items[0]).color === 'rgb(255, 255, 255)';
		}));
	await folder(page, 'Milano').locator(':scope > .hoststree-row .hoststree-toggle').click();
	check('host badges list each severity (mi-srv-02: Average 1, Warning 1)',
		JSON.stringify(await tile('mi-srv-02').locator('.hoststree-badge').allInnerTexts()) === '["1","1"]');
	check('host badges link to Monitoring → Problems for the host',
		(await tile('mi-srv-02').locator('a.hoststree-badges').getAttribute('href')).includes('action=problem.view'));
	check('disabled host is grey and has no badge (mi-prn-02)',
		await tile('mi-prn-02').evaluate(el => el.classList.contains('is-disabled')
			&& el.querySelector('.hoststree-badges') === null));
	check('host in maintenance shows the wrench icon (rm-srv-03)',
		await tile('rm-srv-03').locator('.hoststree-maintenance').count() === 1);
	check('suppressed problem of the host in maintenance is not counted by default',
		await tile('rm-srv-03').evaluate(el => el.dataset.severity === '-1'));

	await tile('mi-srv-02').locator('.hoststree-badges').hover();
	const hint = await page.locator('.hintbox-wrap, .overlay-dialogue.wordbreak').last().innerText().catch(() => '');
	check('badge hint shows severity names', hint.includes('Average: 1') && hint.includes('Warning: 1'), hint);

	await shot(page, 'severities');

	// Manual refresh picks up a new problem without reloading the page.
	problems('raise', 'na-srv-01', 'disaster');
	await waitFor(async () => (await api('problem.get', {countOutput: true, hostids: await hostid(token, 'na-srv-01')},
		token)) > 0);
	const requests = [];
	page.on('request', request => request.url().includes('hoststree.view.refresh') && requests.push(request));
	await page.evaluate(() => view.refresh());
	await page.waitForFunction(() =>
		document.querySelector('.hoststree-folder[data-path="Napoli"]')?.dataset.severity === '5');
	check('AJAX refresh updates colours without reloading (Napoli → Disaster)', true);
	check('refresh uses a single GET request to hoststree.view.refresh',
		requests.length === 1 && requests[0].method() === 'GET');
	check('expanded folders are kept after a refresh',
		await page.locator('.hoststree-folder:not(.is-open)').count() === 0);

	// Refresh errors are reported and cleared.
	await page.route('**/zabbix.php?action=hoststree.view.refresh*', route => route.fulfill({status: 500, body: 'oops'}));
	await page.evaluate(() => view.refresh());
	await page.waitForSelector('.msg-bad');
	const error_text = await page.locator('.msg-bad').innerText();
	check('failed refresh shows a clear error and marks the timestamp stale',
		error_text.includes('Unexpected server error') && error_text.includes('HTTP 500')
			&& await page.locator('#hoststree-updated.is-stale').count() === 1, error_text);
	await page.unroute('**/zabbix.php?action=hoststree.view.refresh*');

	// The browser logs the injected HTTP 500 on the console; that one is expected.
	const injected = errors.findIndex(error => error.includes('status of 500'));
	if (injected != -1) {
		errors.splice(injected, 1);
	}
	await page.evaluate(() => view.refresh());
	await page.waitForFunction(() => document.querySelector('#hoststree-updated:not(.is-stale)') !== null);
	check('next successful refresh removes the error', await page.locator('.msg-bad').count() === 0);

	// Settings dialog (Super admin).
	await page.click('.js-hoststree-settings');
	const dialog = page.locator('.overlay-dialogue.modal');
	await page.waitForSelector('#hoststree-tag');
	check('settings dialog opens', (await dialog.innerText()).includes('Hosts tree settings'));
	await shot(page, 'settings');

	await page.fill('#hoststree-tag', '   ');
	await dialog.locator('.js-submit').click();
	await dialog.locator('.msg-bad').waitFor();
	check('settings validation: empty tag is rejected with a clear message',
		(await dialog.locator('.msg-bad').innerText()).includes('Tag name'));

	await page.fill('#hoststree-tag', 'tree');
	await page.locator('#label-hoststree-refresh').click();
	await page.locator('z-select#hoststree-refresh li[value="10"]').click();
	await page.check('#hoststree-show-suppressed');
	await Promise.all([page.waitForEvent('load'), dialog.locator('.js-submit').click()]);
	await page.waitForSelector('#hoststree .hoststree-root');

	const toolbar = await page.locator('.hoststree-toolbar').innerText();
	check('settings saved: refresh 10 s and suppressed problems shown in the toolbar',
		toolbar.includes('10 seconds') && toolbar.includes('suppressed problems included'), toolbar);
	check('success message after saving settings', (await page.locator('.msg-good').innerText()).includes('Settings updated'));
	check('suppressed problems counted when enabled (rm-srv-03 = High)',
		await tile('rm-srv-03').evaluate(el => el.dataset.severity === '4'));

	// Automatic refresh with the configured interval.
	problems('resolve', 'na-srv-01', 'disaster');
	const auto = await waitFor(() => page.evaluate(() =>
		document.querySelector('.hoststree-folder[data-path="Napoli"]')?.dataset.severity === '-1'), 25000);
	check('periodic refresh (10 s) clears the resolved problem by itself', auto);

	// Hidden tab: no polling.
	const hidden_requests = [];
	const on_request = request => request.url().includes('hoststree.view.refresh') && hidden_requests.push(1);
	page.on('request', on_request);
	await page.evaluate(() => {
		Object.defineProperty(document, 'visibilityState', {configurable: true, get: () => 'hidden'});
		document.dispatchEvent(new Event('visibilitychange'));
	});
	await page.waitForTimeout(12000);
	check('no refresh requests while the tab is hidden', hidden_requests.length === 0, `${hidden_requests.length} requests`);
	await page.evaluate(() => {
		Object.defineProperty(document, 'visibilityState', {configurable: true, get: () => 'visible'});
		document.dispatchEvent(new Event('visibilitychange'));
	});
	await page.waitForTimeout(1000);
	check('refresh resumes immediately when the tab becomes visible', hidden_requests.length === 1,
		`${hidden_requests.length} requests`);
	page.off('request', on_request);

	await setModuleConfig(token, {});

	check('no JavaScript errors', errors.length === 0, errors.join('\n       '));
	await context.close();
}

async function hostid(token, name) {
	return (await api('host.get', {output: ['hostid'], filter: {host: name}}, token))[0].hostid;
}

async function phase2ReadOnly(browser) {
	console.log('\nPhase 2 – read-only user (viewer)');

	const {context, page, errors} = await newSession(browser, USERS.viewer);
	await openTree(page);

	const token = await apiLogin(USERS.viewer);
	const expected = await expectedFolderStats(token);
	const actual = await closedFolderStats(page);
	const mismatches = Object.keys(expected.folders).filter(path =>
		JSON.stringify(expected.folders[path]) !== JSON.stringify(actual[path]));
	check('viewer: badges match what the viewer may see', mismatches.length == 0, mismatches.join(', '));

	check('viewer has no settings button', await page.locator('.js-hoststree-settings').count() === 0);

	const edit = await page.evaluate(async () =>
		(await fetch('zabbix.php?action=hoststree.settings.edit')).json());
	check('viewer cannot open the settings dialog', edit.error?.title === 'Access denied', JSON.stringify(edit));

	const refresh = await page.evaluate(async () =>
		(await fetch('zabbix.php?action=hoststree.view.refresh')).json());
	check('viewer can use the refresh endpoint', 'tree' in refresh && !('error' in refresh));

	check('no JavaScript errors', errors.length === 0, errors.join('\n       '));
	await context.close();
}

// ---------------------------------------------------------------------------------------------------------------------

async function selectZ(page, id, value) {
	await page.locator(`z-select#${id} > button`).click();
	await page.locator(`z-select#${id} li[value="${value}"]`).click();
}

async function shownHosts(page) {
	return [...new Set(await page.locator('.hoststree-host-name').allInnerTexts())].sort();
}

async function waitFilterSaved(page) {
	await page.waitForTimeout(900);
}

async function filters(browser) {
	console.log('\nFilters and search (Admin)');

	const token = await apiLogin(USERS.admin);
	const api_hosts = await api('host.get', {output: ['hostid', 'name', 'status', 'maintenance_status'],
		selectTags: ['tag', 'value']}, token);
	const by_name = names => names.sort();
	const {host_counts} = await expectedFolderStats(token);

	const {context, page, errors} = await newSession(browser, USERS.admin);
	await openTree(page);

	if (await page.locator('.js-hoststree-filter-reset').isEnabled()) {
		await page.click('.js-hoststree-filter-reset');
	}

	await page.click('.js-hoststree-collapse-all');
	await waitFilterSaved(page);

	check('summary shows the total without a filter',
		(await page.locator('#hoststree-filter-summary').innerText()) === `${api_hosts.length} hosts`);
	check('Reset is disabled without a filter', await page.locator('.js-hoststree-filter-reset').isDisabled());

	// Search by host name.
	await page.fill('#hoststree-filter-search', 'SRV');
	await page.waitForFunction(() => document.querySelector('#hoststree-filter-summary').classList.contains('is-filtered'));
	const srv = by_name(api_hosts.filter(h => h.name.toLowerCase().includes('srv')).map(h => h.name));
	check('search by host name (case-insensitive) shows exactly the matching hosts',
		JSON.stringify(await shownHosts(page)) === JSON.stringify(srv), JSON.stringify(await shownHosts(page)));
	check('folders with matches open automatically while searching',
		await page.locator('.hoststree-folder:not(.is-open)').count() === 0);
	check('summary shows "N of M hosts"',
		(await page.locator('#hoststree-filter-summary').innerText()) === `${srv.length} of ${api_hosts.length} hosts`);
	check('matches are highlighted', (await page.locator('mark.hoststree-mark').first().innerText()) === 'srv');
	check('folder count shows matching/total (Milano 4/11)',
		(await folder(page, 'Milano').locator(':scope > .hoststree-row .hoststree-count').innerText()) === '(4/11)');
	await shot(page, 'filter-search');

	// Closing a folder while filtering does not touch the saved state.
	await folder(page, 'Roma').locator(':scope > .hoststree-row .hoststree-toggle').click();
	check('folders can be closed while filtering',
		!(await folder(page, 'Roma').evaluate(el => el.classList.contains('is-open'))));

	// Search by folder name shows everything inside it.
	await page.fill('#hoststree-filter-search', 'roma');
	await page.waitForTimeout(500);
	const roma = by_name(api_hosts.filter(h => h.tags.some(t => t.tag === 'tree' && t.value.startsWith('Roma/')))
		.map(h => h.name));
	check('search by folder name shows all hosts of that folder',
		JSON.stringify(await shownHosts(page)) === JSON.stringify(roma), JSON.stringify(await shownHosts(page)));
	check('a new search reopens folders closed during the previous one',
		await folder(page, 'Roma').evaluate(el => el.classList.contains('is-open')));

	await page.fill('#hoststree-filter-search', 'no-such-host');
	await page.waitForTimeout(500);
	check('no match: clear message', (await page.locator('.hoststree-empty').innerText()) === 'No hosts match the filter.');

	// Escape clears the search.
	await page.locator('#hoststree-filter-search').press('Escape');
	check('Escape clears the search', (await page.inputValue('#hoststree-filter-search')) === ''
		&& (await page.locator('#hoststree-filter-summary').innerText()) === `${api_hosts.length} hosts`);
	check('after clearing, the saved expanded state is back (all collapsed)',
		await page.locator('.hoststree-folder.is-open').count() === 0);

	// Minimum severity.
	await selectZ(page, 'hoststree-filter-severity', 3);
	await page.waitForTimeout(300);
	const severe = by_name(api_hosts.filter(h => h.status == 0 && (host_counts[h.hostid] || []).slice(3)
		.some(count => count > 0)).map(h => h.name));
	check('minimum severity Average shows hosts with Average or worse problems',
		JSON.stringify(await shownHosts(page)) === JSON.stringify(severe), JSON.stringify(await shownHosts(page)));
	await selectZ(page, 'hoststree-filter-severity', -1);

	// Status.
	await selectZ(page, 'hoststree-filter-status', 1);
	await page.waitForTimeout(300);
	check('status Disabled shows only disabled hosts', JSON.stringify(await shownHosts(page)) ===
		JSON.stringify(by_name(api_hosts.filter(h => h.status == 1).map(h => h.name))));
	await selectZ(page, 'hoststree-filter-status', -1);

	// Maintenance + persistence in the profile.
	await selectZ(page, 'hoststree-filter-maintenance', 1);
	await page.waitForTimeout(300);
	const in_maintenance = by_name(api_hosts.filter(h => h.maintenance_status == 1).map(h => h.name));
	check('maintenance filter shows hosts in maintenance',
		JSON.stringify(await shownHosts(page)) === JSON.stringify(in_maintenance), JSON.stringify(await shownHosts(page)));

	await page.evaluate(() => view.refresh());
	await page.waitForTimeout(500);
	check('filter is kept after an AJAX refresh',
		JSON.stringify(await shownHosts(page)) === JSON.stringify(in_maintenance));

	await waitFilterSaved(page);
	await page.reload();
	await page.waitForSelector('#hoststree .hoststree-root');
	check('filter is restored from the profile after reload',
		JSON.stringify(await shownHosts(page)) === JSON.stringify(in_maintenance)
			&& await page.locator('z-select#hoststree-filter-maintenance').evaluate(el => el.value) === '1');

	await page.click('.js-hoststree-filter-reset');
	check('Reset clears every filter',
		(await page.locator('#hoststree-filter-summary').innerText()) === `${api_hosts.length} hosts`);
	await waitFilterSaved(page);

	// Endpoint validation and CSRF.
	const csrf = await page.evaluate(() => document.documentElement.innerHTML.match(/"hoststree\.filter\.update":"(\w+)"/)?.[1]);
	const invalid = await page.evaluate(async csrf => (await fetch('zabbix.php?action=hoststree.filter.update', {
		method: 'POST',
		body: new URLSearchParams({_csrf_token: csrf, filter_severity: '9', filter_status: '-1', filter_maintenance: '-1'})
	})).json(), csrf);
	check('filter endpoint rejects invalid values', invalid.error?.messages?.[0] === 'Invalid filter values.',
		JSON.stringify(invalid));
	const no_csrf = await page.evaluate(async () => (await fetch('zabbix.php?action=hoststree.filter.update', {
		method: 'POST', body: new URLSearchParams({filter_severity: '-1', filter_status: '-1', filter_maintenance: '-1'})
	})).json());
	check('filter endpoint rejects requests without CSRF token', no_csrf.error?.title === 'Access denied');

	check('no JavaScript errors', errors.length === 0, errors.join('\n       '));
	await context.close();
}

async function filtersReadOnly(browser) {
	console.log('\nFilters and search (viewer)');

	const token = await apiLogin(USERS.viewer);
	const api_hosts = await api('host.get', {output: ['name']}, token);

	const {context, page, errors} = await newSession(browser, USERS.viewer);
	await openTree(page);
	await page.fill('#hoststree-filter-search', 'server');
	await page.waitForTimeout(500);
	check('viewer: search does not reveal hosts without permission ("Zabbix server")',
		!(await shownHosts(page)).includes('Zabbix server'));
	await page.click('.js-hoststree-filter-reset');
	check('viewer: total counts only permitted hosts',
		(await page.locator('#hoststree-filter-summary').innerText()) === `${api_hosts.length} hosts`);
	await waitFilterSaved(page);

	check('no JavaScript errors', errors.length === 0, errors.join('\n       '));
	await context.close();
}

function phpLog() {
	console.log('\nPHP / web server log');

	const since = Math.floor(started_at.getTime() / 1000) - 5;
	let log = '';

	try {
		log = execFileSync('docker', ['logs', '--since', String(since), 'zbx-web'], {encoding: 'utf8', stdio: 'pipe'});
	}
	catch (e) {
		log = (e.stdout || '') + (e.stderr || '');
	}

	const problems = log.split('\n').filter(line => /PHP (Warning|Notice|Fatal|Parse|Deprecated)|said into stderr|\[error\]|hoststree/i.test(line)
		&& !/ "(GET|POST) /.test(line));
	check('no PHP warnings/errors in zbx-web log during the run', problems.length === 0, problems.slice(0, 10).join('\n       '));
}

// ---------------------------------------------------------------------------------------------------------------------

const browser = await chromium.launch();

try {
	await phase1(browser);
	await phase1ReadOnly(browser);
	await phase2(browser);
	await phase2ReadOnly(browser);
	await filters(browser);
	await filtersReadOnly(browser);
}
finally {
	await browser.close();
}

phpLog();

console.log(`\n${passed} passed, ${failed} failed`);
process.exit(failed > 0 ? 1 : 0);
