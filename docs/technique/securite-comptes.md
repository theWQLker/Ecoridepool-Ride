# Fiche technique : des comptes qu'on ne devine pas, des saisies contrôlées, des tests

## 1. Le problème

- La page de connexion disait si un email avait un compte : 404 avec l'email pour un
  inconnu, 401 pour un mauvais mot de passe. Le temps de réponse le disait aussi.
- L'inscription vérifiait seulement que les champs étaient remplis. « abc » passait comme
  email et comme mot de passe. Les règles du formulaire ne protègent pas : une requête
  envoyée sans la page ne les voit pas.
- Un tableau à la place d'un texte donnait une erreur 500, ou le mot « Array » en base.
- On pouvait publier un trajet déjà parti.
- Mes essais n'étaient pas automatiques.

## 2. La connexion

Email inconnu ou mauvais mot de passe : même code 401, même phrase, « Email ou mot de
passe incorrect. »

**Le faux hash.** Vérifier un mot de passe avec bcrypt est lent, exprès. Avant, ce calcul
se faisait seulement si le compte existait. Maintenant, pour un email inconnu, le serveur
compare le mot de passe avec un faux hash du même coût. Le résultat est toujours un refus,
mais le temps est le même.

| Temps médian, 150 essais par cas | Compte connu | Email inconnu |
|---|---|---|
| Avant, MySQL 8.0 | 47,0 ms | 12,4 ms |
| Avant, TiDB v8.5.3 | 47,2 ms | 12,7 ms |
| Après, MySQL 8.0 | 48,4 ms | 48,3 ms |
| Après, TiDB v8.5.3 | 49,7 ms | 49,6 ms |

- La suspension est annoncée seulement après le bon mot de passe.
- Le journal ne contient plus les emails, seulement le numéro d'un compte suspendu.
- Aucune règle de forme à la connexion : les anciens comptes gardent leur mot de passe.

## 3. Les règles d'un nouveau compte

Une seule classe, `AccountRules`, sert à l'inscription, à `/register-driver` et à la
création d'un employé. Le formulaire lit les mêmes constantes. Un refus reçoit 400 avec
une phrase claire, et rien n'est écrit en base.

| Champ | Règle |
|---|---|
| Nom | de 2 à 100 caractères |
| Email | adresse complète, 255 caractères au plus, espaces retirés, mis en minuscules |
| Téléphone | de 6 à 15 chiffres, facultatif pour un employé |
| Mot de passe | 12 caractères, minuscule, majuscule, chiffre et symbole, 72 octets au plus |
| Confirmation | obligatoire à l'inscription, identique au mot de passe |

- **12 caractères et quatre types** : c'est le premier exemple de la CNIL pour un mot de
  passe sans autre protection
  ([recommandation de 2022](https://www.cnil.fr/fr/mots-de-passe-recommandations-pour-maitriser-sa-securite)).
- **72 octets au plus** : bcrypt ignore la suite. Je refuse, au lieu de couper sans le
  dire.
- **N'importe quel symbole** : l'ancienne règle du formulaire refusait `#`.

## 4. Les autres saisies

- Un trajet publié ou modifié doit partir dans le futur, à l'heure de Paris. Le serveur
  tourne à l'heure UTC, donc la comparaison précise le fuseau.
- `Input::text` rend un texte propre, ou rien si ce n'est pas un texte.
- Un avis a un commentaire de 1000 caractères au plus, une préférence 100.
- La suspension d'un compte accepte `1` ou `0`. Avant, une autre valeur le réactivait.

J'ai envoyé 1000 requêtes aberrantes sur chaque base, à toutes les routes qui écrivent :
champ vide, tableau, texte trop long, nombre négatif, numéro inexistant. Avant, 48
réponses étaient à corriger, dont des erreurs 500. Après, aucune erreur 500, et les mêmes
réponses sur MySQL et TiDB.

## 5. Les tests automatiques

```bash
docker compose -f compose.test.yaml run --rm --build tests
```

56 tests, sans installer PHP :

- **sans base** (`tests/Unit`) : règles de saisie, prix, commission et bonus ;
- **avec MySQL 8.0** (`tests/Database`) : connexion, inscription, publication,
  réservation, rôles, demande de conducteur.

La base des tests est à part, en mémoire, et disparaît avec son conteneur. Si `DB_NAME`
n'est pas `ecoridepool_test`, les tests refusent de démarrer.

Un test qui ne peut pas échouer ne sert à rien. J'ai donc retiré 19 protections, une par
une : à chaque fois, au moins un test est passé au rouge.

`.github/workflows/tests.yml` lance les mêmes tests sur chaque PR vers `dev` et `main`.
Il contrôle aussi `composer.lock`, les failles connues des dépendances et la syntaxe PHP,
puis construit l'image de production et vérifie qu'elle ne contient pas les tests.

## 6. Jeu d'essai

Vraies requêtes HTTP, avec jeton CSRF, sur MySQL 8.0 et TiDB v8.5.3 en local.

| Entrée | Attendu | Obtenu | Écart |
|---|---|---|---|
| Les 12 comptes de démonstration publiés | connexion acceptée | identique | aucun |
| Email en majuscules avec des espaces | connexion acceptée | identique | aucun |
| Email inconnu, puis mauvais mot de passe | même code, même texte, mêmes en-têtes | identique | aucun |
| Compte suspendu, mauvais mot de passe | refus ordinaire, sans parler de suspension | identique | aucun |
| Inscription avec un champ faux (6 cas) | 400, aucun compte | identique | aucun |
| Email déjà pris | 409, aucun compte | identique | aucun |
| Passager, conducteur, employé créé par l'admin | compte créé, connexion possible | identique | aucun |
| Départ il y a cinq minutes, ou 31 février | 400 | identique | aucun |
| Départ dans dix minutes | trajet publié | identique | aucun |
| Demande de conducteur, réservation, annulation | crédits et rôle justes | identique | aucun |

56 contrôles par base, aucune erreur 500, `checks.sql` à 0. L'inscription a aussi été
essayée dans Chrome, avec un email en majuscules et un mot de passe avec `#`.

## 7. Limites

- **L'inscription dit encore qu'un email est déjà utilisé.** On peut donc encore savoir si
  un email a un compte. Pour le cacher, il faudrait toujours répondre « regardez vos mails »
  et envoyer un lien. En ligne, les mails ne partent pas vraiment : une personne qui
  a oublié son compte resterait bloquée.
- **Pas de limite de tentatives.** Rien ne ralentit un robot qui essaie des mots de passe
  ou des emails. C'est la prochaine protection à ajouter.
- Les comptes d'avant gardent leur mot de passe, même court.
- Les sessions restent dans des fichiers : un redémarrage déconnecte tout le monde.
- Les tests automatiques utilisent MySQL. TiDB, la base en ligne, a été essayée à la main
  en local.
- Les actions envoyées au même instant ne sont pas dans les tests automatiques.
