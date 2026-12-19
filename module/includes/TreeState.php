<?php declare(strict_types = 0);

namespace Modules\HostsTree\Includes;

use CProfile;

/**
 * Expanded folders of the tree, stored in the user profile (table "profiles").
 *
 * - web.hoststree.expanded        one row per expanded folder path (idx2 = 0..n)
 * - web.hoststree.expanded.saved  1 once the user changed the state; until then top-level folders are expanded
 */
class TreeState {

	private const IDX_EXPANDED = 'web.hoststree.expanded';
	private const IDX_SAVED = 'web.hoststree.expanded.saved';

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
	 * Whether a client supplied value can be stored as a folder path.
	 */
	public static function isValidPath($path): bool {
		if (!is_string($path) || $path === '' || mb_strlen($path) > TreeBuilder::MAX_PATH_LENGTH) {
			return false;
		}

		return $path === TreeBuilder::UNCLASSIFIED_PATH || $path === TreeBuilder::normalizePath($path);
	}
}
