# Fiche technique : mise à jour des dépendances

## 1. Le problème

L'application utilise du code écrit par d'autres : Slim, Twig, la bibliothèque
MongoDB. `composer audit` compare les versions installées à la liste publique des
failles connues. Le 22 décembre 2026, il annonçait 39 alertes sur 6 paquets.

## 2. Ce qui a changé

| Paquet | Avant | Après | Alertes avant | Alertes après |
|---|---|---|---|---|
| `twig/twig` | 3.20.0 | 3.32.1 | 25 | 0 |
| `slim/slim` | 4.14.0 | 4.16.3 | 5 | 0 |
| `slim/psr7` | 1.7.0 | 1.9.0 | 5 | 0 |
| `mongodb/mongodb` | 1.19.1 | 1.21.6 | 2 | 0 |
| `slim/csrf` | 1.5.0 | 1.5.2 | 1 | 0 |
| `firebase/php-jwt` | 6.11.0 | 7.3.1 | 1 | 0 |

- **L'extension PHP `mongodb`** passe de 1.20.1 à 1.21.16 dans le `Dockerfile` : la
  bibliothèque 1.21 l'exige.
- **`php-jwt` change de version majeure** : la faille n'est corrigée qu'à partir de
  la 7.0. Aucun fichier de l'application n'utilise ce paquet, donc rien ne casse.
- `symfony/polyfill-php80` disparaît : aucun paquet installé n'en a plus besoin.
- Aucun fichier de `app/` ni de `public/` n'a changé.

## 3. EcoRide était-il touché ?

Une alerte dit que la bibliothèque a un défaut. Il reste à chercher si
l'application passe par ce défaut.

| Alerte | Touché ? | Pourquoi |
|---|---|---|
| Slim, XML, attributs par défaut (haute) | **oui, sans compte** | `public/index.php:129` appelle `addBodyParsingMiddleware()`, qui lit le corps de la requête avant le contrôle CSRF |
| Slim, XML, entités (haute) | **oui, avec un compte** | `app/Controllers/ProfileController.php:172` convertit le corps reçu en tableau |
| psr7, fichiers imbriqués (moyenne) | **oui, sans compte** | les fichiers envoyés sont lus à chaque requête, même si l'application n'en attend pas |
| Twig, `{% use %}` (critique) et `_self` (haute) | non | il faut écrire le code d'un template ; les nôtres sont des fichiers du dépôt, avec des noms fixes |
| Twig, bac à sable (4 hautes) | non | le mode `sandbox` n'est pas utilisé |
| MongoDB, nom de base ou de collection (haute) | non | les deux noms sont écrits en dur, `app/Services/PrefsService.php:97` |

Les autres alertes sont moyennes ou faibles. Elles sont corrigées par la même mise
à jour.

## 4. Jeu d'essai

Deux copies neuves en local, l'ancienne version et la nouvelle, images construites
sans cache. Mêmes requêtes sur les deux.

| Entrée | Avant | Après |
|---|---|---|
| XML de 40 Ko sur `/login`, sans compte ni jeton | 118 Mo de mémoire | 30 Mo, comme au repos |
| XML de 106 Ko sur `/profile/top-up`, connecté | 11 s, 212 Mo, erreur fatale | 0,04 s, 30 Mo |
| 20 fichiers imbriqués, 2,5 Ko | 330 ms | 31 ms |
| `POST /login` avec `_METHOD=GET`, sans jeton | 200, la page s'affiche | 400 |

| Contrôle sur la nouvelle version | Attendu | Obtenu | Écart |
|---|---|---|---|
| 26 adresses, visiteur et 4 rôles | mêmes statuts et mêmes pages qu'avant | identique, sauf les numéros de ligne des traces d'erreur | aucun |
| 26 routes POST, sans jeton puis avec un faux | 400, base inchangée | identique | aucun |
| Inscription, connexion, réservation, annulation | crédits justes | identique | aucun |
| Arrivée, validation, signalement, décision | crédits justes, second essai 409 | identique | aucun |
| Balise `<script>` dans un nom, un lieu, un avis, un signalement, une préférence | affichée comme du texte | identique | aucun |
| Préférences MongoDB, puis MongoDB arrêté | enregistrées, puis page affichée sans elles | identique | aucun |
| Mails d'arrivée et d'annulation | 2 mails dans Mailpit | identique | aucun |
| Journal PHP pendant ces parcours | ni erreur ni fonction dépréciée | identique | aucun |
| `database/checks.sql` | 0 partout | identique | aucun |

## 5. Refaire le contrôle

```bash
docker run --rm -v "$PWD:/app" -w /app composer:2 composer audit --locked
```

Après un changement de `composer.lock` ou du `Dockerfile`, il faut reconstruire :
`docker compose build`, puis `docker compose up -d`.

## 6. Limites

- Pas essayé contre TiDB Cloud ni Atlas : après la mise en ligne, ouvrir `/health`,
  se connecter et enregistrer une préférence.
- L'audit ne connaît que les failles déjà publiées. GitHub le lance à chaque pull request.
- `firebase/php-jwt` restait installé alors que rien ne l'utilise. Retiré depuis, voir
  [nettoyage.md](nettoyage.md).

## 7. Suite : une alerte trouvée par GitHub, 23 décembre 2026

L'audit de la pull request est passé au rouge sans changement de dépendance de ma part : une
alerte haute sur `laravel/serializable-closure`, installée par `php-di`
([GHSA-m597-c24f-qfh7](https://github.com/laravel/serializable-closure/security/advisories/GHSA-m597-c24f-qfh7)).

- **Touchée ?** Non. La faille vise une application Laravel dont la clé `APP_KEY` est vide ou
  connue, et qui relit des données avec `unserialize()`. Notre code ne fait ni l'un ni l'autre.
- **Corrigée quand même**, de la version 2.0.3 à la 2.2.0, seule bibliothèque modifiée : un audit
  rouge que l'on ignore cacherait la prochaine alerte.
