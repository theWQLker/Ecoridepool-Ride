"""Écrit les pages HTML des maquettes dans docs/maquettes/source/.

Le menu, le pied de page et le logo ne sont écrits qu'ici : ils sont donc
identiques sur tous les écrans.
Lancer depuis la racine du dépôt : python docs/maquettes/source/outils/generer.py
"""
from datetime import date, timedelta
from pathlib import Path

SOURCE = Path(__file__).resolve().parents[1]

FEUILLE = (
    '<svg width="20" height="20" viewBox="0 0 24 24" aria-hidden="true">'
    '<path d="M20 4c0 9-5.5 14-12 14-1.2 0-2.3-.2-3.3-.5C6.5 10 12 6 20 4z" fill="#15803d"/>'
    '<path d="M4 20c2-5 5.5-8.5 10-10.5" stroke="#15803d" stroke-width="1.6" fill="none" stroke-linecap="round"/></svg>'
)
LOGO = f'<a class="logo" href="10-accueil.html">{FEUILLE}EcoRide</a>'
FLECHE = ('<svg width="16" height="16" viewBox="0 0 24 24" aria-hidden="true" fill="none" stroke="#4b5563" '
          'stroke-width="2" stroke-linecap="round"><path d="M9 5l7 7-7 7"/></svg>')


def icone(chemin):
    return ('<svg width="20" height="20" viewBox="0 0 24 24" aria-hidden="true" fill="none" stroke="currentColor" '
            f'stroke-width="2" stroke-linecap="round">{chemin}</svg>')


ICONES = {
    "Recherche": icone('<circle cx="11" cy="11" r="7"/><path d="M20 20l-4-4"/>'),
    "Mes trajets": icone('<rect x="4" y="5" width="16" height="15" rx="2"/><path d="M8 3v4M16 3v4M4 11h16"/>'),
    "Compte": icone('<circle cx="12" cy="8" r="4"/><path d="M5 20c1.5-3.5 4-5 7-5s5.5 1.5 7 5"/>'),
}


def ecrire(nom, titre, corps, classe=""):
    html = f"""<!doctype html>
<html lang="fr">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>{titre} | EcoRide</title>
<link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;600&display=swap" rel="stylesheet">
<link href="css/maquettes.css" rel="stylesheet">
<script src="wireframe.js"></script>
</head>
<body class="{classe}">
{corps}
</body>
</html>
"""
    (SOURCE / nom).write_text(html, encoding="utf-8", newline="\n")


def public(contenu, actif="", compte="Mon compte", onglet="Recherche", apres=""):
    """Gabarit des écrans publics et passager : menu et pied de page communs."""
    liens = [("Accueil", "10-accueil.html"), ("Covoiturages", "01-liste.html"),
             ("Mes trajets", "15-mes-trajets.html"), ("Contact", "#contact"),
             (compte, "16-mes-credits.html" if compte == "Mon compte" else "#connexion")]
    menu = "".join(f'<a href="{u}"{" aria-current=page" if t == actif else ""}>{t}</a>' for t, u in liens)
    basse = "".join(
        f'<a href="{u}"{" aria-current=page" if t == onglet else ""}>{ICONES[t]}<span>{t}</span></a>'
        for t, u in [("Recherche", "01-liste.html"), ("Mes trajets", "15-mes-trajets.html"), ("Compte", "16-mes-credits.html")])
    return f"""<div class="page">
<header class="entete">{LOGO}
<nav class="menu" aria-label="Navigation principale">{menu}</nav>
<a class="lien-compte" href="#compte">{compte}</a></header>
<main>{contenu}</main>
<footer class="pied" id="contact"><span>EcoRide, covoiturage entre villes</span>
<a href="mailto:contact@ecoride.com">contact@ecoride.com</a><a href="#mentions">Mentions légales</a></footer>
<nav class="barre-basse" aria-label="Navigation mobile">{basse}</nav>
</div>{apres}"""


# ---------------------------------------------------------------- 01 Liste
def barre_recherche(date, classe):
    champs = [("dep", "Départ", "Lyon", ""), ("arr", "Arrivée", "Paris", ""),
              ("dat", "Date", date, ""), ("pla", "Places", "1", " courte")]
    cellules = "".join(
        f'<div class="cellule{c}"><label for="{i}">{t}</label><input id="{i}" type="text" value="{v}"></div>'
        for i, t, v, c in champs)
    return f'<form class="recherche" role="search">{cellules}<button type="button" class="bouton {classe}">Rechercher</button></form>'


def resume(date):
    return f"""<div class="carte resume"><div><b>Lyon → Paris</b><div class="petit sec">{date} · 1 place</div></div>
<button type="button" class="bouton">Modifier</button></div>"""


# Sur téléphone, les filtres sont repliés derrière un bouton ; le bureau les montre toujours.
FILTRES = """<div class="filtres">
<button type="button" class="bouton filtres-bouton" aria-expanded="false" aria-controls="panneau">Filtres (4)</button>
<div class="contenu" id="panneau">
<h2>Filtres</h2>
<div class="ecologique"><label class="case"><input type="checkbox" checked>Écologique, hybrides compris</label>
<label class="case sous-case"><input type="checkbox">sans les hybrides</label></div>
<div class="champ"><label for="prix">Prix maximum (crédits)</label><input id="prix" type="text" inputmode="numeric" value="24"></div>
<div class="champ"><label for="duree">Durée maximale</label><select id="duree"><option>6 h</option></select></div>
<div class="champ"><label for="note">Note minimale</label><select id="note"><option>4 sur 5</option></select></div>
<p class="petit sec">Les résultats changent dès que vous modifiez un filtre.</p>
<a class="lien effacer" href="01-liste.html">Effacer les filtres</a>
</div></div>"""


def avatar(nom):
    return f'<span class="avatar" aria-hidden="true">{nom[0]}{nom.split()[-1][0]}</span>'


def trajet(heure, arrivee, duree, conducteur, note, voiture, energie, places, prix, complet=False):
    balise = "div" if complet else 'a href="02-detail.html"'
    fin = "div" if complet else "a"
    # Le bord gauche montre l'énergie, toujours écrite aussi en mots.
    bord = {"électrique": " electrique", "hybride": " hybride"}.get(energie, "")
    dispo = '<span class="places rouge">Complet</span>' if complet else f'<span class="places">{places} places libres</span>'
    return f"""<{balise} class="trajet{bord}">
<span class="heure">{heure}<span>{arrivee}</span></span>
<span class="route">Lyon → Paris<span>Durée {duree}</span></span>
<span class="conducteur">{avatar(conducteur)}{conducteur} · {note}</span>
<span class="energie">{voiture}, {energie}</span>
{dispo}
<span class="prix">{prix}<span>crédits</span></span>
{"" if complet else FLECHE}
</{fin}>"""


