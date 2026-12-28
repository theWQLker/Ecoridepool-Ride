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

## 2026-12-28 — Injection SQL : des requêtes préparées par la base, plus par PDO

- **Date** : 2026-12-28
- **Source** : OWASP, SQL Injection Prevention Cheat Sheet —
  https://cheatsheetseries.owasp.org/cheatsheets/SQL_Injection_Prevention_Cheat_Sheet.html ;
  manuel PHP, pilote MySQL de PDO — https://www.php.net/manual/en/ref.pdo-mysql.php
- **Impact EcoRide** : pas une faille trouvée. Les valeurs étaient déjà liées avec `?`, et
  `Lyon' OR 1=1 --` restait du texte. Mais le manuel PHP dit que PDO émule les requêtes
  préparées par défaut avec MySQL : il échappait les valeurs et envoyait un seul texte. Mes
  documents disaient « envoyées à part » : c'était inexact.
- **Correction** (branche `fix/requetes-preparees`) : `PDO::ATTR_EMULATE_PREPARES => false` dans
  `app/Services/Database.php`. Vérifié dans le journal de MySQL : `Prepare` avec les `?`, puis
  `Execute` avec les valeurs. Mêmes pages et mêmes données qu'avant, sur MySQL et TiDB. Un test
  échoue si l'ancien réglage revient. Leçon : la liste blanche ne remplace pas la requête
  préparée. Elle sert pour ce qui ne peut pas être un `?`, comme un nom de colonne, ou pour
  refuser une valeur absurde.

## 2026-12-28 — Logique métier : des valeurs correctes, mais impossibles ensemble

- **Date** : 2026-12-28
- **Source** : OWASP, Web Security Testing Guide, « Business Logic Data Validation »
  (WSTG-BUSL-01) —
  https://wstg.owasp.org/latest/14-Business_Logic/01-Business_Logic_Data_Validation/ ;
  CWE-367, « Time-of-check Time-of-use (TOCTOU) Race Condition » —
  https://cwe.mitre.org/data/definitions/367.html
- **Impact EcoRide** : `POST /driver/carpools`, `POST /driver/carpools/{id}/edit` et
  `POST /carpools/{id}/join`. Chaque champ était contrôlé seul, jamais avec le reste : 8 places
  dans une voiture de 4, ou deux trajets à la même heure pour une personne. OWASP cite ce cas,
  des valeurs correctes une par une mais incohérentes entre elles. Et contrôler ne suffit
  pas : entre la lecture et l'écriture, une autre demande peut passer (CWE-367).
- **Correction** (branche `fix/places-et-horaires`) : les deux règles sont sur le serveur, dans
  `CarpoolService`. Le compte est verrouillé avant la lecture, comme le conseille CWE-367. Six
  demandes en même temps, dix essais sur MySQL et TiDB : une seule passe. Sans le verrou, les
  six passent. Reste ouvert : la durée et la distance sont déclarées par le conducteur,
  personne ne les vérifie. Leçon : contrôler chaque champ ne contrôle pas la demande.

## 2026-12-28 — Décision de sécurité : filtre et plage des graphiques

- **Date** : 2026-12-28
- **Source** : OWASP, Input Validation Cheat Sheet —
  https://cheatsheetseries.owasp.org/cheatsheets/Input_Validation_Cheat_Sheet.html
- **Impact EcoRide** : `no_hybrid` (`/carpools`) et `jours` (`/admin`) sont modifiables dans
  l'adresse. Sans contrôle, une plage énorme alourdirait la page d'administration. Pas
  d'injection SQL : ces valeurs n'entrent pas dans le texte SQL.
- **Correction** (branche `feature/energie-et-graphiques`) : `no_hybrid` accepte seulement 1,
  sinon un message d'erreur s'affiche. `jours` accepte 7, 15 ou 30, sinon 30. Vérifié :
  `jours=100000` donne 30, et `no_hybrid=1' OR 1=1 --` est refusé.

## 2026-12-23 — Scripts d'un autre site sur les pages d'administration

