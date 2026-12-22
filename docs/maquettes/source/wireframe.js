// Vue wireframe (?wf) : la même page sans aucun style de la charte. Le texte qui
// fait comprendre l'écran reste lisible ; le texte secondaire devient des barres ;
// le logo, les images et les avatars deviennent des cases barrées.
if (location.search === "?wf") {
  document.documentElement.className = "wf";
  document.addEventListener("DOMContentLoaded", () => {
    const tous = (s) => document.querySelectorAll(s);
    const caseBarree = (e, l, h) => {
      const c = document.createElement("span");
      c.className = "x";
      c.style.width = l + "px";
      c.style.height = h + "px";
      e.replaceWith(c);
    };
    tous(".logo svg, img, .avatar").forEach((e) => {
      const r = e.getBoundingClientRect();
      // Un élément masqué sur ce format ne doit pas réapparaître en case.
      if (!r.width) e.remove();
      else caseBarree(e, r.width, r.height);
    });

    // Texte secondaire : phrases d'aide, commentaires, détails d'adresse,
    // modèle du véhicule, pied de page.
    const secondaire = [...tous(".pied span, .pied a, .filtres p, .reserver > p.petit, .avis li p, .etapes .petit, .trajet .energie")];
    tous(".lignes dt").forEach((dt) => {
      if (["Modèle", "Véhicule"].includes(dt.textContent)) secondaire.push(dt.nextElementSibling);
    });
    for (const e of secondaire) {
      const barre = document.createElement("span");
      barre.className = "barre";
      barre.append(...e.childNodes);
      e.append(barre);
    }

    // Les champs sont vides : un nombre de filtres actifs n'aurait pas de sens.
    tous(".filtres-bouton").forEach((e) => { e.textContent = "Filtres"; });
    tous("input[type=text]").forEach((e) => { e.value = ""; e.placeholder = ""; });
    tous("input[type=checkbox]").forEach((e) => { e.checked = false; });
    tous("option").forEach((e) => { e.textContent = ""; });
  });
}
