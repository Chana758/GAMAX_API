#!/usr/bin/env bash
# Nightly backup: the PostgreSQL database and the uploaded product photos.
# Reads DB_* from the API's .env. Keeps the last 14 days in /var/backups/gammax.
# Copy the folder off the server too (another computer or cloud drive): a backup on the same disk
# does not help if the server is lost.
set -euo pipefail

APP=/var/www/gammax/api
DEST=/var/backups/gammax
KEEP_DAYS=14
STAMP=$(date +%Y-%m-%d_%H%M)

env_value() { grep -E "^$1=" "$APP/.env" | tail -1 | cut -d= -f2- | sed -e 's/^"//' -e 's/"$//'; }

mkdir -p "$DEST"
PGPASSWORD="$(env_value DB_PASSWORD)" pg_dump \
  -h "$(env_value DB_HOST)" -p "$(env_value DB_PORT)" -U "$(env_value DB_USERNAME)" \
  -Fc "$(env_value DB_DATABASE)" > "$DEST/db_$STAMP.dump"

tar -czf "$DEST/uploads_$STAMP.tar.gz" -C "$APP/storage/app" public

find "$DEST" -type f -mtime +"$KEEP_DAYS" -delete
echo "$(date '+%F %T') backup ok: db_$STAMP.dump uploads_$STAMP.tar.gz"