- **Date** : 2026-12-23
- **Source** : OWASP, Third Party JavaScript Management Cheat Sheet —
  https://cheatsheetseries.owasp.org/cheatsheets/Third_Party_Javascript_Management_Cheat_Sheet.html
- **Impact EcoRide** : `/admin`, `/employee` et les pages conducteur chargeaient Tailwind
  depuis `cdn.tailwindcss.com`, et `/admin` chargeait aussi Chart.js depuis
  `cdn.jsdelivr.net`. Un script chargé par la page a les mêmes droits que les miens : il
  lit l'écran et le jeton CSRF, et peut envoyer une action à la place de l'admin. Si l'un de
  ces sites était piraté, la protection CSRF ne servirait à rien.
- **Correction** (branche `feature/ui-refonte-interne`) : les deux bibliothèques sont
  retirées, avec une feuille de style locale et des graphiques en HTML et CSS. Vérifié dans
  Chrome : aucune requête vers un autre site sur ces pages.
  Reste possible : un en-tête `Content-Security-Policy`, qui interdirait au navigateur tout
  script venu d'ailleurs.

## 2026-12-23 — Accessibilité : focus caché et erreur sans texte

- **Date** : 2026-12-23
- **Source** : W3C, WCAG 2.2, critère 2.4.11 « Focus Not Obscured (Minimum) », niveau AA —
  https://www.w3.org/WAI/WCAG22/Understanding/focus-not-obscured-minimum.html ;
  critère 3.3.1 « Error Identification », niveau A —
  https://www.w3.org/WAI/WCAG22/Understanding/error-identification.html
- **Impact EcoRide** : pas une faille, mais une personne peut être bloquée. Sur téléphone,
  la barre du bas reste à l'écran : elle peut cacher le bouton sélectionné au clavier. Et
  les refus passaient par une boîte `alert()`, ou par un code sans explication.
- **Correction** : `scroll-padding` dans `public/css/site.css`, la solution citée par le
  W3C, pour que la page défile avant la barre. Chaque refus est maintenant une phrase dans
  la page, avec le focus dessus. Vérifié au clavier sur 16 pages en 320 px : aucun élément
  caché. Reste ouvert : pas d'essai avec NVDA
  ([contrôles](maquettes/accessibilite.md)). Leçon : la couleur rouge ne suffit pas, il
  faut une phrase.

## 2026-12-23 — Connexion : deviner si un compte existe

- **Date** : 2026-12-23
- **Source** : OWASP, Authentication Cheat Sheet, « Authentication Responses » —
  https://cheatsheetseries.owasp.org/cheatsheets/Authentication_Cheat_Sheet.html ;
  CNIL, recommandation sur les mots de passe (délibération n° 2022-100) —
  https://www.cnil.fr/fr/mots-de-passe-recommandations-pour-maitriser-sa-securite
- **Impact EcoRide** : `POST /login` répondait 404 avec l'email si le compte n'existait
  pas, et 401 sinon. Même avec un message identique, le temps parlait encore : 12 ms pour
  un inconnu, 47 ms pour un compte, parce que bcrypt n'était calculé que dans le second
  cas. OWASP décrit ce piège.
- **Correction** : même code, même phrase, et un calcul bcrypt contre un faux hash quand le
  compte n'existe pas. Mesuré après : 48,3 et 48,4 ms. Nouveaux mots de passe : 12
  caractères et quatre types, le premier exemple de la CNIL sans autre protection. Reste
  ouvert : l'inscription dit qu'un email est déjà utilisé, et les tentatives ne sont pas
  limitées ([détails](technique/securite-comptes.md)). Leçon : une réponse, c'est aussi son
  temps.

## 2026-12-22 — Changer de rôle avec un champ de formulaire

- **Date** : 2026-12-22
- **Source** : OWASP A01:2021, contrôle d'accès défaillant —
  https://owasp.org/Top10/A01_2021-Broken_Access_Control/ ; OWASP, Mass Assignment —
  https://cheatsheetseries.owasp.org/cheatsheets/Mass_Assignment_Cheat_Sheet.html ;
  CWE-915 — https://cwe.mitre.org/data/definitions/915.html