liste = (barre_recherche("mar. 12/01/2027", "principal") + resume("Mar. 12 janvier 2027") + '<div class="colonnes">' + FILTRES +
         '<section class="resultats" aria-labelledby="t"><h1 id="t">3 trajets Lyon → Paris</h1>'
         '<p class="intro">Mardi 12 janvier 2027 · dont 1 complet · du plus tôt au plus tard</p>'
         '<p class="legende" aria-hidden="true"><span>électrique</span><span class="hybride">hybride</span></p>'
         + trajet("08:00", "13:15", "5 h 15", "Karim B.", "4,8", "Renault Zoe", "électrique", 3, 24)
         + trajet("11:30", "16:15", "4 h 45", "Sofia R.", "4,5", "Toyota Yaris", "hybride", 2, 22)
         + trajet("17:00", "22:00", "5 h 00", "Nadia T.", "4,3", "Peugeot e-208", "électrique", 0, 24, True)
         + '</section></div>')
ecrire("01-liste.html", "Trajets Lyon → Paris", public(liste, "Covoiturages"))
ouverts = liste.replace('class="filtres"', 'class="filtres ouvert"').replace('aria-expanded="false"', 'aria-expanded="true"')
ecrire("01c-liste-filtres.html", "Filtres des trajets", public(ouverts, "Covoiturages"))

aucun = (barre_recherche("lun. 11/01/2027", "") + resume("Lun. 11 janvier 2027") + '<div class="colonnes">' + FILTRES +
         '<section class="resultats"><div class="carte vide" role="status"><h1>Aucun trajet Lyon → Paris le lundi 11 janvier</h1>'
         '<p class="sec">La date la plus proche avec des places est le mardi 12 janvier : 2 trajets avec vos filtres.</p>'
         '<a class="bouton principal" href="01-liste.html">Voir le mardi 12 janvier</a></div></section></div>')
ecrire("01b-liste-aucun.html", "Aucun trajet", public(aucun, "Covoiturages"))


# ---------------------------------------------------------------- 02 Détail
def detail(etat):
    if etat == "solde":
        montants = ('<div><dt>Votre solde</dt><dd>18 crédits</dd></div>'
                    '<div><dt>Il vous manque</dt><dd class="rouge">6 crédits</dd></div>')
        action = ('<p class="rouge petit" role="alert">Solde insuffisant : ce trajet coûte 24 crédits.</p>'
                  '<a class="bouton principal large" href="16-mes-credits.html">Recharger</a>')
    else:
        montants = ('<div><dt>Votre solde</dt><dd>98 crédits</dd></div>'
                    '<div><dt>Solde après réservation</dt><dd>74 crédits</dd></div>')
        classe = "principal" if etat == "" else ""
        action = (f'<button type="button" class="bouton {classe} large">Participer pour 24 crédits</button>'
                  '<p class="petit sec">Rien n\'est débité avant votre confirmation.</p>')
    contenu = f"""<div class="detail">
<div class="tete"><a class="lien" href="01-liste.html">← Retour aux résultats</a>
<h1>Lyon → Paris, mardi 12 janvier</h1></div>
<section class="carte parcours" aria-label="Horaires"><ul class="etapes">
<li><b>08:00</b><span>Lyon Part-Dieu<br><span class="petit sec">Parvis de la gare</span></span></li>
<li><b>13:15</b><span>Paris, porte d'Orléans<br><span class="petit sec">Arrivée prévue</span></span></li></ul>
<p class="petit sec">465 km · 5 h 15, une pause recharge comprise</p></section>
<section class="carte reserver" aria-labelledby="r"><h2 id="r" class="masque">Réserver</h2>
<p><span class="gros">24</span> <span class="sec">crédits par place</span></p>
<div class="compteur"><label for="nb">Nombre de places (3 libres)</label><span class="valeurs">
<button type="button" class="bouton" aria-label="Retirer une place">−</button><input id="nb" type="text" inputmode="numeric" value="1">
<button type="button" class="bouton" aria-label="Ajouter une place">+</button></span></div>
<dl class="lignes"><div><dt>Total</dt><dd>24 crédits</dd></div>{montants}</dl>{action}</section>
<div class="infos">
<section class="carte"><h2>Conducteur</h2><dl class="lignes"><div><dt>Nom</dt><dd class="avec-avatar">{avatar("Karim B.")}Karim B.</dd></div>
<div><dt>Note</dt><dd>4,8 sur 5 (12 avis)</dd></div></dl></section>
<section class="carte"><h2>Véhicule</h2><dl class="lignes"><div><dt>Modèle</dt><dd>Renault Zoe</dd></div>
<div><dt>Énergie</dt><dd>Électrique</dd></div><div><dt>Bonus éco</dt><dd>1 crédit rendu après le trajet</dd></div></dl></section>
<section class="carte preferences"><h2>Préférences</h2><dl class="lignes"><div><dt>Tabac</dt><dd>Non fumeur</dd></div>
<div><dt>Musique</dt><dd>Jazz, volume bas</dd></div><div><dt>Discussion</dt><dd>Selon l'envie</dd></div></dl></section>
<section class="carte avis"><h2 class="derniers">Derniers avis</h2><ul>
<li><b>5 sur 5</b> · Emma V., le 6 janvier<p>Conduite calme, départ à l'heure.</p></li>
<li><b>4 sur 5</b> · Lucas N., le 28 décembre<p>Voiture propre, petit retard annoncé à l'avance.</p></li></ul></section>
</div></div>"""
    fenetre = ""
    if etat == "double":
        fenetre = """<div class="voile"><div class="fenetre" role="dialog" aria-modal="true" aria-labelledby="c">
<h2 id="c">Confirmer la réservation ?</h2><p class="sec petit">Lyon → Paris, mardi 12 janvier à 08:00 · 1 place</p>
<dl class="lignes"><div><dt>Crédits débités</dt><dd>24</dd></div><div><dt>Il vous restera</dt><dd>74 crédits</dd></div></dl>
<a class="bouton principal large" href="03-confirmation.html">Confirmer et payer 24 crédits</a>
<button type="button" class="bouton large">Revenir au trajet</button></div></div>"""
    return public(contenu, "Covoiturages", apres=fenetre)


