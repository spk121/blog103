#!/bin/bash
# Install this checkout as a working blog on a disposable machine, following
# the steps in README.md: Apache on 127.0.0.1:8080, gophernicus under xinetd
# on 127.0.0.1:70. Used by .github/workflows/checks.yml.
#
#   sudo tests/site/install.sh
#
# Needs the packages that the workflow installs. It changes the machine's
# Apache and gopher setup, so do not run it on a server you care about. It
# stops if there is a blog here already.
set -euo pipefail

site=/var/www/blog103
book=/var/lib/blog103-guestbook
secret=/var/lib/blog103-guestbook-secret
source=$(cd "$(dirname "$0")/../.." && pwd)

for path in "$site" "$book" "$secret"; do
    if [ -e "$path" ]; then
        echo "$path exists already. Nothing was changed." >&2
        exit 1
    fi
done

# The app. Tests only read the copy, so it belongs to root, except for the
# three directories that the web server writes.
mkdir -p "$site"
tar -C "$source" --exclude=./.git --exclude=./data --exclude=./uploads --exclude=./gopher -cf - . \
    | tar -C "$site" --no-same-owner -xf -
chmod -R u=rwX,go=rX "$site"
mkdir -p "$site/data" "$site/uploads" "$site/gopher/releases"
chown -R www-data: "$site/data" "$site/uploads" "$site/gopher"

# The guest book's directory and key, shared through a group.
getent group guestbook >/dev/null || groupadd --system guestbook
usermod -aG guestbook www-data
usermod -aG guestbook _gophernicus
install -d -o www-data -g guestbook -m 2770 "$book"
install -d -o root -g guestbook -m 750 "$secret"
(umask 077; php -r 'echo bin2hex(random_bytes(32));' > "$secret/key")
chown root:guestbook "$secret/key"
chmod 640 "$secret/key"

cat > /etc/apache2/sites-available/blog103.conf <<EOF
Listen 127.0.0.1:8080
<VirtualHost 127.0.0.1:8080>
    DocumentRoot $site
    ErrorLog \${APACHE_LOG_DIR}/blog103-error.log
    CustomLog \${APACHE_LOG_DIR}/blog103-access.log combined
    <Directory $site>
        AllowOverride AuthConfig FileInfo
        Require all granted
    </Directory>
</VirtualHost>
EOF
a2enmod -q headers
a2ensite -q blog103

# Debian's package may already be listening on port 70 through systemd.
if [ -d /run/systemd/system ]; then
    systemctl disable --now gophernicus.socket
fi
cat > /etc/xinetd.d/blog103-gopher <<EOF
service gopher
{
    socket_type = stream
    protocol    = tcp
    wait        = no
    user        = _gophernicus
    groups      = yes
    bind        = 127.0.0.1
    port        = 70
    server      = /usr/sbin/gophernicus
    server_args = -h localhost -r $site/gopher/current
    disable     = no
}
EOF

echo "Installed in $site. Start apache2 and xinetd when you need them."
