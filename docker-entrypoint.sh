#!/bin/sh
# The SQLite database lives in /data so redeploys do not erase it.
set -e
mkdir -p /data
chown -R www-data:www-data /data
exec docker-php-entrypoint "$@"
