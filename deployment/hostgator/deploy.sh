#!/usr/bin/env bash
# Installs or updates the backend on HostGator. Run over SSH (or cPanel > Terminal):
#   bash ~/ehm/deploy.sh ~/ehm/ehm-backend-<version>.zip
#
# Layout:  ~/ehm/backend        live code; the api subdomain's document root is ~/ehm/backend/public
#          ~/ehm/backend.prev   the previous version, for rollback:  bash ~/ehm/deploy.sh --rollback
# .env and storage/ (logs) carry over from version to version. The database is never dropped.
set -euo pipefail

BASE="${EHM_HOME:-$HOME/ehm}"
LIVE="$BASE/backend"; NEW="$BASE/backend.new"; PREV="$BASE/backend.prev"

# PHP 8.3+ for the command line (cPanel's default "php" can be older than the website's).
if [ -z "${PHP:-}" ]; then
  for p in /opt/cpanel/ea-php84/root/usr/bin/php /opt/cpanel/ea-php83/root/usr/bin/php /usr/local/bin/php php; do
    if command -v "$p" >/dev/null 2>&1 && "$p" -r 'exit(PHP_VERSION_ID >= 80300 ? 0 : 1);' 2>/dev/null; then PHP="$p"; break; fi
  done
fi
[ -n "${PHP:-}" ] || { echo "No PHP 8.3+ found. Set PHP=/path/to/php8.3 and run again."; exit 1; }
echo "Using $PHP ($("$PHP" -r 'echo PHP_VERSION;'))"
artisan() { "$PHP" "$LIVE/artisan" "$@"; }

wait_for_tick() { # a cron pass must not run while files are being swapped
  for _ in $(seq 1 75); do
    pgrep -u "$(id -u)" -f "artisan ehm:tick" >/dev/null 2>&1 || return 0
    echo "Waiting for the running monitoring pass to finish..."; sleep 10
  done
  echo "A monitoring pass is still running after 12 minutes; try again later."; exit 1
}

# Keeps the PHP version line cPanel's MultiPHP Manager adds to public/.htaccess.
keep_handler() { # $1 old .htaccess, $2 new .htaccess
  [ -f "$1" ] || return 0
  local block; block="$(sed -n '/# php -- BEGIN cPanel-generated handler/,/# php -- END cPanel-generated handler/p' "$1")"
  [ -n "$block" ] && printf '\n%s\n' "$block" >> "$2" || true
}

finish() {
  artisan migrate --force
  artisan config:cache
  artisan route:cache
  artisan up
  echo; artisan ehm:doctor || true
}

if [ "${1:-}" = "--finish" ]; then finish; exit 0; fi

if [ "${1:-}" = "--rollback" ]; then
  [ -d "$PREV" ] || { echo "No previous version to roll back to."; exit 1; }
  artisan down --retry=60 || true
  wait_for_tick
  rm -rf "$NEW"; mv "$LIVE" "$NEW"; mv "$PREV" "$LIVE"
  rm -rf "$LIVE/storage"; mv "$NEW/storage" "$LIVE/storage"
  cp -p "$NEW/.env" "$LIVE/.env"
  mv "$NEW" "$PREV"
  echo "Rolled back to $(cat "$LIVE/VERSION" 2>/dev/null). Database migrations are NOT undone."
  artisan config:cache; artisan route:cache; artisan up
  exit 0
fi

ZIPFILE="${1:?usage: deploy.sh <ehm-backend-VERSION.zip> | --finish | --rollback}"
[ -f "$ZIPFILE" ] || { echo "Not found: $ZIPFILE"; exit 1; }
if [ -f "$BASE/SHA256SUMS" ] && command -v sha256sum >/dev/null; then
  # Lines look like "<hash>  ./name" (or "<hash> *./name" when built on Windows).
  expected="$(tr -d '\r' < "$BASE/SHA256SUMS" | grep -E "[ *]\./$(basename "$ZIPFILE")\$" | cut -d' ' -f1 || true)"
  actual="$(sha256sum "$ZIPFILE" | cut -d' ' -f1)"
  [ -n "$expected" ] || { echo "SHA256SUMS does not list $(basename "$ZIPFILE"): upload the SHA256SUMS from the same release."; exit 1; }
  [ "$expected" = "$actual" ] || { echo "Checksum mismatch: the upload is incomplete or changed. Upload the zip again."; exit 1; }
  echo "Checksum OK"
fi

rm -rf "$NEW"; mkdir -p "$NEW"
if command -v unzip >/dev/null; then unzip -q "$ZIPFILE" -d "$NEW"
else "$PHP" -r '$z=new ZipArchive; if($z->open($argv[1])!==true) exit(1); $z->extractTo($argv[2]);' "$ZIPFILE" "$NEW"; fi
chmod -R u+rwX,go-w "$NEW"
echo "Unpacked $(cat "$NEW/VERSION")"

if [ ! -d "$LIVE" ]; then
  # ---------------- first installation
  mv "$NEW" "$LIVE"
  chmod -R u+rwX "$LIVE/storage" "$LIVE/bootstrap/cache"
  if [ ! -f "$LIVE/.env" ]; then
    cp "$LIVE/.env.production.example" "$LIVE/.env"; chmod 600 "$LIVE/.env"
    cat <<MSG

First installation unpacked to $LIVE.
Next (docs/deployment.md, section 4):
  1. nano $LIVE/.env          fill in every value marked CHANGE
  2. $PHP $LIVE/artisan key:generate --force
  3. $PHP $LIVE/artisan ehm:credential-key   paste into EHM_CREDENTIAL_KEY, and back it up
  4. bash $0 --finish
MSG
    exit 0
  fi
  finish; exit 0
fi

# ---------------- update
cp -p "$LIVE/.env" "$NEW/.env"
keep_handler "$LIVE/public/.htaccess" "$NEW/public/.htaccess"
artisan down --retry=60 || true
wait_for_tick
rm -rf "$PREV"
rm -rf "$NEW/storage"; mv "$LIVE/storage" "$NEW/storage"
mv "$LIVE" "$PREV"; mv "$NEW" "$LIVE"
mkdir -p "$PREV/storage"   # keeps the previous copy runnable for --rollback
finish
echo "Updated to $(cat "$LIVE/VERSION"). Previous version kept in $PREV."
