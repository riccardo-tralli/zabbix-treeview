<?php declare(strict_types = 0);

namespace Modules\HostsTree\Actions;

use API,
	APP,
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

		$data = HostsTreeData::get($tag, $module->getShowSuppressed());

		$response = new CControllerResponseData($data + [
			'tag' => $tag,
			'expanded' => TreeState::getExpanded(),
			'filter' => TreeState::getFilter(),
			'severities' => $severities,
			'refresh_interval' => $module->getEffectiveRefreshInterval(),
			'show_suppressed' => $module->getShowSuppressed(),
			'can_configure' => $this->getUserType() == USER_TYPE_SUPER_ADMIN,
			'editable' => $this->getEditable(array_keys($data['hosts'])),
			'csrf_tokens' => [
				'hoststree.state.update' => CCsrfTokenHelper::get('hoststree.state.update'),
				'hoststree.filter.update' => CCsrfTokenHelper::get('hoststree.filter.update'),
				'hoststree.host.move' => CCsrfTokenHelper::get('hoststree.host.move')
			]
		]);
		$response->setTitle(_('Hosts tree'));

		$this->setResponse($response);
	}

	/**
	 * Hosts the user may move by drag & drop: requires an Admin or Super admin user with access to
	 * Data collection → Hosts, and write permission on the host (host.get editable). Checked again on the server
	 * by hoststree.host.move; this only decides which tiles can be dragged.
	 *
	 * @return array  ['all' => bool, 'hostids' => string[]]
	 */
	private function getEditable(array $hostids): array {
		if ($this->getUserType() < USER_TYPE_ZABBIX_ADMIN || !$this->checkAccess(CRoleHelper::UI_CONFIGURATION_HOSTS)) {
			return ['all' => false, 'hostids' => []];
		}

		if ($this->getUserType() == USER_TYPE_SUPER_ADMIN) {
			return ['all' => true, 'hostids' => []];
		}

		$editable = $hostids
			? API::Host()->get(['output' => [], 'hostids' => $hostids, 'editable' => true, 'preservekeys' => true])
			: [];

		return ['all' => false, 'hostids' => array_map('strval', array_keys($editable))];
	}
}
