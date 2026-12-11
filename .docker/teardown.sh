#!/usr/bin/env bash
# Remove the test stack including its volumes (irreversible). setup.sh rebuilds it.
# The shared dev-proxy network and the images stay.
set -euo pipefail
cd "$(dirname "$0")"

docker compose -f docker-compose.yml down -v --remove-orphans
