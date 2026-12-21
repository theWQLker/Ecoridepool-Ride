# Journal de veille sécurité — EcoRide

Une entrée par vulnérabilité étudiée. La plus récente en haut.

Règle : toute feature touchant l'authentification, les sessions, les formulaires,
l'upload ou les requêtes base de données ajoute au moins une entrée **avant le merge**.

Modèle à copier :

```markdown
## AAAA-MM-JJ — Titre court de la vulnérabilité

- **Date** : AAAA-MM-JJ
- **Source** : <lien CVE / OWASP / ANSSI / article>
- **Impact EcoRide** : fichier ou route concernée, ou « non concerné » + pourquoi
- **Correction** : ce qui a été changé (commit / fichier), ou ce qui reste à faire
```

---

## 2026-12-21 — Inscription : message SQL brut renvoyé au visiteur

- **Date** : 2026-12-21
- **Source** : CWE-209 (Generation of Error Message Containing Sensitive
  Information) — https://cwe.mitre.org/data/definitions/209.html ; OWASP WSTG
  « Testing for Account Enumeration » —
  https://owasp.org/www-project-web-security-testing-guide/latest/4-Web_Application_Security_Testing/03-Identity_Management_Testing/04-Testing_for_Account_Enumeration_and_Guessable_User_Account
- **Impact EcoRide** : `UserController::register` renvoie `$e->getMessage()` dans
  la réponse JSON quand MySQL refuse l'insertion. Vérifié en local : un deuxième
  `POST /register` avec le même email reçoit
  `SQLSTATE[23000] … Duplicate entry '<email>' for key 'users.email'`. Le visiteur
  apprend le nom de la table et de l'index, et peut tester si un email a déjà un
  compte. La page d'erreur 500 générale, elle, ne montre rien en production
  (`APP_ENV=production`).
- **Correction** (à faire, tranche feature/validation) : renvoyer un message
  générique (la ligne existe déjà en commentaire dans le contrôleur), garder le
  détail dans `error_log`, et décider quoi répondre pour un email déjà pris sans
  révéler qu'il existe.

## 2026-12-21 — Inscription conducteur : compte créé à moitié

- **Date** : 2026-12-21
- **Source** : CWE-662 (Improper Synchronization) — https://cwe.mitre.org/data/definitions/662.html ;
  documentation PHP PDO, transactions — https://www.php.net/manual/fr/pdo.transactions.php
- **Impact EcoRide** : `UserController::register` insère l'utilisateur **avant** de
  vérifier les champs du véhicule. Vérifié en local : un `POST /register` avec
  `role=driver` sans véhicule répond 400, mais la ligne `users` (rôle driver) est
  déjà écrite, sans véhicule. Le même email ne peut plus s'inscrire (doublon), et un
  conducteur sans véhicule existe en base.
- **Correction** (à faire, tranches feature/validation et feature/model-layer) :
  valider tous les champs avant toute écriture, et faire les deux insertions dans
  une transaction PDO (`beginTransaction` / `commit` / `rollBack`).

## 2026-12-21 — Mot de passe en clair dans les journaux

- **Date** : 2026-12-21
- **Source** : CWE-532 (Insertion of Sensitive Information into Log File) —
  https://cwe.mitre.org/data/definitions/532.html ; OWASP Logging Cheat Sheet —
  https://cheatsheetseries.owasp.org/cheatsheets/Logging_Cheat_Sheet.html
- **Impact EcoRide** :
  - `public/js/register.js` affichait tout le formulaire, mot de passe compris,
    dans la console du navigateur. Le script n'était pas chargé par la vue
    (c'est une des causes de la panne d'inscription) ; le rebrancher sans
    retirer ce journal aurait activé la fuite.
  - `UserController::login` écrit le corps de la requête dans `error_log`, donc
    chaque mot de passe de connexion arrive en clair dans les journaux du serveur
    (vérifié dans la sortie du conteneur local). `public/js/login.js` l'affiche
    aussi dans la console.
- **Correction** :
  - appliquée (feature/register-fix) : suppression du `console.log` du formulaire
    dans `register.js`, avant de charger le script dans `register.twig` ;
  - à faire (feature/securite-acces) : `UserController::login` et `login.js`.

## 2026-12-21 — Email des utilisateurs transmis à un service d'avatars tiers

- **Date** : 2026-12-21
- **Source** : RGPD art. 5.1 b et c (limitation des finalités, minimisation des
  données) et art. 44 (transferts hors UE) —
  https://www.cnil.fr/fr/reglement-europeen-protection-donnees ;
  CNIL, « Minimiser la collecte de données » (guide RGPD du développeur) —
  https://www.cnil.fr/fr/developpeur
