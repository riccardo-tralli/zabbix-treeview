<?php declare(strict_types = 0);

namespace Modules\HostsTree\Includes;

/**
 * Counts active problems per host and severity.
 *
 * problem.get cannot return hosts, so problems are matched to hosts through their trigger
 * (problem.objectid): the caller puts the problem triggers of each host in its "triggers" list. A trigger whose
 * expression uses items of several hosts counts for each of them, like in Monitoring → Problems.
 */
class ProblemAggregator {

	public const SEVERITY_COUNT = 6;

	/**
	 * @param array $hosts     [hostid => ['status' => int, 'triggers' => [['triggerid' => id], ...]]]
	 * @param array $problems  [['objectid' => triggerid, 'severity' => int, 'acknowledged' => 0|1], ...]
	 * @param bool  $unacknowledged_only  Skip acknowledged problems.
	 *
	 * @return array  [hostid => [count_sev0, ..., count_sev5]] for monitored hosts with at least one problem.
	 */
	public static function countByHost(array $hosts, array $problems, bool $unacknowledged_only = false): array {
		$trigger_hosts = [];

		foreach ($hosts as $hostid => $host) {
			// Disabled hosts are not monitored: their (stale) problems are not shown, as in Monitoring → Problems.
			if ((int) $host['status'] != HOST_STATUS_MONITORED) {
				continue;
			}

			foreach ($host['triggers'] as $trigger) {
				$trigger_hosts[$trigger['triggerid']][] = $hostid;
			}
		}

		$counts = [];

		foreach ($problems as $problem) {
			$severity = (int) $problem['severity'];

			if (!array_key_exists($problem['objectid'], $trigger_hosts)
					|| $severity < 0 || $severity >= self::SEVERITY_COUNT
					|| ($unacknowledged_only && ($problem['acknowledged'] ?? EVENT_NOT_ACKNOWLEDGED) == EVENT_ACKNOWLEDGED)) {
				continue;
			}

			foreach ($trigger_hosts[$problem['objectid']] as $hostid) {
				if (!array_key_exists($hostid, $counts)) {
					$counts[$hostid] = array_fill(0, self::SEVERITY_COUNT, 0);
				}

				$counts[$hostid][$severity]++;
			}
		}

		return $counts;
	}

	/**
	 * Highest severity with a non-zero count, or -1 when there are no problems.
	 */
	public static function maxSeverity(array $counts): int {
		for ($severity = self::SEVERITY_COUNT - 1; $severity >= 0; $severity--) {
			if (($counts[$severity] ?? 0) > 0) {
				return $severity;
			}
		}

		return -1;
	}
}
