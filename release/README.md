# Wish Garden

Check out events-backend as backend and events-frontend as web under one directory. Copy the contents of backend/release into that parent directory so deployment, preview, backend and web are siblings. Use PHP 8.3 or later, Composer and Node 24. Install backend and web dependencies first.

For an isolated preview on macOS run ./Start\ Wish\ Garden.command from the parent directory. The preview uses a separate SQLite file and local signing key. To run the garden tests use npm --prefix preview ci followed by node --test preview/*.test.mjs web/src/pages/gardenMotion.test.js.

## Updating the existing server

Keep the existing .env.production, data and storage. Before changing Compose, back up the database with sh deployment/backup.sh. Create .env.garden once in the parent directory with mode 0600 and a GARDEN_KEY generated from 32 random bytes encoded as hex. Keep this key private. PHP and the garden service both use it. Build web with VITE_API_BASE_URL=/api npm --prefix web run build. The garden service also needs web/package.json and the shared JavaScript modules under web/src/pages.

Run Docker Compose with -f deployment/compose.yaml --project-directory . from the parent. Build php and garden, inspect pending migrations, run php artisan migrate --force in the new PHP image, then start the services and reload Caddy. The production socket accepts https://whywedo.life as its origin. Only the web service publishes ports.

Enable avatars and the Wish Garden from Admin → Events → Edit. The setting defaults to off. Disabling it keeps existing wishes and avatar data. Open garden sessions check the setting every 15 seconds. The service allows up to 50 simultaneous connections and the garden shows up to 100 saved avatars per page.