ecrire("02-detail.html", "Lyon → Paris, 12 janvier", detail(""))
ecrire("02b-detail-double-confirmation.html", "Confirmer la réservation", detail("double"))
ecrire("02c-detail-solde-insuffisant.html", "Solde insuffisant", detail("solde"))

# ---------------------------------------------------------------- 03 Confirmation
confirmation = """<div class="centre">
<div class="coche"><svg width="24" height="24" viewBox="0 0 24 24" aria-hidden="true" fill="none" stroke="#ffffff" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round"><path d="M5 12.5l4.5 4.5L19 7.5"/></svg></div>
<p class="sec" style="margin-top:16px" role="status">Réservation confirmée</p>
<h1 class="date">Mar. 12 janv.<br>08:00</h1>
<p class="sec" style="font-size:19px;margin-top:8px">Lyon → Paris</p>
<dl class="carte lignes"><div><dt>Conducteur</dt><dd>Karim B. · 4,8 sur 5</dd></div>
<div><dt>Véhicule</dt><dd>Renault Zoe, électrique</dd></div><div><dt>Rendez-vous</dt><dd>Lyon Part-Dieu</dd></div>
<div><dt>Places</dt><dd>1</dd></div><div><dt>Crédits débités</dt><dd>24</dd></div>
<div><dt>Il vous reste</dt><dd>74 crédits</dd></div></dl>
<a class="bouton principal large" href="15-mes-trajets.html">Voir mes trajets</a></div>"""
ecrire("03-confirmation.html", "Réservation confirmée", public(confirmation, "Covoiturages"))

# ---------------------------------------------------------------- Accueil
champs = [("dep", "Départ", 'placeholder="Ville de départ"'), ("arr", "Arrivée", 'placeholder="Ville d\'arrivée"'),
          ("dat", "Date", 'placeholder="jj/mm/aaaa"'), ("pla", "Places", 'value="1"')]
grille = "".join(f'<div class="cellule"><label for="{i}">{t}</label><input id="{i}" type="text" {a}></div>' for i, t, a in champs)
accueil = f"""<div class="hero"><div>
<h1>Partagez la route<br>et le prix du plein.</h1>
<p class="chapeau">Des trajets entre villes avec des conducteurs notés par leurs passagers. Filtrez les voitures électriques ou hybrides.</p>
<form class="groupe" role="search"><div class="grille">{grille}</div>
<button type="button" class="bouton principal">Rechercher un trajet</button></form></div>
<img src="img/accueil.webp" width="560" height="420" alt="Une voiture sur une avenue arborée, à côté d'une piste cyclable"></div>
<div class="atouts"><div><h2>Moins cher que seul</h2><p>Vous payez en crédits, fixés à l'avance, sans surprise à l'arrivée.</p></div>
<div><h2>Conducteurs notés</h2><p>Chaque avis est relu par l'équipe avant d'être publié.</p></div>
<div><h2>L'électrique récompensé</h2><p>En voiture électrique, 5 % des crédits utilisés vous sont rendus après le trajet.</p></div></div>"""
ecrire("10-accueil.html", "Covoiturage entre villes", public(accueil, "Accueil", compte="Connexion"), "blanc")


# ---------------------------------------------------------------- Espaces internes
def espace(liens, actif, qui, role, contenu):
    nav = "".join(
        f'<a href="{u}"{" aria-current=page" if t == actif else ""}>{t}<span>{n}</span></a>' for t, u, n in liens)
    return f"""<div class="espace"><nav class="cote" aria-label="Espace interne">{LOGO}{nav}
<div class="qui"><b>{qui}</b><div class="sec">{role}</div></div></nav>
<main class="travail">{contenu}</main></div>"""


EMPLOYE = [("Conducteurs à valider", "18-conducteurs-a-valider.html", 2), ("Litiges ouverts", "11-litiges.html", 4), ("Sans réponse", "#sans-reponse", 1), ("Avis à relire", "12-avis.html", 2), ("Décisions prises", "#decisions", 1)]
ADMIN = [("Statistiques", "14-statistiques.html", ""), ("Utilisateurs", "13-utilisateurs.html", 11), ("Employés", "#employes", 2)]
OUVERT = '<span class="attente"><span class="pastille"></span>Ouvert</span>'

litiges = [("Strasbourg → Nancy", "lun. 4 janv.", "Marc D.", "Hugo P."), ("Nantes → Tours", "mar. 5 janv.", "Nadia T.", "Emma V."),
           ("Paris → Lille", "mer. 6 janv.", "Karim B.", "Lucas N."), ("Nice → Marseille", "ven. 8 janv.", "Sofia R.", "Emma V.")]
lignes = "".join(
    f'<tr{" class=choisie" if i == 0 else ""}><th scope="row"><a href="#litige-{i}">{t}</a></th><td>{d}</td><td>{c}</td><td>{p}</td><td>{OUVERT}</td></tr>'
    for i, (t, d, c, p) in enumerate(litiges))
ecrire("11-litiges.html", "Litiges ouverts", espace(EMPLOYE, "Litiges ouverts", "Julie F.", "Employée", f"""
<section><h1>Litiges ouverts</h1><p class="intro">Le plus ancien en premier. Les crédits restent retenus jusqu'à votre décision.</p>
<table><thead><tr><th scope="col">Trajet</th><th scope="col">Date</th><th scope="col">Conducteur</th><th scope="col">Signalé par</th><th scope="col">Statut</th></tr></thead>
<tbody>{lignes}</tbody></table></section>
<aside class="carte"><p class="attente petit"><span class="pastille"></span>Litige ouvert</p>
<h2 style="font-size:20px;margin-top:8px">Strasbourg → Nancy</h2><p class="petit sec">Covoiturage n° 14, lun. 4 janv.<br>Départ 08:00, arrivée 10:25</p>
<dl class="lignes" style="margin-top:10px"><div><dt>Conducteur</dt><dd>Marc D.<br>marc.d@exemple.fr</dd></div>
<div><dt>Signalé par</dt><dd>Hugo P.<br>hugo.p@exemple.fr</dd></div><div><dt>Crédits retenus</dt><dd>8</dd></div></dl>
<p class="petit sec" style="margin:12px 0 6px">Message du passager</p>
<blockquote>Le conducteur est parti 40 minutes en retard sans prévenir.</blockquote>
<p class="petit sec" style="margin:14px 0 8px">Votre décision est définitive.</p>
<button type="button" class="bouton principal large">Payer le conducteur</button>
<button type="button" class="bouton large" style="margin-top:8px">Rembourser le passager</button>
<a class="lien" href="02-detail.html">Voir le trajet</a></aside>"""))

