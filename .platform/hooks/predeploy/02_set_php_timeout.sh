#!/bin/bash
set -e

# PBI-106936: the earlier version of this hook (PR 1077) appended
# request_terminate_timeout = 1200s and php_admin_value[max_execution_time] = 1200
# to the PHP-FPM pool. Those lines stay on an instance after a deploy, so this hook
# now removes them. The pool then matches master: no request_terminate_timeout,
# and max_execution_time comes from php.ini (60, set in .ebextensions).
# Only uncommented lines are removed; the commented defaults in www.conf stay.

PHP_FPM_POOL="/etc/php-fpm.d/www.conf"

if grep -qE "^(request_terminate_timeout|php_admin_value\[max_execution_time\])" "$PHP_FPM_POOL"; then
  sed -i -E "/^(request_terminate_timeout|php_admin_value\[max_execution_time\])[[:space:]]*=/d" "$PHP_FPM_POOL"
  systemctl restart php-fpm
fi
