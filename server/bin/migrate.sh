#!/bin/bash
# Applique les migrations non encore appliquées, dans l'ordre. Identifiants : /root/.void-migrate.cnf
set -u
M="mariadb --defaults-extra-file=/root/.void-migrate.cnf"
$M -e "CREATE TABLE IF NOT EXISTS schema_migrations (version VARCHAR(60) PRIMARY KEY, applied_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP) ENGINE=InnoDB" || exit 1
for f in /var/www/voidstation.shendow.fr/database/migrations/*.sql; do
  v=$(basename "$f" .sql)
  if [ -n "$($M -N -e "SELECT 1 FROM schema_migrations WHERE version='$v'")" ]; then
    echo "déjà appliquée : $v"
  elif $M < "$f" && $M -e "INSERT INTO schema_migrations (version) VALUES ('$v')"; then
    echo "APPLIQUÉE : $v"
  else
    echo "ÉCHEC : $v - STOP"; exit 1
  fi
done
