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
	 *   hoststree:toggle      detail: {expanded: string[]}          the user expanded or collapsed folders (no filter)
	 *   hoststree:render      detail: {shown, total, filtering, modified}  after every render: host counts, whether
	 *                                                              the filter differs from the defaults
	 *   hoststree:select      detail: {count}                      the host selection changed
	 *   hoststree:dragstart / hoststree:dragend                    a drag started / ended
	 *   hoststree:move        detail: {hosts: [{hostid, source, host_name}], target}  hosts dropped on a folder
	 *   hoststree:foldermove  detail: {source, target}             a folder dropped on another folder
	 *   hoststree:folderaction detail: {action, path}              folder menu: create, rename, move, delete
	 *
	 * Selection: tiles of editable hosts are selected with a click on the tile, Ctrl/Cmd+click (also on the name),
	 * Shift+click (range in the same folder) or Space on the host name; Escape clears it. A selected host is
	 * identified by its folder too, since a host may be placed in several folders.
	 *
	 * Drag & drop: dragging a selected tile moves all selected hosts, otherwise only the dragged one. Folders whose
	 * hosts are all editable can be dragged into another folder. The tree does not change the data itself: the page
	 * performs the change on the server and refreshes.
	 */
	// CSS class names are written as strings and numeric constants come from PHP: the global JS constants of the
	// frontend (ZBX_STYLE_*, HOST_*) differ between Zabbix versions, even between 8.0 releases.
	class CHostsTree {

		static EVENT_TOGGLE = 'hoststree:toggle';
		static EVENT_RENDER = 'hoststree:render';
		static EVENT_SELECT = 'hoststree:select';
		static EVENT_DRAG_START = 'hoststree:dragstart';
		static EVENT_DRAG_END = 'hoststree:dragend';
		static EVENT_MOVE = 'hoststree:move';
		static EVENT_FOLDER_MOVE = 'hoststree:foldermove';
		static EVENT_FOLDER_ACTION = 'hoststree:folderaction';

		static FILTER_DEFAULTS = {search: '', severity: -1, status: -1, maintenance: -1, acknowledgement: 0};

		static UNCLASSIFIED_PATH = '/';
		static SEPARATOR = '/';

		static SEVERITY_COUNT = 6;

		/**
		 * Most folder paths put into a Monitoring → Hosts / Problems tag filter before falling back to "contains".
		 */
		static MAX_TAG_FILTERS = 50;

		/**
		 * Most host IDs put into a Monitoring → Problems link before falling back to a tag filter.
		 */
		static MAX_LINK_HOSTS = 200;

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
		 * Folder tag name, for links to Monitoring → Hosts / Problems.
		 */
		#tag = 'tree';

		/**
		 * Per-render cache of folder statistics, by folder path.
		 *
		 * @type {Map<string, {count: number, problems: number[], severity: number, problem_hostids: string[]}>}
		 */
		#folder_stats = new Map();

		/**
		 * Active filter, see FILTER_DEFAULTS; -1 = any.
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
		 * Unfiltered folder nodes by path.
		 *
		 * @type {Map<string, Object>}
		 */
		#folders = new Map();

		#show_suppressed = false;

		/**
		 * Write permissions: whether the user may change folders at all, and every host (Super admin) or the listed
		 * host IDs.
		 */
		#can_edit = false;
		#editable_all = false;

		/** @type {Set<string>} */
		#editable_hostids = new Set();

		/**
		 * Hosts with a move request in progress.
		 *
		 * @type {Set<string>}
		 */
		#moving = new Set();

		/**
		 * Selected hosts: key "<folder path>\n<hostid>" → {hostid, source}.
		 *
		 * @type {Map<string, {hostid: string, source: string}>}
		 */
		#selection = new Map();

		/**
		 * Last tile clicked without Shift, start of a Shift+click range: {hostid, source}.
		 */
		#selection_anchor = null;

		/**
		 * Current drag: {type: 'hosts', hosts: [{hostid, source, host_name}]} or {type: 'folder', path, name}.
		 */
		#drag = null;

		/** @type {HTMLElement|null} */
		#drop_target = null;

		/**
		 * @param {HTMLElement}   container
		 * @param {Object}        tree        Root folder node.
		 * @param {Object}        hosts       Host data indexed by hostid.
		 * @param {string[]|null} expanded    Expanded folder paths; null = never saved (expand top level).
		 * @param {Object}        severities  Severity names and styles indexed by severity.
		 * @param {Object}        filter      Initial filter, see FILTER_DEFAULTS.
		 * @param {Object}        editable    {enabled: boolean, all: boolean, hostids: string[]} hosts the user may
		 *                                    move.
		 * @param {boolean}       show_suppressed  Problem counts include suppressed problems.
		 * @param {string}        tag         Folder tag name.
		 */
		constructor(container, {tree, hosts, expanded, severities, filter = {},
				editable = {enabled: false, all: false, hostids: []}, show_suppressed = false, tag = 'tree'}) {
			this.#container = container;
			this.#container.classList.add('hoststree');
			this.#container.setAttribute('role', 'tree');
			this.#container.setAttribute('aria-label', <?= json_encode(_('Hosts tree')) ?>);
			this.#container.setAttribute('aria-multiselectable', 'true');

			this.#severities = severities;
			this.#tag = tag;
			this.#expanded = new Set(expanded !== null
				? expanded
				: tree.folders.map(folder => folder.path)
			);

			this.#show_suppressed = show_suppressed;
			this.#can_edit = Boolean(editable.enabled ?? (editable.all || editable.hostids.length > 0));
			this.#editable_all = editable.all;
			this.#editable_hostids = new Set(editable.hostids.map(String));

			this.#container.addEventListener('click', e => this.#onClick(e));
			this.#container.addEventListener('keydown', e => this.#onKeyDown(e));
			this.#container.addEventListener('contextmenu', e => this.#onContextMenu(e));
			this.#container.addEventListener('dragstart', e => this.#onDragStart(e));
			this.#container.addEventListener('dragover', e => this.#onDragOver(e));
			this.#container.addEventListener('dragleave', e => this.#onDragLeave(e));
			this.#container.addEventListener('drop', e => this.#onDrop(e));
			this.#container.addEventListener('dragend', () => this.#endDrag());

			this.#filter = CHostsTree.#normalizeFilter(filter);
			this.setData({tree, hosts});
		}

		/**
		 * Replace the tree data and re-render, keeping expanded folders and the still valid part of the selection.
		 */
		setData({tree, hosts}) {
			this.#tree = tree;
			this.#hosts = hosts;

			// The server omits default values (no problems, not in maintenance) to keep the payload small.
			const no_problems = new Array(CHostsTree.SEVERITY_COUNT).fill(0);

			for (const host of Object.values(hosts)) {
				host.maintenance_status ??= <?= HOST_MAINTENANCE_STATUS_OFF ?>;
				host.maintenance_type ??= <?= MAINTENANCE_TYPE_NORMAL ?>;
				host.problems ??= no_problems;
				host.unacknowledged ??= host.problems;
			}

			this.#total_counts.clear();
			this.#folders.clear();

			const placements = new Set();

			const count = folder => {
				const hostids = new Set(folder.hostids);

				this.#folders.set(folder.path, folder);
				folder.hostids.forEach(hostid => placements.add(CHostsTree.#selectionKey(folder.path, hostid)));

				for (const child of folder.folders) {
					count(child).forEach(hostid => hostids.add(hostid));
				}

				this.#total_counts.set(folder.path, hostids.size);

				return hostids;
			};

			count(tree);

			const selected = this.#selection.size;

			for (const key of this.#selection.keys()) {
				if (!placements.has(key)) {
					this.#selection.delete(key);
				}
			}

			this.#render();

			if (this.#selection.size != selected) {
				this.#dispatchSelect();
			}
		}

		/**
		 * Apply a filter and re-render. Folders closed during the previous filter are opened again.
		 */
		setFilter(filter) {
			this.#filter = CHostsTree.#normalizeFilter(filter);
			this.#filter_collapsed.clear();

			this.#render();
		}

		isDragging() {
			return this.#drag !== null;
		}

		/**
		 * Show or clear the "move in progress" state of host tiles.
		 *
		 * @param {string[]} hostids
		 * @param {boolean}  moving
		 */
		setMoving(hostids, moving) {
			for (const hostid of hostids) {
				if (moving) {
					this.#moving.add(String(hostid));
				}
				else {
					this.#moving.delete(String(hostid));
				}

				for (const tile of this.#container.querySelectorAll(`.hoststree-host[data-hostid="${hostid}"]`)) {
					tile.classList.toggle('is-moving', moving);
					tile.setAttribute('aria-busy', moving ? 'true' : 'false');
				}
			}
		}

		getFilter() {
			return {...this.#filter};
		}

		/**
		 * Whether hosts are hidden by the filter (the acknowledgement option changes counts only).
		 */
		isFiltering() {
			const {search, severity, status, maintenance} = this.#filter;

			return search !== '' || severity != -1 || status != -1 || maintenance != -1;
		}

		getExpanded() {
			return [...this.#expanded];
		}

		/**
		 * Selected hosts with their folder and name.
		 *
		 * @returns {{hostid: string, source: string, host_name: string}[]}
		 */
		getSelection() {
			return [...this.#selection.values()].map(({hostid, source}) => ({
				hostid,
				source,
				host_name: this.#hosts[hostid]?.name ?? hostid
			}));
		}

		clearSelection() {
			if (this.#selection.size == 0) {
				return;
			}

			this.#selection.clear();
			this.#selection_anchor = null;

			for (const tile of this.#container.querySelectorAll('.hoststree-host.is-selected')) {
				tile.classList.remove('is-selected');
				tile.setAttribute('aria-selected', 'false');
			}

			this.#dispatchSelect();
		}

		/**
		 * Normalized paths of all folders (without "Unclassified"), sorted as in the tree.
		 */
		getFolderPaths() {
			return CHostsTree.#folderPaths(this.#tree).filter(path => path !== CHostsTree.UNCLASSIFIED_PATH);
		}

		hasFolder(path) {
			return this.#folders.has(path);
		}

		/**
		 * Distinct hosts in a folder and its sub-folders (unfiltered), 0 for an empty folder.
		 */
		getFolderHostCount(path) {
			return this.#total_counts.get(path) ?? 0;
		}

		/**
		 * Whether the user may rename or move a folder: every host in it must be editable.
		 */
		canEditFolder(path) {
			const folder = this.#folders.get(path);

			if (!this.#can_edit || folder === undefined || folder.unclassified) {
				return false;
			}

			return this.#editable_all || [...CHostsTree.#subtreeHostids(folder)].every(hostid => this.#isEditable(hostid));
		}

		canEdit() {
			return this.#can_edit;
		}

		/**
		 * Expand a folder and its parents (e.g. to show where hosts were moved).
		 */
		reveal(path) {
			if (path === CHostsTree.UNCLASSIFIED_PATH) {
				this.#expanded.add(path);
			}
			else {
				const segments = path.split(CHostsTree.SEPARATOR);

				for (let i = 1; i <= segments.length; i++) {
					this.#expanded.add(segments.slice(0, i).join(CHostsTree.SEPARATOR));
				}
			}

			this.#render();
			this.#dispatchToggle();
		}

		/**
		 * Keep expanded state after a folder was renamed or moved: paths in $source get the $target prefix.
		 */
		moveExpanded(source, target) {
			this.#expanded = new Set([...this.#expanded].map(path =>
				path === source || path.startsWith(source + CHostsTree.SEPARATOR)
					? target + path.slice(source.length)
					: path
			));

			this.#dispatchToggle();
		}

		/**
		 * Put the keyboard focus on a folder row (its toggle) or on a host tile name.
		 */
		focusFolder(path) {
			this.#focusToggle(path);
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
				list.appendChild(this.#makeHosts(tree, 1));
			}

			for (const folder of tree.folders) {
				list.appendChild(this.#makeFolder(folder, 1));
			}

			this.#container.replaceChildren(list);

			if (tree.folders.length == 0 && tree.hostids.length == 0) {
				const empty = document.createElement('div');
				empty.classList.add('no-data-message', 'hoststree-empty');
				empty.textContent = filtering
					? <?= json_encode(_('No hosts match the filter.')) ?>
					: <?= json_encode(_('No hosts found.')) ?>;
				this.#container.appendChild(empty);
			}

			this.#container.scrollTop = scroll_top;

			this.#container.dispatchEvent(new CustomEvent(CHostsTree.EVENT_RENDER, {detail: {
				shown: CHostsTree.#countHosts(tree),
				total: Object.keys(this.#hosts).length,
				filtering,
				modified: filtering || this.#filter.acknowledgement != CHostsTree.FILTER_DEFAULTS.acknowledgement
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

			if (severity != -1 && (host.status != <?= HOST_STATUS_MONITORED ?> || this.#hostSeverity(host) < severity)) {
				return false;
			}

			return true;
		}

		/**
		 * Problem counts of a host as shown: all problems, or the unacknowledged ones only.
		 */
		#hostProblems(host) {
			return this.#filter.acknowledgement == 1 ? host.unacknowledged : host.problems;
		}

		#hostSeverity(host) {
			return CHostsTree.#maxSeverity(this.#hostProblems(host));
		}

		static #maxSeverity(problems) {
			for (let severity = CHostsTree.SEVERITY_COUNT - 1; severity >= 0; severity--) {
				if (problems[severity] > 0) {
					return severity;
				}
			}

			return -1;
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
			result.acknowledgement = Number(result.acknowledgement);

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

		static #subtreeHostids(folder) {
			const hostids = new Set();

			const walk = node => {
				node.hostids.forEach(hostid => hostids.add(hostid));
				node.folders.forEach(walk);
			};

			walk(folder);

			return hostids;
		}

		static #countHosts(folder) {
			return CHostsTree.#subtreeHostids(folder).size;
		}

		static #selectionKey(path, hostid) {
			return `${path}\n${hostid}`;
		}

		static #parentPath(path) {
			const index = path.lastIndexOf(CHostsTree.SEPARATOR);

			return index == -1 ? '' : path.slice(0, index);
		}

		#makeFolder(folder, level) {
			const filtering = this.isFiltering();
			const is_open = filtering ? !this.#filter_collapsed.has(folder.path) : this.#expanded.has(folder.path);
			const stats = this.#getFolderStats(folder);
			const total = this.#total_counts.get(folder.path) ?? stats.count;

			const item = document.createElement('li');
			item.classList.add('hoststree-node', 'hoststree-folder');
			item.classList.toggle('is-open', is_open);
			item.classList.toggle('is-unclassified', folder.unclassified);
			item.classList.toggle('is-empty', total == 0);
			item.dataset.path = folder.path;
			item.dataset.severity = stats.severity;
			item.setAttribute('role', 'treeitem');
			item.setAttribute('aria-level', level);
			item.setAttribute('aria-expanded', is_open ? 'true' : 'false');

			const row = document.createElement('div');
			row.classList.add('hoststree-row');

			if (!filtering && this.canEditFolder(folder.path)) {
				row.draggable = true;
				row.classList.add('is-draggable');
			}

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
				: total == 0
					? `${folder.path} (${<?= json_encode(_('empty folder, visible only to you until hosts are moved into it')) ?>})`
					: folder.path;

			const count = document.createElement('span');
			count.classList.add('hoststree-count');
			count.textContent = filtering && stats.count != total ? `(${stats.count}/${total})` : `(${stats.count})`;

			row.append(toggle, name, count);

			// An open folder shows its problems on the hosts and sub-folders below, so the badge would repeat them.
			if (!is_open && stats.severity >= 0) {
				row.appendChild(this.#makeBadges(stats.problems, this.#problemsUrl(stats.problem_hostids, folder),
					stats.acknowledged
				));
			}

			const menu = document.createElement('button');
			menu.type = 'button';
			menu.classList.add('btn-icon', 'zi-more', 'hoststree-folder-menu', 'js-hoststree-folder-menu');
			menu.setAttribute('aria-label', sprintf(<?= json_encode(_('Actions for folder %1$s')) ?>,
				this.#folderLabel(folder)
			));
			menu.setAttribute('aria-haspopup', 'true');
			menu.setAttribute('aria-expanded', 'false');
			row.appendChild(menu);

			item.appendChild(row);

			if (is_open) {
				const children = document.createElement('ul');
				children.classList.add('hoststree-list');
				children.setAttribute('role', 'group');

				// Hosts of the folder first, as one row of tiles, then the sub-folders.
				if (folder.hostids.length > 0) {
					children.appendChild(this.#makeHosts(folder, level + 1));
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
		#makeHosts(folder, level) {
			const item = document.createElement('li');
			item.classList.add('hoststree-node', 'hoststree-hosts');
			item.setAttribute('role', 'none');

			const tiles = document.createElement('div');
			tiles.classList.add('hoststree-tiles');
			tiles.setAttribute('role', 'group');

			for (const hostid of folder.hostids) {
				tiles.appendChild(this.#makeHost(hostid, folder.path, level));
			}

			item.appendChild(tiles);

			return item;
		}

		#makeHost(hostid, path, level) {
			const host = this.#hosts[hostid];
			const is_disabled = host.status != <?= HOST_STATUS_MONITORED ?>;
			const problems = this.#hostProblems(host);
			const severity = CHostsTree.#maxSeverity(problems);

			const tile = document.createElement('div');
			tile.classList.add('hoststree-host');
			tile.classList.toggle('is-disabled', is_disabled);
			tile.dataset.hostid = hostid;
			tile.dataset.severity = severity;
			tile.setAttribute('role', 'treeitem');
			tile.setAttribute('aria-level', level);

			const link = document.createElement('a');
			link.classList.add('link-action', 'hoststree-host-name');
			link.href = 'javascript:void(0);';
			this.#setHighlightedText(link, host.name);
			link.title = is_disabled ? `${host.name} (${<?= json_encode(_('Disabled')) ?>})` : host.name;
			link.setAttribute('role', 'button');
			link.setAttribute('aria-haspopup', 'true');
			link.setAttribute('aria-expanded', 'false');
			link.setAttribute('data-menu-popup', JSON.stringify({type: 'host', data: {hostid}}));

			tile.appendChild(link);

			if (this.#isEditable(hostid)) {
				const is_selected = this.#selection.has(CHostsTree.#selectionKey(path, hostid));

				tile.draggable = true;
				tile.classList.add('is-draggable');
				tile.classList.toggle('is-selected', is_selected);
				tile.setAttribute('aria-selected', is_selected ? 'true' : 'false');
				link.draggable = false;
			}

			if (this.#moving.has(String(hostid))) {
				tile.classList.add('is-moving');
				tile.setAttribute('aria-busy', 'true');
			}

			if (host.maintenance_status == <?= HOST_MAINTENANCE_STATUS_ON ?>) {
				tile.classList.add('is-maintenance');
				tile.appendChild(this.#makeMaintenanceIcon(host));
			}

			if (!is_disabled && severity >= 0) {
				const acknowledged = this.#filter.acknowledgement == 1
					? null
					: host.problems.map((count, i) => count - host.unacknowledged[i]);

				tile.appendChild(this.#makeBadges(problems, this.#problemsUrl([hostid]), acknowledged));
			}

			return tile;
		}

		#makeMaintenanceIcon(host) {
			const icon = document.createElement('button');
			icon.type = 'button';
			icon.classList.add('btn-icon', 'btn-small', 'zi-wrench-alt-small',
				'color-warning', 'hoststree-maintenance'
			);
			icon.setAttribute('aria-label', <?= json_encode(_('In maintenance')) ?>);
			CHostsTree.#setHint(icon, escapeHtml(host.maintenance_type == <?= MAINTENANCE_TYPE_NORMAL ?>
				? <?= json_encode(_('In maintenance').' ['._('Maintenance with data collection').']') ?>
				: <?= json_encode(_('In maintenance').' ['._('Maintenance without data collection').']') ?>
			), true);

			return icon;
		}

		/**
		 * Zabbix hint box on an element: shown on hover, or on click when static. The HTML goes into both
		 * data-hintbox-html (8.0) and data-hintbox-contents (7.0).
		 */
		static #setHint(element, html, is_static = false) {
			element.dataset.hintbox = '1';
			element.dataset.hintboxHtml = html;
			element.dataset.hintboxContents = html;

			if (is_static) {
				element.dataset.hintboxStatic = '1';
			}
		}

		/**
		 * Monitoring → Problems for the given hosts, with the same suppressed and acknowledgement settings as the
		 * counts. Too many hosts for a URL: the folder tag filter is used instead.
		 *
		 * @param {string[]}    hostids
		 * @param {Object|null} folder   Folder the hosts belong to, for the tag filter fallback.
		 */
		#problemsUrl(hostids, folder = null) {
			const url = new Curl('zabbix.php');
			url.setArgument('action', 'problem.view');
			url.setArgument('filter_set', '1');

			if (folder !== null && hostids.length > CHostsTree.MAX_LINK_HOSTS) {
				this.#setTagFilter(url, folder);
			}
			else {
				url.setArgument('hostids', hostids);
			}

			if (this.#show_suppressed) {
				url.setArgument('show_suppressed', '1');
			}

			if (this.#filter.acknowledgement == 1) {
				url.setArgument('acknowledgement_status', '1');
			}

			return url.getUrl();
		}

		/**
		 * Monitoring → Hosts filtered by the folder tag.
		 */
		#hostsUrl(folder) {
			const url = new Curl('zabbix.php');
			url.setArgument('action', 'host.view');
			url.setArgument('filter_set', '1');
			this.#setTagFilter(url, folder);

			return url.getUrl();
		}

		/**
		 * Tag filter matching the hosts of a folder and its sub-folders: "equals" for each path, or "contains" the
		 * folder path when there are too many sub-folders; "does not exist" for Unclassified.
		 */
		#setTagFilter(url, folder) {
			let tags;

			if (folder.unclassified) {
				tags = [{tag: this.#tag, operator: '5', value: ''}];
			}
			else {
				const paths = [folder.path, ...CHostsTree.#folderPaths(folder)];

				tags = paths.length <= CHostsTree.MAX_TAG_FILTERS
					? paths.map(path => ({tag: this.#tag, operator: '1', value: path}))
					: [{tag: this.#tag, operator: '0', value: folder.path}];
			}

			url.setArgument('evaltype', '2');
			url.setArgument('tags', tags);
		}

		/**
		 * Problem count badge, highest severity first, with a hint listing severity names. Uses the Zabbix
		 * "problem-icon-link" style: one badge split into coloured segments, as in Monitoring → Hosts.
		 *
		 * @param {number[]}      problems      Count per severity.
		 * @param {string|null}   href          Optional link (Monitoring → Problems). The hint opens on hover, a click
		 *                                      follows the link.
		 * @param {number[]|null} acknowledged  Acknowledged problems per severity, shown in the hint.
		 */
		#makeBadges(problems, href = null, acknowledged = null) {
			const badges = document.createElement(href !== null ? 'a' : 'span');
			badges.classList.add('problem-icon-link', 'hoststree-badges');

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
				badge.classList.add('problem-icon-list-item', status_style, 'hoststree-badge');
				badge.dataset.severity = severity;
				badge.textContent = problems[severity];
				badges.appendChild(badge);

				const row = document.createElement('div');
				const color = document.createElement('span');
				color.classList.add('hoststree-badges-hint-color', style);
				row.append(color, `${name}: ${problems[severity]}`);

				if (acknowledged !== null && acknowledged[severity] > 0) {
					const ack = document.createElement('span');
					ack.classList.add('grey');
					ack.textContent = ` (${sprintf(<?= json_encode(_('%1$s acknowledged')) ?>, acknowledged[severity])})`;
					row.appendChild(ack);
				}

				hint.appendChild(row);
			}

			badges.setAttribute('aria-label', [...hint.children].map(row => row.textContent).join(', '));
			CHostsTree.#setHint(badges, hint.outerHTML);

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

			const hostids = CHostsTree.#subtreeHostids(folder);
			const problems = new Array(CHostsTree.SEVERITY_COUNT).fill(0);
			const acknowledged = this.#filter.acknowledgement == 1 ? null : new Array(CHostsTree.SEVERITY_COUNT).fill(0);
			const problem_hostids = [];

			for (const hostid of hostids) {
				const host = this.#hosts[hostid];
				const host_problems = this.#hostProblems(host);

				if (host.status == <?= HOST_STATUS_MONITORED ?> && CHostsTree.#maxSeverity(host_problems) >= 0) {
					host_problems.forEach((count, severity) => problems[severity] += count);
					problem_hostids.push(hostid);

					if (acknowledged !== null) {
						host.problems.forEach((count, severity) =>
							acknowledged[severity] += count - host.unacknowledged[severity]
						);
					}
				}
			}

			const stats = {
				count: hostids.size,
				problems,
				acknowledged,
				severity: CHostsTree.#maxSeverity(problems),
				problem_hostids
			};
			this.#folder_stats.set(folder.path, stats);

			return stats;
		}

		#isEditable(hostid) {
			return this.#editable_all || this.#editable_hostids.has(String(hostid));
		}

		// Selection.

		#toggleSelected(tile, selected = null) {
			const folder = tile.closest('.hoststree-folder');
			const path = folder !== null ? folder.dataset.path : '';
			const hostid = tile.dataset.hostid;
			const key = CHostsTree.#selectionKey(path, hostid);

			if (selected === null) {
				selected = !this.#selection.has(key);
			}

			if (selected) {
				this.#selection.set(key, {hostid, source: path});
			}
			else {
				this.#selection.delete(key);
			}

			tile.classList.toggle('is-selected', selected);
			tile.setAttribute('aria-selected', selected ? 'true' : 'false');
		}

		/**
		 * Select the tiles between the anchor and the given tile, in the same folder.
		 */
		#selectRange(tile) {
			const tiles = [...tile.parentElement.querySelectorAll(':scope > .hoststree-host.is-draggable')];
			const anchor = this.#selection_anchor;
			const anchor_index = anchor !== null && tile.closest('.hoststree-folder')?.dataset.path === anchor.source
				? tiles.findIndex(element => element.dataset.hostid === anchor.hostid)
				: -1;

			if (anchor_index == -1) {
				this.#toggleSelected(tile, true);

				return;
			}

			const index = tiles.indexOf(tile);

			for (let i = Math.min(index, anchor_index); i <= Math.max(index, anchor_index); i++) {
				this.#toggleSelected(tiles[i], true);
			}
		}

		/**
		 * Select every editable host placed directly in a folder.
		 */
		selectFolderHosts(path) {
			const folder = this.#folders.get(path);

			if (folder === undefined) {
				return;
			}

			for (const hostid of folder.hostids) {
				if (this.#isEditable(hostid)) {
					this.#selection.set(CHostsTree.#selectionKey(path, hostid), {hostid: String(hostid), source: path});
				}
			}

			if (!this.isFiltering()) {
				this.#expanded.add(path);
				this.#dispatchToggle();
			}

			this.#render();
			this.#dispatchSelect();
		}

		#dispatchSelect() {
			this.#container.dispatchEvent(new CustomEvent(CHostsTree.EVENT_SELECT, {
				detail: {count: this.#selection.size}
			}));
		}

		// Folder menu.

		#openFolderMenu(path, trigger, event) {
			const folder = this.#folders.get(path);

			if (folder === undefined) {
				return;
			}

			const stats = this.#getFolderStats(folder);
			const label = this.#folderLabel(folder);
			const total = this.#total_counts.get(path) ?? 0;
			const action = name => e => {
				e.preventDefault();
				jQuery(e.target).closest('.menu-popup').menuPopup('close', trigger);
				this.#container.dispatchEvent(new CustomEvent(CHostsTree.EVENT_FOLDER_ACTION, {
					detail: {action: name, path}
				}));
			};

			const view_items = [
				{
					label: <?= json_encode(_('Problems')) ?>,
					url: stats.problem_hostids.length > 0 ? this.#problemsUrl(stats.problem_hostids, folder) : undefined,
					disabled: stats.problem_hostids.length == 0
				},
				{
					label: <?= json_encode(_('Hosts')) ?>,
					url: total > 0 ? this.#hostsUrl(folder) : undefined,
					disabled: total == 0
				}
			];

			const sections = [{label, items: view_items}];

			if (this.#can_edit) {
				const has_editable_hosts = folder.hostids.some(hostid => this.#isEditable(hostid));
				const can_edit_folder = this.canEditFolder(path);
				const items = [
					{
						label: <?= json_encode(_('Select hosts')) ?>,
						disabled: !has_editable_hosts,
						clickCallback: has_editable_hosts
							? e => {
								e.preventDefault();
								jQuery(e.target).closest('.menu-popup').menuPopup('close', trigger);
								this.selectFolderHosts(path);
							}
							: undefined
					}
				];

				if (!folder.unclassified) {
					items.push(
						{label: <?= json_encode(_('New subfolder').'…') ?>, clickCallback: action('create')},
						{
							label: <?= json_encode(_('Rename').'…') ?>,
							disabled: !can_edit_folder,
							clickCallback: can_edit_folder ? action('rename') : undefined
						},
						{
							label: <?= json_encode(_('Move to').'…') ?>,
							disabled: !can_edit_folder,
							clickCallback: can_edit_folder ? action('move') : undefined
						},
						{
							label: <?= json_encode(_('Delete')) ?>,
							disabled: total > 0,
							clickCallback: total == 0 ? action('delete') : undefined
						}
					);
				}

				sections.push({label: <?= json_encode(_('Folder')) ?>, items});
			}

			// A context menu opened from the keyboard has no pointer position: place it under the menu button.
			const at_pointer = event.type === 'contextmenu' && (event.clientX != 0 || event.clientY != 0);

			jQuery(trigger).menuPopup(sections, new jQuery.Event(event), {
				position: at_pointer
					? {of: event, my: 'left top', at: 'left bottom'}
					: {of: trigger, my: 'left top', at: 'left bottom'}
			});
		}

		// Drag & drop.

		#onDragStart(e) {
			if (e.target.closest?.('.hoststree-row.is-draggable') && !e.target.closest('.hoststree-host')) {
				this.#startFolderDrag(e, e.target.closest('.hoststree-row').parentElement);

				return;
			}

			const tile = e.target.closest?.('.hoststree-host.is-draggable');
			const source = tile?.closest('.hoststree-folder');

			if (!tile || !source || this.#moving.has(tile.dataset.hostid)) {
				e.preventDefault();

				return;
			}

			let hosts;

			if (tile.classList.contains('is-selected')) {
				hosts = this.getSelection().filter(({hostid}) => !this.#moving.has(hostid));
			}
			else {
				hosts = [{
					hostid: tile.dataset.hostid,
					source: source.dataset.path,
					host_name: this.#hosts[tile.dataset.hostid].name
				}];
			}

			this.#drag = {type: 'hosts', hosts};

			e.dataTransfer.effectAllowed = 'move';
			e.dataTransfer.setData('text/plain', hosts.map(host => host.host_name).join('\n'));

			if (hosts.length > 1) {
				this.#setDragImage(e, sprintf(<?= json_encode(_('%1$s hosts')) ?>, hosts.length));
			}

			hintBox.deleteAll();

			for (const {hostid, source: path} of hosts) {
				const folder = this.#container.querySelector(`.hoststree-folder[data-path="${CSS.escape(path)}"]`);

				folder?.querySelector(`:scope > ul > .hoststree-hosts .hoststree-host[data-hostid="${hostid}"]`)
					?.classList.add('is-drag-source');
			}

			if (hosts.length == 1) {
				source.classList.add('is-drag-origin');
			}

			this.#container.classList.add('is-dragging');
			this.#container.dispatchEvent(new CustomEvent(CHostsTree.EVENT_DRAG_START));
		}

		#startFolderDrag(e, folder_element) {
			const folder = this.#folders.get(folder_element.dataset.path);

			this.#drag = {type: 'folder', path: folder.path, name: folder.name};

			e.dataTransfer.effectAllowed = 'move';
			e.dataTransfer.setData('text/plain', folder.path);

			hintBox.deleteAll();
			folder_element.classList.add('is-drag-source');
			this.#container.classList.add('is-dragging', 'is-dragging-folder');
			this.#container.dispatchEvent(new CustomEvent(CHostsTree.EVENT_DRAG_START));
		}

		/**
		 * Small "N hosts" label as drag image, instead of the dragged tile only.
		 */
		#setDragImage(e, text) {
			const image = document.createElement('div');
			image.classList.add('hoststree-drag-image');
			image.textContent = text;
			document.body.appendChild(image);

			e.dataTransfer.setDragImage(image, -8, -8);
			setTimeout(() => image.remove());
		}

		/**
		 * Folder a drop on the event target would move to, or null when the drop is not allowed there.
		 */
		#getDropFolder(e) {
			const folder = e.target.closest?.('.hoststree-folder');

			if (!folder || this.#drag === null) {
				return null;
			}

			const path = folder.dataset.path;

			if (this.#drag.type === 'folder') {
				const source = this.#drag.path;

				if (path === CHostsTree.UNCLASSIFIED_PATH || path === source || path.startsWith(source + CHostsTree.SEPARATOR)
						|| path === CHostsTree.#parentPath(source)) {
					return null;
				}

				return folder;
			}

			return this.#drag.hosts.some(host => host.source !== path) ? folder : null;
		}

		#onDragOver(e) {
			if (this.#drag === null) {
				return;
			}

			const folder = this.#getDropFolder(e);

			if (folder === null) {
				e.dataTransfer.dropEffect = 'none';
				this.#setDropTarget(null);

				return;
			}

			e.preventDefault();
			e.dataTransfer.dropEffect = 'move';
			this.#setDropTarget(folder);
		}

		#onDragLeave(e) {
			if (this.#drag !== null && !this.#container.contains(e.relatedTarget)) {
				this.#setDropTarget(null);
			}
		}

		#onDrop(e) {
			if (this.#drag === null) {
				return;
			}

			e.preventDefault();

			const folder = this.#getDropFolder(e);
			const drag = this.#drag;

			this.#endDrag();

			if (folder === null) {
				return;
			}

			const target = folder.dataset.path;

			if (drag.type === 'folder') {
				this.#container.dispatchEvent(new CustomEvent(CHostsTree.EVENT_FOLDER_MOVE, {
					detail: {source: drag.path, target: target + CHostsTree.SEPARATOR + drag.name}
				}));

				return;
			}

			this.#container.dispatchEvent(new CustomEvent(CHostsTree.EVENT_MOVE, {
				detail: {hosts: drag.hosts.filter(host => host.source !== target), target}
			}));
		}

		#setDropTarget(folder) {
			if (this.#drop_target === folder) {
				return;
			}

			this.#drop_target?.classList.remove('is-drop-target');
			this.#drop_target = folder;
			folder?.classList.add('is-drop-target');
		}

		#endDrag() {
			if (this.#drag === null) {
				return;
			}

			this.#drag = null;
			this.#setDropTarget(null);
			this.#container.classList.remove('is-dragging', 'is-dragging-folder');

			for (const element of this.#container.querySelectorAll('.is-drag-source, .is-drag-origin')) {
				element.classList.remove('is-drag-source', 'is-drag-origin');
			}

			this.#container.dispatchEvent(new CustomEvent(CHostsTree.EVENT_DRAG_END));
		}

		// Mouse and keyboard.

		#onClick(e) {
			// The global Zabbix hintbox handler cancels clicks on [data-hintbox] elements, so follow badge links here.
			const badges = e.target.closest('a.hoststree-badges');

			if (badges !== null) {
				if (e.ctrlKey || e.metaKey || e.shiftKey) {
					window.open(badges.href, '_blank', 'noopener');
				}
				else {
					window.location.href = badges.href;
				}

				return;
			}

			const menu = e.target.closest('.js-hoststree-folder-menu');

			if (menu !== null) {
				this.#openFolderMenu(menu.closest('.hoststree-folder').dataset.path, menu, e);

				return;
			}

			const tile = e.target.closest('.hoststree-host.is-draggable');

			if (tile !== null && !e.target.closest('.hoststree-maintenance')) {
				const on_name = e.target.closest('.hoststree-host-name') !== null;

				if (e.shiftKey) {
					// Stop the host menu of the name link.
					e.preventDefault();
					e.stopPropagation();
					this.#selectRange(tile);
					this.#dispatchSelect();

					return;
				}

				if (e.ctrlKey || e.metaKey || !on_name) {
					e.preventDefault();
					e.stopPropagation();
					this.#toggleSelected(tile);
					this.#setAnchor(tile);
					this.#dispatchSelect();

					return;
				}
			}

			const toggle = e.target.closest('.js-hoststree-toggle');

			if (toggle === null) {
				return;
			}

			this.#toggleFolder(toggle.closest('.hoststree-folder').dataset.path);
		}

		#setAnchor(tile) {
			this.#selection_anchor = {
				hostid: tile.dataset.hostid,
				source: tile.closest('.hoststree-folder')?.dataset.path ?? ''
			};
		}

		#onKeyDown(e) {
			if (e.key === 'Escape' && this.#selection.size > 0 && !e.target.closest('.menu-popup')) {
				e.stopPropagation();
				this.clearSelection();

				return;
			}

			const name = e.target.closest?.('.hoststree-host-name');

			// Space selects the host (Enter opens the host menu, as everywhere in Zabbix).
			if (e.key === ' ' && name !== null) {
				const tile = name.closest('.hoststree-host.is-draggable');

				e.preventDefault();

				if (tile !== null) {
					if (e.shiftKey) {
						this.#selectRange(tile);
					}
					else {
						this.#toggleSelected(tile);
						this.#setAnchor(tile);
					}

					this.#dispatchSelect();
				}
			}
		}

		/**
		 * Right click on a folder row, or the context menu key / Shift+F10 on its toggle, opens the folder menu.
		 */
		#onContextMenu(e) {
			const row = e.target.closest('.hoststree-row');

			if (row === null || e.target.closest('a')) {
				return;
			}

			e.preventDefault();
			this.#openFolderMenu(row.parentElement.dataset.path, row.querySelector('.js-hoststree-folder-menu'), e);
		}

		#toggleFolder(path) {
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
