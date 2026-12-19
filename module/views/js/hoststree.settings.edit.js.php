<?php declare(strict_types = 0);

/**
 * @var CView $this
 */
?>

(() => {
	const overlay = overlays_stack.getById('hoststree-settings');
	const form = overlay.$dialogue.$body[0].querySelector('form');

	const submit = () => {
		overlay.setLoading();

		for (const message of overlay.$dialogue.$body[0].querySelectorAll('.msg-bad')) {
			message.remove();
		}

		const url = new Curl('zabbix.php');
		url.setArgument('action', 'hoststree.settings.update');

		fetch(url.getUrl(), {method: 'POST', body: new URLSearchParams(new FormData(form))})
			.then(response => response.json())
			.then(response => {
				if ('error' in response) {
					throw {error: response.error};
				}

				overlayDialogueDestroy(overlay.dialogueid);
				postMessageOk(response.success.title);
				location.reload();
			})
			.catch(exception => {
				const {title, messages = []} = exception.error ?? {
					title: <?= json_encode(_('Unexpected server error.')) ?>,
					messages: []
				};

				form.parentNode.insertBefore(makeMessageBox('bad', messages, title)[0], form);
			})
			.finally(() => overlay.unsetLoading());
	};

	// Enter in the form is turned into a click on the submit button by the overlay itself.
	overlay.$dialogue.$footer[0].querySelector('.js-submit').addEventListener('click', submit);
})();
