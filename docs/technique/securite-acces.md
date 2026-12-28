# Fiche technique : tranche securite-acces

Branche `feature/securite-acces`. Objectif : plus rien d'atteignable par une
requête anonyme ou d'un rôle non autorisé sur l'instance en ligne, et plus
aucun mot de passe ni détail d'erreur qui fuit.

La tranche contient aussi les **comptes de démonstration** : le jeu d'essai
reste public (c'est un livrable), seuls les mots de passe admin et employé de
l'instance en ligne ne le sont pas.

## 1. Ce qui était ouvert

Constats relevés en lisant le code V1, puis **revérifiés** dans le code et par
`curl` avant toute correction.

| Faille | Atteignable comment | Vérifié |
|---|---|---|
| `/employee` et `/employee/dispute/{id}` affichent les noms des passagers et conducteurs | `curl` sans session | vrai |
| `POST /employee/resolve/{id}` passe n'importe quel trajet en `resolved` | `curl` sans session | vrai |
| `POST`/`DELETE /employee/reviews/delete/{id}` supprime un avis | `curl` sans session | vrai |
| `POST /driver/carpools/{id}/start` démarre le trajet d'un autre | `curl` sans session | vrai |
| `POST /driver/carpools` : un passager connecté crée un trajet | requête directe | vrai |
| `completeCarpool` ne vérifie pas le propriétaire | — | **faux** : sa requête filtre déjà sur `driver_id` |
| `PUT /complete-ride/{id}` sans contrôle | `curl` | vrai, et **déclarée deux fois** : dans `/driver` et hors de tout groupe |
| Rôle copié en session, jamais relu | compte suspendu pendant sa session | vrai |
| `display_errors` remis à 1 dans `UserController::login` | chaque connexion | vrai |
| Mot de passe journalisé (`error_log`), renvoyé (`received_data`), affiché (`login.js`) | chaque connexion | vrai |
| Message PDO brut dans la 500 de connexion | panne MySQL | vrai, trouvé en relisant |
| Guard CSRF commentée | page piégée sur un autre site | vrai |
| Cookie sans `HttpOnly`, `Secure`, `SameSite` ; pas de `session_regenerate_id` ; `GET /logout` | navigateur | vrai |
| `Server: Apache/2.4.72 (Debian)`, `X-Powered-By: PHP/8.2.37` | n'importe quelle réponse | vrai |
| **Comptes admin en ligne avec le mot de passe publié** dans `seed_users.php` | connexion | **vrai, vérifié dans TiDB** |

## 2. Le trajet d'une requête protégée

```mermaid
flowchart TD
  REQ["POST /driver/carpools/12/start"] --> SESS["index.php : cookie HttpOnly, SameSite, Secure ; session_start"]
  SESS --> CSRF{"Guard CSRF : jeton valide ? (champ caché ou en-têtes du fetch)"}
  CSRF -->|non| R400["400"]
  CSRF -->|"oui, ou GET"| MW1{"RoleMiddleware : utilisateur en session ?"}
  MW1 -->|non| R302["302 /login"]
  MW1 -->|oui| MW2["SELECT role, suspended FROM users WHERE id = ?"]
  MW2 --> MW3{"Compte absent ou suspendu ?"}
  MW3 -->|oui| KILL["Session détruite, 302 /login"]
  MW3 -->|non| MW4{"Rôle dans la liste du groupe ? (in_array strict)"}
  MW4 -->|non| R403["403"]
  MW4 -->|oui| CTRL["CarpoolController::startCarpool"]
  CTRL --> OWN{"driver_id du trajet = id de la session ?"}
  OWN -->|non| R403b["403"]
  OWN -->|oui| DB["UPDATE carpools : in progress"]
  DB --> OK["302 /driver/dashboard"]
```

Ce schéma est un **organigramme** pour comprendre le code ; ce n'est pas un
diagramme UML.

## 3. Les décisions et leur justification

**Un middleware par groupe, plutôt qu'un `if` dans chaque méthode.**
`app/Middleware/RoleMiddleware.php` est posé sur `/driver`, `/employee` et
`/admin` (`app/routes.php`). Une route ajoutée plus tard dans un groupe est
protégée sans qu'on y pense. `/admin` avait des `if` dans chaque méthode : ils
marchaient, mais dépendaient de la mémoire du développeur.

**Chaque rôle a exactement les droits de la spécification.** `/driver` :
conducteur. `/employee` : **employé seulement**. `/admin` : admin. L'admin
n'entre pas dans `/employee` : la spécification lui donne la création de
comptes employés, la suspension et les statistiques, pas la modération ni les
litiges. Le middleware reçoit quand même une **liste** : un groupe pourra en
accepter plusieurs sans changer le mécanisme.

**Le rôle est relu en base à chaque requête protégée.** La session est une
photo prise à la connexion. `SELECT role, suspended FROM users WHERE id = ?` :
une lecture sur la clé primaire, coût négligeable ici. Un compte suspendu ou
rétrogradé perd ses droits à la requête suivante, sans attendre sa
déconnexion. Seulement les deux colonnes utiles, jamais le hash du mot de
passe ; requête préparée.

**De vraies requêtes préparées** (ajouté le 2026-12-28). Par défaut, PDO échappe les valeurs
et envoie un seul texte SQL. Avec `PDO::ATTR_EMULATE_PREPARES => false`
(`app/Services/Database.php`), la base reçoit le SQL avec ses `?`, puis les valeurs. Le coût :
un aller-retour de plus par requête, 1 à 2 ms par page sur mon poste, davantage si la base
est loin du site.

**Comparaison stricte.** `in_array($role, $liste, true)` : le `true` compare
le type et la valeur, comme `===`. Sans lui, PHP convertit avant de comparer.

**Le propriétaire est vérifié en PHP, pas dans l'`UPDATE`.** `startCarpool` a
déjà lu le trajet : on compare `driver_id` à l'id de session, ramenés tous deux
en entier : la comparaison stricte ne dépend pas du type reçu. Ainsi on distingue « trajet
inexistant » (404) et « pas le tien » (403). Le propriétaire d'un trajet ne
change jamais, donc rien ne peut bouger entre la lecture et l'écriture.
L'**update conditionnel** (`WHERE id = ? AND status = …` puis `rowCount()`)
reste la bonne réponse pour le **statut**, qui lui peut changer entre deux
requêtes : c'est `feature/cycle-de-vie-trajet`.

**Fermé par défaut pendant le développement.** Avant que les règles soient
écrites, les trois fonctions renvoyaient « refusé ». Un oubli refuse, il
n'ouvre pas.

**Supprimer plutôt que protéger les routes inutiles.** Cinq routes vers
`completeRide` et `cancelRide` sont retirées. Preuve qu'elles étaient
inutilisées :

1. `grep` des chemins `complete-ride` et `cancel-ride` dans `app/templates` et
   `public/js` : seul `carpool.twig` les cite ;
2. `grep` des noms de vues passés à `render(` dans `app/` : aucun contrôleur
   n'affiche `carpool.twig` ;
3. aucun `fetch` des scripts de `public/js` ne les appelle.

Trois de ces routes étaient **hors de tout groupe** : le middleware de
`/driver` ne les aurait pas couvertes. Et `completeRide` lit la table `rides`,
absente des dumps. Une route supprimée ne peut plus être attaquée. Conséquence :
plus aucune route n'atteint la table `rides` ; ce qui la lit encore (`Ride`,
trois méthodes de `Carpool`, `DriverController`, `RideController::acceptRide`)
est du code mort, retiré depuis ([nettoyage.md](nettoyage.md)).

