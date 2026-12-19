<?php declare(strict_types = 0);

/**
 * @var CView $this
 */
?>

<script>
	const view = new class {

		/**
		 * Whether the filter tab is open (1) or collapsed (0), saved with the filter.
		 */
		#filter_active = 1;

		/** @type {CHostsTree} */
		#tree = null;

		#csrf_tokens = {};
		#tag = 'tree';
		#save_timeout = null;
		#filter_timeout = null;
		#filter_save_timeout = null;

		#refresh_interval = 0;
		#refresh_timeout = null;
		#refresh_controller = null;

		/**
		 * Message box shown while refreshing fails; removed after the next successful refresh.
		 */
		#refresh_error_box = null;

		init({tree, hosts, expanded, filter, severities, editable, show_suppressed, tag, refresh_interval,
				csrf_tokens}) {
			this.#csrf_tokens = csrf_tokens;
			this.#tag = tag;
			this.#filter_active = filter.active ?? 1;

			const {active, ...tree_filter} = filter;

			this.#refresh_interval = refresh_interval * 1000;

			const container = document.getElementById('hoststree');

			container.addEventListener(CHostsTree.EVENT_RENDER, e => this.#updateFilterSummary(e.detail));
			container.addEventListener(CHostsTree.EVENT_TOGGLE, e => this.#scheduleStateSave(e.detail.expanded));
			container.addEventListener(CHostsTree.EVENT_SELECT, e => this.#updateSelection(e.detail.count));

			// Re-rendering during a drag would remove the dragged element: pause refreshing until the drop.
			container.addEventListener(CHostsTree.EVENT_DRAG_START, () => this.#stopRefresh());
			container.addEventListener(CHostsTree.EVENT_DRAG_END, () => this.#scheduleRefresh());
			container.addEventListener(CHostsTree.EVENT_MOVE,
				e => this.#moveHosts(e.detail.hosts, e.detail.target).catch(error => this.#showError(error))
			);
			container.addEventListener(CHostsTree.EVENT_FOLDER_MOVE,
				e => this.#moveFolder(e.detail.source, e.detail.target).catch(error => this.#showError(error))
			);
			container.addEventListener(CHostsTree.EVENT_FOLDER_ACTION, e => this.#onFolderAction(e.detail));

			this.#tree = new CHostsTree(container, {tree, hosts, expanded, severities, filter: tree_filter, editable,
				show_suppressed, tag
			});

			this.#initFilter();

			document.querySelector('.js-hoststree-expand-all')
				.addEventListener('click', () => this.#tree.expandAll());
			document.querySelector('.js-hoststree-collapse-all')
				.addEventListener('click', () => this.#tree.collapseAll());
			document.querySelector('.js-hoststree-settings')
				?.addEventListener('click', e => this.#openSettings(e.currentTarget));
			document.querySelector('.js-hoststree-new-folder')
				?.addEventListener('click', () => this.#openCreateDialog(''));
			document.querySelector('.js-hoststree-selection-move')
				.addEventListener('click', () => this.#openMoveHostsDialog());
			document.querySelector('.js-hoststree-selection-clear')
				.addEventListener('click', () => this.#tree.clearSelection());

			// Do not poll in background tabs; refresh as soon as the tab becomes visible again.
			document.addEventListener('visibilitychange', () => {
				if (document.visibilityState === 'visible') {
					this.refresh();
				}
				else {
					this.#stopRefresh();
				}
			});

			this.#setUpdated(new Date());
			this.#scheduleRefresh();
		}

		/**
		 * Reload hosts and problems (one request; a fixed number of API calls on the server) and re-render.
		 */
		async refresh() {
			if (this.#tree.isDragging()) {
				return;
			}

			this.#stopRefresh();

			const controller = new AbortController();
			this.#refresh_controller = controller;

			const url = new Curl('zabbix.php');
			url.setArgument('action', 'hoststree.view.refresh');

			try {
				const data = await this.#request(url.getUrl(), {signal: controller.signal});

				this.#tree.setData(data);
				this.#setUpdated(new Date());
				this.#clearRefreshError();
			}
			catch (error) {
				if (controller.signal.aborted) {
					return;
				}

				this.#showRefreshError(error);
			}
			finally {
				if (this.#refresh_controller === controller) {
					this.#refresh_controller = null;
					this.#scheduleRefresh();
				}
			}
		}

		#scheduleRefresh() {
			clearTimeout(this.#refresh_timeout);

			if (this.#refresh_interval > 0 && document.visibilityState === 'visible') {
				this.#refresh_timeout = setTimeout(() => this.refresh(), this.#refresh_interval);
			}
		}

		#stopRefresh() {
			clearTimeout(this.#refresh_timeout);
			this.#refresh_timeout = null;

			if (this.#refresh_controller !== null) {
				this.#refresh_controller.abort();
				this.#refresh_controller = null;
			}
		}

		#setUpdated(date) {
			const element = document.getElementById('hoststree-updated');

			element.textContent = `${<?= json_encode(_('Updated')) ?>}: ${date.toLocaleTimeString()}`;
			element.classList.remove('is-stale');
		}

		#showRefreshError({title, messages = []}) {
			this.#clearRefreshError();

			this.#refresh_error_box = makeMessageBox('bad', messages,
				title || <?= json_encode(_('Cannot refresh the hosts tree')) ?>
			)[0];

			addMessage(this.#refresh_error_box);
			document.getElementById('hoststree-updated').classList.add('is-stale');
		}

		#clearRefreshError() {
			this.#refresh_error_box?.remove();
			this.#refresh_error_box = null;
		}

		// Changes: each one POSTs to the server, shows the result on the page and refreshes the tree.
		// They reject with {title, messages} on error, so that a dialog can show the error and stay open.

		/**
		 * Move hosts to another folder (hoststree.host.move → host.update of the folder tag).
		 *
		 * @param {{hostid: string, source: string}[]} hosts
		 * @param {string}                             target
		 */
		async #moveHosts(hosts, target) {
			if (hosts.length == 0) {
				return;
			}

			const action = 'hoststree.host.move';
			const body = new URLSearchParams({[CSRF_TOKEN_NAME]: this.#csrf_tokens[action], target});
			const hostids = [...new Set(hosts.map(host => host.hostid))];

			hosts.forEach(({hostid, source}, i) => {
				body.append(`hosts[${i}][hostid]`, hostid);
				body.append(`hosts[${i}][source]`, source);
			});

			this.#tree.setMoving(hostids, true);

			try {
				const response = await this.#post(action, body);

				this.#tree.clearSelection();
				this.#tree.reveal(target);
				this.#showSuccess(response.success);
			}
			catch (error) {
				// A conflict means the tree is outdated: refresh it so that the user sees the current state.
				await this.refresh();

				throw {
					title: error.title || <?= json_encode(_('Cannot move hosts')) ?>,
					messages: error.messages || []
				};
			}
			finally {
				this.#tree.setMoving(hostids, false);
			}

			await this.refresh();
		}

		/**
		 * Rename a folder or move it into another one (hoststree.folder.move).
		 */
		async #moveFolder(source, target) {
			const action = 'hoststree.folder.move';
			const body = new URLSearchParams({[CSRF_TOKEN_NAME]: this.#csrf_tokens[action], source, target});

			try {
				const response = await this.#post(action, body);

				this.#tree.moveExpanded(source, target);
				this.#showSuccess(response.success);
			}
			catch (error) {
				await this.refresh();

				throw error;
			}

			await this.refresh();
			this.#tree.reveal(target);
			this.#tree.focusFolder(target);
		}

		async #createFolder(path) {
			const action = 'hoststree.folder.create';
			const response = await this.#post(action,
				new URLSearchParams({[CSRF_TOKEN_NAME]: this.#csrf_tokens[action], path})
			);

			this.#showSuccess(response.success);
			await this.refresh();
			this.#tree.reveal(path);
			this.#tree.focusFolder(path);
		}

		async #deleteFolder(path) {
			const action = 'hoststree.folder.delete';
			const response = await this.#post(action,
				new URLSearchParams({[CSRF_TOKEN_NAME]: this.#csrf_tokens[action], path})
			);

			this.#showSuccess(response.success);
			await this.refresh();
		}

		#onFolderAction({action, path}) {
			switch (action) {
				case 'create':
					this.#openCreateDialog(path);
					break;

				case 'rename':
					this.#openRenameDialog(path);
					break;

				case 'move':
					this.#openMoveFolderDialog(path);
					break;

				case 'delete':
					if (confirm(sprintf(<?= json_encode(_('Delete empty folder "%1$s"?')) ?>, path))) {
						this.#deleteFolder(path).catch(error => this.#showError(error));
					}
					break;
			}
		}

		// Selection bar.

		#updateSelection(count) {
			const bar = document.getElementById('hoststree-selection');

			bar.hidden = count == 0;
			bar.querySelector('.hoststree-selection-count').textContent = count == 1
				? <?= json_encode(_('1 host selected')) ?>
				: sprintf(<?= json_encode(_('%1$s hosts selected')) ?>, count);
		}

		// Dialogs.

		/**
		 * Dialog with a form; submit() resolves to close it, or rejects with {title, messages} shown in the dialog.
		 *
		 * @param {string}      title
		 * @param {HTMLElement} form
		 * @param {string}      submit_label
		 * @param {Function}    submit        async (overlay) => void
		 */
		#openDialog(title, form, submit_label, submit) {
			const trigger_element = document.activeElement;

			// 8.0: overlayDialogue(properties, {trigger_element}); 7.0: overlayDialogue(properties, trigger_element),
			// where properties.element wins. Pass both.
			const overlay = overlayDialogue({
				element: trigger_element,
				title,
				class: 'modal-popup modal-popup-small hoststree-dialog',
				content: form,
				buttons: [
					{
						title: submit_label,
						class: '',
						keepOpen: true,
						isSubmit: true,
						action: () => {
							overlay.$dialogue[0].querySelectorAll('.msg-bad').forEach(box => box.remove());
							overlay.setLoading();

							submit(overlay)
								.then(() => overlayDialogueDestroy(overlay.dialogueid))
								.catch(({title: error_title, messages = []}) => {
									overlay.unsetLoading();
									form.before(makeMessageBox('bad', messages, error_title)[0]);
								});
						}
					},
					{
						title: <?= json_encode(_('Cancel')) ?>,
						class: 'btn-alt',
						cancel: true,
						action: () => {}
					}
				]
			}, {trigger_element});

			form.addEventListener('submit', e => e.preventDefault());
			form.querySelector('input[type="text"]')?.focus();
			form.querySelector('input[type="text"]')?.select();

			return overlay;
		}

		/**
		 * Form grid row: label + field.
		 */
		static #formRow(label_text, field, field_id = null) {
			const label = document.createElement('label');
			label.textContent = label_text;

			if (field_id !== null) {
				label.htmlFor = field_id;
			}

			const div = document.createElement('div');
			div.classList.add('form-field');
			div.append(...[field].flat());

			return [label, div];
		}

		static #textBox(id, value = '', list = null) {
			const input = document.createElement('input');
			input.type = 'text';
			input.id = id;
			input.value = value;
			input.maxLength = 255;
			input.autocomplete = 'off';
			input.style.width = '100%';

			if (list !== null) {
				const datalist = document.createElement('datalist');
				datalist.id = `${id}-list`;

				for (const path of list) {
					const option = document.createElement('option');
					option.value = path;
					datalist.appendChild(option);
				}

				input.setAttribute('list', datalist.id);

				return [input, datalist];
			}

			return [input];
		}

		static #form(...rows) {
			const form = document.createElement('form');
			const grid = document.createElement('div');
			grid.classList.add('form-grid');
			grid.append(...rows.flat());
			form.appendChild(grid);

			return form;
		}

		static #hint(text) {
			const span = document.createElement('span');
			span.classList.add('grey', 'hoststree-dialog-hint');
			span.textContent = text;

			return span;
		}

		/**
		 * Folder name typed by the user, or throws {title, messages}.
		 */
		static #validateName(name, title) {
			name = name.trim();

			if (name === '') {
				throw {title, messages: [<?= json_encode(_('Enter a folder name.')) ?>]};
			}

			if (name.includes(CHostsTree.SEPARATOR)) {
				throw {title, messages: [sprintf(<?= json_encode(_('The folder name cannot contain "%1$s".')) ?>,
					CHostsTree.SEPARATOR
				)]};
			}

			return name;
		}

		/**
		 * Normalized path typed by the user ("" = top level), or throws {title, messages}.
		 */
		static #normalizePath(value) {
			return value.split(CHostsTree.SEPARATOR).map(segment => segment.trim()).filter(segment => segment !== '')
				.join(CHostsTree.SEPARATOR);
		}

		static #checkLength(path, title) {
			if (path.length > 255) {
				throw {title, messages: [<?= json_encode(_('The folder path is too long (at most 255 characters).')) ?>]};
			}
		}

		static #join(parent, name) {
			return parent === '' ? name : parent + CHostsTree.SEPARATOR + name;
		}

		#openCreateDialog(parent) {
			const title = parent === ''
				? <?= json_encode(_('New folder')) ?>
				: sprintf(<?= json_encode(_('New subfolder of "%1$s"')) ?>, parent);
			const [input] = view.constructor.#textBox('hoststree-folder-name');
			const form = view.constructor.#form(
				view.constructor.#formRow(<?= json_encode(_('Name')) ?>, [input,
					view.constructor.#hint(sprintf(
						<?= json_encode(_('Use "%1$s" to create nested folders, e.g. Genova/LAN/Server. New folders stay visible only to you until hosts are moved into them.')) ?>,
						CHostsTree.SEPARATOR
					))
				], input.id)
			);

			this.#openDialog(title, form, <?= json_encode(_('Create')) ?>, async () => {
				const error_title = <?= json_encode(_('Cannot create folder')) ?>;
				const name = view.constructor.#normalizePath(input.value);

				if (name === '') {
					throw {title: error_title, messages: [<?= json_encode(_('Enter a folder name.')) ?>]};
				}

				const path = view.constructor.#join(parent, name);

				view.constructor.#checkLength(path, error_title);

				if (this.#tree.hasFolder(path)) {
					throw {title: error_title, messages: [sprintf(<?= json_encode(_('Folder "%1$s" already exists.')) ?>, path)]};
				}

				await this.#createFolder(path);
			});
		}

		#openRenameDialog(path) {
			const segments = path.split(CHostsTree.SEPARATOR);
			const old_name = segments.pop();
			const parent = segments.join(CHostsTree.SEPARATOR);
			const count = this.#tree.getFolderHostCount(path);
			const [input] = view.constructor.#textBox('hoststree-folder-name', old_name);
			const form = view.constructor.#form(
				view.constructor.#formRow(<?= json_encode(_('Name')) ?>, [input,
					view.constructor.#hint(count > 0
						? sprintf(<?= json_encode(_('The tag of %1$s hosts will be updated.')) ?>, count)
						: <?= json_encode(_('The folder has no hosts.')) ?>
					)
				], input.id)
			);

			this.#openDialog(sprintf(<?= json_encode(_('Rename folder "%1$s"')) ?>, path), form,
				<?= json_encode(_('Rename')) ?>, async () => {
					const error_title = <?= json_encode(_('Cannot rename folder')) ?>;
					const target = view.constructor.#join(parent, view.constructor.#validateName(input.value, error_title));

					view.constructor.#checkLength(target, error_title);

					if (target === path) {
						return;
					}

					if (this.#tree.hasFolder(target) && !confirm(sprintf(
							<?= json_encode(_('Folder "%1$s" already exists. Merge "%2$s" into it?')) ?>, target, path))) {
						throw {title: error_title, messages: [sprintf(<?= json_encode(_('Folder "%1$s" already exists.')) ?>, target)]};
					}

					await this.#moveFolder(path, target);
				}
			);
		}

		#openMoveFolderDialog(path) {
			const name = path.split(CHostsTree.SEPARATOR).pop();
			const parents = this.#tree.getFolderPaths()
				.filter(folder => folder !== path && !folder.startsWith(path + CHostsTree.SEPARATOR));
			const [input, datalist] = view.constructor.#textBox('hoststree-move-parent',
				path.split(CHostsTree.SEPARATOR).slice(0, -1).join(CHostsTree.SEPARATOR), parents
			);
			const result = view.constructor.#hint('');
			const update_result = () => {
				result.textContent = sprintf(<?= json_encode(_('New path: %1$s')) ?>,
					view.constructor.#join(view.constructor.#normalizePath(input.value), name)
				);
			};

			input.addEventListener('input', update_result);
			update_result();

			const form = view.constructor.#form(
				view.constructor.#formRow(<?= json_encode(_('Parent folder')) ?>, [input, datalist,
					view.constructor.#hint(<?= json_encode(_('Leave empty to move the folder to the top level.')) ?>),
					result
				], input.id)
			);

			this.#openDialog(sprintf(<?= json_encode(_('Move folder "%1$s"')) ?>, path), form,
				<?= json_encode(_('Move')) ?>, async () => {
					const error_title = <?= json_encode(_('Cannot move folder')) ?>;
					const parent = view.constructor.#normalizePath(input.value);
					const target = view.constructor.#join(parent, name);

					view.constructor.#checkLength(target, error_title);

					if (parent === path || parent.startsWith(path + CHostsTree.SEPARATOR)) {
						throw {title: error_title, messages: [
							<?= json_encode(_('A folder cannot be moved into itself or into one of its sub-folders.')) ?>
						]};
					}

					if (target === path) {
						return;
					}

					await this.#moveFolder(path, target);
				}
			);
		}

		#openMoveHostsDialog() {
			const hosts = this.#tree.getSelection();

			if (hosts.length == 0) {
				return;
			}

			const names = [...new Set(hosts.map(host => host.host_name))].sort((a, b) => a.localeCompare(b));
			const list = document.createElement('div');
			list.classList.add('hoststree-dialog-hosts');
			list.textContent = names.length > 10
				? sprintf(<?= json_encode(_('%1$s and %2$s more')) ?>, names.slice(0, 10).join(', '), names.length - 10)
				: names.join(', ');

			const radio = (value, label_text, checked) => {
				const item = document.createElement('li');
				const input = document.createElement('input');
				input.type = 'radio';
				input.name = 'hoststree_move_destination';
				input.id = `hoststree-move-destination-${value}`;
				input.value = value;
				input.checked = checked;

				const label = document.createElement('label');
				label.htmlFor = input.id;
				label.textContent = label_text;
				item.append(input, label);

				return item;
			};

			const destination = document.createElement('ul');
			destination.classList.add('radio-list-control');
			destination.append(
				radio('folder', <?= json_encode(_('Folder')) ?>, true),
				radio('unclassified', <?= json_encode(_('Unclassified')) ?>, false)
			);

			const [input, datalist] = view.constructor.#textBox('hoststree-move-target', '', this.#tree.getFolderPaths());
			const unclassified_hint = view.constructor.#hint(sprintf(
				<?= json_encode(_('Removes the "%1$s" tag of the hosts.')) ?>, this.#tag
			));
			const folder_hint = view.constructor.#hint(
				<?= json_encode(_('Pick a folder or type a new path, e.g. Milano/LAN/Server.')) ?>
			);

			const update = () => {
				const to_folder = destination.querySelector('input:checked').value === 'folder';

				input.disabled = !to_folder;
				folder_hint.hidden = !to_folder;
				unclassified_hint.hidden = to_folder;
			};

			destination.addEventListener('change', update);
			update();

			const form = view.constructor.#form(
				view.constructor.#formRow(<?= json_encode(_('Hosts')) ?>, list),
				view.constructor.#formRow(<?= json_encode(_('Move to')) ?>, destination),
				view.constructor.#formRow(<?= json_encode(_('Folder')) ?>, [input, datalist, folder_hint, unclassified_hint],
					input.id
				)
			);

			this.#openDialog(hosts.length == 1
				? sprintf(<?= json_encode(_('Move host "%1$s"')) ?>, hosts[0].host_name)
				: sprintf(<?= json_encode(_('Move %1$s hosts')) ?>, hosts.length),
				form, <?= json_encode(_('Move')) ?>, async () => {
					const error_title = <?= json_encode(_('Cannot move hosts')) ?>;
					let target = CHostsTree.UNCLASSIFIED_PATH;

					if (destination.querySelector('input:checked').value === 'folder') {
						target = view.constructor.#normalizePath(input.value);

						if (target === '') {
							throw {title: error_title, messages: [<?= json_encode(_('Enter a folder.')) ?>]};
						}

						view.constructor.#checkLength(target, error_title);
					}

					const moves = hosts.filter(host => host.source !== target);

					if (moves.length == 0) {
						throw {title: error_title, messages: [sprintf(
							<?= json_encode(_('The selected hosts are already in folder "%1$s".')) ?>,
							target === CHostsTree.UNCLASSIFIED_PATH ? <?= json_encode(_('Unclassified')) ?> : target
						)]};
					}

					await this.#moveHosts(moves, target);
				}
			);
		}

		// Filter.

		#initFilter() {
			const form = document.querySelector('#hoststree-filter form');
			const search = document.getElementById('hoststree-filter-search');

			search.addEventListener('input', () => {
				clearTimeout(this.#filter_timeout);
				this.#filter_timeout = setTimeout(() => this.#applyFilter(), 250);
			});

			search.addEventListener('keydown', e => {
				if (e.key === 'Escape' && search.value !== '') {
					e.stopPropagation();
					search.value = '';
					this.#applyFilter();
				}
			});

			// Apply and Enter filter the loaded tree right away instead of reloading the page.
			form.addEventListener('submit', e => {
				e.preventDefault();
				clearTimeout(this.#filter_timeout);
				this.#applyFilter();
			});

			form.addEventListener('change', e => {
				if (e.target !== search) {
					this.#applyFilter();
				}
			});

			// z-select fires "change" on itself, outside the native form events of some versions.
			document.getElementById('hoststree-filter-severity').addEventListener('change', () => this.#applyFilter());

			document.querySelector('.js-hoststree-filter-reset').addEventListener('click', () => {
				search.value = '';
				document.getElementById('hoststree-filter-severity').value = String(CHostsTree.FILTER_DEFAULTS.severity);

				for (const name of ['filter_status', 'filter_maintenance']) {
					form.querySelector(`input[name="${name}"][value="-1"]`).checked = true;
				}

				document.getElementById('hoststree-filter-acknowledgement').checked = false;

				this.#applyFilter();
				search.focus();
			});

			// Remember whether the filter tab is open (CFilter uses jQuery UI tabs).
			jQuery('#hoststree-filter').on('tabsactivate', (e, ui) => {
				this.#filter_active = ui.newPanel.length ? 1 : 0;
				this.#scheduleFilterSave(this.#tree.getFilter());
			});
		}

		#readFilter() {
			const form = document.querySelector('#hoststree-filter form');

			return {
				search: document.getElementById('hoststree-filter-search').value.trim(),
				severity: Number(document.getElementById('hoststree-filter-severity').value),
				status: Number(form.querySelector('input[name="filter_status"]:checked').value),
				maintenance: Number(form.querySelector('input[name="filter_maintenance"]:checked').value),
				acknowledgement: document.getElementById('hoststree-filter-acknowledgement').checked ? 1 : 0
			};
		}

		#applyFilter() {
			const filter = this.#readFilter();

			if (JSON.stringify(filter) === JSON.stringify(this.#tree.getFilter())) {
				return;
			}

			this.#tree.setFilter(filter);
			this.#scheduleFilterSave(filter);
		}

		#scheduleFilterSave(filter) {
			clearTimeout(this.#filter_save_timeout);
			this.#filter_save_timeout = setTimeout(() => this.#saveFilter(filter), 500);
		}

		#saveFilter(filter) {
			const action = 'hoststree.filter.update';
			const body = new URLSearchParams({
				[CSRF_TOKEN_NAME]: this.#csrf_tokens[action],
				filter_search: filter.search,
				filter_severity: filter.severity,
				filter_status: filter.status,
				filter_maintenance: filter.maintenance,
				filter_acknowledgement: filter.acknowledgement,
				filter_active: this.#filter_active
			});

			this.#post(action, body).catch(error => this.#showError(error));
		}

		#updateFilterSummary({shown, total, filtering}) {
			const summary = document.getElementById('hoststree-filter-summary');

			summary.textContent = filtering
				? sprintf(<?= json_encode(_('%1$s of %2$s hosts')) ?>, shown, total)
				: sprintf(<?= json_encode(_('%1$s hosts')) ?>, total);
			summary.classList.toggle('is-filtered', filtering);
		}

		#openSettings(trigger_element) {
			PopUp('hoststree.settings.edit', {}, {
				dialogueid: 'hoststree-settings',
				dialogue_class: 'modal-popup-generic',
				trigger_element
			});
		}

		#scheduleStateSave(expanded) {
			clearTimeout(this.#save_timeout);
			this.#save_timeout = setTimeout(() => this.#saveState(expanded), 400);
		}

		#saveState(expanded) {
			const action = 'hoststree.state.update';
			const body = new URLSearchParams();

			body.append(CSRF_TOKEN_NAME, this.#csrf_tokens[action]);
			expanded.forEach(path => body.append('expanded[]', path));

			this.#post(action, body).catch(error => this.#showError(error));
		}

		/**
		 * POST to a module action and return the decoded JSON; rejects with {title, messages}.
		 */
		#post(action, body) {
			const url = new Curl('zabbix.php');
			url.setArgument('action', action);

			return this.#request(url.getUrl(), {method: 'POST', body});
		}

		async #request(url, options = {}) {
			let response;

			try {
				response = await fetch(url, options);
			}
			catch (exception) {
				if (options.signal?.aborted) {
					throw exception;
				}

				throw {
					title: <?= json_encode(_('Cannot connect to the Zabbix frontend.')) ?>,
					messages: [String(exception)]
				};
			}

			let data;

			try {
				data = await response.json();
			}
			catch (exception) {
				throw {
					title: <?= json_encode(_('Unexpected server error.')) ?>,
					messages: [`HTTP ${response.status} ${response.statusText}`.trim()]
				};
			}

			if ('error' in data) {
				throw data.error;
			}

			return data;
		}

		#showSuccess({title, messages = [], warning = false}) {
			clearMessages();
			addMessage(makeMessageBox(warning ? 'warning' : 'good', messages, title));
		}

		#showError({title, messages = []}) {
			clearMessages();
			addMessage(makeMessageBox('bad', messages, title));
		}
	};
</script>
