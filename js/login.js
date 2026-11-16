document.addEventListener("DOMContentLoaded", async function () {
    const form = document.getElementById("login-form");
    const errorBox = document.getElementById("login-error");
    const submit = document.getElementById("login-submit");
    const username = document.getElementById("username");
    const password = document.getElementById("password");

    function showError(message) {
        errorBox.textContent = message;
        errorBox.hidden = message === "";
    }

    try {
        const state = await DanpotchAuth.session();
        if (state.authenticated) {
            window.location.replace(DanpotchAuth.applicationDestination(state.user));
            return;
        }
        form.hidden = false;
        username.focus();
    } catch (error) {
        form.hidden = false;
        showError(error.message);
    }

    form.addEventListener("submit", async function (event) {
        event.preventDefault();
        if (!form.reportValidity()) return;

        submit.disabled = true;
        showError("");
        try {
            const result = await DanpotchAuth.login(username.value, password.value);
            password.value = "";
            window.location.assign(DanpotchAuth.applicationDestination(result.user));
        } catch (error) {
            showError(error.message);
            password.select();
        } finally {
            submit.disabled = false;
        }
    });
});
