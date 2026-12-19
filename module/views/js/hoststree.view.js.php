<?php declare(strict_types = 0);

/**
 * @var CView $this
 */
?>

<script>
	const view = new class {

		/** @type {CHostsTree} */
		#tree = null;

		#csrf_tokens = {};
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

		init({tree, hosts, expanded, filter, severities, editable, show_suppressed, refresh_interval, csrf_tokens}) {
			this.#csrf_tokens = csrf_tokens;
			this.#refresh_interval = refresh_interval * 1000;

			const container = document.getElementById('hoststree');

			container.addEventListener(CHostsTree.EVENT_RENDER, e => this.#updateFilterSummary(e.detail));
			container.addEventListener(CHostsTree.EVENT_TOGGLE, e => this.#scheduleStateSave(e.detail.expanded));

			// Re-rendering during a drag would remove the dragged element: pause refreshing until the drop.
			container.addEventListener(CHostsTree.EVENT_DRAG_START, () => this.#stopRefresh());
			container.addEventListener(CHostsTree.EVENT_DRAG_END, () => this.#scheduleRefresh());
			container.addEventListener(CHostsTree.EVENT_MOVE, e => this.#moveHost(e.detail));

			this.#tree = new CHostsTree(container, {tree, hosts, expanded, severities, filter, editable, show_suppressed});

			this.#initFilter();

			document.querySelector('.js-hoststree-expand-all')
				.addEventListener('click', () => this.#tree.expandAll());
			document.querySelector('.js-hoststree-collapse-all')
				.addEventListener('click', () => this.#tree.collapseAll());
			document.querySelector('.js-hoststree-settings')
				?.addEventListener('click', e => this.#openSettings(e.currentTarget));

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
		 * Reload hosts and problems (one host.get + one problem.get on the server) and re-render.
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

		/**
		 * Move a host to another folder (hoststree.host.move → host.update of the folder tag), then refresh.
		 */
		async #moveHost({hostid, source, target}) {
			const action = 'hoststree.host.move';
			const body = new URLSearchParams({
				[CSRF_TOKEN_NAME]: this.#csrf_tokens[action],
				hostid,
				source,
				target
			});

			this.#tree.setMoving(hostid, true);

			try {
				const response = await this.#post(action, body);

				clearMessages();
				addMessage(makeMessageBox('good', [], response.success.title));
			}
			catch (error) {
				this.#showError({
					title: error.title || <?= json_encode(_('Cannot move host')) ?>,
					messages: error.messages || []
				});
			}
			finally {
				this.#tree.setMoving(hostid, false);
			}

			// Show the result (or the current state after a conflict) right away.
			await this.refresh();
		}

		#initFilter() {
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
				else if (e.key === 'Enter') {
					e.preventDefault();
					clearTimeout(this.#filter_timeout);
					this.#applyFilter();
				}
			});

			for (const id of ['hoststree-filter-severity', 'hoststree-filter-status', 'hoststree-filter-maintenance']) {
				document.getElementById(id).addEventListener('change', () => this.#applyFilter());
			}

			document.querySelector('.js-hoststree-filter-reset').addEventListener('click', () => {
				search.value = '';

				for (const id of ['hoststree-filter-severity', 'hoststree-filter-status',
						'hoststree-filter-maintenance']) {
					document.getElementById(id).value = '-1';
				}

				this.#applyFilter();
				search.focus();
			});
		}

		#readFilter() {
			return {
				search: document.getElementById('hoststree-filter-search').value.trim(),
				severity: Number(document.getElementById('hoststree-filter-severity').value),
				status: Number(document.getElementById('hoststree-filter-status').value),
				maintenance: Number(document.getElementById('hoststree-filter-maintenance').value)
			};
		}

		#applyFilter() {
			const filter = this.#readFilter();

			if (JSON.stringify(filter) === JSON.stringify(this.#tree.getFilter())) {
				return;
			}

			this.#tree.setFilter(filter);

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
				filter_maintenance: filter.maintenance
			});

			this.#post(action, body).catch(error => this.#showError(error));
		}

		#updateFilterSummary({shown, total, filtering}) {
			const summary = document.getElementById('hoststree-filter-summary');
			const reset = document.querySelector('.js-hoststree-filter-reset');

			summary.textContent = filtering
				? sprintf(<?= json_encode(_('%1$s of %2$s hosts')) ?>, shown, total)
				: sprintf(<?= json_encode(_('%1$s hosts')) ?>, total);
			summary.classList.toggle('is-filtered', filtering);
			reset.disabled = !filtering;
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

		#showError({title, messages = []}) {
			clearMessages();
			addMessage(makeMessageBox('bad', messages, title));
		}
	};
</script>
