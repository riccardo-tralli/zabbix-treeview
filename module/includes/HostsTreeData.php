<?php declare(strict_types = 0);

namespace Modules\HostsTree\Includes;

use API;

/**
 * Collects hosts and their active problems through the API (exactly one host.get and one problem.get)
 * and returns the data rendered by the page.
 */
class HostsTreeData {

	/**
	 * @param string   $tag_name         Host tag holding the folder path.
	 * @param bool     $show_suppressed  Count suppressed problems too.
	 * @param string[] $extra_paths      Empty folders to show (created by the user).
	 *
	 * @return array  [
	 *   'tree'  => <root folder node, see TreeBuilder>,
	 *   'hosts' => [hostid => [
	 *     'hostid', 'name', 'status', 'maintenance_status', 'maintenance_type',
	 *     'problems' => [count_sev0, ..., count_sev5],
	 *     'unacknowledged' => [count_sev0, ..., count_sev5] (unacknowledged problems only),
	 *     'severity' => highest severity with problems, -1 if none
	 *   ]]
	 * ]
	 */
	public static function get(string $tag_name, bool $show_suppressed = false, array $extra_paths = []): array {
		$db_hosts = API::Host()->get([
			'output' => ['hostid', 'name', 'status', 'maintenance_status', 'maintenance_type'],
			'selectTags' => ['tag', 'value'],
			'selectTriggers' => ['triggerid'],
			'preservekeys' => true
		]);

		$problem_counts = [];
		$unack_counts = [];

		if ($db_hosts) {
			$options = [
				'output' => ['objectid', 'severity', 'acknowledged'],
				'source' => EVENT_SOURCE_TRIGGERS,
				'object' => EVENT_OBJECT_TRIGGER
			];

			if (!$show_suppressed) {
				$options['suppressed'] = false;
			}

			$db_problems = API::Problem()->get($options);
			$problem_counts = ProblemAggregator::countByHost($db_hosts, $db_problems);
			$unack_counts = ProblemAggregator::countByHost($db_hosts, $db_problems, true);
		}

		$no_problems = array_fill(0, ProblemAggregator::SEVERITY_COUNT, 0);
		$hosts = [];

		foreach ($db_hosts as $hostid => $db_host) {
			$problems = $problem_counts[$hostid] ?? $no_problems;

			$hosts[$hostid] = [
				'hostid' => (string) $hostid,
				'name' => $db_host['name'],
				'status' => (int) $db_host['status'],
				'maintenance_status' => (int) $db_host['maintenance_status'],
				'maintenance_type' => (int) $db_host['maintenance_type'],
				'problems' => $problems,
				'unacknowledged' => $unack_counts[$hostid] ?? $no_problems,
				'severity' => ProblemAggregator::maxSeverity($problems)
			];
		}

		return [
			'tree' => TreeBuilder::build($db_hosts, $tag_name, $extra_paths),
			'hosts' => $hosts
		];
	}
}
