# Fiche technique : tranche déploiement

Branche `feature/deploy`. La procédure pas à pas est dans
[`docs/deploiement.md`](../deploiement.md) ; cette fiche explique **comment ça
marche et pourquoi**.

## 1. Ce que fait le module

La tranche rend l'application déployable sur Render, gratuitement :

- un **`Dockerfile`** construit une image unique : Apache + PHP 8.2 avec les
  extensions `pdo_mysql` (MySQL) et `mongodb` ;
- Apache écoute sur le port donné par la variable **`PORT`** ;
- la connexion **MySQL devient paresseuse** (`app/Services/Database.php`),
  comme celle de MongoDB l'était déjà (`app/Services/PrefsService.php`) ;
- une route **`GET /health`** dit si les deux bases répondent ;
- **`APP_ENV`** décide si les erreurs détaillées s'affichent.

## 2. Trajet d'une requête de bout en bout

Exemple : Render appelle `GET /health`.

```mermaid
flowchart TD
  IN["Requête HTTP GET /health (sonde Render ou navigateur)"] --> AP["Apache écoute sur PORT, réécriture vers index.php"]
  AP --> BOOT["index.php : déclare database, db et prefs sans ouvrir de connexion"]
  BOOT --> ROUTE["Slim : routage vers HealthController"]
  ROUTE --> M1["database ping : SELECT 1, délai 3 s"]
  ROUTE --> M2["prefs ping : commande ping MongoDB, délai 3 s"]
  M1 --> DEC{"Les deux bases répondent ?"}
  M2 --> DEC
  DEC -->|"oui"| OK["200 JSON : status ok, mysql ok, mongodb ok"]
  DEC -->|"non"| KO["503 JSON : status degraded, mysql ok ou error, mongodb ok ou error"]
```

Ce schéma est un **organigramme** : il sert à comprendre le code. Il ne remplace
ni le diagramme de cas d'utilisation ni le diagramme de séquence UML (avec
lignes de vie) exigés pour le dossier.

1. **Render** envoie la requête au conteneur, sur le port `PORT` (10000).
2. **Apache** la reçoit. Le fichier `public/.htaccess` (`mod_rewrite`) renvoie
   toute URL qui n'est pas un fichier vers `public/index.php`.
3. **`public/index.php`** démarre :
   - lit `APP_ENV` et règle l'affichage des erreurs ;
   - crée le conteneur de services (PHP-DI) et y **déclare** `database`, `db`
     et `prefs`, sans ouvrir aucune connexion ;
   - crée l'application Slim, ajoute les middlewares, charge `app/routes.php`.
4. **Slim** trouve la route `/health` et appelle `HealthController`.
5. **`HealthController`** demande :
   - `database->ping()` : c'est **ici** que MySQL est contacté pour la première
     fois (`SELECT 1`, délai borné à 3 s) ;
   - `prefs->ping()` : c'est ici que MongoDB est contacté (commande `ping`,
     délai borné à 3 s).
6. Chaque `ping()` renvoie `true` ou `false`, **sans jamais lever d'exception** :
   l'erreur éventuelle part dans le journal du serveur (`error_log`).
7. Le contrôleur répond en JSON : `200` si les deux sont `ok`, `503` sinon,
   avec l'en-tête `Cache-Control: no-store`.

Pour une page normale (ex. `/carpools`), le trajet est le même jusqu'à l'étape 4 ;
ensuite le contrôleur demande `db` au conteneur, ce qui ouvre MySQL à ce
moment-là seulement.

## 3. La connexion paresseuse, comparée à PrefsService

**Avant :** `public/index.php` faisait `require app/db.php`, qui ouvrait la
connexion PDO **au démarrage de chaque requête**. Si MySQL ne répondait pas,
l'exception arrivait avant même le routage : toutes les pages tombaient en
erreur 500, y compris l'accueil, et `/health` n'aurait jamais pu répondre 503.

**Maintenant :** même idée que `PrefsService`, qui faisait déjà ça pour MongoDB
depuis le commit de juin (« harden DB layer… »).

| | `PrefsService` (MongoDB) | `Database` (MySQL) |
|---|---|---|
| Ce que fait le constructeur | mémorise l'URI, rien d'autre | rien du tout |
| Quand la connexion s'ouvre | au premier `getPreferences` / `savePreferences` / `ping` | au premier `pdo()` (donc au premier `get('db')`) ou `ping()` |
| Délai maximum | 3 s (`serverSelectionTimeoutMS`, `connectTimeoutMS`) | 3 s (`PDO::ATTR_TIMEOUT`) |
| Si la base ne répond pas | renvoie `null` / `false`, la page affiche « indisponible » | `pdo()` lève une exception : seule la page qui a besoin de MySQL échoue |
| `ping()` pour `/health` | `true` / `false`, erreur au journal | `true` / `false`, erreur au journal |

