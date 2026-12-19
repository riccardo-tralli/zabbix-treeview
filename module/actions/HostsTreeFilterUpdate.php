<?php declare(strict_types = 0);

namespace Modules\HostsTree\Actions;

use CController,
	CControllerResponseData,
	CRoleHelper;
use Modules\HostsTree\Includes\TreeBuilder,
	Modules\HostsTree\Includes\TreeState;

/**
 * Saves the page filter in the user profile. Filtering itself happens in the browser.
 *
 * POST: filter_search, filter_severity (-1..5), filter_status (-1, 0, 1), filter_maintenance (-1, 0, 1),
 *       _csrf_token.
 */
class HostsTreeFilterUpdate extends CController {

	protected function checkInput(): bool {
		$ret = $this->validateInput([
			'filter_search' => 'string',
			'filter_severity' => 'required|in -1,'.implode(',', range(TRIGGER_SEVERITY_NOT_CLASSIFIED,
				TRIGGER_SEVERITY_COUNT - 1
			)),
			'filter_status' => 'required|in -1,'.HOST_STATUS_MONITORED.','.HOST_STATUS_NOT_MONITORED,
			'filter_maintenance' => 'required|in -1,'.HOST_MAINTENANCE_STATUS_OFF.','.HOST_MAINTENANCE_STATUS_ON
		]);

		if ($ret && mb_strlen($this->getInput('filter_search', '')) > TreeBuilder::MAX_PATH_LENGTH) {
			$ret = false;
		}

		if (!$ret) {
			get_and_clear_messages();

			$this->setResponse(new CControllerResponseData(['main_block' => json_encode([
				'error' => [
					'title' => _('Cannot save the filter'),
					'messages' => [_('Invalid filter values.')]
				]
			])]));
		}

		return $ret;
	}

	protected function checkPermissions(): bool {
		return $this->checkAccess(CRoleHelper::UI_MONITORING_HOSTS);
	}

	protected function doAction(): void {
		TreeState::setFilter([
			'search' => trim($this->getInput('filter_search', '')),
			'severity' => (int) $this->getInput('filter_severity'),
			'status' => (int) $this->getInput('filter_status'),
			'maintenance' => (int) $this->getInput('filter_maintenance')
		]);

		$this->setResponse(new CControllerResponseData(['main_block' => json_encode(['success' => true])]));
	}
}
