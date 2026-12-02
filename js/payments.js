/* Authenticated, MariaDB-backed payment records. No localStorage is used. */
document.addEventListener("DOMContentLoaded", function () {
    const PAYMENT_TYPES = ["Down Payment", "Additional Payment"];
    const METHODS = ["Cash", "GCash", "Maya", "Bank Transfer"];
    const CONFLICT_CODES = [
        "PAYMENT_EXCEEDS_BALANCE",
        "ORDER_NOT_ACTIVE",
        "ORDER_NOT_FOUND",
        "TRANSACTION_CONFLICT"
    ];

    const search = document.getElementById("search");
    const filter = document.getElementById("filter");
    const addButton = document.getElementById("add-button");
    const tbody = document.getElementById("records");
    const emptyState = document.getElementById("empty-state");
    const dialog = document.getElementById("editor");
    const form = document.getElementById("record-form");
    const formError = document.getElementById("form-error");
    const saveButton = form.querySelector("button[type=submit]");
    const detail = document.getElementById("detail-dialog");
    const detailContent = document.getElementById("detail-content");
    const notification = document.getElementById("notification");
    const verificationNotice = document.getElementById("verification-notice");
    const verificationMessage = document.getElementById("verification-message");
    const verifyAckButton = document.getElementById("verify-ack-button");

    let payments = [];
    let activeOrders = [];
    let eligibleOrders = [];
    let isOwner = false;
    let csrfReady = false;
    let paymentsLoaded = false;
    let ordersLoaded = false;
    let mutationPending = false;
    let editorLocked = false;
    let creationLocked = false;
    let reviewRequired = false;
    let amountEdited = false;
    let viewState = "loading";
    let refreshGeneration = 0;
    let refreshFailed = false;
    let detailGeneration = 0;

    function toCents(value) {
        const match = /^(-?)(\d+)(?:\.(\d{1,2}))?$/.exec(
            String(value === null || value === undefined ? "0" : value)
        );
        if (!match) return 0n;
        const cents = BigInt(match[2]) * 100n + BigInt(((match[3] || "") + "00").slice(0, 2));
        return match[1] === "-" ? -cents : cents;
    }

    function fromCents(value) {
        const negative = value < 0n;
        const absolute = negative ? -value : value;
        const result = (absolute / 100n).toString() + "." +
            (absolute % 100n).toString().padStart(2, "0");
        return negative ? "-" + result : result;
    }

    function isValidMoney(value) {
        return typeof value === "string" && /^-?\d{1,20}(?:\.\d{1,2})?$/.test(value.trim());
    }

    function money(value) {
        if (!isValidMoney(value)) return "Unavailable";
        const cents = toCents(value);
        const negative = cents < 0n;
        const absolute = negative ? -cents : cents;
        const whole = (absolute / 100n).toString().replace(/\B(?=(\d{3})+(?!\d))/g, ",");
        const fraction = (absolute % 100n).toString().padStart(2, "0");
        return (negative ? "-₱" : "₱") + whole + "." + fraction;
    }

    function compareMoney(left, right) {
        const leftCents = toCents(left);
        const rightCents = toCents(right);
        return leftCents < rightCents ? -1 : leftCents > rightCents ? 1 : 0;
    }

    function localDate() {
        const now = new Date();
        now.setMinutes(now.getMinutes() - now.getTimezoneOffset());
        return now.toISOString().slice(0, 10);
    }

    function isRealDate(value) {
        if (!/^\d{4}-\d{2}-\d{2}$/.test(value)) return false;
        const parts = value.split("-");
        const year = Number(parts[0]);
        const month = Number(parts[1]);
        const day = Number(parts[2]);
        const date = new Date(year, month - 1, day);
        date.setFullYear(year);
        return date.getFullYear() === year &&
            date.getMonth() === month - 1 &&
            date.getDate() === day;
    }

    function normalizeAmount(value) {
        const trimmed = String(value === null || value === undefined ? "" : value).trim();
        if (!/^\d{1,11}(?:\.\d{1,2})?$/.test(trimmed)) return null;
        const cents = toCents(trimmed);
        if (cents <= 0n) return null;
        return fromCents(cents);
    }

    function isValidPayment(item) {
        return Boolean(item) && typeof item === "object" && !Array.isArray(item) &&
            typeof item.id === "string" && item.id !== "" &&
            typeof item.orderId === "string" && item.orderId !== "" &&
            typeof item.date === "string" && isRealDate(item.date) &&
            isValidMoney(item.amount) && toCents(item.amount) > 0n &&
            typeof item.method === "string" && item.method.trim() !== "" &&
            typeof item.paymentType === "string" && item.paymentType !== "";
    }

    function isValidOrder(item) {
        return Boolean(item) && typeof item === "object" && !Array.isArray(item) &&
            typeof item.id === "string" && item.id !== "" &&
            typeof item.lifecycle === "string" &&
            isValidMoney(item.remainingBalance) &&
            isValidMoney(item.paymentsReceived) &&
            isValidMoney(item.totalAmount);
    }

    function requireArray(container, key, label, validator) {
        const value = container ? container[key] : undefined;
        if (!Array.isArray(value) || value.some(function (item) {
            return !validator(item);
        })) {
            const error = new Error("The " + label + " response was invalid.");
            error.code = "INVALID_RESPONSE";
            throw error;
        }
        return value;
    }

    function isAuthRedirect(error) {
        return Boolean(error) && (
            error.status === 401 ||
            error.code === "AUTHENTICATION_REQUIRED" ||
            error.code === "PASSWORD_CHANGE_REQUIRED"
        );
    }

    function isUncertain(error) {
        return Boolean(error) && (
            error.code === "NETWORK_ERROR" ||
            error.code === "INVALID_RESPONSE" ||
            (typeof error.status === "number" && error.status >= 500)
        );
    }

    function isConflict(error) {
        return Boolean(error) && (
            error.status === 409 ||
            CONFLICT_CODES.includes(error.code)
        );
    }

    function clearNotification() {
        if (!notification) return;
        notification.textContent = "";
        notification.hidden = true;
    }

    function showVerification(message) {
        verificationMessage.textContent = message;
        verifyAckButton.disabled = true;
        verificationNotice.hidden = false;
    }

    function enableVerificationAck() {
        verifyAckButton.disabled = false;
    }

    function hideVerification() {
        verificationNotice.hidden = true;
        verificationMessage.textContent = "";
        verifyAckButton.disabled = true;
    }

    function handleError(error, target) {
        if (!error) return;
        if (isAuthRedirect(error)) {
            if (error.code === "PASSWORD_CHANGE_REQUIRED") {
                window.location.replace("change-password.html");
            } else {
                window.location.replace("login.html");
            }
            return;
        }
        const message = error.message || "The request could not be completed.";
        if (target) target.textContent = message;
        else notify(message);
    }

    function showStatus(message, state) {
        viewState = state;
        tbody.replaceChildren();
        emptyState.textContent = message;
        emptyState.hidden = false;
    }

    function updateAddButtonState() {
        const ready = isOwner && paymentsLoaded && ordersLoaded && csrfReady &&
            !mutationPending && !creationLocked;
        // Visibility is role-controlled; `disabled` remains the secondary guard
        // while payment records and order balances are still loading.
        addButton.hidden = !isOwner;
        addButton.disabled = !ready;
        if (!isOwner) {
            addButton.title = "Only Owners can record payments.";
        } else if (creationLocked) {
            addButton.title = "Verify the previous payment before recording another.";
        } else if (!csrfReady) {
            addButton.title = "The session token is unavailable. Reload the page.";
        } else if (!paymentsLoaded || !ordersLoaded) {
            addButton.title = "Payment records or order balances are not available yet.";
        } else {
            addButton.title = "";
        }
    }

    function render() {
        tbody.replaceChildren();
        const query = search.value.toLowerCase().trim();
        const methodFilter = filter.value;
        const rows = payments.slice().sort(function (a, b) {
            const byDate = String(b.date).localeCompare(String(a.date));
            if (byDate !== 0) return byDate;
            return String(b.id).localeCompare(String(a.id), undefined, { numeric: true });
        });
        const matching = rows.filter(function (item) {
            const text = [item.id, item.orderId, item.method].join(" ").toLowerCase();
            return text.includes(query) && (!methodFilter || item.method === methodFilter);
        });

        matching.forEach(function (item) {
            const row = document.createElement("tr");
            cell(row, item.id);
            cell(row, item.orderId);
            cell(row, item.date);
            cell(row, money(item.amount));
            cell(row, item.method);
            const actions = document.createElement("td");
            actionButton(actions, "View", function () {
                showDetails(item);
            });
            row.appendChild(actions);
            tbody.appendChild(row);
        });

        if (matching.length === 0) {
            emptyState.textContent = payments.length === 0
                ? "No payment records found."
                : "No matching records found.";
            emptyState.hidden = false;
        } else {
            emptyState.hidden = true;
        }
        viewState = "ready";
    }

    function onSearchOrFilterChange() {
        if (viewState !== "ready") return;
        render();
    }

    async function loadPayments(generation) {
        const data = await DanpotchAuth.request("api/payments/index.php", "GET");
        if (generation !== refreshGeneration || refreshFailed) return false;
        payments = requireArray(data, "payments", "payment", isValidPayment);
        paymentsLoaded = true;
        return true;
    }

    async function loadActiveOrders(generation) {
        const data = await DanpotchAuth.request("api/orders/index.php?view=active", "GET");
        if (generation !== refreshGeneration || refreshFailed) return false;
        activeOrders = requireArray(data, "orders", "order", isValidOrder);
        eligibleOrders = activeOrders.filter(function (order) {
            return order.lifecycle === "active" && compareMoney(order.remainingBalance, "0.00") > 0;
        });
        ordersLoaded = true;
        return true;
    }

    async function refreshAll() {
        const generation = ++refreshGeneration;
        refreshFailed = false;
        paymentsLoaded = false;
        ordersLoaded = false;
        updateAddButtonState();
        showStatus("Loading payment records…", "loading");
        try {
            await Promise.all([loadPayments(generation), loadActiveOrders(generation)]);
            if (generation !== refreshGeneration) return false;
            render();
            updateAddButtonState();
            return true;
        } catch (error) {
            if (generation !== refreshGeneration) return false;
            refreshFailed = true;
            paymentsLoaded = false;
            ordersLoaded = false;
            showStatus("Unable to load payment records. " +
                (error.message || "The request could not be completed."), "error");
            updateAddButtonState();
            throw error;
        }
    }

    function populateEditorOptions() {
        setSelect(form.elements.orderId, eligibleOrders.map(function (order) {
            return {
                value: order.id,
                label: order.id + " — " + (order.team || order.customerName || "") +
                    " (Balance " + money(order.remainingBalance) + ")"
            };
        }), undefined);
    }

    function openEditor() {
        if (!isOwner || !csrfReady || !paymentsLoaded || !ordersLoaded ||
            mutationPending || creationLocked) return;
        if (eligibleOrders.length === 0) {
            notify("No active orders with a remaining balance are available for payment.");
            return;
        }

        clearNotification();
        form.reset();
        formError.textContent = "";
        reviewRequired = false;
        amountEdited = false;
        populateEditorOptions();
        form.elements.paymentType.value = "";
        form.elements.date.value = localDate();
        setSelect(form.elements.method, METHODS.map(function (method) {
            return { value: method, label: method };
        }), undefined);
        dialog.showModal();
    }

    function closeEditor() {
        if (editorLocked) {
            notify("The payment is still being processed. Please wait.");
            return;
        }
        dialog.close();
    }

    async function handleUncertainOutcome(error) {
        creationLocked = true;
        editorLocked = false;
        if (dialog.open) dialog.close();
        form.reset();
        formError.textContent = "";
        showVerification("The payment request could not be confirmed. " +
            "Refreshing authoritative payment and order records… " +
            (error.message || "The request could not be completed."));

        let refreshed;
        try {
            refreshed = await refreshAll();
        } catch (refreshError) {
            if (isAuthRedirect(refreshError)) {
                handleError(refreshError);
                return;
            }
            showVerification("The payment request could not be confirmed and the records " +
                "could not be refreshed. Reload the page and verify the payment list manually. " +
                "This in-memory lock does not survive a page reload and is not server-side idempotency. " +
                (refreshError.message || "The request could not be completed."));
            return;
        }
        if (!refreshed) return;

        showVerification("Payment and order records have been refreshed. Inspect the table to " +
            "check whether the payment was recorded, then acknowledge below. No payment POST was " +
            "retried automatically. This in-memory lock does not survive a page reload and is not " +
            "server-side idempotency.");
        enableVerificationAck();
    }

    async function handleConflictOutcome(error) {
        creationLocked = true;
        const message = error.message || "The order or balance changed.";
        formError.textContent = message + " Refreshing authoritative order balances…";

        let refreshed;
        try {
            refreshed = await refreshAll();
        } catch (refreshError) {
            if (isAuthRedirect(refreshError)) {
                handleError(refreshError);
                return;
            }
            formError.textContent = message + " Balances could not be refreshed. " +
                "Reload the page before recording another payment.";
            return;
        }
        if (!refreshed) return;

        if (dialog.open) {
            populateEditorOptions();
            form.elements.amount.value = "";
            form.elements.paymentType.value = "";
            amountEdited = false;
            reviewRequired = true;
        }
        creationLocked = false;
        formError.textContent = message +
            " Balances were refreshed. Review the updated order and re-enter the amount before saving again.";
    }

    async function showDetails(item) {
        const generation = ++detailGeneration;
        let order = ordersLoaded ? activeOrders.find(function (candidate) {
            return candidate.id === item.orderId;
        }) : null;
        let lookupFailed = false;

        if (!order) {
            try {
                const data = await DanpotchAuth.request(
                    "api/orders/index.php?id=" + encodeURIComponent(item.orderId), "GET"
                );
                if (data && isValidOrder(data.order)) {
                    order = data.order;
                } else {
                    lookupFailed = true;
                }
            } catch (error) {
                if (isAuthRedirect(error)) {
                    handleError(error);
                    return;
                }
                lookupFailed = true;
            }
        }
        if (generation !== detailGeneration) return;


        const container = detailContent;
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

        addSection("Payment Information", [
            ["Payment", item.id],
            ["Payment type", item.paymentType || "Unavailable"],
            ["Payment date", item.date || "Unavailable"],
            ["Payment amount (historical transaction)", money(item.amount)],
            ["Payment method", item.method || "Unavailable"],
            ["Reference number", item.referenceNumber || "—"]
        ]);

        addSection("Associated Order", [
            ["Order", item.orderId],
            ["Customer", order && order.customerName ? order.customerName : "Unavailable"],
            ["Order status", order && order.status ? order.status : "Unavailable"],
            ["Order lifecycle", order && order.lifecycle ? order.lifecycle : "Unavailable"]
        ]);

        addSection("Current Order Balances — Server-calculated", [
            ["Current remaining balance on order", order ? money(order.remainingBalance) : "Unavailable"],
            ["Total payments received on order", order ? money(order.paymentsReceived) : "Unavailable"]
        ]);

        if (!order || lookupFailed) {
            addSection("Order Information Notice", [
                ["Availability", "Order details are unavailable for this historical payment; only the recorded payment fields are shown.", true]
            ]);
        }

        addSection("Audit Details", [
            ["Recorded by", item.recordedByName || item.recordedBy || "Unavailable"],
            ["Recorded at", item.createdAt || "Unavailable"],
            ["Last updated", item.updatedAt || "Unavailable"],
            ["Notes", item.notes || "—", true]
        ]);

        detail.showModal();
    }

    form.addEventListener("submit", async function (event) {
        event.preventDefault();
        if (mutationPending || creationLocked || !isOwner || !csrfReady ||
            !paymentsLoaded || !ordersLoaded) return;

        const paymentType = form.elements.paymentType.value;
        if (!PAYMENT_TYPES.includes(paymentType)) {
            formError.textContent = "Select Down Payment or Additional Payment.";
            return;
        }

        const orderId = form.elements.orderId.value;
        const order = eligibleOrders.find(function (candidate) {
            return candidate.id === orderId;
        });
        if (!order) {
            formError.textContent = "Select an active order with a remaining balance.";
            return;
        }

        const date = form.elements.date.value;
        if (!isRealDate(date)) {
            formError.textContent = "Enter a real payment date in YYYY-MM-DD format.";
            return;
        }

        const amount = normalizeAmount(form.elements.amount.value);
        if (amount === null) {
            formError.textContent = "Enter a positive amount with no more than two decimal places.";
            return;
        }
        if (compareMoney(amount, order.remainingBalance) > 0) {
            formError.textContent = "Payment exceeds the remaining order balance.";
            return;
        }
        if (reviewRequired && !amountEdited) {
            formError.textContent =
                "Review the refreshed order balance and re-enter the payment amount before saving.";
            return;
        }

        const method = form.elements.method.value.trim();
        if (!method || method.length > 40) {
            formError.textContent = "Select a payment method.";
            return;
        }

        const payload = {
            orderId: orderId,
            paymentType: paymentType,
            date: date,
            amount: amount,
            method: method,
            referenceNumber: form.elements.reference.value,
            notes: form.elements.notes.value
        };

        reviewRequired = false;
        amountEdited = false;
        mutationPending = true;
        editorLocked = true;
        saveButton.disabled = true;
        formError.textContent = "";
        clearNotification();
        updateAddButtonState();

        try {
            let created;
            try {
                created = await DanpotchAuth.request("api/payments/save.php", "POST", payload);
                if (!created || !isValidPayment(created.payment)) {
                    const error = new Error("The payment response was invalid.");
                    error.code = "INVALID_RESPONSE";
                    throw error;
                }
            } catch (error) {
                if (isAuthRedirect(error)) {
                    handleError(error);
                    return;
                }
                if (isUncertain(error)) {
                    await handleUncertainOutcome(error);
                    return;
                }
                if (isConflict(error)) {
                    await handleConflictOutcome(error);
                    return;
                }
                formError.textContent = error.message || "The payment could not be recorded.";
                return;
            }

            dialog.close();
            notify("Payment recorded successfully.");
            try {
                await refreshAll();
                notify("Payment recorded successfully. Payment list and order balances are up to date.");
            } catch (error) {
                if (isAuthRedirect(error)) {
                    handleError(error);
                    return;
                }
                creationLocked = true;
                notify("The payment was recorded, but the display could not refresh. " +
                    "Reload the page to view current records and before recording another payment. " +
                    (error.message || "The request could not be completed."));
            }
        } finally {
            mutationPending = false;
            editorLocked = false;
            saveButton.disabled = creationLocked || !isOwner || !csrfReady ||
                !paymentsLoaded || !ordersLoaded;
            updateAddButtonState();
        }
    });

    search.addEventListener("input", onSearchOrFilterChange);
    filter.addEventListener("change", onSearchOrFilterChange);
    addButton.addEventListener("click", openEditor);
    document.getElementById("close-dialog").addEventListener("click", closeEditor);
    document.getElementById("cancel-dialog").addEventListener("click", closeEditor);
    dialog.addEventListener("cancel", function (event) {
        if (editorLocked) {
            event.preventDefault();
            notify("The payment is still being processed. Please wait.");
        }
    });
    document.getElementById("close-detail").addEventListener("click", function () {
        detail.close();
    });
    detail.addEventListener("close", function () {
        detailGeneration++;
    });
    form.elements.amount.addEventListener("input", function () {
        amountEdited = true;
    });
    verifyAckButton.addEventListener("click", function () {
        if (verifyAckButton.disabled) return;
        hideVerification();
        creationLocked = false;
        updateAddButtonState();
        notify("Verification acknowledged. Payment creation is available again. No payment was retried automatically.");
    });
    setSelect(filter, [{ value: "", label: "All records" }].concat(
        METHODS.map(function (method) { return { value: method, label: method }; })
    ));
    updateAddButtonState();
    showStatus("Loading payment records…", "loading");

    (async function initialize() {
        let session;
        try {
            session = await DanpotchAuth.session();
        } catch (error) {
            handleError(error);
            showStatus("Unable to verify your session. " +
                (error.message || "The request could not be completed."), "error");
            return;
        }
        if (!session.authenticated) {
            window.location.replace("login.html");
            return;
        }
        if (session.user.mustChangePassword) {
            window.location.replace("change-password.html");
            return;
        }

        csrfReady = typeof session.csrfToken === "string" && session.csrfToken.length > 0;
        if (!csrfReady) {
            showStatus("Unable to verify the session token. Reload the page and try again.", "error");
            notify("Unable to verify the CSRF token. Reload the page.");
            return;
        }

        isOwner = session.user.role === "Owner";
        if (window.DanpotchNav) window.DanpotchNav.applyRole(session.user);
        if (!isOwner) {
            // The Payments API is Owner-only. Do not request payment records
            // for Employees; return them to their authorized workspace.
            window.location.replace("orders.html");
            return;
        }
        document.querySelector(".user-role").textContent =
            (session.user.fullName || session.user.username || "") + " · " + session.user.role;
        updateAddButtonState();

        try {
            await refreshAll();
        } catch (error) {
            handleError(error);
        }
    })();
});
