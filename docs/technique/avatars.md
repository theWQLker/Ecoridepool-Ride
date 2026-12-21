# Fiche technique : tranche avatars

Branche `feature/avatars`. Un seul fichier de code change :
`app/templates/profile.twig`.

## 1. Le problème

La page `/profile` affichait la photo de l'utilisateur avec cette balise :

```twig
<img src="https://i.pravatar.cc/100?u={{ user.email }}">
```

Le navigateur du visiteur va chercher l'image chez `i.pravatar.cc`, un service
extérieur. Pour savoir quelle image renvoyer, ce service reçoit l'**adresse
email** de l'utilisateur, en clair dans l'URL. Il reçoit aussi l'adresse IP du
visiteur et l'adresse de la page d'origine (en-tête `Referer`).

Résultat : à chaque affichage du profil, une donnée personnelle part chez un
tiers, sans que l'utilisateur le sache et sans raison valable.

## 2. Le choix fait

L'image distante est remplacée par une **pastille** : un rond vert qui affiche
la première lettre du nom.

```twig
<div aria-hidden="true" class="... rounded-full ...">{{ (user.name|default('?'))|first|upper }}</div>
```

- `default('?')` : si le nom est vide, on affiche `?` au lieu d'un rond vide.
- `first` : la première lettre. Twig gère les accents (« Élodie » donne « É »),
  parce qu'il découpe la chaîne lettre par lettre et non octet par octet.
- `upper` : en majuscule.
- `aria-hidden="true"` : un lecteur d'écran ignore la pastille, car le nom
  complet est lu juste en dessous. Lire « É » puis « Élodie » serait du bruit.

Pourquoi ce choix plutôt qu'un autre :

| Option | Pourquoi non |
|---|---|
| Gravatar, UI Avatars, autre service | Même problème : un tiers reçoit l'email ou le nom. |
| Téléversement d'une photo | Ouvre une faille possible (fichier piégé), demande du stockage. Hors sujet ici. |
| Image générique versionnée | Possible, mais tous les profils se ressemblent. |
| **Initiale calculée par Twig** | Rien ne sort du serveur, aucun fichier, aucune logique nouvelle en PHP. |

Le calcul se fait **côté serveur**, au moment où Twig construit la page. Le
navigateur reçoit du HTML déjà prêt : il n'a rien à télécharger ailleurs.

## 3. Trajet d'une requête

1. Le navigateur demande `GET /profile`.
2. `ProfileController::show` lit l'utilisateur dans MySQL (nom, email, rôle…).
3. Twig rend `profile.twig` : la pastille reçoit la première lettre du nom.
4. Le navigateur affiche la page. Pour l'avatar, **aucune** requête ne part vers
   un autre domaine.

## 4. Le point sécurité et RGPD

- Le RGPD demande de ne traiter que les données **nécessaires** (minimisation,
  art. 5) et encadre les **transferts hors UE** (art. 44). Envoyer un email à un
  service d'images ne répond à aucun besoin du covoiturage.
- La règle à retenir : **une URL qui pointe vers un autre domaine ne doit jamais
  contenir une donnée personnelle** (email, nom, identifiant). Tout ce qui est
  dans une URL finit dans les journaux de ce serveur.
- Vérification faite : page `/profile` rendue en local, utilisateur de test.
  Aucune URL de service d'avatar, aucun email dans un `src` ou un `href`.

## 5. Ce qui reste (hors de cette tranche)

La page charge encore `cdn.tailwindcss.com` (le CSS), et le tableau de bord
admin charge `cdn.jsdelivr.net` (les graphiques). Ces services reçoivent l'IP du
visiteur et la page d'origine, mais pas d'email. À traiter dans une autre
tranche, en servant ces fichiers depuis le projet.
