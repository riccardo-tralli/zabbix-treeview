<?php declare(strict_types = 0);

/**
 * Unit tests for TagMover. Run: tests/run-unit.sh
 */

define('ZBX_TAG_MANUAL', 0);
define('ZBX_TAG_AUTOMATIC', 1);

require '/module/includes/TreeBuilder.php';
require '/module/includes/TagMover.php';

use Modules\HostsTree\Includes\TagMover;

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

function tag(string $tag, string $value, int $automatic = ZBX_TAG_MANUAL): array {
	return ['tag' => $tag, 'value' => $value, 'automatic' => $automatic];
}

function error_code(callable $fn): int {
	try {
		$fn();
	}
	catch (RuntimeException $e) {
		return $e->getCode();
	}

	return 0;
}

$tags = [tag('tree', 'Milano/LAN/Server'), tag('env', 'prod')];

check('move replaces the folder tag and keeps other tags',
	[['tag' => 'env', 'value' => 'prod'], ['tag' => 'tree', 'value' => 'Roma/DMZ']],
	TagMover::move($tags, 'tree', 'Milano/LAN/Server', 'Roma/DMZ')
);

check('source matches the normalized value',
	[['tag' => 'tree', 'value' => 'Roma']],
	TagMover::move([tag('tree', ' Milano / LAN ')], 'tree', 'Milano/LAN', 'Roma')
);

check('move to Unclassified removes the folder tag',
	[['tag' => 'env', 'value' => 'prod']],
	TagMover::move($tags, 'tree', 'Milano/LAN/Server', '/')
);

check('move from Unclassified adds the folder tag',
	[['tag' => 'env', 'value' => 'lab'], ['tag' => 'tree', 'value' => 'Torino/LAN']],
	TagMover::move([tag('env', 'lab')], 'tree', '/', 'Torino/LAN')
);

check('empty folder tags are dropped when moving out of Unclassified',
	[['tag' => 'tree', 'value' => 'Torino']],
	TagMover::move([tag('tree', ' / ')], 'tree', '/', 'Torino')
);

check('host in two folders keeps the other folder',
	[['tag' => 'tree', 'value' => 'Torino'], ['tag' => 'tree', 'value' => 'Napoli']],
	TagMover::move([tag('tree', 'Milano'), tag('tree', 'Torino')], 'tree', 'Milano', 'Napoli')
);

check('no duplicate when the host is already in the target through another tag',
	[['tag' => 'tree', 'value' => 'Torino']],
	TagMover::move([tag('tree', 'Milano'), tag('tree', 'Torino')], 'tree', 'Milano', 'Torino')
);

check('automatic tags are not returned (host.update keeps them)',
	[['tag' => 'tree', 'value' => 'Roma']],
	TagMover::move([tag('tree', 'Milano'), tag('os', 'linux', ZBX_TAG_AUTOMATIC)], 'tree', 'Milano', 'Roma')
);

check('custom tag name: only that tag is moved, a "tree" tag is an ordinary tag',
	[['tag' => 'tree', 'value' => 'A'], ['tag' => 'location', 'value' => 'B']],
	TagMover::move([tag('location', 'A'), tag('tree', 'A')], 'location', 'A', 'B')
);

check('same folder is rejected', TagMover::ERROR_SAME_FOLDER,
	error_code(fn() => TagMover::move($tags, 'tree', 'Roma', 'Roma'))
);
check('host not in the source folder is rejected', TagMover::ERROR_NOT_IN_SOURCE,
	error_code(fn() => TagMover::move($tags, 'tree', 'Roma/DMZ', 'Torino'))
);
check('"from Unclassified" with a folder tag is rejected', TagMover::ERROR_NOT_IN_SOURCE,
	error_code(fn() => TagMover::move($tags, 'tree', '/', 'Torino'))
);
check('automatic folder tag cannot be moved', TagMover::ERROR_AUTOMATIC_TAG,
	error_code(fn() => TagMover::move([tag('tree', 'Milano', ZBX_TAG_AUTOMATIC)], 'tree', 'Milano', 'Roma'))
);

// moveFolder: rename / move a whole folder.
$tags = [tag('tree', 'Milano/LAN'), tag('tree', ' Milano / LAN / Server '), tag('tree', 'Milanese'), tag('env', 'prod')];

check('moveFolder replaces the prefix of the folder and its sub-folders, keeps lookalike names',
	[['tag' => 'tree', 'value' => 'Roma/LAN'], ['tag' => 'tree', 'value' => 'Roma/LAN/Server'],
		['tag' => 'tree', 'value' => 'Milanese'], ['tag' => 'env', 'value' => 'prod']],
	TagMover::moveFolder($tags, 'tree', 'Milano', 'Roma')
);
check('moveFolder into another folder',
	[['tag' => 'tree', 'value' => 'Roma/Milano/LAN']],
	TagMover::moveFolder([tag('tree', 'Milano/LAN')], 'tree', 'Milano', 'Roma/Milano')
);
check('moveFolder merges with an existing folder without duplicates',
	[['tag' => 'tree', 'value' => 'Roma']],
	TagMover::moveFolder([tag('tree', 'Roma'), tag('tree', 'Milano')], 'tree', 'Milano', 'Roma')
);
check('moveFolder merge keeps one tag when the existing one comes later',
	[['tag' => 'tree', 'value' => 'Roma']],
	TagMover::moveFolder([tag('tree', 'Milano'), tag('tree', 'Roma')], 'tree', 'Milano', 'Roma')
);
check('moveFolder keeps automatic tags out of the result',
	[['tag' => 'tree', 'value' => 'Roma']],
	TagMover::moveFolder([tag('tree', 'Milano'), tag('os', 'linux', ZBX_TAG_AUTOMATIC)], 'tree', 'Milano', 'Roma')
);
check('moveFolder into itself is rejected', TagMover::ERROR_INTO_ITSELF,
	error_code(fn() => TagMover::moveFolder($tags, 'tree', 'Milano', 'Milano/LAN/New'))
);
check('moveFolder to the same path is rejected', TagMover::ERROR_SAME_FOLDER,
	error_code(fn() => TagMover::moveFolder($tags, 'tree', 'Milano', 'Milano'))
);
check('moveFolder of a host outside the folder is rejected', TagMover::ERROR_NOT_IN_SOURCE,
	error_code(fn() => TagMover::moveFolder([tag('tree', 'Milanese')], 'tree', 'Milano', 'Roma'))
);
check('moveFolder with an automatic tag inside the folder is rejected', TagMover::ERROR_AUTOMATIC_TAG,
	error_code(fn() => TagMover::moveFolder([tag('tree', 'Milano/LAN', ZBX_TAG_AUTOMATIC)], 'tree', 'Milano', 'Roma'))
);
check('isInside', [true, false, false],
	[TagMover::isInside('Milano/LAN', 'Milano'), TagMover::isInside('Milano', 'Milano'), TagMover::isInside('Milanese', 'Milano')]
);

echo "\n".($count - $failures)."/$count passed\n";
exit($failures > 0 ? 1 : 0);
