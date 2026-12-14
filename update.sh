#!/usr/bin/env bash
# Update an existing Nối VPN deployment. See docs/CAI-DAT.md for the first migration.
set -euo pipefail
cd "$(dirname "$0")"
if [[ ! -e .env ]] || [[ "$(git branch --show-current)" != master ]]; then
    echo "Cần có .env và nhánh master của bản Nối VPN. Xem docs/CAI-DAT.md." >&2
    exit 1
fi
if [[ -n "$(git status --porcelain --untracked-files=no)" ]]; then
    echo "Có thay đổi cục bộ. Hãy lưu chúng trước khi cập nhật." >&2
    exit 1
fi
git pull --ff-only origin master
composer install --no-dev --prefer-dist --optimize-autoloader --no-interaction
php artisan config:clear
php artisan noi:devices
php artisan view:clear
php artisan config:cache
php artisan horizon:terminate
echo "Đã cập nhật. Kiểm tra Supervisor đã khởi động lại Horizon và node đã đồng bộ."