- **Impact EcoRide** : un passager peut maintenant devenir conducteur
  (`POST /profile/become-driver`). C'est la première action où un compte change son
  propre rôle. Si le code recopiait tous les champs reçus, ajouter `role=admin` à la
  requête suffirait pour devenir administrateur.
- **Correction** : le rôle est écrit en dur dans la requête SQL et le compte vient de
  la session (f8031d5). Essayé en local avec `role=admin`, `credits`, `id`, `user_id`,
  `driver_id` et `suspended` ajoutés au formulaire : tous ignorés. Un conducteur, un
  employé et un administrateur sont refusés, une requête sans jeton CSRF reçoit 400.
  À l'inscription, `role=admin` reçoit 400. Leçon : choisir les champs qu'on lit, au
  lieu de retirer ceux qu'on ne veut pas.

## 2026-12-22 — Slim : une petite requête XML remplit la mémoire

- **Date** : 2026-12-22
- **Source** : avis de sécurité Slim —
  https://github.com/slimphp/Slim/security/advisories/GHSA-h797-3cr3-pc3x et
  https://github.com/slimphp/Slim/security/advisories/GHSA-jjw6-p6v3-7mc7 ; Slim-Psr7 —
  https://github.com/slimphp/Slim-Psr7/security/advisories/GHSA-v5c2-ff5f-p98x
- **Impact EcoRide** : concerné. `addBodyParsingMiddleware()`
  (`public/index.php`) lit le corps de chaque requête avant le contrôle CSRF, et
  c'est le client qui choisit d'envoyer du XML. Reproduit en local : 40 Ko de XML sur
  `/login`, sans compte ni jeton, font monter un processus de 30 à 118 Mo. Avec un
  compte, 106 Ko sur `/profile/top-up` l'occupent 11 secondes, jusqu'à une erreur
  fatale. Des fichiers imbriqués coûtent aussi 330 ms par requête. Aucune donnée
  n'est lue, mais le site peut devenir indisponible.
- **Correction** : `slim/slim` 4.16.3, `slim/psr7` 1.9.0 et `slim/csrf` 1.5.2
  (01317d6). Mêmes requêtes : la mémoire reste à 30 Mo, 0,04 seconde, et 31 ms pour les
  fichiers. Leçon : le jeton CSRF n'arrête pas ce qui est lu avant lui.

## 2026-12-22 — Twig, MongoDB, php-jwt : des alertes qui ne nous touchent pas

- **Date** : 2026-12-22
- **Source** : CVE-2026-46633 (Twig, critique) — https://symfony.com/cve-2026-46633 ;
  CVE-2026-46640 (Twig) — https://symfony.com/cve-2026-46640 ; CVE-2026-81525
  (MongoDB) —
  https://github.com/mongodb/mongo-php-library/security/advisories/GHSA-65fr-j4p9-vc33 ;
  CVE-2025-45769 (php-jwt) — https://github.com/advisories/GHSA-2x45-7fc3-mxwq
- **Impact EcoRide** : non concerné par la critique ni par les hautes. Celles de Twig
  demandent d'écrire le code d'un template ou d'utiliser le mode `sandbox` : nos
  templates sont des fichiers du dépôt et ce mode est absent. Celle de MongoDB
  demande un nom de base ou de collection venu de l'utilisateur : ils sont écrits en
  dur dans `app/Services/PrefsService.php`. Aucun fichier n'utilise `php-jwt`.
- **Correction** : mise à jour quand même, Twig 3.32.1 (6817c47), MongoDB 1.21.6 avec
  l'extension 1.21.16 (91bc1b4), php-jwt 7.3.1 (77d1b7e). `composer audit` passe de
  39 alertes à 0. Détail : `docs/technique/dependances.md`. Leçon : la gravité
  annoncée est celle de la bibliothèque, pas celle de l'application.

