# The API as one container, for the portfolio demo on Render (docs/DEPLOY-PORTFOLIO.md).
# A real shop uses the VPS setup in docs/DEPLOY.md: it needs the queue worker and the scheduler.
FROM php:8.4-apache

RUN apt-get update \
    && apt-get install -y --no-install-recommends libpq-dev unzip \
    && docker-php-ext-install pdo_pgsql opcache \
    && a2enmod rewrite \
    && rm -rf /var/lib/apt/lists/*

COPY --from=composer:2 /usr/bin/composer /usr/bin/composer
COPY deploy/render/apache.conf /etc/apache2/sites-available/000-default.conf
COPY deploy/render/php.ini /usr/local/etc/php/conf.d/zz-gammax.ini

WORKDIR /var/www/html

# Packages first: they are only downloaded again when composer.lock changes
COPY composer.json composer.lock ./
RUN composer install --no-dev --no-scripts --no-autoloader --no-interaction --prefer-dist

COPY . .
RUN mkdir -p storage/app/public storage/logs storage/framework/cache/data storage/framework/sessions storage/framework/views bootstrap/cache \
    && composer dump-autoload --no-dev --optimize \
    && chown -R www-data:www-data storage bootstrap/cache

CMD ["bash", "deploy/render/start.sh"]
