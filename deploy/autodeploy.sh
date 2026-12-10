#!/bin/bash
# LevalsBoard · Zero-Downtime Auto-Update & Rollback (cron every minute, root)
set -u
CONF=/root/levalsboard-autodeploy.env; [ -f "$CONF" ] && . "$CONF"
REPO=${REPO:-/root/levalsboard-repo}
APP=${APP:-/www/wwwroot/levalsboard}
SRV="$APP/server"
BRANCH=${BRANCH:-main}
PROG=${PROG:-levalsboard}
PORT=${PORT:-$(grep -E '^VPN_PORT=' "$SRV/.env" 2>/dev/null | cut -d= -f2 | tr -d '"\r')}
PORT=${PORT:-8110}
STATE=/var/lib/levalsboard-autodeploy; mkdir -p "$STATE/backup"
export PATH="/www/server/php/84/bin:/www/server/php/83/bin:/usr/local/bin:/usr/bin:/bin:$PATH"
exec 8>/run/levalsboard-autodeploy.lock; flock -n 8 || exit 0
log(){ echo "$(date '+%F %T') $*"; }
WEBUSER=${WEBUSER:-$(id -u www >/dev/null 2>&1 && echo www || echo www-data)}
HTTP_MODE=${HTTP_MODE:-octane}
if [ -n "${PHP_BIN:-}" ]; then PHPRUN="$PHP_BIN"; else F="$APP/bin/frankenphp"; [ -x "$F" ] || F="$SRV/frankenphp"; PHPRUN="$F php-cli"; fi

timeout 90 git -C "$REPO" fetch -q origin "$BRANCH" 2>&1 || { log "git fetch failed"; exit 1; }
NEW=$(git -C "$REPO" rev-parse "origin/$BRANCH")
CUR=$(cat "$STATE/deployed" 2>/dev/null || true)
OTA_META="$SRV/storage/app/vpn/ota/installed.json"
if [ -f "$OTA_META" ] && [ "${1:-}" != "--force" ]; then
  if grep -q "\"commit\":\"$NEW\"" "$OTA_META" 2>/dev/null; then
    echo "$NEW" > "$STATE/deployed"; exit 0
  fi
  if grep -q "\"locked_against\":\"$NEW\"" "$OTA_META" 2>/dev/null; then
    exit 0
  fi
fi
[ "$NEW" = "$CUR" ] && [ "${1:-}" != "--force" ] && exit 0
[ "$NEW" = "$(cat "$STATE/failed" 2>/dev/null || true)" ] && [ "${1:-}" != "--force" ] && exit 0
git -C "$REPO" reset -q --hard "$NEW" || exit 1
log "== deploying ${NEW:0:8}: $(git -C "$REPO" log -1 --format=%s | cut -c1-60)"

SC=""; for c in supervisorctl /www/server/panel/pyenv/bin/supervisorctl /usr/bin/supervisorctl; do command -v "$c" >/dev/null 2>&1 && { SC="$c"; break; }; done
SCC=""
if [ -n "$SC" ]; then
  _confs=$( { ps -eo args= 2>/dev/null | grep '[s]upervisord' | grep -oE -- '-c[ =]*[^ ]+' | sed 's/^-c[ =]*//'; printf '%s\n' /www/server/panel/plugin/supervisor/supervisord.conf /www/server/panel/plugin/supervisor/supervisor.conf /etc/supervisor/supervisord.conf /etc/supervisord.conf; } | awk 'NF && !seen[$0]++' )
  while IFS= read -r f; do
    [ -n "$f" ] && [ -f "$f" ] || continue
    if $SC -c "$f" status 2>/dev/null | awk -v p="$PROG" '$1==p || index($1,p":")==1{ok=1} END{exit !ok}'; then SCC="-c $f"; log "supervisord: $f"; break; fi
  done <<EOF
