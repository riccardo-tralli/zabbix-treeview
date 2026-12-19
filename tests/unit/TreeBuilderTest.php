<?php declare(strict_types = 0);

/**
 * Dependency-free unit tests for the module's pure PHP classes.
 *
 * Run: tests/run-unit.sh   (php:cli container, the module is mounted at /module)
 */

require '/module/includes/TreeBuilder.php';

use Modules\HostsTree\Includes\TreeBuilder;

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

function host(string $hostid, string $name, array $tags = []): array {
	return ['hostid' => $hostid, 'name' => $name, 'tags' => $tags];
}

function names(array $folders): array {
	return array_column($folders, 'name');
}

// normalizePath
check('normalize trims segments and drops empty ones', 'Milano/LAN/Server',
	TreeBuilder::normalizePath(' Milano / LAN//Server/ ')
);
check('normalize of separators only is empty', '', TreeBuilder::normalizePath(' / // '));
check('normalize keeps inner spaces', 'Sede Centrale/Piano 1', TreeBuilder::normalizePath('Sede Centrale / Piano 1'));

// getHostPaths
check('host paths: only the configured tag, distinct, normalized', ['Roma/DMZ', 'Torino'],
	TreeBuilder::getHostPaths([
		['tag' => 'tree', 'value' => 'Roma/DMZ'],
		['tag' => 'tree', 'value' => 'Roma / DMZ'],
		['tag' => 'env', 'value' => 'prod'],
		['tag' => 'tree', 'value' => 'Torino'],
		['tag' => 'tree', 'value' => '/']
	], 'tree')
);
check('host paths: tag name is case-sensitive', [], TreeBuilder::getHostPaths([['tag' => 'Tree', 'value' => 'X']], 'tree'));

// build
$tree = TreeBuilder::build([
	'1' => host('1', 'srv-10', [['tag' => 'tree', 'value' => 'Milano/LAN/Server']]),
	'2' => host('2', 'srv-9', [['tag' => 'tree', 'value' => 'Milano/LAN/Server']]),
	'3' => host('3', 'web', [['tag' => 'tree', 'value' => 'roma/DMZ']]),
	'4' => host('4', 'orphan', [['tag' => 'env', 'value' => 'x']]),
	'5' => host('5', 'empty-tag', [['tag' => 'tree', 'value' => '']]),
	'6' => host('6', 'site-level', [['tag' => 'tree', 'value' => 'Milano']]),
	'7' => host('7', 'two-places', [['tag' => 'tree', 'value' => 'Milano/LAN'], ['tag' => 'tree', 'value' => 'Torino']]),
	'8' => host('8', 'numeric', [['tag' => 'tree', 'value' => '2024/10']]),
	'9' => host('9', 'numeric-2', [['tag' => 'tree', 'value' => '2024/9']])
], 'tree');

check('root is an anonymous folder', ['', ''], [$tree['name'], $tree['path']]);
check('top-level folders sorted naturally, Unclassified last', ['2024', 'Milano', 'roma', 'Torino', ''],
	names($tree['folders'])
);

$unclassified = end($tree['folders']);
check('unclassified folder flag and key', [true, TreeBuilder::UNCLASSIFIED_PATH],
	[$unclassified['unclassified'], $unclassified['path']]
);
check('hosts without (valid) tag go to Unclassified, sorted', ['5', '4'], $unclassified['hostids']);

$milano = $tree['folders'][1];
check('host directly in a site folder', ['6'], $milano['hostids']);
check('sub-folder path', 'Milano/LAN', $milano['folders'][0]['path']);
check('host in two folders appears in both (Milano/LAN)', ['7'], $milano['folders'][0]['hostids']);
check('host in two folders appears in both (Torino)', ['7'], $tree['folders'][3]['hostids']);
check('hosts sorted by natural name', ['2', '1'], $milano['folders'][0]['folders'][0]['hostids']);
check('numeric folder names are strings and sorted naturally', ['9', '10'], names($tree['folders'][0]['folders']));
check('numeric folder path', '2024/9', $tree['folders'][0]['folders'][0]['path']);

$empty = TreeBuilder::build([], 'tree');
check('no hosts: no folders', [], $empty['folders']);

$with_extra = TreeBuilder::build([['hostid' => '1', 'name' => 'a', 'tags' => [['tag' => 'tree', 'value' => 'Milano']]]],
	'tree', ['Milano/New', 'Roma/Empty/Deep', ' bad / path ', '']
);
check('extra paths add empty folders with their parents', ['Milano', 'Roma'], names($with_extra['folders']));
check('extra path inside an existing folder', ['Milano/New'], array_column($with_extra['folders'][0]['folders'], 'path'));
check('extra folders have no hosts', [[], []],
	[$with_extra['folders'][1]['hostids'], $with_extra['folders'][1]['folders'][0]['folders'][0]['hostids']]
);

echo "\n".($count - $failures)."/$count passed\n";
exit($failures > 0 ? 1 : 0);
