# Putting GAMMAX online

Everything runs on **one Linux server in Cambodia** (Bakong only answers Cambodian IP addresses, so a
server abroad cannot confirm KHQR payments). One domain serves the shop, the API and the product photos.

```
https://gammax.example/            React shop (front/dist)
https://gammax.example/api/v1/...  Laravel API
https://gammax.example/storage/... uploaded photos
https://gammax.example/sitemap.xml list of pages for Google
```

## 1. What you need

- A VPS in Cambodia: Ubuntu 24.04, 2 GB RAM, 40 GB disk is enough to start.
- A domain name pointed at the server's IP (an `A` record for `@` and `www`).
- The Bakong token and account (from api-bakong.nbc.gov.kh), the Gmail App Password, the Telegram bot token.

## 2. Install the software (once)

```bash
sudo apt update && sudo apt upgrade -y
sudo add-apt-repository ppa:ondrej/php -y && sudo apt update
sudo apt install -y nginx postgresql supervisor git unzip certbot python3-certbot-nginx \
  php8.4-fpm php8.4-cli php8.4-pgsql php8.4-mbstring php8.4-xml php8.4-curl php8.4-zip php8.4-bcmath php8.4-intl php8.4-gd
curl -sS https://getcomposer.org/installer | sudo php -- --install-dir=/usr/local/bin --filename=composer
curl -fsSL https://deb.nodesource.com/setup_22.x | sudo bash - && sudo apt install -y nodejs
sudo ufw allow OpenSSH && sudo ufw allow 'Nginx Full' && sudo ufw enable
```

Database (choose a long random password):

```bash
sudo -u postgres psql -c "CREATE USER gammax WITH PASSWORD 'CHANGE-ME';"
sudo -u postgres psql -c "CREATE DATABASE gammax OWNER gammax;"
```

## 3. Get the code

```bash
sudo mkdir -p /var/www/gammax && sudo chown $USER:www-data /var/www/gammax && cd /var/www/gammax
git clone https://github.com/Chana758/GAMAX_API.git api
git clone https://github.com/Chana758/EC-GAMAX-Front.git front
```

### API

```bash
cd /var/www/gammax/api
composer install --no-dev --optimize-autoloader
cp .env.example .env && php artisan key:generate
nano .env            # fill in the values in section 4
php artisan migrate --force
php artisan db:seed --class=RolePermissionSeeder --force
php artisan storage:link
sudo chown -R www-data:www-data storage bootstrap/cache
php artisan config:cache && php artisan route:cache && php artisan view:cache
```

**Do not run the full `db:seed` on the server**: it creates test accounts with the password
`Password123`. Create the real admin instead:

```bash
php artisan tinker --execute="\$u = App\Models\User::create(['name' => 'Your Name', 'email' => 'you@example.com', 'password' => bcrypt('A-LONG-NEW-PASSWORD'), 'is_active' => true]); \$u->markEmailAsVerified(); \$u->assignRole('admin');"
```

### Front

```bash
cd /var/www/gammax/front
echo "VITE_API_BASE_URL=https://gammax.example/api/v1" > .env.production
# add VITE_GOOGLE_MAPS_API_KEY=... here too if you use the map pin
npm ci && npm run build
```

## 4. The API `.env` on the server

```
APP_NAME=GAMMAX
APP_ENV=production
APP_DEBUG=false
APP_URL=https://gammax.example
FRONTEND_URL=https://gammax.example

DB_CONNECTION=pgsql
DB_HOST=127.0.0.1
DB_PORT=5432
DB_DATABASE=gammax
DB_USERNAME=gammax
DB_PASSWORD=...

QUEUE_CONNECTION=database
CACHE_STORE=database

MAIL_MAILER=smtp
MAIL_HOST=smtp.gmail.com
MAIL_PORT=587
MAIL_USERNAME=the-shop@gmail.com
MAIL_PASSWORD=...16-letter app password...
MAIL_FROM_ADDRESS=the-shop@gmail.com

BAKONG_TOKEN=...
BAKONG_ACCOUNT_ID=...
BAKONG_ACCOUNT_INFO=...
BAKONG_ACQUIRING_BANK=...

TELEGRAM_BOT_TOKEN=...
TELEGRAM_BOT_USERNAME=gammax_store_bot
TELEGRAM_WEBHOOK_SECRET=...a long random text...

ADMIN_EMAIL=you@example.com
SHOP_CONTACT_EMAIL=the-shop@gmail.com
SHOP_CONTACT_PHONE=012 345 678
SHOP_CONTACT_ADDRESS=...
SHOP_FACEBOOK_URL=https://facebook.com/...
SHOP_TELEGRAM_URL=https://t.me/...
SHOP_LOW_STOCK_AT=3
```

After every `.env` change: `php artisan config:cache && php artisan queue:restart`.

## 5. Web server, HTTPS, background work

```bash
sudo cp /var/www/gammax/api/deploy/nginx-gammax.conf /etc/nginx/sites-available/gammax
sudo nano /etc/nginx/sites-available/gammax          # put your domain
sudo ln -s /etc/nginx/sites-available/gammax /etc/nginx/sites-enabled/
sudo rm -f /etc/nginx/sites-enabled/default
sudo nginx -t && sudo systemctl reload nginx
sudo certbot --nginx -d gammax.example -d www.gammax.example   # free HTTPS, renews itself

sudo cp /var/www/gammax/api/deploy/supervisor-gammax.conf /etc/supervisor/conf.d/gammax.conf
sudo supervisorctl reread && sudo supervisorctl update        # emails + Telegram messages

sudo crontab -u www-data -e     # paste the lines from deploy/crontab (scheduler + nightly backup)
sudo mkdir -p /var/backups/gammax && sudo chown www-data /var/backups/gammax
```

Telegram (webhook mode on the server) and Bakong checks:

```bash
cd /var/www/gammax/api
php artisan telegram:setup     # should say the webhook is set
php artisan bakong:check       # token valid, account found
```

Google: open `https://gammax.example/sitemap.xml`, then add the site in Google Search Console and
submit that sitemap. Update `front/public/robots.txt` to `Sitemap: https://gammax.example/sitemap.xml`.

## 6. Before the first real customer

- [ ] Real delivery fees in `config/shop.php` (the current ones are sample values).
- [ ] Warranty, return days and PC setup promise in `front/utils/constants.js` (`POLICY`).
- [ ] Terms and Privacy pages read and approved (ideally by a lawyer).
- [ ] Real products, prices, photos and stock in Admin > Products.
- [ ] Phone, address, Facebook and Telegram links in `.env` (`SHOP_CONTACT_*`).
- [ ] A $0.01 KHQR test order in dollars and one in riel (TEST coupon), then turn the coupon off and cancel the test orders.
- [ ] Place a COD order, confirm it in admin: the customer gets the email, the bell and Telegram messages.
- [ ] Test accounts from the local seeder do not exist on the server.
- [ ] Backups: check `/var/backups/gammax` the next morning and copy them off the server regularly.

## 7. Updates and care

- New version: `bash /var/www/gammax/api/deploy/update.sh`.
- Bakong token: renew about every 90 days (the register page has "Token expired? Renew"), then
  `php artisan config:cache && php artisan bakong:check`.
- Logs: `storage/logs/laravel.log` (errors), `storage/logs/queue.log` (emails and messages).
