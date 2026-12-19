#!/bin/sh
set -eu
cd "$(dirname "$0")/.."
docker compose -f deployment/compose.yaml --project-directory . exec -T php php -r '
$directory = "/var/lib/wedding/backups";
if (!is_dir($directory)) mkdir($directory, 0700, true);
$path = $directory . "/wedding-" . gmdate("Ymd-His") . ".sqlite";
$database = new PDO("sqlite:/var/lib/wedding/wedding.sqlite");
$database->exec("VACUUM INTO " . $database->quote($path));
chmod($path, 0600);
echo "Database backup created.\n";
'
