#!/bin/bash
# LevalsBoard · One-Line Production Installer (run as root, idempotent)
# Default Database: MySQL 8.0+ / MariaDB 10.11+ (+ Redis & Horizon auto-enabled when available)
#
# Quick Install (aaPanel / Ubuntu / Debian / Rocky / AlmaLinux):
#   curl -fsSL https://raw.githubusercontent.com/harryngne/levalsboard/main/deploy/install.sh | \
#     URL=https://dash.example.com \
#     DB_NAME=levalsboard DB_USER=levalsboard DB_PASS='YourDbPassword' \
#     VPN_ADMIN_EMAIL=admin@example.com bash
#
# Optional variables:
#   APP (/www/wwwroot/levalsboard), PORT (8110), WS_PORT (8112), VPN_DB (mysql | sqlite),
#   DB_HOST (127.0.0.1), DB_PORT (3306), MYSQL_ROOT_PASS (auto-create MySQL DB & user),
#   REDIS_HOST (127.0.0.1), REDIS_PORT (6379), REDIS_PASS, VPN_ADMIN_PASSWORD, BRANCH (main)

set -euo pipefail

APP=${APP:-/www/wwwroot/levalsboard}
REPO=${REPO:-/root/levalsboard-repo}
PORT=${PORT:-8110}
WS_PORT=${WS_PORT:-8112}
URL=${URL:-https://dash.example.com}
BRANCH=${BRANCH:-main}
REPO_URL=${REPO_URL:-https://github.com/harryngne/levalsboard.git}
PROG=${PROG:-levalsboard}

# Mặc định: chạy bằng php-fpm hệ thống (KHÔNG cần FrankenPHP). Bật Octane/FrankenPHP (nhanh hơn) bằng: OCTANE=1
OCTANE=${OCTANE:-0}

VPN_DB=${VPN_DB:-mysql}
DB_HOST=${DB_HOST:-127.0.0.1}
DB_PORT=${DB_PORT:-3306}
DB_NAME=${DB_NAME:-levalsboard}
DB_USER=${DB_USER:-levalsboard}
DB_PASS=${DB_PASS:-}
REDIS_HOST=${REDIS_HOST:-127.0.0.1}
REDIS_PORT=${REDIS_PORT:-6379}
REDIS_PASS=${REDIS_PASS:-}

export PATH="/www/server/php/84/bin:/www/server/php/83/bin:/www/server/mysql/bin:/www/server/redis/src:/usr/local/bin:/usr/bin:/bin:$PATH"
say(){ echo -e "\n==> $*"; }
[ "$(id -u)" = 0 ] || { echo "Error: Please run this installer as root (sudo -i)."; exit 1; }

if [ "$VPN_DB" = "mysql" ] && [ ! -f "$APP/server/.env" ] && [ -z "$DB_PASS" ]; then
  echo "================================================================================"
  echo " LevalsBoard defaults to MySQL (VPN_DB=mysql)."
  echo " Please create a MySQL database first (e.g. in aaPanel -> Databases) and pass:"
  echo ""
  echo "   curl -fsSL https://raw.githubusercontent.com/harryngne/levalsboard/main/deploy/install.sh | \\"
  echo "     URL=https://dash.example.com \\"
  echo "     DB_NAME=levalsboard DB_USER=levalsboard DB_PASS='YourStrongDbPass' \\"
  echo "     VPN_ADMIN_EMAIL=admin@example.com bash"
  echo ""
  echo " (Or pass VPN_DB=sqlite if you only want a lightweight single-file test setup.)"
  echo "================================================================================"
  exit 1
fi

WEBUSER=${WEBUSER:-$(id -u www >/dev/null 2>&1 && echo www || echo www-data)}
id -u "$WEBUSER" >/dev/null 2>&1 || useradd -r -s /usr/sbin/nologin "$WEBUSER"
asw(){ if command -v sudo >/dev/null; then sudo -u "$WEBUSER" "$@"; else runuser -u "$WEBUSER" -- "$@"; fi; }
need(){ command -v "$1" >/dev/null || { (apt-get update -qq && apt-get install -y -qq "$2") >/dev/null 2>&1 || yum install -y -q "$2" >/dev/null 2>&1 || dnf install -y -q "$2" >/dev/null 2>&1 || true; }; }
need git git; need rsync rsync; need curl curl; need unzip unzip

say "1/7 · Fetching LevalsBoard ($REPO_URL, branch: $BRANCH)"
[ -d "$REPO/.git" ] || git clone -q --branch "$BRANCH" --single-branch "$REPO_URL" "$REPO"
git -C "$REPO" remote set-url origin "$REPO_URL"
git -C "$REPO" fetch -q origin "$BRANCH" && git -C "$REPO" reset -q --hard "origin/$BRANCH"
mkdir -p "$APP/server" "$APP/bin"
rsync -a --exclude=/.env --exclude=/vendor/ --exclude=/storage/ "$REPO/server/" "$APP/server/"

if [ "$OCTANE" = "1" ]; then
  say "2/7 · Installing FrankenPHP (PHP 8.4 + Octane Runtime) [OCTANE=1]"
  if [ ! -x "$APP/bin/frankenphp" ]; then
    case "$(uname -m)" in
      x86_64|amd64) ARCH=x86_64 ;;
      aarch64|arm64) ARCH=aarch64 ;;
      *) echo "Unsupported CPU architecture: $(uname -m)"; exit 1 ;;
    esac
    curl -fL --retry 3 -o "$APP/bin/frankenphp" "https://github.com/php/frankenphp/releases/latest/download/frankenphp-linux-$ARCH"
    chmod +x "$APP/bin/frankenphp"
  fi
  [ -x "$APP/server/frankenphp" ] || cp -a "$APP/bin/frankenphp" "$APP/server/"
  PHP=("$APP/bin/frankenphp" php-cli)
  HTTP_MODE=octane
  DAEMON_CMD="$APP/bin/frankenphp php-cli $APP/server/vpn.php"
