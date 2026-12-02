document.addEventListener("DOMContentLoaded", function () {
    const search = document.getElementById("search");
    const filter = document.getElementById("filter");
    const dialog = document.getElementById("editor");
    const detail = document.getElementById("detail-dialog");
    const form = document.getElementById("record-form");
    const formError = document.getElementById("form-error");
    const saveButton = form.querySelector("button[type=submit]");
    const fields = ["name", "phone", "email", "team", "address", "notes"];
    let customers = [];
    let editingId = "";
    let isOwner = false;
    let mutationPending = false;

    function money(value) {
        return new Intl.NumberFormat("en-PH", {
            style: "currency",
            currency: "PHP"
        }).format(Number(value) || 0);
    }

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
        const tbody = document.getElementById("records");
        const query = search.value.toLowerCase().trim();
        const matching = customers.filter(function (item) {
            const searchText = [item.id, item.name, item.team, item.phone]
                .map(function (value) { return value || ""; })
                .join(" ")
                .toLowerCase();
            return searchText.includes(query);
        });

        tbody.replaceChildren();
        matching.forEach(function (item) {
            const row = document.createElement("tr");
            [
                item.id,
                item.name,
                item.phone,
                item.team,
                item.orderCount,
                money(item.totalValue)
            ].forEach(function (value) {
                cell(row, value);
            });

            const actions = document.createElement("td");
            actionButton(actions, "View", async function () {
                try {
                    const data = await DanpotchAuth.request(
                        "api/customers/index.php?id=" + encodeURIComponent(item.id),
                        "GET"
                    );
                    showDetail(data.customer);
                } catch (error) {
                    handleError(error);
                }
            });
            actionButton(actions, "Edit", function () {
                openEditor(item);
            });
            if (isOwner) {
                actionButton(actions, "Delete", function () {
                    removeCustomer(item);
                });
            }
            row.appendChild(actions);
            tbody.appendChild(row);
        });

        document.getElementById("empty-state").hidden = matching.length > 0;
    }

    async function refresh() {
        const data = await DanpotchAuth.request("api/customers/index.php", "GET");
        customers = data.customers;
        render();
    }

    function showDetail(item) {
        const container = document.getElementById("detail-content");
        container.replaceChildren();

        function addSection(title, fields) {
            const section = document.createElement("section");
            section.className = "record-detail-section";

            const heading = document.createElement("h3");
            heading.textContent = title;
            section.appendChild(heading);

            const grid = document.createElement("dl");
            grid.className = "record-detail-grid";

            fields.forEach(function (field) {
                const wrapper = document.createElement("div");
                wrapper.className = "record-detail-field";

                if (field[2]) {
                    wrapper.classList.add("record-detail-wide");
                }

                const label = document.createElement("dt");
                label.textContent = field[0];

                const value = document.createElement("dd");
                value.textContent =
                    field[1] === null ||
                    field[1] === undefined ||
                    field[1] === ""
                        ? "—" : String(field[1]);

                wrapper.append(label, value);
                grid.appendChild(wrapper);
            });

            section.appendChild(grid);
            container.appendChild(section);
        }

        addSection("Customer Information", [
            ["Customer", item.name],
            ["Team", item.team]
        ]);

        addSection("Contact Information", [
            ["Phone", item.phone],
            ["Email", item.email],
            ["Address", item.address, true]
        ]);

        const history = document.createElement("section");
        history.className = "record-detail-section";

        const heading = document.createElement("h3");
        heading.textContent = "Order History";
        history.appendChild(heading);

        if (item.orders.length === 0) {
            const paragraph = document.createElement("p");
            paragraph.textContent = "No orders";
            history.appendChild(paragraph);
        } else {
            item.orders.forEach(function (order) {
                const row = document.createElement("div");
                row.className = "record-history-entry record-order-history";

                const id = document.createElement("span");
                id.textContent = order.id;

                const amount = document.createElement("span");
                amount.textContent = money(order.totalValue);

                row.append(id, amount);
                history.appendChild(row);
            });
        }

        container.appendChild(history);

        addSection("Notes", [
            ["Customer notes", item.notes, true]
        ]);

        detail.showModal();
    }

    function openEditor(item) {
        editingId = item ? item.id : "";
        form.reset();
        formError.textContent = "";
        document.getElementById("dialog-title").textContent = item ? "Edit Record" : "Add Record";
        form.elements.id.value = editingId;
        fields.forEach(function (field) {
            form.elements[field].value = item && item[field] ? item[field] : "";
        });
        dialog.showModal();
    }

    async function removeCustomer(item) {
        if (mutationPending) return;
        if (!confirm("Delete " + item.id + "? This cannot be undone.")) return;

        mutationPending = true;
        try {
            await DanpotchAuth.request("api/customers/delete.php", "POST", { id: item.id });
            notify("Record deleted.");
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
        if (!values.name.trim() || !values.phone.trim()) {
            formError.textContent = "Name and phone number are required.";
            return;
        }

        mutationPending = true;
        saveButton.disabled = true;
        formError.textContent = "";
        try {
            await DanpotchAuth.request("api/customers/save.php", "POST", values);
            dialog.close();
            editingId = "";
            notify("Record saved successfully.");
            await refresh();
        } catch (error) {
            handleError(error, dialog.open ? formError : null);
        } finally {
            mutationPending = false;
            saveButton.disabled = false;
        }
    });

    search.addEventListener("input", render);
    filter.addEventListener("change", render);
    document.getElementById("add-button").addEventListener("click", function () {
        openEditor(null);
    });
    document.getElementById("close-dialog").addEventListener("click", function () {
        dialog.close();
    });
    document.getElementById("cancel-dialog").addEventListener("click", function () {
        dialog.close();
    });
    document.getElementById("close-detail").addEventListener("click", function () {
        detail.close();
    });

    (async function initialize() {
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
            await refresh();
        } catch (error) {
            handleError(error);
        }
    })();
});
