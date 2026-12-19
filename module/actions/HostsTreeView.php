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

		$data = HostsTreeData::get($tag, $module->getShowSuppressed(), TreeState::getFolders());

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
				'hoststree.host.move' => CCsrfTokenHelper::get('hoststree.host.move'),
				'hoststree.folder.move' => CCsrfTokenHelper::get('hoststree.folder.move'),
				'hoststree.folder.create' => CCsrfTokenHelper::get('hoststree.folder.create'),
				'hoststree.folder.delete' => CCsrfTokenHelper::get('hoststree.folder.delete')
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
	 * @return array  ['enabled' => bool (may change folders at all), 'all' => bool, 'hostids' => string[]]
	 */
	private function getEditable(array $hostids): array {
		if ($this->getUserType() < USER_TYPE_ZABBIX_ADMIN || !$this->checkAccess(CRoleHelper::UI_CONFIGURATION_HOSTS)) {
			return ['enabled' => false, 'all' => false, 'hostids' => []];
		}

		if ($this->getUserType() == USER_TYPE_SUPER_ADMIN) {
			return ['enabled' => true, 'all' => true, 'hostids' => []];
		}

		// Editable hosts are a subset of the readable ones shown in the tree: no need to pass thousands of IDs.
		$editable = $hostids
			? API::Host()->get(['output' => [], 'editable' => true, 'preservekeys' => true])
			: [];

		return ['enabled' => true, 'all' => false, 'hostids' => array_map('strval', array_keys($editable))];
	}
}
