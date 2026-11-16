document.addEventListener("DOMContentLoaded", function () {
    const STATUSES = [
        "Pending",
        "Design Preparation",
        "Design Approved",
        "In Production",
        "Quality Checking",
        "Ready for Pickup",
        "Completed"
    ];
    const form = document.getElementById("record-form");
    const editor = document.getElementById("editor");
    const detail = document.getElementById("detail-dialog");
    const statusDialog = document.getElementById("status-dialog");
    const statusForm = document.getElementById("status-form");
    const formError = document.getElementById("form-error");
    const statusError = document.getElementById("status-error");
    const search = document.getElementById("search");
    const filter = document.getElementById("filter");
    const viewSelect = document.getElementById("order-view");
    const addButton = document.getElementById("add-button");
    const saveButton = form.querySelector("button[type=submit]");
    const statusSaveButton = statusForm.querySelector("button[type=submit]");
    const emptyState = document.getElementById("empty-state");
    const sortSelect = document.createElement("select");
    let orders = [];
    let customers = [];
    let products = [];
    let isOwner = false;
    let mutationPending = false;
    let refreshGeneration = 0;
    let editingOrder = null;

    sortSelect.id = "order-sort";
    sortSelect.setAttribute("aria-label", "Sort orders");
    [
        ["due-asc", "Due Date: Earliest First"],
        ["due-desc", "Due Date: Latest First"],
        ["id-desc", "Order Number: Highest First"],
        ["id-asc", "Order Number: Lowest First"],
        ["quantity-desc", "Quantity: Highest First"],
        ["quantity-asc", "Quantity: Lowest First"],
        ["total-desc", "Total: Highest First"],
        ["total-asc", "Total: Lowest First"],
        ["balance-desc", "Balance: Highest First"],
        ["balance-asc", "Balance: Lowest First"]
    ].forEach(function (optionData) {
        const option = document.createElement("option");
        option.value = optionData[0];
        option.textContent = optionData[1];
        sortSelect.appendChild(option);
    });
    sortSelect.value = "due-asc";
    document.querySelector(".toolbar").insertBefore(sortSelect, addButton);
    setSelect(filter, [{ value: "", label: "All records" }].concat(
        STATUSES.map(function (status) { return { value: status, label: status }; })
    ));
    setSelect(document.getElementById("status-value"), STATUSES.map(function (status) {
        return { value: status, label: status };
    }));

    function toCents(value) {
        const match = /^(-?)(\d+)(?:\.(\d{1,2}))?$/.exec(String(value === null || value === undefined ? "0" : value));
        if (!match) return 0n;
        const cents = BigInt(match[2]) * 100n + BigInt(((match[3] || "") + "00").slice(0, 2));
        return match[1] === "-" ? -cents : cents;
    }

    function fromCents(value) {
        const negative = value < 0n;
        const absolute = negative ? -value : value;
        const result = (absolute / 100n).toString() + "." + (absolute % 100n).toString().padStart(2, "0");
        return negative ? "-" + result : result;
    }

    function money(value) {
        const cents = toCents(value);
        const negative = cents < 0n;
        const absolute = negative ? -cents : cents;
        const whole = (absolute / 100n).toString().replace(/\B(?=(\d{3})+(?!\d))/g, ",");
        const fraction = (absolute % 100n).toString().padStart(2, "0");
        return (negative ? "-₱" : "₱") + whole + "." + fraction;
    }

    function compareMoney(left, right) {
        const a = toCents(left);
        const b = toCents(right);
        return a < b ? -1 : a > b ? 1 : 0;
    }

    function multiplyMoney(value, quantity) {
        return fromCents(toCents(value) * BigInt(quantity));
    }

    function subtractMoney(left, right) {
        return fromCents(toCents(left) - toCents(right));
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

    function localDate() {
        const now = new Date();
        now.setMinutes(now.getMinutes() - now.getTimezoneOffset());
        return now.toISOString().slice(0, 10);
    }

    function sortedOrders() {
        const records = orders.slice();
        const type = sortSelect.value;
        records.sort(function (a, b) {
            switch (type) {
                case "due-desc": return b.due.localeCompare(a.due);
                case "due-asc": return a.due.localeCompare(b.due);
                case "id-desc": return b.id.localeCompare(a.id, undefined, { numeric: true });
                case "id-asc": return a.id.localeCompare(b.id, undefined, { numeric: true });
                case "quantity-desc": return b.quantity - a.quantity;
                case "quantity-asc": return a.quantity - b.quantity;
                case "total-desc": return compareMoney(b.totalAmount, a.totalAmount);
                case "total-asc": return compareMoney(a.totalAmount, b.totalAmount);
                case "balance-desc": return compareMoney(b.remainingBalance, a.remainingBalance);
                case "balance-asc": return compareMoney(a.remainingBalance, b.remainingBalance);
                default: return a.due.localeCompare(b.due);
            }
        });
        return records;
    }

    function render() {
        const tbody = document.getElementById("records");
        const query = search.value.toLowerCase().trim();
        const matching = sortedOrders().filter(function (item) {
            const searchText = [item.id, item.team, item.customerName]
                .map(function (value) { return value || ""; })
                .join(" ")
                .toLowerCase();
            return searchText.includes(query) && (!filter.value || item.status === filter.value);
        });

        tbody.replaceChildren();
        matching.forEach(function (item) {
            const row = document.createElement("tr");
            cell(row, item.id);
            cell(row, item.customerName);
            cell(row, item.team);
            cell(row, item.quantity);
            cell(row, money(item.totalAmount));
            const balanceCell = cell(row, money(item.remainingBalance));
            balanceCell.appendChild(document.createElement("br"));
            const payment = document.createElement("small");
            payment.textContent = item.paymentStatus;
            balanceCell.appendChild(payment);
            const dueCell = cell(row, item.due);
            if (item.deadlinePriority) {
                dueCell.appendChild(document.createElement("br"));
                const deadline = document.createElement("small");
                deadline.textContent = item.deadlinePriority;
                if (item.daysRemaining !== null) {
                    deadline.textContent += " (" + item.daysRemaining + " days)";
                }
                dueCell.appendChild(deadline);
            }
            cell(row, item.status);

            if (viewSelect.value === "deleted") {
                const retained = document.createElement("small");
                retained.textContent = "Retained until restored";
                row.cells[0].appendChild(document.createElement("br"));
                row.cells[0].appendChild(retained);
            }

            const actions = document.createElement("td");
            actionButton(actions, "View", function () {
                showOrder(item.id);
            });
            if (viewSelect.value === "active") {
                actionButton(actions, "Edit", function () {
                    openEditor(item);
                });
                actionButton(actions, "Status", function () {
                    openStatus(item);
                });
                actionButton(actions, "Archive", function () {
                    changeLifecycle(item, "archive");
                });
                if (isOwner) {
                    actionButton(actions, "Delete", function () {
                        changeLifecycle(item, "delete");
                    });
                }
            } else if (viewSelect.value === "archived") {
                actionButton(actions, "Restore", function () {
                    changeLifecycle(item, "restore");
                });
                if (isOwner) {
                    actionButton(actions, "Delete", function () {
                        changeLifecycle(item, "delete");
                    });
                }
            } else if (isOwner) {
                actionButton(actions, "Restore", function () {
                    changeLifecycle(item, "restore");
                });
            }
            row.appendChild(actions);
            tbody.appendChild(row);
        });

        emptyState.hidden = matching.length > 0;
        if (matching.length === 0) {
            if (orders.length > 0) {
                emptyState.textContent = "No matching records found.";
            } else if (customers.length === 0 || products.length === 0) {
                emptyState.textContent = "No orders found. Add a Customer and an active Product before creating orders.";
            } else {
                emptyState.textContent = "No " + viewSelect.value + " orders found.";
            }
        }
    }

    async function refresh() {
        const generation = ++refreshGeneration;
        const requestedView = viewSelect.value;
        const data = await DanpotchAuth.request(
            "api/orders/index.php?view=" + encodeURIComponent(requestedView),
            "GET"
        );
        if (generation !== refreshGeneration || requestedView !== viewSelect.value) return;
        orders = data.orders;
        render();
    }

    async function loadOptions() {
        const responses = await Promise.all([
            DanpotchAuth.request("api/customers/index.php", "GET"),
            DanpotchAuth.request("api/products/index.php", "GET")
        ]);
        customers = responses[0].customers;
        products = responses[1].products.filter(function (product) {
            return product.isActive;
        });
        render();
    }

    async function showOrder(id) {
        try {
            const data = await DanpotchAuth.request(
                "api/orders/index.php?id=" + encodeURIComponent(id),
                "GET"
            );
            const item = data.order;
            const container = document.getElementById("detail-content");
            const deadline = item.deadlinePriority
                ? item.deadlinePriority + " (" + item.daysRemaining + " days)"
                : "Not calculated for this lifecycle/status";
            const lines = [
                "Order: " + item.id,
                "Customer: " + item.customerName + (item.customerPhone ? " — " + item.customerPhone : ""),
                "Team: " + (item.team || ""),
                "Product: " + item.productName + " — " + item.productCategory,
                "Design: " + (item.design || ""),
                "Sizes: " + (item.sizes || ""),
                "Quantity: " + item.quantity + " configured units",
                "Unit selling price: " + money(item.unitSellingPrice),
                "Shorts cost snapshot: " + money(item.shortsCost),
                "Upper jersey cost snapshot: " + money(item.upperJerseyCost),
                "Cutting labor rate snapshot: " + money(item.cuttingLaborRate),
                "Heat pressing labor rate snapshot: " + money(item.heatPressingLaborRate),
                "Printing labor rate snapshot: " + money(item.printingLaborRate),
                "Unit production cost: " + money(item.unitProductionCost),
                "Gross amount: " + money(item.grossAmount),
                "Discount type: " + item.discountType,
                "Discount value: " + item.discountValue,
                "Discount amount: " + money(item.discountAmount),
                "Total amount: " + money(item.totalAmount),
                "Estimated production cost: " + money(item.estimatedProductionCost),
                "Estimated profit: " + money(item.estimatedProfit),
                "Down payment recorded: " + money(item.downPayment),
                "Total payments received: " + money(item.paymentsReceived),
                "Remaining balance: " + money(item.remainingBalance),
                "Payment status: " + item.paymentStatus,
                "Order status: " + item.status,
                "Order date: " + item.date,
                "Due date: " + item.due,
                "Deadline: " + deadline,
                "Lifecycle: " + item.lifecycle,
                "Notes: " + (item.notes || "")
            ];

            container.replaceChildren();
            lines.forEach(function (line) {
                const paragraph = document.createElement("p");
                paragraph.textContent = line;
                container.appendChild(paragraph);
            });
            const heading = document.createElement("h3");
            heading.textContent = "Status History";
            container.appendChild(heading);
            if (item.statusHistory.length === 0) {
                const paragraph = document.createElement("p");
                paragraph.textContent = "No status history recorded.";
                container.appendChild(paragraph);
            } else {
                item.statusHistory.forEach(function (entry) {
                    const paragraph = document.createElement("p");
                    const previous = entry.previousStatus || "Initial status";
                    const actor = entry.changedByName || entry.changedBy || "System";
                    paragraph.textContent = entry.changedAt + ": " + previous + " → " +
                        entry.newStatus + " by " + actor + (entry.notes ? " — " + entry.notes : "");
                    container.appendChild(paragraph);
                });
            }
            detail.showModal();
        } catch (error) {
            handleError(error);
        }
    }

    function selectedProduct(id) {
        return products.find(function (product) { return product.id === id; });
    }

    function updateFinancialDisplay(record) {
        const product = record ? null : selectedProduct(form.elements.productId.value);
        const price = record ? record.unitSellingPrice : product ? product.sellingPrice : "0.00";
        const cost = record ? record.unitProductionCost : product ? product.unitCost : "0.00";
        document.getElementById("field-price").value = price;
        document.getElementById("field-cost").value = cost;
        updatePreview();
    }

    function discountFromGross(gross, discountType, discountValue) {
        if (discountType === "PERCENTAGE") {
            const percentInHundredths = toCents(discountValue);
            const numerator = toCents(gross) * percentInHundredths;
            return fromCents((numerator + 5000n) / 10000n);
        }
        if (discountType === "FIXED") {
            return fromCents(toCents(discountValue));
        }
        return "0.00";
    }

    function updatePreview() {
        const quantity = form.elements.quantity.value;
        const preview = document.getElementById("order-preview");
        if (!/^[1-9]\d*$/.test(quantity)) {
            preview.textContent = "Enter a positive whole-number quantity.";
            return;
        }
        const price = document.getElementById("field-price").value || "0.00";
        const cost = document.getElementById("field-cost").value || "0.00";
        const gross = multiplyMoney(price, quantity);
        const production = multiplyMoney(cost, quantity);
        const discount = discountFromGross(
            gross,
            editingOrder ? editingOrder.discountType : "NONE",
            editingOrder ? editingOrder.discountValue : "0.00"
        );
        const total = subtractMoney(gross, discount);
        preview.textContent = "Gross sales: " + money(gross) +
            " | Discount: " + money(discount) +
            " | Total sales: " + money(total) +
            " | Production cost: " + money(production) +
            " | Estimated profit: " + money(subtractMoney(total, production));
    }

    function openEditor(item) {
        if (viewSelect.value !== "active") return;
        if (customers.length === 0) {
            notify("Add a Customer before creating an order.");
            return;
        }
        if (!item && products.length === 0) {
            notify("Add an active Product before creating an order.");
            return;
        }

        form.reset();
        formError.textContent = "";
        editingOrder = item || null;
        document.getElementById("dialog-title").textContent = item ? "Edit Record" : "Add Record";
        form.elements.id.value = item ? item.id : "";
        setSelect(form.elements.customerId, customers.map(function (customer) {
            return {
                value: customer.id,
                label: customer.name + (customer.phone ? " — " + customer.phone : "")
            };
        }), item ? item.customerId : undefined);

        const productOptions = products.map(function (product) {
            return {
                value: product.id,
                label: product.name + " — " + product.category + " (" + money(product.sellingPrice) + ")"
            };
        });
        if (item && !selectedProduct(item.productId)) {
            productOptions.push({
                value: item.productId,
                label: item.productName + " — " + item.productCategory + " (inactive)"
            });
        }
        setSelect(form.elements.productId, productOptions, item ? item.productId : undefined);
        form.elements.productId.disabled = Boolean(item);
        form.elements.team.value = item ? item.team || "" : "";
        form.elements.design.value = item ? item.design || "" : "";
        form.elements.sizes.value = item ? item.sizes || "" : "";
        form.elements.quantity.value = item ? item.quantity : 1;
        form.elements.date.value = item ? item.date : localDate();
        form.elements.due.value = item ? item.due : "";
        form.elements.notes.value = item ? item.notes || "" : "";
        updateFinancialDisplay(item || null);
        editor.showModal();
    }

    function openStatus(item) {
        statusForm.reset();
        statusError.textContent = "";
        document.getElementById("status-order-id").value = item.id;
        document.getElementById("status-value").value = item.status;
        statusDialog.showModal();
    }

    async function changeLifecycle(item, action) {
        if (mutationPending) return;
        const confirmations = {
            archive: "Archive " + item.id + "? You can restore it anytime.",
            delete: "Soft-delete " + item.id + "? It will be retained until restored.",
            restore: "Restore " + item.id + " to Active Orders?"
        };
        if (!confirm(confirmations[action])) return;

        mutationPending = true;
        try {
            await DanpotchAuth.request("api/orders/lifecycle.php", "POST", {
                id: item.id,
                action: action
            });
            notify(action === "delete" ? "Order moved to retained deleted orders." : "Order " + action + "d successfully.");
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
        const quantity = form.elements.quantity.value;
        if (!/^[1-9]\d*$/.test(quantity)) {
            formError.textContent = "Quantity must be a positive whole number.";
            return;
        }
        if (!form.elements.date.value || !form.elements.due.value ||
            form.elements.due.value < form.elements.date.value) {
            formError.textContent = "Enter valid dates; due date must not precede order date.";
            return;
        }

        mutationPending = true;
        saveButton.disabled = true;
        formError.textContent = "";
        try {
            await DanpotchAuth.request("api/orders/save.php", "POST", {
                id: form.elements.id.value,
                customerId: form.elements.customerId.value,
                productId: form.elements.productId.value,
                team: form.elements.team.value,
                design: form.elements.design.value,
                sizes: form.elements.sizes.value,
                quantity: quantity,
                date: form.elements.date.value,
                due: form.elements.due.value,
                notes: form.elements.notes.value
            });
            editor.close();
            notify("Record saved successfully.");
            await refresh();
        } catch (error) {
            handleError(error, editor.open ? formError : null);
        } finally {
            mutationPending = false;
            saveButton.disabled = false;
        }
    });

    statusForm.addEventListener("submit", async function (event) {
        event.preventDefault();
        if (mutationPending) return;
        mutationPending = true;
        statusSaveButton.disabled = true;
        statusError.textContent = "";
        try {
            await DanpotchAuth.request("api/orders/status.php", "POST", {
                id: document.getElementById("status-order-id").value,
                status: document.getElementById("status-value").value
            });
            statusDialog.close();
            notify("Order status updated.");
            await refresh();
        } catch (error) {
            handleError(error, statusDialog.open ? statusError : null);
        } finally {
            mutationPending = false;
            statusSaveButton.disabled = false;
        }
    });

    form.addEventListener("input", updatePreview);
    form.elements.productId.addEventListener("change", function () {
        updateFinancialDisplay(null);
    });
    search.addEventListener("input", render);
    filter.addEventListener("change", render);
    sortSelect.addEventListener("change", render);
    addButton.addEventListener("click", function () {
        openEditor(null);
    });
    viewSelect.addEventListener("change", async function () {
        addButton.hidden = viewSelect.value !== "active";
        const help = document.getElementById("order-view-help");
        if (viewSelect.value === "deleted") {
            help.textContent = "Deleted orders are retained until restored. No automatic 30-day deletion is performed.";
        } else if (viewSelect.value === "archived") {
            help.textContent = "Archived orders remain available until you restore or delete them.";
        } else {
            help.textContent = "Archive completed orders or soft-delete unwanted orders. Deleted orders are retained until restored.";
        }
        try {
            await refresh();
        } catch (error) {
            handleError(error);
        }
    });
    document.getElementById("close-dialog").addEventListener("click", function () {
        editor.close();
    });
    document.getElementById("cancel-dialog").addEventListener("click", function () {
        editor.close();
    });
    editor.addEventListener("close", function () {
        editingOrder = null;
    });
    document.getElementById("close-detail").addEventListener("click", function () {
        detail.close();
    });
    document.getElementById("close-status").addEventListener("click", function () {
        statusDialog.close();
    });
    document.getElementById("cancel-status").addEventListener("click", function () {
        statusDialog.close();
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
            document.querySelector(".user-role").textContent =
                session.user.username + " · " + session.user.role;
            await Promise.all([loadOptions(), refresh()]);
        } catch (error) {
            handleError(error);
        }
    })();
});
