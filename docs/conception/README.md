# Conception : qui fait quoi, et dans quel ordre

Ces diagrammes décrivent l'application telle qu'elle est codée. Ce qui est prévu
mais pas codé est dans la [présentation des maquettes](../maquettes/README.md).

| Diagramme | Question |
|---|---|
| Cas d'utilisation, ci-dessous | qui peut faire quoi ? |
| Séquence, ci-dessous | dans quel ordre se parlent la page, le code et la base ? |
| [Enchaînement des écrans](../maquettes/enchainement.png) | d'un écran, où peut-on aller ? |
| [Modèles de données](../technique/bdd-schema.md) | que garde la base ? |
| [États d'une réservation](../technique/validation-passager.md) | où sont les crédits du passager ? |

## 1. Cas d'utilisation

![Cas d'utilisation par acteur](cas-utilisation.png)

La flèche à pointe vide veut dire « hérite de » : un conducteur fait tout ce que
fait un passager, donc il réserve aussi, mais pas son propre trajet. Un visiteur
devient passager ou conducteur en créant un compte. Un passager peut demander à
devenir conducteur plus tard, depuis son profil, et un employé accepte ou refuse
([détail](../technique/validation-conducteur.md)). Un conducteur n'a plus cette
demande à faire. L'employé et l'administrateur ne voyagent
pas. Les comptes employés sont créés par l'administrateur.

## 2. Séquence : réserver des places

![Séquence de la réservation](sequence-reservation.png)

Le solde et les places sont relus **après** les verrous. Sinon, deux passagers
pourraient lire « 1 place libre » en même temps et la prendre tous les deux.

<details><summary>Source du diagramme</summary>

```mermaid
sequenceDiagram
  autonumber
  actor P as Passager
  participant N as Navigateur
  participant S as Contrôles (CSRF, session, compte)
  participant C as CarpoolController
  participant M as CarpoolService
  participant B as MySQL
  P->>N: choisit 2 places et confirme le prix
  N->>S: POST /carpools/1/join
  alt jeton CSRF faux ou pas de session
    S-->>N: refus, rien n'est réservé
  else autorisé
    S->>C: demande acceptée
    C->>M: book(trajet, passager, places)
    M->>B: début de transaction
    M->>B: verrouille le trajet, puis les deux comptes
    B-->>M: places libres, prix, solde
    alt plus de place ou solde trop bas
      M->>B: rollback
      M-->>C: refus avec la raison
      C-->>N: 409 et message
    else tout est bon
      M->>B: réservation, places, débit et mouvement
      M->>B: commit
      M-->>C: coût et commission
      C-->>N: réservation confirmée
    end
  end
```

</details>

## 3. Séquence : de l'arrivée au paiement

![Séquence de la validation](sequence-validation.png)

Le conducteur n'est payé que si le passager valide, ou si un employé décide.

<details><summary>Source du diagramme</summary>

```mermaid
sequenceDiagram
  autonumber
  actor D as Conducteur
  actor P as Passager
  actor E as Employé
  participant A as Application
  participant B as MySQL
  participant M as Serveur de mails
  D->>A: Arrivée à destination
  A->>B: trajet terminé, heure d'arrivée, aucun crédit
  A->>M: un mail aux passagers (un échec ne bloque rien)
  alt tout s'est bien passé
    P->>A: valide
    A->>B: verrouille et relit la réservation
    A->>B: gain, commission et bonus dans une transaction
    A-->>P: le conducteur est payé, avis possible
  else il y a eu un problème
    P->>A: signale, avec un commentaire
    A->>B: litige ouvert, crédits toujours retenus
    E->>A: lit le dossier et décide
    A->>B: paie le conducteur ou rembourse le passager
  else pas de réponse après 7 jours
    E->>A: décide à la place du passager
    A->>B: paie le conducteur ou rembourse le passager
  end
```

</details>

## 4. Séquence : devenir conducteur

![Séquence de la demande conducteur](sequence-demande.png)

Seul un passager déjà inscrit passe par là. Une personne qui s'inscrit comme
conducteur l'est tout de suite.

<details><summary>Source du diagramme</summary>

```mermaid
sequenceDiagram
  autonumber
  actor P as Passager
  actor E as Employé
  participant A as Application
  participant B as MySQL
  P->>A: coche l'engagement et envoie son premier véhicule
  A->>B: demande en attente
  alt une demande de ce compte attend déjà
    B-->>A: refus de l'index unique
    A-->>P: déjà une demande en attente
  else première demande en attente
    A-->>P: envoyée, le compte reste passager
    E->>A: vérifie la voiture, la plaque et les places, puis répond
    A->>B: verrouille les comptes et la demande, puis les relit
    alt déjà traitée, compte suspendu ou plaque prise
      A->>B: rollback
      A-->>E: 409 avec la raison
    else acceptée
      A->>B: rôle, date de l'engagement, véhicule et décision dans une transaction
      P->>A: page suivante, menu conducteur
    else refusée avec un motif
      A->>B: décision et motif, le compte ne change pas
      P->>A: lit le motif dans son profil
    end
  end
```

</details>
