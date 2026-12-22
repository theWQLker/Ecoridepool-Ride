# Fiche technique : tranche fonctions-cassees

Branche `feature/fonctions-cassees`. Objectif : plus aucun bouton visible qui
renvoie une 500 ou ne fait rien, et une suspension qui marche vraiment :
l'admin peut suspendre, et le compte suspendu ne peut plus rien faire.

Exigences visées (`docs/exigences.md`) : 12, espace employé, et 13, espace
administrateur (comptes employés, suspension).

## 1. Constats revérifiés

Chaque constat a été relu dans le code, puis reproduit sur l'environnement
Docker local **avant** toute correction.

| Constat | Vérifié avant correction | Résultat |
|---|---|---|
| Bouton « Suspend » de `/admin` : `suspendUser` n'existe pas | `POST /admin/user/8/suspend` avec jeton | **vrai**, 500 |
| `DELETE /admin/delete-ride/{id}` : `deleteRide` n'existe pas | `curl` avec jeton | **vrai**, 500. Mais **aucun bouton** ni script ne l'appelle : pas un bouton visible |
| `/maps/route` : `getRouteData` n'existe pas | `curl` | **vrai**, 500, aucun lien n'y mène |
| Aucun écran ne crée de compte employé | lecture de `admin.twig`, `routes.php` | **vrai** |
| Promotion en conducteur dans `admin.js` plante (permis `null`) | navigateur | **vrai, et plus large** : voir ci-dessous |
| Menu : `/ride-history`, `/driver/ride-history` | `curl` connecté | **vrai**, 404 ; `/driver/requests` et `/support` aussi |
| Message flash du profil jamais affiché | `POST /profile` puis lecture de la page | **vrai**, rien dans `profile.twig` |
| Suspension relue seulement sur `/driver`, `/employee`, `/admin` | passager suspendu en base pendant sa session | **vrai** : il a réservé (crédits 25 → 20, une réservation de plus), noté un trajet et modifié ses préférences |
| `GET /rides` sans contrôle de connexion | `curl` sans session | **vrai** : 200, deux avertissements PHP, liste vide |
| `login.js` copie l'utilisateur dans `localStorage` | navigateur | **vrai** : `{"id":7,"name":"User One","email":…,"role":"user"}` |

**Le bug de promotion était double.** Chaque compte apparaît deux fois dans la
page : une carte (mobile) et une ligne de tableau (ordinateur). `admin.js`
cherchait le rôle avec `document.querySelector`, qui renvoie le **premier**
élément trouvé : la carte mobile, cachée sur ordinateur. Sur ordinateur, choisir
« Driver » envoyait donc `role: "user"`, et la page affichait « User updated
successfully ». Sur mobile, le champ permis n'existait pas pour un passager, et
le script plantait (`Cannot set properties of null`). Dans les deux cas, le
message de succès s'affichait même quand le serveur refusait.

**Trouvé en vérifiant.** Le sélecteur de rôle n'avait pas d'option
« Employee » : la ligne d'un employé affichait « User », et un clic sur « Save »
l'aurait rétrogradé en passager.

## 2. Le trajet d'une requête d'un compte suspendu

```mermaid
flowchart TD
  ADM["Admin : POST /admin/user/8/suspend (suspended = 1)"] --> SUS["UPDATE users SET suspended = 1 WHERE id = 8"]
  REQ["Passager 8, session encore ouverte : POST /carpools/8/join"] --> CSRF{"Guard CSRF : jeton valide ?"}
  CSRF -->|non| R400["400"]
  CSRF -->|oui| MW1{"RoleMiddleware::compteActif : session ?"}
  MW1 -->|non| R302["302 /login"]
  MW1 -->|oui| MW2["SELECT role, suspended FROM users WHERE id = ?"]
  MW2 --> MW3{"Compte absent ou suspendu ?"}
  MW3 -->|oui| KILL["Session détruite, 302 /login : rien n'est écrit"]
  MW3 -->|non| MW4{"Liste de rôles ? (null pour ce groupe)"}
  MW4 -->|"null : tout rôle"| CTRL["CarpoolController::joinCarpool"]
  SUS -.-> MW2
```

