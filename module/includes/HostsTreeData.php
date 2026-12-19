<?php declare(strict_types = 0);

namespace Modules\HostsTree\Includes;

use API;

/**
 * Collects hosts through the API and returns the data rendered by the page.
 */
class HostsTreeData {

	/**
	 * @param string $tag_name  Host tag holding the folder path.
	 *
	 * @return array  [
	 *   'tree'  => <root folder node, see TreeBuilder>,
	 *   'hosts' => [hostid => ['hostid', 'name', 'status', 'maintenance_status', 'maintenance_type']]
	 * ]
	 */
	public static function get(string $tag_name): array {
		$db_hosts = API::Host()->get([
			'output' => ['hostid', 'name', 'status', 'maintenance_status', 'maintenance_type'],
			'selectTags' => ['tag', 'value'],
			'preservekeys' => true
		]);

		$hosts = [];

		foreach ($db_hosts as $hostid => $db_host) {
			$hosts[$hostid] = [
				'hostid' => (string) $hostid,
				'name' => $db_host['name'],
				'status' => (int) $db_host['status'],
				'maintenance_status' => (int) $db_host['maintenance_status'],
				'maintenance_type' => (int) $db_host['maintenance_type']
			];
		}

		return [
			'tree' => TreeBuilder::build($db_hosts, $tag_name),
			'hosts' => $hosts
		];
	}
}
