# Fiche technique : environnement Docker de développement

Fichiers : `compose.yaml`, `.env.example`, dossier
[`database/`](bdd-schema.md), section « Local Setup » du `README.md`. Le `Dockerfile` est celui de la
production, décrit dans [`deploiement.md`](deploiement.md).

## 1. Ce que fait l'environnement

Un clone neuf du dépôt démarre l'application et ses deux bases avec deux
commandes, sans installer PHP, MySQL ni MongoDB sur la machine :

```bash
cp .env.example .env
docker compose up
```

`compose.yaml` lance quatre services :

| Service | Image | Rôle |
|---|---|---|
| `app` | construite depuis le `Dockerfile` racine (Apache + PHP 8.2) | l'application, sur http://localhost:8080 |
| `mysql` | `mysql:8.0` | utilisateurs, trajets, réservations, avis |
| `mongo` | `mongo:7.0` | préférences des utilisateurs |
| `mailpit` | `axllent/mailpit:v1.35` | garde les mails sans les envoyer, lisibles sur http://localhost:8025 |

Les données des deux bases sont gardées dans des volumes (`db_data`,
`mongo_data`) : elles survivent à un arrêt et à un redémarrage.

L'ancien dossier `docker/` (nginx + php-fpm sur alpine) a été supprimé. Il ne
démarrait pas : chemins résolus en `docker/docker/php`, dossier `ngnix` mal
orthographié, et l'extension `mongodb` ne compilait pas sur alpine.

## 2. Du clone à une réservation

```mermaid
flowchart TD
  DEV["Développeur : git clone, cp .env.example .env, puis docker compose up"] --> COMPOSE["compose.yaml à la racine du dépôt : quatre services"]
  OLD["Ancien dossier docker/ : nginx + php-fpm sur alpine, chemins faux, dossier ngnix mal orthographié"] -.->|"supprimé"| COMPOSE
  COMPOSE --> MY["mysql : MySQL 8.0"]
  COMPOSE --> APP["app : construite depuis le Dockerfile racine, la même image que Render (Apache + PHP 8.2)"]
  COMPOSE --> MO["mongo : MongoDB 7.0"]
  COMPOSE --> MAIL["mailpit : garde les mails, http://localhost:8025"]
  MY --> DUMPS["Premier démarrage seulement : database/schema.sql, les sept tables et leurs contraintes"]
  DUMPS --> COM["database/seed.sql et seed-demo.sql : données de test et de démonstration, dates calculées depuis ce jour-là"]
  COM --> VOL1["Volume db_data : la base survit aux redémarrages"]
  MO --> VOL2["Volume mongo_data : préférences vides au départ, l'application le tolère"]
  APP --> CFG["Variables : APP_ENV=development, DB_HOST=mysql, DB_PORT=3306, DB_SSL=0, MONGO_URI=mongodb://mongo:27017"]
  APP --> MNT["Montages de app/ et public/ : une modification du code se voit sans reconstruire, vendor/ reste celui de l'image"]
  CFG --> HTTP["http://localhost:8080 (port 10000 du conteneur)"]
  MNT --> HTTP
  HTTP --> H["GET /health : 200, mysql ok, mongodb ok"]
  HTTP --> R["Connexion, recherche d'un trajet, réservation d'une place"]
  R --> OUT["Écriture MySQL : ligne ride_requests avec sa commission, places occupées et crédits mis à jour"]
  classDef rouge fill:#ff6b6b,stroke:#c92a2a,color:#fff
  class OLD rouge
```

Ce schéma est un **organigramme** pour comprendre l'environnement ; ce n'est
pas un diagramme UML.

1. **`cp .env.example .env`** crée le fichier de réglages locaux (nom de la
   base, utilisateur, mot de passe). `.env` est ignoré par git.
2. **`docker compose up`** lit `compose.yaml` et `.env`, construit l'image
   `app` si elle n'existe pas, puis démarre `mysql` et `mongo`.
3. **MySQL**, si son volume `db_data` est vide, exécute dans l'ordre les
   fichiers montés dans `/docker-entrypoint-initdb.d/` : `schema.sql`
   `seed.sql` puis `seed-demo.sql` (préfixes `01` à `03`). Au démarrage suivant, le volume
   n'est plus vide : rien n'est rejoué, les données sont conservées.
4. **`app`** attend que le healthcheck de MySQL réponde (`mysqladmin ping`),
   puis démarre Apache. Ses variables d'environnement pointent vers les
   services `mysql` et `mongo` par leur nom.
5. **Le navigateur** ouvre http://localhost:8080. Docker redirige vers le port
   10000 du conteneur, celui qu'Apache écoute (le même que sur Render).
6. **`GET /health`** interroge les deux bases et répond 200 si elles sont
   prêtes.
7. **Une réservation** suit le trajet normal de l'application : connexion
   (le jeton CSRF part en en-têtes, ajouté par `layout.twig` à chaque `fetch`),
   page d'un trajet, `POST /carpools/{id}/join` (le jeton part dans les champs
   cachés du formulaire). Le contrôleur écrit dans `ride_requests`, met à jour
   les places du trajet et débite les crédits du passager.