**CSRF : un jeton par session, ajouté à chaque `fetch` au même endroit.**
La Guard de `slim/csrf` refuse (400) tout `POST`, `PUT`, `DELETE`, `PATCH` sans
jeton valide. Mode persistant : un seul jeton par session, sinon deux `fetch`
d'une même page s'invalideraient. Les 13 formulaires des pages rendues incluent
`partials/csrf.twig`. `layout.twig` publie le jeton en `<meta>` et enveloppe
`window.fetch` : tout `fetch` non-GET vers notre domaine reçoit les en-têtes
`csrf_name` et `csrf_value`. Un script oublié recevrait 400, et le jeton ne part
jamais vers un autre site.

**Ordre des middlewares.** Slim exécute en premier le **dernier** ajouté. La
Guard est ajoutée avant le parseur de corps pour s'exécuter après lui : elle
trouve le jeton dans un corps déjà décodé.

**Erreur commise et corrigée.** La Guard recevait d'abord `$_SESSION` entier
comme stockage. Elle y prenait le dernier élément comme jeton ; après une
connexion, c'était le tableau `user`, et la déconnexion plantait (500). Avec
un stockage `null`, ses jetons vivent à part, dans `$_SESSION['csrf']`.

**Session.** `session_set_cookie_params` **avant** `session_start` :
`HttpOnly` (un script ne lit pas le cookie), `SameSite=Lax` (pas de cookie sur
un POST venu d'un autre site), `Secure` derrière HTTPS (Render termine le TLS et
le signale par `X-Forwarded-Proto`). Mode strict. `session_regenerate_id(true)`
à la connexion contre la fixation de session. Déconnexion en POST seulement,
cookie effacé avec ses attributs d'origine, `localStorage` vidé.

