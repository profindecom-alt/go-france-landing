#!/bin/sh
# Make sure the leads folder exists and is writable by Apache/PHP,
# even when /data is a fresh or host-mounted volume owned by root.
set -e
mkdir -p "${LEADS_DIR:-/data/leads}"
chown -R www-data:www-data "${LEADS_DIR:-/data/leads}"
exec docker-php-entrypoint "$@"
