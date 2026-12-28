# Fiche technique : règles métier et crédits

## 1. Le problème

Les règles étaient dans les contrôleurs, mélangées aux requêtes SQL. Chaque place
coûtait 5 crédits, quel que soit le prix en base. La réservation lisait les
places, puis écrivait dans trois tables sans transaction : deux passagers
pouvaient prendre la dernière place, et un arrêt au milieu laissait une
réservation non payée. Les soldes changeaient sans laisser de trace.

## 2. La solution

Un contrôleur lit la requête, appelle un service, répond. Les règles sont dans
`app/Services`, le SQL dans `app/Models`.

| Classe | Rôle |
|---|---|
| `CreditRules` | Les nombres et les calculs : prix, commission, bonus. Aucun accès à la base. |
| `CarpoolService` | Publier, modifier, réserver, annuler, démarrer, arriver, valider, signaler, décider. |
| `AccountService` | Inscription, changement de rôle par l'administrateur, kilomètres offerts, recharge simulée. |
| `DriverApplicationService` | Demande d'un passager pour devenir conducteur, accord ou refus d'un employé. |
| `VehicleService` | Ajouter ou supprimer un véhicule. |
| `ReviewService` | Avis et note du conducteur. |
| `TripMailer` | Mails aux passagers, après la transaction. |
| `CreditMovement` | Seul endroit qui change un solde : il écrit toujours le mouvement avec. |
| `Transaction` | Ouvre, valide, ou annule tout en cas d'erreur. |
| `Refusal` | Un refus normal (« places restantes : 1 ») avec son code HTTP. |

Les règles :

| Règle | Calcul |
|---|---|
| Prix conseillé | distance / 20, arrondi au-dessus, 5 au minimum |
| Prix autorisé | de 5 au prix conseillé |
| Commission | 2 crédits par place, pris sur le prix |
| Bonus éco | 1 crédit par tranche entière de 20 payés pour une réservation, voiture électrique seulement, rendu par la plateforme, jamais plus que la commission de cette réservation |
| Crédits reçus | 20 à l'inscription, 80 une seule fois (1 600 km offerts), recharge simulée de 10, 20 ou 50 |
| Employé, admin | pas de crédits : ils ne voyagent pas |

## 3. Le trajet d'une réservation

```mermaid
flowchart TD
  A["POST /carpools/12/join"] --> B["Jeton CSRF, compte actif, rôle passager"]
  B --> C["CarpoolService::book ouvre la transaction"]
  C --> D["Verrou sur le trajet, puis sur les deux comptes"]
  D --> E{"À venir ? Places ? Solde ? Pas déjà réservé ?"}
  E -->|"non"| F["Annulation : rien n'est écrit, message et code 4xx"]
  E -->|"oui"| G["Réservation au prix lu en base"]
  G --> H["Places occupées"]
  H --> I["Solde et mouvement"]
  I --> J["Validation : tout apparaît d'un coup"]
```

Les contrôles viennent **après** les verrous. Un deuxième passager attend, puis
lit le nombre de places à jour. Les verrous sont toujours pris dans le même ordre :
le trajet, la réservation, puis les comptes par numéro croissant. Sinon deux
actions pourraient s'attendre l'une l'autre. Le conducteur est verrouillé aussi, car la
réservation écrit son numéro.

Quand le passager valide, une place à 24 crédits se partage ainsi : 22 au conducteur, 2 à la
plateforme. En électrique, la plateforme rend 1 crédit au passager.

## 4. Jeu d'essai de la réservation

Trajet à 24 crédits la place, 3 places. Essais faits par de vraies requêtes HTTP,
sur MySQL 8 puis sur TiDB v8.5.3 avec les `CHECK` ignorées. Les deux donnent les
mêmes résultats.

| Entrée | Attendu | Obtenu | Écart |
|---|---|---|---|
| Solde 100, 2 places | 200, solde 52, 2 places occupées, commission 4 | identique | aucun |
| Même passager, même trajet | 409 « Vous avez déjà réservé ce trajet. » | identique | aucun |
| 2 places, il en reste 1 | 409 « places restantes : 1 », solde inchangé | identique | aucun |
| Solde trop petit | 409, solde inchangé | identique | aucun |
| Places : -1, 0, abc, 1.5, vide | 400, rien d'écrit | identique | aucun |
| Prix à 1 ajouté dans la requête | ignoré, 24 débités | identique | aucun |
| Trajet en cours, terminé, en litige ou annulé | 409 | identique | aucun |
| Son propre trajet, ou compte employé ou admin | 403 | identique | aucun |
| Conducteur, sur le trajet d'un autre | réservation confirmée | identique | aucun |
| Sans session / sans jeton CSRF | 302 vers `/login` / 400 | identique | aucun |
| 10 passagers en même temps, 1 place (5 essais) | 1 réservation, 9 refus | identique | aucun |
| 10 demandes du même passager (5 essais) | 1 réservation, 1 débit | identique | aucun |
| Solde pour 1 trajet, 8 trajets demandés ensemble (5 essais) | 1 réservation, solde jamais négatif | identique | aucun |
| Processus tué après la réservation, après les places ou après le débit | rien n'est écrit | identique | aucun |

Les deux lignes sur le propre trajet et sur le conducteur ont été rejouées le
28 décembre 2026, sur les deux bases. Depuis l'essai d'origine, un conducteur peut
réserver chez un autre ([double-role.md](double-role.md)). Les autres lignes gardent
leur date et leur résultat.

L'ancien code, sur le même TiDB, vendait la dernière place plusieurs fois dans
5 essais sur 5.

## 5. Autres vérifications

- Paiement : au prix figé même si le prix du trajet change ensuite. Il se fait
  maintenant à la validation du passager, voir
  [validation-passager.md](validation-passager.md).
- Kilomètres offerts : 10 activations simultanées, 80 crédits une seule fois.
- Publication : prix hors limites → 400, véhicule d'un autre conducteur → 403.
- Avis : la note suit les avis approuvés, et eux seuls.
- `database/checks.sql` : 0 anomalie après tous ces essais.

## 6. Limites

- La distance est déclarée par le conducteur : personne ne la vérifie, et le prix
  maximum en dépend.
- La recharge est une simulation : aucun paiement, aucune donnée bancaire.
- Un véhicule ne se modifie pas : changer son énergie après une réservation
  donnerait un bonus à tort. On le supprime tant qu'il n'a pas servi.
- L'annulation est arrivée après cette fiche : voir
  [cycle-de-vie-trajet.md](cycle-de-vie-trajet.md).
- Les essais simultanés ont été faits à la main, pas encore par des tests
  automatiques.
