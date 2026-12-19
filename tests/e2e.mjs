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
}
finally {
	await browser.close();
}

phpLog();

console.log(`\n${passed} passed, ${failed} failed`);
process.exit(failed > 0 ? 1 : 0);
