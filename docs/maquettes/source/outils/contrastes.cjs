// Calcule les ratios de contraste WCAG 2.x des couples couleur / fond de la charte.
// Formule officielle : luminance relative sRGB, puis (L1 + 0,05) / (L2 + 0,05).
// Lancer : node docs/maquettes/source/outils/contrastes.cjs
const lin = (c) => { c /= 255; return c <= 0.03928 ? c / 12.92 : ((c + 0.055) / 1.055) ** 2.4; };
const lum = (hex) => {
  const n = parseInt(hex.slice(1), 16);
  return 0.2126 * lin(n >> 16) + 0.7152 * lin((n >> 8) & 255) + 0.0722 * lin(n & 255);
};
const ratio = (a, b) => { const [x, y] = [lum(a), lum(b)].sort((p, q) => q - p); return (x + 0.05) / (y + 0.05); };

// [usage, couleur, fond, seuil exigé]
const couples = [
  ['Texte du bouton principal (blanc sur vert)', '#FFFFFF', '#15803D', 4.5],
  ['Bouton principal survolé (blanc sur vert foncé)', '#FFFFFF', '#14532D', 4.5],
  ['Lien vert sur blanc', '#15803D', '#FFFFFF', 4.5],
  ['Lien vert sur fond de page', '#15803D', '#F4F6F5', 4.5],
  ['Logo vert sur barre blanche (graphique)', '#15803D', '#FFFFFF', 3],
  ['Encre sur blanc', '#1C2421', '#FFFFFF', 4.5],
  ['Encre sur fond de page', '#1C2421', '#F4F6F5', 4.5],
  ['Texte secondaire sur blanc', '#4A5550', '#FFFFFF', 4.5],
  ['Texte secondaire sur fond de page', '#4A5550', '#F4F6F5', 4.5],
  ['Texte discret sur blanc', '#5E6A65', '#FFFFFF', 4.5],
  ['Texte discret sur fond de page', '#5E6A65', '#F4F6F5', 4.5],
  ['Encre sur teinte verte (confirmation)', '#1C2421', '#E8F3EC', 4.5],
  ['Vert sur teinte verte (icône de confirmation)', '#15803D', '#E8F3EC', 3],
  ['Bordure de champ sur blanc (graphique)', '#76817C', '#FFFFFF', 3],
  ['Contour de focus sur blanc (graphique)', '#1C2421', '#FFFFFF', 3],
  ['Contour de focus sur vert (graphique)', '#1C2421', '#15803D', 3],
  ['Statut neutre : encre secondaire sur gris', '#3D4743', '#E9EDEB', 4.5],
  ['Statut ambre : texte sur fond ambre', '#7A4100', '#FDF0D5', 4.5],
  ['Statut rouge : texte sur fond rouge', '#9B1C1C', '#FCE9E9', 4.5],
  ['Message d\'erreur rouge sur blanc', '#9B1C1C', '#FFFFFF', 4.5],
  ['Bande ambre de statut sur blanc (graphique)', '#B45309', '#FFFFFF', 3],
];

const lignes = couples.map(([u, c, f, s]) => {
  const r = ratio(c, f);
  return `| ${u} | \`${c}\` | \`${f}\` | ${r.toFixed(2).replace('.', ',')}:1 | ${s.toString().replace('.', ',')}:1 | ${r >= s ? 'conforme' : 'NON CONFORME'} |`;
});
console.log('| Usage | Couleur | Fond | Ratio mesuré | Seuil | Résultat |');
console.log('|---|---|---|---|---|---|');
console.log(lignes.join('\n'));
if (typeof module !== 'undefined') module.exports = { ratio };
