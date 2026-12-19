<?php declare(strict_types = 0);

namespace Modules\HostsTree\Actions;

use API,
	APP,
	CController,
	CControllerResponseData,
	CMessageHelper,
	CRoleHelper,
	RuntimeException;
use Modules\HostsTree\Includes\TagMover,
	Modules\HostsTree\Includes\TreeBuilder,
	Modules\HostsTree\Includes\TreeState;

/**
 * Moves a host to another folder by rewriting its folder tag with host.update (drag & drop).
 *
 * POST: hostid, source (folder path the host was dragged from), target (folder path it was dropped on),
 *       _csrf_token. TreeBuilder::UNCLASSIFIED_PATH ("/") stands for the "Unclassified" folder.
 *
 * JSON response: {success: {title}} or {error: {title, messages[]}}.
 */
class HostsTreeHostMove extends CController {

	private array $host = [];

	protected function checkInput(): bool {
		$ret = $this->validateInput([
			'hostid' => 'required|db hosts.hostid',
			'source' => 'required|string',
			'target' => 'required|string'
		]);

		if ($ret && (!TreeState::isValidPath($this->getInput('source'))
				|| !TreeState::isValidPath($this->getInput('target')))) {
			$ret = false;
		}

		if (!$ret) {
			get_and_clear_messages();

			$this->setResponse(self::errorResponse([_('Invalid host or folder.')]));
		}

		return $ret;
	}

	/**
	 * Only users who may edit hosts get past this point; write permission on the host itself is checked in
	 * doAction() so that a clear message can be returned.
	 */
	protected function checkPermissions(): bool {
		return $this->getUserType() >= USER_TYPE_ZABBIX_ADMIN
			&& $this->checkAccess(CRoleHelper::UI_CONFIGURATION_HOSTS);
	}

	protected function doAction(): void {
		/** @var \Modules\HostsTree\Module $module */
		$module = APP::ModuleManager()->getActionModule();
		$tag_name = $module->getTreeTag();

		$hostid = $this->getInput('hostid');
		$source = $this->getInput('source');
		$target = $this->getInput('target');

		$hosts = API::Host()->get([
			'output' => ['hostid', 'name'],
			'selectTags' => ['tag', 'value', 'automatic'],
			'hostids' => [$hostid],
			'editable' => true
		]);

		if (!$hosts) {
			$readable = API::Host()->get(['output' => ['name'], 'hostids' => [$hostid]]);

			$this->setResponse(self::errorResponse([$readable
				? _s('You do not have permission to change host "%1$s".', $readable[0]['name'])
				: _('No permissions to referred object or it does not exist!')
			]));

			return;
		}

		$host = $hosts[0];
		$target_label = self::folderLabel($target);

		try {
			$tags = TagMover::move($host['tags'], $tag_name, $source, $target);
		}
		catch (RuntimeException $e) {
			switch ($e->getCode()) {
				case TagMover::ERROR_SAME_FOLDER:
					$message = _s('Host "%1$s" is already in folder "%2$s".', $host['name'], $target_label);
					break;

				case TagMover::ERROR_AUTOMATIC_TAG:
					$message = _s('The tag "%1$s" of host "%2$s" was created by host discovery and cannot be changed.',
						$tag_name, $host['name']
					);
					break;

				default:
					$message = _s('Host "%1$s" is no longer in folder "%2$s": it was changed by someone else. The tree has been refreshed, please try again.',
						$host['name'], self::folderLabel($source)
					);
			}

			$this->setResponse(self::errorResponse([$message], $host['name']));

			return;
		}

		$result = API::Host()->update(['hostid' => $host['hostid'], 'tags' => $tags]);

		if ($result === false) {
			$errors = array_filter(CMessageHelper::getMessages(),
				static fn(array $message): bool => $message['type'] === CMessageHelper::MESSAGE_TYPE_ERROR
			);
			get_and_clear_messages();

			$this->setResponse(self::errorResponse(array_values(array_column($errors, 'message')) ?: [
				_('Unexpected server error.')
			], $host['name']));

			return;
		}

		$this->setResponse(new CControllerResponseData(['main_block' => json_encode([
			'success' => [
				'title' => _s('Host "%1$s" moved to "%2$s".', $host['name'], $target_label)
			]
		])]));
	}

	private static function folderLabel(string $path): string {
		return $path === TreeBuilder::UNCLASSIFIED_PATH ? _('Unclassified') : $path;
	}

	private static function errorResponse(array $messages, ?string $host_name = null): CControllerResponseData {
		return new CControllerResponseData(['main_block' => json_encode([
			'error' => [
				'title' => $host_name !== null
					? _s('Cannot move host "%1$s"', $host_name)
					: _('Cannot move host'),
				'messages' => $messages
			]
		])]);
	}
}
