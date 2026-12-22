// Page à retrouver après la connexion (?redirect=…, posé par le serveur quand
// un visiteur veut réserver). Seulement un chemin de notre site : « //site »
// ou « https://… » feraient de la connexion un tremplin vers un autre site
// (redirection ouverte).
// EN: return path after login; only a local path, never another site.
function cheminDeRetour() {
  const cible = new URLSearchParams(window.location.search).get("redirect");
  return cible && /^\/(?![\/\\])/.test(cible) ? cible : null;
}

// Le lien d'inscription garde la page d'origine : après l'inscription puis la
// connexion, le visiteur revient au trajet qu'il voulait réserver.
const lienInscription = document.getElementById("register-link");
if (lienInscription && cheminDeRetour()) {
  lienInscription.href = "/register?redirect=" + encodeURIComponent(cheminDeRetour());
}

document
  .getElementById("login-form")
  .addEventListener("submit", async function (event) {
    event.preventDefault();

    const email = document.getElementById("email").value;
    const password = document.getElementById("password").value;

    try {
      // Pas de console.log du corps envoyé : il contient le mot de passe.

      const response = await fetch("/login", {
        method: "POST",
        headers: { "Content-Type": "application/json" },
        body: JSON.stringify({ email, password }),
      });

      const data = await response.json();

      console.log(" Response Status:", response.status);
      console.log(" Response Data:", data);

      if (!response.ok) {
        throw new Error(data.error || "Login failed");
      }

      // Rien n'est copié dans localStorage : la session côté serveur suffit,
      // et cette copie restait lisible par tout script de la page, même
      // après une suspension ou une déconnexion sur un autre onglet.
      // EN: no localStorage copy; the server session is the only source.

      alert(" Login Successful! Redirecting...");

      // Retour à la page d'origine s'il y en a une, sinon selon le rôle.
      if (cheminDeRetour()) {
        window.location.href = cheminDeRetour();
      } else if (data.user.role === "driver") {
        window.location.href = "/driver/dashboard";
      } else if (data.user.role === "admin") {
        window.location.href = "/admin";
      } else if (data.user.role === "employee") {
        window.location.href = "/employee";
      } else {
        window.location.href = "/";
      }
    } catch (error) {
      console.error("❌ Login Error:", error.message);
      document.getElementById("login-error").textContent = error.message;
      document.getElementById("login-error").classList.remove("hidden");
    }
  });
