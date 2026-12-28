# Accessibilité

Cible : niveau AA des WCAG 2.1, la référence du RGAA.

| Exigence | Dans les maquettes |
|---|---|
| Langue | `lang="fr"` sur chaque page |
| Contrastes | texte à 4,5:1 minimum (le plus bas : 4,56:1), bordures de champ à 3:1 minimum (6,87:1 au plus bas) |
| Cibles tactiles | 44 × 44 px minimum pour les liens, boutons et champs ; pour une case, toute la ligne |
| Étiquettes | chaque champ a une étiquette reliée ; les boutons − et + ont un nom |
| Filtres sur téléphone | repliés derrière un bouton « Filtres (4) » de 44 px, qui annonce son état avec `aria-expanded` |
| Focus visible | contour `#1f2937` de 3 px, décalé de 2 px ; blanc sur le bloc bleu du solde (8,67:1) |
| Couleur | un statut et une énergie s'écrivent toujours en mots ; une barre de graphique porte sa valeur |
| Messages | « Solde insuffisant » en `role="alert"`, « Aucun trajet » et « Réservation confirmée » en `role="status"` |
| Double confirmation | fenêtre `role="dialog"`, titrée |
| Structure | un `h1` par écran, `nav`, `main`, `footer`, tableaux avec `scope` |

## Deux changements par rapport aux premiers dessins

- Les bordures de champ passent de `#c9c9c5` (1,6:1) à `#4b5563` : un champ doit se voir.
- Les petits textes de 11 px passent à 12 px, et les graisses se limitent à 400 et 600, comme le dit la charte.

## Contrôles sur l'application

### Pages publiques et passager

Le 23 décembre 2026, dans Chrome :

| Contrôle | Résultat |
|---|---|
| Analyse automatique avec axe (WCAG 2.0 à 2.2, A et AA, et bonnes pratiques) | bureau : 0 défaut. Téléphone : 2 alertes, expliquées sous ce tableau |
| Largeur de 320 px et zoom à 200 %, 16 pages | rien ne déborde, 0 défaut |
| Clavier seul, de l'accueil à l'annulation d'une réservation | tout est atteint, avec un focus visible |
| Fenêtre de confirmation | le focus y entre, Échap la ferme et rend le focus au bouton |
| Barre du bas sur téléphone | aucun élément sélectionné au clavier n'est caché dessous |

Les 2 alertes sont des « cibles trop petites » : axe mesure la page sans la faire défiler, et la barre du bas recouvre alors un bouton. En bas de page, l'alerte disparaît.

### Pages conducteur, employé et administration

Le 23 décembre 2026, dans Chrome :

| Contrôle | Résultat |
|---|---|
| axe, mêmes règles : 136 analyses en 1440, 390 et 320 px et avec un zoom de 200 %, confirmations fermées puis ouvertes | 2 alertes à 320 px, sur « Mes trajets » : la même barre du bas. 0 ailleurs |
| Largeur de 320 px et zoom à 200 % | rien ne déborde |
| Clavier seul : publier, démarrer, arriver, annuler, décider, suspendre, changer un rôle | tout est atteint, avec un focus visible |
| Barre du bas sur téléphone | aucun élément sélectionné au clavier n'est caché dessous |
| Tableaux sur téléphone | chaque ligne devient une fiche, chaque valeur garde le nom de sa colonne |
| Graphiques | chaque barre a sa valeur écrite et une phrase pour un lecteur d'écran ; un tableau donne tous les jours |

### Après l'ajout de couleur

Le 23 décembre 2026, dans Chrome, sur « Mes trajets », le tableau de bord conducteur, « Mon compte » et les listes vides de l'espace employé :

| Contrôle | Résultat |
|---|---|
| Couples de couleurs ajoutés | 5,66:1 au plus bas pour du texte |
| axe, mêmes règles : 204 analyses en 1440, 390 et 320 px et avec un zoom de 200 % | 10 alertes à 320 px, toutes sur la barre du bas qui recouvre un bouton. Sans cette barre : 0 |
| Clavier seul, bureau et téléphone : publier, modifier, démarrer, arriver, annuler, valider, signaler, laisser un avis | tout est atteint, avec un focus visible |
| Vision des couleurs simulée dans Chrome, dont les niveaux de gris, sur « Mes trajets » | chaque statut se lit, car il est écrit en mots |

### Énergie visible et graphiques

Le 28 décembre 2026, dans Chrome, sur l'accueil, la liste, le détail et les statistiques :

| Contrôle | Résultat |
|---|---|
| Bord d'un trajet sur la carte blanche | électrique 5,02:1, hybride 3,09:1 (3:1 demandé pour un repère visuel) |
| axe, mêmes règles : 130 analyses en 320, 390, 760 et 1440 px et avec un zoom de 200 % | 0 défaut |
| Filtre au clavier seul | la précision suit la case, le focus reste en place quand les résultats changent |
| Graphiques de 30 jours, valeurs à trois chiffres | aucune superposition, aucun défilement horizontal |
| Deutéranopie et protanopie simulées | les deux bords se distinguent par leur clarté ; le mot reste nécessaire |

### Limites

Un outil automatique ne voit qu'une partie des défauts. **Pas encore fait** : la lecture avec NVDA, un essai sur un vrai téléphone, un audit RGAA complet.
