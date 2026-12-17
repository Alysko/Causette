#!/bin/sh
set -eu
umask 022

storage=/candidate/storage
tls=/preprod-tls
site_url=https://causette.localhost:39443

if [ "${CAUSETTE_PREPROD_URL:-}" != "$site_url" ]; then
    printf 'Preproduction requires %s.\n' "$site_url" >&2
    exit 1
fi
test -S /run/mysqld/mysqld.sock
test -d "$storage"
test ! -L "$storage"
test -d "$tls"
test ! -L "$tls"

# Work from a snapshot so archive validation and extraction use the same bytes.
stage=$(mktemp -d /candidate/.prepare.XXXXXX)
trap 'rm -rf -- "$stage"' EXIT
cp /candidate.zip "$stage/candidate.zip"
actual_digest=$(sha256sum "$stage/candidate.zip")
if [ "${actual_digest%% *}" != "${CAUSETTE_PREPROD_ARCHIVE_SHA256:-}" ]; then
    printf 'The preproduction archive does not match the verified SHA-256.\n' >&2
    exit 1
fi
unzip -q "$stage/candidate.zip" 'public_html/*' 'storage/.htaccess' 'storage/emojis/*' -d "$stage"
test -f "$stage/public_html/.htaccess"
test -f "$stage/public_html/index.php"
test -f "$stage/storage/emojis/2615.svg"
if [ -n "$(find "$stage/public_html" "$stage/storage" -type l -print -quit)" ]; then
    printf 'The preproduction archive contains a symbolic link.\n' >&2
    exit 1
fi

install -d -m 0700 -o www-data -g www-data "$storage"
for directory in attachments avatars emojis logs; do
    test ! -L "$storage/$directory"
    install -d -m 0700 -o www-data -g www-data "$storage/$directory"
done
test ! -L "$storage/.htaccess"
install -m 0644 "$stage/storage/.htaccess" "$storage/.htaccess"
chown www-data:www-data "$stage"/storage/emojis/*
cp -a "$stage"/storage/emojis/* "$storage/emojis/"

rm -rf -- /candidate/public_html
mv "$stage/public_html" /candidate/public_html

test ! -L "$storage/causette.json"
test ! -L "$storage/setup.json"
if [ ! -e "$storage/causette.json" ] && [ ! -e "$storage/setup.json" ]; then
    runuser -u www-data -- php <<'PHP'
<?php
use Causette\Installation\SetupConfiguration;

require '/candidate/public_html/app/install/SetupConfiguration.php';

$token = getenv('CAUSETTE_PREPROD_BOOTSTRAP_TOKEN');
if ($token === false || !preg_match('/\A[a-f0-9]{64}\z/', $token)) {
    throw new RuntimeException('Preproduction setup requires a 32-byte hexadecimal bootstrap token.');
}
$configuration = [
    'url' => getenv('CAUSETTE_PREPROD_URL'),
    'bootstrap_token' => $token,
    'database' => [
        'host' => 'localhost',
        'name' => 'causette_preprod',
        'user' => 'causette_preprod',
        'password' => getenv('CAUSETTE_PREPROD_DB_PASSWORD'),
    ],
];
SetupConfiguration::validateSite($configuration);
SetupConfiguration::write('/candidate/storage/setup.json', $configuration);
PHP
fi
unset CAUSETTE_PREPROD_BOOTSTRAP_TOKEN CAUSETTE_PREPROD_DB_PASSWORD

chmod 0700 "$tls"
test ! -L "$tls/localhost.key"
test ! -L "$tls/localhost.crt"
if [ ! -e "$tls/localhost.crt" ]; then
    (
        umask 077
        openssl req -x509 -newkey rsa:2048 -nodes -days 825 \
            -subj '/CN=causette.localhost' \
            -addext 'subjectAltName=DNS:causette.localhost' \
            -addext 'basicConstraints=critical,CA:FALSE' \
            -addext 'keyUsage=critical,digitalSignature,keyEncipherment' \
            -addext 'extendedKeyUsage=serverAuth' \
            -keyout "$stage/localhost.key" -out "$stage/localhost.crt" > /dev/null 2>&1
        install -m 0600 "$stage/localhost.key" "$tls/localhost.key"
        install -m 0644 "$stage/localhost.crt" "$tls/localhost.crt"
    )
fi
test -s "$tls/localhost.crt"
test -s "$tls/localhost.key"

rm -rf -- "$stage"
trap - EXIT

printf '%s\n' 'pdo_mysql.default_socket=/run/mysqld/mysqld.sock' > /usr/local/etc/php/conf.d/preprod-socket.ini
a2enmod headers rewrite ssl > /dev/null
a2dissite 000-default > /dev/null
printf '%s\n' 'Listen 443' > /etc/apache2/ports.conf
install -m 0644 /preprod/site.conf /etc/apache2/sites-enabled/001-causette-preprod.conf
apache2ctl -t
exec apache2-foreground