demandes = [("Lucas N.", "ven. 8 janv.", "Renault Megane E-Tech", "IU-705-OI"), ("Emma V.", "sam. 9 janv.", "Peugeot 208", "OI-612-IO")]
lignes = "".join(
    f'<tr{" class=choisie" if i == 0 else ""}><th scope="row"><a href="#demande-{i}">{n}</a></th><td>{d}</td><td>{v}</td><td>{p}</td></tr>'
    for i, (n, d, v, p) in enumerate(demandes))
ecrire("18-conducteurs-a-valider.html", "Conducteurs à valider", espace(EMPLOYE, "Conducteurs à valider", "Julie F.", "Employée", f"""
<section><h1>Conducteurs à valider</h1><p class="intro">La demande la plus ancienne en premier. Le compte reste passager jusqu'à votre décision.</p>
<table><thead><tr><th scope="col">Passager</th><th scope="col">Demande</th><th scope="col">Véhicule</th><th scope="col">Plaque</th></tr></thead>
<tbody>{lignes}</tbody></table></section>
<aside class="carte"><p class="attente petit"><span class="pastille"></span>En attente</p>
<h2 style="font-size:20px;margin-top:8px">Lucas N.</h2><p class="petit sec">lucas.n@exemple.fr</p>
<dl class="lignes" style="margin-top:10px"><div><dt>Véhicule</dt><dd>Renault Megane E-Tech, 2023<br>électrique, 4 places</dd></div><div><dt>Plaque</dt><dd>IU-705-OI</dd></div>
<div><dt>Engagement</dt><dd>permis valide et voiture assurée,<br>certifié le 8 janv. 2027</dd></div></dl>
<p class="petit sec" style="margin:12px 0">Vérifiez que la voiture, la plaque et le nombre de places vont ensemble. Le permis et l'assurance ne sont pas contrôlés ici : la personne s'y est engagée en cochant une case.</p>
<button type="button" class="bouton principal large">Accepter la demande</button>
<div class="champ" style="margin-top:18px"><label for="motif">Motif du refus, lu par le demandeur</label><input id="motif" type="text" value=""></div>
<button type="button" class="bouton large" style="margin-top:8px">Refuser la demande</button></aside>"""))

ecrire("12-avis.html", "Avis à relire", f"""<div class="page">
<header class="entete">{LOGO}<span class="petit sec">Julie F., employée</span></header>
<nav class="onglets" aria-label="Espace employé"><a href="18-conducteurs-a-valider.html">Conducteurs 2</a><a href="11-litiges.html">Litiges 4</a><a href="12-avis.html" aria-current="page">Avis 2</a><a href="#decisions">Décisions 1</a></nav>
<main class="mobile"><p class="attente petit"><span class="pastille"></span>À relire</p>
<h1>Avis sur Karim B.</h1><p class="petit sec">Par Hugo P. · trajet Lyon → Paris du mar. 5 janv.</p>
<p class="etoiles" role="img" aria-label="Note : 5 sur 5">★★★★★</p>
<blockquote class="carte">Conduite prudente, à l'heure, voiture propre.</blockquote>
<button type="button" class="bouton principal large">Publier l'avis</button>
<button type="button" class="bouton large">Refuser</button>
<p class="petit sec" style="text-align:center">1 sur 2 · l'avis suivant s'affiche ensuite</p></main></div>""")

comptes = [("Camille R.", "camille.r", "Admin", ""), ("Julie F.", "julie.f", "Employé", ""),
           ("Paul G.", "paul.g", "Employé", ""), ("Karim B.", "karim.b", "Conducteur", ""),
           ("Sofia R.", "sofia.r", "Conducteur", ""), ("Nadia T.", "nadia.t", "Conducteur", ""),
           ("Marc D.", "marc.d", "Conducteur", "s"), ("Léa M.", "lea.m", "Passager", ""),
           ("Hugo P.", "hugo.p", "Passager", ""), ("Emma V.", "emma.v", "Passager", ""),
           ("Lucas N.", "lucas.n", "Passager", "")]
lignes = "".join(
    f'<tr{" class=choisie" if n == "Karim B." else ""}><th scope="row"><a href="#{m}">{n}</a></th><td class="sec">{m}@exemple.fr</td><td>{r}</td>'
    + ('<td class="rouge">● Suspendu</td>' if s else '<td>● Actif</td>') + "</tr>"
    for n, m, r, s in comptes)
ecrire("13-utilisateurs.html", "Utilisateurs", espace(ADMIN, "Utilisateurs", "Camille R.", "Administratrice", f"""
<section><h1>Utilisateurs</h1><p class="intro">11 comptes. Choisissez un nom pour le modifier.</p>
<div class="outils"><input type="search" aria-label="Rechercher un nom ou un e-mail" placeholder="Rechercher un nom ou un e-mail">
<button type="button" class="bouton choisi" aria-pressed="true">Tous</button><button type="button" class="bouton">Conducteurs</button><button type="button" class="bouton">Suspendus</button></div>
<table><thead><tr><th scope="col">Nom</th><th scope="col">E-mail</th><th scope="col">Rôle</th><th scope="col">Compte</th></tr></thead><tbody>{lignes}</tbody></table></section>
<aside class="carte"><h2 style="font-size:20px">Karim B.</h2><p class="petit sec" style="margin-bottom:16px">karim.b@exemple.fr · inscrit le 13 déc. 2026</p>
<p class="petit sec">Rôle : un conducteur qui a des trajets garde le sien.</p><div class="roles"><button type="button" class="bouton">Passager</button><button type="button" class="bouton choisi" aria-pressed="true">Conducteur</button><button type="button" class="bouton">Employé</button></div>
<div class="paire"><button type="button" class="bouton">Annuler</button><button type="button" class="bouton principal">Enregistrer</button></div>
<p class="petit sec" style="margin-top:18px;padding-top:14px;border-top:1px solid #efefed">Suspendre ferme la session ouverte et bloque la connexion. Les trajets déjà publiés restent dans la liste.</p>
<a class="lien rouge" href="#suspendre">Suspendre ce compte…</a></aside>"""))


def chiffre(titre, valeur, note):
    return f'<div class="carte"><p class="petit sec">{titre}</p><p class="gros">{valeur}</p><p class="petit sec">{note}</p></div>'


AUJOURDHUI = date(2027, 1, 10)


