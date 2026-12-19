<?php declare(strict_types = 0);

namespace Modules\HostsTree\Includes;

use RuntimeException;

/**
 * Computes the manual tags of a host after moving it from one folder to another.
 *
 * host.update replaces the manual tags of a host and never deletes automatic (discovery) tags, so the result
 * contains only manual tags ['tag' => ..., 'value' => ...].
 *
 * Rules:
 * - source = TreeBuilder::UNCLASSIFIED_PATH: the host must not have a usable folder tag;
 * - otherwise the host must have a folder tag whose normalized value equals the source path: all such tags
 *   are removed (a host listed in several folders keeps its other folders);
 * - manual folder tags with an empty value (" / ") are dropped, they only make the host "Unclassified";
 * - target = TreeBuilder::UNCLASSIFIED_PATH removes the folder; otherwise a tag with the target path is added
 *   unless the host is already in that folder through another tag.
 */
class TagMover {

	public const ERROR_SAME_FOLDER = 1;
	public const ERROR_NOT_IN_SOURCE = 2;
	public const ERROR_AUTOMATIC_TAG = 3;
	public const ERROR_INTO_ITSELF = 4;

	/**
	 * @param array  $tags      Host tags as returned by host.get selectTags ['tag', 'value', 'automatic'].
	 * @param string $tag_name  Folder tag name.
	 * @param string $source    Normalized source path or TreeBuilder::UNCLASSIFIED_PATH.
	 * @param string $target    Normalized target path or TreeBuilder::UNCLASSIFIED_PATH.
	 *
	 * @throws RuntimeException  With one of the ERROR_* codes.
	 *
	 * @return array  New manual tags.
	 */
	public static function move(array $tags, string $tag_name, string $source, string $target): array {
		if ($source === $target) {
			throw new RuntimeException('Source and target folder are the same.', self::ERROR_SAME_FOLDER);
		}

		$host_paths = TreeBuilder::getHostPaths($tags, $tag_name);

		if ($source === TreeBuilder::UNCLASSIFIED_PATH) {
			if ($host_paths) {
				throw new RuntimeException('Host is not unclassified.', self::ERROR_NOT_IN_SOURCE);
			}
		}
		elseif (!in_array($source, $host_paths, true)) {
			throw new RuntimeException('Host is not in the source folder.', self::ERROR_NOT_IN_SOURCE);
		}

		$result = [];
		$target_present = false;

		foreach ($tags as $tag) {
			$is_automatic = ($tag['automatic'] ?? ZBX_TAG_MANUAL) != ZBX_TAG_MANUAL;
			$is_folder_tag = $tag['tag'] === $tag_name;
			$path = $is_folder_tag ? TreeBuilder::normalizePath($tag['value']) : null;

			if ($is_folder_tag && $path === $source) {
				if ($is_automatic) {
					throw new RuntimeException('Folder tag was created by discovery.', self::ERROR_AUTOMATIC_TAG);
				}

				continue;
			}

			if ($is_folder_tag && $path === $target) {
				$target_present = true;
			}

			if ($is_automatic || ($is_folder_tag && $path === '')) {
				continue;
			}

			$result[] = ['tag' => $tag['tag'], 'value' => $tag['value']];
		}

		if ($target !== TreeBuilder::UNCLASSIFIED_PATH && !$target_present) {
			$result[] = ['tag' => $tag_name, 'value' => $target];
		}

		return $result;
	}

	/**
	 * Computes the manual tags of a host after moving (or renaming) a whole folder: every folder tag inside
	 * $source ("Milano" or "Milano/...") gets the $target prefix instead. Paths that end up twice are kept once.
	 *
	 * @param array  $tags      Host tags as returned by host.get selectTags ['tag', 'value', 'automatic'].
	 * @param string $tag_name  Folder tag name.
	 * @param string $source    Normalized folder path (not "Unclassified").
	 * @param string $target    Normalized new folder path (not "Unclassified", not inside $source).
	 *
	 * @throws RuntimeException  ERROR_SAME_FOLDER, ERROR_INTO_ITSELF, ERROR_NOT_IN_SOURCE or ERROR_AUTOMATIC_TAG.
	 *
	 * @return array  New manual tags.
	 */
	public static function moveFolder(array $tags, string $tag_name, string $source, string $target): array {
		if ($source === $target) {
			throw new RuntimeException('Source and target folder are the same.', self::ERROR_SAME_FOLDER);
		}

		if (self::isInside($target, $source)) {
			throw new RuntimeException('A folder cannot be moved into itself.', self::ERROR_INTO_ITSELF);
		}

		$result = [];
		$paths = [];
		$moved = false;

		foreach ($tags as $tag) {
			$is_automatic = ($tag['automatic'] ?? ZBX_TAG_MANUAL) != ZBX_TAG_MANUAL;

			if ($tag['tag'] !== $tag_name) {
				if (!$is_automatic) {
					$result[] = ['tag' => $tag['tag'], 'value' => $tag['value']];
				}

				continue;
			}

			$path = TreeBuilder::normalizePath($tag['value']);

			if ($path !== $source && !self::isInside($path, $source)) {
				if ($path !== '') {
					$paths[$path] = true;

					if (!$is_automatic) {
						$result[] = ['tag' => $tag['tag'], 'value' => $tag['value']];
					}
				}

				continue;
			}

			if ($is_automatic) {
				throw new RuntimeException('Folder tag was created by discovery.', self::ERROR_AUTOMATIC_TAG);
			}

			$moved = true;
			$new_path = $target.substr($path, strlen($source));

			if (!array_key_exists($new_path, $paths)) {
				$paths[$new_path] = true;
				$result[] = ['tag' => $tag_name, 'value' => $new_path];
			}
		}

		if (!$moved) {
			throw new RuntimeException('Host is not in the source folder.', self::ERROR_NOT_IN_SOURCE);
		}

		// A moved path may equal a manual tag that came later in the list: keep the first occurrence only.
		$seen = [];

		return array_values(array_filter($result, static function (array $tag) use ($tag_name, &$seen): bool {
			if ($tag['tag'] !== $tag_name) {
				return true;
			}

			$path = TreeBuilder::normalizePath($tag['value']);

			if (array_key_exists($path, $seen)) {
				return false;
			}

			$seen[$path] = true;

			return true;
		}));
	}

	/**
	 * Whether $path is a sub-folder of $folder (not the folder itself).
	 */
	public static function isInside(string $path, string $folder): bool {
		return strncmp($path, $folder.TreeBuilder::SEPARATOR, strlen($folder) + 1) == 0;
	}
}
