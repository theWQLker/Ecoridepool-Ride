# Déploiement d'EcoRidePool

Ce document permet de mettre l'application en ligne sur Render (offre gratuite),
de la mettre à jour, de sauvegarder et de restaurer ses données.
Il suppose un compte GitHub, un compte Render, une base TiDB Cloud et un cluster
MongoDB Atlas déjà créés. Budget : 0 €.

## 1. Vue d'ensemble

```
Navigateur ──HTTPS──> Render (conteneur Docker : Apache + PHP 8.2 + Slim)
                         ├──TLS, port 4000──> TiDB Cloud Serverless (MySQL)
                         └──TLS───────────────> MongoDB Atlas (préférences)
```

- L'image est construite par Render à partir du `Dockerfile` à la racine du dépôt.
- Apache écoute sur le port donné par la variable `PORT` (imposée par Render).
- Aucun secret n'est dans l'image ni dans le dépôt : tout passe par les
  variables d'environnement saisies dans Render.
- La route `GET /health` dit si l'application et ses deux bases répondent
  (200 si tout va bien, 503 sinon).

## 2. Variables d'environnement requises

À saisir dans Render, onglet **Environment** du service. Les valeurs se trouvent
dans les consoles TiDB Cloud (bouton **Connect** du cluster) et Atlas
(**Connect** › **Drivers**).

| Variable | Obligatoire | Exemple de forme | Rôle |
|---|---|---|---|
| `APP_ENV` | oui | `production` | `production` masque traces et messages d'erreur. Seul `development` les affiche. Absente = comportement production. |
| `DB_HOST` | oui | `gateway01.<région>.prod.aws.tidbcloud.com` | Hôte TiDB Cloud |
| `DB_PORT` | oui pour TiDB | `4000` | Port MySQL. TiDB Cloud écoute sur 4000 ; 3306 par défaut si absent |
| `DB_NAME` | oui | `ecoridepool` | Nom de la base |
| `DB_USER` | oui | `<préfixe>.root` | Utilisateur TiDB (avec son préfixe) |
| `DB_PASS` | oui | *(secret)* | Mot de passe TiDB |
| `MONGO_URI` | oui | `mongodb+srv://<user>:<mdp>@<cluster>.mongodb.net/` | Chaîne de connexion Atlas |
| `DB_SSL` | non | `0` | Ne la définir **que** pour un MySQL local sans TLS. En ligne : ne pas la définir (TLS actif) |
| `DB_SSL_CA` | non | `/chemin/ca.pem` | Fichier d'autorité de certification. Par défaut : celui du système, suffisant pour TiDB Cloud |
| `MAIL_HOST` | non | `sandbox.smtp.mailtrap.io` | Serveur d'envoi des mails. Vide ou absente : aucun mail n'est envoyé, tout le reste marche |
| `MAIL_PORT` | non | `2525` | 2525 par défaut |
| `MAIL_USER`, `MAIL_PASS` | avec `MAIL_HOST` | *(secret)* | Identifiants donnés par le fournisseur |
| `MAIL_FROM` | avec `MAIL_HOST` | `ne-pas-repondre@<domaine>` | Adresse d'expédition, acceptée par le fournisseur |
| `MAIL_TLS` | non | `0` | Seulement pour Mailpit en local. En ligne : ne pas la définir (TLS obligatoire) |
| `PORT` | non | `10000` | Fournie par Render. Ne pas la saisir à la main |

