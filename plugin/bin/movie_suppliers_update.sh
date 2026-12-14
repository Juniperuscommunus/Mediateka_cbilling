#!/bin/sh
set -eu
ROOT=$(CDPATH= cd -- "$(dirname -- "$0")/.." && pwd)
exec "$FS_PREFIX/firmware_ext/php/php-cgi" -q -f "$ROOT/bin/update_supplier.php"
