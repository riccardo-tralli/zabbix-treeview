<?php declare(strict_types = 0);

namespace Modules\HostsTree\Actions;

use API,
	RuntimeException;
use Modules\HostsTree\Includes\TagMover,
	Modules\HostsTree\Includes\TreeBuilder,
	Modules\HostsTree\Includes\TreeState;

/**
 * Moves one or more hosts to another folder by rewriting their folder tag (drag & drop, "Move to…").
 *
 * POST: hosts[i][hostid], hosts[i][source] (folder each host is moved from), target (folder they are moved to),
 *       _csrf_token. TreeBuilder::UNCLASSIFIED_PATH ("/") stands for the "Unclassified" folder.
 *
 * Hosts that cannot be moved (no write permission, changed by someone else, discovered tag) are skipped and
 * reported; the others are updated with one host.update call.
 */
class HostsTreeHostMove extends HostsTreeEditBase {

	/**
	 * Most hosts moved by one request.
	 */
	public const MAX_HOSTS = 1000;

	/**
	 * Validated moves: [['hostid' => string, 'source' => string], ...].
	 */
	private array $moves = [];

	protected function checkInput(): bool {
		$ret = $this->validateInput([
			'hosts' => 'required|array',
			'target' => 'required|string'
		]);

		if ($ret) {
			$ret = TreeState::isValidPath($this->getInput('target'));
		}

		if ($ret) {
			$hosts = $this->getInput('hosts');
			$ret = count($hosts) <= self::MAX_HOSTS;

			foreach ($ret ? $hosts : [] as $host) {
				if (!is_array($host) || !is_string($host['hostid'] ?? null) || !ctype_digit($host['hostid'])
						|| strlen($host['hostid']) > 20 || bccomp($host['hostid'], ZBX_DB_MAX_ID) > 0
						|| !TreeState::isValidPath($host['source'] ?? null)) {
					$ret = false;
					break;
				}

				$this->moves[] = ['hostid' => $host['hostid'], 'source' => $host['source']];
			}
		}

		if (!$ret) {
			get_and_clear_messages();

			$this->setError(_('Cannot move hosts'), [_('Invalid host or folder.')]);
		}

		return $ret;
	}

	protected function doAction(): void {
		$tag_name = $this->getTagName();
		$target = $this->getInput('target');
		$target_label = self::folderLabel($target);

		$hostids = array_values(array_unique(array_column($this->moves, 'hostid')));

		$hosts = API::Host()->get([
			'output' => ['hostid', 'name'],
			'selectTags' => ['tag', 'value', 'automatic'],
			'hostids' => $hostids,
			'editable' => true,
			'preservekeys' => true
		]);

		$errors = [];
		$readonly = array_diff($hostids, array_keys($hosts));

		if ($readonly) {
			$readable = API::Host()->get(['output' => ['name'], 'hostids' => $readonly, 'preservekeys' => true]);

			foreach ($readable as $host) {
				$errors[] = _s('You do not have permission to change host "%1$s".', $host['name']);
			}

			if (count($readable) < count($readonly)) {
				$errors[] = _('No permissions to referred object or it does not exist!');
			}
		}

		// Apply the moves host by host; a host dragged from two folders gets both moves.
		$new_tags = [];

		foreach ($this->moves as $move) {
			if (!array_key_exists($move['hostid'], $hosts)) {
				continue;
			}

			$host = &$hosts[$move['hostid']];

			try {
				$tags = TagMover::move($host['tags'], $tag_name, $move['source'], $target);

				// Keep the automatic tags in the working copy, a later move of the same host checks them too.
				$host['tags'] = array_merge($tags, array_filter($host['tags'],
					static fn(array $tag): bool => ($tag['automatic'] ?? ZBX_TAG_MANUAL) != ZBX_TAG_MANUAL
				));
				$new_tags[$host['hostid']] = $tags;
			}
			catch (RuntimeException $e) {
				$errors[] = self::moveError($e->getCode(), $host['name'], $tag_name, $move['source'], $target_label);
			}

			unset($host);
		}

		$error_title = count($hostids) == 1 && $hosts
			? _s('Cannot move host "%1$s"', reset($hosts)['name'])
			: _('Cannot move hosts');

		if (!$new_tags) {
			$this->setError($error_title, $errors);

			return;
		}

		$update_errors = self::updateHostTags($new_tags);

		if ($update_errors) {
			$this->setError($error_title, $update_errors);

			return;
		}

		// An empty folder created by the user (and its parents) exists for real now.
		if ($target !== TreeBuilder::UNCLASSIFIED_PATH) {
			$folders = TreeState::getFolders();
			$remaining = TreeState::removeAncestorPaths($folders, $target);

			if ($remaining != $folders) {
				TreeState::setFolders($remaining);
			}
		}

		$this->setSuccess(count($new_tags) == 1
			? _s('Host "%1$s" moved to "%2$s".', $hosts[array_key_first($new_tags)]['name'], $target_label)
			: _s('%1$s hosts moved to "%2$s".', count($new_tags), $target_label),
			$errors, (bool) $errors
		);
	}

	private static function moveError(int $code, string $host_name, string $tag_name, string $source,
			string $target_label): string {
		switch ($code) {
			case TagMover::ERROR_SAME_FOLDER:
				return _s('Host "%1$s" is already in folder "%2$s".', $host_name, $target_label);

			case TagMover::ERROR_AUTOMATIC_TAG:
				return _s('The tag "%1$s" of host "%2$s" was created by host discovery and cannot be changed.',
					$tag_name, $host_name
				);

			default:
				return _s('Host "%1$s" is no longer in folder "%2$s": it was changed by someone else. The tree has been refreshed, please try again.',
					$host_name, self::folderLabel($source)
				);
		}
	}
}
