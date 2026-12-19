#!/bin/zsh
set -eu
cd "${0:A:h}"
export PATH="$HOME/.volta/bin:/opt/homebrew/bin:$PATH"
export APP_ENV=testing APP_DEBUG=false DB_CONNECTION=sqlite DATABASE_URL=""
export CACHE_STORE=array SESSION_DRIVER=array MAIL_MAILER=array
export DB_DATABASE="$PWD/backend/database/wish-garden-preview.sqlite"
export APP_KEY="base64:$(php -r 'echo base64_encode(random_bytes(32));')"
site="$PWD/backend/storage/app/wish-garden-preview"
url="http://127.0.0.1:4178/e/wedding-preview/guestbook/room"

if [[ ! -f preview/node_modules/ws/package.json ]]; then
  npm --prefix preview ci --ignore-scripts --no-audit --no-fund
fi
live_ready() {
  curl -fsS --max-time 2 "http://127.0.0.1:4179/ready" 2>/dev/null | grep -qx 'garden-live'
}
if [[ "${1:-}" != "--prepare" ]] && curl -fsS --max-time 2 "http://127.0.0.1:4178/preview-ready" 2>/dev/null | grep -qx 'wish-garden'; then
  open "$url"
  if ! live_ready; then exec node preview/garden-live.mjs; fi
  exit 0
fi

if [[ -e backend/bootstrap/cache/config.php ]]; then
  print 'The backend has a cached configuration. Clear it before starting the isolated preview.'
  exit 1
fi
touch "$DB_DATABASE"
chmod 600 "$DB_DATABASE"
php backend/artisan migrate --force --quiet
php preview/wish-garden.php
VITE_API_BASE_URL=/api npm --prefix web run build -- --outDir "$site"
if [[ "${1:-}" == "--prepare" ]]; then
  exit 0
fi

print "Wish Garden preview at $url"
if [[ "${1:-}" != "--background" ]]; then
  (
    for attempt in {1..30}; do
      if curl -fsS --max-time 1 "http://127.0.0.1:4178/preview-ready" 2>/dev/null | grep -qx 'wish-garden'; then
        open "$url"
        break
      fi
      sleep 0.2
    done
  ) &
fi
if ! live_ready; then
  node preview/garden-live.mjs &
  live_pid=$!
  trap 'kill "$live_pid" 2>/dev/null || true' EXIT
fi
php -S 127.0.0.1:4178 -t "$site" "$PWD/preview/wish-garden.php"
