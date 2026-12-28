// Aides à l'écran des pages refaites. Sans ce fichier, tout marche encore : les
// formulaires partent au serveur, qui décide et répond par une page complète.
// Rien n'est écrit en HTML brut : textContent, ou une page déjà échappée par Twig.
// EN: progressive enhancement only. Every form works without this file, and no value
// is ever inserted as raw HTML.

const un = (selecteur, dans = document) => dans.querySelector(selecteur);
const tous = (selecteur, dans = document) => [...dans.querySelectorAll(selecteur)];
const credits = (n) => `${n} crédit${n > 1 ? "s" : ""}`;

// ── Message après une action ───────────────────────────────────────────────
// Le focus va sur le refus ou la réussite : il est lu, et visible.
un("[data-focus]")?.focus();

// ── Boutons qui ouvrent un bloc (Filtres, Modifier la recherche) ───────────
document.addEventListener("click", (event) => {
  const bouton = event.target.closest("[data-ouvre]");
  if (!bouton) return;
  const ouvert = document.getElementById(bouton.dataset.ouvre).classList.toggle("ouvert");
  bouton.setAttribute("aria-expanded", ouvert);
});

// ── Double envoi ───────────────────────────────────────────────────────────
// Un deuxième clic pendant l'envoi est ignoré. Le serveur refuse aussi une
// deuxième réservation : ici, on évite seulement un message inutile.
document.addEventListener("submit", (event) => {
  const form = event.target;
  if (event.defaultPrevented || form.method !== "post") return;
  if (form.dataset.envoye) {
    event.preventDefault();
    return;
  }
  form.dataset.envoye = "1";
  event.submitter?.setAttribute("aria-disabled", "true");
});
// Retour arrière : le navigateur peut ressortir la page telle qu'elle était.
window.addEventListener("pageshow", () => {
  tous("form[data-envoye]").forEach((form) => delete form.dataset.envoye);
  tous("[aria-disabled]").forEach((bouton) => bouton.removeAttribute("aria-disabled"));
});

// ── Filtres : la liste change sans recharger la page ───────────────────────
const recherche = document.getElementById("recherche");
if (recherche) {
  let attente;
  let requete;

  const actualiser = async () => {
    // Une réponse lente à l'ancien filtre ne doit pas remplacer la nouvelle.
    requete?.abort();
    requete = new AbortController();
    const { signal } = requete;

    const criteres = new URLSearchParams(new FormData(recherche));
    [...criteres].forEach(([nom, valeur]) => valeur === "" && criteres.delete(nom));
    const adresse = recherche.action + (criteres.size ? `?${criteres}` : "");
    document.getElementById("resultats").setAttribute("aria-busy", "true");

    try {
      const reponse = await fetch(adresse, { signal });
      const page = new DOMParser().parseFromString(await reponse.text(), "text/html");
      const zones = tous("[data-maj]");
      // Une page d'erreur n'a pas ces zones : on la montre telle quelle.
      if (zones.some((zone) => !page.getElementById(zone.id))) throw new Error("page inattendue");
      zones.forEach((zone) => zone.replaceWith(page.getElementById(zone.id)));
      // Les champs restent en place (le focus y est) : seul leur état change.
      tous("[form=recherche][id], #recherche [id]").forEach((champ) => {
        for (const attribut of ["aria-invalid", "aria-describedby"]) {
          const valeur = page.getElementById(champ.id).getAttribute(attribut);
          valeur ? champ.setAttribute(attribut, valeur) : champ.removeAttribute(attribut);
        }
      });
      history.replaceState(null, "", adresse);
      document.title = page.title;
      document.getElementById("annonce").textContent = un("#resultats h1").textContent;
    } catch (erreur) {
      if (erreur.name !== "AbortError") location.assign(adresse);
    }
  };

  // « sans les hybrides » précise « Écologique » : décocher l'une efface l'autre. Le CSS
  // montre la ligne, ici on dit seulement à un lecteur d'écran qu'elle est apparue.
  // EN: unchecking the main box clears the sub-option. CSS alone shows or hides it.
  const { eco, no_hybrid: sansHybrides } = recherche.elements;
  const suivreEco = () => {
    if (!eco.checked) sansHybrides.checked = false;
    eco.setAttribute("aria-expanded", eco.checked);
  };
  eco.addEventListener("input", suivreEco);
  window.addEventListener("pageshow", suivreEco);

  // Un filtre est relié au formulaire par son attribut « form ».
  tous("#filtres input, #filtres select").forEach((filtre) =>
    filtre.addEventListener("input", () => {
      clearTimeout(attente);
      attente = setTimeout(actualiser, 400);
    }),
  );
}

