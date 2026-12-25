#!/bin/bash
# Check that an image holds the app and nothing else of ours: no tests, no
# repository files, no data, no leftovers from the build.
#
#   tests/docker/image.sh blog103
set -euo pipefail
cd "$(dirname "$0")/../.."

work=$(mktemp -d)
container=$(docker create "$1")
trap 'docker rm -f "$container" >/dev/null; rm -rf "$work"' EXIT

# Every path in the image that is not a directory, as it is before any
# container has run.
docker export "$container" | tar -tf - | grep -v '/$' | sort > "$work/all"

# The app directory must match this list exactly. A new kind of file has to
# be added here on purpose.
{
    git ls-files ':(glob)*.php' ':(glob)*.css' tools
    echo gopher/current
} | sort > "$work/expected"
sed -n 's#^var/www/html/##p' "$work/all" | sort > "$work/found"
if ! diff -u --label expected --label "in the image" "$work/expected" "$work/found"; then
    echo "The app directory is not what it should be; see above." >&2
    exit 1
fi

# Scratch and cache directories, and editor or version control leftovers.
if grep -E \
    -e '^(tmp|var/tmp|root/\.cache|home|var/lib/apt/lists|var/lib/blog103[^/]*)/' \
    -e '^var/cache/apt/.*\.(deb|bin)$' \
    -e '(~|\.(swp|orig|rej|bak|tmp|pyc|sqlite|sqlite-wal|sqlite-shm))$' \
    -e '(^|/)(\.git|\.github|\.DS_Store|__pycache__)(/|$)' \
    "$work/all" > "$work/garbage"; then
    echo "Leftovers in the image:" >&2
    cat "$work/garbage" >&2
    exit 1
fi

echo "ok  the image holds the app's $(wc -l < "$work/expected") files, with no tests or leftovers"