- **Impact EcoRide** : `app/templates/profile.twig` affichait l'avatar avec
  `<img src="https://i.pravatar.cc/100?u={{ user.email }}">`. À chaque affichage
  de `/profile`, le navigateur envoyait à `i.pravatar.cc` l'adresse email réelle,
  en clair dans l'URL, avec l'adresse IP du visiteur et la page d'origine. Aucun
  contrat, aucune information de l'utilisateur, aucune base légale : un transfert
  de donnée personnelle à un tiers, peut-être hors UE, pour une simple image.
- **Correction** (appliquée, branche `feature/avatars`) : l'image distante est
  remplacée par une pastille qui affiche la première lettre du nom, calculée par
  Twig côté serveur (`first` puis `upper`). Plus aucun appel sortant pour
  l'avatar. Vérifié sur une page `/profile` rendue en local : aucune URL de
  service d'avatar, aucun email dans un attribut `src` ou `href`.
  Reste à traiter ailleurs : la page charge encore `cdn.tailwindcss.com`
  (et `admin.twig` charge `cdn.jsdelivr.net`), qui reçoivent l'IP et la page
  d'origine, mais pas d'email.

---

### 2026-12-21 — Reprise de l'incident secrets : première purge incomplète

Source: revue de sécurité des deux dépôts publics.
Constat: la purge du 20/12 portait sur docker/.env et hash.php, et sa vérification cherchait ces chaînes précises. Elle ne couvrait donc pas l'URI Atlas, mot de passe inclus, codée en dur dans app/db.php et présente dans quatre commits accessibles depuis origin/main. Un second dépôt public, Travixosys/Ecoride, contenait encore l'intégralité de docker/.env.
Impact EcoRide: identifiants de base de données exposés publiquement malgré la purge annoncée.
Correction: rotation des identifiants concernés, passage des deux dépôts en privé jusqu'à la fermeture des failles ouvertes.
Enseignement: une purge d'historique ne vaut que par l'exhaustivité de sa vérification. La rotation est le seul contrôle qui couvre ce qu'on n'a pas trouvé, et l'inventaire des dépôts distants fait partie du périmètre.

## 2026-12-20 — Garde pre-commit anti-secret

- **Date** : 2026-12-20
- **Source** : OWASP Secrets Management Cheat Sheet —
  https://cheatsheetseries.owasp.org/cheatsheets/Secrets_Management_Cheat_Sheet.html ;
  documentation Git `githooks` — https://git-scm.com/docs/githooks
- **Impact EcoRide** : suite de l'entrée « Secrets commités » ci-dessous. Chronologie :
  1. *Secret exposé détecté* : `docker/.env` (variables `DB_PASS` et `JWT_SECRET`)
     et `hash.php` suivis par Git dans un dépôt public.
  2. *Rotation effectuée* : nouvelles valeurs générées avec `openssl rand`, anciennes
     considérées compromises.
  3. *Purge de l'historique* : `git filter-repo --invert-paths`, force-push des branches.
  4. *Garde mise en place* (cette entrée) : sans garde, la même erreur peut revenir au
     prochain `git add -A`.
- **Correction** (appliquée) :
  - `.gitignore` : `**/.env` et `**/.env.*` ignorés à toute profondeur, sauf
    `**/.env.example`.
  - Hooks Git **locaux**, installés dans `.git/hooks` et jamais versionnés (ils ne
    partent pas sur GitHub) : `pre-commit` refuse un fichier indexé `.env` ou
    `.env.*` (hors `.env.example`), ou une ligne ajoutée qui affecte une valeur non
    vide à `DB_PASS`, `JWT_SECRET`, `PASSWORD`, `SECRET` ou `API_KEY` ; les gabarits
    (vide, `change-me`, `<placeholder>`, `${VAR}`) passent. Il refuse aussi un commit
    direct sur `main` ou `dev`. `commit-msg` impose `type(scope): description`.
  - Les scripts sont conservés hors du dépôt et réinstallés après chaque clone.
  - Testé : commit d'un `.env` forcé (`git add -f`), d'un `.env.local`, d'une
    constante `API_KEY` en dur → refusés ; `.env.example` avec gabarits → accepté.
  - Limite connue : un hook local se contourne par `git commit --no-verify` et ne
    s'applique qu'aux clones où il a été installé. Un scan côté serveur (GitHub secret
    scanning / push protection) reste à activer en complément.

