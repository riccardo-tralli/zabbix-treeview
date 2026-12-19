<?php declare(strict_types = 0);

namespace Modules\HostsTree\Includes;

use CProfile;

/**
 * Expanded folders of the tree, stored in the user profile (table "profiles").
 *
 * - web.hoststree.expanded        one row per expanded folder path (idx2 = 0..n)
 * - web.hoststree.expanded.saved  1 once the user changed the state; until then top-level folders are expanded
 * - web.hoststree.filter.*        page filter (search, severity, status, maintenance, acknowledgement); defaults
 *                                 are not stored
 * - web.hoststree.folders         folders created by the user that have no hosts yet (one row per path)
 */
class TreeState {

	private const IDX_EXPANDED = 'web.hoststree.expanded';
	private const IDX_SAVED = 'web.hoststree.expanded.saved';
	private const IDX_FILTER = 'web.hoststree.filter.';
	private const IDX_FOLDERS = 'web.hoststree.folders';

	/**
	 * Upper bound of stored empty folders.
	 */
	public const MAX_FOLDERS = 500;

	public const FILTER_ANY = -1;

	public const FILTER_DEFAULTS = [
		'search' => '',
		'severity' => self::FILTER_ANY,     // minimum severity, -1 = any host
		'status' => self::FILTER_ANY,       // HOST_STATUS_MONITORED | HOST_STATUS_NOT_MONITORED
		'maintenance' => self::FILTER_ANY,  // 1 = in maintenance, 0 = not in maintenance
		'acknowledgement' => ZBX_ACK_STATUS_ALL, // ZBX_ACK_STATUS_UNACK = count unacknowledged problems only
		'active' => 1                       // filter tab: 1 = open, 0 = collapsed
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
	 * @return array  ['search' => string, 'severity' => int, 'status' => int, 'maintenance' => int,
	 *                 'acknowledgement' => int, 'active' => int]
	 */
	public static function getFilter(): array {
		return [
			'search' => (string) CProfile::get(self::IDX_FILTER.'search', ''),
			'severity' => (int) CProfile::get(self::IDX_FILTER.'severity', self::FILTER_ANY),
			'status' => (int) CProfile::get(self::IDX_FILTER.'status', self::FILTER_ANY),
			'maintenance' => (int) CProfile::get(self::IDX_FILTER.'maintenance', self::FILTER_ANY),
			'acknowledgement' => (int) CProfile::get(self::IDX_FILTER.'acknowledgement', ZBX_ACK_STATUS_ALL),
			'active' => (int) CProfile::get(self::IDX_FILTER.'active', 1)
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
	 * Empty folders created by the user (normalized paths).
	 *
	 * @return string[]
	 */
	public static function getFolders(): array {
		return array_values(array_map('strval', CProfile::getArray(self::IDX_FOLDERS, [])));
	}

	/**
	 * @param string[] $paths  Normalized folder paths.
	 */
	public static function setFolders(array $paths): void {
		$paths = array_values(array_unique($paths));

		if ($paths) {
			CProfile::updateArray(self::IDX_FOLDERS, array_slice($paths, 0, self::MAX_FOLDERS), PROFILE_TYPE_STR);
		}
		else {
			CProfile::deleteIdx(self::IDX_FOLDERS);
		}
	}

	/**
	 * Paths after moving folder $source to $target: $source and its sub-folders get the $target prefix.
	 *
	 * @param string[] $paths
	 *
	 * @return string[]
	 */
	public static function movePaths(array $paths, string $source, string $target): array {
		$result = [];

		foreach ($paths as $path) {
			if ($path === $source || TagMover::isInside($path, $source)) {
				$path = $target.substr($path, strlen($source));
			}

			$result[$path] = true;
		}

		return array_keys($result);
	}

	/**
	 * Paths without $folder and its sub-folders.
	 *
	 * @param string[] $paths
	 *
	 * @return string[]
	 */
	public static function removePaths(array $paths, string $folder): array {
		return array_values(array_filter($paths,
			static fn(string $path): bool => $path !== $folder && !TagMover::isInside($path, $folder)
		));
	}

	/**
	 * Paths without $folder and its parent folders (they exist as soon as a host is placed in $folder).
	 *
	 * @param string[] $paths
	 *
	 * @return string[]
	 */
	public static function removeAncestorPaths(array $paths, string $folder): array {
		return array_values(array_filter($paths,
			static fn(string $path): bool => $path !== $folder && !TagMover::isInside($folder, $path)
		));
	}

	/**
	 * Empty folders after $folder was deleted from them: the parent folder stays as an empty folder when nothing
	 * else keeps it in the tree (no hosts below it, no other empty folder inside it), so that deleting the last
	 * folder of a nested path removes one level only.
	 *
	 * @param string[] $paths              Empty folders, $folder already removed.
	 * @param string   $folder             Deleted folder.
	 * @param bool     $parent_has_hosts   Whether hosts are placed in the parent folder or below it.
	 *
	 * @return string[]
	 */
	public static function keepParentPath(array $paths, string $folder, bool $parent_has_hosts): array {
		$segments = TreeBuilder::splitPath($folder);
		array_pop($segments);

		if (!$segments || $parent_has_hosts) {
			return $paths;
		}

		$parent = implode(TreeBuilder::SEPARATOR, $segments);

		foreach ($paths as $path) {
			if ($path === $parent || TagMover::isInside($path, $parent)) {
				return $paths;
			}
		}

		$paths[] = $parent;

		return $paths;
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
