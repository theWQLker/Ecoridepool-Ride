// Contrastes WCAG 2.1 des couples de la charte : (L1 + 0,05) / (L2 + 0,05).
//   node docs/maquettes/source/outils/contrastes.cjs
const lin = (v) => (v /= 255) <= 0.03928 ? v / 12.92 : ((v + 0.055) / 1.055) ** 2.4;
const lum = (h) => [1, 3, 5].reduce((s, i, k) => s + lin(parseInt(h.slice(i, i + 2), 16)) * [0.2126, 0.7152, 0.0722][k], 0);
const ratio = (a, b) => { const [x, y] = [lum(a), lum(b)].sort((p, q) => q - p); return (x + 0.05) / (y + 0.05); };

// [usage, couleur, fond, seuil]
const couples = [
  ['Texte du bouton principal', '#ffffff', '#15803d', 4.5],
  ['Vert du logo sur blanc', '#15803d', '#ffffff', 3],
  ['Bouton principal sur fond de page', '#15803d', '#f4f4f3', 3],
  ['Texte sur blanc', '#1f2937', '#ffffff', 4.5],
  ['Texte sur fond de page', '#1f2937', '#f4f4f3', 4.5],
  ['Texte secondaire sur blanc', '#4b5563', '#ffffff', 4.5],
  ['Texte secondaire sur fond de page', '#4b5563', '#f4f4f3', 4.5],
  ['Texte d’un bouton inactif ou du menu actif', '#4b5563', '#eceae7', 4.5],
  ['Statut en attente sur blanc', '#b45309', '#ffffff', 4.5],
  ['Statut en attente sur fond de page', '#b45309', '#f4f4f3', 4.5],
  ['Statut en attente sur ligne choisie', '#b45309', '#f7f6f4', 4.5],
  ['Statut refusé sur blanc', '#b91c1c', '#ffffff', 4.5],
  ['Statut refusé sur fond de page', '#b91c1c', '#f4f4f3', 4.5],
  ['Bordure de champ sur blanc', '#4b5563', '#ffffff', 3],
  ['Bordure de champ sur fond de page', '#4b5563', '#f4f4f3', 3],
  ['Contour de focus sur blanc', '#1f2937', '#ffffff', 3],
  ['Contour de focus sur fond de page', '#1f2937', '#f4f4f3', 3],
  ['Bord « électrique » sur la carte', '#15803d', '#ffffff', 3],
  ['Bord « hybride » sur la carte', '#65a30d', '#ffffff', 3],
  ['Repère sur blanc', '#1e4e79', '#ffffff', 4.5],
  ['Repère sur sa teinte', '#1e4e79', '#e4edf5', 4.5],
  ['Attente sur sa teinte', '#8a3c06', '#fdf0dd', 4.5],
  ['Refus sur sa teinte', '#b91c1c', '#fdecec', 4.5],
  ['Statut neutre', '#1f2937', '#eceae7', 4.5],
  ['Blanc sur le bloc du solde', '#ffffff', '#1e4e79', 4.5],
  ['Texte secondaire sur le bloc du solde', '#dbe7f2', '#1e4e79', 4.5],
  ['Contour de focus sur le bloc du solde', '#ffffff', '#1e4e79', 3],
];
let echecs = 0;
for (const [usage, c, f, seuil] of couples) {
  const r = ratio(c, f);
  if (r < seuil) echecs++;
  console.log(`| ${usage} | ${c} | ${f} | ${r.toFixed(2).replace('.', ',')}:1 | ${String(seuil).replace('.', ',')}:1 | ${r >= seuil ? 'conforme' : 'NON CONFORME'} |`);
}
console.log(`${couples.length} couples, ${echecs} échec(s)`);
process.exitCode = echecs ? 1 : 0;
