# Fiche technique : environnement Docker de développement

Fichiers : `compose.yaml`, `.env.example`, `docker/mysql/10-commission.sql`,
section « Local Setup » du `README.md`. Le `Dockerfile` est celui de la
production, décrit dans [`deploiement.md`](deploiement.md).

## 1. Ce que fait l'environnement

Un clone neuf du dépôt démarre l'application et ses deux bases avec deux
commandes, sans installer PHP, MySQL ni MongoDB sur la machine :

```bash
cp .env.example .env
docker compose up
```

`compose.yaml` lance trois services :

| Service | Image | Rôle |
|---|---|---|
| `app` | construite depuis le `Dockerfile` racine (Apache + PHP 8.2) | l'application, sur http://localhost:8080 |
| `mysql` | `mysql:8.0` | utilisateurs, trajets, réservations, avis |
| `mongo` | `mongo:7.0` | préférences des utilisateurs |

Les données des deux bases sont gardées dans des volumes (`db_data`,
`mongo_data`) : elles survivent à un arrêt et à un redémarrage.

L'ancien dossier `docker/` (nginx + php-fpm sur alpine) a été supprimé. Il ne
démarrait pas : chemins résolus en `docker/docker/php`, dossier `ngnix` mal
orthographié, et l'extension `mongodb` ne compilait pas sur alpine.

## 2. Du clone à une réservation

```mermaid
flowchart TD
  DEV["Développeur : git clone, cp .env.example .env, puis docker compose up"] --> COMPOSE["compose.yaml à la racine du dépôt : trois services"]
  OLD["Ancien dossier docker/ : nginx + php-fpm sur alpine, chemins faux, dossier ngnix mal orthographié"] -.->|"supprimé"| COMPOSE
  COMPOSE --> MY["mysql : MySQL 8.0"]
  COMPOSE --> APP["app : construite depuis le Dockerfile racine, la même image que Render (Apache + PHP 8.2)"]
  COMPOSE --> MO["mongo : MongoDB 7.0"]
  MY --> DUMPS["Premier démarrage seulement : dumps de data/data2/22253/ (users, vehicles, carpools, ride_requests, ride_reviews)"]
  DUMPS --> COM["docker/mysql/10-commission.sql : ajoute la colonne commission et la remplit pour les réservations du dump"]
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
   fichiers montés dans `/docker-entrypoint-initdb.d/` : les cinq dumps
   (`01` à `05`), puis `10-commission.sql`. Au démarrage suivant, le volume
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
| Base remplie au premier démarrage par les dumps de `data/data2/22253/` | C'est le seul jeu complet du dépôt (les dumps de `data/` n'ont que trois tables). Sans données, impossible de tester une recherche ou une réservation. |
| Ajouts dans un script séparé, `10-commission.sql`, sans toucher aux dumps | On voit tout de suite ce qui a été ajouté et pourquoi ; le script se retire quand le schéma complet de la base le remplace. |
| Healthcheck sur MySQL, et `app` qui l'attend | Les premières requêtes ne partent pas vers une base qui n'accepte pas encore les connexions. |
| `APP_ENV=development` et `DB_SSL=0` en local seulement | Les traces d'erreur aident à développer ; le MySQL local ne chiffre pas ses connexions. En ligne, `APP_ENV` vaut `production` et TLS est actif vers TiDB Cloud. |

### La colonne `commission`

La réservation (`CarpoolController::joinCarpool`) écrit dans
`ride_requests.commission` la part de la plateforme : 2 crédits par place. Le
tableau de bord admin en fait la somme (`SUM(commission)`) et calcule le gain
du conducteur (`SUM(passenger_count * 5) - SUM(commission)`). Les dumps
n'avaient pas cette colonne : sur une base reconstruite depuis le dépôt, chaque
réservation renvoyait une erreur 500 (`Unknown column 'commission'`).

```sql
ALTER TABLE ride_requests ADD COLUMN commission INT UNSIGNED NOT NULL DEFAULT 0;
UPDATE ride_requests SET commission = passenger_count * 2
 WHERE status IN ('accepted', 'completed', 'disputed');
```

| Choix | Pourquoi |
|---|---|
| `INT UNSIGNED` | Le code compte en crédits entiers, jamais négatifs. Un `DECIMAL` ferait croire à des centimes qui n'existent pas. |
| `NOT NULL DEFAULT 0` | Une ligne sans commission vaut 0, jamais NULL : les sommes et la soustraction du tableau de bord restent justes, et un INSERT qui ne fournit pas la colonne ne plante pas. |
| Rattrapage des réservations du dump | Sans lui, une réservation terminée aurait 0 de commission, et l'admin afficherait un gain conducteur de 5 crédits au lieu de 3. La règle appliquée est celle de la réservation : 2 crédits par place. |
| Une demande `pending` garde 0 | Elle n'a jamais été débitée. |

## 4. Comment on a vérifié

Sur un volume MySQL neuf (`docker compose down -v`, puis `docker compose up`) :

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
  fictives et n'est pas exposée sur Internet (seul le port 8080 de `app` est
  publié, pas ceux de MySQL ni de MongoDB). En ligne, les identifiants
  viennent des variables d'environnement de Render.
- **Rien de local n'entre dans l'image.** `.dockerignore` exclut les `.env`,
  `data/` et `docker/` : les dumps et les réglages locaux sont montés au
  démarrage, jamais copiés dans l'image qui part en production.

## 6. Ce qui reste, hors de cette tranche

- Les dumps de `data/data2/22253/` sont provisoires. Quand le schéma complet de
  la base les remplacera, le montage d'initialisation de `compose.yaml` et le
  README changeront en même temps, sinon un clone neuf démarrerait sur une
  base vide.
- MongoDB démarre vide : les préférences sont « non renseignées » jusqu'à ce
  que l'utilisateur les saisisse.
- La règle « 2 crédits par place » est écrite à la fois dans le code et dans
  `10-commission.sql`. Elle passera dans une classe de service avec la couche
  modèle.
