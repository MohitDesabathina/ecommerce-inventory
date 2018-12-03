#!/bin/sh
set -eu
cd "$(dirname "$0")"
case "${1:-fast}" in fast|full) ;; *) exit 2;; esac
sh ./setup.sh offline
if [ "$(uname -s)-$(uname -m)" = Darwin-arm64 ]; then
  export PATH="$PWD/.tools/apple-php:$PATH"
fi
for file in src/*.php public/*.php tests/*.php; do php -l "$file"; done
php .tools/cache/phpunit-13.5.7.phar --no-configuration --do-not-record-test-run-history --fail-on-phpunit-deprecation tests/InventoryTest.php
php tests/reserve.php
php tests/lifecycle.php
php tests/supply.php
if [ "${1:-fast}" = full ]; then
    php tests/full.php
    php tests/recovery.php
fi
