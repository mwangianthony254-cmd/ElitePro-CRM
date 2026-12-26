#!/bin/sh
set -e
export PORT="${PORT:-80}" APACHE_RUN_DIR=/tmp/apache APACHE_LOCK_DIR=/tmp/apache APACHE_PID_FILE=/tmp/apache/apache.pid
mkdir -p /tmp/apache /tmp/storage/app/private /tmp/storage/app/public /tmp/storage/fonts /tmp/storage/logs /tmp/storage/framework/cache/data /tmp/storage/framework/sessions /tmp/storage/framework/views
if [ "$(id -u)" = 0 ]; then chown -R www-data:www-data /tmp/storage /tmp/apache; fi
. /etc/apache2/envvars
exec apache2 -DFOREGROUND -c "Listen $PORT"