$_confs
EOF
fi
restart_app(){
  if [ -z "$SCC" ] && command -v systemctl >/dev/null && systemctl list-unit-files "$PROG.service" 2>/dev/null | grep -q "$PROG"; then systemctl restart "$PROG"; return $?; fi
  if [ -n "$SC" ] && [ -n "$SCC" ]; then
    local names; names=$($SC $SCC status 2>/dev/null | awk -v p="$PROG" '$1 == p || index($1, p ":") == 1 {print $1}')
    if [ -n "$names" ]; then for n in $names; do $SC $SCC restart "$n" >/dev/null 2>&1 || $SC $SCC start "$n" >/dev/null 2>&1; done; return 0; fi
  fi
  if pgrep -f "$SRV/vpn.php" >/dev/null 2>&1; then log "restart via SIGTERM vpn.php"; pkill -TERM -f "$SRV/vpn.php"; return 0; fi
  log "restart failed: supervisor program $PROG not found"; return 1
}
healthy(){
  local i code
  if [ "$HTTP_MODE" = "fpm" ]; then
    for i in 1 2 3; do (cd "$SRV" && timeout 30 $PHPRUN artisan --version >/dev/null 2>&1) && return 0; sleep 3; done
    log "app boot (artisan) failed"; return 1
  fi
  for i in $(seq 1 30); do
    code=$(curl -s -o /dev/null -w '%{http_code}' --max-time 5 "http://127.0.0.1:$PORT/up")
    [ "$code" = "200" ] && return 0; sleep 3
  done; log "/up returned $code"; return 1
}

chmod 700 "$STATE" "$STATE/backup" 2>/dev/null || true
BK="$STATE/backup/${CUR:-manual}.tgz"
(umask 077 && tar -czf "$BK" -C "$SRV" --exclude=./storage --exclude=./vendor --exclude=./plugins --exclude=./.env --exclude=./frankenphp . 2>/dev/null)
cp -a "$SRV/composer.lock" "$STATE/composer.lock.prev" 2>/dev/null || true
ls -1t "$STATE"/backup/*.tgz 2>/dev/null | tail -n +4 | xargs -r rm -f

rsync -a --exclude=/.env --exclude=/storage/ --exclude=/vendor/ --exclude=/plugins/ --exclude=/frankenphp "$REPO/server/" "$SRV/" || { log "rsync failed"; exit 1; }
for d in app routes public/assets resources/spa; do
  if [ -d "$REPO/server/$d" ]; then rsync -a --delete "$REPO/server/$d/" "$SRV/$d/" || log "rsync $d failed"; fi
done
chown -R "$WEBUSER:$WEBUSER" "$SRV" 2>/dev/null || true
[ -f "$SRV/.env" ] && { chown "$WEBUSER:$WEBUSER" "$SRV/.env" 2>/dev/null || true; chmod 600 "$SRV/.env" 2>/dev/null || true; }

if ! cmp -s "$REPO/server/composer.lock" "$STATE/composer.lock.prev" || ! cmp -s "$REPO/server/composer.json" "$STATE/composer.json.prev" 2>/dev/null; then
  log "composer install"
  CPH=/root/composer.phar
  [ -s "$CPH" ] || curl -fsSL https://getcomposer.org/download/latest-stable/composer.phar -o "$CPH"
  (cd "$SRV" && COMPOSER_ALLOW_SUPERUSER=1 timeout 600 $PHPRUN "$CPH" install --no-dev -o -q --no-interaction 2>&1 | grep -vi deprecat | tail -5)
  chown -R "$WEBUSER:$WEBUSER" "$SRV/vendor"
fi
cp -a "$REPO/server/composer.json" "$STATE/composer.json.prev"

asw(){ if command -v sudo >/dev/null; then sudo -u "$WEBUSER" "$@"; else runuser -u "$WEBUSER" -- "$@"; fi; }
(cd "$SRV" && asw $PHPRUN artisan migrate --force --no-interaction 2>&1 | grep -vE "^\s*$|Nothing to migrate|INFO" | tail -5) || log "migrate warning"
chown -R "$WEBUSER:$WEBUSER" "$SRV/storage" "$SRV/bootstrap/cache" 2>/dev/null || true
chmod 750 "$SRV/storage" "$SRV/storage/logs" "$SRV/bootstrap/cache" 2>/dev/null || true
find "$SRV/storage/logs" -type f -exec chmod 640 {} + 2>/dev/null || true

restart_app
if healthy; then
  echo "$NEW" > "$STATE/deployed"; rm -f "$STATE/failed"; log "OK ${NEW:0:8}"
else
  log "FAILED — rolling back to ${CUR:0:8}"; echo "$NEW" > "$STATE/failed"
  [ -f "$BK" ] && { tar -xzf "$BK" -C "$SRV"; chown -R "$WEBUSER:$WEBUSER" "$SRV"; restart_app; healthy && log "rollback complete"; }
  exit 1
fi
