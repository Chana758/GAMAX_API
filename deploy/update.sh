#!/usr/bin/env bash
# Put a new version live (run on the server as the deploy user, from /var/www/gammax).
set -euo pipefail

cd /var/www/gammax/api
php artisan down --retry=30 || true
git pull --ff-only
composer install --no-dev --optimize-autoloader --no-interaction
php artisan migrate --force
php artisan db:seed --class=RolePermissionSeeder --force   # new permissions only, safe to repeat
php artisan config:cache
php artisan route:cache
php artisan view:cache
php artisan queue:restart                                  # the worker picks up the new code
php artisan up

cd /var/www/gammax/front
git pull --ff-only
npm ci
npm run build

echo "Updated. Open the site and check: home, a product, cart, admin."
