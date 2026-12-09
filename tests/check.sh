#!/usr/bin/env bash
set -Eeuo pipefail
cd "$(dirname "${BASH_SOURCE[0]}")/.."
php -l bitrix_redis_cleanup.php
bash -n install.sh
php bitrix_redis_cleanup.php --self-test
php tests/test_metrics.php
sed -e 's#@INSTALL_DIR@#/usr/scripts/bitrix_redis_cleanup#g' -e 's#@RUNTIME_USER@#root#g' -e 's#@RUNTIME_GROUP@#root#g' logrotate.conf > /tmp/bitrix-redis-cleanup-logrotate-test-$$.conf
trap 'rm -f /tmp/bitrix-redis-cleanup-logrotate-test-$$.conf' EXIT
logrotate -d /tmp/bitrix-redis-cleanup-logrotate-test-$$.conf >/dev/null
printf 'Release checks OK.\n'
