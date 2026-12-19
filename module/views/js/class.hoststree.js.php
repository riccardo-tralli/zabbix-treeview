<?php declare(strict_types = 0);

/**
 * @var CView $this
 */
?>

<script>
	/**
	 * Renders the folder/host tree and keeps track of expanded folders.
	 *
	 * Events dispatched on the container:
	 *   hoststree:toggle  detail: {expanded: string[]}  after the user expanded or collapsed folders
	 */
	class CHostsTree {

		static EVENT_TOGGLE = 'hoststree:toggle';

		static UNCLASSIFIED_PATH = '/';

		/** @type {HTMLElement} */
		#container;

		/** @type {Set<string>} */
		#expanded;

		#tree = null;
		#hosts = {};

		/**
		 * @param {HTMLElement}   container
		 * @param {Object}        tree       Root folder node.
		 * @param {Object}        hosts      Host data indexed by hostid.
		 * @param {string[]|null} expanded   Expanded folder paths; null = never saved (expand top level).
		 */
		constructor(container, {tree, hosts, expanded}) {
			this.#container = container;
			this.#container.classList.add('hoststree');
			this.#container.setAttribute('role', 'tree');
			this.#container.setAttribute('aria-label', <?= json_encode(_('Hosts tree')) ?>);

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

			const item = document.createElement('li');
			item.classList.add('hoststree-node', 'hoststree-folder');
			item.classList.toggle('is-open', is_open);
			item.classList.toggle('is-unclassified', folder.unclassified);
			item.dataset.path = folder.path;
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
			name.textContent = folder.unclassified ? <?= json_encode(_('Unclassified')) ?> : folder.name;
			name.title = folder.unclassified
				? <?= json_encode(_('Hosts without the tree tag')) ?>
				: folder.path;

			const count = document.createElement('span');
			count.classList.add('hoststree-count');
			count.textContent = `(${this.#countHosts(folder)})`;

			row.append(toggle, name, count);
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

			const tile = document.createElement('div');
			tile.classList.add('hoststree-host');
			tile.dataset.hostid = hostid;
			tile.setAttribute('role', 'treeitem');
			tile.setAttribute('aria-level', level);

			const link = document.createElement('a');
			link.classList.add(ZBX_STYLE_LINK_ACTION, 'hoststree-host-name');
			link.href = 'javascript:void(0);';
			link.textContent = host.name;
			link.setAttribute('role', 'button');
			link.setAttribute('aria-haspopup', 'true');
			link.setAttribute('aria-expanded', 'false');
			link.setAttribute('data-menu-popup', JSON.stringify({type: 'host', data: {hostid}}));

			link.title = host.name;

			tile.appendChild(link);

			return tile;
		}

		/**
		 * Number of distinct hosts in a folder and its sub-folders.
		 */
		#countHosts(folder) {
			const hostids = new Set();

			const walk = node => {
				node.hostids.forEach(hostid => hostids.add(hostid));
				node.folders.forEach(walk);
			};

			walk(folder);

			return hostids.size;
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
