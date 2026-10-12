#!/usr/bin/env bash
#
# Builds build/xalantis.zip, the archive distributed to customers.
# Everything listed in .distignore is excluded.

set -euo pipefail

plugin_slug="xalantis"
repository_root="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
build_directory="${repository_root}/build"
staging_directory="${build_directory}/${plugin_slug}"

rm -rf "${build_directory}"
mkdir -p "${staging_directory}"

rsync --archive --exclude-from="${repository_root}/.distignore" "${repository_root}/" "${staging_directory}/"

(cd "${build_directory}" && zip --quiet --recurse-paths "${plugin_slug}.zip" "${plugin_slug}")

echo "Built ${build_directory}/${plugin_slug}.zip"