def graphe(titre, valeurs):
    """Une barre par jour jusqu'à aujourd'hui, une date par semaine."""
    maxi = max(valeurs)
    barres = ""
    for recul, v in zip(range(len(valeurs) - 1, -1, -1), valeurs):
        jour = AUJOURDHUI - timedelta(days=recul)
        nom = "auj." if recul == 0 else f"{jour.day}/{jour.month}" if recul % 7 == 0 else ""
        barre = f'<i style="height:{round(v / maxi * 140)}px"></i>' if v else ""
        barres += f'<span{" class=auj" if recul == 0 else ""}><b>{v}</b>{barre}<span class="jour">{nom}</span></span>'
    return f'<figure class="carte"><figcaption>{titre}</figcaption><div class="barres">{barres}</div></figure>'


# Les 30 derniers jours ; la dernière semaine a 14 places à 2 crédits.
TRAJETS_JOUR = [0, 1, 0, 1, 1, 0, 1, 0, 0, 0, 1, 0, 1, 1, 0, 2, 0, 1, 0, 1, 1, 0, 2] + [1, 2, 1, 2, 2, 1, 2]
COMMISSIONS_JOUR = [0, 0, 2, 0, 0, 2, 0, 0, 0, 0, 0, 4, 0, 0, 2, 0, 0, 2, 0, 4, 0, 0, 2] + [4, 4, 2, 6, 4, 2, 6]
gagne = sum(COMMISSIONS_JOUR)
PLAGES = "".join(f'<a href="#{n}"{" aria-current=page" if n == 30 else ""}>{n} jours</a>' for n in (7, 15, 30))
ecrire("14-statistiques.html", "Statistiques", espace(ADMIN, "Statistiques", "Camille R.", "Administratrice",
    '<section><h1>Statistiques</h1><p class="intro">Totaux depuis le lancement, détail du samedi 12 décembre au dimanche 10 janvier 2027.</p>'
    '<div class="chiffres">'
    + chiffre("Commissions gagnées (2 par place)", 52, f"dont {gagne} sur 30 jours")
    + chiffre("Bonus éco rendus", 9, "dont 8 sur 30 jours")
    + chiffre("Résultat net", 43, f"commissions moins bonus, dont {gagne - 8} sur 30 jours")
    + chiffre("Crédits offerts, comptés à part", 460, "inscription et kilomètres offerts")
    + chiffre("Crédits rechargés, comptés à part", 130, "pas un gain : dus en trajets")
    + chiffre("Litiges ouverts", 4, "le plus ancien : 6 jours")
    + f'</div><nav class="onglets plages" aria-label="Plage des graphiques">{PLAGES}</nav><div class="graphes">'
    + graphe(f"Trajets par jour ({sum(TRAJETS_JOUR)} sur 30 jours)", TRAJETS_JOUR)
    + graphe(f"Commissions par jour ({gagne} sur 30 jours)", COMMISSIONS_JOUR)
    + "</div></section>"))


# ---------------------------------------------------------------- Mes trajets, mes crédits
def tete(titre, date, details, prix, etat, ton, passe=False):
    """Haut d'un trajet : date, lieux, statut, prix. « date » : jour, numéro, mois, année ou rien."""
    jour, numero, mois, annee = date
    bloc = (f'<p class="jour-passe">{numero} {mois} {annee}</p>' if passe else
            f'<p class="jour ton-{ton}">{jour}<b>{numero}</b>{mois}{f"<span>{annee}</span>" if annee else ""}</p>')
    return f"""<div class="voyage">{bloc}<div><h3>{titre}</h3><p class="petit sec">{details}</p></div>
<p class="fort">{prix} crédits</p><p><span class="etat ton-{ton}">{etat}</span></p></div>"""


def passage(*args, actions=""):
    return f'<article class="carte">{tete(*args)}{actions}</article>'


VENIR = '<div class="paire"><a class="bouton" href="02-detail.html">Voir le détail</a><button type="button" class="bouton">Annuler la réservation</button></div>'
mes = ('<div class="mobile"><h1>Mes trajets</h1><h2>À valider</h2>'
       + passage("Grenoble → Lyon", ("dim.", 20, "déc.", 2026), "Départ à 17:00 · Sofia R. · 1 place", 6, "Votre réponse est attendue", "attente",
                 actions='<p style="margin-top:10px">Comment s\'est passé ce trajet ?</p><div class="paire"><button type="button" class="bouton principal">Tout s\'est bien passé</button><button type="button" class="bouton">Il y a eu un problème</button></div>')
       + '<h2>À venir</h2>'
       + passage("Lyon → Paris", ("mar.", 12, "janv.", ""), "Départ à 08:00 · Karim B. · 1 place", 24, "Réservation confirmée", "repere", actions=VENIR)
       + '<h2>Passés</h2><div class="carte">'
       + tete("Lyon → Grenoble", ("ven.", 18, "déc.", 2026), "Départ à 07:30 · Nadia T. · 1 place", 6, "Terminé, avis envoyé", "neutre", passe=True)
       + "</div></div>")
ecrire("15-mes-trajets.html", "Mes trajets", public(mes, "Mes trajets", onglet="Mes trajets"))

# Un conducteur a deux listes : les trajets qu'il conduit, ceux où il est passager.
mes_conducteur = ('<nav class="onglets" aria-label="Mes trajets"><a href="#conduis">Je conduis</a><a href="#passager" aria-current="page">Je suis passager</a></nav>'
                  '<div class="mobile"><h1>Mes trajets</h1><h2>À venir</h2>'
                  + passage("Paris → Lyon", ("jeu.", 14, "janv.", ""), "Départ à 17:00 · Sofia R. · 1 place", 24, "Réservation confirmée", "repere", actions=VENIR)
                  + "</div>")
ecrire("15b-mes-trajets-conducteur.html", "Mes trajets", public(mes_conducteur, "Mes trajets", onglet="Mes trajets"))

mouvements = [("Recharge (paiement simulé)", "Sam. 9 janv.", "+10", 18), ("Réservation Grenoble → Lyon", "Dim. 20 déc.", "−6", 8),
              ("Réservation Lyon → Grenoble", "Ven. 18 déc.", "−6", 14), ("Inscription", "Lun. 14 déc.", "+20", 20)]
lignes = "".join(f'<li><span>{t}</span><span class="montant">{m}</span><span class="sec">{d}</span><span class="sec solde">solde {s}</span></li>'
                 for t, d, m, s in mouvements)
