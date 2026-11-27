#!/bin/bash
# LevalsBoard · Convert an existing SQLite test instance to MySQL + Redis + Horizon (run as root)
set -euo pipefail
APP=${APP:-/www/wwwroot/levalsboard}; [ -d "$APP/server" ] || APP=/www/wwwroot/levals-vpn
SRV="$APP/server"; ENVF="$SRV/.env"
F="$APP/bin/frankenphp"; [ -x "$F" ] || F="$SRV/frankenphp"
PROG=${PROG:-levalsboard}
export PATH="/www/server/mysql/bin:/www/server/redis/src:/usr/local/bin:/usr/bin:/bin:$PATH"
say(){ echo -e "\n==> $*"; }
WEBUSER=${WEBUSER:-$(id -u www >/dev/null 2>&1 && echo www || echo www-data)}
asw(){ if command -v sudo >/dev/null; then sudo -u "$WEBUSER" "$@"; else runuser -u "$WEBUSER" -- "$@"; fi; }

DB_NAME=${DB_NAME:-levalsboard}; DB_USER=${DB_USER:-levalsboard}; DB_HOST=${DB_HOST:-127.0.0.1}; DB_PORT=${DB_PORT:-3306}
[ -n "${DB_PASS:-}" ] || { echo "Missing DB_PASS='your-mysql-password'"; exit 1; }
grep -qE '^VPN_DB=mysql' "$ENVF" && { echo "Already running on MySQL."; exit 0; }

setenv(){
  K="$1" V="$2" "$F" php-cli -r '$f=$argv[1]; $k=getenv("K"); $v=getenv("V"); $l=@file($f, FILE_IGNORE_NEW_LINES) ?: []; $hit=false;
    foreach ($l as $i=>$x) if (preg_match("/^".preg_quote($k,"/")."=/", $x)) { $l[$i]="$k=$v"; $hit=true; } if (!$hit) $l[]="$k=$v"; file_put_contents($f, implode("\n", $l)."\n");' "$ENVF"
}

TS=$(date +%Y%m%d-%H%M%S)
cp -a "$ENVF" "$SRV/.env.bak-sqlite-$TS"
SQ=$(grep -E '^VPN_SQLITE=' "$ENVF" | cut -d= -f2- | tr -d '"\r' || true); SQ=${SQ:-$SRV/storage/app/vpn/vpn.sqlite}
setenv DB_HOST "$DB_HOST"; setenv DB_PORT "$DB_PORT"; setenv DB_DATABASE "$DB_NAME"; setenv DB_USERNAME "$DB_USER"; setenv DB_PASSWORD "\"$DB_PASS\""

say "Copying SQLite data to MySQL ($DB_HOST:$DB_PORT/$DB_NAME)..."
(cd "$SRV" && asw "$F" php-cli artisan config:clear -q && asw "$F" php-cli artisan vpn:to-mysql --src="$SQ" --force)

setenv VPN_DB mysql; setenv DB_CONNECTION mysql
setenv QUEUE_CONNECTION redis; setenv CACHE_STORE redis; setenv VPN_REDIS 1
[ -n "${REDIS_PASS:-}" ] && setenv REDIS_PASSWORD "\"$REDIS_PASS\""
(cd "$SRV" && asw "$F" php-cli artisan config:clear -q) || true
say "Converted to MySQL + Redis + Horizon successfully. Restart $PROG via Supervisor / systemd."
