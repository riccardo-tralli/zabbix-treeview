<?php declare(strict_types = 0);

namespace Modules\HostsTree\Actions;

use APP,
	CController,
	CControllerResponseData,
	CCsrfTokenHelper,
	CRoleHelper,
	CSeverityHelper;
use Modules\HostsTree\Includes\HostsTreeData,
	Modules\HostsTree\Includes\TreeState;

/**
 * Monitoring → Hosts tree page.
 */
class HostsTreeView extends CController {

	protected function init(): void {
		$this->disableCsrfValidation();
	}

	protected function checkInput(): bool {
		return true;
	}

	protected function checkPermissions(): bool {
		return $this->checkAccess(CRoleHelper::UI_MONITORING_HOSTS);
	}

	protected function doAction(): void {
		/** @var \Modules\HostsTree\Module $module */
		$module = APP::ModuleManager()->getActionModule();
		$tag = $module->getTreeTag();

		$severities = [];

		foreach (CSeverityHelper::getSeverities() as $severity) {
			$severities[$severity['value']] = [
				'name' => $severity['label'],
				'style' => $severity['style'],
				'status_style' => CSeverityHelper::getStatusStyle($severity['value'])
			];
		}

		$response = new CControllerResponseData(HostsTreeData::get($tag, $module->getShowSuppressed()) + [
			'tag' => $tag,
			'expanded' => TreeState::getExpanded(),
			'filter' => TreeState::getFilter(),
			'severities' => $severities,
			'refresh_interval' => $module->getEffectiveRefreshInterval(),
			'show_suppressed' => $module->getShowSuppressed(),
			'can_configure' => $this->getUserType() == USER_TYPE_SUPER_ADMIN,
			'csrf_tokens' => [
				'hoststree.state.update' => CCsrfTokenHelper::get('hoststree.state.update'),
				'hoststree.filter.update' => CCsrfTokenHelper::get('hoststree.filter.update')
			]
		]);
		$response->setTitle(_('Hosts tree'));

		$this->setResponse($response);
	}
}
