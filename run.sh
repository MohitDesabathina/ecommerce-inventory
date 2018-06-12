#!/bin/sh
set -eu
cd "$(dirname "$0")"
sh ./setup.sh offline
if [ "$(uname -s)-$(uname -m)" = Darwin-arm64 ]; then
  export PATH="$PWD/.tools/apple-php:$PATH"
fi
exec php -d display_errors=0 -S 127.0.0.1:8731 -t public public/router.php
