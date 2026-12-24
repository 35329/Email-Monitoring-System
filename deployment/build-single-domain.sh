#!/usr/bin/env bash
# Builds the upload packages for ONE domain on cPanel shared hosting WITHOUT SSH
# (dashboard and API on the same address, e.g. https://monitor.example.com):
#   release/<version>-single/ehm-site-<version>.zip     -> extract in the domain's folder
#        (React build, .htaccess, ehm-api.php = Laravel front controller, ehm-install.php)
#   release/<version>-single/ehm-backend-<version>.zip  -> extract in your home folder
#        (creates ehm/backend: Laravel with vendor/, plus the .env.template file)
#   release/<version>-single/INSTALL.txt                -> the installer address with its token
#
# Usage (Git Bash on Windows, or Linux/macOS):
#   deployment/build-single-domain.sh --url https://monitor.example.com
# Needs: git, php 8.3+ (with zip), composer, node/npm. The packages hold no passwords; the
# installer token in INSTALL.txt / ehm-install.php is the only secret: keep the zip private.
# Guide: docs/deployment-single-domain.md
set -euo pipefail

URL=""; ALLOW_DIRTY=0
while [ $# -gt 0 ]; do
  case "$1" in
    --url) URL="${2%/}"; shift 2 ;;
    --allow-dirty) ALLOW_DIRTY=1; shift ;;
    *) echo "unknown option $1"; exit 2 ;;
  esac
done
case "$URL" in https://*) ;; *) echo "--url must be the https:// address of the site (no path)"; exit 2 ;; esac
case "${URL#https://}" in */*) echo "--url must not have a path: the app runs at the root of the domain"; exit 2 ;; esac

ROOT="$(cd "$(dirname "$0")/.." && pwd)"
cd "$ROOT"
if [ "$ALLOW_DIRTY" = 0 ] && [ -n "$(git status --porcelain)" ]; then
  echo "Uncommitted changes. Commit first (packages are built from the last commit), or pass --allow-dirty."
  exit 1
fi
VERSION="$(git describe --always --tags)-$(date -u +%Y%m%d%H%M)"
OUT="$ROOT/release/$VERSION-single"
STAGE="$OUT/.stage"
rm -rf "$STAGE"; mkdir -p "$STAGE/site" "$STAGE/home"
PHP="${PHP:-php}"
ZIP() { "$PHP" "$ROOT/deployment/tools/zipdir.php" "$1" "$2"; }
SD="$ROOT/deployment/single-domain"
TOKEN="$("$PHP" -r 'echo bin2hex(random_bytes(24));')"

echo "== Backend ($VERSION)"
if [ "$ALLOW_DIRTY" = 1 ]; then
  mkdir -p "$STAGE/home/ehm/backend"
  (cd "$ROOT" && git ls-files -co --exclude-standard backend | tar -cf - -T -) | tar -x -C "$STAGE/home/ehm"
else
  mkdir -p "$STAGE/home/ehm"
  git archive HEAD backend | tar -x -C "$STAGE/home/ehm"
fi
(
  cd "$STAGE/home/ehm/backend"
  composer install --no-dev --prefer-dist --optimize-autoloader --classmap-authoritative --no-interaction --no-progress --quiet
  # If Composer had to fall back to git clones, drop their history: it is not code and is huge.
  find vendor -type d -name .git -prune -exec rm -rf {} +
  rm -rf tests phpunit.xml .env .env.example .env.production.example .editorconfig .gitattributes storage/logs/*.log
  printf '%s\n' "$VERSION" > VERSION
)
# The .env template (no secrets). ehm-install.php copies it to .env only if .env does not exist,
# so extracting a newer package never overwrites your settings. Never name it .env.production:
# with APP_ENV=production Laravel would load that file instead of .env.
sed "s#__APP_URL__#$URL#g" "$SD/env.template" > "$STAGE/home/ehm/backend/.env.template"
ZIP "$STAGE/home" "$OUT/ehm-backend-$VERSION.zip"

echo "== Frontend (API $URL/api/v1, same origin)"
(
  cd "$ROOT/frontend"
  [ -d node_modules ] || npm ci --no-audit --no-fund
  # Same origin: the API is at /api/v1 of this domain. VITE_API_MODE is forced off (no demo data).
  # Git Bash on Windows rewrites values that start with / into Windows paths ("/api/v1" became
  # "C:/Program Files/Git/api/v1"). Turn that off here, and give vite a Windows-style output path.
  export MSYS_NO_PATHCONV=1
  OUT="$STAGE/site"; if command -v cygpath >/dev/null 2>&1; then OUT=$(cygpath -m "$OUT"); fi
  VITE_API_BASE_URL="/api/v1" VITE_API_MODE="" npx tsc -b
  VITE_API_BASE_URL="/api/v1" VITE_API_MODE="" npx vite build --outDir "$OUT" --emptyOutDir
)
if grep -rqsE 'api\.example\.com|VITE_API_MODE' "$STAGE/site/assets"; then
  echo "The build points at a placeholder API: check frontend/.env.production.local"; exit 1
fi
if grep -rqsE '[A-Za-z]:/[^"]*/api/v1' "$STAGE/site/assets"; then
  echo "The dashboard calls a Windows folder instead of /api/v1 (path rewritten by the shell)"; exit 1
fi
cp "$SD/htaccess" "$STAGE/site/.htaccess"
cp "$SD/ehm-api.php" "$STAGE/site/ehm-api.php"
sed "s#__INSTALL_TOKEN__#$TOKEN#" "$SD/ehm-install.php" > "$STAGE/site/ehm-install.php"
ZIP "$STAGE/site" "$OUT/ehm-site-$VERSION.zip"

cat > "$OUT/INSTALL.txt" <<TXT
Email Health Monitor $VERSION for $URL (one domain, cPanel without SSH)
Full guide: docs/deployment-single-domain.md

1. cPanel File Manager, your HOME folder (the one that contains public_html):
   upload ehm-backend-$VERSION.zip and Extract. It creates ehm/backend.
2. The folder of ${URL#https://} (cPanel > Domains shows its "Document Root"):
   upload ehm-site-$VERSION.zip and Extract there (turn on "Show Hidden Files": .htaccess must be there).
3. Open the installer and follow its steps:
   $URL/ehm-install.php?token=$TOKEN

Keep this file private: the token above lets anyone run the installer until you delete it.
TXT

rm -rf "$STAGE"
(cd "$OUT" && sha256sum ./*.zip > SHA256SUMS)

cat <<MSG

Done: $OUT
  ehm-backend-$VERSION.zip  extract in your cPanel home folder (creates ehm/backend)
  ehm-site-$VERSION.zip     extract in the document root of ${URL#https://}
  INSTALL.txt               installer address with its token (keep private)
MSG
