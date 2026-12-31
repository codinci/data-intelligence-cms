#!/bin/sh
# Idempotent bootstrap: installs from exported configuration into an EMPTY
# database, or runs pending updates on an existing one.
set -eu
cd /opt/cms

query() {
  MYSQL_PWD="$DB_PASSWORD" mariadb --skip-ssl-verify-server-cert -N -B \
    -h "$DB_HOST" -P "${DB_PORT:-3306}" -u "$DB_USER" "$DB_NAME" -e "$1"
}
tables=$(query "SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE()")

if [ "$tables" -eq 0 ]; then
  echo "Empty database: installing from config/sync."
  php scripts/install-site.php
# Ask the database, not dr: dr exits with 0 when Drupal cannot boot, and cached
# configuration hides missing tables.
elif [ "$(query "SELECT value FROM key_value WHERE collection = 'state' AND name = 'install_task'" 2>/dev/null)" != 's:4:"done";' ]; then
  # Reinstalling would destroy data, so a person has to decide.
  echo "Database has $tables tables but no completed Drupal installation. Refusing to reinstall." >&2
  echo "Development only: 'docker compose down --volumes' starts over." >&2
  exit 1
elif [ "${CMS_CONFIG_IMPORT:-false}" = "true" ]; then
  echo "Existing site: updates and configuration import."
  dr deploy
else
  # Development: importing would discard UI changes that are not exported yet.
  echo "Existing site: updates only (CMS_CONFIG_IMPORT is not true)."
  dr updatedb --no-interaction
fi

dr nuruiq:seed

if dr list --raw | grep -q '^nuruiq:portal '; then
  dr nuruiq:portal
else
  echo "Nobody can sign in to the portal: this site lacks the module. Import config/sync, for example with 'dr config:import'." >&2
fi
