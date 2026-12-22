# Accessibilité

Cible : niveau AA des WCAG 2.1, la référence du RGAA.

| Exigence | Dans les maquettes |
|---|---|
| Langue | `lang="fr"` sur chaque page |
| Contrastes | texte à 4,5:1 minimum (le plus bas : 4,56:1), bordures de champ à 3:1 minimum (6,87:1 au plus bas) |
| Cibles tactiles | 44 × 44 px minimum pour les liens, boutons et champs ; pour une case, toute la ligne |
| Étiquettes | chaque champ a une étiquette reliée ; les boutons − et + ont un nom |
| Filtres sur téléphone | repliés derrière un bouton « Filtres (4) » de 44 px, qui annonce son état avec `aria-expanded` |
| Focus visible | contour `#1f2937` de 3 px, décalé de 2 px |
| Couleur | un statut s'écrit toujours en mots ; une barre de graphique porte sa valeur |
| Messages | « Solde insuffisant » en `role="alert"`, « Aucun trajet » et « Réservation confirmée » en `role="status"` |
| Double confirmation | fenêtre `role="dialog"`, titrée |
| Structure | un `h1` par écran, `nav`, `main`, `footer`, tableaux avec `scope` |

## Deux changements par rapport aux premiers dessins

- Les bordures de champ passent de `#c9c9c5` (1,6:1) à `#4b5563` : un champ doit se voir.
- Les petits textes de 11 px passent à 12 px, et les graisses se limitent à 400 et 600, comme le dit la charte.

## Ce qui reste à vérifier à la refonte

Les maquettes sont des images et du HTML sans comportement. Il faudra tester sur l'application : le parcours au clavier, l'ouverture des filtres sur téléphone, l'ouverture et la fermeture de la fenêtre de confirmation (focus, touche Échap), la lecture avec NVDA et le zoom à 200 %.
