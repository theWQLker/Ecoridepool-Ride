#!/usr/bin/env bash
# Recharge une sauvegarde faite par backup.sh dans la base DB_NAME.
#
#   restore.sh <fichier> [--ecraser]
#
# En local :  docker compose run --rm db-tools restore.sh <fichier>
# En ligne :  voir docs/deploiement.md, section 8.
set -euo pipefail

FICHIER=${1:?Usage : restore.sh <fichier> [--ecraser]}
# Le nom seul suffit pour une sauvegarde rangée dans /backups.
[ -e "$FICHIER" ] || FICHIER=/backups/$FICHIER
if ! tail -n 1 "$FICHIER" | grep -q '^-- Dump completed'; then
  echo "$FICHIER est incomplet : restauration refusée." >&2
  exit 1
fi
. "$(dirname "$0")/connexion.sh"

# Le fichier remplace les tables qu'il contient. Sur une base déjà remplie, il
# faut donc le demander : une erreur de DB_NAME ne doit rien effacer.
TABLES=$(mysql --defaults-extra-file="$OPTIONS" -N "$DB_NAME" -e 'SHOW TABLES' | wc -l)
if [ "$TABLES" -gt 0 ] && [ "${2:-}" != "--ecraser" ]; then
  echo "La base $DB_NAME sur $DB_HOST contient déjà $TABLES tables." >&2
  echo "Ajoutez --ecraser pour les remplacer." >&2
  exit 1
fi

mysql --defaults-extra-file="$OPTIONS" "$DB_NAME" < "$FICHIER"
echo "Base $DB_NAME restaurée depuis $FICHIER."
