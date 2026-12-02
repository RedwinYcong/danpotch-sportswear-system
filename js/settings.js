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

        document.getElementById("settings-account-name").textContent =
            session.user.fullName;

        document.getElementById("settings-account-role").textContent =
            session.user.role;

        document.getElementById("settings-content").hidden = false;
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

});
