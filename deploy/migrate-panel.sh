#!/bin/bash
# LevalsBoard · Migrate from Xboard / Xboard dev / V2Board (1.7.3, 1.7.4, dev)
#
# Usage (aaPanel / Native install):
#   bash /www/wwwroot/levalsboard/../deploy/migrate-panel.sh \
#     --host=127.0.0.1 --port=3306 --database=xboard --username=xboard --password='YourOldDbPass' \
#     --currency=VND --dry-run
#
# Usage (Docker Compose / 1Panel / aaPanel + Docker):
#   docker exec -it levalsboard-app frankenphp php-cli artisan vpn:migrate-panel \
#     --host=172.17.0.1 --port=3306 --database=xboard --username=xboard --password='YourOldDbPass' \
#     --currency=VND --force

# Mật khẩu CSDL nguồn: nên truyền qua biến môi trường để không lộ trong `ps` / lịch sử shell:
#   read -rs SRC_DB_PASSWORD && export SRC_DB_PASSWORD && bash migrate-panel.sh --host=... --database=... --username=... --dry-run

set -euo pipefail

if command -v docker >/dev/null 2>&1 && docker ps --format '{{.Names}}' 2>/dev/null | grep -qx 'levalsboard-app'; then
  exec docker exec -i ${SRC_DB_PASSWORD:+-e SRC_DB_PASSWORD} levalsboard-app frankenphp php-cli /app/server/artisan vpn:migrate-panel "$@"
fi

APP=${APP:-/www/wwwroot/levalsboard}
[ -d "$APP/server" ] || APP=/www/wwwroot/levals-vpn
F="$APP/bin/frankenphp"
[ -x "$F" ] || F="$APP/server/frankenphp"

cd "$APP/server"
exec "$F" php-cli artisan vpn:migrate-panel "$@"
