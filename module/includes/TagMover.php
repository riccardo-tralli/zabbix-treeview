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
}
