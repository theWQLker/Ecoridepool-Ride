# Audit EcoRide — Titre Professionnel DWWM (RNCP 37674)

**Projet :** EcoRidePool — plateforme de covoiturage
**Stack :** PHP 8 / Slim 4 / Twig / MySQL (TiDB) / MongoDB Atlas / Heroku
**Date de l'audit :** 2026-09-09
**Périmètre :** analyse statique du dépôt (branche `main`, commit `ef98739`) — aucune modification apportée

---

## 1. Cartographie des compétences

### Bloc 1 — Développer la partie front-end

| Compétence | Preuves (chemins) | Statut |
|---|---|---|
| **Installer et configurer son environnement de travail** | `composer.json`, `docker/docker-compose.yml`, `docker/php/Dockerfile`, `docker/ngnix/default.conf`, `Procfile`, `.gitignore`, historique Git | **OK** |
| **Maquetter des interfaces utilisateur web** | Aucune maquette / wireframe. `public/images/publicimages/` contient 19 **captures d'écran de l'application finie**, pas des maquettes. Ni `docs/`, ni Figma, ni spécification responsive | **MISSING** |
| **Réaliser des interfaces utilisateur statiques** | 19 templates Twig (`app/templates/`), `public/css/style.css`, Tailwind via CDN, approche mobile-first avec breakpoints `md:` dans `app/templates/layout.twig` | **OK** |
| **Développer la partie dynamique des interfaces** | 8 modules JS (`public/js/`) : `fetch` + async/await, dataviz Chart.js (`public/js/admin-charts.js:4`), filtrage temps réel, `public/js/driver-requests.js` | **OK** |
| **Sécurité front (XSS / CSRF / validation)** | Auto-échappement Twig actif, **zéro `\|raw`** (bon point). **Mais :** CSRF Guard **commenté** (`public/index.php:84-88`) alors que `slim/csrf` est installé ; sinks `innerHTML` (`public/js/ride-history.js:9,18`, `public/js/driver-history.js:9,18`) ; mot de passe en clair dans la console (`public/js/login.js:11`) | **WEAK** |

### Bloc 2 — Développer la partie back-end

