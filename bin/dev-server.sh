#!/usr/bin/env bash
# Starts a disposable WordPress with the plugin mounted from the working tree.
#
# The plugin talks to the local Xalantis application (see dev/playground-blueprint.json).
# Usage: bin/dev-server.sh [port]
set -euo pipefail

cd "$(dirname "$0")/.."

PORT="${1:-9400}"

# Version 2.0.0 is pinned: later releases of the CLI require Node 24.
exec npx -y @wp-playground/cli@2.0.0 server \
	--port="$PORT" \
	--mount="$PWD:/wordpress/wp-content/plugins/xalantis" \
	--blueprint="$PWD/dev/playground-blueprint.json"
