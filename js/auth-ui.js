window.DanpotchNav = (function () {
    // Role-based navigation is driven only by the session already fetched by
    // each page. This helper never starts its own session or sign-out flow.
    const RESTRICTED_LINKS = [
    "inventory.html",
    "payments.html",
    "reports.html",
    "users.html"
];

    function setRestrictedLinks(hidden) {
        RESTRICTED_LINKS.forEach(function (href) {
            const link = document.querySelector('.nav-link[href="' + href + '"]');
            if (link) link.hidden = hidden;
        });
    }

    // Hide restricted navigation until an authenticated session confirms the
    // role. No session is started here; each page owns its own session flow.
    setRestrictedLinks(true);

    function applyRole(user) {
        setRestrictedLinks(!(user && user.role === "Owner"));
    }

    return { applyRole: applyRole };
})();

(function () {
    function initSidebarSignOut() {
        var button = document.querySelector(".sidebar-signout");
        if (!button) return;

        button.addEventListener("click", async function () {
            if (!window.confirm("Are you sure you want to sign out?")) return;

            button.disabled = true;
            try {
                window.dispatchEvent(new CustomEvent("danpotch:signout-start"));
            } catch (error) {
                // Event dispatch is best-effort; sign-out continues below.
            }
            try {
                await window.DanpotchAuth.session();
                await window.DanpotchAuth.logout();
                window.location.replace("login.html");
            } catch (error) {
                window.alert(error.message || "Unable to sign out. Please try again.");
                button.disabled = false;
            }
        });
    }

    function initPasswordToggle() {
        var toggle = document.querySelector(".password-toggle");
        var password = document.getElementById("password");
        if (!toggle || !password) return;

        toggle.addEventListener("click", function () {
            var show = password.type === "password";
            password.type = show ? "text" : "password";
            toggle.setAttribute("aria-pressed", show ? "true" : "false");
            toggle.setAttribute("aria-label", show ? "Hide password" : "Show password");
            password.focus();
        });
    }

    document.addEventListener("DOMContentLoaded", function () {
        initSidebarSignOut();
        initPasswordToggle();
    });
})();