Ce schéma est un organigramme pour comprendre le code, pas un diagramme UML.

## 3. Les décisions et leur justification

**Un seul middleware pour le rôle et pour « compte actif ».**
`RoleMiddleware` relisait déjà `role` et `suspended`. Il accepte maintenant une
liste de rôles `null`, qui veut dire « tout rôle, pourvu que le compte soit
actif », avec un constructeur nommé `RoleMiddleware::compteActif($container)`
pour que `routes.php` se lise sans deviner ce que signifie `null`. Deux classes
qui relisent la suspension pourraient un jour diverger ; une seule ne le peut
pas.

**Un groupe sans préfixe.** `$app->group('', …)` réunit `/profile` (GET et
POST), `/rides`, `/carpools/{id}/join`, `/review/{id}`, `/review/submit` et
`/dispute/{id}`. Les URL ne changent pas, et une route ajoutée dans ce groupe
est protégée sans y penser. Les pages publiques (`/`, `/carpools`,
`/carpools/{id}`, `/login`, `/register`) restent hors du groupe : un visiteur
doit pouvoir chercher un trajet.

**Conséquence assumée.** Un visiteur qui clique « réserver » sans session est
maintenant renvoyé vers `/login` (le middleware), et non plus vers `/register`
(le contrôleur). La page de connexion propose l'inscription.

**La suspension envoie l'état voulu, pas « inverser ».** Le formulaire porte un
champ caché `suspended` à 1 ou 0. Un double clic ou un onglet resté ouvert
donnent le même résultat, au lieu d'annuler la suspension. L'admin ne peut pas
suspendre un admin : le bouton est masqué, et le serveur répond 403 si la
requête arrive quand même. Un seul compte admin volé ne peut donc pas
verrouiller les autres.

**Le rôle d'un compte employé est fixé par le serveur.** `POST /admin/employees`
n'a pas de champ rôle : `createEmployee` écrit toujours `employee`, même si on
ajoute `role=admin` à la requête (testé). Le mot de passe est haché en bcrypt,
l'insertion passe par `User::createUser`, déjà utilisé par l'inscription. Un
email déjà pris donne un message clair, sans le détail SQL.

**Supprimer les routes sans méthode plutôt que les écrire.** `delete-ride` et
`/maps/route` n'avaient ni méthode, ni bouton, ni lien. Le sujet ne donne pas à
l'admin la suppression de trajets, ni le tracé d'itinéraire. Écrire ces
méthodes, c'était ajouter du code qu'aucune exigence ne demande. Même règle que
pour `complete-ride` dans la tranche securite-acces.

**`admin.js` lit les champs du bloc cliqué.** `this.closest("[data-user-row]")`
remonte du bouton à sa carte ou à sa ligne, puis y cherche le rôle et le permis.
Le champ permis est toujours présent, désactivé hors conducteur, pour qu'on
puisse le remplir au moment de la promotion. La réponse du serveur est lue :
une erreur s'affiche comme une erreur.

**Liens du menu : réparés vers les pages qui existent.** L'historique existe
déjà : `/rides` pour le passager, `/driver/dashboard` pour le conducteur (les
mêmes adresses que « My Trips » en bas d'écran). `/driver/requests` (ancien
modèle de demandes) et `/support` (aucune page) sont retirés.

**Messages flash lus une seule fois.** Le contrôleur lit le message en session,
le retire, puis le passe à la vue (`flash` du profil, `flash_admin` du tableau
de bord). Rechargée, la page ne le montre plus.

**`localStorage` n'est plus rempli.** Aucun script ne relisait cette copie.
La session côté serveur est la seule source ; le vidage à la déconnexion reste,
pour effacer les copies faites avant cette tranche.

## 4. Comment on a vérifié

Environnement Docker du dépôt (`docker compose -p fc up`, volume neuf),
`curl` avec un fichier de cookies par compte et le jeton CSRF lu dans la page,
navigateur piloté pour `admin.js` et `localStorage`.

