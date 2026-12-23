# Besoins d'éco-conception

Une page légère consomme moins de données et s'affiche plus vite sur un téléphone. Pour un service de covoiturage, c'est aussi une question de cohérence.

| Besoin | Objectif | Dans les maquettes |
|---|---|---|
| Poids d'une page | moins de 500 Ko, images comprises | une page de liste : 5 Ko de HTML et 20 Ko de CSS avant compression |
| Requêtes | une feuille de style et un script par page | une seule feuille de style |
| Images | à leur taille d'affichage, en WebP, avec `width` et `height` | une seule photo, sur l'accueil : 73 Ko au lieu de 207 Ko |
| Polices | aucune police externe dans l'application | les maquettes chargent Inter pour le dessin ; l'application utilise la police du système |
| Bibliothèques | aucune | graphiques dessinés en HTML et CSS |
| Données | des listes bornées | une journée de trajets, ou 50 au plus sans date ; historique à paginer |

## Mesures avant et après la refonte

Mesuré le 23 décembre 2026 dans Chrome, en local, en 1440 px, cache vide, avec les mêmes données de démonstration. C'est le poids reçu par le réseau, donc compressé.

| Page | Avant | Après | Requêtes avant | Requêtes après |
|---|---|---|---|---|
| Accueil | 348,4 Ko | 82,3 Ko | 5 | 5 |
| Liste des trajets | 145,8 Ko | 11,9 Ko | 4 | 4 |
| Détail d'un trajet | 145,6 Ko | 11,2 Ko | 4 | 4 |
| Connexion | 147,3 Ko | 10,7 Ko | 6 | 4 |
| Inscription | 148,0 Ko | 11,7 Ko | 5 | 4 |
| Mes trajets | 145,4 Ko | 10,6 Ko | 4 | 4 |
| Mon compte | 146,8 Ko | 11,9 Ko | 4 | 4 |
| Mes trajets, conducteur | 139,5 Ko | 14,0 Ko | 6 | 4 |
| Publier un trajet | 139,2 Ko | 14,0 Ko | 6 | 4 |
| Modifier un trajet | 139,3 Ko | 14,2 Ko | 6 | 4 |
| Espace employé | 140,9 Ko | 13,8 Ko | 6 | 4 |
| Administration, statistiques | 211,4 Ko | 13,8 Ko | 10 | 4 |
| Administration, utilisateurs | même page que les statistiques | 13,5 Ko | - | 4 |

- Avant, chaque page faisait deux requêtes vers un autre site, pour charger Tailwind. L'administration en faisait trois, avec Chart.js. Après, aucune.
- Les quatre requêtes : la page, une feuille de style, un script et l'icône de l'onglet. L'accueil ajoute sa photo.
- L'espace employé et l'administration étaient deux longues pages. Ils sont maintenant découpés :
  chaque page charge seulement sa partie.
- Les pages publiques et passager ont été mesurées avant la refonte des pages internes. La feuille
  de style commune a grandi depuis, d'environ 2 Ko.
- L'ajout de la couleur « Repère » n'apporte ni image, ni police, ni requête. Avec les mêmes données
  avant et après, chaque page modifiée pèse entre 0,7 et 0,9 Ko de plus, et l'accueil 0,6 Ko.