choix = "".join(f'<label><input type="radio" name="montant"{" checked" if v == 20 else ""}>{v} crédits</label>' for v in (10, 20, 50))
credits = f"""<div class="mobile"><h1>Mes crédits</h1>
<section class="carte"><p class="petit sec">Votre solde</p><p class="gros">18 crédits</p><p class="petit sec">1 crédit = 20 km partagés</p></section>
<section class="carte"><h2>1 600 km offerts</h2><p class="petit sec" style="margin:4px 0 12px">80 crédits ajoutés, une seule fois.</p>
<button type="button" class="bouton principal large">Activer mes 1 600 km offerts</button></section>
<section class="carte"><h2 id="rech">Recharger</h2><fieldset class="choix" aria-labelledby="rech">{choix}</fieldset>
<button type="button" class="bouton large">Ajouter 20 crédits</button>
<p class="petit sec" style="margin-top:8px">Paiement simulé : aucune carte n'est demandée.</p></section>
<section class="carte"><h2>Historique</h2><ul class="mouvements">{lignes}</ul></section></div>"""
ecrire("16-mes-credits.html", "Mes crédits", public(credits, "Mon compte", onglet="Compte"))

# ---------------------------------------------------------------- Publier un trajet
def champ(i, titre, valeur, classe=""):
    return f'<div class="champ {classe}"><label for="{i}">{titre}</label><input id="{i}" type="text" value="{valeur}"></div>'


publier = ('<div class="formulaire"><h1>Publier un trajet</h1><p class="intro">Le prix conseillé se calcule à partir de la distance.</p>'
           '<section class="carte champs"><h2 class="masque">Trajet</h2>'
           + champ("de", "Adresse de départ", "Lyon Part-Dieu, parvis de la gare", "plein")
           + champ("a", "Adresse d'arrivée", "Paris, porte d'Orléans", "plein")
           + champ("jour", "Date", "mar. 12/01/2027") + champ("km", "Distance (km)", "465")
           + champ("h1", "Heure de départ", "08:00") + champ("h2", "Heure d'arrivée prévue", "13:15")
           + '<div class="champ"><label for="v">Véhicule</label><select id="v"><option>Renault Zoe, électrique</option></select></div>'
           + champ("pl", "Places proposées", "4")
           + """</section>
<section class="carte reserver" style="align-self:start" aria-labelledby="px"><h2 id="px">Prix par place</h2>
<p style="margin-top:10px"><span class="gros">24</span> <span class="sec">crédits conseillés</span></p>
<p class="petit sec">465 km ÷ 20 = 23,25, arrondi au-dessus : 24. Jamais moins de 5.</p>
<div class="compteur"><label for="mon">Votre prix (de 5 à 24)</label><span class="valeurs">
<button type="button" class="bouton" aria-label="Baisser le prix">−</button><input id="mon" type="text" inputmode="numeric" value="24" aria-describedby="regle">
<button type="button" class="bouton inactif" aria-label="Augmenter le prix" disabled>+</button></span></div>
<p class="petit sec" id="regle">Vous pouvez seulement baisser le prix conseillé : c'est un partage de frais.</p>
<dl class="lignes"><div><dt>Commission EcoRide</dt><dd>2 par place</dd></div><div><dt>Vous recevez</dt><dd>22 par place</dd></div>
<div><dt>Avec 4 passagers</dt><dd>88 crédits</dd></div></dl>
<button type="button" class="bouton principal large">Publier le trajet</button></section></div>""")
ecrire("17-publier.html", "Publier un trajet", public(publier, "Mes trajets", onglet="Mes trajets"))


# ---------------------------------------------------------------- Enchaînement
def schema():
    boites, fleches, textes = [], [], []

    def boite(x, y, titre, sous="", protege=False, porte=False, l=220):
        fond = "#f0efec" if protege else "#ffffff"
        boites.append(f'<rect x="{x}" y="{y}" width="{l}" height="60" rx="10" fill="{fond}" stroke="#4b5563"/>')
        dy = 27 if sous else 35
        textes.append(f'<text x="{x + l / 2}" y="{y + dy}" text-anchor="middle" font-size="15" font-weight="{600 if porte else 400}">{titre}</text>')
        if sous:
            textes.append(f'<text x="{x + l / 2}" y="{y + 46}" text-anchor="middle" font-size="12" fill="#4b5563">{sous}</text>')

    def fleche(points, note="", nx=0, ny=0, ancre="start"):
        fleches.append(f'<polyline points="{points}" fill="none" stroke="#4b5563" stroke-width="1.6" marker-end="url(#p)"/>')
        if note:
            textes.append(f'<text x="{nx}" y="{ny}" text-anchor="{ancre}" font-size="12" fill="#4b5563">{note}</text>')

    def titre(x, y, t):
        textes.append(f'<text x="{x}" y="{y}" font-size="13" font-weight="600" fill="#4b5563">{t}</text>')

    titre(60, 140, "VISITEUR PUIS PASSAGER")
    boite(60, 160, "Accueil", "formulaire de recherche")
    boite(60, 260, "Liste des trajets", "recherche et filtres")
    boite(390, 260, "Aucun résultat", "date la plus proche proposée")
    boite(60, 360, "Détail d'un trajet", "avis, véhicule, préférences")
    boite(390, 460, "Solde insuffisant", "il manque des crédits", True)
    boite(60, 460, "Connexion", "si aucune session", porte=True)
    boite(60, 560, "Double confirmation", "rien n'est encore débité", True)
    boite(60, 660, "Réservation confirmée", "crédits débités et retenus", True)
    boite(60, 760, "Mes trajets", "annuler, valider ou signaler, avis", True)
    boite(660, 460, "Mes crédits", "activer 1 600 km ou recharger", True)
    boite(660, 360, "Mon compte", "profil et menu", True)
    boite(660, 260, "Devenir conducteur", "accord d'un employé nécessaire", True)
    fleche("770,360 770,324")
    fleche("880,290 956,290")
    fleche("170,220 170,256")
    fleche("170,320 170,356")
    fleche("280,290 386,290", "0 trajet", 335, 280, "middle")
    fleche("500,320 500,340 250,340 250,324", "voir la date proche", 508, 338)
    fleche("280,490 386,490", "solde trop bas", 335, 482, "middle")
    fleche("610,490 656,490")
    fleche("720,460 720,440 300,440 300,405 284,405", "retour au trajet après recharge", 510, 434, "middle")
    fleche("770,420 770,456")
    fleche("170,420 170,456", "Participer", 180, 442)
    fleche("170,520 170,556", "solde suffisant", 180, 542)
    fleche("170,620 170,656", "Confirmer et payer", 180, 642)
    fleche("170,720 170,756")

    titre(960, 140, "CONDUCTEUR, QUI PEUT AUSSI RÉSERVER")
    boite(960, 160, "Connexion", "rôle conducteur", porte=True)
    boite(960, 260, "Mes trajets", "je conduis ou je suis passager", True)
    boite(960, 360, "Publier un trajet", "distance, prix conseillé", True)
    boite(960, 460, "Démarrer puis arriver", "aucun crédit versé", True)
    boite(960, 560, "Le passager répond", "valider ou signaler", True)
    fleche("1070,220 1070,256")
    fleche("1070,320 1070,356", "Publier", 1080, 342)
    fleche("960,390 920,390 920,230 300,230 300,275 284,275", "le trajet apparaît dans la liste", 610, 222, "middle")
    fleche("1180,290 1205,290 1205,490 1184,490", "le jour J", 1212, 400, "start")
    fleche("1070,520 1070,556")

    titre(960, 680, "EMPLOYÉ")
    boite(960, 700, "Avis à relire", "publier ou refuser", True)
    boite(660, 700, "Litiges ouverts", "payer ou rembourser", True)
    boite(810, 800, "Connexion", "rôle employé", porte=True)
    boite(1070, 800, "Conducteurs à valider", "accepter, ou refuser avec motif", True, l=200)
    fleche("1030,830 1066,830")
    fleche("1070,620 1070,696", "tout va bien : conducteur payé, puis avis", 1064, 640, "end")
    fleche("960,605 770,605 770,696", "problème signalé", 780, 682)
    fleche("280,790 625,790 625,575 956,575", "après l'arrivée", 640, 566)
    fleche("870,800 810,764", "", 0, 0)
    fleche("970,800 1030,764", "", 0, 0)

    titre(660, 900, "ADMINISTRATEUR")
    boite(360, 920, "Connexion", "rôle administrateur", porte=True)
    boite(660, 920, "Statistiques", "commissions, bonus, net", True)
    boite(960, 920, "Utilisateurs", "rôles, suspension, employés", True)
    fleche("580,950 656,950")
    fleche("880,950 956,950")

    return f"""<svg xmlns="http://www.w3.org/2000/svg" width="1280" height="1040" viewBox="0 0 1280 1040" role="img" aria-label="Enchaînement des écrans d'EcoRide par rôle" font-family="Inter, system-ui, sans-serif" fill="#1f2937">
<rect width="1280" height="1040" fill="#ffffff"/>
<defs><marker id="p" orient="auto" markerWidth="8" markerHeight="8" refX="6" refY="4" markerUnits="userSpaceOnUse"><path d="M0 0L8 4L0 8Z" fill="#4b5563"/></marker></defs>
<text x="60" y="66" font-size="26" font-weight="600">Enchaînement des écrans</text>
<text x="60" y="96" font-size="14" fill="#4b5563">Les cases grisées sont les écrans protégés : ils demandent une session et, selon le parcours, un rôle. Aucun ne doit répondre sans.</text>
{"".join(fleches)}{"".join(boites)}{"".join(textes)}
</svg>"""


