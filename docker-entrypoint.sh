#!/bin/bash
set -euo pipefail

mkdir -p /var/www/html/data /var/www/html/uploads /var/www/html/gopher/releases
if [ -e /var/www/html/gopher/current ] && [ ! -L /var/www/html/gopher/current ]; then
    echo "error: /var/www/html/gopher/current exists but is not a symlink" >&2
    exit 1
fi
if [ ! -e /var/www/html/gopher/current ]; then
    mkdir -p /var/www/html/gopher/releases/empty
    ln -sfn releases/empty /var/www/html/gopher/current
fi
chown -R www-data:www-data /var/www/html/data /var/www/html/uploads /var/www/html/gopher
chmod 755 /var/www/html/data /var/www/html/uploads /var/www/html/gopher
# The guest book is written by both the web app (www-data) and the gopher
# server (_gophernicus), through the shared guestbook group.
mkdir -p /var/lib/blog103-guestbook
chown -R www-data:guestbook /var/lib/blog103-guestbook
chmod 2770 /var/lib/blog103-guestbook
find /var/lib/blog103-guestbook -type f -exec chmod 660 {} +

mkdir -p /var/lib/blog103-guestbook-secret
chown root:guestbook /var/lib/blog103-guestbook-secret
chmod 750 /var/lib/blog103-guestbook-secret
if [ ! -e /var/lib/blog103-guestbook-secret/key ]; then
    key_tmp=$(mktemp /var/lib/blog103-guestbook-secret/.key.XXXXXXXX)
    php -r 'echo bin2hex(random_bytes(32));' > "$key_tmp"
    chown root:guestbook "$key_tmp"
    chmod 640 "$key_tmp"
    ln "$key_tmp" /var/lib/blog103-guestbook-secret/key 2>/dev/null || true
    rm -f "$key_tmp"
fi

apache2ctl -D FOREGROUND &
apache_pid=$!

/usr/sbin/xinetd -dontfork -stayalive &
xinetd_pid=$!

status=0
trap 'status=$?; kill "$apache_pid" "$xinetd_pid" 2>/dev/null || true; wait "$apache_pid" "$xinetd_pid" 2>/dev/null || true; exit "$status"' EXIT

wait -n "$apache_pid" "$xinetd_pid" || status=$?
kill "$apache_pid" "$xinetd_pid" 2>/dev/null || true
wait "$apache_pid" "$xinetd_pid" 2>/dev/null || true
exit "$status"
