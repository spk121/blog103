#!/bin/bash
# Build and start the container with the commands in README.md, "Docker",
# taken from the file itself so that a mistake there shows up here.
#
#   tests/docker/start.sh          build the image, create the volumes, run it
#   tests/docker/start.sh again    replace the container, keeping the volumes
#
# Uses ports 80 and 70 and the README's names (blog103, blog103-data, ...), so
# run it on a disposable machine. It stops if there is a container called
# blog103, unless told to replace it.
set -euo pipefail
cd "$(dirname "$0")/../.."

# The first bash block of the section.
commands=$(awk '
    /^## /            { section = ($0 == "## Docker") }
    section && /^```/ { if (inside) exit; inside = 1; next }
    inside            { print }
' README.md)

# The guest book's key has a volume of its own. A lost key is replaced
# without any error, so compare it.
key_sum() {
    docker exec blog103 sha256sum /var/lib/blog103-guestbook-secret/key
}

key=
if [ "${1:-}" = again ]; then
    key=$(key_sum)
    docker rm -f blog103
    commands=$(sed -n '/^docker run /,$p' <<< "$commands")
elif docker container inspect blog103 >/dev/null 2>&1; then
    echo "There is a container called blog103 already. Nothing was changed." >&2
    exit 1
else
    grep -q '^docker build ' <<< "$commands"
fi
grep -q '^docker run ' <<< "$commands"

bash -euxo pipefail -c "$commands"

answering=
# Wait until both servers answer.
curl --fail --silent --show-error --output /dev/null --noproxy '*' \
    --retry 30 --retry-delay 1 --retry-all-errors http://127.0.0.1/login.php
for try in $(seq 30); do
    if [ -n "$(printf '/\r\n' | timeout 5 nc -w 3 127.0.0.1 70)" ]; then
        answering=yes
        break
    fi
    sleep 1
done
if [ -z "$answering" ]; then
    echo "The gopher server does not answer." >&2
    exit 1
fi

if [ -n "$key" ] && [ "$(key_sum)" != "$key" ]; then
    echo "The guest book's key did not survive replacing the container." >&2
    exit 1
fi