ecrire("enchainement.html", "Enchaînement des écrans", schema(), "blanc")


# ---------------------------------------------------------------- Charte
def luminance(c):
    v = [int(c[i:i + 2], 16) / 255 for i in (1, 3, 5)]
    v = [x / 12.92 if x <= 0.03928 else ((x + 0.055) / 1.055) ** 2.4 for x in v]
    return 0.2126 * v[0] + 0.7152 * v[1] + 0.0722 * v[2]


def ratio(a, b):
    x, y = sorted((luminance(a), luminance(b)), reverse=True)
    return f"{(x + 0.05) / (y + 0.05):.2f}:1".replace(".", ",")


def pastille(c):
    return f'<span style="white-space:nowrap"><span style="display:inline-block;width:14px;height:14px;border-radius:4px;border:1px solid #c9c9c5;background:{c};margin-right:8px;vertical-align:-2px"></span>{c}</span>'


COULEURS = [("Action", "#15803d", "Le bouton principal de l'écran, et le logo."),
            ("Texte", "#1f2937", "Titres, valeurs, liens, élément sélectionné, focus."),
            ("Texte secondaire", "#4b5563", "Libellés, légendes, bordures de champ."),
            ("Statut en attente", "#b45309", "Litige ouvert, avis à relire."),
            ("Statut refusé", "#b91c1c", "Complet, compte suspendu, crédits insuffisants."),
            ("Énergie électrique", "#15803d", "Bord gauche d'un trajet, jamais un texte. Le mot est écrit sur la carte."),
            ("Énergie hybride", "#65a30d", "Bord gauche d'un trajet, jamais un texte : un repère visuel demande 3:1 sur la carte."),
            ("Repère", "#1e4e79", "Une information : date à venir, réservation confirmée, solde.")]
# Teintes : (nom, fond, texte posé dessus, usage)
TEINTES = [("Repère", "#e4edf5", "#1e4e79", "Date à venir, statut confirmé ou en cours, liste vide."),
           ("Attente", "#fdf0dd", "#8a3c06", "Réponse attendue, problème signalé, réservation pas encore payée."),
           ("Refus", "#fdecec", "#b91c1c", "Trajet ou réservation annulés."),
           ("Neutre", "#eceae7", "#1f2937", "Trajet terminé, en attente de passagers."),
           ("Bloc du solde", "#1e4e79", "#ffffff", "Mon compte : nom et solde."),
           ("Bloc du solde, texte secondaire", "#1e4e79", "#dbe7f2", "Mon compte : rôle, note, légendes.")]
teintes = "".join(f'<tr><th scope="row">{n}</th><td>{pastille(f)}</td><td>{pastille(t)}</td><td>{ratio(t, f)}</td><td>{o}</td></tr>' for n, f, t, o in TEINTES)
couleurs = "".join(
    f'<tr><th scope="row"><b>{n}</b></th><td>{pastille(c)}</td><td>{ratio(c, "#ffffff")}</td><td>{ratio(c, "#f4f4f3")}</td><td>{o}</td></tr>'
    for n, c, o in COULEURS)
neutres = "".join(f'<tr><th scope="row">{n}</th><td>{pastille(c)}</td><td>{o}</td></tr>' for n, c, o in [
    ("Fond de page", "#f4f4f3", "Fond des écrans, cartes blanches dessus."), ("Blanc", "#ffffff", "Cartes, barres, texte du bouton principal."),
    ("Contour de carte", "#e5e5e3", "Décoratif."), ("Séparateur", "#efefed", "Entre deux lignes."),
    ("Contour de bouton", "#c9c9c5", "Bouton secondaire, identifié par son texte."), ("Menu actif", "#eceae7", "Entrée choisie, statut terminé."),
    ("Ligne choisie", "#f7f6f4", "Tableau, citation."), ("Barre de graphique", "#d6d5d1", "Toujours avec sa valeur écrite.")])

