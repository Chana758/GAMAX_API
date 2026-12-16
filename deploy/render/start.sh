#!/usr/bin/env bash
# Starts the demo API on Render. Runs each time the free server wakes up, so every step is safe to repeat.
set -euo pipefail
cd /var/www/html

export PORT="${PORT:-10000}"
export APP_URL="${APP_URL:-${RENDER_EXTERNAL_URL:-http://localhost}}"

# Render's generated key has no "base64:" in front, Laravel wants it
if [[ -n "${APP_KEY:-}" && "$APP_KEY" != base64:* ]]; then
  export APP_KEY="base64:$APP_KEY"
fi

echo "Listen $PORT" > /etc/apache2/ports.conf

php artisan config:cache
php artisan route:cache
php artisan storage:link --force
php artisan migrate --force
if [[ "${SHOP_DEMO:-false}" == "true" ]]; then
  php artisan db:seed --class=DemoSeeder --force
fi

chown -R www-data:www-data storage bootstrap/cache
exec apache2-foreground
