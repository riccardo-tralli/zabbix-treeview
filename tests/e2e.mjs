// End-to-end checks for the Hosts tree module: Zabbix API + headless Chromium + PHP log scan.
//
//   cd tests && npm install && node e2e.mjs [--screenshots]
//
// Requires the docker stack running, scripts/seed.py and scripts/enable-module.py applied.

import { chromium } from 'playwright';
import { execFileSync } from 'node:child_process';
import { mkdirSync } from 'node:fs';

const BASE = process.env.ZBX_BASE || 'http://localhost:8080';
// Another stack (e.g. docker-compose.70.yml): ZBX_BASE, ZBX_URL (API, for the scripts), ZBX_WEB_CONTAINER,
// ZBX_SERVER_CONTAINER (zabbix_sender in scripts/problems.sh).
const WEB_CONTAINER = process.env.ZBX_WEB_CONTAINER || 'zbx-web';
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

/**
 * Screenshot for the docs, cropped to the union of the given elements (selectors or locators) plus a margin.
 *
 * @param {Page}   page
 * @param {string} name
 * @param {Array}  targets
 * @param {Object} options  {width: max width of the page content while capturing, max_height, pad, pad_bottom}
 */
async function shot(page, name, targets, {width = 760, max_height = 560, pad = 12, pad_bottom = pad} = {}) {
	if (!SCREENSHOTS) {
		return;
	}

	mkdirSync(SHOT_DIR, {recursive: true});

	// Narrow the page content so that the crop is not mostly empty space; let dialogs finish their animation.
	const style = await page.addStyleTag({
		content: `.hoststree-wrapper, #hoststree-filter { max-width: ${width}px; }`
	});
	await page.waitForTimeout(400);

	const boxes = [];

	for (const target of targets) {
		const locator = typeof target === 'string' ? page.locator(target) : target;

		for (const item of await locator.all()) {
			const box = await item.isVisible() ? await item.boundingBox() : null;

			if (box !== null && box.width > 0) {
				boxes.push(box);
			}
		}
	}

	if (boxes.length == 0) {
		throw new Error(`screenshot ${name}: nothing to capture`);
	}

	const scroll = await page.evaluate(() => ({x: window.scrollX, y: window.scrollY}));
	const x = Math.max(0, Math.min(...boxes.map(b => b.x)) - pad + scroll.x);
	const y = Math.max(0, Math.min(...boxes.map(b => b.y)) - pad + scroll.y);
	const right = Math.max(...boxes.map(b => b.x + b.width)) + pad + scroll.x;
	const bottom = Math.max(...boxes.map(b => b.y + b.height)) + pad_bottom + scroll.y;

	await page.screenshot({path: `${SHOT_DIR}${name}.png`, fullPage: true,
		clip: {x, y, width: right - x, height: Math.min(bottom - y, max_height)}
	});
	await style.evaluate(el => el.remove());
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
	await shot(page, 'host-menu', [tileOf(page, 'mi-srv-01'), '.menu-popup-top']);
	await page.keyboard.press('Escape');

	// Expand all / collapse all.
	await page.click('.js-hoststree-expand-all');
	const open_all = await page.locator('.hoststree-folder:not(.is-open)').count();
	check('Expand all opens every folder', open_all === 0, `${open_all} closed`);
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
 * Expected worst severity and per-severity counts per folder path, computed independently from the module, the way
 * Monitoring → Hosts counts problems (CControllerHost): monitored triggers of the hosts that do not depend on a
 * trigger in problem state, then their problems without symptoms (the module goes the other way round).
 */
async function expectedFolderStats(token) {
	const hosts = await api('host.get', {output: ['hostid', 'status'], selectTags: ['tag', 'value']}, token);
	const triggers = await api('trigger.get', {output: ['triggerid'], selectHosts: ['hostid'],
		hostids: hosts.map(h => h.hostid), monitored: true, skipDependent: true}, token);
	const problems_list = triggers.length > 0
		? await api('problem.get', {output: ['objectid', 'severity'], objectids: triggers.map(t => t.triggerid),
			suppressed: false, symptom: false}, token)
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
	await tile('rm-srv-03').locator('.hoststree-maintenance').click();
	const maintenance_hint = await page.locator('.hintbox-static').last().innerText({timeout: 5000}).catch(() => '');
	check('clicking the wrench shows the maintenance type', maintenance_hint.includes('In maintenance [Maintenance with'),
		maintenance_hint);
	await page.keyboard.press('Escape');
	await page.evaluate(() => hintBox.deleteAll());
	check('suppressed problem of the host in maintenance is not counted by default',
		await tile('rm-srv-03').evaluate(el => el.dataset.severity === '-1'));

	await tile('mi-srv-02').locator('.hoststree-badges').hover();
	const hint = await page.locator('.hintbox-wrap, .overlay-dialogue.wordbreak').last().innerText().catch(() => '');
	check('badge hint shows severity names', hint.includes('Average: 1') && hint.includes('Warning: 1'), hint);

	await shot(page, 'severities', ['.hoststree-toolbar', folder(page, 'Milano'), '.hintbox-wrap'], {pad_bottom: 2});

	// Hover shows the hint, a click goes straight to Monitoring → Problems.
	await folder(page, 'Torino').locator(':scope > .hoststree-row .hoststree-toggle').click();
	const torino_href = await folder(page, 'Torino').locator(':scope > .hoststree-row a.hoststree-badges')
		.getAttribute('href').catch(() => '');
	const torino_ids = new URL(torino_href, BASE).searchParams.getAll('hostids[]').sort();
	const torino_expected = [await hostid(token, 'to-plc-01'), await hostid(token, 'to-plc-03')].sort();
	check('closed folder badge links to Problems for its hosts with problems (Torino)',
		JSON.stringify(torino_ids) === JSON.stringify(torino_expected), torino_href);
	await tile('mi-srv-02').locator('a.hoststree-badges').click();
	await page.waitForURL(/action=problem\.view/);
	await page.getByText('test problem on mi-srv-02').first().waitFor({timeout: 10000}).catch(() => {});
	const problem_hosts = await page.locator('main').innerText().catch(() => '');
	check('clicking a host badge opens Monitoring → Problems for that host only',
		new URL(page.url()).searchParams.getAll('hostids[]').join() === await hostid(token, 'mi-srv-02')
			&& problem_hosts.includes('test problem on mi-srv-02')
			&& !problem_hosts.includes('test problem on mi-srv-01'), page.url());
	await page.goBack();
	await page.waitForSelector('.hoststree-host');
	await page.click('.js-hoststree-expand-all');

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
	await shot(page, 'settings', ['.overlay-dialogue.modal']);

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

const SERVER_CONTAINER = process.env.ZBX_SERVER_CONTAINER || 'zbx-server';

function send(host, key, value) {
	try {
		execFileSync('docker', ['exec', SERVER_CONTAINER, 'zabbix_sender', '-z', '127.0.0.1', '-s', host, '-k', key,
			'-o', String(value)], {stdio: 'pipe'});
	}
	catch (e) {
		throw new Error(`zabbix_sender ${host} ${key}=${value}: ${e.stdout}`);
	}
}

/** Badge counts of a host tile: [count_sev0, ..., count_sev5]. */
async function tileCounts(page, name) {
	return page.locator('.hoststree-host', {has: page.locator('.hoststree-host-name', {hasText: new RegExp(`^${name}$`)})})
		.first().evaluate(el => {
			const counts = [0, 0, 0, 0, 0, 0];
			el.querySelectorAll('.hoststree-badge').forEach(badge => counts[badge.dataset.severity] = Number(badge.textContent));
			return counts;
		});
}

/**
 * Problems are counted like Monitoring → Hosts: problems of dependent triggers whose dependency is in problem state,
 * symptom problems and problems of triggers with a disabled item are left out.
 */
async function problemCounting(browser) {
	console.log('\nProblem counting – same rules as Monitoring → Hosts (Admin)');

	const token = await apiLogin(USERS.admin);
	const DEP = 'na-srv-02', SYMPTOM = 'to-srv-02', DISABLED = 'rm-srv-01';
	const ids = Object.fromEntries((await api('host.get', {output: ['hostid', 'host'],
		filter: {host: [DEP, SYMPTOM, DISABLED]}}, token)).map(h => [h.host, h.hostid]));
	const problem_count = async (hostid, extra = {}) =>
		api('problem.get', {countOutput: true, hostids: hostid, ...extra}, token);

	const test_hostids = Object.values(ids);
	// Only these hosts are reset: later phases use the demo problems raised in phase 2 (none on these hosts).
	const resolve_test_problems = () => [DEP, SYMPTOM, DISABLED].forEach(host => problems('resolve', host, 'all'));

	resolve_test_problems();
	await waitFor(async () => (await problem_count(test_hostids)) == 0);

	// Dependency: the "down" trigger depends on the "up" trigger, both in problem state. The server does not raise a
	// dependent trigger while its dependency is in problem state, so "down" goes first.
	const itemids = (await api('item.create', ['up', 'down'].map(name => ({
		hostid: ids[DEP], name: `Treeview dependency ${name}`, key_: `treeview.dep[${name}]`, type: 2, value_type: 3,
		history: '1d', trends: '0'
	})), token)).itemids;
	const [up_triggerid, down_triggerid] = (await api('trigger.create', ['up', 'down'].map((name, i) => ({
		description: `Dependency ${name} on {HOST.NAME}`, expression: `last(/${DEP}/treeview.dep[${name}])>0`,
		priority: i == 0 ? 4 : 2, manual_close: 1
	})), token)).triggerids;
	await api('trigger.update', {triggerid: down_triggerid, dependencies: [{triggerid: up_triggerid}]}, token);
	execFileSync('docker', ['exec', SERVER_CONTAINER, 'zabbix_server', '-R', 'config_cache_reload'], {stdio: 'pipe'});
	const accepted = await waitFor(async () => {
		try {
			send(DEP, 'treeview.dep[down]', 1);
			return true;
		}
		catch (e) {
			return false;
		}
	}, 30000, 2000);
	await waitFor(async () => (await problem_count(ids[DEP])) == 1, 30000);
	send(DEP, 'treeview.dep[up]', 1);
	await waitFor(async () => (await problem_count(ids[DEP])) == 2);

	// Symptom: the Warning problem is ranked as a symptom of the High problem.
	problems('raise', SYMPTOM, 'high');
	problems('raise', SYMPTOM, 'warning');
	await waitFor(async () => (await problem_count(ids[SYMPTOM])) == 2);
	const symptom_events = await api('problem.get', {output: ['eventid', 'severity'], hostids: ids[SYMPTOM]}, token);
	const cause = symptom_events.find(p => p.severity == 4), symptom = symptom_events.find(p => p.severity == 2);
	await api('event.acknowledge', {eventids: [symptom.eventid], action: 0x100, cause_eventid: cause.eventid}, token);
	await waitFor(async () => (await problem_count(ids[SYMPTOM], {symptom: true})) == 1);

	// Disabled item: the problem stays open, but its trigger is no longer monitored.
	problems('raise', DISABLED, 'average');
	await waitFor(async () => (await problem_count(ids[DISABLED])) == 1);
	const [disabled_item] = await api('item.get', {output: ['itemid'], hostids: ids[DISABLED],
		filter: {key_: 'treeview.problem[3]'}}, token);
	await api('item.update', {itemid: disabled_item.itemid, status: 1}, token);

	const registered = [await problem_count(ids[DEP]), await problem_count(ids[SYMPTOM]),
		await problem_count(ids[SYMPTOM], {symptom: true}), await problem_count(ids[DISABLED])];
	check('test problems registered (2 dependency, 1 cause + 1 symptom, 1 on a disabled item)',
		accepted && JSON.stringify(registered) === '["2","2","1","1"]', `accepted ${accepted}, ${JSON.stringify(registered)}`);

	const {context, page, errors} = await newSession(browser, USERS.admin);

	try {
		await openTree(page);
		await page.click('.js-hoststree-expand-all');

		check('problem of a dependent trigger is not counted (only the High "up" problem)',
			JSON.stringify(await tileCounts(page, DEP)) === '[0,0,0,0,1,0]', JSON.stringify(await tileCounts(page, DEP)));
		check('symptom problem is not counted (only the High cause)',
			JSON.stringify(await tileCounts(page, SYMPTOM)) === '[0,0,0,0,1,0]',
			JSON.stringify(await tileCounts(page, SYMPTOM)));
		check('problem of a trigger with a disabled item is not counted',
			JSON.stringify(await tileCounts(page, DISABLED)) === '[0,0,0,0,0,0]',
			JSON.stringify(await tileCounts(page, DISABLED)));

		const expected = await expectedFolderStats(token);
		const actual = await closedFolderStats(page);
		const mismatches = Object.keys(expected.folders).filter(path =>
			JSON.stringify(expected.folders[path]) !== JSON.stringify(actual[path]));
		check('every closed folder matches the Monitoring → Hosts counting', mismatches.length == 0,
			mismatches.map(p => `${p}: expected ${JSON.stringify(expected.folders[p])}, got ${JSON.stringify(actual[p])}`)
				.join('\n       '));

		// Monitoring → Hosts itself, for the three hosts.
		await page.goto(`${BASE}/zabbix.php?action=host.view&filter_rst=1`);
		// 8.0: div.datatable-row, 7.0: table.list-table rows.
		const ROWS = '.datatable-body .datatable-row, table.list-table tbody tr';
		await page.waitForSelector(ROWS);
		const list_problems = await page.evaluate(([rows, names]) => Object.fromEntries(names.map(name => {
			const row = [...document.querySelectorAll(rows)]
				.find(row => [...row.querySelectorAll('a')].some(a => a.textContent.trim() === name));
			return [name, row ? [...row.querySelectorAll('.problem-icon-list-item')]
				.reduce((sum, item) => sum + Number(item.textContent), 0) : null];
		})), [ROWS, [DEP, SYMPTOM, DISABLED]]);
		check('Monitoring → Hosts shows the same problem badges for those hosts',
			list_problems[DEP] === 1 && list_problems[SYMPTOM] === 1 && list_problems[DISABLED] === 0,
			JSON.stringify(list_problems));

		check('no JavaScript errors', errors.length === 0, errors.join('\n       '));
	}
	finally {
		await context.close();
		// Resolve the dependency problems before deleting their triggers: problems of deleted triggers stay open until
		// the housekeeper removes them.
		send(DEP, 'treeview.dep[down]', 0);
		send(DEP, 'treeview.dep[up]', 0);
		await waitFor(async () => (await problem_count(ids[DEP])) == 0);
		await api('item.delete', itemids, token);
		await api('item.update', {itemid: disabled_item.itemid, status: 0}, token);
		// The re-enabled item accepts values once the server configuration cache has it again.
		execFileSync('docker', ['exec', SERVER_CONTAINER, 'zabbix_server', '-R', 'config_cache_reload'], {stdio: 'pipe'});
		await waitFor(async () => {
			resolve_test_problems();
			return (await problem_count(test_hostids)) == 0;
		}, 30000, 2000);
	}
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

/** Horizontal selector (CRadioButtonList) of the filter: click the label of the value. */
async function selectRadio(page, name, value) {
	await page.locator(`#hoststree-filter label[for="${await page.locator(`input[name="${name}"][value="${value}"]`)
		.getAttribute('id')}"]`).click();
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

	await page.click('.js-hoststree-filter-reset');

	await page.click('.js-hoststree-collapse-all');
	await waitFilterSaved(page);

	check('summary shows the total without a filter',
		(await page.locator('#hoststree-filter-summary').innerText()) === `${api_hosts.length} hosts`);
	check('filter uses the Zabbix filter layout (filter tab, Status and Maintenance as horizontal selectors)',
		await page.locator('#hoststree-filter .filter-trigger.zi-filter').count() === 1
			&& await page.locator('#hoststree-filter ul.radio-list-control#hoststree-filter-status').count() === 1
			&& await page.locator('#hoststree-filter ul.radio-list-control#hoststree-filter-maintenance').count() === 1
			&& await page.locator('#hoststree-filter input[type="checkbox"]#hoststree-filter-acknowledgement').count() === 1);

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
	await shot(page, 'filter-search', ['#hoststree-filter', '.hoststree-toolbar', folder(page, 'Milano')],
		{width: 1000, pad_bottom: 2});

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
	await selectRadio(page, 'filter_status', 1);
	await page.waitForTimeout(300);
	check('status Disabled shows only disabled hosts', JSON.stringify(await shownHosts(page)) ===
		JSON.stringify(by_name(api_hosts.filter(h => h.status == 1).map(h => h.name))));
	await selectRadio(page, 'filter_status', -1);

	// Maintenance + persistence in the profile.
	await selectRadio(page, 'filter_maintenance', 1);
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
			&& await page.locator('input[name="filter_maintenance"][value="1"]').isChecked());

	const url_before = page.url();
	await page.press('#hoststree-filter-search', 'Enter');
	await page.click('.js-hoststree-filter-apply');
	await page.waitForTimeout(500);
	check('Enter and Apply filter without reloading the page',
		page.url() === url_before && JSON.stringify(await shownHosts(page)) === JSON.stringify(in_maintenance));

	await page.click('.js-hoststree-filter-reset');
	check('Reset clears every filter',
		(await page.locator('#hoststree-filter-summary').innerText()) === `${api_hosts.length} hosts`
			&& await page.locator('input[name="filter_maintenance"][value="-1"]').isChecked());

	// The filter tab can be collapsed; the state is saved.
	await page.click('#hoststree-filter .filter-trigger');
	await waitFilterSaved(page);
	await page.reload();
	await page.waitForSelector('#hoststree .hoststree-root');
	check('collapsed filter tab is restored after reload', await page.locator('#hoststree-filter-search').isHidden());
	await page.click('#hoststree-filter .filter-trigger');
	await waitFilterSaved(page);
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

// ---------------------------------------------------------------------------------------------------------------------

const SEED_PY = new URL('../scripts/seed.py', import.meta.url).pathname;

function reseed() {
	execFileSync('python3', [SEED_PY], {stdio: 'pipe'});
}

async function hostTags(token, name) {
	const [host] = await api('host.get', {output: ['hostid'], selectTags: ['tag', 'value'], filter: {host: name}}, token);
	return host.tags.map(t => `${t.tag}=${t.value}`).sort();
}

function tileOf(page, name) {
	return page.locator('.hoststree-host', {has: page.locator('.hoststree-host-name', {hasText: new RegExp(`^${name}$`)})})
		.first();
}

/** Collapse everything, then open only the given folder paths (keeps source and target on screen). */
async function showOnly(page, ...paths) {
	await page.click('.js-hoststree-collapse-all');

	for (const path of paths) {
		if (path === '/') {
			await folder(page, '/').locator(':scope > .hoststree-row .hoststree-toggle').click();
		}
		else {
			await expandPath(page, path);
		}
	}
}

async function drag(page, host, target_path) {
	await page.locator('.msg-good, .msg-bad').evaluateAll(boxes => boxes.forEach(box => box.remove()));
	await tileOf(page, host).dragTo(folder(page, target_path).locator(':scope > .hoststree-row .hoststree-folder-name'));
	await page.waitForSelector('.msg-good, .msg-bad', {timeout: 10000});
	const message = await page.locator('.msg-good, .msg-bad').first().innerText();
	// Wait for the refresh that follows every move.
	await page.waitForFunction(() => !document.querySelector('.hoststree-host.is-moving'));
	await page.waitForTimeout(500);

	return message;
}

/**
 * POST to a module action with the page's CSRF token (csrf: false sends none).
 * data: plain fields; hosts: [{hostid, source}] sent as hosts[i][hostid] / hosts[i][source].
 */
async function postAction(page, action, {data = {}, hosts = null, csrf = true}) {
	return page.evaluate(async ({action, data, hosts, csrf}) => {
		const token = document.documentElement.innerHTML
			.match(new RegExp(`"${action.replaceAll('.', '\\.')}":"(\\w+)"`))?.[1];
		const body = new URLSearchParams(csrf ? {_csrf_token: token, ...data} : data);

		(hosts ?? []).forEach((host, i) => {
			body.append(`hosts[${i}][hostid]`, host.hostid);
			body.append(`hosts[${i}][source]`, host.source);
		});

		return (await fetch(`zabbix.php?action=${action}`, {method: 'POST', body})).json();
	}, {action, data, hosts, csrf});
}

/** hoststree.host.move with one host: {hostid, source, target}. */
async function postMove(page, {data, csrf = true}) {
	const {hostid, source, target} = data;

	return postAction(page, 'hoststree.host.move', {data: {target}, hosts: [{hostid, source}], csrf});
}

async function phase3(browser) {
	console.log('\nPhase 3 – drag & drop (Admin)');

	reseed();
	const token = await apiLogin(USERS.admin);

	const {context, page, errors} = await newSession(browser, USERS.admin);
	await openTree(page);

	await page.click('.js-hoststree-filter-reset');

	await page.click('.js-hoststree-expand-all');

	check('Super admin: every host tile is draggable',
		await page.locator('.hoststree-host:not([draggable="true"])').count() === 0);

	// Screenshot in the middle of a drag: dragged tile faded, target folder highlighted.
	if (SCREENSHOTS) {
		await showOnly(page, 'Milano/LAN/Server', 'Roma/LAN');
		const data_transfer = await page.evaluateHandle(() => new DataTransfer());
		await tileOf(page, 'mi-srv-04').dispatchEvent('dragstart', {dataTransfer: data_transfer});
		await folder(page, 'Roma/LAN/Switch').locator(':scope > .hoststree-row .hoststree-folder-name')
			.dispatchEvent('dragover', {dataTransfer: data_transfer});
		check('drop target is highlighted while dragging',
			await folder(page, 'Roma/LAN/Switch').evaluate(el => el.classList.contains('is-drop-target')));
		await shot(page, 'drag-and-drop', ['.hoststree-wrapper']);
		await tileOf(page, 'mi-srv-04').dispatchEvent('dragend');
		await page.click('.js-hoststree-expand-all');
	}

	let message = await drag(page, 'mi-srv-04', 'Roma/LAN/Switch');
	check('drop on another folder moves the host (success message)',
		message.includes('Host "mi-srv-04" moved to "Roma/LAN/Switch".'), message);
	check('host.update changed only the folder tag, other tags kept',
		JSON.stringify(await hostTags(token, 'mi-srv-04')) === '["env=test","tree=Roma/LAN/Switch"]',
		JSON.stringify(await hostTags(token, 'mi-srv-04')));
	check('tree shows the host in the new folder',
		(await hostNamesIn(page, 'Roma/LAN/Switch')).includes('mi-srv-04')
			&& !(await hostNamesIn(page, 'Milano/LAN/Server')).includes('mi-srv-04'));
	check('counts follow the move (Milano 10, Roma 10)',
		(await folder(page, 'Milano').locator(':scope > .hoststree-row .hoststree-count').innerText()) === '(10)'
			&& (await folder(page, 'Roma').locator(':scope > .hoststree-row .hoststree-count').innerText()) === '(10)');

	await showOnly(page, 'Roma/LAN/Switch');
	message = await drag(page, 'rm-sw-02', '/');
	check('drop on Unclassified removes the folder tag', message.includes('moved to "Unclassified"')
		&& !(await hostTags(token, 'rm-sw-02')).some(t => t.startsWith('tree=')), message);

	await showOnly(page, '/', 'Torino/LAN');
	message = await drag(page, 'new-device-01', 'Torino/LAN/Server');
	check('drop from Unclassified adds the folder tag',
		JSON.stringify(await hostTags(token, 'new-device-01')) === '["tree=Torino/LAN/Server"]', message);

	// Dropping on the folder the host comes from does nothing.
	const requests = [];
	const on_request = request => request.url().includes('hoststree.host.move') && requests.push(1);
	page.on('request', on_request);
	await page.locator('.msg-good, .msg-bad').evaluateAll(boxes => boxes.forEach(box => box.remove()));
	await showOnly(page, 'Milano/LAN/Server');
	await tileOf(page, 'mi-srv-01').dragTo(folder(page, 'Milano/LAN/Server').locator(':scope > .hoststree-row .hoststree-folder-name'));
	await page.waitForTimeout(800);
	check('drop on the source folder sends no request', requests.length === 0);
	page.off('request', on_request);

	// Refresh is paused while dragging.
	const refreshes = [];
	const on_refresh = request => request.url().includes('hoststree.view.refresh') && refreshes.push(1);
	page.on('request', on_refresh);
	await tileOf(page, 'mi-srv-01').dispatchEvent('dragstart', {dataTransfer: await page.evaluateHandle(() => new DataTransfer())});
	await page.evaluate(() => view.refresh());
	await page.waitForTimeout(500);
	const paused = refreshes.length === 0;
	await tileOf(page, 'mi-srv-01').dispatchEvent('dragend');
	check('no refresh while a host is being dragged', paused);
	page.off('request', on_refresh);

	// Conflict: the host was moved by someone else after the page was loaded.
	const [srv03] = await api('host.get', {output: ['hostid'], filter: {host: 'mi-srv-03'}}, token);
	await api('host.update', {hostid: srv03.hostid, tags: [{tag: 'tree', value: 'Napoli/LAN/Server'}]}, token);
	await showOnly(page, 'Milano/LAN/Server', 'Roma/DMZ');
	message = await drag(page, 'mi-srv-03', 'Roma/DMZ/Web');
	check('stale move is refused with a clear message',
		message.includes('is no longer in folder "Milano/LAN/Server"'), message);
	await expandPath(page, 'Napoli/LAN/Server');
	check('after the conflict the tree shows the current state',
		(await hostNamesIn(page, 'Napoli/LAN/Server')).includes('mi-srv-03'));
	check('the conflicting move did not change the host',
		JSON.stringify(await hostTags(token, 'mi-srv-03')) === '["tree=Napoli/LAN/Server"]');

	// Server-side validation.
	const [srv01] = await api('host.get', {output: ['hostid'], filter: {host: 'mi-srv-01'}}, token);
	let response = await postMove(page, {data: {hostid: srv01.hostid, source: 'Milano/LAN/Server', target: 'Roma//DMZ'}});
	check('invalid target path is rejected', response.error?.messages?.[0] === 'Invalid host or folder.',
		JSON.stringify(response));
	response = await postMove(page, {data: {hostid: srv01.hostid, source: 'Milano/LAN/Server', target: 'Milano/LAN/Server'}});
	check('same source and target is rejected', response.error?.messages?.[0]?.includes('is already in folder'),
		JSON.stringify(response));
	response = await postMove(page, {data: {hostid: '999999', source: '/', target: 'Roma'}});
	check('unknown host is rejected',
		response.error?.messages?.[0] === 'No permissions to referred object or it does not exist!', JSON.stringify(response));
	response = await postMove(page, {csrf: false,
		data: {hostid: srv01.hostid, source: 'Milano/LAN/Server', target: 'Roma'}});
	check('move without CSRF token is rejected', response.error?.title === 'Access denied');
	check('rejected requests did not change the host',
		JSON.stringify(await hostTags(token, 'mi-srv-01')) === '["env=prod","tree=Milano/LAN/Server"]');

	check('no JavaScript errors', errors.length === 0, errors.join('\n       '));
	await context.close();
}

async function phase3Operator(browser) {
	console.log('\nPhase 3 – partial write permissions (operator)');

	reseed();
	const token = await apiLogin(USERS.admin);
	const operator_token = await apiLogin(USERS.operator);
	const editable = new Set((await api('host.get', {output: ['name'], editable: true}, operator_token)).map(h => h.name));

	const {context, page, errors} = await newSession(browser, USERS.operator);
	await openTree(page);
	await page.click('.js-hoststree-expand-all');

	const tiles = await page.locator('.hoststree-host').evaluateAll(els => els.map(el => [
		el.querySelector('.hoststree-host-name').textContent, el.getAttribute('draggable') === 'true'
	]));
	const wrong = tiles.filter(([name, draggable]) => draggable !== editable.has(name));
	check('only hosts with write permission are draggable (Milano/Roma/Unclassified yes, Torino/Napoli no)',
		wrong.length === 0 && tiles.some(([, d]) => d) && tiles.some(([, d]) => !d), JSON.stringify(wrong));

	await showOnly(page, 'Roma/DMZ/Web', 'Milano/DMZ');
	const message = await drag(page, 'rm-web-03', 'Milano/DMZ/Web');
	check('operator can move a host they may write', message.includes('moved to "Milano/DMZ/Web"')
		&& (await hostTags(token, 'rm-web-03')).includes('tree=Milano/DMZ/Web'), message);

	const [to_srv] = await api('host.get', {output: ['hostid'], filter: {host: 'to-srv-01'}}, token);
	const response = await postMove(page, {data: {hostid: to_srv.hostid, source: 'Torino/LAN/Server', target: 'Roma'}});
	check('forced move of a read-only host is refused with a clear message',
		response.error?.messages?.[0] === 'You do not have permission to change host "to-srv-01".', JSON.stringify(response));
	check('read-only host was not changed',
		JSON.stringify(await hostTags(token, 'to-srv-01')) === '["tree=Torino/LAN/Server"]');

	check('no JavaScript errors', errors.length === 0, errors.join('\n       '));
	await context.close();
}

async function phase3ReadOnly(browser) {
	console.log('\nPhase 3 – read-only user (viewer)');

	const token = await apiLogin(USERS.admin);
	const {context, page, errors} = await newSession(browser, USERS.viewer);
	await openTree(page);
	await page.click('.js-hoststree-expand-all');

	check('viewer: no host tile is draggable', await page.locator('.hoststree-host[draggable="true"]').count() === 0);

	await showOnly(page, 'Milano/LAN/Server');
	await tileOf(page, 'mi-srv-01').dragTo(folder(page, 'Roma').locator(':scope > .hoststree-row .hoststree-folder-name'));
	await page.waitForTimeout(800);
	check('viewer: dragging does nothing', await page.locator('.msg-good, .msg-bad').count() === 0
		&& JSON.stringify(await hostTags(token, 'mi-srv-01')) === '["env=prod","tree=Milano/LAN/Server"]');

	const [srv01] = await api('host.get', {output: ['hostid'], filter: {host: 'mi-srv-01'}}, token);
	const response = await postMove(page, {data: {hostid: srv01.hostid, source: 'Milano/LAN/Server', target: 'Roma'}});
	check('viewer: forced move request is denied', response.error?.title === 'Access denied', JSON.stringify(response));
	check('viewer: host was not changed',
		JSON.stringify(await hostTags(token, 'mi-srv-01')) === '["env=prod","tree=Milano/LAN/Server"]');

	check('no JavaScript errors', errors.length === 0, errors.join('\n       '));
	await context.close();

	reseed();
}

async function clearMessages(page) {
	await page.locator('output[class^="msg-"]').evaluateAll(boxes => boxes.forEach(box => box.remove()));
}

/** Text of the first message box shown after an action, once the following refresh is done. */
async function nextMessage(page) {
	await page.waitForSelector('output[class^="msg-"]', {timeout: 10000});
	await page.waitForFunction(() => !document.querySelector('.hoststree-host.is-moving'));
	await page.waitForTimeout(700);

	return page.locator('output[class^="msg-"]').first().innerText();
}

/** Open the menu of a folder with its "⋯" button. */
async function folderMenu(page, path) {
	const row = folder(page, path).locator(':scope > .hoststree-row');

	await row.hover();
	await row.locator('.js-hoststree-folder-menu').click();
	await page.waitForSelector('.menu-popup');
	// Zabbix binds the menu's document handlers in a setTimeout: closing it before that leaves a stale handler
	// that closes the next menu. Users are never that fast.
	await page.waitForTimeout(150);

	return page.locator('.menu-popup').last();
}

async function submitDialog(page, label) {
	await page.locator('.hoststree-dialog .overlay-dialogue-footer button', {hasText: label}).click();
}

async function phase4(browser) {
	console.log('\nPhase 4 – multi-select, folders, keyboard, acknowledgement (Admin)');

	reseed();
	const token = await apiLogin(USERS.admin);
	const {context, page, errors} = await newSession(browser, USERS.admin);
	page.on('dialog', dialog => dialog.accept());

	await openTree(page);

	await page.click('.js-hoststree-filter-reset');

	// Selection.
	await showOnly(page, 'Milano/LAN/Server', 'Milano/WiFi/AP', 'Roma/LAN');
	await tileOf(page, 'mi-srv-01').click({position: {x: 3, y: 3}});
	await tileOf(page, 'mi-srv-02').click({position: {x: 3, y: 3}});
	check('click on tiles selects them and shows the selection bar',
		await page.locator('.hoststree-host.is-selected').count() === 2
			&& (await page.locator('.hoststree-selection-count').innerText()) === '2 hosts selected');
	await shot(page, 'multi-select', ['.hoststree-selection', folder(page, 'Milano'), folder(page, 'Roma')],
		{pad_bottom: 2});

	await tileOf(page, 'mi-srv-03').locator('.hoststree-host-name').click({modifiers: ['ControlOrMeta']});
	check('Ctrl/Cmd+click on a host name selects it without opening the host menu',
		await tileOf(page, 'mi-srv-03').evaluate(el => el.classList.contains('is-selected'))
			&& await page.locator('.menu-popup:visible').count() === 0);

	await tileOf(page, 'mi-ap-01').click({position: {x: 3, y: 3}});
	await tileOf(page, 'mi-ap-03').click({position: {x: 3, y: 3}, modifiers: ['Shift']});
	check('Shift+click selects a range in the same folder',
		await folder(page, 'Milano/WiFi/AP').locator('.hoststree-host.is-selected').count() === 3);

	await tileOf(page, 'mi-ap-01').click({position: {x: 3, y: 3}});
	check('clicking a selected tile unselects it',
		!(await tileOf(page, 'mi-ap-01').evaluate(el => el.classList.contains('is-selected'))));

	await tileOf(page, 'mi-srv-01').locator('.hoststree-host-name').focus();
	await page.keyboard.press('Escape');
	check('Escape clears the selection and hides the bar',
		await page.locator('.hoststree-host.is-selected').count() === 0
			&& await page.locator('#hoststree-selection').isHidden());

	// Dragging one of the selected tiles moves all of them.
	await tileOf(page, 'mi-srv-01').click({position: {x: 3, y: 3}});
	await tileOf(page, 'mi-srv-02').click({position: {x: 3, y: 3}});
	await clearMessages(page);
	await tileOf(page, 'mi-srv-01').dragTo(folder(page, 'Roma/LAN/Switch').locator(':scope > .hoststree-row .hoststree-folder-name'));
	let message = await nextMessage(page);
	check('dragging a selected tile moves all selected hosts with one request',
		message.includes('2 hosts moved to "Roma/LAN/Switch".')
			&& (await hostTags(token, 'mi-srv-01')).includes('tree=Roma/LAN/Switch')
			&& (await hostTags(token, 'mi-srv-02')).includes('tree=Roma/LAN/Switch'), message);
	check('selection is cleared after the move and the target folder is shown',
		await page.locator('.hoststree-host.is-selected').count() === 0
			&& (await hostNamesIn(page, 'Roma/LAN/Switch')).includes('mi-srv-02'));

	// Keyboard only: Space selects, "Move to…" dialog with a new folder path, Enter submits.
	await showOnly(page, 'Milano/LAN/Server');
	await tileOf(page, 'mi-srv-03').locator('.hoststree-host-name').focus();
	await page.keyboard.press('Space');
	await tileOf(page, 'mi-srv-04').locator('.hoststree-host-name').focus();
	await page.keyboard.press('Space');
	check('Space on a host name selects it (keyboard)',
		await page.locator('.hoststree-host.is-selected').count() === 2);
	await page.locator('.js-hoststree-selection-move').focus();
	await page.keyboard.press('Enter');
	await page.waitForSelector('.hoststree-dialog #hoststree-move-target');
	check('"Move to…" dialog lists the selected hosts and suggests existing folders',
		(await page.locator('.hoststree-dialog-hosts').innerText()) === 'mi-srv-03, mi-srv-04'
			&& await page.locator('#hoststree-move-target-list option[value="Roma/LAN/Switch"]').count() === 1);
	await page.keyboard.type('Bologna / Office');
	await clearMessages(page);
	await page.keyboard.press('Enter');
	message = await nextMessage(page);
	check('keyboard move to a new folder path creates it (path normalized)',
		message.includes('2 hosts moved to "Bologna/Office".')
			&& (await hostTags(token, 'mi-srv-04')).includes('tree=Bologna/Office'), message);
	check('dialog is closed after the move', await page.locator('.hoststree-dialog').count() === 0);

	// "Move to…" Unclassified.
	await tileOf(page, 'mi-srv-03').locator('.hoststree-host-name').focus();
	await page.keyboard.press('Space');
	await page.click('.js-hoststree-selection-move');
	await page.click('label[for="hoststree-move-destination-unclassified"]');
	await clearMessages(page);
	await submitDialog(page, 'Move');
	message = await nextMessage(page);
	check('"Move to…" Unclassified removes the folder tag', message.includes('moved to "Unclassified"')
		&& !(await hostTags(token, 'mi-srv-03')).some(tag => tag.startsWith('tree=')), message);

	// Folder menu.
	let menu = await folderMenu(page, 'Milano');
	await shot(page, 'folder-menu', [folder(page, 'Milano').locator(':scope > .hoststree-row'), '.menu-popup-top'],
		{width: 400, pad: 16});
	const problems_url = await menu.locator('a', {hasText: 'Problems'}).getAttribute('href');
	const hosts_url = await menu.locator('a', {hasText: /^Hosts$/}).getAttribute('href');
	check('folder menu: Problems links to the folder hosts with problems',
		problems_url.includes('action=problem.view') && problems_url.includes('hostids'), problems_url);
	check('folder menu: Hosts links to Monitoring → Hosts filtered by the folder tag paths',
		decodeURIComponent(hosts_url).includes('tags[0][tag]=tree')
			&& decodeURIComponent(hosts_url).includes('tags[0][value]=Milano')
			&& decodeURIComponent(hosts_url).includes('evaltype=2'), hosts_url);
	check('folder menu: Delete is disabled for a folder with hosts',
		await menu.locator('a', {hasText: 'Delete'}).evaluate(el => el.classList.contains('disabled')));
	await page.keyboard.press('Escape');

	// Rename with the keyboard: Enter on the menu button, then the dialog.
	await folder(page, 'Bologna').locator(':scope > .hoststree-row').hover();
	await folder(page, 'Bologna').locator(':scope > .hoststree-row .js-hoststree-folder-menu').focus();
	await page.keyboard.press('Enter');
	await page.locator('.menu-popup a', {hasText: 'Rename'}).click();
	await page.fill('#hoststree-folder-name', 'Firenze');
	await clearMessages(page);
	await page.keyboard.press('Enter');
	message = await nextMessage(page);
	check('rename updates the tag of every host in the folder',
		message.includes('Folder "Bologna" renamed to "Firenze".')
			&& (await hostTags(token, 'mi-srv-04')).includes('tree=Firenze/Office'), message);
	check('renamed folder keeps its open state', await folder(page, 'Firenze').evaluate(el => el.classList.contains('is-open')));

	// Drag a folder into another folder.
	await showOnly(page, 'Firenze');
	await clearMessages(page);
	await folder(page, 'Firenze').locator(':scope > .hoststree-row .hoststree-count')
		.dragTo(folder(page, 'Roma').locator(':scope > .hoststree-row .hoststree-folder-name'));
	message = await nextMessage(page);
	check('dragging a folder onto another folder moves it with its hosts',
		message.includes('Folder "Firenze" moved to "Roma/Firenze".')
			&& (await hostTags(token, 'mi-srv-04')).includes('tree=Roma/Firenze/Office'), message);

	const requests = [];
	const on_request = request => request.url().includes('hoststree.folder.move') && requests.push(1);
	page.on('request', on_request);
	await showOnly(page, 'Roma/Firenze');
	await folder(page, 'Roma').locator(':scope > .hoststree-row .hoststree-count')
		.dragTo(folder(page, 'Roma/Firenze/Office').locator(':scope > .hoststree-row .hoststree-folder-name'));
	await page.waitForTimeout(800);
	check('a folder cannot be dropped into its own sub-folder (no request)', requests.length === 0);
	page.off('request', on_request);

	let response = await postAction(page, 'hoststree.folder.move', {data: {source: 'Roma', target: 'Roma/Firenze/X'}});
	check('server refuses moving a folder into itself',
		response.error?.messages?.[0]?.includes('cannot be moved into itself'), JSON.stringify(response));
	response = await postAction(page, 'hoststree.folder.move', {data: {source: 'Nowhere', target: 'Somewhere'}});
	check('server refuses moving a folder that does not exist',
		response.error?.messages?.[0]?.includes('no longer exists'), JSON.stringify(response));
	response = await postAction(page, 'hoststree.folder.move', {data: {source: '/', target: 'X'}});
	check('server refuses moving Unclassified', response.error?.messages?.[0] === 'Invalid folder.', JSON.stringify(response));
	response = await postAction(page, 'hoststree.folder.move', {csrf: false, data: {source: 'Roma', target: 'X'}});
	check('folder move without CSRF token is rejected', response.error?.title === 'Access denied');

	// Empty folders: created in the profile, become real when hosts are moved in, deletable while empty.
	await page.click('.js-hoststree-new-folder');
	await page.waitForTimeout(400);
	const overflowing = await page.evaluate(() => {
		const right = document.querySelector('.hoststree-dialog').getBoundingClientRect().right;

		return [...document.querySelectorAll('.hoststree-dialog .form-grid *')]
			.filter(el => el.getBoundingClientRect().right > right + 0.5).map(el => el.tagName).join(', ');
	});
	check('"New folder" dialog fits its field and hint (hint wraps)', overflowing === '', overflowing);
	await page.fill('#hoststree-folder-name', 'Genova');
	await clearMessages(page);
	await submitDialog(page, 'Create');
	message = await nextMessage(page);
	check('"New folder" creates an empty folder', message.includes('Folder "Genova" created.')
		&& await folder(page, 'Genova').evaluate(el => el.classList.contains('is-empty')), message);

	menu = await folderMenu(page, 'Genova');
	await menu.locator('a', {hasText: 'New subfolder'}).click();
	await page.fill('#hoststree-folder-name', 'Porto');
	await clearMessages(page);
	await submitDialog(page, 'Create');
	await nextMessage(page);
	await openTree(page);
	check('empty folders are kept after reloading the page',
		await folder(page, 'Genova/Porto').count() === 1);

	await page.click('.js-hoststree-new-folder');
	await page.fill('#hoststree-folder-name', 'Genova');
	await submitDialog(page, 'Create');
	await page.waitForSelector('.hoststree-dialog .msg-bad');
	check('creating an existing folder is refused inside the dialog',
		(await page.locator('.hoststree-dialog .msg-bad').innerText()).includes('already exists'));
	await page.locator('.hoststree-dialog .overlay-dialogue-footer button', {hasText: 'Cancel'}).click();

	await showOnly(page, 'Genova', 'Milano/LAN/Printer');
	await clearMessages(page);
	await tileOf(page, 'mi-prn-01').dragTo(folder(page, 'Genova/Porto').locator(':scope > .hoststree-row .hoststree-folder-name'));
	message = await nextMessage(page);
	check('moving a host into an empty folder makes it a real folder',
		message.includes('moved to "Genova/Porto"') && (await hostTags(token, 'mi-prn-01')).includes('tree=Genova/Porto')
			&& !(await folder(page, 'Genova').evaluate(el => el.classList.contains('is-empty'))), message);

	menu = await folderMenu(page, 'Genova/Porto');
	await menu.locator('a', {hasText: 'New subfolder'}).click();
	await page.fill('#hoststree-folder-name', 'Tmp');
	await submitDialog(page, 'Create');
	await nextMessage(page);
	await clearMessages(page);
	menu = await folderMenu(page, 'Genova/Porto/Tmp');
	await menu.locator('a', {hasText: 'Delete'}).click();
	message = await nextMessage(page);
	check('an empty folder can be deleted', message.includes('Folder "Genova/Porto/Tmp" deleted.')
		&& await folder(page, 'Genova/Porto/Tmp').count() === 0, message);
	response = await postAction(page, 'hoststree.folder.delete', {data: {path: 'Genova'}});
	check('a folder with hosts cannot be deleted', response.error?.messages?.[0]?.includes('not empty'), JSON.stringify(response));

	// A full path creates the whole tree; deleting removes one level at a time.
	await page.click('.js-hoststree-new-folder');
	await page.fill('#hoststree-folder-name', ' Savona / Porto// Molo ');
	await clearMessages(page);
	await submitDialog(page, 'Create');
	message = await nextMessage(page);
	check('"New folder" with a path creates every level, normalized, and shows it',
		message.includes('Folder "Savona/Porto/Molo" created.')
			&& await folder(page, 'Savona/Porto/Molo').isVisible()
			&& await folder(page, 'Savona').evaluate(el => el.classList.contains('is-open'))
			&& await folder(page, 'Savona/Porto').evaluate(el => el.classList.contains('is-open')), message);

	menu = await folderMenu(page, 'Savona/Porto/Molo');
	await menu.locator('a', {hasText: 'New subfolder'}).click();
	await page.fill('#hoststree-folder-name', 'A/B');
	await submitDialog(page, 'Create');
	message = await nextMessage(page);
	check('"New subfolder" accepts a path too', message.includes('Folder "Savona/Porto/Molo/A/B" created.')
		&& await folder(page, 'Savona/Porto/Molo/A/B').count() === 1, message);

	for (const path of ['Savona/Porto/Molo/A/B', 'Savona/Porto/Molo/A', 'Savona/Porto/Molo', 'Savona/Porto']) {
		await clearMessages(page);
		response = await postAction(page, 'hoststree.folder.delete', {data: {path}});
		check(`deleting "${path}" keeps its parent folder`, response.success !== undefined, JSON.stringify(response));
	}

	await openTree(page);
	check('deleting nested empty folders removes one level at a time',
		await folder(page, 'Savona').count() === 1 && await folder(page, 'Savona/Porto').count() === 0);
	response = await postAction(page, 'hoststree.folder.delete', {data: {path: 'Savona'}});
	await openTree(page);
	check('deleting the last level removes the folder', response.success !== undefined
		&& await folder(page, 'Savona').count() === 0, JSON.stringify(response));

	// Select hosts from the folder menu.
	menu = await folderMenu(page, 'Milano/LAN/Printer');
	await menu.locator('a', {hasText: 'Select hosts'}).click();
	check('"Select hosts" selects the editable hosts of the folder',
		await folder(page, 'Milano/LAN/Printer').locator('.hoststree-host.is-selected').count() === 1);
	await page.click('.js-hoststree-selection-clear');

	// Acknowledgement: hint and "Unacknowledged only" option.
	problems('demo');
	await waitFor(async () => (await api('problem.get', {countOutput: true,
		hostids: await hostid(token, 'mi-srv-02')}, token)) == 2);
	const [average] = await api('problem.get', {output: ['eventid'], hostids: await hostid(token, 'mi-srv-02'),
		severities: [3]}, token);
	await api('event.acknowledge', {eventids: average.eventid, action: 2}, token);
	await page.evaluate(() => view.refresh());
	await page.waitForTimeout(800);
	await expandPath(page, 'Roma/LAN/Switch');
	await tileOf(page, 'mi-srv-02').locator('.hoststree-badges').hover();
	const hint = await page.locator('.hintbox-wrap, .overlay-dialogue.wordbreak').last().innerText().catch(() => '');
	check('badge hint shows acknowledged problems', hint.includes('Average: 1 (1 acknowledged)'), hint);

	await page.click('label[for="hoststree-filter-acknowledgement"]');
	await page.waitForTimeout(300);
	check('"Unacknowledged only" counts unacknowledged problems (mi-srv-02: Warning 1 only)',
		JSON.stringify(await tileOf(page, 'mi-srv-02').locator('.hoststree-badge').allInnerTexts()) === '["1"]'
			&& await tileOf(page, 'mi-srv-02').evaluate(el => el.dataset.severity === '2'));
	check('badge link opens Problems with unacknowledged problems only',
		(await tileOf(page, 'mi-srv-02').locator('a.hoststree-badges').getAttribute('href')).includes('acknowledgement_status=1'));
	await page.waitForTimeout(900);
	await openTree(page);
	check('acknowledgement option is saved in the profile',
		await page.locator('#hoststree-filter-acknowledgement').isChecked());
	await page.click('.js-hoststree-filter-reset');
	await page.waitForTimeout(900);
	await api('event.acknowledge', {eventids: average.eventid, action: 16}, token);

	check('no JavaScript errors', errors.length === 0, errors.join('\n       '));
	await context.close();
}

async function phase4Operator(browser) {
	console.log('\nPhase 4 – folders and multi-select with partial permissions (operator)');

	reseed();
	const token = await apiLogin(USERS.admin);
	const {context, page, errors} = await newSession(browser, USERS.operator);
	await openTree(page);

	let menu = await folderMenu(page, 'Torino');
	check('operator: Rename and Move are disabled for a folder with read-only hosts (Torino)',
		await menu.locator('a', {hasText: 'Rename'}).evaluate(el => el.classList.contains('disabled'))
			&& await menu.locator('a', {hasText: 'Move to'}).evaluate(el => el.classList.contains('disabled')));
	await page.keyboard.press('Escape');
	check('operator: folders with read-only hosts cannot be dragged',
		!(await folder(page, 'Torino').locator(':scope > .hoststree-row').evaluate(el => el.draggable))
			&& await folder(page, 'Roma').locator(':scope > .hoststree-row').evaluate(el => el.draggable));

	let response = await postAction(page, 'hoststree.folder.move', {data: {source: 'Torino', target: 'Roma/Torino'}});
	check('operator: forced move of a folder with read-only hosts is refused, nothing changed',
		response.error?.messages?.[0]?.includes('You do not have permission to change these hosts')
			&& (await hostTags(token, 'to-srv-01')).includes('tree=Torino/LAN/Server'), JSON.stringify(response));

	const ids = Object.fromEntries((await api('host.get', {output: ['host'],
		filter: {host: ['rm-web-01', 'to-srv-01']}}, token)).map(h => [h.host, h.hostid]));
	response = await postAction(page, 'hoststree.host.move', {data: {target: 'Milano'}, hosts: [
		{hostid: ids['rm-web-01'], source: 'Roma/DMZ/Web'},
		{hostid: ids['to-srv-01'], source: 'Torino/LAN/Server'}
	]});
	check('operator: a multi-host move skips read-only hosts and reports them (warning)',
		response.success?.warning === true && response.success.title === 'Host "rm-web-01" moved to "Milano".'
			&& response.success.messages[0] === 'You do not have permission to change host "to-srv-01".'
			&& (await hostTags(token, 'rm-web-01')).includes('tree=Milano')
			&& (await hostTags(token, 'to-srv-01')).includes('tree=Torino/LAN/Server'), JSON.stringify(response));

	check('no JavaScript errors', errors.length === 0, errors.join('\n       '));
	await context.close();
}

async function phase4ReadOnly(browser) {
	console.log('\nPhase 4 – read-only user (viewer)');

	const {context, page, errors} = await newSession(browser, USERS.viewer);
	await openTree(page);

	check('viewer: no "New folder" button and no selection on click',
		await page.locator('.js-hoststree-new-folder').count() === 0
			&& await (async () => {
				await page.click('.js-hoststree-expand-all');
				await page.locator('.hoststree-host').first().click({position: {x: 3, y: 3}});
				return await page.locator('.hoststree-host.is-selected').count() === 0;
			})());

	const menu = await folderMenu(page, 'Milano');
	check('viewer: folder menu has view links only',
		await menu.locator('a', {hasText: 'Problems'}).count() === 1 && await menu.locator('a', {hasText: 'Rename'}).count() === 0);
	await page.keyboard.press('Escape');

	const response = await postAction(page, 'hoststree.folder.create', {data: {path: 'Viewer'}});
	check('viewer: forced folder request is denied', response.error?.title === 'Access denied', JSON.stringify(response));

	check('no JavaScript errors', errors.length === 0, errors.join('\n       '));
	await context.close();

	reseed();
}

function phpLog() {
	console.log('\nPHP / web server log');

	const since = Math.floor(started_at.getTime() / 1000) - 5;
	let log = '';

	try {
		log = execFileSync('docker', ['logs', '--since', String(since), WEB_CONTAINER], {encoding: 'utf8', stdio: 'pipe'});
	}
	catch (e) {
		log = (e.stdout || '') + (e.stderr || '');
	}

	const problems = log.split('\n').filter(line => /PHP (Warning|Notice|Fatal|Parse|Deprecated)|said into stderr|\[error\]|hoststree/i.test(line)
		&& !/ "(GET|POST) /.test(line));
	check('no PHP warnings/errors in zbx-web log during the run', problems.length === 0, problems.slice(0, 10).join('\n       '));
}

// ---------------------------------------------------------------------------------------------------------------------

// Start from the seeded tree (a previous run or manual test may have moved hosts).
reseed();

const browser = await chromium.launch();

try {
	await phase1(browser);
	await phase1ReadOnly(browser);
	await phase2(browser);
	await phase2ReadOnly(browser);
	await problemCounting(browser);
	await filters(browser);
	await filtersReadOnly(browser);
	await phase3(browser);
	await phase3Operator(browser);
	await phase3ReadOnly(browser);
	await phase4(browser);
	await phase4Operator(browser);
	await phase4ReadOnly(browser);
}
finally {
	await browser.close();
}

phpLog();

console.log(`\n${passed} passed, ${failed} failed`);
process.exit(failed > 0 ? 1 : 0);