## 2026-12-22 — Interblocage : deux actions qui s'attendent

- **Date** : 2026-12-22
- **Source** : CWE-833 (Deadlock) —
  https://cwe.mitre.org/data/definitions/833.html
- **Impact EcoRide** : une action qui touche deux comptes verrouillait le passager
  puis le conducteur. Réserver ou noter verrouille aussi le compte de l'autre, à
  cause des clés étrangères, mais dans un autre ordre. Trouvé en écrivant la
  validation par le passager, et reproduit en local avec l'ancien verrou de la
  réservation (le passager seul) : un paiement, une réservation et un avis lancés
  ensemble échouent en 500 dans 17 essais sur 18 sur MySQL, 10 sur 18 sur TiDB.
  Rien n'est perdu, la transaction est annulée, mais l'utilisateur voit une
  erreur.
- **Correction** : `User::lockBalances` verrouille les comptes par numéro
  croissant, partout où deux comptes sont touchés, réservation et avis compris
  (0e8ae67, 96e4d60). Même essai : 60 sur 60 sans erreur, sur MySQL et sur TiDB.
  Leçon : une clé étrangère pose aussi un verrou, même quand le code n'en
  demande pas.

## 2026-12-22 — Litiges : des étapes faites dans le mauvais ordre

- **Date** : 2026-12-22
- **Source** : CWE-841 (Improper Enforcement of Behavioral Workflow) —
  https://cwe.mitre.org/data/definitions/841.html
- **Impact EcoRide** : `EmployeeController::resolve` changeait le statut sans
  regarder celui de départ. Reproduit en local, sur MySQL et TiDB : un employé
  résout un trajet en cours, le conducteur ne peut plus le clôturer (409) et les
  crédits du passager restent bloqués. `ReviewController::dispute` rouvrait aussi
  un litige déjà résolu. Il faut un compte, mais une requête directe suffit.
- **Correction** : `CarpoolService::resolve` n'accepte que `disputed`, dans
  l'`UPDATE` lui-même ; `CarpoolService::dispute` vérifie le statut du trajet et
  de la réservation sous verrou (d4c4b49). Mêmes essais : 409, rien ne change.
  Leçon : vérifier qui agit ne suffit pas, il faut aussi vérifier à quel moment.
  Depuis, `resolve` et `dispute` sont remplacés par `decide` et `report`, avec les
  mêmes contrôles.

## 2026-12-22 — Réservation : la même place vendue plusieurs fois

- **Date** : 2026-12-22
- **Source** : CWE-367 (Time-of-check Time-of-use Race Condition) —
  https://cwe.mitre.org/data/definitions/367.html ; documentation MySQL 8.0,
  lectures verrouillantes —
  https://dev.mysql.com/doc/refman/8.0/en/innodb-locking-reads.html
- **Impact EcoRide** : `CarpoolController::joinCarpool` lisait les places et le
  solde, puis écrivait dans trois tables sans transaction. Vérifié sur un TiDB
  local qui ignore les `CHECK` : 10 passagers demandent la dernière place en même
  temps, elle est vendue plusieurs fois dans 5 essais sur 5. Un arrêt au milieu
  laissait aussi une réservation non payée, et un trajet terminé se réservait
  encore par une requête directe.
- **Correction** : `CarpoolService::book` verrouille le trajet puis le passager
  (`SELECT … FOR UPDATE`), contrôle ensuite, et écrit tout dans une transaction
  (3f9fed1). Même essai, sur MySQL et sur TiDB : une seule réservation, 5 fois
  sur 5. Processus tué entre deux écritures : rien n'est resté en base. Leçon :
  l'ordre des verrous compte aussi. Une clôture et une réservation croisées se
  bloquaient l'une l'autre (erreur 1213), corrigé dans 1d565f7.

## 2026-12-22 — Avis : le conducteur noté venait du formulaire

