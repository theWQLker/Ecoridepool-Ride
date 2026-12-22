// Capture les maquettes en PNG et imprime la charte en PDF.
// Prérequis : playwright-core et un Chromium installé (npx playwright install chromium).
// Lancer depuis la racine du dépôt :
//   NODE_PATH=<dossier>/node_modules node docs/maquettes/source/outils/capture.cjs
// Puis réduire les PNG : python docs/maquettes/source/outils/optimiser.py
const path = require('path');
const { pathToFileURL } = require('url');
let chromium;
try { ({ chromium } = require('playwright')); } catch { ({ chromium } = require('playwright-core')); }

const source = path.resolve(__dirname, '..');
const sortie = path.resolve(source, '..');
const url = (fichier, wf, etat) => pathToFileURL(path.join(source, fichier)).href + (wf ? '?wf' : '') + (etat ? '#' + etat : '');

// [nom, fichier, état, pleine page]
const ecrans = [
  ['01-recherche_resultats', 'ecran-1-recherche.html', 'defaut', true],
  ['01-recherche_aucun-resultat', 'ecran-1-recherche.html', 'aucun-resultat', true],
  ['02-trajet_detail', 'ecran-2-trajet.html', 'defaut', true],
  ['02-trajet_confirmation', 'ecran-2-trajet.html', 'confirmation', false],
  ['02-trajet_confirmee', 'ecran-2-trajet.html', 'confirmee', true],
  ['03-mes-trajets_liste', 'ecran-3-mes-trajets.html', 'defaut', true],
];
const formats = [['bureau', 1440, 900], ['mobile', 390, 844]];

(async () => {
  const navigateur = await chromium.launch();
  const seul = process.argv[2];
  for (const [nom, fichier, etat, pleine] of ecrans) {
    if (seul && !nom.startsWith(seul)) continue;
    for (const [format, largeur, hauteur] of formats) {
      for (const wf of [false, true]) {
        const page = await navigateur.newPage({ viewport: { width: largeur, height: hauteur }, reducedMotion: 'reduce' });
        await page.goto(url(fichier, wf, etat === 'defaut' ? '' : etat));
        const dossier = wf ? 'wireframes' : 'mockups';
        const cible = path.join(sortie, dossier, `${nom}_${format}.png`);
        // En pleine page, la fenêtre prend la hauteur du document : la barre fixe
        // du bas se place alors en bas de l'image, comme sur un vrai téléphone.
        if (pleine) {
          const h = await page.evaluate(() => document.documentElement.scrollHeight);
          await page.setViewportSize({ width: largeur, height: Math.max(h, hauteur) });
        }
        await page.screenshot({ path: cible });
        console.log(cible);
        await page.close();
      }
    }
  }
  if (!seul || seul === 'charte') {
    const page = await navigateur.newPage();
    await page.goto(pathToFileURL(path.join(source, 'charte.html')).href);
    await page.pdf({ path: path.join(sortie, 'charte-graphique.pdf'), format: 'A4', printBackground: true, margin: { top: '14mm', bottom: '14mm', left: '14mm', right: '14mm' } });
    console.log('charte-graphique.pdf');
  }
  if (!seul || seul === 'enchainement') {
    // Les schémas n'ont qu'une source : les blocs mermaid de enchainement.md.
    const md = require('fs').readFileSync(path.join(sortie, 'enchainement.md'), 'utf8');
    const blocs = md.split('```mermaid').slice(1).map((b) => b.split('```')[0]);
    const noms = ['enchainement-1-parcours.png', 'enchainement-2-roles.png'];
    for (let i = 0; i < blocs.length; i++) {
      const page = await navigateur.newPage({ viewport: { width: 1800, height: 1200 } });
      await page.setContent(`<!DOCTYPE html><html lang="fr"><body style="margin:0;background:#fff;font-family:system-ui,'Segoe UI',sans-serif">
        <div id="cadre" style="display:inline-block;padding:24px"><pre class="mermaid" id="schema"></pre></div>
        <script type="module">
          import mermaid from 'https://cdn.jsdelivr.net/npm/mermaid@11/dist/mermaid.esm.min.mjs';
          document.getElementById('schema').textContent = ${JSON.stringify(blocs[i])};
          mermaid.initialize({ startOnLoad: false, theme: 'base', flowchart: { useMaxWidth: false, nodeSpacing: 30, rankSpacing: 50 }, themeVariables: { fontFamily: 'system-ui, Segoe UI, sans-serif', fontSize: '15px', lineColor: '#4A5550', edgeLabelBackground: '#FFFFFF', primaryTextColor: '#1C2421', clusterBkg: '#F4F6F5', clusterBorder: '#DCE1DE' } });
          await mermaid.run({ nodes: [document.getElementById('schema')] });
        </script></body></html>`);
      await page.waitForSelector('#schema svg', { timeout: 30000 });
      await page.locator('#cadre').screenshot({ path: path.join(sortie, noms[i]) });
      console.log(noms[i]);
      await page.close();
    }
  }
  await navigateur.close();
})();