| Point | Avant | Après |
|---|---|---|
| `POST /admin/user/8/suspend` | 500 | 302 `/admin`, `suspended` = 1, message « Compte suspendu. » ; renvoyé deux fois : reste 1 ; `suspended=0` : 0 |
| suspendre un admin ; id inconnu ; passager qui appelle la route | — | 403 ; 404 ; 403 |
| `DELETE /admin/delete-ride/1` | 500 | 404 (route absente) |
| `GET /maps/route` | 500 | 404 (route absente) |
| `POST /admin/employees` | route absente | 302, compte `employee`, hash `$2y$`, connexion puis `/employee` 200 |
| même email ; email invalide ; `role=admin` ajouté ; passager | — | refus affiché ; refus affiché ; compte créé en `employee` ; 403 |
| promotion user1 en conducteur, ordinateur | `role: "user"` envoyé, faux succès, rien en base | sans permis : refus du serveur affiché ; avec `DRV2001` : `driver` en base |
| même chose sur mobile (driver4) | erreur JS | 0 erreur, enregistré |
| ligne d'un employé dans `/admin` | « User » présélectionné | « Employee » présélectionné |
| liens du menu (passager, conducteur) | `/ride-history`, `/driver/ride-history` 404 | tous les liens 200 |
| `POST /profile` puis `GET /profile` | aucun message | « Preferences saved successfully. », absent au rechargement |
| `localStorage.getItem('user')` après connexion | l'utilisateur | `null` |
| `GET /rides`, `GET /profile` sans session | 200 avec avertissements ; 302 | 302 `/login` |

**Suspension, session ouverte** (jeton CSRF pris avant la suspension, comme une
page déjà affichée) :

| Action du compte suspendu | Avant | Après | Base |
|---|---|---|---|
| réserver une place (`/carpools/8/join`) | 200, réservation créée, 5 crédits débités | 302 `/login` | crédits, réservations et places inchangés |
| modifier ses préférences (`POST /profile`) | 302 `/profile`, préférence écrite | 302 `/login` | aucun document MongoDB créé |
| noter un trajet (`/review/submit`) | 302, avis inséré | 302 `/login` | 0 avis |
| ouvrir le formulaire d'avis, le profil | 200 | 302 `/login` | — |
| se reconnecter | — | 403 (refus existant de `login`) | — |

Après réactivation, le même compte se connecte et `/rides` répond 200.

## 5. Le point de sécurité

Une suspension qui ne s'applique qu'à certaines pages n'est pas une
suspension. Le défaut venait d'un contrôle posé par espace (`/driver`,
`/employee`, `/admin`) alors que les actions d'un passager vivaient hors de ces
espaces. La correction ne copie pas le contrôle : elle l'étend, avec la même
lecture en base à chaque requête. La règle à retenir : **toute route qui agit
au nom d'un compte vérifie que ce compte existe et est actif, maintenant, en
base**, pas au moment de la connexion.

Second point : une route sans méthode n'est pas inoffensive. Elle répond 500,
et une 500 en développement affiche une trace. La retirer est plus sûr que de
la laisser en attente.

## 6. Ce qui reste, hors de cette tranche

- `updateUser` ne valide pas le rôle reçu, et la promotion en conducteur ne
  demande pas de véhicule : `feature/validation`.
- Le refus de connexion d'un compte suspendu (403) répond avant la
  vérification du mot de passe, ce qui révèle qu'un compte existe :
  `feature/validation`.
- Un compte employé reçoit 20 crédits (valeur de `User::createUser`) et peut
  réserver : à trancher avec les règles métier (`feature/model-layer`).
- `AdminController::deleteUser` écrit `canceled` dans `ride_requests`, hors de
  son `ENUM` ; aucun bouton ne l'appelle : `feature/cycle-de-vie-trajet` ou
  `feature/nettoyage`.
- Les `if` de rôle dans chaque méthode d'`AdminController` sont redondants avec
  le middleware ; le renvoi vers `/register` dans `joinCarpool` n'est plus
  atteint ; `driver-carpools.twig` (jamais affiché) pointe encore vers
  `/driver/ride-history` : `feature/nettoyage`.
- Page d'administration en anglais avec les nouveaux textes en français, et
  messages par `alert()` : `feature/ui-refonte`.
- Transitions de statut des trajets : `feature/cycle-de-vie-trajet`.
