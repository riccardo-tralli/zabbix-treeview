<?php declare(strict_types = 0);

/**
 * Unit tests for the pure path helpers of TreeState (empty folders). Run: tests/run-unit.sh
 */

require '/module/includes/TreeBuilder.php';
require '/module/includes/TagMover.php';
require '/module/includes/TreeState.php';

use Modules\HostsTree\Includes\TreeState;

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

$paths = ['Milano/New', 'Milano/LAN/Empty', 'Milanese', 'Roma/Empty'];

check('movePaths moves the folder and its sub-folders only', ['Torino/New', 'Torino/LAN/Empty', 'Milanese', 'Roma/Empty'],
	TreeState::movePaths($paths, 'Milano', 'Torino')
);
check('movePaths drops duplicates', ['Roma/Empty'], TreeState::movePaths(['Milano/Empty', 'Roma/Empty'], 'Milano', 'Roma'));
check('removePaths removes the folder and its sub-folders', ['Milanese', 'Roma/Empty'],
	TreeState::removePaths($paths, 'Milano')
);
check('keepParentPath keeps the parent of a deleted nested folder', ['Roma/Empty', 'Genova/Porto'],
	TreeState::keepParentPath(['Roma/Empty'], 'Genova/Porto/Molo', false)
);
check('keepParentPath: no parent for a top-level folder', ['Roma/Empty'],
	TreeState::keepParentPath(['Roma/Empty'], 'Genova', false)
);
check('keepParentPath: parent kept by its hosts', ['Roma/Empty'],
	TreeState::keepParentPath(['Roma/Empty'], 'Milano/Empty', true)
);
check('keepParentPath: parent kept by another empty folder inside it', ['Roma/Empty', 'Roma/Other'],
	TreeState::keepParentPath(['Roma/Empty', 'Roma/Other'], 'Roma/Gone', false)
);
check('removeAncestorPaths removes the folder and its parents', ['Milano/New', 'Milanese', 'Roma/Empty'],
	TreeState::removeAncestorPaths(array_merge($paths, ['Milano/LAN']), 'Milano/LAN/Empty')
);
check('isValidPath', [true, true, false, false, false],
	[TreeState::isValidPath('Milano/LAN'), TreeState::isValidPath('/'), TreeState::isValidPath(' Milano'),
		TreeState::isValidPath('Milano//LAN'), TreeState::isValidPath(['x'])]
);

echo "\n".($count - $failures)."/$count passed\n";
exit($failures > 0 ? 1 : 0);
