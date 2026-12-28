# Fiche technique : refonte des pages conducteur, employé et administration

## 1. Le problème

- Ces pages mélangeaient français et anglais et ne suivaient pas les maquettes.
- Elles chargeaient Tailwind et Chart.js depuis d'autres sites. Un script extérieur sur une
  page d'administration a les mêmes droits que les miens.
- Les actions de l'admin partaient en `fetch` (PUT, DELETE) avec des boîtes `confirm()` : rien
  ne marchait sans JavaScript.
- La suppression d'un compte existait sur le serveur, mais aucun bouton n'y menait.

## 2. Mes choix

**Une page par travail.** L'espace employé se découpe en conducteurs à valider, litiges,
trajets sans réponse, avis et décisions. L'administration : statistiques, utilisateurs,
employés. La liste est à gauche, le dossier ouvert à droite, ou dessous sur un petit écran.

**Des formulaires POST.** Un seul chemin par action, avec le jeton CSRF, puis une redirection.
Les anciennes routes PUT et DELETE de l'admin sont retirées. `RoleMiddleware` protège tout le
groupe : cacher un bouton ne suffit pas.

**Confirmer dans la page.** L'élément `<details>` ouvre une phrase qui dit la conséquence, puis
le vrai bouton : « Oui, suspendre Léa Martin ». Il marche sans JavaScript.

**Suspendre envoie l'état voulu**, pas « inverser ». Un double envoi donne le même résultat.

**La recherche est dans l'adresse.** `UserSearch` contrôle les critères, comme pour les trajets.
Un filtre inconnu reçoit 400 : ignoré, il montrerait tous les comptes. 50 comptes au plus.

**Le prix vient d'une seule règle.** `CreditRules` donne le minimum, le prix conseillé et la
commission. JavaScript met l'affichage à jour, le serveur recalcule et décide.

**Des graphiques sans bibliothèque.** Des barres en HTML et CSS, avec leur valeur écrite, sur
[7, 15 ou 30 jours](energie-et-graphiques.md). Un tableau donne tous les jours. Les deux lisent les mêmes nombres (`PlatformStats`).

**Trois règles ajoutées sur le serveur.** Un avis se relit une seule fois : une page restée
ouverte ne peut plus renverser la décision d'un collègue. Un compte administrateur ne se
supprime pas, comme il ne se suspend pas. Un admin ne change pas son propre rôle : le dernier
admin pourrait sinon fermer l'administration à tout le monde.

## 3. Avant et après

| | Avant | Après |
|---|---|---|
| Poids de l'administration | 211,4 Ko, 10 requêtes | 13,8 Ko, 4 requêtes |
| Poids de l'espace employé | 140,9 Ko, 6 requêtes | 13,8 Ko, 4 requêtes |
| Requêtes vers un autre site | 2 par page, 3 pour l'admin | 0 |
| Boîtes `alert()` et `confirm()` sur ces pages | oui | aucune |
| Tests automatiques | 92 | 112 |

Les totaux et les trois séries par jour ont été comparés avant et après, sur les mêmes données :
identiques. Mesures : [éco-conception](../maquettes/eco-conception.md). Contrôles au clavier et
avec axe : [accessibilité](../maquettes/accessibilite.md).

## 4. Jeu d'essai

Un parcours complet dans Chrome, du compte créé au compte supprimé, joué quatre fois en local :
1440 px sur MySQL 8.0, 390 px sur TiDB v8.5.3, sans JavaScript, et au clavier seul.

| Entrée | Attendu | Obtenu | Écart |
|---|---|---|---|
| Publier à 99 crédits pour 100 km | refus en rouge, saisie gardée | identique | aucun |
| Lieu écrit avec `<i>`, signalement avec `<script>` | affiché comme du texte | identique | aucun |
| Payer, puis rembourser la même réservation | 409 | identique | aucun |
| Suspendre un passager connecté | sa session se ferme | identique | aucun |
| Supprimer un conducteur qui a des trajets | refus expliqué | identique | aucun |
| Créer un employé avec un e-mail déjà pris | refus, saisie gardée sans le mot de passe | identique | aucun |
| 12 pages et 15 actions, avec chaque rôle, avec et sans jeton (195 essais par base) | connexion, 403 ou 400 | identique | aucun |

`checks.sql` à 0 sur les deux bases, aucune erreur 500.

## 5. Écarts voulus avec les maquettes

- **Rôle d'un compte** : « Conducteur » n'est pas proposé, on le devient par une demande
  acceptée. « Administrateur » est proposé, car le code le permet.
- **Confirmations** : ajoutées avant payer, rembourser, accepter, publier un avis et changer un
  rôle.
- **Publier un trajet** : la date et l'heure sont dans un seul champ, et on donne la durée au
  lieu de l'heure d'arrivée. C'est ce que la base enregistre.
- **Statistiques** : « Trajets publiés par jour », car la date comptée est celle de la
  publication.
- **Ajouts** : « Mon compte » et le pied de page, trois filtres de rôle, le bouton « Supprimer
  ce compte », le tableau de tous les jours.
- **Pages non dessinées** : « Employés », « Sans réponse », « Décisions prises » et le tableau de
  bord conducteur reprennent les mêmes composants.

## 6. Ajout de couleur

**Le problème.** Le tableau de bord du conducteur était trop blanc, et chaque trajet avait son
bouton vert. Une liste vide de l'espace employé ne montrait qu'une phrase.

**Le choix.** La même couleur « Repère » `#1e4e79` et les mêmes teintes que côté passager. Les
contrastes sont dans [l'autre fiche](ui-refonte-passager.md#6-ajout-de-couleur) : 5,66:1 au plus bas.

- **Un seul bouton vert** sur le tableau de bord : « Publier un trajet ». « Démarrer » et
  « Arrivée » deviennent des boutons blancs. Le bouton final d'une confirmation reste vert.
- **Des statuts plus précis** : « Prêt à démarrer » avec un passager, « En attente de passagers »
  sans passager, « Sans passager » si l'heure de départ est passée.
- **Une réservation pas encore payée** s'ajoute au statut du trajet, avec son explication.
- **Une liste vide** de l'espace employé mène aux autres listes qui contiennent du travail. Les
  nombres sont ceux du menu. Les décisions prises ne comptent pas : ce n'est pas du travail. Si
  tout est vide, la page dit que tout est à jour.

Aucune règle du serveur n'a changé.

## 7. Limites

- Les jours des statistiques changent à minuit UTC, soit 1 h ou 2 h à Paris.
- Un admin peut retirer le rôle d'un autre admin.
- La liste s'arrête à 50 comptes, sans page suivante : il faut préciser la recherche.
- Pas d'essai avec un lecteur d'écran, ni sur un vrai téléphone.
