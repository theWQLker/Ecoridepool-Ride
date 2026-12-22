# Fiche technique : validation par le passager

## 1. Le problème

- Le conducteur était payé dès qu'il clôturait son trajet, avant tout avis du
  passager.
- Un signalement n'avait pas de motif et ne changeait aucun crédit : l'employé
  cliquait sur « résoudre » sans rien décider.
- Personne n'était prévenu de l'arrivée ni d'une annulation.

Maintenant, les crédits du passager restent retenus jusqu'à sa réponse. S'il
signale un problème, un employé décide.

## 2. Les états d'une réservation

```mermaid
stateDiagram-v2
  state "Retenue (accepted)" as accepted
  state "À valider (accepted + heure d'arrivée)" as arrivee
  state "Payée (completed)" as completed
  state "Signalée (disputed)" as disputed
  state "Remboursée (refunded)" as refunded
  state "Annulée (canceled)" as canceled
  [*] --> accepted : le passager réserve et paie
  accepted --> canceled : passager ou conducteur, avant le départ
  accepted --> arrivee : le conducteur indique l'arrivée
  arrivee --> completed : le passager valide
  arrivee --> disputed : le passager signale, commentaire obligatoire
  arrivee --> completed : un employé paie, après 7 jours sans réponse
  arrivee --> refunded : un employé rembourse, après 7 jours sans réponse
  disputed --> completed : un employé paie
  disputed --> refunded : un employé rembourse
```

Le trajet, lui, est `completed` à l'arrivée, `disputed` dès qu'un signalement est
ouvert, puis `resolved` quand il n'en reste aucun.

## 3. Les règles

| Action | Qui | Effet sur les crédits |
|---|---|---|
| Arrivée à destination | le conducteur du trajet, une fois | aucun |
| « Tout s'est bien passé » | le passager, pour sa réservation | conducteur payé, commission, bonus électrique |
| « Il y a eu un problème » | le passager, commentaire de 500 caractères au plus | aucun |
| Payer le conducteur | un employé | comme une validation |
| Rembourser le passager | un employé | tout est rendu, commission comprise |

- Une réponse est définitive, une décision aussi. Chacune porte sur **une**
  réservation : les autres passagers du trajet ne sont pas concernés.
- Après 7 jours sans réponse, la réservation apparaît chez l'employé. C'est une
  condition dans la requête qui affiche la page, il n'y a pas de tâche planifiée. Le
  passager peut encore répondre tant qu'aucun employé n'a décidé.
- Un employé ne décide pas pour un trajet auquel il a participé.
- L'avis est possible quand le conducteur a été payé, pas après un remboursement.
- Les noms et les adresses mail ne sont lus que pour l'espace employé.

**Payer une seule fois.** La réservation est verrouillée puis relue dans la
transaction. Une deuxième demande attend, puis trouve un autre statut : 409.

**L'ordre des verrous.** Toujours le trajet, la réservation, puis les comptes par
numéro croissant (`User::lockBalances`). Avant, on verrouillait le passager puis
le conducteur. Une réservation écrit aussi le numéro du conducteur, une clé
étrangère : la base verrouille alors son compte. Deux actions pouvaient
s'attendre l'une l'autre, et l'une finissait en erreur 500.

Code : `app/Services/CarpoolService.php` (`arrive`, `validate`, `report`,
`decide`).

## 4. Les mails

Les passagers reçoivent un mail à l'arrivée et quand le conducteur annule.
`app/Services/TripMailer.php` l'envoie avec PHPMailer.

- **Après la transaction** : un serveur lent garderait les verrous, et un mail
  parti ne s'annule pas.
- **Un échec ne bloque rien** : l'action reste faite. Le journal garde le numéro
  de réservation et la raison, sans adresse.
- **3 secondes d'attente**, puis abandon au premier silence du serveur.
- **Copie cachée** : un passager ne voit pas l'adresse des autres.
- **Sans `MAIL_HOST`**, l'application marche et n'envoie rien.

En local, les mails se lisent sur <http://localhost:8025> (Mailpit). Réglages en
ligne : [deploiement.md](../deploiement.md), section 2.

## 5. La migration

