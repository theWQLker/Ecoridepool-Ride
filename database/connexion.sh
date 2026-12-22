# Réglages de connexion communs à backup.sh et restore.sh (chargé par « . »).
#
# Les identifiants viennent des mêmes variables que l'application : DB_HOST,
# DB_PORT, DB_NAME, DB_USER, DB_PASS, DB_SSL, DB_SSL_CA. Rien n'est écrit ici.
#
# EN: shared connection settings. Credentials come from the environment only.

for v in DB_HOST DB_NAME DB_USER DB_PASS; do
  if [ -z "${!v:-}" ]; then
    echo "Variable $v manquante." >&2
    exit 1
  fi
done

# Le mot de passe passe par un fichier temporaire lisible par moi seul, effacé
# à la fin. En argument (-p...), il serait visible dans la liste des processus.
umask 077
OPTIONS=$(mktemp)
trap 'rm -f "$OPTIONS"' EXIT
# Guillemets et barres obliques inverses protégés : un mot de passe généré peut
# en contenir, et le fichier serait mal lu.
echappe() { printf '%s' "$1" | sed 's/\\/\\\\/g; s/"/\\"/g'; }
{
  echo '[client]'
  echo "host=\"$(echappe "$DB_HOST")\""
  echo "port=${DB_PORT:-3306}"
  echo "user=\"$(echappe "$DB_USER")\""
  echo "password=\"$(echappe "$DB_PASS")\""
  echo 'default-character-set=utf8mb4'
} > "$OPTIONS"

# Même règle que App\Services\Database : TLS avec certificat vérifié, sauf
# DB_SSL=0 pour le MySQL local. Sans certificat lisible, on s'arrête.
if [ "${DB_SSL:-1}" = "0" ]; then
  echo 'ssl-mode=PREFERRED' >> "$OPTIONS"
else
  CA=''
  for f in "${DB_SSL_CA:-}" /etc/ssl/certs/ca-certificates.crt /etc/pki/tls/certs/ca-bundle.crt; do
    if [ -n "$f" ] && [ -r "$f" ]; then CA=$f; break; fi
  done
  if [ -z "$CA" ]; then
    echo "Aucun certificat d'autorité lisible : connexion refusée (voir DB_SSL_CA)." >&2
    exit 1
  fi
  { echo 'ssl-mode=VERIFY_IDENTITY'; echo "ssl-ca=$CA"; } >> "$OPTIONS"
fi
