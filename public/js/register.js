// public/js/register.js

document.addEventListener("DOMContentLoaded", function () {
  const form = document.getElementById("registerForm");

  form.addEventListener("submit", async function (event) {
    event.preventDefault();

    // Build payload as before
    const rawRole = document.getElementById("role").value.toLowerCase();
    const role = rawRole === "passenger" ? "user" : rawRole;
    const payload = {
      name: document.getElementById("name").value,
      email: document.getElementById("email").value,
      password: document.getElementById("password").value,
      password_confirm: form.elements.password_confirm.value,
      phone_number: document.getElementById("phone_number").value,
      role: role,
    };
    if (role === "driver") {
      const commitment = document.getElementById("driver_commitment");
      payload.driver_commitment = commitment.checked ? commitment.value : null;
      payload.make = document.getElementById("make").value || null;
      payload.model = document.getElementById("model").value || null;
      payload.year = document.getElementById("year").value || null;
      payload.plate = document.getElementById("plate").value || null;
      payload.seats = document.getElementById("seats").value || null;
      payload.energy_type =
        document.getElementById("energy_type").value || null;
    }

    // Pas de console.log(payload) : il contient le mot de passe en clair,
    // lisible par toute personne qui ouvre la console sur ce poste.

    try {
      const response = await fetch("/register", {
        method: "POST",
        headers: { "Content-Type": "application/json" },
        body: JSON.stringify(payload),
      });

      // Try to parse JSON, else fall back to text
      let data, raw;
      try {
        data = await response.json();
      } catch (e) {
        raw = await response.text();
        console.warn("Failed to parse JSON, raw response:", raw);
      }

      if (response.ok) {
        alert("Compte créé. Vous pouvez vous connecter.");
        // La page d'origine suit (?redirect=…) ; login.js la vérifie.
        const retour = new URLSearchParams(window.location.search).get("redirect");
        window.location.href = retour
          ? "/login?redirect=" + encodeURIComponent(retour)
          : "/login";
      } else {
        // Le serveur explique son refus en français : on montre sa phrase.
        alert(data?.error || raw || `Inscription refusée (${response.status}).`);
      }
    } catch (networkError) {
      console.error("Network or JS error during registration:", networkError);
      alert("Le serveur ne répond pas. Vérifiez votre connexion et réessayez.");
    }
  });
});
