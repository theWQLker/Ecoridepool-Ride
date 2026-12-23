// Capture les maquettes en PNG et imprime la charte en PDF.
// Prérequis : playwright-core et son Chromium (npx playwright install chromium).
// Depuis la racine du dépôt :
//   NODE_PATH=<dossier>/node_modules node docs/maquettes/source/outils/capture.cjs
const path = require('path');
const fs = require('fs');
const { pathToFileURL } = require('url');
const { chromium } = require('playwright-core');

const source = path.resolve(__dirname, '..');
const sortie = path.resolve(source, '..');
const BUREAU = ['bureau', 1440, 900];
const MOBILE = ['mobile', 390, 844];

// [page, nom de l'image, dossier, formats, wireframe, pleine page]
const principaux = (page, nom) => [
  [page, nom, 'mockups', [BUREAU, MOBILE], false, true],
  [page, nom, 'wireframes', [BUREAU, MOBILE], true, true],
];
const ecrans = [
  ...principaux('01-liste', '01-liste_resultats'),
  ...principaux('02-detail', '02-trajet_detail'),
  ...principaux('03-confirmation', '03-reservation_confirmee'),
  ['01b-liste-aucun', '01-liste_aucun-resultat', 'mockups', [BUREAU, MOBILE], false, true],
  ['01c-liste-filtres', '01-liste_filtres-ouverts', 'mockups', [MOBILE], false, true],
  ['02b-detail-double-confirmation', '02-trajet_double-confirmation', 'mockups', [BUREAU, MOBILE], false, false],
  ['02c-detail-solde-insuffisant', '02-trajet_solde-insuffisant', 'mockups', [BUREAU, MOBILE], false, true],
  ['10-accueil', 'accueil', 'ecrans', [BUREAU], false, true],
  ['11-litiges', 'litiges', 'ecrans', [BUREAU], false, true],
  ['12-avis', 'avis-a-relire', 'ecrans', [MOBILE], false, true],
  ['13-utilisateurs', 'utilisateurs', 'ecrans', [BUREAU], false, true],
  ['14-statistiques', 'statistiques', 'ecrans', [BUREAU], false, true],
  ['15-mes-trajets', 'mes-trajets', 'ecrans', [MOBILE], false, true],
  ['15b-mes-trajets-conducteur', 'mes-trajets-conducteur', 'ecrans', [MOBILE], false, true],
  ['16-mes-credits', 'mes-credits', 'ecrans', [MOBILE], false, true],
  ['17-publier', 'publier-un-trajet', 'ecrans', [BUREAU], false, true],
  ['18-conducteurs-a-valider', 'conducteurs-a-valider', 'ecrans', [BUREAU], false, true],
];
const adresse = (page, wf) => pathToFileURL(path.join(source, page + '.html')).href + (wf ? '?wf' : '');

(async () => {
  const navigateur = await chromium.launch();
  for (const [fichier, nom, dossier, formats, wf, pleine] of ecrans) {
    fs.mkdirSync(path.join(sortie, dossier), { recursive: true });
    for (const [format, width, height] of formats) {
      const page = await navigateur.newPage({ viewport: { width, height }, reducedMotion: 'reduce' });
      await page.goto(adresse(fichier, wf), { waitUntil: 'networkidle' });
      await page.evaluate(() => document.fonts.ready);
      if (pleine) {
        // La fenêtre prend la hauteur du document : la barre du bas reste en bas.
        const h = await page.evaluate(() => document.documentElement.scrollHeight);
        await page.setViewportSize({ width, height: Math.max(h, height) });
      }
      await page.screenshot({ path: path.join(sortie, dossier, `${nom}_${format}.png`) });
      await page.close();
    }
  }
  const page = await navigateur.newPage({ viewport: { width: 1280, height: 1040 } });
  await page.goto(adresse('enchainement'), { waitUntil: 'networkidle' });
  await page.locator('svg').screenshot({ path: path.join(sortie, 'enchainement.png') });
  await page.goto(adresse('charte'), { waitUntil: 'networkidle' });
  await page.pdf({ path: path.join(sortie, 'charte-graphique.pdf'), format: 'A4', printBackground: true, margin: { top: '12mm', bottom: '12mm', left: '12mm', right: '12mm' } });
  await navigateur.close();
  console.log('Captures terminées.');
})();
