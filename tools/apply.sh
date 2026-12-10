#!/usr/bin/env bash
# apply.sh - run from anywhere; the project root is the folder above tools/.
#   bash tools/apply.sh            apply
#   bash tools/apply.sh --dry-run  show what would change
set -euo pipefail
ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
cd "$ROOT"
[ -f artisan ] || { echo "artisan not found in $ROOT - extract the zip over the project root first." >&2; exit 1; }
command -v php >/dev/null 2>&1 || { echo "php is not in PATH" >&2; exit 1; }
php tools/apply.php "$@"
