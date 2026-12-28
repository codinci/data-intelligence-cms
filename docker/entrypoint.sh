#!/bin/sh
# Resolves NAME_FILE variables (Docker secrets) into NAME, then runs the command.
set -eu
for name in DB_PASSWORD DRUPAL_HASH_SALT DRUPAL_ADMIN_PASSWORD; do
  eval "file=\${${name}_FILE:-}"
  if [ -n "$file" ]; then
    export "$name=$(cat "$file")"
  fi
done
exec "$@"
