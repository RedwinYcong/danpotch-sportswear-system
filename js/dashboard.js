document.addEventListener("DOMContentLoaded", async function () {
    const byId = function (id) { return document.getElementById(id); };
    const els = {
        notification: byId("notification"),
        loading: byId("loading-state"),
        content: byId("dashboard-content"),
        retry: byId("dashboard-retry"),
        metrics: byId("metrics"),
        financialMetrics: byId("financial-metrics"),
        recentOrders: byId("recent-orders"),
        recentOrdersEmpty: byId("recent-orders-empty"),
        amountHead: byId("recent-amount-head"),
        deadlines: byId("deadlines"),
        deadlinesEmpty: byId("deadlines-empty"),
        deadlineAsOf: byId("deadline-asof"),
        lowStock: byId("low-stock"),
        lowStockEmpty: byId("low-stock-empty"),
        recentPayments: byId("recent-payments"),
        recentPaymentsEmpty: byId("recent-payments-empty")
    };
    const ownerSections = Array.prototype.slice.call(document.querySelectorAll(".owner-only"));

    let sessionRole = null;
    let generation = 0;

    // Philippine peso display: exact decimal strings, two decimals, explicit
    // negative sign before the symbol. Never recalculates financial values.
    function money(value) {
        const raw = value === null || value === undefined ? "0.00" : String(value);
        const negative = raw.charAt(0) === "-";
        const absolute = negative ? raw.slice(1) : raw;
        const parts = absolute.split(".");
        const whole = parts[0] === "" ? "0" : parts[0];
        const fraction = (parts.length > 1 ? parts[1] : "").padEnd(2, "0").slice(0, 2);
        let grouped = "";
        for (let i = 0; i < whole.length; i += 1) {
            if (i > 0 && (whole.length - i) % 3 === 0) grouped += ",";
            grouped += whole.charAt(i);
        }
        return (negative ? "-" : "") + "₱" + grouped + "." + fraction;
    }

    function setHidden(element, hidden) {
        if (element) element.hidden = hidden === true;
    }

    function setLoading(busy) {
        setHidden(els.loading, !busy);
        if (els.retry) els.retry.disabled = busy === true;
    }

    function clearOwner() {
        ownerSections.forEach(function (section) { setHidden(section, true); });
        setHidden(els.amountHead, true);
        [els.financialMetrics, els.lowStock, els.recentPayments].forEach(function (node) {
            if (node) node.replaceChildren();
        });
        [els.lowStockEmpty, els.recentPaymentsEmpty].forEach(function (node) { setHidden(node, true); });
    }

    function clearAll() {
        clearOwner();
        setHidden(els.content, true);
        setHidden(els.retry, true);
        [
            els.metrics, els.recentOrders, els.deadlines, els.deadlineAsOf
        ].forEach(function (node) { if (node) node.replaceChildren(); });
        setHidden(els.recentOrdersEmpty, true);
        setHidden(els.deadlinesEmpty, true);
    }

    function failClosed(message) {
        generation += 1;
        clearAll();
        setLoading(false);
        if (message) notify(message);
    }

    function handleError(error) {
        clearAll();
        setLoading(false);
        if (!error) { notify("Unable to load the dashboard."); return; }
        if (error.status === 401 || error.code === "AUTHENTICATION_REQUIRED") {
            window.location.replace("login.html");
            return;
        }
        if (error.code === "PASSWORD_CHANGE_REQUIRED") {
            window.location.replace("change-password.html");
            return;
        }
        if (error.status === 403 || error.code === "PERMISSION_DENIED") {
            notify("You do not have permission to view this dashboard.");
            return;
        }
        notify(error.message || "Unable to load the dashboard.");
        setHidden(els.retry, false);
    }

    function renderMetrics(container, rows) {
        if (!container) return;
        container.replaceChildren();
        rows.forEach(function (row) {
            const card = document.createElement("div");
            card.className = "metric";
            const label = document.createElement("span");
            label.textContent = row[0];
            const value = document.createElement("strong");
            value.textContent = row[1];
            card.append(label, value);
            container.appendChild(card);
        });
    }

    function daysText(days, priority) {
        const value = Number.isFinite(days) ? days : 0;
        if (priority === "Overdue") {
            const count = Math.abs(value);
            return "Overdue by " + count + (count === 1 ? " day" : " days");
        }
        if (value === 0) return "Due today";
        if (value === 1) return "Due tomorrow";
        return "Due in " + value + " days";
    }

    function badge(priority) {
        const span = document.createElement("span");
        span.className = "status deadline-badge";
        if (priority === "Overdue") {
            span.classList.add("deadline-overdue");
            span.textContent = "Overdue";
        } else if (priority === "Urgent") {
            span.classList.add("deadline-urgent");
            span.textContent = "Urgent";
        } else {
            span.classList.add("deadline-ontrack");
            span.textContent = "On Schedule";
        }
        return span;
    }

    function renderRecentOrders(orders, isOwner) {
        if (!els.recentOrders) return;
        els.recentOrders.replaceChildren();
        setHidden(els.recentOrdersEmpty, orders.length > 0);
        setHidden(els.amountHead, !isOwner);
        orders.forEach(function (order) {
            const row = document.createElement("tr");
            cell(row, order.id);
            cell(row, order.customerName);
            cell(row, order.productName);
            cell(row, order.quantity);
            cell(row, order.due);
            cell(row, order.status);
            if (isOwner) cell(row, money(order.totalAmount));
            els.recentOrders.appendChild(row);
        });
    }

    function renderDeadlines(deadlines, dashboard) {
        if (!els.deadlines) return;
        els.deadlines.replaceChildren();
        setHidden(els.deadlinesEmpty, deadlines.length > 0);
        if (els.deadlineAsOf) {
            els.deadlineAsOf.textContent = "As of " + String(dashboard.businessDate)
                + " (" + String(dashboard.timezone) + "); urgent within "
                + String(dashboard.urgencyThreshold) + " day(s).";
        }
        deadlines.forEach(function (item) {
            const line = document.createElement("p");
            line.className = "summary-line dashboard-deadline";
            line.appendChild(document.createTextNode(
                item.id + " · " + item.customerName + " · due " + item.due + " · "
            ));
            line.appendChild(badge(item.deadlinePriority));
            line.appendChild(document.createTextNode(
                " · " + daysText(item.daysRemaining, item.deadlinePriority)
            ));
            els.deadlines.appendChild(line);
        });
    }

    function renderOwner(dashboard) {
        const financial = dashboard.financial;
        renderMetrics(els.financialMetrics, [
            ["Estimated Revenue", money(financial.estimatedRevenue)],
            ["Estimated Production Cost", money(financial.estimatedProductionCost)],
            ["Estimated Profit", money(financial.estimatedProfit)],
            ["Payments Received (Actual)", money(financial.paymentsReceived)],
            ["Outstanding Balances", money(financial.outstandingBalances)]
        ]);

        if (els.lowStock) els.lowStock.replaceChildren();
        setHidden(els.lowStockEmpty, dashboard.lowStockAlerts.length > 0);
        dashboard.lowStockAlerts.forEach(function (alert) {
            const line = document.createElement("p");
            line.className = "summary-line";
            line.textContent = alert.name + " · " + alert.quantity + " " + alert.unit
                + " remaining (minimum " + alert.minimumQuantity + ")";
            if (els.lowStock) els.lowStock.appendChild(line);
        });

        if (els.recentPayments) els.recentPayments.replaceChildren();
        setHidden(els.recentPaymentsEmpty, dashboard.recentPayments.length > 0);
        dashboard.recentPayments.forEach(function (payment) {
            const row = document.createElement("tr");
            cell(row, payment.date);
            cell(row, payment.orderId);
            cell(row, payment.paymentType);
            cell(row, money(payment.amount));
            cell(row, payment.method);
            if (els.recentPayments) els.recentPayments.appendChild(row);
        });

        ownerSections.forEach(function (section) { setHidden(section, false); });
    }

    async function loadDashboard() {
        const requestId = ++generation;
        clearAll();
        setLoading(true);
        setHidden(els.retry, true);

        try {
            const response = await DanpotchAuth.request("api/dashboard/index.php", "GET");
            if (requestId !== generation) return;

            const dashboard = response && response.dashboard;
            const validShape = dashboard && typeof dashboard === "object"
                && dashboard.counts && typeof dashboard.counts === "object"
                && Array.isArray(dashboard.recentOrders)
                && Array.isArray(dashboard.deadlines);
            if (!validShape) {
                throw new Error("The dashboard response was not in the expected format.");
            }

            const apiRole = dashboard.role;
            const expected = sessionRole === "Owner" || sessionRole === "Employee" ? sessionRole : null;
            if (expected === null || apiRole !== expected) {
                failClosed("The dashboard could not confirm your access role.");
                return;
            }
            if (apiRole === "Owner") {
                if (!dashboard.financial || typeof dashboard.financial !== "object"
                    || !Array.isArray(dashboard.lowStockAlerts)
                    || !Array.isArray(dashboard.recentPayments)) {
                    failClosed("The dashboard response was incomplete.");
                    return;
                }
            }

            renderMetrics(els.metrics, [
                ["Active Orders", dashboard.counts.totalActiveOrders],
                ["Pending Orders", dashboard.counts.pendingOrders],
                ["In Production", dashboard.counts.inProductionOrders],
                ["Completed Orders", dashboard.counts.completedOrders]
            ]);
            renderRecentOrders(dashboard.recentOrders, apiRole === "Owner");
            renderDeadlines(dashboard.deadlines, dashboard);
            if (apiRole === "Owner") renderOwner(dashboard);
            setHidden(els.content, false);
        } catch (error) {
            if (requestId === generation) handleError(error);
        } finally {
            if (requestId === generation) setLoading(false);
        }
    }

    async function start() {
        clearAll();
        setLoading(true);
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
            const roleLabel = document.querySelector(".user-role");
            if (roleLabel) {
                roleLabel.textContent = (session.user.fullName || session.user.username)
                    + " · " + session.user.role;
            }
            sessionRole = session.user.role;
            if (sessionRole !== "Owner" && sessionRole !== "Employee") {
                failClosed("Your role cannot view this dashboard.");
                return;
            }
        } catch (error) {
            handleError(error);
            return;
        }
        await loadDashboard();
    }

    if (els.retry) els.retry.addEventListener("click", function () { start(); });
    await start();
});