Pour repartir d'une base neuve : `docker compose down -v` (le `-v` supprime les
volumes), puis `docker compose up`.

## 3. Les décisions et leur justification

| Décision | Pourquoi |
|---|---|
| Le service `app` utilise le `Dockerfile` de la production | Développement et production tournent sur la même image : rien n'est découvert au déploiement qui n'était pas déjà visible en local. L'ancienne image alpine ne compilait pas `mongodb`, alors que l'image Debian de Render le fait. |
| Apache avec PHP intégré, pas nginx + php-fpm | Parité avec la production : un seul conteneur, un seul processus à surveiller (Apache), là où nginx + php-fpm en demandent deux qui doivent se parler. Le trafic d'une application de démonstration ne justifie pas cette complexité. |
| `compose.yaml` à la racine | `docker compose up` marche directement depuis la racine d'un clone, sans option ni chemin à connaître. |
| Montage de `app/` et `public/` seulement | Le code modifié se voit tout de suite. Monter tout le dépôt cacherait le `vendor/` installé dans l'image, et un clone neuf, qui n'a pas de `vendor/`, planterait. Après un changement de `composer.json` : `docker compose build`. |
| Base créée au premier démarrage par `database/schema.sql`, `seed.sql` puis `seed-demo.sql` | Sans données, impossible de tester une recherche ou une réservation. Ils ont remplacé les exports de 2025 et le script `10-commission.sql`, qui complétait leur colonne manquante : voir [`bdd-schema.md`](bdd-schema.md). |
| Service `db-tools`, lancé seulement à la demande | Sauvegarder et restaurer sans installer de client MySQL, avec la même version que la base. |
| Healthcheck sur MySQL, et `app` qui l'attend | Les premières requêtes ne partent pas vers une base qui n'accepte pas encore les connexions. |
| `APP_ENV=development` et `DB_SSL=0` en local seulement | Les traces d'erreur aident à développer ; le MySQL local ne chiffre pas ses connexions. En ligne, `APP_ENV` vaut `production` et TLS est actif vers TiDB Cloud. |

### La colonne `commission`

La réservation y écrit la part de la plateforme : 2 crédits par place. Les
exports de 2025 n'avaient pas cette colonne, et chaque réservation renvoyait une
erreur 500 sur une base neuve. Un script l'ajoutait après coup. Elle fait
maintenant partie de `schema.sql` : entier non signé, jamais NULL, 0 par défaut,
pour que les sommes du tableau de bord restent justes.

## 4. Comment on a vérifié

Essais faits avec les exports de 2025, sur un volume MySQL neuf. Ceux du schéma
actuel sont dans [`bdd-schema.md`](bdd-schema.md), section 8.

| Vérification | Attendu | Obtenu |
|---|---|---|
| `GET /health` | 200, deux bases `ok` | `{"status":"ok","mysql":"ok","mongodb":"ok"}` |
| `SHOW COLUMNS FROM ride_requests LIKE 'commission'` | entier non signé, non nul, défaut 0 | `int unsigned`, `NO`, `0` |
| Réservations du dump | 2 crédits par place, 0 pour `pending` | 1 place → 2, 2 places → 4, `pending` → 0 |
| Réservation de 2 places par un passager connecté | 200, sans erreur | 200 ; ligne `accepted`, commission 4 |
| Effets de la réservation | places et crédits mis à jour | places occupées 1 → 3, crédits 20 → 10 |
| Journal de l'application | aucune erreur SQL | aucune `Unknown column` |

## 5. Le point de sécurité

- **Aucun secret versionné.** `compose.yaml` lit `DB_NAME`, `DB_USER` et
  `DB_PASS` dans `.env`, ignoré par git. Seul `.env.example` est versionné,
  avec des valeurs locales de modèle. Le hook pre-commit installé sur mon poste
  refuse toute ligne qui donne une valeur à `PASSWORD`, `DB_PASS`, `SECRET`… ;
  `change-me` est le gabarit qu'il tolère, et il sert tel quel de mot de passe
  du MySQL local.
- **Ces valeurs ne servent qu'en local.** La base locale contient des données
  fictives et n'est pas exposée sur Internet (seuls les ports de `app` et de
  `mailpit` sont publiés, pas ceux de MySQL ni de MongoDB). En ligne, les identifiants
  viennent des variables d'environnement de Render.
- **Rien de local n'entre dans l'image.** `.dockerignore` exclut les `.env`,
  `database/` et `backups/` : les scripts SQL sont montés au
  démarrage, jamais copiés dans l'image qui part en production.

## 6. Ce qui reste, hors de cette tranche

- MongoDB démarre vide : les préférences sont « non renseignées » jusqu'à ce
  que l'utilisateur les saisisse.
- La règle « 2 crédits par place » est maintenant dans une seule classe,
  `CreditRules` : voir [model-layer.md](model-layer.md). `database/checks.sql`
  la vérifie.
