<?php declare(strict_types = 0);

namespace Modules\HostsTree\Actions;

use RuntimeException;
use Modules\HostsTree\Includes\TagMover,
	Modules\HostsTree\Includes\TreeBuilder,
	Modules\HostsTree\Includes\TreeState;

/**
 * Renames a folder or moves it into another folder: every host tag inside the folder gets the new prefix.
 *
 * POST: source (folder path), target (new folder path), _csrf_token. "Unclassified" cannot be used.
 *
 * The folder is changed as a whole or not at all: if the user cannot change every host in it, or a tag inside it
 * was created by host discovery, nothing is updated.
 */
class HostsTreeFolderMove extends HostsTreeEditBase {

	protected function checkInput(): bool {
		$ret = $this->validateInput([
			'source' => 'required|string',
			'target' => 'required|string'
		]);

		if ($ret) {
			foreach (['source', 'target'] as $field) {
				$path = $this->getInput($field);

				if (!TreeState::isValidPath($path) || $path === TreeBuilder::UNCLASSIFIED_PATH) {
					$ret = false;
				}
			}
		}

		if (!$ret) {
			get_and_clear_messages();

			$this->setError(_('Cannot move folder'), [_('Invalid folder.')]);
		}

		return $ret;
	}

	protected function doAction(): void {
		$tag_name = $this->getTagName();
		$source = $this->getInput('source');
		$target = $this->getInput('target');

		$is_rename = self::parentPath($source) === self::parentPath($target);
		$error_title = $is_rename
			? _s('Cannot rename folder "%1$s"', $source)
			: _s('Cannot move folder "%1$s"', $source);

		if ($source === $target) {
			$this->setError($error_title, [_s('Folder "%1$s" is already there.', $source)]);

			return;
		}

		if (TagMover::isInside($target, $source)) {
			$this->setError($error_title, [_('A folder cannot be moved into itself or into one of its sub-folders.')]);

			return;
		}

		$hosts = self::getFolderHosts($tag_name, $source, false);
		$folders = TreeState::getFolders();
		$moved_folders = TreeState::movePaths($folders, $source, $target);
		$has_empty_folders = $moved_folders != $folders;

		if (!$hosts && !$has_empty_folders) {
			$this->setError($error_title, [
				_s('Folder "%1$s" no longer exists: it was changed by someone else. The tree has been refreshed, please try again.',
					$source
				)
			]);

			return;
		}

		if ($hosts) {
			$editable = self::getFolderHosts($tag_name, $source, true);
			$readonly = array_diff_key($hosts, $editable);

			if ($readonly) {
				$this->setError($error_title, [
					_s('You do not have permission to change these hosts in the folder: %1$s.',
						self::nameList(array_column($readonly, 'name'))
					)
				]);

				return;
			}

			$new_tags = [];
			$discovered = [];

			foreach ($editable as $hostid => $host) {
				try {
					$new_tags[$hostid] = TagMover::moveFolder($host['tags'], $tag_name, $source, $target);
				}
				catch (RuntimeException $e) {
					if ($e->getCode() == TagMover::ERROR_AUTOMATIC_TAG) {
						$discovered[] = $host['name'];
					}
				}
			}

			if ($discovered) {
				$this->setError($error_title, [
					_s('The tag "%1$s" of these hosts was created by host discovery and cannot be changed: %2$s.',
						$tag_name, self::nameList($discovered)
					)
				]);

				return;
			}

			$errors = self::updateHostTags($new_tags);

			if ($errors) {
				$this->setError($error_title, $errors);

				return;
			}
		}

		// Empty folders inside the moved folder move with it; the new location exists for real once hosts are in it.
		if ($hosts) {
			$moved_folders = TreeState::removeAncestorPaths($moved_folders, $target);
		}

		if ($moved_folders != $folders) {
			TreeState::setFolders($moved_folders);
		}

		$host_count = count($hosts);

		$this->setSuccess($is_rename
			? _s('Folder "%1$s" renamed to "%2$s".', $source, $target)
			: _s('Folder "%1$s" moved to "%2$s".', $source, $target),
			$host_count > 0 ? [_n('%1$s host updated.', '%1$s hosts updated.', $host_count)] : []
		);
	}

	private static function parentPath(string $path): string {
		$position = strrpos($path, TreeBuilder::SEPARATOR);

		return $position === false ? '' : substr($path, 0, $position);
	}
}
