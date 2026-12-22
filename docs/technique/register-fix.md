# Fiche technique : tranche register-fix

Branche `feature/register-fix`. Objectif : un visiteur peut créer un compte puis
se connecter.

## 1. La panne

`GET /register` renvoyait **500**. Personne ne pouvait voir le formulaire
d'inscription, donc personne ne pouvait créer de compte.

Une fois la page réparée, une deuxième panne est apparue : le formulaire
envoyé par le navigateur recevait **400 « champs requis manquants »**.

## 2. Les causes

**Cause 1 : une fonction Twig qui n'existe plus.**
`register.twig` appelait `path_for('register')`. Cette fonction venait de
Slim 3. Le projet utilise Slim 4 avec Twig-View 3, qui fournit `url_for` à la
place. Twig vérifie chaque fonction quand il compile la vue : une fonction
inconnue arrête tout, d'où la 500.

`url_for('register')` cherche une route **nommée** `register`. La route
`POST /register` n'avait pas de nom : on lui en donne un avec `->setName('register')`
dans `app/routes.php`.

**Cause 2 : le script du formulaire n'était pas chargé.**
`UserController::register` lit le corps de la requête en **JSON**. C'est
`public/js/register.js` qui transforme le formulaire en JSON avant de l'envoyer.
Mais `register.twig` ne chargeait pas ce script. Le navigateur envoyait donc le
formulaire « à l'ancienne » (encodé en URL), le contrôleur ne trouvait aucun
champ, et répondait 400. On ajoute `<script src="/js/register.js">`, comme
`login.twig` le fait déjà pour `login.js`.

## 3. Le trajet d'une inscription

```mermaid
flowchart TD
  A["GET /register"] --> B["routes.php : rendu de register.twig"]
  B --> C["Twig : url_for('register') donne /register"]
  C --> D["Page affichée, register.js chargé"]
  D --> E["Le visiteur remplit et valide le formulaire"]
  E --> F["register.js : bloque l'envoi classique, construit un objet JSON"]
  F --> G["fetch POST /register, Content-Type: application/json"]
  G --> H["UserController::register : lit le JSON, vérifie les champs requis"]
  H --> I["password_hash (bcrypt), INSERT users avec 20 crédits"]
  I --> J{"Rôle driver ?"}
  J -->|"non"| K["201 JSON : utilisateur enregistré"]
  J -->|"oui"| L["INSERT vehicles, puis 201"]
  K --> M["register.js : message, puis redirection vers /login"]
  L --> M
  M --> N["POST /login en JSON (login.js), session PHP créée"]
```

Ce schéma est un **organigramme** pour comprendre le code ; ce n'est pas un
diagramme UML.

## 4. Comment on a vérifié

**Toutes les vues** : un petit script PHP, lancé dans le conteneur, compile
chaque fichier de `app/templates` avec le même environnement Twig que
l'application (celui de `Twig::create`, qui ajoute les fonctions de Twig-View :
`url_for`, `full_url_for`, `is_current_url`, `current_url`, `get_uri`,
`base_path`). Une fonction, un filtre ou un test inconnu fait échouer la
compilation. Résultat : avant la correction, seul `register.twig` échouait ;
après, les 20 vues compilent.

**Inscription et connexion** (image Docker du dépôt, MySQL et MongoDB en
conteneurs locaux, cookies gardés entre les requêtes) :

| Étape | Attendu | Obtenu |
|---|---|---|
| `GET /register` | 200, formulaire avec `action="/register"` et `register.js` | 200 |
| `GET /profile` sans session | redirection vers `/login` | 302 → `/login` |
| `POST /register` (JSON) | compte créé | 201 |
| `POST /login` (JSON) avec ce compte | connexion | 200 + session |
| `GET /profile` avec la session | page du profil | 200, email affiché |
| `POST /login` mauvais mot de passe | refus | 401 |

## 5. Le point de sécurité

- **La 500 ne fuyait rien** : en production (`APP_ENV=production`) Slim montre
  une page d'erreur générique ; le détail (« Unknown path_for function ») part
  seulement dans le journal du serveur.
- **Mot de passe dans la console** : `register.js` affichait tout le formulaire,
  mot de passe compris, dans la console du navigateur. Comme le script n'était
  pas chargé, la fuite dormait. Le charger sans corriger l'aurait activée : la
  ligne a été retirée **avant** de brancher le script (commit séparé).
- **Failles trouvées, pas corrigées ici** (voir `docs/veille.md`, 2026-12-21) :
  - message SQL brut renvoyé au visiteur quand l'email existe déjà (fuite
    d'informations et test d'existence d'un compte) ;
  - conducteur créé sans véhicule si les champs du véhicule manquent (pas de
    validation avant l'écriture, pas de transaction) ;
  - mot de passe de connexion écrit dans `error_log` et dans la console par
    `login.js`.
  Elles relèvent des tranches feature/validation, feature/model-layer et
  feature/securite-acces. Depuis, le compte, le véhicule et les 20 crédits
  s'écrivent en une seule transaction ([model-layer.md](model-layer.md)).
