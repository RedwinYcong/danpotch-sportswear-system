document.addEventListener("DOMContentLoaded", async function () {
    const byId = function (id) { return document.getElementById(id); };
    const els = {
        notification: byId("notification"),
        loading: byId("loading-state"),
        content: byId("report-content"),
        toolbar: byId("report-toolbar"),
        retry: byId("report-retry"),
        error: byId("report-error"),
        errorMessage: byId("report-error-message"),
        metrics: byId("report-metrics"),
        statusBody: byId("report-status"),
        statusEmpty: byId("report-status-empty"),
        productsBody: byId("report-products"),
        productsEmpty: byId("report-products-empty"),
        customersBody: byId("report-customers"),
        customersEmpty: byId("report-customers-empty"),
        dateFrom: byId("date-from"),
        dateTo: byId("date-to"),
        clearDates: byId("clear-dates"),
        exportCsv: byId("export-csv"),
        printReport: byId("print-report"),
        printRange: byId("report-print-range")
    };

    const STATUS_ORDER = [
        "Pending", "Design Preparation", "Design Approved", "In Production",
        "Quality Checking", "Ready for Pickup", "Completed"
    ];

    let generation = 0;
    let loadedGeneration = 0;
    let logoutPending = false;
    let pageValid = false;
    let authorized = false;
    let reportData = null;
    let currentFilters = null;

    function money(value) {
        const raw = value === null || value === undefined ? "" : String(value);
        if (!/^-?\d+\.\d{2}$/.test(raw)) return "—";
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

    function clearNode(node) {
        if (node) node.replaceChildren();
    }

    function clearReport() {
        setHidden(els.content, true);
        if (els.printRange) els.printRange.textContent = "";
        setHidden(els.notification, true);
        clearNode(els.metrics);
        clearNode(els.statusBody);
        clearNode(els.productsBody);
        clearNode(els.customersBody);
        setHidden(els.statusEmpty, true);
        setHidden(els.productsEmpty, true);
        setHidden(els.customersEmpty, true);
        setHidden(els.error, true);
        reportData = null;
        loadedGeneration = 0;
        currentFilters = null;
        pageValid = false;
        disableActions();
    }

    function disableActions() {
        if (els.exportCsv) els.exportCsv.disabled = true;
        if (els.printReport) els.printReport.disabled = true;
    }

    function enableActions() {
        if (els.exportCsv) els.exportCsv.disabled = false;
        if (els.printReport) els.printReport.disabled = false;
    }

    function handleError(error) {
        clearReport();
        setLoading(false);
        if (!error) {
            const message = "Unable to load the report.";
            if (els.errorMessage) els.errorMessage.textContent = message;
            notify(message);
            setHidden(els.error, false);
            setHidden(els.retry, false);
            return;
        }
        if (error.status === 401 || error.code === "AUTHENTICATION_REQUIRED") {
            authorized = false;
            generation += 1;
            setHidden(els.toolbar, true);
            window.location.replace("login.html");
            return;
        }
        if (error.code === "PASSWORD_CHANGE_REQUIRED") {
            authorized = false;
            generation += 1;
            setHidden(els.toolbar, true);
            window.location.replace("change-password.html");
            return;
        }
        if (error.status === 403 || error.code === "PERMISSION_DENIED") {
            authorized = false;
            generation += 1;
            setHidden(els.toolbar, true);
            window.location.replace("dashboard.html");
            return;
        }
        let message = "Unable to load the report.";
        if (error.code === "NETWORK_ERROR") {
            message = "Unable to reach the server. Check your connection and try again.";
        } else if (error.code === "INVALID_RESPONSE") {
            message = "The server returned an invalid response.";
        } else if (error.status === 422 || error.code === "VALIDATION_FAILED") {
            message = "Enter valid report filters and try again.";
        } else if (error.status === 500 || error.code === "SERVER_ERROR") {
            message = "The report could not be completed. Please try again.";
        }
        if (els.errorMessage) els.errorMessage.textContent = message;
        notify(message);
        setHidden(els.error, false);
        setHidden(els.retry, false);
    }

    function isSafeInteger(value) {
        return typeof value === "number" && Number.isSafeInteger(value) && value >= 0;
    }

    function isDecimalString(value) {
        return typeof value === "string" && /^-?\d+\.\d{2}$/.test(value);
    }

    function isDateString(value) {
        if (typeof value !== "string" || !/^\d{4}-\d{2}-\d{2}$/.test(value)) return false;
        const year = Number(value.slice(0, 4));
        const month = Number(value.slice(5, 7));
        const day = Number(value.slice(8, 10));
        if (year < 1 || !Number.isSafeInteger(year) || !Number.isSafeInteger(month) || !Number.isSafeInteger(day)) return false;
        if (month < 1 || month > 12 || day < 1) return false;
        const leap = (year % 4 === 0 && (year % 100 !== 0 || year % 400 === 0));
        const daysInMonth = [31, leap ? 29 : 28, 31, 30, 31, 30, 31, 31, 30, 31, 30, 31];
        return day <= daysInMonth[month - 1];
    }

    function validateReport(payload) {
        if (!payload || typeof payload !== "object") {
            throw new Error("The server returned an invalid report.");
        }
        const report = payload.report;
        if (!report || typeof report !== "object") {
            throw new Error("The server returned an invalid report.");
        }

        const filters = report.filters;
        if (!filters || typeof filters !== "object") {
            throw new Error("The report is missing filter information.");
        }
        if (!(filters.startDate === null || isDateString(filters.startDate))) {
            throw new Error("The report contains an invalid start date.");
        }
        if (!(filters.endDate === null || isDateString(filters.endDate))) {
            throw new Error("The report contains an invalid end date.");
        }

        const financial = report.financial;
        const requiredFinancial = [
            "totalOrders", "estimatedRevenue", "estimatedProductionCost",
            "estimatedProfit", "paymentsReceived", "outstandingBalances"
        ];
        if (!financial || typeof financial !== "object") {
            throw new Error("The report is missing financial information.");
        }
        requiredFinancial.forEach(function (field) {
            if (!Object.prototype.hasOwnProperty.call(financial, field)) {
                throw new Error("The report is missing a required financial field.");
            }
        });
        if (!isSafeInteger(financial.totalOrders)) {
            throw new Error("The report contains an invalid order count.");
        }
        ["estimatedRevenue", "estimatedProductionCost", "estimatedProfit",
            "paymentsReceived", "outstandingBalances"].forEach(function (field) {
            if (!isDecimalString(financial[field])) {
                throw new Error("The report contains an invalid monetary value.");
            }
        });
        ["estimatedRevenue", "estimatedProductionCost", "paymentsReceived",
            "outstandingBalances"].forEach(function (field) {
            if (financial[field].charAt(0) === "-") {
                throw new Error("The report contains an invalid monetary value.");
            }
        });

        const statuses = report.orderStatusCounts;
        const requiredStatuses = [
            "Pending", "Design Preparation", "Design Approved", "In Production",
            "Quality Checking", "Ready for Pickup", "Completed"
        ];
        if (!statuses || typeof statuses !== "object") {
            throw new Error("The report is missing order status counts.");
        }
        requiredStatuses.forEach(function (status) {
            if (!Object.prototype.hasOwnProperty.call(statuses, status) || !isSafeInteger(statuses[status])) {
                throw new Error("The report contains an invalid status count.");
            }
        });

        if (!Array.isArray(report.productSummaries) || !Array.isArray(report.customerSummaries)) {
            throw new Error("The report contains invalid summary data.");
        }
        report.productSummaries.forEach(function (item) {
            if (!item || typeof item !== "object"
                || typeof item.id !== "string" || typeof item.name !== "string"
                || !isSafeInteger(item.orderCount) || !isSafeInteger(item.jerseyQuantity)
                || !isDecimalString(item.estimatedRevenue)
                || item.estimatedRevenue.charAt(0) === "-") {
                throw new Error("The report contains an invalid product summary.");
            }
        });
        report.customerSummaries.forEach(function (item) {
            if (!item || typeof item !== "object"
                || typeof item.id !== "string" || typeof item.name !== "string"
                || !isSafeInteger(item.orderCount)
                || !isDecimalString(item.estimatedRevenue)
                || item.estimatedRevenue.charAt(0) === "-") {
                throw new Error("The report contains an invalid customer summary.");
            }
        });

        return report;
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

    function renderStatus(counts) {
        if (!els.statusBody) return;
        els.statusBody.replaceChildren();
        let total = 0;
        STATUS_ORDER.forEach(function (status) {
            const row = document.createElement("tr");
            cell(row, status);
            cell(row, counts[status]);
            els.statusBody.appendChild(row);
            total += counts[status];
        });
        setHidden(els.statusEmpty, total > 0);
    }

    function renderProducts(rows) {
        if (!els.productsBody) return;
        els.productsBody.replaceChildren();
        setHidden(els.productsEmpty, rows.length > 0);
        rows.forEach(function (item) {
            const row = document.createElement("tr");
            cell(row, item.name);
            cell(row, item.orderCount);
            cell(row, item.jerseyQuantity);
            cell(row, money(item.estimatedRevenue));
            els.productsBody.appendChild(row);
        });
    }

    function renderCustomers(rows) {
        if (!els.customersBody) return;
        els.customersBody.replaceChildren();
        setHidden(els.customersEmpty, rows.length > 0);
        rows.forEach(function (item) {
            const row = document.createElement("tr");
            cell(row, item.name);
            cell(row, item.orderCount);
            cell(row, money(item.estimatedRevenue));
            els.customersBody.appendChild(row);
        });
    }

    function render(report) {
        const financial = report.financial;
        renderMetrics(els.metrics, [
            ["Total Orders", financial.totalOrders],
            ["Estimated Revenue", money(financial.estimatedRevenue)],
            ["Estimated Production Cost", money(financial.estimatedProductionCost)],
            ["Estimated Profit", money(financial.estimatedProfit)],
            ["Payments Received (Actual)", money(financial.paymentsReceived)],
            ["Outstanding Balances", money(financial.outstandingBalances)]
        ]);
        renderStatus(report.orderStatusCounts);
        renderProducts(report.productSummaries);
        renderCustomers(report.customerSummaries);
        if (els.printRange) {
            const start = report.filters.startDate || "All";
            const end = report.filters.endDate || "All";
            els.printRange.textContent = "Date range: " + start + " to " + end;
        }
    }

    async function loadReport() {
        if (logoutPending || !authorized) return;
        const requestId = ++generation;
        clearReport();
        setLoading(true);
        setHidden(els.error, true);
        setHidden(els.retry, true);

        try {
            const start = els.dateFrom ? els.dateFrom.value : "";
            const end = els.dateTo ? els.dateTo.value : "";
            if (start && !isDateString(start)) {
                clearReport();
                setHidden(els.content, true);
                setLoading(false);
                const startMessage = "Enter a valid start date (YYYY-MM-DD).";
                if (els.errorMessage) els.errorMessage.textContent = startMessage;
                notify(startMessage);
                setHidden(els.error, false);
                setHidden(els.retry, false);
                return;
            }
            if (end && !isDateString(end)) {
                clearReport();
                setHidden(els.content, true);
                setLoading(false);
                const endMessage = "Enter a valid end date (YYYY-MM-DD).";
                if (els.errorMessage) els.errorMessage.textContent = endMessage;
                notify(endMessage);
                setHidden(els.error, false);
                setHidden(els.retry, false);
                return;
            }
            if (start && end && start > end) {
                clearReport();
                setHidden(els.content, true);
                setLoading(false);
                const rangeMessage = "Start date must not be later than end date.";
                if (els.errorMessage) els.errorMessage.textContent = rangeMessage;
                notify(rangeMessage);
                setHidden(els.error, false);
                setHidden(els.retry, false);
                return;
            }
            const params = new URLSearchParams();
            if (start) params.set("startDate", start);
            if (end) params.set("endDate", end);
            const query = params.toString();
            const path = "api/reports/summary.php" + (query ? "?" + query : "");

            const data = await DanpotchAuth.request(path, "GET");
            if (requestId !== generation || logoutPending || !authorized) return;

            const report = validateReport(data);
            if (report.filters.startDate !== (start || null)
                || report.filters.endDate !== (end || null)) {
                throw new Error("The returned report does not match the requested filters.");
            }

            reportData = report;
            loadedGeneration = requestId;
            currentFilters = { start: start || null, end: end || null };
            pageValid = true;
            render(report);
            setHidden(els.content, false);
            enableActions();
        } catch (error) {
            if (requestId !== generation) return;
            clearReport();
            handleError(error);
        } finally {
            if (requestId === generation) setLoading(false);
        }
    }

    function csvCell(value, kind) {
        let text = value === null || value === undefined ? "" : String(value);
        if (kind !== "number") {
            const trimmed = text.replace(/^[\s\u0000-\u001f]+/, "");
            if (/^[\s\u0000-\u001f]*[\t\r\n]/.test(text) ||
                /^[=+\-@]/.test(trimmed)) {
                text = "'" + text;
            }
        }
        text = text.replace(/"/g, '""');
        return '"' + text + '"';
    }

    function buildCsv() {
        const cell = function (value, kind) { return { value: value, kind: kind || "text" }; };
        const rows = [];
        const start = currentFilters && currentFilters.start ? currentFilters.start : "All";
        const end = currentFilters && currentFilters.end ? currentFilters.end : "All";
        rows.push([cell("Report", "text"), cell("Danpotch Sportswear", "text")]);
        rows.push([cell("Date Range", "text"), cell(start + " to " + end, "text")]);
        rows.push([]);
        rows.push([cell("Financial Summary", "text"), cell("Value", "text")]);
        rows.push([cell("Total Orders", "text"), cell(reportData.financial.totalOrders, "number")]);
        rows.push([cell("Estimated Revenue", "text"), cell(reportData.financial.estimatedRevenue, "number")]);
        rows.push([cell("Estimated Production Cost", "text"), cell(reportData.financial.estimatedProductionCost, "number")]);
        rows.push([cell("Estimated Profit", "text"), cell(reportData.financial.estimatedProfit, "number")]);
        rows.push([cell("Payments Received (Actual)", "text"), cell(reportData.financial.paymentsReceived, "number")]);
        rows.push([cell("Outstanding Balances", "text"), cell(reportData.financial.outstandingBalances, "number")]);
        rows.push([]);
        rows.push([cell("Order Status Summary", "text"), cell("Orders", "text")]);
        STATUS_ORDER.forEach(function (status) {
            rows.push([cell(status, "text"), cell(reportData.orderStatusCounts[status], "number")]);
        });
        rows.push([]);
        rows.push([cell("Product Summary", "text"), cell("Orders", "text"), cell("Quantity", "text"), cell("Estimated Revenue", "text")]);
        reportData.productSummaries.forEach(function (item) {
            rows.push([cell(item.name, "text"), cell(item.orderCount, "number"), cell(item.jerseyQuantity, "number"), cell(item.estimatedRevenue, "number")]);
        });
        rows.push([]);
        rows.push([cell("Customer Summary", "text"), cell("Orders", "text"), cell("Estimated Revenue", "text")]);
        reportData.customerSummaries.forEach(function (item) {
            rows.push([cell(item.name, "text"), cell(item.orderCount, "number"), cell(item.estimatedRevenue, "number")]);
        });
        return rows.map(function (row) {
            const padded = row.slice();
            while (padded.length < 4) padded.push({ value: "", kind: "text" });
            return padded.map(function (entry) { return csvCell(entry.value, entry.kind); }).join(",");
        }).join("\r\n");
    }

    function sessionDestination(session) {
        if (!session || typeof session.authenticated !== "boolean") throw new Error("Invalid session");
        if (!session.authenticated) return "login.html";
        const user = session.user;
        if (!user || typeof user.mustChangePassword !== "boolean") throw new Error("Invalid session");
        if (user.mustChangePassword) return "change-password.html";
        if (user.role === "Employee") return "dashboard.html";
        if (user.role !== "Owner") throw new Error("Invalid role");
        return null;
    }

    function revokeAuthorization() {
        authorized = false;
        generation += 1;
        clearReport();
        setHidden(els.toolbar, true);
        setLoading(false);
    }

    async function runReportAction(action) {
        if (!authorized || !reportData || loadedGeneration !== generation || !pageValid || logoutPending) return;
        const token = generation;
        const loaded = loadedGeneration;
        const report = reportData;
        const filters = currentFilters;
        const start = els.dateFrom ? els.dateFrom.value : "";
        const end = els.dateTo ? els.dateTo.value : "";
        const stillCurrent = function () {
            return authorized && !logoutPending && pageValid && generation === token &&
                loadedGeneration === loaded && reportData === report && currentFilters === filters &&
                (els.dateFrom ? els.dateFrom.value : "") === start &&
                (els.dateTo ? els.dateTo.value : "") === end &&
                (filters.start || "") === start && (filters.end || "") === end;
        };
        if (!stillCurrent()) return;
        try {
            const session = await DanpotchAuth.session();
            if (!stillCurrent()) return;
            const destination = sessionDestination(session);
            if (destination) {
                revokeAuthorization();
                window.location.replace(destination);
                return;
            }
        } catch (error) {
            if (!stillCurrent()) return;
            revokeAuthorization();
            handleError(error);
            return;
        }
        if (!stillCurrent()) return;
        try {
            if (action === "csv") downloadText("jersey-report.csv", buildCsv(), "text/csv;charset=utf-8");
            else window.print();
        } catch (error) {
            notify(action === "csv" ? "Unable to export the report." : "Unable to print the report.");
        }
    }

    function exportCsv() { return runReportAction("csv"); }
    function printReport() { return runReportAction("print"); }

    async function start() {
        if (logoutPending) return;
        authorized = false;
        const initGen = ++generation;
        clearReport();
        setLoading(true);
        setHidden(els.content, true);
        setHidden(els.toolbar, true);
        setHidden(els.retry, true);
        try {
            const session = await DanpotchAuth.session();
            if (initGen !== generation || logoutPending) return;
            const destination = sessionDestination(session);
            if (destination) {
                revokeAuthorization();
                window.location.replace(destination);
                return;
            }
            if (initGen !== generation || logoutPending) return;
            if (window.DanpotchNav) window.DanpotchNav.applyRole(session.user);
            const roleLabel = document.querySelector(".user-role");
            if (roleLabel) {
                roleLabel.textContent = (session.user.fullName || session.user.username)
                    + " · " + session.user.role;
            }
            authorized = true;
            setHidden(els.toolbar, false);
        } catch (error) {
            if (initGen !== generation || logoutPending) return;
            handleError(error);
            return;
        }
        if (initGen !== generation || logoutPending || !authorized) return;
        await loadReport();
    }

    function invalidateOnInput() {
        generation += 1;
        clearReport();
        setLoading(false);
    }
    if (els.dateFrom) els.dateFrom.addEventListener("input", invalidateOnInput);
    if (els.dateTo) els.dateTo.addEventListener("input", invalidateOnInput);
    if (els.dateFrom) els.dateFrom.addEventListener("change", function () { loadReport(); });
    if (els.dateTo) els.dateTo.addEventListener("change", function () { loadReport(); });
    if (els.clearDates) els.clearDates.addEventListener("click", function () {
        if (els.dateFrom) els.dateFrom.value = "";
        if (els.dateTo) els.dateTo.value = "";
        loadReport();
    });
    if (els.exportCsv) els.exportCsv.addEventListener("click", function () { exportCsv(); });
    if (els.printReport) els.printReport.addEventListener("click", function () { printReport(); });
    if (els.retry) els.retry.addEventListener("click", function () { start(); });

    window.addEventListener("danpotch:signout-start", function () {
        logoutPending = true;
        generation += 1;
        pageValid = false;
        authorized = false;
        clearReport();
        setHidden(els.content, true);
        setHidden(els.toolbar, true);
        setLoading(false);
        setHidden(els.retry, true);
    });
    window.addEventListener("pagehide", function () {
        authorized = false;
        generation += 1;
        pageValid = false;
        clearReport();
        setHidden(els.content, true);
        setHidden(els.toolbar, true);
        setLoading(false);
    });
    window.addEventListener("pageshow", function (event) {
        if (event && event.persisted) start();
    });

    await start();
});
