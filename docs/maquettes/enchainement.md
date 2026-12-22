# Enchaînement des écrans

Ces deux schémas montrent quel écran mène à quel autre, selon le rôle. Ils partent des routes réelles de `app/routes.php` et des redirections de `public/js/login.js`. Les trois écrans maquettés sont encadrés en gras.

- Le **schéma 1** suit le visiteur et le passager : de l'accueil à la réservation, puis au suivi des trajets.
- Le **schéma 2** montre l'aiguillage après la connexion : chaque rôle arrive sur son propre espace.

Légende : cadre gras = écran maquetté ; pointillé gris = état d'un écran (pas une page) ; pointillé rouge = prévu par le sujet mais absent du code aujourd'hui ; pointillé noir fin = renvoi vers l'autre schéma.

## Schéma 1 : visiteur et passager

![Parcours du visiteur et du passager](enchainement-1-parcours.png)

```mermaid
flowchart TB
  classDef maquette stroke:#1C2421,stroke-width:3px,fill:#E8F3EC,color:#1C2421
  classDef ecran stroke:#76817C,fill:#FFFFFF,color:#1C2421
  classDef etat stroke:#76817C,stroke-dasharray:4,fill:#F4F6F5,color:#1C2421
  classDef absent stroke:#9B1C1C,stroke-dasharray:4,fill:#FFFFFF,color:#9B1C1C

  subgraph PUBLIC["Pages publiques : tous les rôles"]
    direction TB
    ACC["Accueil<br/>/"]
    LISTE["1 · Covoiturages<br/>recherche et filtres<br/>/carpools"]
    VIDE["Aucun résultat :<br/>date la plus proche<br/>(état de la liste)"]
    DETAIL["2 · Détail d'un trajet<br/>/carpools/{id}"]
    LEGAL["Mentions légales<br/>/legal"]
    CONTACT["Contact<br/>(page absente)"]
  end

  subgraph VISITEUR["Visiteur"]
    direction TB
    LOGIN["Connexion<br/>/login"]
    REG["Inscription<br/>/register"]
  end

  subgraph PASSAGER["Passager connecté"]
    direction TB
    DIALOG["Fenêtre de confirmation<br/>(dans le détail)"]
    OK["Réservation confirmée<br/>(état du détail)"]
    RIDES["3 · Mes trajets<br/>/rides"]
    AVIS["Noter le conducteur<br/>/review/{id}"]
    SIGNAL["Problème signalé<br/>POST /dispute/{id}"]
    ANNUL["Annuler sa participation<br/>(route à brancher)"]
    PROFIL["Profil<br/>/profile"]
  end

  ACC -->|Rechercher| LISTE
  ACC -->|pied de page| LEGAL
  ACC -.->|menu| CONTACT
  LISTE -->|0 trajet trouvé| VIDE
  VIDE -->|Voir la date proposée| LISTE
  LISTE -->|Voir le détail| DETAIL

  DETAIL -->|"Participer, non connecté"| LOGIN
  LOGIN -->|Créer un compte| REG
  REG -->|Se connecter| LOGIN
  LOGIN -->|"rôle passager<br/>(autres rôles : schéma 2)"| ACC

  DETAIL -->|"Participer, connecté"| DIALOG
  DIALOG -->|Revenir au trajet| DETAIL
  DIALOG -->|Confirmer et payer| OK
  OK -->|Voir mes trajets| RIDES
  RIDES -->|Valider et noter| AVIS
  RIDES -->|Signaler un problème| SIGNAL
  RIDES -.->|Annuler| ANNUL
  RIDES -->|Compte| PROFIL

  class LISTE,DETAIL,RIDES maquette
  class ACC,LEGAL,LOGIN,REG,AVIS,PROFIL ecran
  class DIALOG,OK,VIDE,SIGNAL etat
  class CONTACT,ANNUL absent
```

## Schéma 2 : aiguillage par rôle après la connexion

![Espaces du conducteur, de l'employé et de l'administrateur](enchainement-2-roles.png)

```mermaid
flowchart LR
  classDef ecran stroke:#76817C,fill:#FFFFFF,color:#1C2421
  classDef etat stroke:#76817C,stroke-dasharray:4,fill:#F4F6F5,color:#1C2421
  classDef renvoi stroke:#1C2421,stroke-dasharray:2,fill:#FFFFFF,color:#4A5550

  LOGIN["Connexion<br/>/login"] --> ROLE{"Rôle du compte"}
  ROLE -->|passager| ACC["Accueil /<br/>(suite : schéma 1)"]
  ROLE -->|conducteur| DRIVER
  ROLE -->|employé| EMP
  ROLE -->|administrateur| ADM

  subgraph CONDUCTEUR["Conducteur"]
    direction TB
    DRIVER["Tableau conducteur<br/>/driver/dashboard"]
    CREATE["Proposer un trajet<br/>/driver/carpools/create"]
    COURSE["Trajet en cours<br/>(état du tableau)"]
    DRIVER -->|Proposer| CREATE
    CREATE -->|Publier| DRIVER
    DRIVER -->|"Démarrer<br/>POST .../start"| COURSE
    COURSE -->|"Arrivée<br/>POST .../complete"| DRIVER
  end

  subgraph EMPLOYE["Employé"]
    direction TB
    EMP["Espace employé<br/>avis à valider, litiges<br/>/employee"]
    LITIGE["Détail d'un litige<br/>/employee/dispute/{id}"]
    EMP -->|Consulter un litige| LITIGE
    LITIGE -->|Résoudre| EMP
  end

  subgraph ADMIN["Administrateur"]
    direction TB
    ADM["Espace admin<br/>comptes, création d'employé,<br/>suspension, 2 graphiques<br/>/admin"]
  end

  PROFIL["Profil d'un passager<br/>(schéma 1)"] -->|"Devenir conducteur<br/>POST /register-driver"| DRIVER
  SIGNAL["Problème signalé<br/>par un passager (schéma 1)"] -->|apparaît dans| EMP

  class ACC,PROFIL,SIGNAL renvoi
  class LOGIN,DRIVER,CREATE,EMP,LITIGE,ADM ecran
  class COURSE etat
  style ROLE fill:#FFFFFF,stroke:#1C2421,color:#1C2421
```

## Lecture

- **Visiteur** : il cherche et consulte librement. « Participer » le renvoie vers la connexion.
- **Passager** (rôle `user`) : après la connexion, il arrive sur l'accueil. Le parcours principal est accueil, liste, détail, fenêtre de confirmation, réservation confirmée, mes trajets.
- **Conducteur** (rôle `driver`) : la connexion l'envoie sur son tableau de bord, d'où il propose un trajet, le démarre puis le termine. Il garde l'accès à la recherche par le menu.
- **Employé** : la connexion l'envoie sur l'espace employé, où arrivent les avis à valider et les problèmes signalés par les passagers.
- **Administrateur** : la connexion l'envoie sur l'espace admin. L'accueil le redirige aussi vers `/admin`.

La fenêtre de confirmation et l'état « réservation confirmée » ne sont pas des pages : ils s'affichent dans l'écran du détail, sans rechargement.

## Régénérer les images

```bash
NODE_PATH=<dossier contenant playwright-core>/node_modules node docs/maquettes/source/outils/capture.cjs enchainement
```

Le script lit les blocs Mermaid de ce fichier : chaque schéma n'a qu'une source.