else
  say "2/7 · Detecting system PHP (php-fpm mode — mặc định; Octane là tuỳ chọn OCTANE=1)"
  PHPBIN=""
  for c in /www/server/php/84/bin/php /www/server/php/83/bin/php /www/server/php/82/bin/php php8.4 php8.3 php8.2 php; do
    p="$(command -v "$c" 2>/dev/null || { [ -x "$c" ] && echo "$c"; })"; [ -n "$p" ] || continue
    ver="$("$p" -r 'echo PHP_VERSION_ID;' 2>/dev/null || echo 0)"
    if [ "${ver:-0}" -ge 80200 ] 2>/dev/null; then PHPBIN="$p"; break; fi
  done
  if [ -z "$PHPBIN" ]; then
    echo "ERROR: Không tìm thấy PHP >= 8.2. Cài PHP 8.4 (aaPanel: App Store -> PHP 8.4, kèm các extension trong README) rồi chạy lại,"
    echo "       hoặc dùng OCTANE=1 để cài kèm FrankenPHP tự chứa (không cần PHP hệ thống)."
    exit 1
  fi
  need_ext="$("$PHPBIN" -r '$n=["pdo","mbstring","openssl","curl","bcmath","ctype","tokenizer","fileinfo","zip","gmp"];echo implode(",",array_values(array_filter($n,fn($e)=>!extension_loaded($e))));' 2>/dev/null || echo "")"
  [ -z "$need_ext" ] || echo "CẢNH BÁO: PHP ($PHPBIN) thiếu extension: $need_ext — bật trong aaPanel (PHP -> Install extensions) nếu composer/migrate lỗi."
  echo "Dùng PHP hệ thống: $PHPBIN ($("$PHPBIN" -r 'echo PHP_VERSION;' 2>/dev/null))"
  PHP=("$PHPBIN")
  HTTP_MODE=fpm
  DAEMON_CMD="$PHPBIN $APP/server/vpn.php"
fi

