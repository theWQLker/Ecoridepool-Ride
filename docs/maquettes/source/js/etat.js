// Outil de maquette uniquement (pas destiné à l'application).
// ?wf affiche le wireframe ; #etat choisit l'état montré (#confirmation, #confirmee...).
// Un élément marqué data-etat="a b" n'est visible que dans les états a ou b.
(function () {
  if (location.search.indexOf('wf') !== -1) document.documentElement.classList.add('wf');
  var etat = location.hash.slice(1) || 'defaut';
  document.documentElement.dataset.vue = etat;
  document.querySelectorAll('[data-etat]').forEach(function (el) {
    el.hidden = el.dataset.etat.split(' ').indexOf(etat) === -1;
  });
  // data-valeur-<etat>="..." : valeur d'un champ propre à un état (la date recherchée, par exemple).
  document.querySelectorAll('input').forEach(function (el) {
    var v = el.getAttribute('data-valeur-' + etat);
    if (v !== null) el.value = v;
  });
})();
