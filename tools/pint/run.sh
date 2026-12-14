#!/usr/bin/env bash
set -euo pipefail

root="$(cd -- "$(dirname -- "${BASH_SOURCE[0]}")/../.." && pwd)"
command -v php8.3 >/dev/null
php8.3 -r 'exit(PHP_VERSION_ID >= 80300 && PHP_VERSION_ID < 80400 ? 0 : 1);'
test -s "$root/tools/pint/composer.lock"
test -f "$root/tools/pint/vendor/bin/pint"
cd "$root"
exec php8.3 "$root/tools/pint/vendor/bin/pint" "$@"
