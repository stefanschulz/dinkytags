#!/usr/bin/env bash
# Run the unit suite on the container's PHP (8.3), not the host's.
#
# The plugin runs on whatever the site runs — usually 8.2/8.3, rarely the newest.
# The working tree is mounted read-only, so PHPUnit's cache goes to /tmp.
#
# Needs `composer install` on the host first (vendor/ is mounted in from there).
set -euo pipefail
cd "$(dirname "$0")"

# Git Bash on Windows rewrites /repo into a Windows path before Docker sees it.
export MSYS_NO_PATHCONV=1

docker compose -f docker-compose.yml exec -T joomla \
  php /repo/vendor/bin/phpunit \
  --configuration /repo/phpunit.xml.dist \
  --cache-directory /tmp/phpunit \
  "$@"