- **Date** : 2026-12-22
- **Source** : OWASP Top 10 2021 A01 (Broken Access Control) —
  https://owasp.org/Top10/A01_2021-Broken_Access_Control/ ; CWE-639
  (Authorization Bypass Through User-Controlled Key) —
  https://cwe.mitre.org/data/definitions/639.html
- **Impact EcoRide** : `POST /review/submit` enregistrait la réservation et le
  conducteur (`target_id`, champ caché) tels que reçus. Un compte connecté
  pouvait noter un conducteur avec qui il n'avait jamais voyagé, ou utiliser la
  réservation d'un autre passager.
- **Correction** : le conducteur est lu dans la réservation, qui doit être à ce
  passager et terminée (`Review::create`, bbb5e21). Test : réservation d'un autre
  → 403, `target_id` modifié → ignoré.

## 2026-12-22 — Contraintes CHECK ignorées sans erreur par TiDB

- **Date** : 2026-12-22
- **Source** : documentation TiDB, « Constraints » —
  https://docs.pingcap.com/tidb/stable/constraints ; « System Variables »,
  `tidb_enable_check_constraint` —
  https://docs.pingcap.com/tidb/stable/system-variables
- **Impact EcoRide** : le nouveau schéma protège les places, les notes et les
  crédits avec des `CHECK`. MySQL 8 les applique ; TiDB, la base en ligne, les
  ignore par défaut avec un simple avertissement. Une règle testée en local
  n'existerait donc pas en ligne. Prouvé sur un TiDB v8.5.3 local : 8 passagers
  réservent la même place en même temps, le trajet est vendu en trop 14 fois sur
  15, contre 0 sur 15 quand les `CHECK` sont actives.
- **Correction** :
  - le solde et les quantités sont en `UNSIGNED`, l'unicité et les clés
    étrangères ne passent pas par un `CHECK` : elles tiennent dans tous les cas ;
  - la procédure de remplacement (`docs/deploiement.md`, section 9) active le
    réglage avant de créer les tables, puis compte les contraintes enregistrées ;
  - `database/checks.sql` refait ces contrôles par une lecture.
  - la réservation est depuis une transaction avec verrou : elle ne dépend plus
    de ce réglage (entrée ci-dessus) ;
  - l'offre en ligne accepte ce réglage : activé le 22 décembre 2026, avant la
    création des tables.

## 2026-12-22 — Paiement en double : vérification puis action

- **Date** : 2026-12-22
- **Source** : CWE-367 (Time-of-check Time-of-use Race Condition) —
  https://cwe.mitre.org/data/definitions/367.html ; documentation MySQL 8.0,
  verrous posés par chaque requête —
  https://dev.mysql.com/doc/refman/8.0/en/innodb-locks-set.html
- **Impact EcoRide** : `CarpoolController::completeCarpool` lisait le statut du
  trajet avant la transaction, puis écrivait sans condition. Vérifié en local :
  10 clôtures simultanées, depuis 10 sessions du même conducteur, paient 5 ou 6
  fois, sur 30 essais sur 30. `startCarpool` ne regardait pas le statut : un
  trajet terminé redémarrait et payait à chaque nouvelle clôture (+24 crédits au
  lieu de +6 en quatre clôtures).
- **Correction** : le statut et le conducteur sont des conditions de l'`UPDATE`,
  `rowCount()` désigne la seule requête gagnante (70285bd, 3c91bc1), et le
  montant ne porte que sur les réservations que cette clôture termine (d36cfbe).
  Même essai après correction : 1 paiement par essai, 30 sur 30, les autres
  requêtes reçoivent 409. Leçon : une transaction ne protège pas un contrôle
  fait avant elle. La réservation avait le même défaut, corrigé depuis.

---
## 2026-12-22 — Utilisateur copié dans localStorage à la connexion

- **Date** : 2026-12-22
- **Source** : OWASP HTML5 Security Cheat Sheet, section Local Storage —
  https://cheatsheetseries.owasp.org/cheatsheets/HTML5_Security_Cheat_Sheet.html#local-storage
