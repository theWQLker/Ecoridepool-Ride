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
| `PORT` | non | `10000` | Fournie par Render. Ne pas la saisir à la main |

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
(jamais dans la réponse HTTP, voir section 8).

## 5. Créer le service sur Render (une seule fois)

1. Se connecter sur <https://dashboard.render.com>.
2. **New** › **Web Service**.
3. Choisir **Git Provider** › GitHub, autoriser Render à lire le dépôt
   `theWQLker/Ecoridepool-Ride`, le sélectionner.
4. Remplir le formulaire :
   - **Name** : `ecoridepool` (devient `https://ecoridepool.onrender.com`,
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

### MySQL (TiDB Cloud)

Prérequis : client MySQL 8 (`mysqldump`, `mysql`). Les commandes utilisent
les variables de la section 2 : les définir d'abord dans le terminal
(`export DB_HOST=...`), sans les écrire dans un fichier du dépôt. Le chemin
`--ssl-ca` est celui de Debian/Ubuntu ; l'adapter sur un autre système.

Sauvegarde :

```bash
mysqldump -h "$DB_HOST" -P 4000 -u "$DB_USER" -p \
  --ssl-mode=VERIFY_IDENTITY --ssl-ca=/etc/ssl/certs/ca-certificates.crt --single-transaction --no-tablespaces \
  "$DB_NAME" > ecoride-mysql-AAAA-MM-JJ.sql
```

Restauration (écrase les tables présentes dans le fichier) :

```bash
mysql -h "$DB_HOST" -P 4000 -u "$DB_USER" -p \
  --ssl-mode=VERIFY_IDENTITY --ssl-ca=/etc/ssl/certs/ca-certificates.crt "$DB_NAME" < ecoride-mysql-AAAA-MM-JJ.sql
```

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

## 9. Contraintes de l'hébergement et décisions prises

| Contrainte de Render (offre gratuite) | Décision |
|---|---|
| Un seul processus par service | Une image unique Apache + PHP (`php:8.2-apache`), sans nginx ni php-fpm séparés. |
| Port imposé par la variable `PORT` | Apache lit `${PORT}` dans sa configuration ; aucun port 80 en dur. |
| Système de fichiers **éphémère** : tout fichier écrit est perdu au redéploiement ou au redémarrage | Aucun fichier téléversé sur disque. L'application n'a pas de flux d'upload : rien à désactiver. Les photos sont des assets versionnés dans `public/images/` (ou des initiales générées). |
| Même contrainte, pour les sessions | Sessions PHP en fichiers sur cette tranche : un redémarrage déconnecte les utilisateurs. Accepté temporairement ; le passage des sessions en base est prévu dans la tranche sécurité. |
| Le service s'endort après une période sans visite ; le réveil prend environ une minute | Accepté pour un projet de démonstration. Prévenir le jury d'ouvrir l'URL une minute avant. |
| Pas de secrets dans l'image | Tout passe par les variables d'environnement (section 2). `.dockerignore` exclut les `.env`. |
| TiDB Cloud exige TLS | TLS actif par défaut, avec le bundle de certificats du système. `DB_SSL=0` réservé au MySQL local. |
| Une base peut être injoignable (Atlas gratuit en pause, réseau) | Connexions **paresseuses** aux deux bases avec délai borné à 3 s : une panne n'arrête que les pages qui ont besoin de la base concernée. `/health` signale la panne par un 503. |
| `/health` est public et sans authentification | Il ne renvoie que `ok` ou `error` par base : ni message d'exception, ni hôte, ni nom de base. |
| Toute erreur affichée en production est visible de tous | `APP_ENV=production` coupe l'affichage des traces ; elles restent dans les logs Render. |
| Le cluster Atlas gratuit se met en pause s'il reste inactif | Le ping MongoDB de `/health` est voulu : chaque appel (sonde Render tant que le service est éveillé, visite, vérification manuelle) est une activité qui empêche la mise en pause. |
