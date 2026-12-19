<?php declare(strict_types = 0);

namespace Modules\HostsTree;

use APP,
	CMenuItem,
	CRoleHelper,
	CWebUser;
use Zabbix\Core\CModule;

class Module extends CModule {

	public const ACTION_VIEW = 'hoststree.view';

	public const DEFAULT_TAG = 'tree';

	/**
	 * Refresh interval value meaning "use the refresh setting of the user's profile".
	 */
	public const REFRESH_USER_DEFAULT = 0;

	/**
	 * Selectable refresh intervals in seconds (0 = user profile setting).
	 */
	public const REFRESH_INTERVALS = [0, 10, 30, 60, 120, 300, 600, 900];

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
		$tag = trim((string) $this->getOption('tag', self::DEFAULT_TAG));

		return $tag !== '' ? $tag : self::DEFAULT_TAG;
	}

	/**
	 * Configured refresh interval in seconds; 0 means the user's profile setting.
	 */
	public function getRefreshInterval(): int {
		$interval = (int) $this->getOption('refresh_interval', self::REFRESH_USER_DEFAULT);

		return in_array($interval, self::REFRESH_INTERVALS, true) ? $interval : self::REFRESH_USER_DEFAULT;
	}

	/**
	 * Effective refresh interval in seconds for the current user.
	 */
	public function getEffectiveRefreshInterval(): int {
		$interval = $this->getRefreshInterval();

		return $interval == self::REFRESH_USER_DEFAULT ? max(1, (int) CWebUser::getRefresh()) : $interval;
	}

	/**
	 * Whether problems suppressed (e.g. by maintenance) are counted.
	 */
	public function getShowSuppressed(): bool {
		return (bool) $this->getOption('show_suppressed', 0);
	}
}
