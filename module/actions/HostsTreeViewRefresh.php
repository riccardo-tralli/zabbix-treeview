<?php declare(strict_types = 0);

namespace Modules\HostsTree\Actions;

use APP,
	CController,
	CControllerResponseData,
	CMessageHelper,
	CRoleHelper;
use Modules\HostsTree\Includes\HostsTreeData,
	Modules\HostsTree\Includes\TreeState;

/**
 * JSON data for the periodic refresh of the tree (host.get, problem.get, trigger.get, see HostsTreeData).
 */
class HostsTreeViewRefresh extends CController {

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

		$data = HostsTreeData::get($module->getTreeTag(), $module->getShowSuppressed(), TreeState::getFolders());

		$errors = array_filter(CMessageHelper::getMessages(),
			static fn(array $message): bool => $message['type'] === CMessageHelper::MESSAGE_TYPE_ERROR
		);

		if ($errors) {
			$output = ['error' => [
				'title' => _('Cannot load the hosts tree'),
				'messages' => array_values(array_column($errors, 'message'))
			]];
		}
		else {
			$output = [
				'tree' => $data['tree'],
				'hosts' => (object) $data['hosts']
			];
		}

		$this->setResponse(new CControllerResponseData(['main_block' => json_encode($output)]));
	}
}
