<?php declare(strict_types = 0);

namespace Modules\HostsTree\Actions;

use APP,
	CController,
	CControllerResponseData,
	CCsrfTokenHelper,
	CRoleHelper;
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

		$response = new CControllerResponseData(HostsTreeData::get($tag) + [
			'tag' => $tag,
			'expanded' => TreeState::getExpanded(),
			'csrf_tokens' => [
				'hoststree.state.update' => CCsrfTokenHelper::get('hoststree.state.update')
			]
		]);
		$response->setTitle(_('Hosts tree'));

		$this->setResponse($response);
	}
}
