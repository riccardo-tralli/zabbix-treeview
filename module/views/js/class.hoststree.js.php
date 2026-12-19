<?php declare(strict_types = 0);

/**
 * @var CView $this
 */
?>

<script>
	/**
	 * Renders the folder/host tree with problem badges, keeps track of expanded folders and filters the tree.
	 *
	 * While a filter is active only matching hosts (and the folders leading to them) are shown, all of them
	 * expanded; folders closed by the user while filtering are remembered separately and not saved.
	 *
	 * Events dispatched on the container:
	 *   hoststree:toggle  detail: {expanded: string[]}            the user expanded or collapsed folders (no filter)
	 *   hoststree:render  detail: {shown, total, filtering}      after every render, host counts
	 */
	class CHostsTree {

		static EVENT_TOGGLE = 'hoststree:toggle';
		static EVENT_RENDER = 'hoststree:render';

		static FILTER_DEFAULTS = {search: '', severity: -1, status: -1, maintenance: -1};

		static UNCLASSIFIED_PATH = '/';

		static SEVERITY_COUNT = 6;

		/** @type {HTMLElement} */
		#container;

		/** @type {Set<string>} */
		#expanded;

		#tree = null;
		#hosts = {};

		/**
		 * Severity display data indexed by severity: {name, style, status_style}.
		 */
		#severities;

		/**
		 * Per-render cache of folder statistics, by folder path.
		 *
		 * @type {Map<string, {count: number, problems: number[], severity: number}>}
		 */
		#folder_stats = new Map();

		/**
		 * Active filter: {search, severity, status, maintenance}; -1 = any.
		 */
		#filter = {...CHostsTree.FILTER_DEFAULTS};

		/**
		 * Folders closed by the user while a filter is active.
		 *
		 * @type {Set<string>}
		 */
		#filter_collapsed = new Set();

		/**
		 * Tree currently displayed (the filtered tree while filtering).
		 */
		#visible_tree = null;

		/**
		 * Number of distinct hosts per folder path in the unfiltered tree.
		 *
		 * @type {Map<string, number>}
		 */
		#total_counts = new Map();

		/**
		 * @param {HTMLElement}   container
		 * @param {Object}        tree        Root folder node.
		 * @param {Object}        hosts       Host data indexed by hostid.
		 * @param {string[]|null} expanded    Expanded folder paths; null = never saved (expand top level).
		 * @param {Object}        severities  Severity names and styles indexed by severity.
		 * @param {Object}        filter      Initial filter, see FILTER_DEFAULTS.
		 */
		constructor(container, {tree, hosts, expanded, severities, filter = {}}) {
			this.#container = container;
			this.#container.classList.add('hoststree');
			this.#container.setAttribute('role', 'tree');
			this.#container.setAttribute('aria-label', <?= json_encode(_('Hosts tree')) ?>);

			this.#severities = severities;
			this.#expanded = new Set(expanded !== null
				? expanded
				: tree.folders.map(folder => folder.path)
			);

			this.#container.addEventListener('click', e => this.#onClick(e));

			this.#filter = CHostsTree.#normalizeFilter(filter);
			this.setData({tree, hosts});
		}

		/**
		 * Replace the tree data and re-render, keeping expanded folders.
		 */
		setData({tree, hosts}) {
			this.#tree = tree;
			this.#hosts = hosts;

			this.#total_counts.clear();

			const count = folder => {
				const hostids = new Set(folder.hostids);

				for (const child of folder.folders) {
					count(child).forEach(hostid => hostids.add(hostid));
				}

				this.#total_counts.set(folder.path, hostids.size);

				return hostids;
			};

			count(tree);

			this.#render();
		}

		/**
		 * Apply a filter and re-render. Folders closed during the previous filter are opened again.
		 */
		setFilter(filter) {
			this.#filter = CHostsTree.#normalizeFilter(filter);
			this.#filter_collapsed.clear();

			this.#render();
		}

		getFilter() {
			return {...this.#filter};
		}

		isFiltering() {
			const {search, severity, status, maintenance} = this.#filter;

			return search !== '' || severity != -1 || status != -1 || maintenance != -1;
		}

		getExpanded() {
			return [...this.#expanded];
		}

		expandAll() {
			if (this.isFiltering()) {
				this.#filter_collapsed.clear();
				this.#render();

				return;
			}

			this.#expanded = new Set(CHostsTree.#folderPaths(this.#tree));
			this.#render();
			this.#dispatchToggle();
		}

		collapseAll() {
			if (this.isFiltering()) {
				this.#filter_collapsed = new Set(CHostsTree.#folderPaths(this.#visible_tree));
				this.#render();

				return;
			}

			this.#expanded.clear();
			this.#render();
			this.#dispatchToggle();
		}

		#render() {
			// Hint boxes and menus attached to the old nodes would point to detached elements.
			hintBox.deleteAll();

			this.#folder_stats.clear();

			const scroll_top = this.#container.scrollTop;
			const list = document.createElement('ul');
			list.classList.add('hoststree-list', 'hoststree-root');
			list.setAttribute('role', 'group');

			const filtering = this.isFiltering();
			const tree = filtering ? this.#filterFolder(this.#tree, false) : this.#tree;

			this.#visible_tree = tree;

			if (tree.hostids.length > 0) {
				list.appendChild(this.#makeHosts(tree.hostids, 1));
			}

			for (const folder of tree.folders) {
				list.appendChild(this.#makeFolder(folder, 1));
			}

			this.#container.replaceChildren(list);

			if (tree.folders.length == 0 && tree.hostids.length == 0) {
				const empty = document.createElement('div');
				empty.classList.add(ZBX_STYLE_NO_DATA_MESSAGE, 'hoststree-empty');
				empty.textContent = filtering
					? <?= json_encode(_('No hosts match the filter.')) ?>
					: <?= json_encode(_('No hosts found.')) ?>;
				this.#container.appendChild(empty);
			}

			this.#container.scrollTop = scroll_top;

			this.#container.dispatchEvent(new CustomEvent(CHostsTree.EVENT_RENDER, {detail: {
				shown: CHostsTree.#countHosts(tree),
				total: Object.keys(this.#hosts).length,
				filtering
			}}));
		}

		/**
		 * Copy of a folder reduced to matching hosts; null when nothing below it matches.
		 * A folder whose name matches the search shows all its (otherwise matching) hosts.
		 *
		 * @param {Object}  folder
		 * @param {boolean} ancestor_matched  Whether a parent folder name matched the search.
		 */
		#filterFolder(folder, ancestor_matched) {
			const search = this.#filter.search.toLocaleLowerCase();
			const name_matched = ancestor_matched
				|| (search !== '' && folder.path !== '' && this.#folderLabel(folder).toLocaleLowerCase().includes(search));

			const hostids = folder.hostids.filter(hostid => {
				const host = this.#hosts[hostid];

				return this.#hostMatchesAttributes(host)
					&& (search === '' || name_matched || host.name.toLocaleLowerCase().includes(search));
			});

			const folders = folder.folders
				.map(child => this.#filterFolder(child, name_matched))
				.filter(child => child !== null);

			if (folder.path !== '' && hostids.length == 0 && folders.length == 0) {
				return null;
			}

			return {...folder, hostids, folders};
		}

		#hostMatchesAttributes(host) {
			const {severity, status, maintenance} = this.#filter;

			if (status != -1 && host.status != status) {
				return false;
			}

			if (maintenance != -1 && host.maintenance_status != maintenance) {
				return false;
			}

			if (severity != -1 && (host.status != HOST_STATUS_MONITORED || host.severity < severity)) {
				return false;
			}

			return true;
		}

		#folderLabel(folder) {
			return folder.unclassified ? <?= json_encode(_('Unclassified')) ?> : folder.name;
		}

		/**
		 * Put text into an element, wrapping occurrences of the search string in <mark>.
		 */
		#setHighlightedText(element, text) {
			const search = this.#filter.search.toLocaleLowerCase();

			if (search === '') {
				element.textContent = text;

				return;
			}

			const lower = text.toLocaleLowerCase();
			let position = 0;
			let index;

			element.textContent = '';

			while ((index = lower.indexOf(search, position)) != -1) {
				element.append(text.slice(position, index));

				const mark = document.createElement('mark');
				mark.classList.add('hoststree-mark');
				mark.textContent = text.slice(index, index + search.length);
				element.appendChild(mark);

				position = index + search.length;
			}

			element.append(text.slice(position));
		}

		static #normalizeFilter(filter) {
			const result = {...CHostsTree.FILTER_DEFAULTS, ...filter};

			result.search = String(result.search).trim();
			result.severity = Number(result.severity);
			result.status = Number(result.status);
			result.maintenance = Number(result.maintenance);

			return result;
		}

		static #folderPaths(tree) {
			const paths = [];

			const walk = folder => {
				for (const child of folder.folders) {
					paths.push(child.path);
					walk(child);
				}
			};

			walk(tree);

			return paths;
		}

		static #countHosts(folder) {
			const hostids = new Set();

			const walk = node => {
				node.hostids.forEach(hostid => hostids.add(hostid));
				node.folders.forEach(walk);
			};

			walk(folder);

			return hostids.size;
		}

		#makeFolder(folder, level) {
			const filtering = this.isFiltering();
			const is_open = filtering ? !this.#filter_collapsed.has(folder.path) : this.#expanded.has(folder.path);
			const stats = this.#getFolderStats(folder);

			const item = document.createElement('li');
			item.classList.add('hoststree-node', 'hoststree-folder');
			item.classList.toggle('is-open', is_open);
			item.classList.toggle('is-unclassified', folder.unclassified);
			item.dataset.path = folder.path;
			item.dataset.severity = stats.severity;
			item.setAttribute('role', 'treeitem');
			item.setAttribute('aria-level', level);
			item.setAttribute('aria-expanded', is_open ? 'true' : 'false');

			const row = document.createElement('div');
			row.classList.add('hoststree-row');

			// Square "+" / "−" expander, drawn in CSS.
			const toggle = document.createElement('button');
			toggle.type = 'button';
			toggle.classList.add('hoststree-toggle', 'js-hoststree-toggle');
			toggle.setAttribute('aria-label', is_open
				? <?= json_encode(_('Collapse')) ?>
				: <?= json_encode(_('Expand')) ?>
			);

			const name = document.createElement('span');
			name.classList.add('hoststree-folder-name', 'js-hoststree-toggle');
			this.#setHighlightedText(name, this.#folderLabel(folder));
			name.title = folder.unclassified
				? <?= json_encode(_('Hosts without the tree tag')) ?>
				: folder.path;

			const count = document.createElement('span');
			count.classList.add('hoststree-count');
			const total = this.#total_counts.get(folder.path) ?? stats.count;
			count.textContent = filtering && stats.count != total ? `(${stats.count}/${total})` : `(${stats.count})`;

			row.append(toggle, name, count);

			// An open folder shows its problems on the hosts and sub-folders below, so the badge would repeat them.
			if (!is_open && stats.severity >= 0) {
				row.appendChild(this.#makeBadges(stats.problems));
			}

			item.appendChild(row);

			if (is_open) {
				const children = document.createElement('ul');
				children.classList.add('hoststree-list');
				children.setAttribute('role', 'group');

				// Hosts of the folder first, as one row of tiles, then the sub-folders.
				if (folder.hostids.length > 0) {
					children.appendChild(this.#makeHosts(folder.hostids, level + 1));
				}

				for (const child of folder.folders) {
					children.appendChild(this.#makeFolder(child, level + 1));
				}

				item.appendChild(children);
			}

			return item;
		}

		/**
		 * One tree node holding the tiles of all hosts placed directly in a folder, side by side.
		 */
		#makeHosts(hostids, level) {
			const item = document.createElement('li');
			item.classList.add('hoststree-node', 'hoststree-hosts');
			item.setAttribute('role', 'none');

			const tiles = document.createElement('div');
			tiles.classList.add('hoststree-tiles');
			tiles.setAttribute('role', 'group');

			for (const hostid of hostids) {
				tiles.appendChild(this.#makeHost(hostid, level));
			}

			item.appendChild(tiles);

			return item;
		}

		#makeHost(hostid, level) {
			const host = this.#hosts[hostid];
			const is_disabled = host.status != HOST_STATUS_MONITORED;

			const tile = document.createElement('div');
			tile.classList.add('hoststree-host');
			tile.classList.toggle('is-disabled', is_disabled);
			tile.dataset.hostid = hostid;
			tile.dataset.severity = host.severity;
			tile.setAttribute('role', 'treeitem');
			tile.setAttribute('aria-level', level);

			const link = document.createElement('a');
			link.classList.add(ZBX_STYLE_LINK_ACTION, 'hoststree-host-name');
			link.href = 'javascript:void(0);';
			this.#setHighlightedText(link, host.name);
			link.title = is_disabled ? `${host.name} (${<?= json_encode(_('Disabled')) ?>})` : host.name;
			link.setAttribute('role', 'button');
			link.setAttribute('aria-haspopup', 'true');
			link.setAttribute('aria-expanded', 'false');
			link.setAttribute('data-menu-popup', JSON.stringify({type: 'host', data: {hostid}}));

			tile.appendChild(link);

			if (host.maintenance_status == HOST_MAINTENANCE_STATUS_ON) {
				tile.classList.add('is-maintenance');
				tile.appendChild(this.#makeMaintenanceIcon(host));
			}

			if (!is_disabled && host.severity >= 0) {
				const url = new Curl('zabbix.php');
				url.setArgument('action', 'problem.view');
				url.setArgument('filter_set', '1');
				url.setArgument('hostids[]', hostid);

				tile.appendChild(this.#makeBadges(host.problems, url.getUrl()));
			}

			return tile;
		}

		#makeMaintenanceIcon(host) {
			const icon = document.createElement('button');
			icon.type = 'button';
			icon.classList.add(ZBX_STYLE_BTN_ICON, ZBX_STYLE_BTN_SMALL, ZBX_ICON_WRENCH_ALT_SMALL,
				ZBX_STYLE_COLOR_WARNING, 'hoststree-maintenance'
			);
			icon.setAttribute('aria-label', <?= json_encode(_('In maintenance')) ?>);
			icon.dataset.hintbox = '1';
			icon.dataset.hintboxStatic = '1';
			icon.dataset.hintboxContents = host.maintenance_type == MAINTENANCE_TYPE_NORMAL
				? <?= json_encode(_('In maintenance').' ['._('Maintenance with data collection').']') ?>
				: <?= json_encode(_('In maintenance').' ['._('Maintenance without data collection').']') ?>;

			return icon;
		}

		/**
		 * Problem count badge, highest severity first, with a hint listing severity names. Uses the Zabbix
		 * "problem-icon-link" style: one badge split into coloured segments, as in Monitoring → Hosts.
		 *
		 * @param {number[]}    problems  Count per severity.
		 * @param {string|null} href      Optional link (Monitoring → Problems filtered by host).
		 */
		#makeBadges(problems, href = null) {
			const badges = document.createElement(href !== null ? 'a' : 'span');
			badges.classList.add(ZBX_STYLE_PROBLEM_ICON_LINK, 'hoststree-badges');

			if (href !== null) {
				badges.href = href;
			}

			const hint = document.createElement('div');
			hint.classList.add('hoststree-badges-hint');

			for (let severity = CHostsTree.SEVERITY_COUNT - 1; severity >= 0; severity--) {
				if (problems[severity] == 0) {
					continue;
				}

				const {name, style, status_style} = this.#severities[severity];

				const badge = document.createElement('span');
				badge.classList.add(ZBX_STYLE_PROBLEM_ICON_LIST_ITEM, status_style, 'hoststree-badge');
				badge.dataset.severity = severity;
				badge.textContent = problems[severity];
				badges.appendChild(badge);

				const row = document.createElement('div');
				const color = document.createElement('span');
				color.classList.add('hoststree-badges-hint-color', style);
				row.append(color, `${name}: ${problems[severity]}`);
				hint.appendChild(row);
			}

			badges.setAttribute('aria-label', [...hint.children].map(row => row.textContent).join(', '));
			badges.dataset.hintbox = '1';
			badges.dataset.hintboxStatic = '1';
			badges.dataset.hintboxHtml = hint.outerHTML;

			return badges;
		}

		/**
		 * Distinct host count, problem counts and worst severity of a folder, including sub-folders.
		 * A host placed in several sub-folders is counted once.
		 */
		#getFolderStats(folder) {
			if (this.#folder_stats.has(folder.path)) {
				return this.#folder_stats.get(folder.path);
			}

			const hostids = new Set();

			const walk = node => {
				node.hostids.forEach(hostid => hostids.add(hostid));
				node.folders.forEach(walk);
			};

			walk(folder);

			const problems = new Array(CHostsTree.SEVERITY_COUNT).fill(0);

			for (const hostid of hostids) {
				const host = this.#hosts[hostid];

				if (host.status == HOST_STATUS_MONITORED) {
					host.problems.forEach((count, severity) => problems[severity] += count);
				}
			}

			let severity = -1;

			for (let i = CHostsTree.SEVERITY_COUNT - 1; i >= 0; i--) {
				if (problems[i] > 0) {
					severity = i;
					break;
				}
			}

			const stats = {count: hostids.size, problems, severity};
			this.#folder_stats.set(folder.path, stats);

			return stats;
		}

		#onClick(e) {
			const toggle = e.target.closest('.js-hoststree-toggle');

			if (toggle === null) {
				return;
			}

			const path = toggle.closest('.hoststree-folder').dataset.path;

			// While filtering, open/close only for the filtered view; the saved state is not touched.
			if (this.isFiltering()) {
				if (this.#filter_collapsed.has(path)) {
					this.#filter_collapsed.delete(path);
				}
				else {
					this.#filter_collapsed.add(path);
				}

				this.#render();
				this.#focusToggle(path);

				return;
			}

			if (this.#expanded.has(path)) {
				this.#expanded.delete(path);
			}
			else {
				this.#expanded.add(path);
			}

			this.#render();
			this.#focusToggle(path);
			this.#dispatchToggle();
		}

		#focusToggle(path) {
			this.#container.querySelector(`.hoststree-folder[data-path="${CSS.escape(path)}"] .hoststree-toggle`)
				?.focus();
		}

		#dispatchToggle() {
			this.#container.dispatchEvent(new CustomEvent(CHostsTree.EVENT_TOGGLE, {
				detail: {expanded: this.getExpanded()}
			}));
		}
	}
</script>
