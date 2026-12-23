# Besoins d'éco-conception

Une page légère consomme moins de données et s'affiche plus vite sur un téléphone. Pour un service de covoiturage, c'est aussi une question de cohérence.

| Besoin | Objectif | Dans les maquettes |
|---|---|---|
| Poids d'une page | moins de 500 Ko, images comprises | une page de liste : 5 Ko de HTML et 18 Ko de CSS avant compression |
| Requêtes | une feuille de style et un script par page | une seule feuille de style |
| Images | à leur taille d'affichage, en WebP, avec `width` et `height` | une seule photo, sur l'accueil : 73 Ko au lieu de 207 Ko |
| Polices | aucune police externe dans l'application | les maquettes chargent Inter pour le dessin ; l'application utilise la police du système |
| Bibliothèques | Chart.js seulement sur les statistiques | graphiques dessinés en HTML et CSS |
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

- Avant, chaque page faisait deux requêtes vers un autre site, pour charger Tailwind. Après, aucune.
- Les quatre requêtes : la page, une feuille de style, un script et l'icône de l'onglet. L'accueil ajoute sa photo.
- Les pages conducteur, employé et admin ne sont pas dans ce tableau : elles chargent encore Tailwind.
