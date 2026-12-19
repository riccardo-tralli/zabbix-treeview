<?php declare(strict_types = 0);

/**
 * @var CView $this
 */
?>

<script>
	/**
	 * Renders the folder/host tree, problem colours and badges, and keeps track of expanded folders.
	 *
	 * Events dispatched on the container:
	 *   hoststree:toggle  detail: {expanded: string[]}  after the user expanded or collapsed folders
	 */
	class CHostsTree {

		static EVENT_TOGGLE = 'hoststree:toggle';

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
		 * @param {HTMLElement}   container
		 * @param {Object}        tree        Root folder node.
		 * @param {Object}        hosts       Host data indexed by hostid.
		 * @param {string[]|null} expanded    Expanded folder paths; null = never saved (expand top level).
		 * @param {Object}        severities  Severity names and styles indexed by severity.
		 */
		constructor(container, {tree, hosts, expanded, severities}) {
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

			this.setData({tree, hosts});
		}

		/**
		 * Replace the tree data and re-render, keeping expanded folders.
		 */
		setData({tree, hosts}) {
			this.#tree = tree;
			this.#hosts = hosts;

			this.#render();
		}

		getExpanded() {
			return [...this.#expanded];
		}

		expandAll() {
			const paths = [];

			const walk = folder => {
				for (const child of folder.folders) {
					paths.push(child.path);
					walk(child);
				}
			};

			walk(this.#tree);

			this.#expanded = new Set(paths);
			this.#render();
			this.#dispatchToggle();
		}

		collapseAll() {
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

			if (this.#tree.hostids.length > 0) {
				list.appendChild(this.#makeHosts(this.#tree.hostids, 1));
			}

			for (const folder of this.#tree.folders) {
				list.appendChild(this.#makeFolder(folder, 1));
			}

			this.#container.replaceChildren(list);

			if (this.#tree.folders.length == 0) {
				const empty = document.createElement('div');
				empty.classList.add(ZBX_STYLE_NO_DATA_MESSAGE, 'hoststree-empty');
				empty.textContent = <?= json_encode(_('No hosts found.')) ?>;
				this.#container.appendChild(empty);
			}

			this.#container.scrollTop = scroll_top;
		}

		#makeFolder(folder, level) {
			const is_open = this.#expanded.has(folder.path);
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

			// Folder label coloured with the worst severity found below it.
			const name = document.createElement('span');
			name.classList.add('hoststree-folder-name', 'js-hoststree-toggle');
			this.#applySeverity(name, stats.severity);
			name.textContent = folder.unclassified ? <?= json_encode(_('Unclassified')) ?> : folder.name;
			name.title = folder.unclassified
				? <?= json_encode(_('Hosts without the tree tag')) ?>
				: folder.path;

			const count = document.createElement('span');
			count.classList.add('hoststree-count');
			count.textContent = `(${stats.count})`;

			row.append(toggle, name, count);

			if (stats.severity >= 0) {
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

			if (!is_disabled) {
				this.#applySeverity(tile, host.severity);
			}

			const link = document.createElement('a');
			link.classList.add(ZBX_STYLE_LINK_ACTION, 'hoststree-host-name');
			link.href = 'javascript:void(0);';
			link.textContent = host.name;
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
		 * Problem count badges, highest severity first, with a hint listing severity names.
		 *
		 * @param {number[]}    problems  Count per severity.
		 * @param {string|null} href      Optional link (Monitoring → Problems filtered by host).
		 */
		#makeBadges(problems, href = null) {
			const badges = document.createElement(href !== null ? 'a' : 'span');
			badges.classList.add('hoststree-badges');

			if (href !== null) {
				badges.href = href;
				badges.classList.add(ZBX_STYLE_PROBLEM_ICON_LINK);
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

		#applySeverity(element, severity) {
			if (severity >= 0) {
				element.classList.add('hoststree-has-problems', this.#severities[severity].style);
			}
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

			if (this.#expanded.has(path)) {
				this.#expanded.delete(path);
			}
			else {
				this.#expanded.add(path);
			}

			this.#render();
			this.#container.querySelector(`.hoststree-folder[data-path="${CSS.escape(path)}"] .hoststree-toggle`)
				?.focus();
			this.#dispatchToggle();
		}

		#dispatchToggle() {
			this.#container.dispatchEvent(new CustomEvent(CHostsTree.EVENT_TOGGLE, {
				detail: {expanded: this.getExpanded()}
			}));
		}
	}
</script>
