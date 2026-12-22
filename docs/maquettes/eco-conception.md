# Besoins d'éco-conception

Une page légère consomme moins de données et s'affiche plus vite sur un téléphone. Pour un service de covoiturage, c'est aussi une question de cohérence.

| Besoin | Objectif | Dans les maquettes |
|---|---|---|
| Poids d'une page | moins de 500 Ko, images comprises | une page de liste : 5 Ko de HTML et 18 Ko de CSS avant compression |
| Requêtes | une feuille de style et un script par page | une seule feuille de style |
| Images | à leur taille d'affichage, en WebP, avec `width` et `height` | une seule photo, sur l'accueil : 73 Ko au lieu de 207 Ko |
| Polices | aucune police externe dans l'application | les maquettes chargent Inter pour le dessin ; l'application utilisera la police du système |
| Bibliothèques | Chart.js seulement sur les statistiques | graphiques dessinés en HTML et CSS |
| Données | des listes bornées | une journée de trajets à la fois, historique à paginer |

Les poids de l'application ne sont pas encore mesurés : ce sera fait à la refonte, avant et après, dans l'onglet Réseau du navigateur.