**Mails : utiliser le port 2525.** L'offre gratuite de Render bloque les ports 25,
465 et 587 ([documentation](https://render.com/docs/free)). Le fournisseur doit
donc accepter le 2525 avec STARTTLS.

**Pour la démonstration, choisir une boîte de capture** (Mailtrap Sandbox, par
exemple) : elle garde les mails sans les livrer. Les comptes de test ont des
adresses en `@ecoride.com`, un domaine qui existe et qui ne nous appartient pas.
Avec un vrai envoi, des inconnus recevraient ces messages.

Côté Atlas, onglet **Network Access** : autoriser `0.0.0.0/0`. Les adresses
sortantes de l'offre gratuite de Render ne sont pas fixes, on ne peut donc pas
restreindre par adresse ; la protection repose sur l'utilisateur et le mot de
passe de la chaîne de connexion. TiDB Cloud Serverless accepte les connexions
publiques en TLS sans liste d'adresses.

## 3. Publier une modification sur GitHub

Render déploie ce qui arrive sur la branche `main` du dépôt GitHub.
Le flux du projet : une branche `feature/<tranche>` créée depuis `dev`,
une pull request vers `dev`, puis `dev` vers `main` à chaque jalon.

Pour pousser une branche :

```bash
git push origin feature/<tranche>
```

> **Note d'exploitation : ne jamais utiliser `git push --mirror` ni `git push --all` sur ce dépôt.**
>
> - `--mirror` publie **toutes** les références locales, y compris celles qui ne
>   sont pas des branches (`refs/` hors `refs/heads`) et que des outils locaux créent
>   pour leurs points de contrôle ou sauvegardes. Il **supprime** aussi côté
>   GitHub tout ce qui n'existe pas en local.
> - `--all` publie **toutes** les branches locales, y compris des branches de
>   sauvegarde privées.
>
> On pousse toujours une branche nommée : `git push origin feature/<tranche>`.
> Les sauvegardes privées se gardent **hors du dépôt**, par exemple avec un bundle
> dans un dossier séparé :
>
> ```bash
> git bundle create ../sauvegardes/ecoride-AAAA-MM-JJ.bundle --branches
> ```

## 4. Vérifier l'image en local (avant le premier déploiement)

Prérequis : Docker installé.

```bash
git clone https://github.com/theWQLker/Ecoridepool-Ride.git
cd Ecoridepool-Ride
docker build -t ecoride .
```

Créer un fichier `render.env` **hors du dépôt** (par exemple dans le dossier
parent) avec les variables de la section 2, une par ligne `NOM=valeur`, puis :

```bash
docker run --rm -p 10000:10000 -e PORT=10000 --env-file ../render.env ecoride
```

Contrôles :

- <http://localhost:10000/> affiche la page d'accueil ;
- <http://localhost:10000/health> renvoie `{"status":"ok","mysql":"ok","mongodb":"ok"}`
  avec le code 200.

Si `/health` renvoie 503, la ligne `"mysql":"error"` ou `"mongodb":"error"` dit
quelle base ne répond pas. Le détail de l'erreur est dans la sortie du conteneur
(jamais dans la réponse HTTP, voir section 13).

## 5. Créer le service sur Render (une seule fois)

1. Se connecter sur <https://dashboard.render.com>.
2. **New** › **Web Service**.
3. Choisir **Git Provider** › GitHub, autoriser Render à lire le dépôt
   `theWQLker/Ecoridepool-Ride`, le sélectionner.
4. Remplir le formulaire :
   - **Name** : `ecoridepool-ride` (devient `https://ecoridepool-ride.onrender.com`,
     ou une variante si le nom est pris) ;
   - **Language** : `Docker` (Render détecte le `Dockerfile` à la racine) ;
   - **Branch** : `main` ;
   - **Region** : `Frankfurt (EU Central)`, la plus proche des utilisateurs français
     et des bases si elles sont en Europe ;
   - **Instance Type** : `Free`.
5. **Environment Variables** : ajouter toutes les variables obligatoires de la
   section 2 (bouton **Add from .env** possible en collant le contenu de `render.env`).
6. **Advanced** › **Health Check Path** : `/health`.
7. **Deploy Web Service**.

Le premier build prend quelques minutes (compilation de l'extension MongoDB).
Le journal défile dans l'onglet **Logs**.

## 6. Vérifier le déploiement

Quand le statut passe à **Live** :

```bash
curl -i https://<nom-du-service>.onrender.com/health
```

Attendu : `HTTP/2 200` et `{"status":"ok","mysql":"ok","mongodb":"ok"}`.
Ouvrir ensuite la page d'accueil, se connecter avec un compte de test et
afficher `/carpools` pour vérifier une vraie lecture MySQL.

## 7. Mettre à jour

Chaque fusion sur `main` déclenche un nouveau déploiement (**Auto-Deploy**,
actif par défaut). Pour relancer sans nouveau commit : **Manual Deploy** ›
**Deploy latest commit**. En cas de problème : onglet **Events**, choisir un
déploiement précédent et **Rollback**.

Pour changer une variable : onglet **Environment**, modifier, **Save Changes** :
Render redéploie avec la nouvelle valeur.

## 8. Sauvegarde et restauration

Les données vivent dans TiDB Cloud et Atlas, **jamais** dans le conteneur.
Redéployer ou redémarrer le service ne perd donc aucune donnée en base.
Les fichiers de sauvegarde produits ci-dessous contiennent des données
personnelles : les garder hors du dépôt Git.

### Base relationnelle (TiDB Cloud)

Les scripts `database/backup.sh` et `database/restore.sh` tournent dans un
conteneur `mysql:8.0` : rien à installer à part Docker. Ils lisent les mêmes
variables que l'application et ne contiennent aucun identifiant.

Dans un terminal Bash, à la racine du dépôt :

```bash
export DB_HOST=<hôte TiDB> DB_PORT=4000 DB_USER=<préfixe>.root DB_NAME=<base>
read -rs DB_PASS && export DB_PASS      # saisi sans s'afficher ni rester dans l'historique

# --no-deps : ne démarre pas le MySQL local. DB_SSL=1 : TLS, certificat vérifié.
en_ligne() {
  docker compose run --rm --no-deps -T -e DB_HOST -e DB_PORT -e DB_USER \
    -e DB_PASS -e DB_NAME -e DB_SSL=1 db-tools "$@"
}
# Une commande SQL sur la base DB_NAME
sql() { en_ligne -c '. ./connexion.sh; mysql --defaults-extra-file="$OPTIONS" "$@"' sql "$@"; }
```

Sauvegarde, écrite dans `backups/` (ignoré par Git) :

```bash
en_ligne backup.sh
```

Restauration. Sans `--ecraser`, le script refuse une base qui contient déjà des
tables ; il refuse toujours un fichier incomplet :

```bash
en_ligne restore.sh <fichier> --ecraser
```

**Personne ne doit utiliser le site pendant la sauvegarde.** Sur MySQL, l'option
`--single-transaction` de `mysqldump` prend une photo de la base à un instant
donné. Sur TiDB elle échoue (erreur 1305, `SAVEPOINT sp does not exist`). Le
script reconnaît TiDB et utilise `--skip-lock-tables` : les tables sont lues
l'une après l'autre, et une réservation faite entre deux lectures donnerait un
fichier incohérent. Pour ce projet de démonstration, choisir un moment sans
visite suffit.

La même sauvegarde sans le script, avec un client `mysqldump` 8.0 :

```bash
mysqldump -h "$DB_HOST" -P 4000 -u "$DB_USER" -p \
  --ssl-mode=VERIFY_IDENTITY --ssl-ca=<cacert.pem> \
  --skip-lock-tables --no-tablespaces --set-gtid-purged=OFF --column-statistics=0 \
  --result-file=<fichier.sql> "$DB_NAME"
```

La dernière ligne du fichier doit contenir `Dump completed`, sinon il est coupé.
Le script fait ce contrôle lui-même.

### MongoDB (Atlas)

Prérequis : MongoDB Database Tools (`mongodump`, `mongorestore`).

Sauvegarde :

```bash
mongodump --uri "$MONGO_URI" --db ecoridepool --out ecoride-mongo-AAAA-MM-JJ
```

Restauration (`--drop` remplace les collections existantes) :

```bash
mongorestore --uri "$MONGO_URI" --drop ecoride-mongo-AAAA-MM-JJ
```

### Vérifier une restauration

Relancer `curl -i https://<nom-du-service>.onrender.com/health` (200 attendu),
puis afficher une page qui lit chaque base : `/carpools` (MySQL) et `/profile`
d'un utilisateur ayant des préférences (MongoDB).

## 9. Remplacer la base en ligne par le nouveau schéma

**Fait le 22 décembre 2026**, le site utilise `ecoridepool_prod`. La procédure
reste valable pour recharger des données fraîches.

La base d'avant datait de 2025. Elle n'avait pas la structure de
`database/schema.sql` : aucune contrainte `CHECK`, une ancienne table `rides`
qui ne sert plus, une colonne `users.status` en double de `suspended`, une
colonne `commission` qui accepte NULL, et la collation `utf8mb4_bin`.

**Le principe : créer une nouvelle base à côté et changer `DB_NAME`.** Rien
n'est modifié dans l'ancienne, donc le retour arrière tient en une variable. Les
écarts ci-dessus disparaissent sans script de migration.

Ce que ça implique : les comptes et trajets créés en ligne ne sont pas repris.
Ils restent dans l'ancienne base et dans la sauvegarde.

### Avant de commencer

- Prendre un moment sans visite.
- Avoir sous la main les mots de passe admin et employé de l'instance en ligne.
- Définir `en_ligne` et `sql` (section 8), avec `DB_NAME` = **l'ancienne** base.

Les exemples supposent `ecoridepool` pour l'ancienne base et `ecoridepool_prod`
pour la nouvelle.

### 1. Sauvegarder

```bash
en_ligne backup.sh
```

Attendu : `Sauvegarde écrite : … (n tables)`. Sauvegarder aussi MongoDB (section
8). Sans ces deux fichiers, on s'arrête là.

### 2. Activer les contraintes, puis créer la base

TiDB ignore les `CHECK` tant que ce réglage vaut `OFF`, sa valeur par défaut.
Il doit être actif **avant** la création des tables : une contrainte ignorée
n'est pas enregistrée, l'activer après ne la fait pas revenir.

```bash
sql -e "SET GLOBAL tidb_enable_check_constraint = ON"
sql -e "SHOW GLOBAL VARIABLES LIKE 'tidb_enable_check_constraint'"   # attendu : ON
sql -e "CREATE DATABASE ecoridepool_prod"
export DB_NAME=ecoridepool_prod
```

L'offre gratuite accepte ce `SET GLOBAL` (vérifié le 22 décembre 2026). S'il
était refusé un jour, les clés étrangères, les unicités, les
listes de valeurs et les colonnes `UNSIGNED` protègent quand même. Le nombre de
places, la note, le prix minimum et le signe des mouvements ne sont plus gardés
que par le code. Il le fait depuis que la réservation est une transaction avec
verrou : essayé sur un TiDB local avec les `CHECK` ignorées
([model-layer.md](technique/model-layer.md), sections 4 et 5). On peut donc basculer,
à condition de déployer aussi le nouveau code (étape 8).

### 3. Créer les tables et charger les données

```bash
en_ligne -c '. ./connexion.sh
  for f in schema seed; do mysql --defaults-extra-file="$OPTIONS" "$DB_NAME" < $f.sql; done'
sql -e "SELECT COUNT(*) FROM information_schema.check_constraints
        WHERE constraint_schema = 'ecoridepool_prod'"                  # attendu : 16
```

### 4. Changer les mots de passe admin et employé

`seed.sql` est public, donc ses hashes aussi. Cette étape se fait **avant** la
bascule. On reprend les hashes de l'ancienne base :

```bash
sql -e "UPDATE ecoridepool_prod.users n
          JOIN ecoridepool.users o ON o.email COLLATE utf8mb4_unicode_ci = n.email
           SET n.password = o.password
         WHERE n.role IN ('admin', 'employee');
        SELECT ROW_COUNT()"                                          # attendu : 3
```

Trois et non quatre : `employee2@ecoride.com` n'existe pas dans l'ancienne base.
Sans rien faire, il garderait le mot de passe public de `seed.sql`. Il faut donc
lui en donner un avant la bascule. Cette commande lit le mot de passe au clavier et affiche son
hash, à mettre dans un `UPDATE` :

```bash
read -rs MDP && printf '%s' "$MDP" | docker compose run --rm --no-deps -T app \
  php -r 'echo password_hash(stream_get_contents(STDIN), PASSWORD_BCRYPT), PHP_EOL;'; unset MDP
```

### 5. Contrôler avant d'ouvrir

```bash
en_ligne -c '. ./connexion.sh; mysql --defaults-extra-file="$OPTIONS" -t "$DB_NAME" < checks.sql'
```

Attendu : 0 partout dans les deux premiers tableaux, puis 24 / 3 / 21 / 400 / 40
/ 0 dans le troisième.

### 6. Vider les préférences MongoDB

Les préférences sont rangées par numéro de compte. Les numéros changent avec la
nouvelle base : un compte afficherait celles de quelqu'un d'autre. Après la
sauvegarde de l'étape 1, vider la collection `ecoridepool.user_preferences`
depuis la console Atlas.

### 7. Basculer

Dans Render, onglet **Environment** : `DB_NAME` = `ecoridepool_prod`, puis **Save
Changes**. Render redéploie seul.

- `/health` répond 200 avec `mysql` et `mongodb` à `ok` ;
- `/carpools` affiche des trajets à venir ;
- un passager et un conducteur du README se connectent ;
- les quatre comptes admin et employé se connectent avec le mot de passe en
  ligne, et **refusent** celui de la base locale (401).

### 8. Déployer le code

**La base d'abord, le code ensuite** (fusion sur `main`). L'ancien code
fonctionne sur la nouvelle base, sauf la suppression d'un compte par l'admin. En
séparant les deux, on sait lequel est en cause si quelque chose casse.

L'inverse ne marche pas : le nouveau code écrit dans `credit_movements`, absente
de l'ancienne base. Sans elle, l'inscription, la réservation et le paiement
échouent. Enchaîner les deux étapes sans attendre : l'ancien code change les
soldes sans écrire de mouvement. Relancer ensuite `checks.sql` (étape 5).

### Retour arrière

Remettre l'ancienne valeur de `DB_NAME` dans Render et restaurer les
préférences MongoDB (section 8). L'ancienne base n'a pas bougé. Ce qui a été
créé en ligne depuis la bascule reste dans la nouvelle.

L'ancienne base se supprime plus tard, une fois la nouvelle validée et la
sauvegarde vérifiée par une restauration.

### Les dates vieillissent

Les trajets « à venir » vont jusqu'à 45 jours après le chargement. Une fois leur
départ passé, ils disparaissent de la recherche, qui finit donc vide. Avant une
démonstration, avancer les dates : section 13.

### Ce qui a été essayé

La procédure a été répétée en local sur un TiDB v8.5.3, avec les structures de
2025 et le réglage `CHECK` à `OFF` au départ : étapes 1 à 5, puis l'ancien et le
nouveau code sur chacune des deux bases (connexion, liste des trajets, profil).
Elle a ensuite été jouée en ligne le 22 décembre 2026 : réglage accepté, TLS vers
TiDB Cloud, `checks.sql` à 0 partout, puis bascule et déploiement du code.

## 10. Mettre à jour la base pour la validation par le passager

À faire une fois, sur la base déjà en ligne. Les comptes, les trajets et les
crédits sont gardés. Une base neuve n'en a pas besoin. Ce que fait le script :
[validation-passager.md](technique/validation-passager.md), section 5.

**La base d'abord, le code ensuite.** L'ancien code marche sur la nouvelle
structure. L'inverse non : l'espace employé répondrait 500 et signaler un
problème échouerait.

Prendre un moment sans visite. Définir `en_ligne` et `sql` (section 8) avec
`DB_NAME=ecoridepool_prod`, depuis un dépôt à jour.

```bash
# Le même script, lancé deux fois dans la procédure
migrer() { en_ligne -c '. ./connexion.sh
  mysql --defaults-extra-file="$OPTIONS" -t "$DB_NAME" < migration-validation-passager.sql'; }
controler() { en_ligne -c '. ./connexion.sh
  mysql --defaults-extra-file="$OPTIONS" -t "$DB_NAME" < checks.sql'; }
```

1. **Sauvegarder** : `en_ligne backup.sh`. Attendu : `Sauvegarde écrite : … (6 tables)`.
   Sans ce fichier, on s'arrête là.
2. **Migrer** : `migrer`. Attendu : le nombre d'anciens litiges fermés, et 0
   signalement en attente.
3. **Contrôler** : `controler`. Attendu : 0 partout dans les deux premiers
   tableaux, et `reste` à 0 dans le troisième.
4. **Déployer le code** : fusion sur `main`, attendre le statut **Live**, puis
   `/health` à 200.
5. **Relancer** `migrer`, puis `controler`. Un litige ouvert par l'ancien code
   entre les étapes 2 et 4 est fermé ici.
6. **Essayer** : `/employee` avec un compte employé, `/rides` avec un passager.
7. **Mails** : saisir les variables `MAIL_…` (section 2). Cette étape peut
   attendre, le site marche sans.

**Si la migration s'arrête au milieu**, lire l'erreur, corriger la cause et
relancer `migrer`. Un `ALTER TABLE` ne s'annule pas, mais le script reprend où il
en était.

**Retour arrière.** Avant l'étape 4, rien à faire : l'ancien code continue. Après,
revenir à l'ancien code n'est sûr que si personne n'a encore indiqué une arrivée
ni signalé un problème. Il ne connaît pas les réservations en attente de
validation, et ne les paierait jamais. Sinon, restaurer aussi la sauvegarde de
l'étape 1 : ce qui a été fait depuis est perdu.

Essayé en local sur TiDB v8.5.3 avec les `CHECK` activées : étapes 1 à 3 et 5
avec ces commandes, sans TLS. Fait en ligne le 22 décembre 2026.

## 11. Mettre à jour la base pour la validation des conducteurs

Un passager qui veut devenir conducteur envoie maintenant une demande, et un employé
l'accepte ou la refuse ([explications](technique/validation-conducteur.md)). Une case
obligatoire remplace le numéro de permis. Le script ajoute :

- une table vide, `driver_applications` ;
- une colonne vide dans `users`, `driver_commitment_at` : la date où un conducteur a
  coché la case. Elle reste vide pour les conducteurs déjà inscrits, qui n'ont pas vu
  cette case.

Aucun compte, crédit ou rôle ne change. Les conducteurs restent conducteurs.

`users.license_number` **reste en ligne**, avec ses valeurs, mais le nouveau code ne la
lit plus et ne l'écrit plus. La supprimer maintenant casserait l'ancien code. Elle sera
supprimée par une migration à part, la section 12.

**La base d'abord, le code ensuite.** L'ancien code ne connaît ni la table ni la
colonne et continue de marcher. L'inverse non : l'inscription, le profil d'un passager
et l'espace employé répondraient 500.

La section 10 doit déjà être faite. Prendre un moment sans visite. Définir
`en_ligne` et `sql` (section 8) avec `DB_NAME=ecoridepool_prod`, depuis un dépôt à
jour.

```bash
migrer() { en_ligne -c '. ./connexion.sh
  mysql --defaults-extra-file="$OPTIONS" -t "$DB_NAME" < migration-validation-conducteur.sql'; }
controler() { en_ligne -c '. ./connexion.sh
  mysql --defaults-extra-file="$OPTIONS" -t "$DB_NAME" < checks.sql'; }
```

1. **Vérifier le réglage** :
   `sql -e "SHOW GLOBAL VARIABLES LIKE 'tidb_enable_check_constraint'"`.
   Attendu : `ON`. Sinon, l'activer d'abord (section 9, étape 2) : une règle
   ignorée à la création de la table ne revient pas après.
2. **Noter les crédits** : `sql "$DB_NAME" -e "SELECT SUM(credits) FROM users"`.
3. **Sauvegarder** : `en_ligne backup.sh`. Attendu : `Sauvegarde écrite : … (6 tables)`.
   Sans ce fichier, on s'arrête là.
4. **Migrer** : `migrer`. Attendu : 3 règles `CHECK`, 1 colonne, 0 demande en attente,
   et la même somme de crédits qu'à l'étape 2. TiDB peut afficher les lignes dans un
   autre ordre.
5. **Contrôler** : `controler`. Attendu : 0 partout dans les deux premiers
   tableaux, et `reste` à 0 dans le troisième. Une ligne « pour information » peut
   compter des bonus versés avec l'ancienne règle : on ne les corrige pas.
6. **Déployer le code** : fusion sur `main`, attendre le statut **Live**, puis
   `/health` à 200.
7. **Essayer** : envoyer une demande depuis le profil d'un passager de test, la
   refuser depuis `/employee`, puis lire le motif dans le profil.

**Si la migration échoue**, lire l'erreur et relancer `migrer`. Chaque étape
regarde d'abord si elle est déjà faite : si le script s'est arrêté après la table, le
relancer ajoute seulement la colonne.

**Retour arrière.** Avant l'étape 6, rien à faire. Après, il suffit de redéployer
l'ancien code, sans toucher à la base : la table et la colonne restent, l'ancien
code ne les lit pas. Les conducteurs déjà acceptés gardent leur rôle et leur véhicule.
Ils n'ont pas de numéro de permis : l'admin de l'ancien code en demandera un s'il
modifie leur compte. Les demandes en attente ne se voient plus, et un passager peut de nouveau
devenir conducteur sans accord.

Essayé en local sur TiDB v8.5.3 avec les `CHECK` activées, sur une base remplie avec
l'ancien schéma : migration lancée trois fois, puis reprise après un arrêt au milieu,
ancien code avant et après. Fait
en ligne le 23 décembre 2026.

## 12. Mettre à jour la base pour le nettoyage

Une case à cocher remplace le numéro de permis depuis la section 11. La colonne
`users.license_number` ne sert donc plus : le script la retire
([explications](technique/nettoyage.md)).

**Les numéros de permis enregistrés sont effacés.** C'est voulu : ce sont des données
personnelles dont l'application n'a plus besoin. Aucun compte, rôle, trajet ou crédit
ne change.

**Le code d'abord, la base ensuite.** L'inverse de la section 11, parce qu'ici on
enlève. Le code en ligne depuis le 23 décembre 2026 et le nouveau marchent tous les deux
avec et sans la colonne : l'ordre ne casse rien. Mais supprimer une colonne ne s'annule
pas. On le fait donc en dernier, quand le nouveau code est en ligne et vérifié.

La section 11 doit déjà être faite. Prendre un moment sans visite. Définir
`en_ligne` et `sql` (section 8) avec `DB_NAME=ecoridepool_prod`, depuis un dépôt à
jour.

```bash
migrer() { en_ligne -c '. ./connexion.sh
  mysql --defaults-extra-file="$OPTIONS" -t "$DB_NAME" < migration-nettoyage.sql'; }
controler() { en_ligne -c '. ./connexion.sh
  mysql --defaults-extra-file="$OPTIONS" -t "$DB_NAME" < checks.sql'; }
```

1. **Déployer le code** : fusion sur `main`, attendre le statut **Live**, puis
   `/health` à 200 et une connexion.
2. **Noter les chiffres d'avant** :
   `sql "$DB_NAME" -e "SELECT COUNT(license_number) AS permis, COUNT(*) AS comptes, SUM(credits) AS credits FROM users"`.
3. **Sauvegarder** : `en_ligne backup.sh`. Attendu : `Sauvegarde écrite : … (7 tables)`.
   Sans ce fichier, on s'arrête là.
4. **Migrer** : `migrer`. Attendu : 0 colonne `license_number`, et les mêmes comptes et
   la même somme de crédits qu'à l'étape 2. TiDB peut afficher les lignes dans un autre
   ordre.
5. **Contrôler** : `controler`. Attendu : 0 partout dans les deux premiers tableaux, et
   `reste` à 0 dans le troisième.
6. **Essayer** : `/health`, une connexion, puis `/profile`.

**Si la migration échoue**, lire l'erreur et relancer `migrer`. Il n'y a qu'une étape,
et le script regarde d'abord si la colonne existe : le relancer est sans danger.

**Retour arrière.** Avant l'étape 4, redéployer l'ancien code suffit. Après :

- **Pour le code**, il n'y a rien à faire dans la base : la version du 23 décembre 2026
  marche sans la colonne. Une version plus ancienne, avec le numéro de permis, ne
  marcherait plus. Il faudrait d'abord recréer une colonne vide :
  `sql "$DB_NAME" -e "ALTER TABLE users ADD COLUMN license_number VARCHAR(255) NULL"`.
- **Pour les numéros**, seule la sauvegarde de l'étape 3 les a encore. La restaurer
  remplace toute la base : ce qui a été fait sur le site depuis est perdu.

La sauvegarde contient les numéros effacés. L'effacer aussi, une fois le site vérifié.

Essayé en local sur MySQL 8.0 et TiDB v8.5.3, sur une base remplie avec l'ancien schéma
et des numéros inventés : migration lancée deux fois, sauvegarde restaurée puis migration
relancée, ancien et nouveau code avec et sans la colonne. Fait en ligne le
28 décembre 2026 : mêmes comptes, mêmes crédits, contrôles à 0.

## 13. Charger les données de démonstration, puis avancer leurs dates

Deux opérations. La première se fait une fois, quand `database/seed-demo.sql` est sur
`main`. La seconde se refait avant chaque démonstration. Ce que contiennent les
données : [donnees-demo.md](technique/donnees-demo.md).

### Charger les données, une seule fois

**Tout ce qui est en ligne est remplacé**, y compris les comptes, trajets et crédits
créés par des visiteurs. Ils restent dans la sauvegarde et dans l'ancienne base.

Comme dans la section 9, je charge une nouvelle base à côté, puis je change `DB_NAME`.
Le site n'ouvre donc jamais une base où l'admin a le mot de passe public de `seed.sql`,
même un instant. Et le retour arrière tient en une variable.

Prendre un moment sans visite. Définir `en_ligne` et `sql` (section 8) avec
`DB_NAME=ecoridepool_prod`, depuis un dépôt à jour.

```bash
charger() { en_ligne -c '. ./connexion.sh
  for f in schema seed seed-demo; do
    mysql --defaults-extra-file="$OPTIONS" "$DB_NAME" < $f.sql || exit 1
  done'; }
controler() { en_ligne -c '. ./connexion.sh
  mysql --defaults-extra-file="$OPTIONS" -t "$DB_NAME" < checks.sql'; }
```

1. **Sauvegarder** : `en_ligne backup.sh`. Attendu : `Sauvegarde écrite : … (7 tables)`.
   Sauvegarder aussi MongoDB (section 8). Sans ces deux fichiers, on s'arrête là.
2. **Créer la base**. Les contraintes doivent être actives avant (section 9, étape 2) :

   ```bash
   sql -e "SHOW GLOBAL VARIABLES LIKE 'tidb_enable_check_constraint'"   # attendu : ON
   sql -e "CREATE DATABASE ecoridepool_demo"
   export DB_NAME=ecoridepool_demo
   ```
3. **Charger** : `charger`, puis compter les règles, 16 attendues :

   ```bash
   sql -e "SELECT COUNT(*) FROM information_schema.check_constraints
           WHERE constraint_schema = 'ecoridepool_demo'"
   ```
4. **Reprendre les mots de passe de l'équipe**, avant la bascule :

   ```bash
   sql -e "UPDATE ecoridepool_demo.users n
             JOIN ecoridepool_prod.users o ON o.email = n.email
              SET n.password = o.password
            WHERE n.role IN ('admin', 'employee');
           SELECT n.email, o.password IS NOT NULL AS repris
             FROM ecoridepool_demo.users n
             LEFT JOIN ecoridepool_prod.users o ON o.email = n.email AND o.password = n.password
            WHERE n.role IN ('admin', 'employee')"
   ```

   Attendu : `repris` à 1 pour les deux admins et pour `employee1` et `employee2`, à 0
   pour Hélène Masson. Son compte est nouveau et suspendu, et son mot de passe n'est
   connu de personne. **Avec un autre 0, on ne bascule pas** : ce compte garderait un
   mot de passe public.
5. **Contrôler** : `controler`. Attendu : 0 partout dans les deux premiers tableaux, puis
   134 / 15 / 119 / 1360 / 400 / 0 dans le troisième.
6. **Nettoyer les préférences MongoDB**. Elles sont rangées par numéro de compte. Les
   comptes 1 à 16 ne changent pas. À partir de 17, le numéro d'un inscrit en ligne va à
   un nouveau compte, qui afficherait ses préférences. Dans la console Atlas, collection
   `ecoridepool.user_preferences`, supprimer ce que trouve ce filtre :
   `{ "user_id": { "$gt": 16 } }`.
7. **Basculer** : dans Render, `DB_NAME` = `ecoridepool_demo`, puis **Save Changes**. Le
   redémarrage déconnecte tout le monde, donc aucune session ouverte ne tombe sur le
   compte d'un autre.
8. **Essayer** : `/health` à 200, un passager du README, puis les quatre comptes de
   l'équipe : ils acceptent leur mot de passe en ligne et **refusent** celui de la base
   locale. `/admin/users` affiche 45 comptes.

**Si le chargement échoue**, le site n'a rien vu : il utilise encore l'ancienne base.
Lire l'erreur, puis recommencer à l'étape 2 avec un autre nom de base.

**Retour arrière.** Remettre `DB_NAME` = `ecoridepool_prod` dans Render et restaurer les
préférences MongoDB (section 8). Ce qui a été fait sur le site depuis la bascule reste
dans la nouvelle base.

### Avancer les dates, avant une démonstration

Les données vieillissent dès le lendemain. Voici ce que montrent les deux graphiques de
l'admin, sur sept jours :

| Données chargées | Trajets publiés | Commissions |
|---|---|---|
| le jour même | 19, des barres partout | 26, un jour à 0 |
| la veille | 16, « auj. » à 0 | 24, « auj. » à 0 |
| trois jours avant | 11, trois barres vides à droite | 22, trois barres vides à droite |
| sept jours avant | 0 | 0 |

`database/decaler-dates.sql` ajoute le même nombre de jours à toutes les dates, pour que
le dernier trajet publié tombe aujourd'hui. Il calcule ce nombre seul. Il garde les
comptes créés en ligne, les mots de passe, les crédits et MongoDB.

**Le lancer le matin même.** La veille marche aussi, mais la barre « auj. » sera à 0. La
base compte en heure UTC : attendre 1 h du matin à Paris en hiver, 2 h en été.

`en_ligne` et `sql` comme plus haut, avec `DB_NAME=ecoridepool_demo`, et `controler`.

```bash
avancer() { en_ligne -c '. ./connexion.sh
  mysql --defaults-extra-file="$OPTIONS" -t "$DB_NAME" < decaler-dates.sql'; }
```

1. **Sauvegarder** : `en_ligne backup.sh`. Le script réécrit toutes les dates : sans ce
   fichier, on s'arrête là.
2. **Avancer** : `avancer`. Attendu : le nombre de jours ajoutés, un dernier trajet
   publié à la date du jour, plus de trajets à venir, et la même somme de crédits avant
   et après. Lancé deux fois le même jour, il répond « rien à avancer ».
3. **Contrôler** : `controler`. Attendu : 0 partout dans les deux premiers tableaux, et
   `reste` à 0 dans le troisième.
4. **Regarder** `/admin` et `/carpools`.

**Si un visiteur a publié un trajet**, le script compte à partir de ce trajet, plus
récent : il avance de moins de jours, et les graphiques sont moins remplis. L'admin ne
peut pas retirer un trajet : pour des graphiques pleins, il faut recharger les données.

**Si le script s'arrête au milieu**, rien n'est écrit : lire l'erreur et le relancer.

**Retour arrière** : `en_ligne restore.sh <fichier> --ecraser`.

C'est un outil de démonstration. Sur un vrai site, je n'y toucherais pas : il réécrit
l'historique.

Essayé en local sur MySQL 8.0 et TiDB v8.5.3, sans TLS : les étapes 1 à 5 du chargement
avec des mots de passe d'équipe différents et un compte ajouté, la bascule, puis les
dates avancées de 1, 3, 7, 10 et 45 jours, deux fois de suite, et sur une base où le site
avait déjà écrit. Pas encore fait en ligne.

## 14. Contraintes de l'hébergement et décisions prises

| Contrainte de Render (offre gratuite) | Décision |
|---|---|
| Un seul processus par service | Une image unique Apache + PHP (`php:8.2-apache`), sans nginx ni php-fpm séparés. |
| Ports 25, 465 et 587 bloqués en sortie | Mails envoyés par le port 2525, avec une attente de 3 s au plus par réponse. |
| Port imposé par la variable `PORT` | Apache lit `${PORT}` dans sa configuration ; aucun port 80 en dur. |
| Système de fichiers **éphémère** : tout fichier écrit est perdu au redéploiement ou au redémarrage | Aucun fichier téléversé sur disque. L'application n'a pas de flux d'upload : rien à désactiver. Les photos sont des assets versionnés dans `public/images/` (ou des initiales générées). |
| Même contrainte, pour les sessions | Sessions PHP en fichiers : un redémarrage déconnecte les utilisateurs, qui se reconnectent. Limite acceptée pour ce projet : aucune donnée n'est perdue, et des sessions en base ajouteraient une lecture et une écriture à chaque page. |
| Le service s'endort après une période sans visite ; le réveil prend environ une minute | Accepté pour un projet de démonstration. Prévenir le jury d'ouvrir l'URL une minute avant. |
| Pas de secrets dans l'image | Tout passe par les variables d'environnement (section 2). `.dockerignore` exclut les `.env`. |
| TiDB Cloud exige TLS | TLS actif par défaut, avec le bundle de certificats du système. `DB_SSL=0` réservé au MySQL local. |
| Une base peut être injoignable (Atlas gratuit en pause, réseau) | Connexions **paresseuses** aux deux bases avec délai borné à 3 s : une panne n'arrête que les pages qui ont besoin de la base concernée. `/health` signale la panne par un 503. |
| `/health` est public et sans authentification | Il ne renvoie que `ok` ou `error` par base : ni message d'exception, ni hôte, ni nom de base. |
| Toute erreur affichée en production est visible de tous | `APP_ENV=production` coupe l'affichage des traces ; elles restent dans les logs Render. |
| Le cluster Atlas gratuit se met en pause s'il reste inactif | Le ping MongoDB de `/health` est voulu : chaque appel (sonde Render tant que le service est éveillé, visite, vérification manuelle) est une activité qui empêche la mise en pause. |
