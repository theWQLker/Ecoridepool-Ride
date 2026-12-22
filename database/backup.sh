#!/usr/bin/env bash
# Sauvegarde la base relationnelle dans un seul fichier .sql.
#
#   backup.sh [fichier]      par défaut : /backups/<base>-<date>.sql
#
# En local :  docker compose run --rm db-tools backup.sh
# En ligne :  voir docs/deploiement.md, section 8.
set -euo pipefail
. "$(dirname "$0")/connexion.sh"

FICHIER=${1:-/backups/$DB_NAME-$(date +%Y-%m-%d-%H%M%S).sql}
if [ -e "$FICHIER" ]; then
  echo "$FICHIER existe déjà : je n'écrase pas une sauvegarde." >&2
  exit 1
fi

# --single-transaction : une photo cohérente, sans bloquer l'application.
# --no-tablespaces, --column-statistics=0, --set-gtid-purged=OFF : ce que
#   mysqldump 8 demande de plus, et que TiDB ou un compte limité refusent.
# --skip-dump-date : deux sauvegardes des mêmes données sont identiques, on
#   peut donc les comparer pour vérifier une restauration.
# On écrit à côté, puis on renomme : une sauvegarde coupée ne garde jamais le
# nom d'une bonne.
mysqldump --defaults-extra-file="$OPTIONS" \
  --single-transaction --no-tablespaces --column-statistics=0 \
  --set-gtid-purged=OFF --skip-dump-date \
  "$DB_NAME" > "$FICHIER.partiel"

if ! tail -n 1 "$FICHIER.partiel" | grep -q '^-- Dump completed'; then
  echo "Sauvegarde incomplète : $FICHIER.partiel" >&2
  exit 1
fi
mv "$FICHIER.partiel" "$FICHIER"
echo "Sauvegarde écrite : $FICHIER ($(grep -c '^CREATE TABLE' "$FICHIER") tables)"
