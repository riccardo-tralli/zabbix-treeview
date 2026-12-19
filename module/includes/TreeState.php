<?php declare(strict_types = 0);

namespace Modules\HostsTree\Includes;

use CProfile;

/**
 * Expanded folders of the tree, stored in the user profile (table "profiles").
 *
 * - web.hoststree.expanded        one row per expanded folder path (idx2 = 0..n)
 * - web.hoststree.expanded.saved  1 once the user changed the state; until then top-level folders are expanded
 * - web.hoststree.filter.*        page filter (search, severity, status, maintenance); defaults are not stored
 */
class TreeState {

	private const IDX_EXPANDED = 'web.hoststree.expanded';
	private const IDX_SAVED = 'web.hoststree.expanded.saved';
	private const IDX_FILTER = 'web.hoststree.filter.';

	public const FILTER_ANY = -1;

	public const FILTER_DEFAULTS = [
		'search' => '',
		'severity' => self::FILTER_ANY,     // minimum severity, -1 = any host
		'status' => self::FILTER_ANY,       // HOST_STATUS_MONITORED | HOST_STATUS_NOT_MONITORED
		'maintenance' => self::FILTER_ANY   // 1 = in maintenance, 0 = not in maintenance
	];

	/**
	 * Upper bound of stored paths, protects the profiles table from oversized requests.
	 */
	public const MAX_PATHS = 2000;

	/**
	 * @return string[]|null  Expanded folder paths, or null when the user never changed the state.
	 */
	public static function getExpanded(): ?array {
		if (CProfile::get(self::IDX_SAVED, 0) != 1) {
			return null;
		}

		return array_values(array_map('strval', CProfile::getArray(self::IDX_EXPANDED, [])));
	}

	/**
	 * @param string[] $paths  Validated folder paths.
	 */
	public static function setExpanded(array $paths): void {
		CProfile::updateArray(self::IDX_EXPANDED, array_values(array_unique($paths)), PROFILE_TYPE_STR);
		CProfile::update(self::IDX_SAVED, 1, PROFILE_TYPE_INT);
	}

	/**
	 * Filter of the page as stored in the user profile.
	 *
	 * @return array  ['search' => string, 'severity' => int, 'status' => int, 'maintenance' => int]
	 */
	public static function getFilter(): array {
		return [
			'search' => (string) CProfile::get(self::IDX_FILTER.'search', ''),
			'severity' => (int) CProfile::get(self::IDX_FILTER.'severity', self::FILTER_ANY),
			'status' => (int) CProfile::get(self::IDX_FILTER.'status', self::FILTER_ANY),
			'maintenance' => (int) CProfile::get(self::IDX_FILTER.'maintenance', self::FILTER_ANY)
		];
	}

	/**
	 * @param array $filter  Validated filter, see getFilter(). Default values are removed from the profile.
	 */
	public static function setFilter(array $filter): void {
		foreach (self::FILTER_DEFAULTS as $key => $default) {
			$value = $filter[$key] ?? $default;

			if ($value === $default) {
				CProfile::delete(self::IDX_FILTER.$key);
			}
			else {
				CProfile::update(self::IDX_FILTER.$key, $value, $key === 'search' ? PROFILE_TYPE_STR : PROFILE_TYPE_INT);
			}
		}
	}

	/**
	 * Whether a client supplied value can be stored as a folder path.
	 */
	public static function isValidPath($path): bool {
		if (!is_string($path) || $path === '' || mb_strlen($path) > TreeBuilder::MAX_PATH_LENGTH) {
			return false;
		}

		return $path === TreeBuilder::UNCLASSIFIED_PATH || $path === TreeBuilder::normalizePath($path);
	}
}
