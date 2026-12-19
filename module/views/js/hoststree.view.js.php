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

		init({tree, hosts, expanded, csrf_tokens}) {
			this.#csrf_tokens = csrf_tokens;

			const container = document.getElementById('hoststree');

			this.#tree = new CHostsTree(container, {tree, hosts, expanded});

			container.addEventListener(CHostsTree.EVENT_TOGGLE, e => this.#scheduleStateSave(e.detail.expanded));

			document.querySelector('.js-hoststree-expand-all')
				.addEventListener('click', () => this.#tree.expandAll());
			document.querySelector('.js-hoststree-collapse-all')
				.addEventListener('click', () => this.#tree.collapseAll());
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
		async #post(action, body) {
			const url = new Curl('zabbix.php');
			url.setArgument('action', action);

			let response;

			try {
				response = await fetch(url.getUrl(), {method: 'POST', body});
			}
			catch (exception) {
				throw {title: <?= json_encode(_('Unexpected server error.')) ?>, messages: [String(exception)]};
			}

			let data;

			try {
				data = await response.json();
			}
			catch (exception) {
				throw {
					title: <?= json_encode(_('Unexpected server error.')) ?>,
					messages: [`HTTP ${response.status} ${response.statusText}`]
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