- **Impact EcoRide** : `public/js/login.js` écrivait `id`, nom, email et rôle
  dans `localStorage`. Tout script de la page peut lire ce stockage, qui ne
  suit ni la suspension ni la fin de la session. Aucun script ne le relisait :
  la copie ne servait à rien. Vérifié dans le navigateur : la clé `user`
  existait après connexion.
- **Correction** : la copie est supprimée (48c6fed) ; le vidage à la
  déconnexion reste, pour effacer les copies déjà présentes. Test : après
  connexion, `localStorage.getItem('user')` vaut `null`.

## 2026-12-22 — GET /rides sans contrôle de connexion

- **Date** : 2026-12-22
- **Source** : CWE-862 (Missing Authorization) —
  https://cwe.mitre.org/data/definitions/862.html
- **Impact EcoRide** : `RideController::getPassengerRideHistory` lisait
  `$_SESSION['user']['id']` sans vérifier qu'il existait. Sans session, la page
  répondait 200 avec deux avertissements PHP (en local, `APP_ENV=development`)
  et une liste vide. Pas de fuite de données, mais une route d'un compte
  ouverte à tous.
- **Correction** : `/rides` est dans le groupe « compte actif » (8f585ab).
  Test : `curl` sans session → 302 `/login`.

## 2026-12-22 — Suspension non relue hors des espaces protégés

- **Date** : 2026-12-22
- **Source** : OWASP Top 10 2021 A01 (Broken Access Control) —
  https://owasp.org/Top10/A01_2021-Broken_Access_Control/ ; CWE-613
  (Insufficient Session Expiration) — https://cwe.mitre.org/data/definitions/613.html
- **Impact EcoRide** : la suspension n'était relue en base que sur `/driver`,
  `/employee` et `/admin`. Sur `/profile`, `/carpools/{id}/join`, `/review/*`
  et `/dispute/{id}`, seule la session comptait. Vérifié en local : un passager
  suspendu pendant sa session réservait encore (crédits débités, réservation
  créée), notait un trajet et modifiait ses préférences. Le bouton de
  suspension de `/admin` renvoyait en plus une 500 (`suspendUser` absente).
- **Correction** : `RoleMiddleware::compteActif()` (même classe, sans liste de
  rôles) posé sur un groupe sans préfixe qui couvre ces routes (543c08e,
  8f585ab) ; `AdminController::suspendUser` écrit l'état voulu (69c934e).
  Test : même scénario, chaque action répond 302 `/login`, session détruite,
  base inchangée.

## 2026-12-22 — Certificat des bases de données non vérifié

- **Date** : 2026-12-22
- **Source** : CWE-295 (Improper Certificate Validation) —
  https://cwe.mitre.org/data/definitions/295.html ; OWASP Top 10 2021 A02
  (Cryptographic Failures) — https://owasp.org/Top10/A02_2021-Cryptographic_Failures/
- **Impact EcoRide** : les connexions à TiDB et à Atlas étaient chiffrées, mais
  le certificat du serveur n'était pas vérifié (`VERIFY_SERVER_CERT` à `false`,
  `tlsInsecure` à `true`). Un serveur intercalé sur le réseau aurait été accepté
  et aurait reçu les identifiants des deux bases. Vérifié en local : l'ancien
  code se connecte à un MySQL au certificat auto-signé.
- **Correction** : vérification activée des deux côtés, contre le bundle CA du
  système (`app/Services/Database.php`, `app/Services/PrefsService.php`). Le
  même MySQL est désormais refusé (`[2002] Cannot connect to MySQL using SSL`).
  Reste à prouver, avant la fusion, que TiDB et Atlas sont acceptés.

---

## 2026-12-22 — Données serveur insérées par innerHTML

- **Date** : 2026-12-22
- **Source** : CWE-79 (Cross-site Scripting) —
  https://cwe.mitre.org/data/definitions/79.html ; OWASP DOM based XSS
  Prevention Cheat Sheet —
  https://cheatsheetseries.owasp.org/cheatsheets/DOM_based_XSS_Prevention_Cheat_Sheet.html
