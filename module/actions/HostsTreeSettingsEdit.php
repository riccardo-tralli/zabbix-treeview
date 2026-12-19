<?php declare(strict_types = 0);

namespace Modules\HostsTree\Actions;

use APP,
	CController,
	CControllerResponseData,
	CCsrfTokenHelper,
	CWebUser;

/**
 * Settings dialog (Super admin only): tree tag, refresh interval, suppressed problems.
 */
class HostsTreeSettingsEdit extends CController {

	protected function init(): void {
		$this->disableCsrfValidation();
	}

	protected function checkInput(): bool {
		return true;
	}

	protected function checkPermissions(): bool {
		return $this->getUserType() == USER_TYPE_SUPER_ADMIN;
	}

	protected function doAction(): void {
		/** @var \Modules\HostsTree\Module $module */
		$module = APP::ModuleManager()->getActionModule();

		$this->setResponse(new CControllerResponseData([
			'tag' => $module->getTreeTag(),
			'refresh_interval' => $module->getRefreshInterval(),
			'refresh_intervals' => $module::REFRESH_INTERVALS,
			'user_refresh' => (int) CWebUser::getRefresh(),
			'show_suppressed' => $module->getShowSuppressed(),
			'csrf_token' => CCsrfTokenHelper::get('hoststree.settings.update'),
			'user' => ['debug_mode' => $this->getDebugMode()]
		]));
	}
}
