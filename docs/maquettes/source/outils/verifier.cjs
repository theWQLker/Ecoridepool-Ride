// Mesure dans le navigateur, sur chaque page rendue : contraste des textes et
// des bordures de champ, taille des cibles, étiquettes, débordement, vert unique.
//   NODE_PATH=<dossier>/node_modules node docs/maquettes/source/outils/verifier.cjs
const path = require('path');
const fs = require('fs');
const { pathToFileURL } = require('url');
const { chromium } = require('playwright-core');

const source = path.resolve(__dirname, '..');
const pages = fs.readdirSync(source).filter((f) => f.endsWith('.html') && !['charte.html', 'enchainement.html'].includes(f));
const mobilesSeuls = ['01c-liste-filtres', '12-avis', '15-mes-trajets', '15b-mes-trajets-conducteur', '16-mes-credits'];
const bureauSeuls = ['10-accueil', '11-litiges', '13-utilisateurs', '14-statistiques', '17-publier', '18-conducteurs-a-valider'];

function mesurer() {
  const rgb = (c) => (c.match(/[\d.]+/g) || []).map(Number);
  const lum = ([r, g, b]) => [r, g, b].map((v) => { v /= 255; return v <= 0.03928 ? v / 12.92 : ((v + 0.055) / 1.055) ** 2.4; })
    .reduce((s, v, i) => s + v * [0.2126, 0.7152, 0.0722][i], 0);
  const ratio = (a, b) => { const [x, y] = [lum(a), lum(b)].sort((p, q) => q - p); return (x + 0.05) / (y + 0.05); };
  const fond = (el) => {
    for (; el; el = el.parentElement) {
      const c = rgb(getComputedStyle(el).backgroundColor);
      if (c.length === 3 || c[3] === 1) return c;
    }
    return [255, 255, 255];
  };
  const visible = (el) => { const r = el.getBoundingClientRect(); return r.width > 1 && r.height > 1 && !el.closest('.masque'); };
  const erreurs = [];
  let textes = 0, mini = 99;
  const nom = (el) => `${el.tagName.toLowerCase()}.${el.className} « ${el.textContent.trim().slice(0, 40)} »`;
  for (const el of document.body.querySelectorAll('*')) {
    if (!visible(el) || el.closest('svg')) continue;
    const s = getComputedStyle(el);
    if ([...el.childNodes].some((n) => n.nodeType === 3 && n.textContent.trim())) {
      const r = ratio(rgb(s.color), fond(el));
      textes++; mini = Math.min(mini, r);
      if (r < 4.5) erreurs.push(`contraste ${r.toFixed(2)} ${nom(el)}`);
      if (parseFloat(s.fontSize) < 12) erreurs.push(`texte de ${s.fontSize} ${nom(el)}`);
    }
    if (el.scrollWidth > el.clientWidth + 1 && s.display !== 'inline' && el.clientWidth > 0 && !['INPUT', 'SELECT', 'TEXTAREA'].includes(el.tagName))
      erreurs.push(`débordement ${el.scrollWidth - el.clientWidth}px ${nom(el)}`);
    if (['INPUT', 'SELECT', 'TEXTAREA'].includes(el.tagName) && el.scrollWidth > el.clientWidth + 1) erreurs.push(`valeur coupée ${el.id}`);
  }
  for (const el of document.querySelectorAll('a, button, input, select, textarea')) {
    if (!visible(el)) continue;
    // Pour une case ou un bouton radio, c'est toute l'étiquette qui se touche.
    const cible = ['checkbox', 'radio'].includes(el.type) ? el.closest('label') : el;
    const r = cible.getBoundingClientRect();
    if (r.height < 43.5 || r.width < 43.5) erreurs.push(`cible ${Math.round(r.width)}x${Math.round(r.height)} ${nom(el)}`);
    if (['INPUT', 'SELECT', 'TEXTAREA'].includes(el.tagName)) {
      if (!el.labels.length && !el.getAttribute('aria-label')) erreurs.push(`champ sans étiquette ${el.id}`);
      if (!['checkbox', 'radio'].includes(el.type)) {
        const bloc = el.closest('.cellule') || el;
        const s = getComputedStyle(bloc);
        const cote = ['Top', 'Right', 'Bottom', 'Left'].find((c) => parseFloat(s[`border${c}Width`]) > 0);
        if (cote) {
          const b = ratio(rgb(s[`border${cote}Color`]), fond(bloc.parentElement));
          if (b < 3) erreurs.push(`bordure de champ ${b.toFixed(2)} ${el.id}`);
        }
      }
    }
  }
  const verts = [...document.querySelectorAll('*')].filter((el) => visible(el) && getComputedStyle(el).backgroundColor === 'rgb(21, 128, 61)').length;
  if (verts > 1) erreurs.push(`${verts} actions vertes`);
  return { erreurs, textes, mini, verts };
}

(async () => {
  const navigateur = await chromium.launch();
  let total = 0, mini = 99, textes = 0;
  for (const fichier of pages) {
    const base = fichier.replace('.html', '');
    const formats = [['bureau', 1440, 900], ['mobile', 390, 844]].filter(([f]) =>
      !(f === 'bureau' && mobilesSeuls.includes(base)) && !(f === 'mobile' && bureauSeuls.includes(base)));
    for (const [format, width, height] of formats) {
      const page = await navigateur.newPage({ viewport: { width, height } });
      await page.goto(pathToFileURL(path.join(source, fichier)).href, { waitUntil: 'networkidle' });
      const r = await page.evaluate(mesurer);
      total += r.erreurs.length; textes += r.textes; mini = Math.min(mini, r.mini);
      console.log(`${base} ${format} : ${r.textes} textes, minimum ${r.mini.toFixed(2)}:1, ${r.verts} action verte, ${r.erreurs.length} défaut(s)`);
      r.erreurs.forEach((e) => console.log('   ' + e));
      await page.close();
    }
  }
  console.log(`TOTAL : ${textes} textes mesurés, contraste minimum ${mini.toFixed(2)}:1, ${total} défaut(s)`);
  await navigateur.close();
})();