`database/migration-validation-passager.sql` ajoute le statut `refunded` et trois
colonnes (commentaire, employé, date de décision) à une base déjà remplie.

`disputed` change de sens. Avant, le conducteur était déjà payé. Une nouvelle
décision l'aurait payé deux fois. Les anciens litiges qui ont un gain
enregistré sont donc fermés, « conducteur payé », sans bouger un crédit.

| Situation | Résultat |
|---|---|
| Migration avant le code | sans risque : l'ancien code marche sur la nouvelle base |
| Code avant la migration | l'espace employé répond 500, signaler échoue |
| Litige ouvert par l'ancien code après la migration | le nouveau code refuse de décider (409), relancer le script le ferme |
| Script arrêté au milieu | on le relance : chaque étape regarde si elle est faite |
| Script lancé deux fois | rien ne change |

Procédure complète : [deploiement.md](../deploiement.md), section 10.

## 6. Jeu d'essai

Vraies requêtes HTTP sur un clone neuf, avec MySQL 8 et TiDB v8.5.3 (`CHECK`
ignorées, puis activées comme en ligne). Mêmes résultats partout.

| Entrée | Attendu | Obtenu | Écart |
|---|---|---|---|
| Arrivée | trajet terminé, aucun mouvement | identique | aucun |
| Validation, 1 place à 24 en électrique | conducteur +22, plateforme +2, bonus 1 | identique | aucun |
| Signalement avec commentaire | aucun mouvement, visible par l'employé | identique | aucun |
| Commentaire vide / 501 caractères | 400 | identique | aucun |
| Commentaire avec du HTML | affiché comme du texte | identique | aucun |
| L'employé paie / rembourse | +22 au conducteur / +24 au passager | identique | aucun |
| Répondre ou décider deux fois | 409, soldes inchangés | identique | aucun |
| Répondre avant l'arrivée | 409 | identique | aucun |
| Réservation d'un autre / inconnue | 403 / 404 | identique | aucun |
| Décider sans être employé | 403 | identique | aucun |
| Sans jeton CSRF | 400 | identique | aucun |
| Sans réponse depuis 6 jours et 23 heures / 7 jours | absente et 409 / visible, décision possible | identique | aucun |
| Deux signalements, un seul décidé | trajet toujours en litige | identique | aucun |

Demandes simultanées, 20 essais ou plus par base :

| Entrée | Attendu | Obtenu | Écart |
|---|---|---|---|
| 6 validations de la même réservation | 1 paiement, 5 refus | identique | aucun |
| Valider et signaler | une seule réponse gardée | identique | aucun |
| Un employé paie, un autre rembourse | une seule décision | identique | aucun |
| 6 passagers du même trajet valident | 6 paiements | identique | aucun |
| A conduit B, B conduit A, payés ensemble | aucun blocage | identique | aucun |
| Payer, réserver et noter en même temps | aucun blocage | identique | aucun |

Le dernier essai échoue en 500 si la réservation ne verrouille plus que le
passager, comme avant : il détecte bien le problème.

Mails, les pannes sur MySQL seulement :

| Entrée | Attendu | Obtenu | Écart |
|---|---|---|---|
| Arrivée, annulation | un mail, seulement aux passagers concernés | identique | aucun |
| Serveur éteint, introuvable ou qui refuse | action faite, erreur au journal sans adresse | identique, moins de 0,2 s | aucun |
| Serveur qui ne répond pas, 8 passagers | action faite, attente courte | 23 s au premier essai, 3 s après correction | corrigé |
| Certificat non reconnu, ou serveur sans TLS | rien n'est envoyé | identique | aucun |
| `MAIL_HOST` absent | action faite, rien au journal | identique | aucun |

`database/checks.sql` à 0 après tous ces essais, sur chaque base.

## 7. Limites

- Pas de remboursement partiel.
- Un mail perdu n'est pas renvoyé. Le passager voit la même information dans ses
  trajets.
- La date du signalement n'est pas gardée, seulement celle de la décision.
- Le passager n'est pas prévenu par mail de la décision : il la lit dans ses
  trajets.
- Un conducteur peut indiquer l'arrivée trop tôt. Il n'y gagne rien : le passager
  peut signaler.
- Les essais simultanés sont lancés à la main, pas encore par des tests
  automatiques.
