#!/usr/bin/env bash
set -euo pipefail

SRV="/app/server"
ENVF="$SRV/.env"
PERSIST_ENV="$SRV/storage/app/vpn/.env.docker"

mkdir -p \
  "$SRV/storage/app/vpn/uploads" \
  "$SRV/storage/logs" \
  "$SRV/storage/framework/cache/data" \
  "$SRV/storage/framework/sessions" \
  "$SRV/storage/framework/views" \
  "$SRV/bootstrap/cache" \
  "$SRV/plugins"

# Giữ nguyên APP_KEY qua các lần nâng cấp container bằng file lưu trong volume storage
if [ ! -f "$PERSIST_ENV" ]; then
  cp "$SRV/.env.example" "$PERSIST_ENV"
fi
cp "$PERSIST_ENV" "$ENVF"

# Đồng bộ biến môi trường từ Docker Compose / 1Panel / aaPanel vào .env (vì vpn.php đọc trực tiếp .env)
php -r '
$f = $argv[1];
$lines = @file($f, FILE_IGNORE_NEW_LINES) ?: [];
$keys = [
  "APP_NAME", "APP_ENV", "APP_KEY", "APP_DEBUG", "APP_URL", "APP_LOCALE",
  "VPN_DB", "DB_CONNECTION", "DB_HOST", "DB_PORT", "DB_DATABASE", "DB_USERNAME", "DB_PASSWORD", "DB_SOCKET",
  "QUEUE_CONNECTION", "CACHE_STORE", "SESSION_DRIVER", "TRUSTED_PROXIES",
  "REDIS_CLIENT", "REDIS_HOST", "REDIS_PORT", "REDIS_PASSWORD", "REDIS_PREFIX", "REDIS_DB", "REDIS_CACHE_DB",
  "VPN_REDIS", "VPN_REDIS_DB", "HORIZON_PREFIX",
  "VPN_PORT", "VPN_WS_PORT", "VPN_WORKERS", "VPN_ADMIN_PATH", "VPN_WS"
];
foreach ($keys as $k) {
  $v = getenv($k);
  if ($v === false || $v === "") continue;
  $fmt = preg_match("/[\s#\"'\''$]/", $v) ? "\"" . addcslashes($v, "\"\\") . "\"" : $v;
  $hit = false;
  foreach ($lines as $i => $l) {
    if (preg_match("/^" . preg_quote($k, "/") . "=/", $l)) {
      $lines[$i] = "$k=$fmt";
      $hit = true;
    }
  }
  if (!$hit) $lines[] = "$k=$fmt";
}
file_put_contents($f, implode("\n", $lines) . "\n");
' "$ENVF"

cd "$SRV"

if ! grep -qE '^APP_KEY=base64:' "$ENVF"; then
  echo "[levalsboard] Generating APP_KEY..."
  frankenphp php-cli artisan key:generate --force --no-interaction
fi
cp "$ENVF" "$PERSIST_ENV"

VPN_DB_VAL=$(grep -E '^VPN_DB=' "$ENVF" | tail -1 | cut -d= -f2- | tr -d '"\r' || echo "mysql")
if [ "${VPN_DB_VAL:-mysql}" = "mysql" ]; then
  echo "[levalsboard] Waiting for MySQL (${DB_HOST:-mysql}:${DB_PORT:-3306})..."
  for i in $(seq 1 45); do
    if frankenphp php-cli -r '
      $h = getenv("DB_HOST") ?: "mysql";
      $p = getenv("DB_PORT") ?: "3306";
      $d = getenv("DB_DATABASE") ?: "levalsboard";
      $u = getenv("DB_USERNAME") ?: "levalsboard";
      $pw = getenv("DB_PASSWORD") ?: "";
      try { new PDO("mysql:host=$h;port=$p;dbname=$d;charset=utf8mb4", $u, $pw, [PDO::ATTR_TIMEOUT => 3]); exit(0); }
      catch (Throwable $e) { exit(1); }
    '; then
      echo "[levalsboard] MySQL is ready."
      break
    fi
    [ "$i" -eq 45 ] && { echo "[levalsboard] ERROR: Cannot connect to MySQL after 90s."; exit 1; }
    sleep 2
  done
fi

echo "[levalsboard] Running database migrations..."
frankenphp php-cli artisan migrate --force --no-interaction

ACC_COUNT=$(frankenphp php-cli -r '
  require "vendor/autoload.php";
  $app = require_once "bootstrap/app.php";
  $app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
  try { echo (int) db()->query("SELECT COUNT(*) FROM pt_accounts")->fetchColumn(); } catch (Throwable $e) { echo 0; }
')

if [ "${ACC_COUNT:-0}" = "0" ]; then
  echo "[levalsboard] Initializing seed data & administrator account..."
  VPN_ADMIN_EMAIL="${VPN_ADMIN_EMAIL:-admin@levalsboard.local}" \
  VPN_ADMIN_PASSWORD="${VPN_ADMIN_PASSWORD:-}" \
  frankenphp php-cli artisan db:seed --force --no-interaction
fi

frankenphp php-cli artisan config:clear -q || true

echo "[levalsboard] Starting FrankenPHP Octane + Scheduler + Horizon + WebSocket..."
exec frankenphp php-cli /app/server/vpn.php