say "3/7 · Installing PHP vendor packages (Composer)"
CPH=/root/composer.phar
[ -s "$CPH" ] || curl -fsSL https://getcomposer.org/download/latest-stable/composer.phar -o "$CPH"
(cd "$APP/server" && COMPOSER_ALLOW_SUPERUSER=1 "${PHP[@]}" "$CPH" install --no-dev -o --no-interaction --no-progress 2>&1 | grep -vi deprecat | tail -20)
[ -f "$APP/server/vendor/autoload.php" ] || { echo "Composer install failed — check output above."; exit 1; }

say "4/7 · Configuring .env ($VPN_DB)"
ENVF="$APP/server/.env"
setenv(){
  K="$1" V="$2" "${PHP[@]}" -r '
    $f = $argv[1]; $k = getenv("K"); $v = getenv("V");
    $fmt = preg_match("/[\s#\"'\''$]/", $v) ? "\"" . addcslashes($v, "\"\\") . "\"" : $v;
    $l = @file($f, FILE_IGNORE_NEW_LINES) ?: []; $hit = false;
    foreach ($l as $i => $x) if (preg_match("/^" . preg_quote($k, "/") . "=/", $x)) { $l[$i] = "$k=$fmt"; $hit = true; }
    if (!$hit) $l[] = "$k=$fmt";
    file_put_contents($f, implode("\n", $l) . "\n");
  ' "$ENVF"
}

if [ ! -f "$ENVF" ]; then
  cp "$APP/server/.env.example" "$ENVF"
  setenv APP_URL "$URL"
  setenv VPN_PORT "$PORT"
  setenv VPN_WS_PORT "$WS_PORT"
  setenv VPN_HTTP "$HTTP_MODE"   # fpm (mặc định, nginx+php-fpm) | octane (FrankenPHP, khi OCTANE=1)

  if [ "$VPN_DB" = "mysql" ]; then
    # Auto-create database & user if MYSQL_ROOT_PASS is supplied
    if [ -n "${MYSQL_ROOT_PASS:-}" ] && command -v mysql >/dev/null 2>&1; then
      mysql -uroot -p"$MYSQL_ROOT_PASS" -e "CREATE DATABASE IF NOT EXISTS \`$DB_NAME\` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci; CREATE USER IF NOT EXISTS '$DB_USER'@'localhost' IDENTIFIED BY '$DB_PASS'; CREATE USER IF NOT EXISTS '$DB_USER'@'127.0.0.1' IDENTIFIED BY '$DB_PASS'; GRANT ALL PRIVILEGES ON \`$DB_NAME\`.* TO '$DB_USER'@'localhost'; GRANT ALL PRIVILEGES ON \`$DB_NAME\`.* TO '$DB_USER'@'127.0.0.1'; FLUSH PRIVILEGES;" || true
    fi

    DB_SOCK=""
    try_mysql(){ "${PHP[@]}" -r 'try { new PDO($argv[1], $argv[2], $argv[3]); exit(0); } catch (Throwable $e) { exit(1); }' "$1" "$DB_USER" "$DB_PASS"; }
    if try_mysql "mysql:host=$DB_HOST;port=$DB_PORT;dbname=$DB_NAME;charset=utf8mb4"; then
      echo "MySQL TCP connection verified ($DB_HOST:$DB_PORT/$DB_NAME)"
    else
      for s in /tmp/mysql.sock /var/run/mysqld/mysqld.sock /www/server/mysql/mysql.sock; do
        if [ -S "$s" ] && try_mysql "mysql:unix_socket=$s;dbname=$DB_NAME;charset=utf8mb4"; then
          DB_SOCK="$s"
          echo "MySQL Socket connection verified ($s/$DB_NAME)"
          break
        fi
      done
      [ -n "$DB_SOCK" ] || { echo "ERROR: Could not connect to MySQL ($DB_USER@$DB_HOST:$DB_PORT/$DB_NAME). Verify DB credentials."; exit 1; }
    fi

    setenv VPN_DB mysql
    setenv DB_CONNECTION mysql
    setenv DB_HOST "$DB_HOST"
    setenv DB_PORT "$DB_PORT"
    setenv DB_DATABASE "$DB_NAME"
    setenv DB_USERNAME "$DB_USER"
    setenv DB_PASSWORD "$DB_PASS"
    [ -n "$DB_SOCK" ] && setenv DB_SOCKET "$DB_SOCK"
  else
    setenv VPN_DB sqlite
    setenv DB_CONNECTION sqlite
    setenv QUEUE_CONNECTION database
    setenv CACHE_STORE file
    setenv VPN_REDIS 0
  fi

  # Auto-detect Redis for Horizon & High-Performance Cache
  if "${PHP[@]}" -r '
    if (!class_exists("Redis")) exit(1);
    $r = new Redis();
    try {
      if (!$r->connect($argv[1], (int)$argv[2], 2)) exit(1);
      if ($argv[3] !== "" && !$r->auth($argv[3])) exit(1);
      exit($r->ping() ? 0 : 1);
    } catch (Throwable $e) { exit(1); }
  ' "$REDIS_HOST" "$REDIS_PORT" "$REDIS_PASS"; then
    echo "Redis detected ($REDIS_HOST:$REDIS_PORT) — enabling Redis Cache + Laravel Horizon."
    setenv QUEUE_CONNECTION redis
    setenv CACHE_STORE redis
    setenv REDIS_HOST "$REDIS_HOST"
    setenv REDIS_PORT "$REDIS_PORT"
    [ -n "$REDIS_PASS" ] && setenv REDIS_PASSWORD "$REDIS_PASS"
    setenv VPN_REDIS 1
  else
    echo "Redis not detected — falling back to database queue & file cache (install Redis anytime later)."
    setenv QUEUE_CONNECTION database
    setenv CACHE_STORE file
    setenv VPN_REDIS 0
  fi

  (cd "$APP/server" && "${PHP[@]}" artisan key:generate --force -q)
