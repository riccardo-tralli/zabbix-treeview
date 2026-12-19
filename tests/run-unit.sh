#!/usr/bin/env bash
# Run the PHP unit tests in a throwaway php:cli container (the frontend image has no PHP CLI).
set -euo pipefail
cd "$(dirname "$0")/.."
status=0
for test in tests/unit/*Test.php; do
	docker run --rm -v "$PWD/module:/module:ro" -v "$PWD/tests:/tests:ro" php:8.4-cli-alpine \
		php -d zend.assertions=1 "/$test" || status=1
done
exit $status
