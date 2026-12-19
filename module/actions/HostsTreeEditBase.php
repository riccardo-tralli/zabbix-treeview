<?php declare(strict_types = 0);

namespace Modules\HostsTree\Actions;

use API,
	APP,
	CController,
	CControllerResponseData,
	CMessageHelper,
	CRoleHelper;
use Modules\HostsTree\Includes\TagMover,
	Modules\HostsTree\Includes\TreeBuilder,
	Modules\HostsTree\Includes\TreeState;

/**
 * Common code of the actions that change folders (host and folder moves, empty folders).
 *
 * Only Admin and Super admin users with access to Data collection → Hosts get past checkPermissions(); write
 * permission on the hosts themselves is checked by each action, so that a clear message can be returned.
 *
 * JSON response: {success: {title, messages[], warning}} or {error: {title, messages[]}}; warning = done only in
 * part, messages say what was skipped.
 */
abstract class HostsTreeEditBase extends CController {

	/**
	 * Most host names listed in one message.
	 */
	protected const MAX_NAMES = 10;

	protected function checkPermissions(): bool {
		return $this->getUserType() >= USER_TYPE_ZABBIX_ADMIN
			&& $this->checkAccess(CRoleHelper::UI_CONFIGURATION_HOSTS);
	}

	protected function getTagName(): string {
		/** @var \Modules\HostsTree\Module $module */
		$module = APP::ModuleManager()->getActionModule();

		return $module->getTreeTag();
	}

	/**
	 * Hosts that have a folder tag equal to $folder or inside it, indexed by hostid.
	 *
	 * @param bool $editable  Only hosts the user may change.
	 */
	protected static function getFolderHosts(string $tag_name, string $folder, bool $editable): array {
		// The tag filter ("contains" the first segment) only narrows the query; the exact match is done below.
		$segments = explode(TreeBuilder::SEPARATOR, $folder);

		$hosts = API::Host()->get([
			'output' => ['hostid', 'name'],
			'selectTags' => ['tag', 'value', 'automatic'],
			'evaltype' => TAG_EVAL_TYPE_AND_OR,
			'tags' => [['tag' => $tag_name, 'value' => $segments[0], 'operator' => TAG_OPERATOR_LIKE]],
			'editable' => $editable,
			'preservekeys' => true
		]);

		return array_filter($hosts, static function (array $host) use ($tag_name, $folder): bool {
			foreach (TreeBuilder::getHostPaths($host['tags'], $tag_name) as $path) {
				if ($path === $folder || TagMover::isInside($path, $folder)) {
					return true;
				}
			}

			return false;
		});
	}

	/**
	 * Whether a folder exists: a host is placed in it or below it, or it is an empty folder of the user.
	 */
	protected static function folderExists(string $tag_name, string $folder): bool {
		foreach (TreeState::getFolders() as $path) {
			if ($path === $folder || TagMover::isInside($path, $folder)) {
				return true;
			}
		}

		return (bool) self::getFolderHosts($tag_name, $folder, false);
	}

	/**
	 * Update the manual tags of several hosts in one host.update call.
	 *
	 * @param array $tags_by_hostid  [hostid => tags]
	 *
	 * @return string[]  Error messages; empty on success.
	 */
	protected static function updateHostTags(array $tags_by_hostid): array {
		if (!$tags_by_hostid) {
			return [];
		}

		$hosts = [];

		foreach ($tags_by_hostid as $hostid => $tags) {
			$hosts[] = ['hostid' => (string) $hostid, 'tags' => $tags];
		}

		if (API::Host()->update($hosts) !== false) {
			return [];
		}

		$errors = array_filter(CMessageHelper::getMessages(),
			static fn(array $message): bool => $message['type'] === CMessageHelper::MESSAGE_TYPE_ERROR
		);
		get_and_clear_messages();

		return array_values(array_column($errors, 'message')) ?: [_('Unexpected server error.')];
	}

	/**
	 * "a", "b", "c" and 5 more.
	 */
	protected static function nameList(array $names): string {
		natcasesort($names);
		$names = array_values($names);

		$list = implode(', ', array_map(static fn(string $name): string => '"'.$name.'"',
			array_slice($names, 0, self::MAX_NAMES)
		));

		return count($names) > self::MAX_NAMES
			? _s('%1$s and %2$s more', $list, count($names) - self::MAX_NAMES)
			: $list;
	}

	protected static function folderLabel(string $path): string {
		return $path === TreeBuilder::UNCLASSIFIED_PATH ? _('Unclassified') : $path;
	}

	protected function setSuccess(string $title, array $messages = [], bool $warning = false): void {
		$this->setResponse(new CControllerResponseData(['main_block' => json_encode([
			'success' => ['title' => $title, 'messages' => array_values($messages), 'warning' => $warning]
		])]));
	}

	protected function setError(string $title, array $messages): void {
		$this->setResponse(new CControllerResponseData(['main_block' => json_encode([
			'error' => ['title' => $title, 'messages' => array_values($messages)]
		])]));
	}
}
