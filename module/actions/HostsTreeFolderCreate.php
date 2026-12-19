<?php declare(strict_types = 0);

namespace Modules\HostsTree\Actions;

use Modules\HostsTree\Includes\TreeBuilder,
	Modules\HostsTree\Includes\TreeState;

/**
 * Creates an empty folder. A folder exists only while hosts have a tag with its path, so a new folder is kept in
 * the user profile (visible to this user only) until hosts are moved into it.
 *
 * POST: path (normalized folder path), _csrf_token.
 */
class HostsTreeFolderCreate extends HostsTreeEditBase {

	protected function checkInput(): bool {
		$ret = $this->validateInput(['path' => 'required|string']);

		if ($ret) {
			$path = $this->getInput('path');
			$ret = TreeState::isValidPath($path) && $path !== TreeBuilder::UNCLASSIFIED_PATH;
		}

		if (!$ret) {
			get_and_clear_messages();

			$this->setError(_('Cannot create folder'), [_('Invalid folder name.')]);
		}

		return $ret;
	}

	protected function doAction(): void {
		$path = $this->getInput('path');
		$folders = TreeState::getFolders();

		if (self::folderExists($this->getTagName(), $path)) {
			$this->setError(_('Cannot create folder'), [_s('Folder "%1$s" already exists.', $path)]);

			return;
		}

		if (count($folders) >= TreeState::MAX_FOLDERS) {
			$this->setError(_('Cannot create folder'), [
				_s('Too many empty folders (%1$s): move hosts into them or delete some first.', TreeState::MAX_FOLDERS)
			]);

			return;
		}

		// A new sub-folder replaces an empty parent: the parent is shown as long as the sub-folder exists.
		$folders = TreeState::removeAncestorPaths($folders, $path);
		$folders[] = $path;
		TreeState::setFolders($folders);

		$this->setSuccess(_s('Folder "%1$s" created.', $path), [
			_('Move hosts into it to keep it: until then it is visible only to you.')
		]);
	}
}