// ── Réservation : places, total, puis confirmation ─────────────────────────
// Les montants ne servent qu'à l'affichage : le serveur refait le calcul.
const reservation = document.getElementById("reservation");
if (reservation) {
  const places = reservation.elements.passenger_count;
  const prix = Number(reservation.dataset.prix);
  const solde = Number(reservation.dataset.solde);
  const ecrire = (nom, texte) => tous(`[data-texte="${nom}"]`).forEach((zone) => (zone.textContent = texte));

  const calculer = () => {
    const nombre = Math.min(Math.max(Math.trunc(Number(places.value)) || 1, 1), Number(places.max));
    const total = nombre * prix;
    const reste = solde - total;
    ecrire("total", credits(total));
    ecrire("bouton", `Participer pour ${credits(total)}`);
    ecrire("payer", `Confirmer et payer ${credits(total)}`);
    ecrire("places", `${nombre} place${nombre > 1 ? "s" : ""}`);
    ecrire("reste-nom", reste >= 0 ? "Solde après réservation" : "Il vous manque");
    ecrire("reste", credits(Math.abs(reste)));
    ecrire("manque", `Solde insuffisant : cette réservation coûte ${credits(total)}.`);
    un('[data-texte="reste"]', reservation).classList.toggle("rouge", reste < 0);
    un("[data-si-possible]", reservation).hidden = reste < 0;
    un("[data-si-manque]", reservation).hidden = reste >= 0;
    return nombre;
  };

  places.addEventListener("input", calculer);
  tous("[data-pas]", reservation).forEach((bouton) =>
    bouton.addEventListener("click", () => {
      places.value = Math.min(Math.max(calculer() + Number(bouton.dataset.pas), 1), Number(places.max));
      const nombre = calculer();
      document.getElementById("annonce").textContent =
        `${nombre} place${nombre > 1 ? "s" : ""}, total ${credits(nombre * prix)}`;
    }),
  );
  calculer();

  const fenetre = document.getElementById("confirmation");
  reservation.addEventListener("submit", (event) => {
    // Sans <dialog>, le serveur affiche lui-même l'étape de confirmation.
    if (!fenetre.showModal) return;
    event.preventDefault();
    un("form", fenetre).elements.passenger_count.value = calculer();
    fenetre.showModal();
    un("h2", fenetre).focus();
  });
  // Échap et le bouton ferment la fenêtre ; le navigateur rend alors le focus.
  un("[data-ferme]", fenetre).addEventListener("click", () => fenetre.close());
}

// ── Inscription ────────────────────────────────────────────────────────────
const inscription = document.getElementById("inscription");
if (inscription) {
  const vehicule = document.getElementById("vehicule");
  const obligatoires = tous("[data-requis]", vehicule);
  // Un champ caché et obligatoire bloquerait l'envoi d'un passager.
  const afficherVehicule = () => {
    const conduit = inscription.elements.role.value === "driver";
    vehicule.hidden = !conduit;
    obligatoires.forEach((champ) => (champ.required = conduit));
  };
  inscription.addEventListener("change", afficherVehicule);
  window.addEventListener("pageshow", afficherVehicule);
  afficherVehicule();

  const { password, password_confirm: confirmation } = inscription.elements;
  const comparer = () =>
    confirmation.setCustomValidity(password.value === confirmation.value ? "" : "Les deux mots de passe sont différents.");
  password.addEventListener("input", comparer);
  confirmation.addEventListener("input", comparer);
}

// ── Mes crédits : le bouton dit le montant choisi ──────────────────────────
const recharge = document.getElementById("recharge");
recharge?.addEventListener("change", () => {
  un("button", recharge).textContent = `Ajouter ${recharge.elements.amount.value} crédits`;
});

// ── Publier un trajet : prix conseillé et gain ─────────────────────────────
// Les nombres (minimum, km par crédit, commission) viennent de CreditRules, par la page.
// Ici on ne refait que l'affichage : le serveur recalcule et décide.
// EN: display only. The figures come from the server rules, and the server decides.
const publier = document.getElementById("publier");
if (publier) {
  const { distance_km: distance, price_per_seat: prix, total_seats: places, vehicle_id: voiture } = publier.elements;
  const minimum = Number(publier.dataset.minimum);
  const commission = Number(publier.dataset.commission);
  const ecrire = (nom, texte) => (un(`[data-prix="${nom}"]`, publier).textContent = texte);
  // Pas plus de places que la voiture choisie. Sans voiture, la limite de la page reste.
  const placesMax = places.max;
  // Tant que la personne n'a pas choisi son prix, il suit le prix conseillé.
  let choisi = prix.value !== "";

  const calculer = () => {
    places.max = voiture.selectedOptions[0]?.dataset.places ?? placesMax;
    const km = Number(distance.value);
    const conseil = km >= 1 ? Math.max(minimum, Math.ceil(km / Number(publier.dataset.km))) : 0;
    document.getElementById("conseil").hidden = !conseil;
    ecrire("conseil", conseil);
    ecrire("bornes", conseil ? `de ${minimum} à ${conseil}` : `${minimum} au minimum`);
    conseil ? (prix.max = conseil) : prix.removeAttribute("max");
    if (!choisi) prix.value = conseil || "";

    const net = (Number(prix.value) || conseil) - commission;
    const nombre = Number(places.value);
    ecrire("net", net > 0 ? `${net} par place` : `votre prix moins ${commission}`);
    un('[data-prix="total-ligne"]', publier).hidden = !(net > 0 && nombre >= 1);
    ecrire("total", credits(net * nombre));
    return conseil;
  };

  publier.addEventListener("input", (event) => {
    if (event.target === prix) choisi = prix.value !== "";
    calculer();
  });
  tous("[data-ajuste]", publier).forEach((bouton) =>
    bouton.addEventListener("click", () => {
      const conseil = calculer();
      const voulu = (Number(prix.value) || conseil || minimum) + Number(bouton.dataset.ajuste);
      prix.value = Math.min(Math.max(voulu, minimum), conseil || voulu);
      choisi = true;
      calculer();
      document.getElementById("annonce").textContent = `Prix : ${credits(Number(prix.value))} par place`;
    }),
  );
  calculer();
}
