#!/bin/sh
set -eu
cd "$(dirname "$0")"
case "${1:-online}" in online|offline) ;; *) exit 2;; esac
if [ "$(uname -s)-$(uname -m)" = Darwin-arm64 ]; then
  read -r archive expected < runtime.macos-arm64.lock
  [ "$archive" = php-8.4.29-cli-macos-aarch64.tar.gz ] || exit 1
  mkdir -p .tools/cache
  package=".tools/cache/$archive"
  if [ ! -f "$package" ]; then
    if [ "${1:-online}" = offline ]; then echo "Missing $archive" >&2; exit 1; fi
    curl -fLsS --proto '=https' --proto-redir '=https' "https://dl.static-php.dev/v3/php-bin/common/$archive" -o "$package"
  fi
  printf '%s  %s\n' "$expected" "$package" | shasum -a 256 -c -
  if [ ! -e .tools/apple-php ]; then
    stage=$(mktemp -d .tools/php.XXXXXXXX)
    tar -xzf "$package" -C "$stage" php
    mv "$stage" .tools/apple-php
  fi
  [ -x .tools/apple-php/php ] || exit 1
  tar -xOzf "$package" php | cmp - .tools/apple-php/php
  export PATH="$PWD/.tools/apple-php:$PATH"
fi
php -r 'exit(PHP_VERSION === "8.4.29" && extension_loaded("pdo_sqlite") ? 0 : 1);' || {
  echo 'Provide PHP 8.4.29 with PDO SQLite on PATH.' >&2
  exit 1
}
read -r runner digest < phpunit.lock
[ "$runner" = phpunit-13.5.7.phar ] || exit 1
mkdir -p .tools/cache
file=".tools/cache/$runner"
if [ ! -f "$file" ]; then
  if [ "${1:-online}" = offline ]; then echo "Missing $runner" >&2; exit 1; fi
  curl -fLsS --proto '=https' --proto-redir '=https' "https://phar.phpunit.de/$runner" -o "$file"
fi
printf '%s  %s\n' "$digest" "$file" | shasum -a 256 -c -
php "$file" --version
echo 'PHP and PDO SQLite ready.'
