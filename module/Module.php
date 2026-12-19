<?php declare(strict_types = 0);

namespace Modules\HostsTree;

use APP,
	CMenuItem,
	CRoleHelper,
	CWebUser;
use Zabbix\Core\CModule;

class Module extends CModule {

	public const ACTION_VIEW = 'hoststree.view';

	/**
	 * Add "Monitoring → Hosts tree" right after "Monitoring → Hosts".
	 */
	public function init(): void {
		if (!CWebUser::isLoggedIn() || !APP::Component()->has('menu.main')
				|| !CWebUser::checkAccess(CRoleHelper::UI_MONITORING_HOSTS)) {
			return;
		}

		$monitoring = APP::Component()->get('menu.main')->find(_('Monitoring'));

		if ($monitoring === null || !$monitoring->hasSubMenu()) {
			return;
		}

		$monitoring->getSubMenu()->insertAfter(_('Hosts'),
			(new CMenuItem(_('Hosts tree')))->setAction(self::ACTION_VIEW)
		);
	}

	/**
	 * Name of the host tag the tree is built from.
	 */
	public function getTreeTag(): string {
		$tag = trim((string) $this->getOption('tag', 'tree'));

		return $tag !== '' ? $tag : 'tree';
	}
}
