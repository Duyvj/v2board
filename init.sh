#!/usr/bin/env bash
set -euo pipefail
cd "$(dirname "$0")"
if [[ -e .env || -e config/v2board.php ]]; then
    echo "Đã có cấu hình. Xem phần nâng cấp trong docs/CAI-DAT.md." >&2
    exit 1
fi
composer install --no-dev --prefer-dist --optimize-autoloader --no-interaction
php artisan v2board:install
