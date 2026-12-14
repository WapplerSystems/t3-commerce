#!/usr/bin/env bash
# Runs the ws_commerce test suites in the ddev project this package lives in (packages/wapplersystems/commerce).
#   Build/Scripts/runTests.sh [-s unit|functional] [phpunit arguments …]
# Functional tests create their own databases (func_<hash>) on the ddev db service and drop them afterwards.
set -euo pipefail
suite=unit
if [[ "${1:-}" == "-s" ]]; then suite="$2"; shift 2; fi
case "$suite" in
    unit) config=UnitTests.xml ;;
    functional) config=FunctionalTests.xml ;;
    *) echo "unknown suite: $suite (unit|functional)" >&2; exit 2 ;;
esac
package="packages/wapplersystems/commerce"
# arguments quoted: they pass through a shell again in "ddev exec" (e.g. --filter 'A|B')
args=""
if (($#)); then args=$(printf ' %q' "$@"); fi
cmd="vendor/bin/phpunit -c $package/Build/phpunit/$config$args"
env="typo3DatabaseDriver=mysqli typo3DatabaseHost=db typo3DatabasePort=3306 typo3DatabaseUsername=root typo3DatabasePassword=root typo3DatabaseName=func"
if [[ "${IS_DDEV_PROJECT:-}" == "true" ]]; then
    cd /var/www/html && eval "exec env $env $cmd"
fi
cd "$(dirname "$0")/../../../../.." && exec ddev exec "$env $cmd"
