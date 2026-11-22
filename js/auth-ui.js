(function () {
    function initSidebarSignOut() {
        var button = document.querySelector(".sidebar-signout");
        if (!button) return;

        button.addEventListener("click", async function () {
            if (!window.confirm("Are you sure you want to sign out?")) return;

            button.disabled = true;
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
