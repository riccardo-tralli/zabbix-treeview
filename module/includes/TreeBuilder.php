<?php declare(strict_types = 0);

namespace Modules\HostsTree\Includes;

/**
 * Builds a folder tree from host tag values such as "Milano/LAN/Server".
 *
 * Folder node:
 *   [
 *     'name' => 'LAN',              // last path segment ('' for the root)
 *     'path' => 'Milano/LAN',       // normalized path, TreeBuilder::UNCLASSIFIED_PATH for "Unclassified"
 *     'unclassified' => false,
 *     'folders' => [<folder>, ...], // sorted naturally, case-insensitive
 *     'hostids' => ['10501', ...]   // hosts placed directly in this folder, sorted by host name
 *   ]
 */
class TreeBuilder {

	public const SEPARATOR = '/';

	/**
	 * Key of the "Unclassified" folder. A normalized path never starts with the separator,
	 * so this value cannot collide with a real folder path.
	 */
	public const UNCLASSIFIED_PATH = '/';

	/**
	 * Maximum length of a host tag value (host_tag.value).
	 */
	public const MAX_PATH_LENGTH = 255;

	/**
	 * Split a tag value into trimmed, non-empty segments.
	 *
	 * @return string[]
	 */
	public static function splitPath(string $value): array {
		$segments = array_map('trim', explode(self::SEPARATOR, $value));

		return array_values(array_filter($segments, static fn(string $segment): bool => $segment !== ''));
	}

	/**
	 * Normalize a tag value: " Milano / LAN//Server " → "Milano/LAN/Server". Empty result means "no folder".
	 */
	public static function normalizePath(string $value): string {
		return implode(self::SEPARATOR, self::splitPath($value));
	}

	/**
	 * Distinct normalized folder paths of a host for the given tag name. Empty array means "Unclassified".
	 *
	 * @param array  $tags  Host tags as returned by host.get selectTags.
	 *
	 * @return string[]
	 */
	public static function getHostPaths(array $tags, string $tag_name): array {
		$paths = [];

		foreach ($tags as $tag) {
			if ($tag['tag'] === $tag_name) {
				$path = self::normalizePath($tag['value']);

				if ($path !== '') {
					$paths[$path] = true;
				}
			}
		}

		return array_keys($paths);
	}

	/**
	 * @param array    $hosts        Hosts with at least 'hostid', 'name' and 'tags'.
	 * @param string   $tag_name     Tag holding the folder path.
	 * @param string[] $extra_paths  Normalized paths of folders to show even without hosts (created by the user).
	 *
	 * @return array  Root folder node.
	 */
	public static function build(array $hosts, string $tag_name, array $extra_paths = []): array {
		$root = self::makeFolder('', '');
		$unclassified = self::makeFolder('', self::UNCLASSIFIED_PATH, true);

		uasort($hosts, static fn(array $a, array $b): int => strnatcasecmp($a['name'], $b['name']));

		foreach ($hosts as $host) {
			$paths = self::getHostPaths($host['tags'], $tag_name);

			if (!$paths) {
				$unclassified['hostids'][] = $host['hostid'];
				continue;
			}

			foreach ($paths as $path) {
				$folder = &self::getFolder($root, $path);
				$folder['hostids'][] = $host['hostid'];
				unset($folder);
			}
		}

		foreach ($extra_paths as $path) {
			if ($path !== '' && $path === self::normalizePath($path)) {
				self::getFolder($root, $path);
			}
		}

		$root = self::sortFolders($root);

		if ($unclassified['hostids']) {
			$root['folders'][] = $unclassified;
		}

		return $root;
	}

	/**
	 * Folder node of a path below $root, created with its parents when missing.
	 */
	private static function &getFolder(array &$root, string $path): array {
		$folder = &$root;
		$current_path = [];

		foreach (explode(self::SEPARATOR, $path) as $segment) {
			$current_path[] = $segment;

			if (!array_key_exists($segment, $folder['folders'])) {
				$folder['folders'][$segment] = self::makeFolder($segment, implode(self::SEPARATOR, $current_path));
			}

			$folder = &$folder['folders'][$segment];
		}

		return $folder;
	}

	private static function makeFolder(string $name, string $path, bool $unclassified = false): array {
		return [
			'name' => $name,
			'path' => $path,
			'unclassified' => $unclassified,
			'folders' => [],
			'hostids' => []
		];
	}

	/**
	 * Sort sub-folders by name and turn the name-indexed folder maps into lists.
	 */
	private static function sortFolders(array $folder): array {
		uksort($folder['folders'], static fn($a, $b): int => strnatcasecmp((string) $a, (string) $b));

		$folder['folders'] = array_values(array_map([self::class, 'sortFolders'], $folder['folders']));

		return $folder;
	}
}
