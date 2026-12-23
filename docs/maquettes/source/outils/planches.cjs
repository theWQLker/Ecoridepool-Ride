// Pose les captures sur un fond de travail : une planche par écran principal
// (wireframe et maquette côte à côte) et une planche d'ensemble par parcours.
// À lancer après capture.cjs, avec le même NODE_PATH :
//   node docs/maquettes/source/outils/planches.cjs
const path = require('path');
const fs = require('fs');
const os = require('os');
const { pathToFileURL } = require('url');
const { chromium } = require('playwright-core');

const source = path.resolve(__dirname, '..');
const racine = path.resolve(source, '..');
const sortie = path.join(racine, 'planches');
const temp = fs.mkdtempSync(path.join(os.tmpdir(), 'planches-'));
const lien = (f) => pathToFileURL(path.resolve(racine, f)).href;

// Un cadre : son titre au-dessus, l'image en dessous, à l'échelle donnée.
const cadre = (titre, fichier, echelle) =>
  `<figure><figcaption>${titre}</figcaption><img src="${lien(fichier)}" data-echelle="${echelle}" alt=""></figure>`;
const rang = (cadres) => `<div class="rang">${cadres.join('')}</div>`;

// « etats » : les images mobiles en plus, à côté de la paire.
const paire = (nom, titre, etats = []) => ({
  nom: nom.split('_')[0] + '_planche',
  titre,
  corps: ['bureau', 'mobile'].map((format) => rang([
    cadre(`Wireframe, ${format}`, `wireframes/${nom}_${format}.png`, 1),
    cadre(`Maquette, ${format}`, `mockups/${nom}_${format}.png`, 1),
    ...(format === 'mobile' ? etats.map(([t, f]) => cadre(t, f, 1)) : []),
  ])).join(''),
});

// La planche d'ensemble garde une seule échelle : les tailles restent comparables.
const E = 0.4;
const m = (titre, f) => cadre(titre, f, E);
const groupe = (titre, ...rangs) => `<section><h2>${titre}</h2>${rangs.map(rang).join('')}</section>`;
const ensemble = (charte) => ({
  nom: 'ensemble',
  titre: 'EcoRide, tous les écrans',
  corps: [
    groupe('Passager, bureau', [
      m('Accueil', 'ecrans/accueil_bureau.png'),
      m('Liste des trajets', 'mockups/01-liste_resultats_bureau.png'),
      m('Aucun résultat', 'mockups/01-liste_aucun-resultat_bureau.png'),
      m('Détail du trajet', 'mockups/02-trajet_detail_bureau.png'),
    ], [
      m('Double confirmation', 'mockups/02-trajet_double-confirmation_bureau.png'),
      m('Solde insuffisant', 'mockups/02-trajet_solde-insuffisant_bureau.png'),
      m('Réservation confirmée', 'mockups/03-reservation_confirmee_bureau.png'),
    ]),
    groupe('Passager, mobile', [
      m('Liste', 'mockups/01-liste_resultats_mobile.png'),
      m('Filtres', 'mockups/01-liste_filtres-ouverts_mobile.png'),
      m('Aucun résultat', 'mockups/01-liste_aucun-resultat_mobile.png'),
      m('Détail', 'mockups/02-trajet_detail_mobile.png'),
      m('Confirmer', 'mockups/02-trajet_double-confirmation_mobile.png'),
      m('Solde bas', 'mockups/02-trajet_solde-insuffisant_mobile.png'),
      m('Confirmée', 'mockups/03-reservation_confirmee_mobile.png'),
      m('Mes trajets', 'ecrans/mes-trajets_mobile.png'),
      m('Mes crédits', 'ecrans/mes-credits_mobile.png'),
    ]),
    groupe('Conducteur', [
      m('Publier un trajet', 'ecrans/publier-un-trajet_bureau.png'),
      m('Mes trajets, mobile', 'ecrans/mes-trajets-conducteur_mobile.png'),
    ]),
    groupe('Espaces internes, employé et administrateur', [
      m('Demandes pour conduire', 'ecrans/demandes-pour-conduire_bureau.png'),
      m('Litiges ouverts', 'ecrans/litiges_bureau.png'),
      m('Utilisateurs', 'ecrans/utilisateurs_bureau.png'),
      m('Statistiques', 'ecrans/statistiques_bureau.png'),
      m('Avis à relire, mobile', 'ecrans/avis-a-relire_mobile.png'),
    ]),
    groupe('Charte et enchaînement', [
      cadre('Charte graphique', charte, E * 1.5),
      cadre('Enchaînement des écrans', 'enchainement.png', 1),
    ]),
  ].join(''),
});

const page_html = ({ titre, corps }) => `<!doctype html><html lang="fr"><meta charset="utf-8">
<link rel="stylesheet" href="https://fonts.googleapis.com/css2?family=Inter:wght@400;600&display=swap">
<style>
body { margin: 0; padding: 96px; width: max-content; background: #ededed; color: #1f2937; font: 400 20px/1.4 Inter, system-ui, sans-serif; }
h1 { margin: 0 0 64px; font-size: 44px; font-weight: 600; }
h2 { margin: 0 0 32px; font-size: 30px; font-weight: 600; }
section + section { margin-top: 96px; }
.rang { display: flex; align-items: flex-start; gap: 64px; }
.rang + .rang { margin-top: 64px; }
figure { margin: 0; }
figcaption { margin-bottom: 12px; font-weight: 600; white-space: nowrap; }
img { display: block; border: 1px solid #c9c9c5; box-shadow: 0 2px 12px rgba(31, 41, 55, 0.12); }
</style><h1>${titre}</h1>${corps}</html>`;

(async () => {
  const navigateur = await chromium.launch();
  const page = await navigateur.newPage({ viewport: { width: 1280, height: 900 } });

  const charte = path.join(temp, 'charte.png');
  await page.goto(pathToFileURL(path.join(source, 'charte.html')).href, { waitUntil: 'networkidle' });
  // La charte est mise en page pour le PDF : ses marges manquent à l'écran.
  await page.addStyleTag({ content: 'body { padding: 40px; background: #ffffff; }' });
  await page.screenshot({ path: charte, fullPage: true });

  fs.mkdirSync(sortie, { recursive: true });
  for (const planche of [
    paire('01-liste_resultats', 'Liste des trajets', [['Maquette, mobile, filtres ouverts', 'mockups/01-liste_filtres-ouverts_mobile.png']]),
    paire('02-trajet_detail', 'Détail et réservation'),
    paire('03-reservation_confirmee', 'Réservation confirmée'),
    ensemble(charte),
  ]) {
    const fichier = path.join(temp, planche.nom + '.html');
    fs.writeFileSync(fichier, page_html(planche));
    await page.goto(pathToFileURL(fichier).href, { waitUntil: 'networkidle' });
    await page.evaluate(async () => {
      await document.fonts.ready;
      for (const i of document.images) { await i.decode(); i.width = Math.round(i.naturalWidth * i.dataset.echelle); }
    });
    await page.screenshot({ path: path.join(sortie, planche.nom + '.png'), fullPage: true });
  }
  await navigateur.close();
  fs.rmSync(temp, { recursive: true, force: true });
  console.log('Planches terminées.');
})();