- **Impact EcoRide** : `driver-history.js` et `ride-history.js` inséraient des
  champs venus du serveur (lieux, message d'erreur) par `innerHTML`, sans
  échappement : un lieu contenant du HTML aurait été exécuté. Risque nul en
  pratique, car aucun gabarit ne chargeait ces scripts.
- **Correction** : les deux scripts morts sont supprimés. Plus aucun `innerHTML`
  dans `public/` ni `app/templates/`. L'affichage passe par Twig, dont
  l'échappement automatique est actif (aucun `|raw`). Règle pour la suite :
  `textContent` pour insérer du texte venu du serveur.

---

## 2026-12-21 — Contrôle d'accès absent sur /driver, /employee et /admin

- **Date** : 2026-12-21
- **Source** : OWASP Top 10 2021 A01 (Broken Access Control) —
  https://owasp.org/Top10/A01_2021-Broken_Access_Control/ ; CWE-639
  (Authorization Bypass Through User-Controlled Key) —
  https://cwe.mitre.org/data/definitions/639.html
- **Impact EcoRide** : vérifié dans le code et par curl en local, sans session :
  `/employee` et `/employee/dispute/{id}` affichent les noms des passagers et
  conducteurs ; `POST /employee/resolve/{id}` passe n'importe quel trajet en
  `resolved` ; `POST`/`DELETE /employee/reviews/delete/{id}` supprime un avis ;
  `POST /driver/carpools/{id}/start` démarre le trajet d'un autre ; un passager
  connecté crée un trajet (`storeCarpool`). Cinq routes `complete-ride` /
  `cancel-ride`, dont trois hors de tout groupe, n'avaient aucun appelant.
  Le rôle copié en session n'était jamais relu : un compte suspendu gardait ses
  droits. Constat de l'entrée du 20/12 rectifié : `completeCarpool` vérifiait
  déjà le propriétaire dans sa requête.
- **Correction** : `app/Middleware/RoleMiddleware.php` sur les trois groupes
  (`/driver` conducteur, `/employee` employé seulement, `/admin` admin) : sans
  session 302 `/login`, compte absent ou suspendu en base 302 et session
  détruite, rôle hors liste 403 (commit e6981e2). `startCarpool` refuse le trajet
  d'un autre conducteur (10c094c). Les cinq routes sans appelant sont retirées
  (e688f63). Règles écrites le même jour (98c5879, 44b4b82) : relecture
  `SELECT role, suspended FROM users WHERE id = ?`, rôle comparé en strict,
  propriétaire comparé en entiers. Preuves : curl anonyme sur 16 routes → 302
  ou 404 ; passager 403 sur les trois groupes ; admin 403 sur `/employee` ;
  driver2 403 sur le trajet de driver3, que driver3 démarre ; conducteur
  suspendu en cours de session renvoyé vers `/login`.
  Hors tranche : depuis quel statut on démarre ou résout (feature/cycle-de-vie-trajet).

## 2026-12-21 — CSRF : jetons réactivés sur toute l'application

- **Date** : 2026-12-21
- **Source** : OWASP Cross-Site Request Forgery Prevention Cheat Sheet —
  https://cheatsheetseries.owasp.org/cheatsheets/Cross-Site_Request_Forgery_Prevention_Cheat_Sheet.html
- **Impact EcoRide** : voir l'entrée du 2026-12-20 ; la Guard était commentée
  dans `public/index.php`.
- **Correction** : Guard `slim/csrf` active, jeton persistant par session ;
  `partials/csrf.twig` dans les 13 formulaires POST des pages rendues ;
  `layout.twig` ajoute le jeton en en-têtes à tout `fetch` non-GET vers notre
  domaine (commit 924a2bc). Preuve : `POST /login`, `/register`,
  `/review/submit` sans jeton ou avec un jeton faux → 400. Erreur évitée en
  route : passer `$_SESSION` entier comme stockage de la Guard faisait planter
  la déconnexion ; les jetons vivent dans `$_SESSION['csrf']`.

## 2026-12-21 — Connexion : mot de passe et erreurs renvoyés ou journalisés

- **Date** : 2026-12-21
- **Source** : CWE-532 (Sensitive Information in Log File) —
  https://cwe.mitre.org/data/definitions/532.html ; CWE-209 (Error Message
  Containing Sensitive Information) — https://cwe.mitre.org/data/definitions/209.html