**Fuites de la connexion.** `index.php` est seul juge de `display_errors`
(selon `APP_ENV`). Le corps de la requête n'est plus journalisé ; la 400 ne
renvoie plus les données reçues ; la 500 ne renvoie plus le message PDO.

**En-têtes.** Dans le Dockerfile : `expose_php = Off`, `ServerTokens Prod`,
`ServerSignature Off`.

**Comptes de démonstration.** `seed_users.php` passe dans `scripts/` et se
connecte par `App\Services\Database` (mêmes variables `DB_*` que
l'application). Vérification en lecture seule dans TiDB (`password_verify`
contre les hashes) : les deux admins répondaient au mot de passe publié ; leur
mot de passe a été changé, hors du dépôt. Le README publie passager et
conducteur ; employé et admin sont donnés au jury dans le dossier projet.
Le mot de passe d'`employee1`, que personne ne connaissait, a été remplacé de
la même façon.

**Certificat des bases.** Le TLS chiffrait, mais ne vérifiait pas le
certificat : `PDO::MYSQL_ATTR_SSL_VERIFY_SERVER_CERT` était à `false` côté MySQL,
`tlsInsecure` à `true` côté Mongo. Chiffrer sans vérifier, c'est parler en
secret à quelqu'un dont on ne connaît pas l'identité : un serveur intercalé
aurait reçu les identifiants des bases. Les deux vérifications sont activées,
contre le bundle CA du système (présent dans l'image Docker). Sans CA lisible,
la connexion échoue : fermé par défaut. Les deux preuves se complètent : le
certificat auto-signé montre que la vérification refuse un serveur inconnu,
TiDB et Atlas montrent qu'elle accepte les vrais (section 4).

**`innerHTML`.** Les deux seuls usages (`driver-history.js`, `ride-history.js`)
inséraient des données du serveur sans échappement. Aucun gabarit ne chargeait
ces scripts : ils sont supprimés plutôt que corrigés. Le reste de l'affichage
passe par Twig, dont l'échappement automatique est actif (aucun `|raw`).

**Commentaires.** Chaque commentaire clé de la tranche garde son texte
français et reçoit un résumé anglais (CP4, CP7).

## 4. Comment on a vérifié

Image du Dockerfile racine, MySQL jetable chargé avec `data/data2/22253/`
(plus la colonne `ride_requests.commission`, dans cette base seulement).
Scripts rejouables : un pour l'anonyme, un avec des comptes connectés.

**Anonyme** (avec un jeton CSRF valide, pour tester le middleware et non la
Guard) :

| Requête | Attendu | Obtenu |
|---|---|---|
| 14 routes de `/driver`, `/employee`, `/admin` (GET, POST, PUT, DELETE) | 302 `/login` | 302 |
| `PUT /complete-ride/1`, `PUT /driver/complete-ride/1` | route absente | 404 |

**Comptes connectés** :

| Qui | Action | Attendu | Obtenu |
|---|---|---|---|
| passager | `/driver`, création de trajet, `/employee`, `/admin` | 403 | 403 |
| driver2 | démarrer le trajet de driver3 | 403 | 403 |
| driver3 | démarrer son trajet | 302, statut `in progress` | 302, `in progress` |
| employé | `/employee` ; `/admin` | 200 ; 403 | 200 ; 403 |
| admin | `/admin` ; `/employee` | 200 ; 403 | 200 ; 403 |
| driver4 | suspendu en base pendant sa session | 302 `/login`, session détruite | 302, puis `/profile` → 302 |

**CSRF, fuites, session, en-têtes** :

| Vérification | Obtenu |
|---|---|
| `POST /login`, `/register`, `/review/submit` sans jeton ; jeton faux | 400 |
| 400 de connexion incomplète | `{"error":"Missing email or password"}` seulement |
| mot de passe témoin envoyé à `/login`, cherché dans les journaux du conteneur | 0 occurrence |
| `GET /rides` anonyme | aucun avertissement PHP affiché |
| cookie derrière HTTPS | `secure; HttpOnly; SameSite=Lax` |
| identifiant de session avant et après connexion | différent |
| MySQL au certificat auto-signé, `DB_SSL=1` : ancien code | connexion acceptée |
| même serveur : nouveau code | `[2002] Cannot connect to MySQL using SSL` |
| nouveau code contre TiDB Cloud (`SELECT 1`, lecture seule, 22/12) | connexion acceptée, certificat vérifié |
| nouveau code contre MongoDB Atlas (`ping`, lecture seule, 22/12) | connexion acceptée, certificat vérifié |
| `innerHTML` dans `public/` et `app/templates/` | 0 occurrence |
| `GET /logout` ; `POST /logout` avec jeton | 405 ; 200 |
| en-têtes | `Server: Apache`, plus de `X-Powered-By` |

## 5. Le point de sécurité

Le contrôle d'accès cassé est la première catégorie de l'OWASP Top 10 (A01).
La leçon de la tranche : **une route sans bouton reste atteignable**.
L'interface ne protège rien ; seul le serveur décide, à chaque requête, avec
l'état actuel de la base. Trois questions, trois endroits :

- **Qui es-tu ?** la session, relue en base (middleware) ;
- **As-tu ce rôle ?** la liste du groupe (middleware) ;
- **Est-ce à toi ?** le propriétaire (contrôleur).

La quatrième, **depuis quel état ?**, est une autre tranche.

## 6. Ce qui reste, hors de cette tranche

- Liens du menu vers `/ride-history` et `/driver/ride-history` : aucune route,
  donc 404 : retirés depuis.
- Transitions de statut (`resolve` seulement depuis `disputed`, démarrage
  seulement depuis `upcoming`, double paiement) : `feature/cycle-de-vie-trajet`.
- Messages SQL bruts des autres contrôleurs, faux avis (`target_id` du
  formulaire), énumération de comptes à la connexion : corrigés depuis, voir
  [securite-comptes.md](securite-comptes.md).
- Code mort (`rides`, `carpool.twig`, `ride-history.twig`,
  `driver-carpools.twig`) : retiré depuis, voir [nettoyage.md](nettoyage.md).
- Chart.js et Tailwind chargés depuis un CDN : retirés depuis, voir
  [ui-refonte-interne.md](ui-refonte-interne.md).
- Comptes hors jeu d'essai dans TiDB (8 lignes) et `employee2` absent :
  `feature/bdd-schema` (« la base ne contient que le jeu d'essai »).