fi

mkdir -p "$APP/server/storage/app/vpn/uploads" "$APP/server/storage/logs" \
  "$APP/server/storage/framework/"{cache,sessions,views} "$APP/server/bootstrap/cache" "$APP/server/plugins"
chown -R "$WEBUSER:$WEBUSER" "$APP"

say "5/7 · Running Database Migrations & Initial Seed"
(cd "$APP/server" && asw "${PHP[@]}" artisan migrate --force --no-interaction)
(cd "$APP/server" && VPN_ADMIN_EMAIL="${VPN_ADMIN_EMAIL:-}" VPN_ADMIN_PASSWORD="${VPN_ADMIN_PASSWORD:-}" "${PHP[@]}" artisan db:seed --force --no-interaction)
chown -R "$WEBUSER:$WEBUSER" "$APP/server/storage"
[ -n "${VPN_ADMIN_EMAIL:-}" ] || echo "Tip: Create an admin anytime via: cd $APP/server && VPN_ADMIN_EMAIL=you@example.com ${PHP[*]} artisan db:seed --class=AdminSeeder --force"

say "6/7 · Registering Background Daemon ($PROG · $HTTP_MODE: $([ "$HTTP_MODE" = octane ] && echo 'Octane + ')Scheduler + Horizon + WebSocket)"
PROF=/www/server/panel/plugin/supervisor/profile
INI="[program:$PROG]
command=$DAEMON_CMD
directory=$APP/server
autorestart=true
startsecs=3
startretries=3
stdout_logfile=$APP/server/storage/logs/supervisor.log
stderr_logfile=$APP/server/storage/logs/supervisor.log
stdout_logfile_maxbytes=10MB
stderr_logfile_maxbytes=10MB
user=$WEBUSER
priority=999
numprocs=1
process_name=%(program_name)s_%(process_num)02d
stopasgroup=true
killasgroup=true"

