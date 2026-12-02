document.addEventListener("DOMContentLoaded", function () {
    const search = document.getElementById("search");
    const filter = document.getElementById("filter");
    const dialog = document.getElementById("editor");
    const detail = document.getElementById("detail-dialog");
    const form = document.getElementById("record-form");
    const formError = document.getElementById("form-error");
    const addButton = document.getElementById("add-button");
    const saveButton = form.querySelector("button[type=submit]");
    const moneyFields = [
        "sellingPrice",
        "shortsCost",
        "upperJerseyCost",
        "cuttingLaborRate",
        "heatPressingLaborRate",
        "printingLaborRate"
    ];
    let products = [];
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

    function applyRoleNavigation(user) {
        if (window.DanpotchNav && typeof window.DanpotchNav.applyRole === "function") {
            window.DanpotchNav.applyRole(user);
        }
    }

    function render() {
        const tbody = document.getElementById("records");
        const query = search.value.toLowerCase().trim();
        const matching = products.filter(function (item) {
            return (item.name + " " + item.category).toLowerCase().includes(query);
        });

        const headerCells = document.querySelectorAll("table thead th");
        [4, 5].forEach(function (index) {
            if (headerCells[index]) headerCells[index].hidden = isOwner !== true;
        });

        tbody.replaceChildren();
        matching.forEach(function (item) {
            const row = document.createElement("tr");
            const values = [
                item.id,
                item.name,
                item.category,
                money(item.sellingPrice)
            ];
            if (isOwner === true) {
                values.push(money(item.unitCost), money(item.profitPerUnit));
            }
            values.forEach(function (value) {
                cell(row, value);
            });

            const actions = document.createElement("td");
            actionButton(actions, "View", async function () {
                try {
                    const data = await DanpotchAuth.request(
                        "api/products/index.php?id=" + encodeURIComponent(item.id),
                        "GET"
                    );
                    showDetail(data.product);
                } catch (error) {
                    handleError(error);
                }
            });
            if (isOwner) {
                actionButton(actions, "Edit", function () {
                    openEditor(item);
                });
                actionButton(actions, "Delete", function () {
                    removeProduct(item);
                });
                actionButton(actions, "Configure Usage", function () {
                    window.location.href = "inventory.html?section=usage&productId="
                        + encodeURIComponent(item.id);
                });
            }
            row.appendChild(actions);
            tbody.appendChild(row);
        });

        document.getElementById("empty-state").hidden = matching.length > 0;
    }

    async function refresh() {
        const data = await DanpotchAuth.request("api/products/index.php", "GET");
        products = data.products;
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

        addSection("Product Information", [
            ["Product", item.name],
            ["Category", item.category],
            ["Selling price per unit", money(item.sellingPrice), true]
        ]);

        if (isOwner === true) {
            addSection("Production Costs — Owner Only", [
                ["Shorts cost", money(item.shortsCost)],
                ["Upper jersey cost", money(item.upperJerseyCost)],
                ["Cutting labor rate", money(item.cuttingLaborRate)],
                ["Heat pressing labor rate", money(item.heatPressingLaborRate)],
                ["Printing labor rate", money(item.printingLaborRate)]
            ]);

            addSection("Cost and Profit Summary — Owner Only", [
                ["Total unit production cost", money(item.unitCost)],
                ["Estimated profit per unit", money(item.profitPerUnit)]
            ]);
        }

        detail.showModal();
    }

    function applyCategoryRule() {
        const isTopOnly = form.elements.category.value.trim().toLowerCase() === "jersey top only";
        const shortsInput = form.elements.shortsCost;
        shortsInput.readOnly = isTopOnly;
        if (isTopOnly) {
            shortsInput.value = "0.00";
            shortsInput.title = "Shorts cost must be 0.00 for Jersey Top Only products.";
        } else {
            shortsInput.removeAttribute("title");
        }
    }

    function openEditor(item) {
        if (!isOwner) return;

        form.reset();
        formError.textContent = "";
        document.getElementById("dialog-title").textContent = item ? "Edit Record" : "Add Record";
        form.elements.id.value = item ? item.id : "";
        form.elements.name.value = item ? item.name : "";
        form.elements.category.value = item ? item.category : "";
        moneyFields.forEach(function (field) {
            form.elements[field].value = item ? item[field] : "0.00";
        });
        applyCategoryRule();
        dialog.showModal();
    }

    async function removeProduct(item) {
        if (!isOwner || mutationPending) return;
        if (!confirm("Delete " + item.id + "? This cannot be undone.")) return;

        mutationPending = true;
        try {
            await DanpotchAuth.request("api/products/delete.php", "POST", { id: item.id });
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
        if (!isOwner || mutationPending) return;

        mutationPending = true;
        saveButton.disabled = true;
        formError.textContent = "";
        try {
            const values = Object.fromEntries(new FormData(form).entries());
            await DanpotchAuth.request("api/products/save.php", "POST", values);
            dialog.close();
            notify("Record saved successfully.");
            await refresh();
        } catch (error) {
            handleError(error, dialog.open ? formError : null);
        } finally {
            mutationPending = false;
            saveButton.disabled = false;
        }
    });

    form.elements.category.addEventListener("input", applyCategoryRule);
    form.elements.category.addEventListener("change", applyCategoryRule);
    search.addEventListener("input", render);
    filter.addEventListener("change", render);
    addButton.addEventListener("click", function () {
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
            addButton.hidden = !isOwner;
            applyRoleNavigation(session.user);
            document.querySelector(".user-role").textContent =
                session.user.username + " · " + session.user.role;
            await refresh();
        } catch (error) {
            handleError(error);
        }
    })();
});
