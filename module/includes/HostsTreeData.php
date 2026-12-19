<?php declare(strict_types = 0);

namespace Modules\HostsTree\Includes;

use API;

/**
 * Collects hosts and their active problems through the API and returns the data rendered by the page.
 *
 * A fixed number of API calls, whatever the number of hosts: host.get (with tags), problem.get and, when there are
 * problems, trigger.get on the triggers of those problems only, to find their hosts (problem.get cannot return
 * hosts). Selecting the trigger IDs of every host instead (host.get selectTriggers) costs much more on large
 * installations: about 1.3 s instead of 0.1 s for 10 000 hosts with 60 000 triggers.
 *
 * Problems are counted like Monitoring → Hosts does: no symptom problems, and only problems of monitored triggers
 * (enabled trigger, items and hosts) that do not depend on another trigger in problem state.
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
	 *     'hostid', 'name', 'status',
	 *     'maintenance_status', 'maintenance_type'  (only when in maintenance),
	 *     'problems' => [count_sev0, ..., count_sev5]  (only with problems),
	 *     'unacknowledged' => [count_sev0, ..., count_sev5]  (only when some problems are acknowledged)
	 *   ]]
	 * ]
	 * Omitted fields mean 0 / no problems / all problems unacknowledged: on large installations most hosts have
	 * no problems, and the payload is a third of the size.
	 */
	public static function get(string $tag_name, bool $show_suppressed = false, array $extra_paths = []): array {
		$db_hosts = API::Host()->get([
			'output' => ['hostid', 'name', 'status', 'maintenance_status', 'maintenance_type'],
			'selectTags' => ['tag', 'value'],
			'preservekeys' => true
		]);

		$problem_counts = [];
		$unack_counts = [];

		if ($db_hosts) {
			$options = [
				'output' => ['objectid', 'severity', 'acknowledged'],
				'source' => EVENT_SOURCE_TRIGGERS,
				'object' => EVENT_OBJECT_TRIGGER,
				'symptom' => false
			];

			if (!$show_suppressed) {
				$options['suppressed'] = false;
			}

			$db_problems = API::Problem()->get($options);
			$triggerids = array_values(array_unique(array_column($db_problems, 'objectid')));

			foreach ($db_hosts as &$db_host) {
				$db_host['triggers'] = [];
			}
			unset($db_host);

			if ($triggerids) {
				$db_triggers = API::Trigger()->get([
					'output' => ['triggerid'],
					'selectHosts' => ['hostid'],
					'triggerids' => $triggerids,
					'monitored' => true,
					'skipDependent' => true,
					'preservekeys' => true
				]);

				foreach ($db_triggers as $triggerid => $db_trigger) {
					foreach ($db_trigger['hosts'] as $trigger_host) {
						if (array_key_exists($trigger_host['hostid'], $db_hosts)) {
							$db_hosts[$trigger_host['hostid']]['triggers'][] = ['triggerid' => $triggerid];
						}
					}
				}
			}

			$problem_counts = ProblemAggregator::countByHost($db_hosts, $db_problems);
			$unack_counts = ProblemAggregator::countByHost($db_hosts, $db_problems, true);
		}

		$no_problems = array_fill(0, ProblemAggregator::SEVERITY_COUNT, 0);
		$hosts = [];

		foreach ($db_hosts as $hostid => $db_host) {
			$host = [
				'hostid' => (string) $hostid,
				'name' => $db_host['name'],
				'status' => (int) $db_host['status']
			];

			if ($db_host['maintenance_status'] == HOST_MAINTENANCE_STATUS_ON) {
				$host['maintenance_status'] = HOST_MAINTENANCE_STATUS_ON;
				$host['maintenance_type'] = (int) $db_host['maintenance_type'];
			}

			if (array_key_exists($hostid, $problem_counts)) {
				$host['problems'] = $problem_counts[$hostid];
				$unacknowledged = $unack_counts[$hostid] ?? $no_problems;

				if ($unacknowledged !== $host['problems']) {
					$host['unacknowledged'] = $unacknowledged;
				}
			}

			$hosts[$hostid] = $host;
		}

		return [
			'tree' => TreeBuilder::build($db_hosts, $tag_name, $extra_paths),
			'hosts' => $hosts
		];
	}
}
