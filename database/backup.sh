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

# MySQL : --single-transaction donne une photo cohérente, sans bloquer
#   l'application.
# TiDB : cette option échoue (« SAVEPOINT sp does not exist », erreur 1305).
#   Sans elle, les tables sont lues l'une après l'autre : personne ne doit
#   utiliser le site pendant la sauvegarde, sinon elle peut être incohérente.
VERSION=$(mysql --defaults-extra-file="$OPTIONS" -N "$DB_NAME" -e 'SELECT VERSION()')
case "$VERSION" in
  *TiDB*)
    INSTANTANE=--skip-lock-tables
    echo "TiDB : sauvegarde sans instantané, le site ne doit pas servir pendant ce temps." >&2 ;;
  *)
    INSTANTANE=--single-transaction ;;
esac

# --no-tablespaces, --column-statistics=0, --set-gtid-purged=OFF : ce que
#   mysqldump 8 demande de plus, et que TiDB ou un compte limité refusent.
# --skip-dump-date : deux sauvegardes des mêmes données sont identiques, on
#   peut donc les comparer pour vérifier une restauration.
# On écrit à côté, puis on renomme : une sauvegarde coupée ne garde jamais le
# nom d'une bonne.
mysqldump --defaults-extra-file="$OPTIONS" \
  "$INSTANTANE" --no-tablespaces --column-statistics=0 \
  --set-gtid-purged=OFF --skip-dump-date \
  "$DB_NAME" > "$FICHIER.partiel"

if ! tail -n 1 "$FICHIER.partiel" | grep -q '^-- Dump completed'; then
  echo "Sauvegarde incomplète : $FICHIER.partiel" >&2
  exit 1
fi
# Une base vide donne un fichier complet mais sans rien dedans : on se croirait
# protégé. Le plus souvent, c'est DB_NAME qui désigne la mauvaise base.
TABLES=$(grep -c '^CREATE TABLE' "$FICHIER.partiel" || true)
if [ "$TABLES" -eq 0 ]; then
  rm -f "$FICHIER.partiel"
  echo "La base $DB_NAME ne contient aucune table : rien à sauvegarder." >&2
  exit 1
fi
mv "$FICHIER.partiel" "$FICHIER"
echo "Sauvegarde écrite : $FICHIER ($TABLES tables)"
