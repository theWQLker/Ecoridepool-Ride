document.addEventListener("DOMContentLoaded", function () {
  // Update User Role & License Number
  // Chaque compte apparaît deux fois (carte mobile et ligne de tableau) : on
  // lit le rôle et le permis dans le bloc du bouton cliqué, pas le premier
  // élément trouvé dans la page, qui est la carte mobile cachée.
  // EN: read the fields inside the clicked button's own row or card.
  document.querySelectorAll(".update-user").forEach((button) => {
    button.addEventListener("click", async function () {
      const userId = this.dataset.userId;
      const bloc = this.closest("[data-user-row]");
      const role = bloc.querySelector(".role-select").value;
      const licenseInput = bloc.querySelector(".license-input");

      const license = role === "driver" ? licenseInput.value.trim() : null;

      const response = await fetch(`/admin/update-user/${userId}`, {
        method: "PUT",
        headers: { "Content-Type": "application/json" },
        body: JSON.stringify({ role, license_number: license }),
      });

      // Le serveur décide : on affiche son refus au lieu d'un faux succès.
      const data = await response.json().catch(() => ({}));
      if (!response.ok) {
        alert(data.error || "Échec de la mise à jour / Update failed");
        return;
      }
      alert(data.message || "User updated successfully");

      if (role !== "driver") {
        licenseInput.value = "";
        licenseInput.disabled = true;
      } else {
        licenseInput.disabled = false;
      }
    });
  });

  // Search Users - Both table and mobile cards
  const searchInput = document.getElementById("searchUser");
  if (searchInput) {
    searchInput.addEventListener("input", function () {
      const searchTerm = this.value.toLowerCase();

      // Filter table rows
      document.querySelectorAll("#userTable tr").forEach((row) => {
        const name = row.children[0]?.textContent.toLowerCase() || "";
        const email = row.children[1]?.textContent.toLowerCase() || "";
        row.style.display =
          name.includes(searchTerm) || email.includes(searchTerm) ? "" : "none";
      });

      // Filter mobile card view
      document.querySelectorAll(".sm\\:hidden .bg-gray-50").forEach((card) => {
        const name =
          card.querySelector("p:nth-of-type(1)")?.textContent.toLowerCase() ||
          "";
        const email =
          card.querySelector("p:nth-of-type(2)")?.textContent.toLowerCase() ||
          "";
        card.style.display =
          name.includes(searchTerm) || email.includes(searchTerm)
            ? "block"
            : "none";
      });
    });
  }

  // Enable/Disable license field on role change
  document.querySelectorAll(".role-select").forEach((select) => {
    select.addEventListener("change", function () {
      const licenseInput = this.closest("[data-user-row]").querySelector(
        ".license-input"
      );
      if (licenseInput) {
        if (this.value === "driver") {
          licenseInput.disabled = false;
        } else {
          licenseInput.value = "";
          licenseInput.disabled = true;
        }
      }
    });
  });
});
