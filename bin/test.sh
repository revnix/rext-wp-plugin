#!/usr/bin/env bash
#
# Runs the plugin's tests in Docker, with its own database, and removes both containers after.
#
#   bin/test.sh                      newest WordPress on PHP 8.5
#   bin/test.sh 7.4 5.6              WordPress 5.6 on PHP 7.4
#   bin/test.sh 8.5 latest --filter json_ld
#   WP_MULTISITE=1 bin/test.sh       as a network of sites
#
set -euo pipefail

cd "$(dirname "$0")/.."

export PHP_VERSION="${1:-8.5}" WP_VERSION="${2:-latest}" WP_MULTISITE="${WP_MULTISITE:-0}"
export HOST_USER="$(id -u):$(id -g)"
project="${REXT_AI_TESTS_PROJECT:-rext-ai-publisher-tests}"

compose() { docker compose -p "$project" -f tests/docker/compose.yml "$@"; }
trap 'compose down --volumes >/dev/null 2>&1' EXIT

compose build --quiet tests
compose run --rm composer
compose run --rm tests "${@:3}"
