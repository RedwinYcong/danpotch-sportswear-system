document.addEventListener("DOMContentLoaded", async function () {
    const form = document.getElementById("password-form");
    const errorBox = document.getElementById("password-error");
    const submit = document.getElementById("password-submit");
    const logout = document.getElementById("logout-button");
    const intro = document.getElementById("password-intro");

    function showError(message) {
        errorBox.textContent = message;
        errorBox.hidden = message === "";
    }

    try {
        const state = await DanpotchAuth.session();
        if (!state.authenticated) {
            window.location.replace("login.html");
            return;
        }
        if (state.user.mustChangePassword) {
            intro.textContent = "You must change your initial password before protected application access.";
        }
        form.hidden = false;
        logout.hidden = false;
        document.getElementById("current-password").focus();
    } catch (error) {
        form.hidden = false;
        logout.hidden = false;
        showError(error.message);
    }

    form.addEventListener("submit", async function (event) {
        event.preventDefault();
        if (!form.reportValidity()) return;

        submit.disabled = true;
        showError("");
        try {
            await DanpotchAuth.changePassword(
                form.elements.currentPassword.value,
                form.elements.newPassword.value,
                form.elements.passwordConfirmation.value
            );
            form.reset();
            window.location.assign("dashboard.html");
        } catch (error) {
            showError(error.message);
            if (error.status === 401) {
                window.setTimeout(function () {
                    window.location.replace("login.html");
                }, 800);
            }
        } finally {
            submit.disabled = false;
        }
    });

    logout.addEventListener("click", async function () {
        logout.disabled = true;
        showError("");
        try {
            await DanpotchAuth.logout();
            window.location.replace("login.html");
        } catch (error) {
            showError(error.message);
            logout.disabled = false;
        }
    });
});