securite = "".join(f'<tr><th scope="row">{a}</th><td>{b}</td><td>{c}</td><td>{d}</td></tr>' for a, b, c, d in [
    ("Accueil, liste, détail", "non", "—", "nom court et note du conducteur, auteur des avis"),
    ("Confirmation", "oui", "passager ou conducteur", "les siennes"), ("Mes trajets, mes crédits", "oui", "compte actif", "les siennes"),
    ("Publier un trajet", "oui", "conducteur", "les siennes"), ("Litiges", "oui", "employé", "noms et e-mails des deux parties"),
    ("Conducteurs à valider", "oui", "employé", "nom, e-mail, véhicule, plaque"),
    ("Avis à relire", "oui", "employé", "auteur et conducteur noté"),
    ("Utilisateurs", "oui", "administrateur", "nom, e-mail"), ("Statistiques", "oui", "administrateur", "aucune, chiffres agrégés")])

ecrire("charte.html", "Charte graphique", f"""<style>
body{{background:#fff;font-size:12px}} h1{{font-size:28px}} h2{{font-size:16px;margin:24px 0 10px;break-after:avoid}}
table{{font-size:11.5px}} th,td{{height:auto;padding:6px 8px}} thead th{{height:auto;font-size:10.5px}} tr{{break-inside:avoid}} p+p{{margin-top:6px}}
.ex{{display:flex;flex-wrap:wrap;gap:12px;align-items:center}} .bloc{{break-inside:avoid}}
</style>
<h1>Charte graphique</h1>
<p class="sec">EcoRide, décembre 2026. Les contrastes sont calculés par la formule WCAG 2.1, sur fond blanc et sur le fond de page.</p>
<h2>Couleurs</h2>
<table><thead><tr><th>Rôle</th><th>Valeur</th><th>Sur blanc</th><th>Sur #f4f4f3</th><th>Où</th></tr></thead><tbody>{couleurs}
<tr><th scope="row" class="rouge">Retiré</th><td>{pastille("#16a34a")}</td><td class="rouge">{ratio("#16a34a", "#ffffff")}</td><td class="rouge">{ratio("#16a34a", "#f4f4f3")}</td><td>Ancien vert : sous 4,5:1 pour du texte.</td></tr></tbody></table>
<div class="bloc" style="margin-top:14px;border-radius:10px;background:#f4f4f3;padding:14px 18px"><p><b>Règle du vert : plein pour agir, au bord pour l'énergie.</b> Un vert plein veut dire « tapez ici ». Une seule action verte par écran, hors logo (la feuille verte), et aucune sur un écran sans action principale. Si plusieurs trajets attendent une réponse, chacun garde son bouton vert.</p><p>Un bord vert, à gauche d'un trajet de la liste, montre l'énergie de la voiture : vert pour l'électrique, jaune-vert pour l'hybride, aucun bord coloré pour l'essence et le diesel. L'énergie est toujours écrite en mots. Jamais de vert sur un titre, une valeur ou un statut.</p></div>
<div class="bloc"><h2>Repère et teintes</h2>
<p><b>Règle du repère.</b> Le bleu « Repère » veut dire « à savoir ». Il montre une information, jamais un bouton ni un lien. Les teintes sont des fonds, pour une date ou un statut. Le statut est toujours écrit en mots : la couleur ne le dit jamais seule. Le bord coloré d'une carte est réservé à l'énergie de la voiture.</p>
<table style="margin-top:10px"><thead><tr><th>Teinte</th><th>Fond</th><th>Texte</th><th>Contraste</th><th>Où</th></tr></thead><tbody>{teintes}</tbody></table></div>
<div class="bloc"><h2>Neutres</h2><table><thead><tr><th>Rôle</th><th>Valeur</th><th>Où</th></tr></thead><tbody>{neutres}</tbody></table></div>
<div class="bloc"><h2>Typographie</h2>
<p><b>Famille</b> : Inter dans les maquettes, pile système à l'implémentation (aucune police téléchargée).</p>
<p><b>Deux graisses</b> : 400 et 600. <b>Corps</b> : 14 à 15 px, interligne 1,5. <b>Titre d'écran</b> : 25 px (22 px en mobile). <b>Titre de section</b> : 16 px.</p>
<p><b>Libellés et légendes</b> : 12 à 13 px, #4b5563. <b>Chiffre mis en avant</b> : 34 px. <b>Taille minimale</b> : 12 px.</p></div>
<div class="bloc"><h2>Composants</h2>
<div class="ex"><button class="bouton principal">Action principale</button><button class="bouton">Action secondaire</button><button class="bouton choisi">Sélectionné</button><button class="bouton inactif" disabled>Inactif</button>
<button class="bouton" style="outline:3px solid #1f2937;outline-offset:2px">Focus visible</button></div>
<div class="ex" style="margin-top:14px"><div class="champ" style="width:220px"><label for="x">Étiquette visible</label><input id="x" type="text" value="Valeur saisie"></div>
<span class="attente"><span class="pastille"></span>Ouvert</span><span class="rouge">Complet</span>
<p class="jour ton-repere" style="width:64px">mar.<b>12</b>janv.</p><span class="etat ton-repere">Réservation confirmée</span><span class="etat ton-attente">Votre réponse est attendue</span><span class="etat ton-refus">Annulé</span><span class="etat ton-neutre">Terminé</span></div>
<p style="margin-top:12px"><b>Focus</b> : contour #1f2937 de 3 px, décalé de 2 px. <b>Cible tactile</b> : 44 × 44 px minimum. <b>Champ</b> : bordure #4b5563. <b>Lien</b> : texte #1f2937 souligné.</p></div>
<div class="bloc"><h2>Besoins d'éco-conception</h2>
<p>1. Poids de page : moins de 500 Ko par écran, images comprises. 2. Une feuille de style et un script par page, aucune bibliothèque : les graphiques sont en HTML et CSS.
3. Images à leur taille d'affichage, en WebP, avec width et height. 4. Aucune police externe à l'implémentation. 5. Listes bornées : une journée de trajets, un historique paginé.</p></div>
<div class="bloc"><h2>Sécurisation, écran par écran</h2>
<table><thead><tr><th>Écran</th><th>Session</th><th>Rôle exigé</th><th>Données personnelles affichées</th></tr></thead><tbody>{securite}</tbody></table>
<p style="margin-top:10px" class="sec">Un écran ne doit pas répondre sans la session ni le rôle indiqués, même à une requête directe.</p></div>""", "blanc")

print("Pages écrites dans", SOURCE)
