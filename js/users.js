/* MariaDB-backed User Management. The server enforces Owner-only access. */
document.addEventListener("DOMContentLoaded", function () {
    const table = document.getElementById("records");
    const dialog = document.getElementById("editor");
    const form = document.getElementById("record-form");
    const search = document.getElementById("search");
    const errorBox = document.getElementById("form-error");
    const addButton = document.getElementById("add-button");
    const saveButton = form.querySelector("button[type=submit]");
    const passwordField = form.elements.password;
    const confirmationField = form.elements.passwordConfirmation;
    let users = [];
    let editingId = "";
    let isOwner = false;
    let mutationPending = false;

    function handleError(error, target) {
        if (error.status === 401) {
            window.location.replace("login.html");
            return;
        }
        if (error.code === "PASSWORD_CHANGE_REQUIRED") {
            window.location.replace("change-password.html");
            return;
        }

        const message = error.message || "The request could not be completed.";
        if (target) {
            target.textContent = message;
        } else {
            notify(message);
        }
    }

    function render() {
        const query = search.value.toLowerCase().trim();
        const matching = users.filter(function (item) {
            const searchText = [item.fullName, item.username, item.role, item.status]
                .map(function (value) { return value || ""; })
                .join(" ")
                .toLowerCase();
            return searchText.includes(query);
        });

        table.replaceChildren();
        matching.forEach(function (item) {
            const row = document.createElement("tr");
            [item.fullName, item.username, item.role].forEach(function (value) {
                cell(row, value);
            });

            const statusCell = document.createElement("td");
            const statusLabel = document.createElement("span");
            statusLabel.className = "user-status-label";
            statusLabel.textContent = item.status;

            if (item.status === "Active") {
                statusLabel.classList.add("user-status-active");
            } else if (item.status === "Inactive") {
                statusLabel.classList.add("user-status-inactive");
            }

            statusCell.appendChild(statusLabel);
            row.appendChild(statusCell);

            const actions = document.createElement("td");
            actionButton(actions, "Edit", function () { openEditor(item); });
            if (isOwner && item.status === "Active") {
                actionButton(actions, "Deactivate", function () { deactivateUser(item); });
            }
            row.appendChild(actions);
            table.appendChild(row);
        });

        document.getElementById("empty-state").hidden = matching.length > 0;
    }

    async function refresh() {
        const data = await DanpotchAuth.request("api/users/index.php", "GET");
        users = data.users;
        render();
    }

    function openEditor(record) {
        const creating = !record;
        editingId = record ? record.id : "";
        form.reset();
        errorBox.textContent = "";
        document.getElementById("dialog-title").textContent = creating ? "Add Record" : "Edit Record";
        form.elements.id.value = editingId;
        form.elements.fullName.value = record ? record.fullName : "";
        form.elements.username.value = record ? record.username : "";
        form.elements.role.value = record ? record.role : "Employee";
        form.elements.status.value = record ? record.status : "Active";
        passwordField.value = "";
        confirmationField.value = "";
        passwordField.required = creating;
        confirmationField.required = creating;
        passwordField.placeholder = creating ? "" : "Leave blank to keep the current password";
        confirmationField.placeholder = creating ? "" : "Leave blank to keep the current password";
        dialog.showModal();
    }

    async function deactivateUser(item) {
        if (mutationPending) return;
        if (!confirm("Deactivate " + item.username + "? This does not delete the account.")) return;

        mutationPending = true;
        try {
            await DanpotchAuth.request("api/users/deactivate.php", "POST", { id: item.id });
            notify("Account deactivated.");
            await refresh();
        } catch (error) {
            handleError(error);
        } finally {
            mutationPending = false;
        }
    }

    form.addEventListener("submit", async function (event) {
        event.preventDefault();
        if (mutationPending) return;

        const values = Object.fromEntries(new FormData(form).entries());
        if (!values.fullName.trim() || !values.username.trim()) {
            errorBox.textContent = "Full name and username are required.";
            return;
        }
        if (!editingId && !values.password) {
            errorBox.textContent = "An initial password is required.";
            return;
        }
        if (values.password && values.password !== values.passwordConfirmation) {
            errorBox.textContent = "Password confirmation does not match.";
            return;
        }
        if (values.passwordConfirmation && !values.password) {
            errorBox.textContent = "Enter a password or leave both password fields blank.";
            return;
        }

        const wasCreating = !editingId;
        mutationPending = true;
        saveButton.disabled = true;
        errorBox.textContent = "";
        try {
            await DanpotchAuth.request("api/users/save.php", "POST", {
                id: editingId,
                fullName: values.fullName,
                username: values.username,
                role: values.role,
                status: values.status,
                password: values.password,
                passwordConfirmation: values.passwordConfirmation
            });
            dialog.close();
            editingId = "";
            notify(wasCreating ? "Account created." : "Record saved successfully.");
            await refresh();
        } catch (error) {
            handleError(error, dialog.open ? errorBox : null);
        } finally {
            mutationPending = false;
            saveButton.disabled = false;
        }
    });

    search.addEventListener("input", render);
    addButton.addEventListener("click", function () { openEditor(null); });
    document.getElementById("close-dialog").addEventListener("click", function () { dialog.close(); });
    document.getElementById("cancel-dialog").addEventListener("click", function () { dialog.close(); });

    (async function initialize() {
        addButton.hidden = true;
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

            isOwner = session.user.role === "Owner";
            if (window.DanpotchNav) window.DanpotchNav.applyRole(session.user);
            document.querySelector(".user-role").textContent =
                session.user.fullName + " · " + session.user.role;

            if (!isOwner) {
                addButton.hidden = true;
                document.getElementById("empty-state").textContent = "Owner access is required.";
                document.getElementById("empty-state").hidden = false;
                notify("Owner access is required to manage user accounts.");
                return;
            }

            addButton.hidden = false;
            await refresh();
        } catch (error) {
            handleError(error);
        }
    })();
});