## 2026-12-20 — Secrets commités dans le dépôt Git

- **Date** : 2026-12-20
- **Source** : OWASP Top 10 2021 A02 (Cryptographic Failures) et CWE-798
  (Use of Hard-coded Credentials) — https://cwe.mitre.org/data/definitions/798.html ;
  documentation GitHub « Removing sensitive data from a repository » —
  https://docs.github.com/en/authentication/keeping-your-account-and-data-secure/removing-sensitive-data-from-a-repository
- **Impact EcoRide** : `docker/.env` (`DB_PASS`, `JWT_SECRET`) était suivi par Git
  depuis le commit « Docker supported », et `hash.php` contenait un mot de passe en
  clair. Le dépôt est **public** : ces valeurs ont été lisibles par n'importe qui.
  Cause : le `.gitignore` ne couvrait que `/.env` à la racine, pas `docker/.env`.
- **Correction** (appliquée) :
  - *Détection* : audit statique du dépôt, puis `git log --all -S"<valeur>"` pour
    lister chaque commit contenant chaque secret.
  - *Rotation* (le vrai correctif) : nouveaux `DB_PASS` et `JWT_SECRET` générés avec
    `openssl rand`, stockés seulement dans `docker/.env`, hors Git. Les anciennes
    valeurs sont considérées comme compromises et ne sont plus utilisées nulle part.
    Réécrire l'historique ne suffit pas : clones, forks et copies locales gardent
    l'ancien historique, et GitHub garde un temps les commits réécrits accessibles
    par leur SHA.
  - *Nettoyage* : `git filter-repo --invert-paths` sur `docker/.env` et `hash.php`,
    puis force-push de `main`, `dev` et `feature/user-model`.
  - *Prévention* : `.gitignore` passé à `**/.env` (tout `.env`, à toute profondeur),
    `docker/.env.example` commité avec des valeurs factices pour documenter les
    variables attendues, suppression de `hash.php`.

## 2026-12-20 — Panneau `/employee` sans contrôle de rôle

- **Date** : 2026-12-20
- **Source** : OWASP Top 10 2021 A01 (Broken Access Control) —
  https://owasp.org/Top10/A01_2021-Broken_Access_Control/
- **Impact EcoRide** : le groupe de routes `/employee` (`app/routes.php`) n'a aucun
  middleware, et `app/Controllers/EmployeeController.php` ne vérifie ni la session ni
  le rôle. N'importe quel visiteur peut lister les litiges, les résoudre, approuver,
  rejeter ou supprimer des avis. `/admin` et `/driver` sont à vérifier de la même façon.
- **Correction** (prévue) : un middleware Slim `RoleMiddleware` qui lit le rôle en
  session et renvoie 403 (ou redirige vers `/login`) si le rôle n'est pas `employee`
  ou `admin`, ajouté au groupe avec `->add(...)`. Même principe pour `/admin` et
  `/driver`. Test : requête curl sans session → 403 attendu.

## 2026-12-20 — Protection CSRF désactivée

- **Date** : 2026-12-20
- **Source** : OWASP Cross-Site Request Forgery Prevention Cheat Sheet —
  https://cheatsheetseries.owasp.org/cheatsheets/Cross-Site_Request_Forgery_Prevention_Cheat_Sheet.html
- **Impact EcoRide** : `slim/csrf` est installé mais le `Guard` est commenté dans
  `public/index.php` (lignes 84-88). Tous les formulaires POST/PUT/DELETE
  (réservation, avis, actions admin et employé) acceptent une requête forgée
  depuis un autre site, avec la session de la victime.
- **Correction** (prévue) : réactiver le `Guard` dans `public/index.php`, injecter
  les jetons (`csrf_name` / `csrf_value`) dans chaque formulaire Twig et dans les
  appels `fetch` du dossier `public/js/`. Test : un POST sans jeton doit renvoyer 400.

---

## 2026-09-09 — Mise en place du journal

- **Date** : 2026-09-09
- **Source** : https://owasp.org/Top10/
- **Impact EcoRide** : aucun (entrée d'amorçage). Le projet expose de
  l'authentification (`firebase/php-jwt`), des formulaires protégés CSRF
  (`slim/csrf`) et deux bases (MySQL + MongoDB) : ce sont les trois surfaces à
  suivre en priorité.
- **Correction** : création de `docs/veille.md` et de sa règle de mise à jour.
  Prochaine entrée à rédiger : injection SQL sur les requêtes de
  recherche de trajets.
