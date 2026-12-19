<?php declare(strict_types = 0);

namespace Modules\HostsTree\Actions;

use CController,
	CControllerResponseData,
	CRoleHelper;
use Modules\HostsTree\Includes\TreeState;

/**
 * Saves the list of expanded folders in the user profile.
 *
 * POST: expanded[] = folder paths (may be empty), _csrf_token.
 */
class HostsTreeStateUpdate extends CController {

	protected function checkInput(): bool {
		$ret = $this->validateInput(['expanded' => 'array']);

		if ($ret) {
			$expanded = $this->getInput('expanded', []);

			$ret = count($expanded) <= TreeState::MAX_PATHS
				&& count(array_filter($expanded, [TreeState::class, 'isValidPath'])) == count($expanded);
		}

		if (!$ret) {
			$this->setResponse(new CControllerResponseData(['main_block' => json_encode([
				'error' => [
					'title' => _('Cannot save the tree state'),
					'messages' => [_('Invalid folder list.')]
				]
			])]));
		}

		return $ret;
	}

	protected function checkPermissions(): bool {
		return $this->checkAccess(CRoleHelper::UI_MONITORING_HOSTS);
	}

	protected function doAction(): void {
		TreeState::setExpanded($this->getInput('expanded', []));

		$this->setResponse(new CControllerResponseData(['main_block' => json_encode(['success' => true])]));
	}
}
