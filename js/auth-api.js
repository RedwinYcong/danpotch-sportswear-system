/* Authenticated API requests. localStorage is never used for credentials or CSRF. */
window.DanpotchAuth = (function () {
    let csrfToken = "";

    async function request(path, method, body) {
        const headers = { "Accept": "application/json" };
        const options = {
            method: method,
            credentials: "same-origin",
            headers: headers
        };

        if (method !== "GET") {
            headers["Content-Type"] = "application/json";
            options.body = JSON.stringify(body || {});
        }
        if (csrfToken !== "") {
            headers["X-CSRF-Token"] = csrfToken;
        }

        let response;
        try {
            response = await fetch(path, options);
        } catch (error) {
            const networkError = new Error("Unable to reach the server. Check Apache and try again.");
            networkError.code = "NETWORK_ERROR";
            throw networkError;
        }

        let payload;
        try {
            payload = await response.json();
        } catch (error) {
            const responseError = new Error("The server returned an invalid response.");
            responseError.code = "INVALID_RESPONSE";
            responseError.status = response.status;
            throw responseError;
        }

        if (payload.data && typeof payload.data.csrfToken === "string") {
            csrfToken = payload.data.csrfToken;
        }

        if (!response.ok || !payload.ok) {
            const apiError = new Error(
                payload.error && payload.error.message
                    ? payload.error.message
                    : "The request could not be completed."
            );
            apiError.code = payload.error ? payload.error.code : "REQUEST_FAILED";
            apiError.status = response.status;
            throw apiError;
        }

        return payload.data;
    }

    function session() {
        return request("api/auth/session.php", "GET");
    }

    function login(username, password) {
        return request("api/auth/login.php", "POST", {
            username: username,
            password: password
        });
    }

    function changePassword(currentPassword, newPassword, passwordConfirmation) {
        return request("api/auth/change-password.php", "POST", {
            currentPassword: currentPassword,
            newPassword: newPassword,
            passwordConfirmation: passwordConfirmation
        });
    }

    function logout() {
        return request("api/auth/logout.php", "POST", {});
    }

    function applicationDestination(user) {
        return user.mustChangePassword ? "change-password.html" : "dashboard.html";
    }

    return {
        request: request,
        session: session,
        login: login,
        changePassword: changePassword,
        logout: logout,
        applicationDestination: applicationDestination
    };
})();