- **Impact EcoRide** : `UserController::login` remettait `display_errors` à 1
  (annulait le réglage de production de `index.php` sur le chemin de
  connexion), journalisait le corps de la requête (mot de passe en clair dans
  les journaux Render), renvoyait ce corps (`received_data`) dans la 400 et le
  message PDO dans la 500 ; `login.js` affichait le mot de passe dans la console.
- **Correction** : les quatre retirés côté serveur, le `console.log` côté client
  (commit ff8eca9). Preuve : la 400 ne contient que le message d'erreur, un mot
  de passe témoin envoyé à `/login` n'apparaît pas dans les journaux du
  conteneur. Hors tranche : messages SQL bruts des autres contrôleurs
  (`EmployeeController`, `RideController`, `DriverController`,
  `CarpoolController`, inscription) → feature/validation.

## 2026-12-21 — Session : cookie sans attributs, fixation, déconnexion en GET

- **Date** : 2026-12-21
- **Source** : OWASP Session Management Cheat Sheet —
  https://cheatsheetseries.owasp.org/cheatsheets/Session_Management_Cheat_Sheet.html ;
  CWE-384 (Session Fixation) — https://cwe.mitre.org/data/definitions/384.html
- **Impact EcoRide** : cookie `PHPSESSID` sans `HttpOnly`, `Secure` ni
  `SameSite` (vu en ligne le 21/12) ; même identifiant avant et après la
  connexion ; `GET /logout` déconnectait depuis une simple image ;
  `localStorage` gardait nom, email et rôle après la déconnexion.
- **Correction** : `session_set_cookie_params` avant `session_start`
  (HttpOnly, SameSite=Lax, Secure derrière HTTPS), mode strict,
  `session_regenerate_id(true)` à la connexion, route GET retirée, cookie
  effacé avec ses attributs, `localStorage` vidé (commit 69ec334). Preuve :
  `Set-Cookie: …; secure; HttpOnly; SameSite=Lax` derrière HTTPS, identifiant
  différent après connexion, `GET /logout` → 405.

## 2026-12-21 — Versions d'Apache et de PHP annoncées dans les en-têtes

- **Date** : 2026-12-21
- **Source** : OWASP WSTG « Fingerprint Web Server » —
  https://owasp.org/www-project-web-security-testing-guide/latest/4-Web_Application_Security_Testing/01-Information_Gathering/02-Fingerprint_Web_Server
- **Impact EcoRide** : en ligne, `Server: Apache/2.4.72 (Debian)` et
  `X-Powered-By: PHP/8.2.37` désignent les failles connues à essayer.
- **Correction** : `expose_php = Off`, `ServerTokens Prod`,
  `ServerSignature Off` dans le Dockerfile (commit 3e0e83d). Preuve : l'image
  locale ne renvoie plus que `Server: Apache`, sans `X-Powered-By`.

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
- **Correction** : les champs du véhicule sont contrôlés avant toute écriture, et
  `AccountService::register` écrit le compte, le véhicule et les crédits dans une
  seule transaction (b5c1979). Test : plaque déjà prise → 400, aucun compte créé.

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
  - appliquée le 2026-12-21 (feature/securite-acces) : `UserController::login`
    et `login.js`, voir l'entrée « Connexion : mot de passe et erreurs ».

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
  Appliquée le 2026-12-21, voir l'entrée « Contrôle d'accès absent ». Décision
  changée : `/employee` est réservé à l'employé, l'admin n'a pas la modération
  dans ses droits.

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
  Appliquée le 2026-12-21, voir l'entrée « CSRF : jetons réactivés ».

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
