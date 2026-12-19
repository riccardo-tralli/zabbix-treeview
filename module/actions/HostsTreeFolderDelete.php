<?php declare(strict_types = 0);

namespace Modules\HostsTree\Actions;

use Modules\HostsTree\Includes\TagMover,
	Modules\HostsTree\Includes\TreeBuilder,
	Modules\HostsTree\Includes\TreeState;

/**
 * Deletes an empty folder created by the user (and its empty sub-folders). Folders with hosts cannot be deleted:
 * move the hosts out first.
 *
 * POST: path, _csrf_token.
 */
class HostsTreeFolderDelete extends HostsTreeEditBase {

	protected function checkInput(): bool {
		$ret = $this->validateInput(['path' => 'required|string']);

		if ($ret) {
			$path = $this->getInput('path');
			$ret = TreeState::isValidPath($path) && $path !== TreeBuilder::UNCLASSIFIED_PATH;
		}

		if (!$ret) {
			get_and_clear_messages();

			$this->setError(_('Cannot delete folder'), [_('Invalid folder.')]);
		}

		return $ret;
	}

	protected function doAction(): void {
		$path = $this->getInput('path');
		$error_title = _s('Cannot delete folder "%1$s"', $path);

		if (self::getFolderHosts($this->getTagName(), $path, false)) {
			$this->setError($error_title, [_('The folder is not empty: move its hosts to another folder first.')]);

			return;
		}

		$folders = TreeState::getFolders();
		$remaining = TreeState::removePaths($folders, $path);

		if ($remaining == $folders) {
			$this->setError($error_title, [_s('Folder "%1$s" no longer exists.', $path)]);

			return;
		}

		// Deleting the last folder of a nested empty path removes one level only: its parent stays.
		$parent = implode(TreeBuilder::SEPARATOR, array_slice(TreeBuilder::splitPath($path), 0, -1));
		$remaining = TreeState::keepParentPath($remaining, $path,
			$parent !== '' && (bool) self::getFolderHosts($this->getTagName(), $parent, false)
		);

		TreeState::setFolders($remaining);

		$this->setSuccess(_s('Folder "%1$s" deleted.', $path));
	}
}