SC=""; for c in supervisorctl /www/server/panel/pyenv/bin/supervisorctl; do command -v "$c" >/dev/null 2>&1 && { SC="$c"; break; }; done
SCC=""; for f in /www/server/panel/plugin/supervisor/supervisord.conf /www/server/panel/plugin/supervisor/supervisor.conf /etc/supervisor/supervisord.conf /etc/supervisord.conf; do [ -f "$f" ] && { SCC="-c $f"; break; }; done
if [ -d "$PROF" ]; then echo "$INI" > "$PROF/$PROG.ini"
elif [ -d /etc/supervisor/conf.d ]; then echo "$INI" > "/etc/supervisor/conf.d/$PROG.conf"
else SC=""; fi

if [ -n "$SC" ]; then
  $SC $SCC update >/dev/null 2>&1 || true
  $SC $SCC restart "$PROG:*" >/dev/null 2>&1 || $SC $SCC start "$PROG:*" >/dev/null 2>&1 || true
elif command -v systemctl >/dev/null; then
  cat > "/etc/systemd/system/$PROG.service" <<UNIT
[Unit]
Description=LevalsBoard ($HTTP_MODE: Scheduler + Horizon + WebSocket)
After=network.target mysql.service mariadb.service redis.service

[Service]
User=$WEBUSER
WorkingDirectory=$APP/server
ExecStart=$DAEMON_CMD
Restart=always
RestartSec=3
KillMode=control-group

[Install]
WantedBy=multi-user.target
UNIT
  systemctl daemon-reload && systemctl enable -q --now "$PROG" && systemctl restart "$PROG"
else
  echo "Supervisor / systemd not found — run manually: $DAEMON_CMD"
fi

if [ "$HTTP_MODE" = "octane" ]; then
  for i in $(seq 1 20); do curl -s -o /dev/null -w '%{http_code}' "http://127.0.0.1:$PORT/up" 2>/dev/null | grep -q 200 && break; sleep 2; done
  curl -s -o /dev/null -w "Healthcheck on 127.0.0.1:$PORT/up -> HTTP %{http_code}\n" "http://127.0.0.1:$PORT/up" || true
else
  echo "Chế độ php-fpm: HTTP do nginx + php-fpm phục vụ public/ (không có server cổng $PORT). Nền (WS/scheduler/queue) chạy qua Supervisor."
fi

say "7/7 · Enabling Zero-Downtime Auto-Update Cron"
[ -f /root/levalsboard-autodeploy.env ] || printf 'REPO=%s\nAPP=%s\nBRANCH=%s\nPROG=%s\nPORT=%s\nWEBUSER=%s\nPHP_BIN=%s\nHTTP_MODE=%s\n' "$REPO" "$APP" "$BRANCH" "$PROG" "$PORT" "$WEBUSER" "${PHP[*]}" "$HTTP_MODE" > /root/levalsboard-autodeploy.env
mkdir -p /var/lib/levalsboard-autodeploy
git -C "$REPO" rev-parse HEAD > /var/lib/levalsboard-autodeploy/deployed
cp -a "$APP/server/composer.json" /var/lib/levalsboard-autodeploy/composer.json.prev
cp -a "$APP/server/composer.lock" /var/lib/levalsboard-autodeploy/composer.lock.prev 2>/dev/null || true
LINE="* * * * * bash $REPO/deploy/autodeploy.sh >> /var/log/levalsboard-autodeploy.log 2>&1"
( crontab -l 2>/dev/null | grep -v 'levalsboard-repo/deploy/autodeploy.sh' ; echo "$LINE" ) | crontab -

if [ "$HTTP_MODE" = "octane" ]; then
  say "Done! Point your Nginx / OpenResty site root to $APP/server/public and include deploy/nginx-vpn.conf (proxying HTTP -> 127.0.0.1:$PORT and /ws -> 127.0.0.1:$WS_PORT)."
else
  say "Done (php-fpm mode)! Trong aaPanel: đặt site dùng PHP 8.2+/8.4 (KHÔNG để Static), root = $APP/server/public, rồi dán deploy/nginx-vpn-fpm.conf (sửa fastcgi_pass cho đúng socket php-fpm; /ws -> 127.0.0.1:$WS_PORT). Muốn hiệu năng cao hơn, cài lại với OCTANE=1 để dùng FrankenPHP."
fi
