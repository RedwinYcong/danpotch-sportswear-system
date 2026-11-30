document.addEventListener("DOMContentLoaded", async function () {
    try {
        const session = await DanpotchAuth.session();
        if (!session.authenticated) {
            window.location.replace("login.html");
            return;
        }
        if (session.user.mustChangePassword) {
            window.location.replace("change-password.html");
            return;
        }
        if (window.DanpotchNav) window.DanpotchNav.applyRole(session.user);
        document.querySelector(".user-role").textContent =
            session.user.fullName + " · " + session.user.role;
    } catch (error) {
        if (error.status === 401) {
            window.location.replace("login.html");
            return;
        }
        if (error.code === "PASSWORD_CHANGE_REQUIRED") {
            window.location.replace("change-password.html");
            return;
        }
        notify(error.message || "Unable to load your account.");
        return;
    }

    const form = document.getElementById("settings-form");
    const data = loadData();
    Object.keys(data.settings).forEach(function (key) {
        if (form.elements[key]) form.elements[key].value = data.settings[key];
    });
    form.addEventListener("submit", function (event) {
        event.preventDefault();
        const latest = loadData();
        const values = Object.fromEntries(new FormData(form).entries());
        if (!values.businessName.trim() || Number(values.threshold) < 0) return notify("Enter a business name and valid threshold.");
        values.threshold = Number(values.threshold);
        latest.settings = values;
        saveData(latest);
        notify("Settings saved.");
    });
    document.getElementById("export-json").addEventListener("click", function () {
        downloadText("jersey-backup.json", JSON.stringify(loadData(), null, 4), "application/json");
    });
    document.getElementById("import-json").addEventListener("change", async function (event) {
        const file = event.target.files[0];
        if (!file) return;
        try {
            const imported = JSON.parse(await file.text());
            if (!Array.isArray(imported.archivedOrders)) imported.archivedOrders = [];
            if (!Array.isArray(imported.deletedOrders)) imported.deletedOrders = [];
            const arrays = ["customers", "products", "inventory", "orders", "archivedOrders", "deletedOrders", "payments", "production", "movements", "expenses"];
            if (!imported || arrays.some(function (key) { return !Array.isArray(imported[key]); }) || !imported.settings || typeof imported.settings !== "object") throw new Error("Missing required data collections.");
            if (arrays.some(function (key) { return imported[key].some(function (item) { return !item || typeof item !== "object" || (key !== "expenses" && key !== "movements" && typeof item.id !== "string"); }); })) throw new Error("Invalid record format.");
            if (!confirm("Replace all browser data with this backup?")) return;
            saveData(imported);
            location.reload();
        } catch (error) {
            notify("Import failed: " + error.message);
        }
    });
    document.getElementById("reset-data").addEventListener("click", function () {
        if (!confirm("Reset ALL records to demo data? Your current data will be lost.")) return;
        saveData(demoData());
        location.reload();
    });
});
