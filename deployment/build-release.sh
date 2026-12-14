#!/usr/bin/env bash
# Builds the two upload packages from the committed code:
#   release/<version>/ehm-backend-<version>.zip   -> HostGator (~/ehm), with vendor/ included
#   release/<version>/ehm-frontend-<version>.zip  -> Hostinger (the app subdomain's folder)
#   release/<version>/deploy.sh                    -> runs on HostGator to install/update
#
# Usage (Git Bash on Windows, or Linux/macOS):
#   deployment/build-release.sh --api https://api.example.com --app https://app.example.com
# Needs: git, php 8.3+ (with zip), composer, node/npm. Nothing secret goes into the packages.
set -euo pipefail

API=""; APP=""; ALLOW_DIRTY=0
while [ $# -gt 0 ]; do
  case "$1" in
    --api) API="${2%/}"; shift 2 ;;
    --app) APP="${2%/}"; shift 2 ;;
    --allow-dirty) ALLOW_DIRTY=1; shift ;;
    *) echo "unknown option $1"; exit 2 ;;
  esac
done
case "$API" in https://*) ;; *) echo "--api must be the https:// address of the API (no path)"; exit 2 ;; esac
case "$APP" in https://*) ;; *) echo "--app must be the https:// address of the dashboard"; exit 2 ;; esac

ROOT="$(cd "$(dirname "$0")/.." && pwd)"
cd "$ROOT"
if [ "$ALLOW_DIRTY" = 0 ] && [ -n "$(git status --porcelain)" ]; then
  echo "Uncommitted changes. Commit first (packages are built from the last commit), or pass --allow-dirty."
  exit 1
fi
VERSION="$(git describe --always --tags)-$(date -u +%Y%m%d%H%M)"
OUT="$ROOT/release/$VERSION"
STAGE="$OUT/.stage"
rm -rf "$STAGE"; mkdir -p "$STAGE"
PHP="${PHP:-php}"
ZIP() { "$PHP" "$ROOT/deployment/tools/zipdir.php" "$1" "$2"; }

echo "== Backend ($VERSION)"
git archive HEAD backend | tar -x -C "$STAGE"
(
  cd "$STAGE/backend"
  composer install --no-dev --optimize-autoloader --classmap-authoritative --no-interaction --no-progress --quiet
  rm -rf tests phpunit.xml .env.example .editorconfig .gitattributes storage/logs/*.log
  printf '%s\n' "$VERSION" > VERSION
)
ZIP "$STAGE/backend" "$OUT/ehm-backend-$VERSION.zip"

echo "== Frontend (API $API/api/v1)"
(
  cd "$ROOT/frontend"
  [ -d node_modules ] || npm ci --no-audit --no-fund
  # Environment variables win over .env files; VITE_API_MODE is forced off (no demo data).
  VITE_API_BASE_URL="$API/api/v1" VITE_API_MODE="" npx tsc -b
  VITE_API_BASE_URL="$API/api/v1" VITE_API_MODE="" npx vite build --outDir "$STAGE/frontend" --emptyOutDir
)
if ! grep -rqsF "$API/api/v1" "$STAGE/frontend/assets"; then
  echo "The build does not point at $API/api/v1: check frontend/.env.production.local"; exit 1
fi
sed "s#__API_ORIGIN__#$API#" deployment/hostinger/htaccess.template > "$STAGE/frontend/.htaccess"
ZIP "$STAGE/frontend" "$OUT/ehm-frontend-$VERSION.zip"

tr -d '\r' < deployment/hostgator/deploy.sh > "$OUT/deploy.sh"
rm -rf "$STAGE"
(cd "$OUT" && sha256sum ./*.zip deploy.sh > SHA256SUMS)

cat <<MSG

Done: $OUT
  ehm-backend-$VERSION.zip   upload to HostGator ~/ehm/ together with deploy.sh
  ehm-frontend-$VERSION.zip  extract into the Hostinger folder of ${APP#https://}
Then on HostGator:  bash ~/ehm/deploy.sh ~/ehm/ehm-backend-$VERSION.zip
Guide: docs/deployment.md
MSG
