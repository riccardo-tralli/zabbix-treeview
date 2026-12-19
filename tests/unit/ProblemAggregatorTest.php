<?php declare(strict_types = 0);

/**
 * Unit tests for ProblemAggregator. Run: tests/run-unit.sh
 */

define('HOST_STATUS_MONITORED', 0);
define('HOST_STATUS_NOT_MONITORED', 1);
define('EVENT_NOT_ACKNOWLEDGED', '0');
define('EVENT_ACKNOWLEDGED', '1');

require '/module/includes/ProblemAggregator.php';

use Modules\HostsTree\Includes\ProblemAggregator;

$failures = 0;
$count = 0;

function check(string $name, $expected, $actual): void {
	global $failures, $count;

	$count++;

	if ($expected === $actual) {
		echo "ok   $name\n";
	}
	else {
		$failures++;
		echo "FAIL $name\n  expected: ".json_encode($expected)."\n  actual:   ".json_encode($actual)."\n";
	}
}

function triggers(string ...$ids): array {
	return array_map(static fn($id) => ['triggerid' => $id], $ids);
}

$hosts = [
	'10' => ['status' => HOST_STATUS_MONITORED, 'triggers' => triggers('100', '101', '102')],
	'20' => ['status' => HOST_STATUS_MONITORED, 'triggers' => triggers('200', '300')],
	'30' => ['status' => HOST_STATUS_MONITORED, 'triggers' => triggers('300')],     // 300 spans hosts 20 and 30
	'40' => ['status' => HOST_STATUS_NOT_MONITORED, 'triggers' => triggers('400')], // disabled
	'50' => ['status' => HOST_STATUS_MONITORED, 'triggers' => []]
];

$problems = [
	['objectid' => '100', 'severity' => '5'],
	['objectid' => '101', 'severity' => '2'],
	['objectid' => '101', 'severity' => '2', 'acknowledged' => '1'],   // two problems of the same multi-problem trigger
	['objectid' => '102', 'severity' => '0'],
	['objectid' => '300', 'severity' => '3'],
	['objectid' => '400', 'severity' => '4'],   // on a disabled host
	['objectid' => '999', 'severity' => '4'],   // trigger of a host the user cannot see
	['objectid' => '200', 'severity' => '9']    // invalid severity
];

$counts = ProblemAggregator::countByHost($hosts, $problems);

check('counts per severity for one host', [1, 0, 2, 0, 0, 1], $counts['10']);
check('multi-host trigger counts for each host (20)', [0, 0, 0, 1, 0, 0], $counts['20']);
check('multi-host trigger counts for each host (30)', [0, 0, 0, 1, 0, 0], $counts['30']);
check('disabled host problems are ignored', false, array_key_exists('40', $counts));
check('hosts without problems are omitted', false, array_key_exists('50', $counts));
check('unknown triggers and invalid severities are ignored', ['10', '20', '30'], array_map('strval', array_keys($counts)));
check('no problems: empty result', [], ProblemAggregator::countByHost($hosts, []));

$unack = ProblemAggregator::countByHost($hosts, $problems, true);
check('unacknowledged only skips acknowledged problems', [1, 0, 1, 0, 0, 1], $unack['10']);
check('unacknowledged only keeps problems without the field', [0, 0, 0, 1, 0, 0], $unack['20']);

check('max severity', 5, ProblemAggregator::maxSeverity([1, 0, 2, 0, 0, 1]));
check('max severity not classified', 0, ProblemAggregator::maxSeverity([3, 0, 0, 0, 0, 0]));
check('max severity none', -1, ProblemAggregator::maxSeverity([0, 0, 0, 0, 0, 0]));
check('max severity of empty counts', -1, ProblemAggregator::maxSeverity([]));

echo "\n".($count - $failures)."/$count passed\n";
exit($failures > 0 ? 1 : 0);