Une image simple : avant, l'application téléphonait à MySQL dès qu'on poussait
la porte, même pour demander l'heure. Maintenant, elle ne téléphone que si
quelqu'un a vraiment besoin d'une réponse de MySQL.

Pourquoi `pdo()` lève encore une exception au lieu de renvoyer `null` comme
PrefsService : les contrôleurs actuels ne savent pas travailler sans MySQL.
Renvoyer `null` les ferait planter plus loin, avec un message moins clair.
Sortir la logique des contrôleurs est le travail de la tranche
`feature/model-layer`.

Les contrôleurs n'ont pas changé : ils demandent toujours `db` et reçoivent
un `PDO`. Seul le moment de la connexion a bougé.

## 4. Décisions et justification

| Décision | Pourquoi |
|---|---|
| Image `php:8.2-apache` (Debian) plutôt qu'alpine + php-fpm + nginx | Render gratuit fait tourner un seul processus. La variante Debian contient déjà les outils de compilation : `pecl install mongodb` y réussit, alors qu'il échouait sur alpine. |
| Composer tourne dans la même image que l'exécution | Composer vérifie que `ext-mongodb` est présente ; dans l'image `composer:2` seule, elle manquait et l'installation échouait. |
| Extension `mongodb` épinglée en 1.21.16 | La bibliothèque `mongodb/mongodb` 1.21 exige `ext-mongodb ^1.21` ; la branche 2.x serait refusée. |
| `libssl-dev` installé avant la compilation | Sans lui, l'extension se compile sans TLS et ne peut pas joindre Atlas. |
| Apache sur `${PORT}` | Render choisit le port. Un port 80 en dur ferait échouer le déploiement. |
| `DB_PORT` lu dans l'environnement | TiDB Cloud écoute sur 4000, un MySQL classique sur 3306. |
| `/health` contacte **les deux** bases, y compris MongoDB | Ce n'est pas seulement un contrôle : chaque ping est une activité qui empêche le cluster Atlas gratuit de se mettre en pause. C'est voulu. |
| 503 (et pas 500) quand une base manque | 503 veut dire « service momentanément indisponible » : c'est la bonne information pour Render et pour un humain. 500 voudrait dire « bug dans le code ». |
| `APP_ENV` absent = production | Un oubli de variable ne doit pas exposer de traces. Il faut écrire `development` exprès pour voir les détails. |
| Sessions en fichiers, conservées pour l'instant | Elles sont perdues à chaque redémarrage (disque éphémère). Limite acceptée : les utilisateurs se reconnectent, aucune donnée n'est perdue. |
| Pas d'upload de fichiers | Le disque de Render est effacé à chaque redéploiement. L'application n'en avait pas : rien à désactiver. Photos = assets versionnés. |

## 5. Point de sécurité

- **`/health` est public et sans authentification.** Il ne renvoie que `ok` ou
  `error` par base. Jamais de message d'exception, d'hôte, de port ni de nom de
  base : ces informations aideraient un attaquant à viser les bases.
  Le même défaut existait dans `UserController`, qui renvoyait `$e->getMessage()`
  au client. C'est corrigé : le détail ne va plus que dans les logs.
- **Affichage des erreurs.** Avant, `display_errors=1` et
  `displayErrorDetails=true` montraient à n'importe quel visiteur les traces PHP
  et les messages PDO bruts. Avec `APP_ENV=production`, Slim affiche une page
  d'erreur générique ; le détail reste dans les logs Render.
- **Secrets.** Aucun secret dans l'image ni dans le dépôt : `.dockerignore`
  exclut les `.env`, toutes les valeurs passent par les variables de Render.
- **TLS vers les deux bases** conservé, comme en local : les échanges sont
  chiffrés. Limite connue, héritée de juin et non modifiée ici : la
  vérification du certificat serveur est désactivée côté MySQL
  (`MYSQL_ATTR_SSL_VERIFY_SERVER_CERT=false`) et côté MongoDB
  (`tlsInsecure`). Le chiffrement protège contre l'écoute, pas contre un faux
  serveur. À traiter dans la tranche sécurité.

## 6. Questions de contrôle

1. Si MySQL tombe, que renvoie `/` ? Et `/carpools` ? Et `/health` ? Pourquoi ?
2. À quel moment exact la connexion MySQL s'ouvre-t-elle pendant `/health` ?
3. Pourquoi `HealthController` reçoit-il le conteneur et pas directement `db` ?
4. Que se passe-t-il si on oublie `APP_ENV` sur Render ?