| Compétence | Preuves (chemins) | Statut |
|---|---|---|
| **Mettre en place une base de données relationnelle** | `data/ful.sql`, `data/schema.mwb` (MCD MySQL Workbench), `data/dIAGRAM.PNG`, InnoDB + clés étrangères + `ON DELETE CASCADE`. **Mais** `ful.sql` ne définit que `users` / `rides` / `vehicles`. `carpools`, `ride_requests` et `ride_reviews` ne sont que dans deux exports mal nommés (`data/data` et `data/data2/22253/`), et **aucun fichier ne reconstruit seul** la base que le code utilise *(ligne corrigée le 2026-12-22 : l'audit disait à tort qu'elles n'avaient aucun DDL)* | **WEAK** |
| **Développer des composants d'accès aux données SQL** | 5 modèles (`app/Models/`), `app/db.php` ; requêtes préparées PDO systématiques, `ERRMODE_EXCEPTION`, TLS pour TiDB Cloud | **OK** |
| **Développer des composants d'accès aux données NoSQL** | `app/Services/PrefsService.php` — connexion paresseuse, timeouts bornés (3 s), dégradation gracieuse, docblocks bilingues. Fichier le plus abouti du dépôt | **OK** |
| **Développer des composants métier côté serveur** | 8 contrôleurs, 2 856 lignes (`app/Controllers/`) : crédits, décrément de places, workflow de litiges, modération d'avis, tableaux de bord par rôle | **OK** |
| **Authentification / sessions / JWT** | Sessions + `password_hash` / `password_verify` (`app/Controllers/UserController.php:38,167`). **Mais :** `firebase/php-jwt` installé et **jamais utilisé** ; pas de `session_regenerate_id()` (fixation de session) ; énumération d'utilisateurs (404 vs 401, `UserController.php:146`) ; **`app/Controllers/EmployeeController.php` ne contient aucun contrôle de rôle — le panneau de modération `/employee` est entièrement ouvert** | **WEAK** |
| **Protection contre les injections** | SQL : paramétrage systématique — solide. **Mais** validation serveur quasi inexistante : un seul `trim()` sur 2 856 lignes de contrôleurs ; `password_confirm` vérifié uniquement côté navigateur ; `display_errors=1` + `displayErrorDetails=true` exposent traces et messages PDO bruts en production (`public/index.php:5,92`) | **WEAK** |
| **Documenter le déploiement** | `Procfile`, `docker/docker-compose.yml`, section « Local Setup » du README. **Mais** le README référence `ecoride_dump.sql`, `app/mongodb.php`, `ecoride_mongo_backup/` — **aucun n'existe** ; la procédure documentée est intestable | **WEAK** |

---

## 2. Points transverses

| Point | Preuves | Statut |
|---|---|---|
| **Tests** | Aucun PHPUnit, aucun dossier `tests/`, aucune CI. Uniquement `scripts/test-mongo.php` (sonde manuelle). Le README place les tests en « Roadmap » | **MISSING** |
| **Gestion d'erreurs** | Bonne dans `app/Services/PrefsService.php` (try/catch + dégradation). Ailleurs : `$e->getMessage()` brut renvoyé au client (`UserController.php:84,199`) ; `alert()` utilisé comme UX ; aucune page 404 / 500 | **WEAK** |
| **Accessibilité** | 27 `<label>`, validation HTML5 riche (`pattern`, `required`, `minlength`). **Mais** seulement 2 `aria-*` et 2 `alt=` sur 19 templates ; `lang="en"` sur un projet de certification française ; pas de lien d'évitement, pas d'état de focus, contrastes non vérifiés | **WEAK** |
| **RGPD** | `app/templates/legal.twig` énonce les droits et les données collectées ; route `/legal` active. **Mais** pas de bandeau cookies, aucune implémentation réelle d'export / suppression, pas de politique de rétention | **WEAK** |
| **Secrets commités** | **`docker/.env` est suivi par Git** : `JWT_SECRET` et `DB_PASS=<redacted>` en clair. Le `.gitignore` ne couvre que `/.env` à la racine. `hash.php` expose également un mot de passe support | **CRITICAL** |
| **Qualité du README** | Bonne structure, tableau technique, section « What I Learned ». **Mais** décrit une arborescence inexistante, lien de démo Heroku mort, admet l'absence de tests | **WEAK** |

### Récapitulatif

| Statut | Nombre |
|---|---|
| **OK** | 6 |
| **WEAK** | 10 |
| **MISSING** | 2 |
| **CRITICAL** | 1 |

---

## 3. Top 10 des correctifs, classés par impact jury

### 1. Purger `docker/.env` de l'historique Git — *CRITIQUE*
Faire tourner `JWT_SECRET` et `DB_PASS`, `git rm --cached docker/.env`, corriger le `.gitignore` en `**/.env`, commiter un `.env.example`. Supprimer `hash.php`.
**Pourquoi :** un jury qui cherche des secrets et trouve un identifiant vivant invalide directement la compétence sécurité.

### 2. Ajouter un middleware d'authentification sur `/employee`, `/admin`, `/driver`
`app/Controllers/EmployeeController.php` laisse aujourd'hui n'importe qui modérer des litiges et supprimer des avis. Un middleware Slim dans `app/routes.php` suffit.
**Pourquoi :** corrige une faille de contrôle d'accès réelle **et** démontre la notion de middleware attendue par le référentiel.

### 3. Réactiver la protection CSRF
Décommenter `public/index.php:84-88` et injecter les jetons dans les formulaires Twig.
**Pourquoi :** la dépendance est déjà installée ; la laisser commentée se lit comme « connu, puis abandonné ». Explicitement nommée dans la compétence sécurité front.

### 4. Couper la divulgation d'erreurs en production
Piloter `display_errors` et `displayErrorDetails` via `APP_ENV`, cesser de renvoyer `$e->getMessage()` au client, ajouter des templates 404 / 500.

### 5. Ajouter la validation côté serveur
Un validateur léger (email, politique de mot de passe, `password_confirm`, téléphone, énumération des rôles) reflétant les règles HTML5.
**Pourquoi :** aujourd'hui toute règle navigateur est contournable en curl — c'est précisément ce que le jury testera.

### 6. Livrer le schéma SQL complet
Les tables sont réparties entre plusieurs exports, sans fichier complet. Produire un `schema.sql` (structure) + `seed.sql` (données) qui reconstruisent réellement l'application, et régénérer le MCD / MLD en cohérence.
**Fait le 2026-12-22 :** dossier `database/` et `docs/technique/bdd-schema.md`.

### 7. Produire les maquettes
Wireframes (mobile + desktop) de 3-4 écrans clés, commités dans `docs/maquettes/`.
**Pourquoi :** livrable **obligatoire** actuellement à zéro ; des captures du produit fini ne le satisfont pas.

### 8. Ajouter une suite PHPUnit
Même 10-15 tests (authentification, gardes de rôle, décrément de places, validation) plus un workflow GitHub Actions.
**Pourquoi :** fait passer les tests de « Roadmap » à compétence démontrée.

### 9. Aligner le README sur la réalité
Corriger l'arborescence, donner les vraies commandes d'import, réparer ou retirer le lien de démo, documenter la procédure de déploiement (variables d'environnement, ordre des migrations, rollback).

### 10. Passe accessibilité + i18n
`lang="fr"`, `alt` sur toutes les images, `aria-label` sur les boutons-icônes, états de focus visibles, vérification des contrastes.
**Pourquoi :** peu coûteux et immédiatement visible si le jury lance Lighthouse.

---

## 4. Atouts à mettre en avant à l'oral

- **`app/Services/PrefsService.php`** — ingénierie de résilience assumée et justifiée (connexion paresseuse, timeouts bornés, dégradation gracieuse pour qu'une panne Atlas ne fasse jamais tomber les routes MySQL).
- **Architecture bi-base** MySQL relationnel + MongoDB documentaire, avec un choix motivé par type de donnée.
- **Dataviz admin Chart.js** (`public/js/admin-charts.js`) alimentée par une route API dédiée.
- **Commentaires bilingues FR/EN** systématiques dans tout le code back — très apprécié d'un jury français.
