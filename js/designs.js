/*
 * JERSEY DESIGNS — ORDER-BASED LINE-UP MANAGEMENT
 *
 * MariaDB-backed line-up management. Orders come from the Orders API and all
 * entries and review state come from the Line-Up API. No browser storage is
 * used for line-up records.
 */

document.addEventListener("DOMContentLoaded", function () {

    const table = document.getElementById("records");
    const dialog = document.getElementById("editor");
    const search = document.getElementById("search");
    const addButton = document.getElementById("add-button");
    const emptyState = document.getElementById("empty-state");
    const userRole = document.getElementById("user-role");
    const toolbar = document.getElementById("orders-toolbar");
    const ordersPanel = document.getElementById("orders-panel");

    const SIZES = ["XS", "S", "M", "L", "XL", "2XL", "3XL"];
    const VERIFICATION_FIELDS = [
        "namesChecked",
        "numbersChecked",
        "sizesChecked",
        "designChecked",
    ];
    const MAX_REQUEST_BYTES = 16000;

    let isOwner = false;
    let isEmployee = false;
    let sessionReady = false;
    let orders = [];
    let ordersLoadFailed = false;
    const lineupMeta = {};
    let selectedOrderId = null;
    let current = null;
    let lineupLoading = false;
    let lineupError = false;
    let refreshRequired = false;
    let generation = 0;
    let selectionEpoch = 0;
    let mutationPending = false;
    let printPending = false;
    let printOrderId = null;
    let printEpoch = null;
    let printScrollTop = 0;
    let editor = null;

    function handleError(error, target) {
        if (error.status === 401 || error.code === "AUTHENTICATION_REQUIRED") {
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

    function buildEditor() {
        const headings = document.querySelector("table thead tr");
        if (headings) {
            headings.replaceChildren();
            ["Order ID", "Customer / Team", "Quantity", "Order Status",
                "Lineup Entries", "Verification", "Actions"]
                .forEach(function (label) {
                    const th = document.createElement("th");
                    th.textContent = label;
                    headings.appendChild(th);
                });
        }

        const panel = document.createElement("div");
        // Static markup only. All server-provided values are applied with
        // textContent or .value below.
        panel.innerHTML = `
            <div class="dialog-heading">
                <h2 id="lineup-title">Manage Jersey Lineup</h2>
                <button type="button" id="lineup-close">Close</button>
            </div>
            <nav class="lineup-navigation" aria-label="Lineup sections">
                <button type="button" data-lineup-target="lineup-add-section">Add Player</button>
                <button type="button" data-lineup-target="lineup-table-section">Player Lineup</button>
                <button type="button" data-lineup-target="lineup-verification-section">Verification</button>
            </nav>
            <div class="lineup-editor-content">
            <div class="lineup-section">
                <label for="lineup-order">Select Order</label>
                <select id="lineup-order" style="width: 100%; padding: 10px;"></select>
            </div>
            <div id="lineup-summary" class="lineup-summary" aria-live="polite"></div>
            <p id="lineup-state" class="error" role="alert"></p>
            <p><button type="button" id="reload-lineup" hidden>Retry Loading Line-up</button></p>
            <section class="lineup-section" id="lineup-add-section">
            <h3>Add Player</h3>
            <div class="form-grid">
                <label>Player Name <input id="player-name" maxlength="60"></label>
                <label>Jersey Number <input id="player-number" maxlength="4" inputmode="numeric"></label>
                <label>Size <select id="player-size">
                    <option value="">Select size</option>
                    <option value="XS">XS</option>
                    <option value="S">S</option>
                    <option value="M">M</option>
                    <option value="L">L</option>
                    <option value="XL">XL</option>
                    <option value="2XL">2XL</option>
                    <option value="3XL">3XL</option>
                </select></label>
            </div>
            <p id="entry-error" class="error" role="alert"></p>
            <button type="button" class="primary" id="entry-add">Add Player</button>
            </section>
            <details class="lineup-section lineup-bulk">
                <summary>Bulk Player Entry</summary>
            <p>Enter one jersey per line using: Player Name, Jersey Number, Size</p>
            <textarea id="bulk-players" rows="7"
                placeholder="Juan Dela Cruz, 007, M&#10;Maria Santos, 12, L"
                style="width: 100%; padding: 12px;"></textarea>
            <p id="bulk-error" class="error" role="alert"></p>
            <button type="button" class="primary" id="bulk-save">Add All Players</button>
            </details>
            <section class="lineup-section" id="lineup-table-section">
            <h3>Order Lineup</h3>
            <div class="table-wrap">
                <table>
                    <thead><tr><th>Player Name</th><th>Number</th><th>Size</th><th>Actions</th></tr></thead>
                    <tbody id="lineup-records"></tbody>
                </table>
            </div>
            <p id="lineup-empty" class="empty" hidden>No players added yet.</p>
            </section>
            <section class="lineup-section" id="lineup-verification-section">
                <h3>Pre-Print Verification</h3>
                <div class="lineup-review-summary">
                <p id="verification-status"></p>
                <p id="sheet-eligibility"></p>
                <p id="approval-eligibility"></p>
                </div>
                <div class="lineup-checklist">
                <label style="display: block; margin: 12px 0;">
                    <input type="checkbox" id="verify-name"> All player names are correct
                </label>
                <label style="display: block; margin: 12px 0;">
                    <input type="checkbox" id="verify-number"> All jersey numbers are correct
                </label>
                <label style="display: block; margin: 12px 0;">
                    <input type="checkbox" id="verify-size"> All jersey sizes are correct
                </label>
                <label style="display: block; margin: 12px 0;">
                    <input type="checkbox" id="verify-design"> Jersey design and colors are approved
                </label>
                <label style="display: block; margin: 12px 0;">
                    <input type="checkbox" id="customer-confirmed-box">
                    The customer confirmed this line-up outside the system
                </label>
                </div>
                <p id="verification-error" class="error" role="alert"></p>
                <div class="lineup-verification-actions">
                <button type="button" id="verify-all">Validate Lineup</button>
                <button type="button" id="confirm-customer">Record Customer Confirmation</button>
                <button type="button" id="print-sheet" disabled>Print Confirmation Sheet</button>
                <button type="button" class="primary" id="approve-print" hidden>Approve for Printing</button>
                </div>
            </section>
            </div>
        `;
        dialog.appendChild(panel);

        panel.querySelectorAll("[data-lineup-target]").forEach(function (button) {
            button.addEventListener("click", function () {
                const target = document.getElementById(button.dataset.lineupTarget);
                if (target) {
                    target.scrollIntoView({ block: "start" });
                }
            });
        });

        return {
            title: document.getElementById("lineup-title"),
            close: document.getElementById("lineup-close"),
            orderSelect: document.getElementById("lineup-order"),
            summary: document.getElementById("lineup-summary"),
            state: document.getElementById("lineup-state"),
            reload: document.getElementById("reload-lineup"),
            name: document.getElementById("player-name"),
            number: document.getElementById("player-number"),
            size: document.getElementById("player-size"),
            entryAdd: document.getElementById("entry-add"),
            entryError: document.getElementById("entry-error"),
            bulk: document.getElementById("bulk-players"),
            bulkAdd: document.getElementById("bulk-save"),
            bulkError: document.getElementById("bulk-error"),
            entries: document.getElementById("lineup-records"),
            empty: document.getElementById("lineup-empty"),
            verificationStatus: document.getElementById("verification-status"),
            sheetEligibility: document.getElementById("sheet-eligibility"),
            approvalEligibility: document.getElementById("approval-eligibility"),
            verifyName: document.getElementById("verify-name"),
            verifyNumber: document.getElementById("verify-number"),
            verifySize: document.getElementById("verify-size"),
            verifyDesign: document.getElementById("verify-design"),
            confirmBox: document.getElementById("customer-confirmed-box"),
            verificationError: document.getElementById("verification-error"),
            validate: document.getElementById("verify-all"),
            confirm: document.getElementById("confirm-customer"),
            printSheet: document.getElementById("print-sheet"),
            approve: document.getElementById("approve-print"),
        };
    }

    function checkboxes() {
        return [editor.verifyName, editor.verifyNumber, editor.verifySize, editor.verifyDesign];
    }

    function mutationAllowed() {
        return sessionReady
            && current !== null
            && current.order !== undefined
            && current.order.id === selectedOrderId
            && current.summary !== undefined
            && current.summary.readOnly !== true
            && !lineupLoading
            && !lineupError
            && !refreshRequired
            && !mutationPending
            && !printPending;
    }

    function applyControlStates() {
        if (!editor) {
            return;
        }
        const allowed = mutationAllowed();
        const status = current && current.review && current.review.status
            ? current.review.status
            : (current && current.summary ? current.summary.status : "Draft");
        const checksEditable = allowed && (status === "Draft" || status === "Validated");
        const allVerified = checkboxes().every(function (checkbox) {
            return checkbox.checked;
        });

        // Navigation controls remain available outside a pending mutation so
        // the user can retry or switch orders safely.
        editor.orderSelect.disabled = mutationPending || printPending;
        editor.close.disabled = mutationPending || printPending;
        editor.reload.hidden = (mutationPending || printPending) || !(lineupError || refreshRequired);

        editor.name.disabled = !allowed;
        editor.number.disabled = !allowed;
        editor.size.disabled = !allowed;
        editor.entryAdd.disabled = !allowed;
        editor.bulk.disabled = !allowed;
        editor.bulkAdd.disabled = !allowed;

        checkboxes().forEach(function (checkbox) {
            checkbox.disabled = !checksEditable;
        });
        editor.confirmBox.disabled = !allowed || status !== "Validated";

        editor.validate.disabled = !allowed
            || !checksEditable
            || current.summary.canValidate !== true
            || !allVerified;
        editor.confirm.disabled = !allowed
            || status !== "Validated"
            || !editor.confirmBox.checked;

        editor.approve.hidden = !isOwner;
        editor.approve.disabled = !allowed || status !== "Customer Confirmed";

        editor.printSheet.disabled = !sessionReady
            || !dialog.open
            || printPending
            || mutationPending
            || lineupLoading
            || lineupError
            || refreshRequired
            || current === null
            || selectedOrderId === null
            || current.order.id !== selectedOrderId
            || current.summary.confirmationSheetEligible !== true;

        editor.entries.querySelectorAll("button").forEach(function (button) {
            button.disabled = !allowed;
        });

        const editForm = document.getElementById("player-edit-form");
        if (editForm) {
            editForm.querySelectorAll("input, select, button").forEach(function (control) {
                control.disabled = mutationPending || !allowed;
            });
        }
    }

    function renderOrders() {
        const query = search.value.trim().toLowerCase();
        const matching = orders.filter(function (order) {
            const text = [order.id, order.customerName || "", order.team || "", order.status || ""]
                .join(" ").toLowerCase();
            return text.includes(query);
        });

        table.replaceChildren();
        if (ordersLoadFailed) {
            emptyState.hidden = false;
            emptyState.textContent = "Unable to load orders.";
            return;
        }
        if (!matching.length) {
            emptyState.hidden = false;
            emptyState.textContent = orders.length === 0
                ? "No orders found."
                : "No orders match the search.";
            return;
        }
        emptyState.hidden = true;

        matching.forEach(function (order) {
            const row = document.createElement("tr");
            const meta = lineupMeta[order.id];
            const orderStatus = order.lifecycle === "active"
                ? order.status
                : order.status + " (" + order.lifecycle + ")";
            [
                order.id,
                order.team || order.customerName || "—",
                order.quantity,
                orderStatus,
                meta === undefined ? "—" : meta.entryCount + " / " + order.quantity,
                meta === undefined ? "Not loaded" : meta.reviewStatus,
            ].forEach(function (value) {
                cell(row, value);
            });

            const actions = document.createElement("td");
            actionButton(actions, "Manage Lineup", function () {
                openLineup(order.id);
            });
            row.appendChild(actions);
            table.appendChild(row);
        });
    }

    async function loadOrders() {
        const loadGeneration = ++generation;
        ordersLoadFailed = false;
        emptyState.hidden = false;
        emptyState.textContent = "Loading orders…";

        try {
            const views = ["active", "archived", "deleted"];
            const responses = await Promise.all(views.map(function (view) {
                return DanpotchAuth.request(
                    "api/orders/index.php?view=" + encodeURIComponent(view),
                    "GET"
                );
            }));
            if (loadGeneration !== generation) {
                return;
            }

            orders = [];
            responses.forEach(function (response, index) {
                (response.orders || []).forEach(function (order) {
                    orders.push({
                        id: order.id,
                        customerName: order.customerName,
                        team: order.team,
                        quantity: order.quantity,
                        status: order.status,
                        lifecycle: order.lifecycle || views[index],
                    });
                });
            });
            orders.sort(function (a, b) {
                return a.id.localeCompare(b.id);
            });
            renderOrders();
        } catch (error) {
            if (loadGeneration !== generation) {
                return;
            }
            orders = [];
            ordersLoadFailed = true;
            table.replaceChildren();
            renderOrders();
            handleError(error);
        }
    }

    function populateOrderSelect() {
        setSelect(editor.orderSelect, orders.map(function (order) {
            const name = order.team || order.customerName || "—";
            const state = order.lifecycle === "active" ? order.status : order.lifecycle;
            return {
                value: order.id,
                label: order.id + " — " + name + " (" + state + ")",
            };
        }), selectedOrderId);
    }

    function removeEditForm() {
        const existing = document.getElementById("player-edit-form");
        if (existing) {
            existing.remove();
        }
    }

    function clearForms() {
        removeEditForm();
        editor.name.value = "";
        editor.number.value = "";
        editor.size.value = "";
        editor.bulk.value = "";
        editor.entryError.textContent = "";
        editor.bulkError.textContent = "";
        editor.verificationError.textContent = "";
    }

    function showLoadingLineup() {
        current = null;
        lineupLoading = true;
        lineupError = false;
        refreshRequired = false;
        removeEditForm();
        editor.title.textContent = "Loading line-up…";
        editor.summary.textContent = "Loading authoritative line-up data…";
        editor.verificationStatus.textContent = "Review status: loading…";
        editor.sheetEligibility.textContent = "Confirmation sheet: unavailable";
        editor.approvalEligibility.textContent = "Production approval: unavailable";
        editor.state.textContent = "Loading line-up…";
        editor.entries.replaceChildren();
        editor.empty.hidden = true;
        checkboxes().forEach(function (checkbox) {
            checkbox.checked = false;
        });
        editor.confirmBox.checked = false;
        applyControlStates();
    }

    async function loadLineup(orderId, epoch) {
        const loadGeneration = ++generation;
        showLoadingLineup();

        try {
            const data = await DanpotchAuth.request(
                "api/lineup/index.php?orderId=" + encodeURIComponent(orderId),
                "GET"
            );
            if (
                loadGeneration !== generation ||
                epoch !== selectionEpoch ||
                selectedOrderId !== orderId ||
                !dialog.open
            ) {
                return false;
            }
            current = data;
            lineupLoading = false;
            lineupError = false;
            refreshRequired = false;
            lineupMeta[orderId] = {
                entryCount: data.summary.entryCount,
                reviewStatus: data.summary.status,
            };
            renderLineup();
            renderOrders();
            return true;
        } catch (error) {
            if (
                loadGeneration === generation &&
                epoch === selectionEpoch &&
                selectedOrderId === orderId &&
                dialog.open
            ) {
                current = null;
                lineupLoading = false;
                lineupError = true;
                editor.title.textContent = orderId;
                editor.summary.textContent = "Line-up data could not be loaded.";
                editor.entries.replaceChildren();
                editor.empty.hidden = true;
                editor.state.textContent = "Line-up data could not be loaded.";
                handleError(error, editor.state);
                applyControlStates();
            }
            return false;
        }
    }

    function renderLineup() {
        if (!editor) {
            return;
        }
        if (!current) {
            applyControlStates();
            return;
        }

        const order = current.order;
        const entries = current.entries || [];
        const review = current.review || {};
        const summary = current.summary || {};
        const status = review.status || summary.status || "Draft";

        editor.title.textContent = order.id + " — " + (order.team || order.customerName || "—");
        editor.summary.replaceChildren();

        [
            ["Order quantity", summary.expectedQuantity],
            ["Lineup entries", summary.entryCount],
            ["Missing entries", summary.missingCount],
            ["Review status", status]
        ].forEach(function (field) {
            const card = document.createElement("div");
            card.className = "lineup-summary-card";

            const label = document.createElement("span");
            label.textContent = field[0];

            const value = document.createElement("strong");
            value.textContent = field[1] === undefined || field[1] === null
                ? "—" : String(field[1]);

            if (field[0] === "Missing entries") {
                value.className = Number(field[1]) === 0
                    ? "lineup-positive" : "lineup-warning";
            }

            if (field[0] === "Review status") {
                value.className = status === "Draft"
                    ? "lineup-warning" : "lineup-positive";
            }

            card.append(label, value);
            editor.summary.appendChild(card);
        });
        if (summary.readOnly === true) {
            const released = ["In Production", "Quality Checking", "Ready for Pickup"]
                .includes(order.status);
            const reason = order.lifecycle !== "active"
                ? "This order is " + order.lifecycle + " and is read-only."
                : released
                    ? "This order has been released to production and its line-up is read-only."
                    : "This order is completed and is read-only.";
            const notice = document.createElement("p");
            notice.className = "lineup-readonly";
            notice.textContent = reason + " Modifications are unavailable.";
            editor.summary.appendChild(notice);
        }
        editor.verificationStatus.textContent = "Review status: " + status;
        editor.sheetEligibility.textContent =
            "Confirmation sheet: " + (summary.confirmationSheetEligible ? "available" : "not available");
        editor.approvalEligibility.textContent =
            "Production approval: " + (summary.productionApprovalEligible ? "approved" : "not approved");
        editor.verificationStatus.className = status === "Draft"
            ? "lineup-warning" : "lineup-positive";

        editor.sheetEligibility.className = summary.confirmationSheetEligible
            ? "lineup-positive" : "lineup-neutral";

        editor.approvalEligibility.className = summary.productionApprovalEligible
            ? "lineup-positive" : "lineup-warning";

        editor.state.textContent = (summary.validationErrors || []).length
            ? "Validation issues: " + summary.validationErrors.join(" ")
            : "";

        editor.entries.replaceChildren();
        entries.forEach(function (entry) {
            const row = document.createElement("tr");
            [entry.playerName, entry.jerseyNumber, entry.size].forEach(function (value) {
                cell(row, value);
            });

            const actions = document.createElement("td");
            actionButton(actions, "Edit", function () {
                openEditForm(entry);
            });
            actionButton(actions, "Delete", function () {
                deleteEntry(entry);
            });
            row.appendChild(actions);
            editor.entries.appendChild(row);
        });
        editor.empty.hidden = entries.length > 0;

        editor.verifyName.checked = review.namesChecked === true;
        editor.verifyNumber.checked = review.numbersChecked === true;
        editor.verifySize.checked = review.sizesChecked === true;
        editor.verifyDesign.checked = review.designChecked === true;
        editor.confirmBox.checked =
            review.customerConfirmedBy !== null && review.customerConfirmedBy !== undefined
            && review.customerConfirmedAt !== null && review.customerConfirmedAt !== undefined;

        applyControlStates();
    }

    function openLineup(orderId) {
        if (!sessionReady || !editor || !dialog) {
            return;
        }
        if (mutationPending || printPending) {
            return;
        }
        if (!orders.length) {
            notify("No orders are available.");
            return;
        }

        selectionEpoch += 1;
        const epoch = selectionEpoch;
        selectedOrderId = orderId || selectedOrderId || orders[0].id;
        populateOrderSelect();
        editor.orderSelect.value = selectedOrderId;
        clearForms();
        removeEditForm();
        editor.entries.replaceChildren();

        if (!dialog.open) {
            dialog.showModal();
            dialog.scrollTop = 0;
        }
        loadLineup(selectedOrderId, epoch);
    }

    async function mutate(path, payload, successMessage, errorTarget) {
        if (mutationPending || !mutationAllowed()) {
            return null;
        }
        if (!payload || typeof payload !== "object") {
            return null;
        }
        if (payload.orderId !== selectedOrderId || !current || current.order.id !== selectedOrderId) {
            notify("The selected order changed. The request was not sent.");
            return null;
        }

        const orderId = selectedOrderId;
        const epoch = selectionEpoch;
        const scrollTop = dialog.scrollTop;
        mutationPending = true;
        applyControlStates();

        try {
            const data = await DanpotchAuth.request(path, "POST", payload);
            if (epoch !== selectionEpoch || selectedOrderId !== orderId) {
                return null;
            }
            const refreshed = await loadLineup(orderId, epoch);
            if (refreshed) {
                if (epoch === selectionEpoch && selectedOrderId === orderId && dialog.open) {
                    dialog.scrollTop = scrollTop;
                }
                notify(successMessage);
            } else {
                refreshRequired = true;
                applyControlStates();
                notify(successMessage + " The refreshed line-up could not be loaded. Use Retry Loading Line-up.");
            }
            return data;
        } catch (error) {
            if (epoch !== selectionEpoch || selectedOrderId !== orderId) {
                return null;
            }
            handleError(error, errorTarget || null);
            applyControlStates();
            return null;
        } finally {
            mutationPending = false;
            applyControlStates();
        }
    }

    async function addPlayer() {
        if (!mutationAllowed()) {
            return;
        }
        const name = editor.name.value;
        const number = editor.number.value;
        const size = editor.size.value;
        if (name.trim() === "") {
            editor.entryError.textContent = "Player name is required.";
            return;
        }
        if (number === "") {
            editor.entryError.textContent = "Jersey number is required.";
            return;
        }
        if (size === "") {
            editor.entryError.textContent = "Select a size.";
            return;
        }

        const saved = await mutate("api/lineup/save.php", {
            action: "add",
            orderId: selectedOrderId,
            playerName: name,
            jerseyNumber: number,
            size: size,
        }, "Player added.", editor.entryError);

        if (saved) {
            editor.name.value = "";
            editor.number.value = "";
            editor.size.value = "";
            editor.entryError.textContent = "";
        }
    }

    function jsonByteLength(payload) {
        const text = JSON.stringify(payload);
        if (typeof TextEncoder === "function") {
            return new TextEncoder().encode(text).length;
        }
        return unescape(encodeURIComponent(text)).length;
    }

    // Pure parser. Only ordinary surrounding ASCII spaces are removed; tabs,
    // BOM, and other control/format characters are preserved or rejected with
    // their original line number instead of being silently stripped.
    function trimAsciiSpaces(value) {
        return value.replace(/^[ ]+/, "").replace(/[ ]+$/, "");
    }

    function parseBulkEntries(text) {
        const entries = [];
        const errors = [];
        text.split(/\r?\n/).forEach(function (rawLine, index) {
            const line = trimAsciiSpaces(rawLine);
            if (line === "") {
                return;
            }
            const fields = line.split(",").map(trimAsciiSpaces);
            if (fields.length !== 3) {
                errors.push("Line " + (index + 1) + ": Use Player Name, Jersey Number, Size.");
                return;
            }

            const playerName = fields[0];
            const jerseyNumber = fields[1];
            const size = fields[2];
            if (/^[\uFEFF\t\r\n]/.test(playerName) || /[\uFEFF\t\r\n]$/.test(playerName)) {
                errors.push("Line " + (index + 1)
                    + ": player name has leading or trailing control/BOM characters.");
                return;
            }
            if (playerName === "" || jerseyNumber === "" || size === "") {
                errors.push("Line " + (index + 1) + ": name, number, and size are required.");
                return;
            }

            entries.push({
                playerName: playerName,
                jerseyNumber: jerseyNumber,
                size: size,
            });
        });

        return { entries: entries, errors: errors };
    }

    async function addBulkPlayers() {
        if (!mutationAllowed()) {
            return;
        }

        const parsed = parseBulkEntries(editor.bulk.value);
        if (parsed.errors.length > 0) {
            editor.bulkError.textContent = parsed.errors.join(" ");
            return;
        }
        if (parsed.entries.length === 0) {
            editor.bulkError.textContent = "Enter at least one jersey.";
            return;
        }

        const payload = {
            action: "bulk_add",
            orderId: selectedOrderId,
            entries: parsed.entries,
        };
        const bytes = jsonByteLength(payload);
        if (bytes > MAX_REQUEST_BYTES) {
            editor.bulkError.textContent =
                "The batch is too large (" + bytes + " bytes). Reduce the number of entries.";
            return;
        }

        const saved = await mutate("api/lineup/save.php", payload, "Players added.", editor.bulkError);
        if (saved) {
            editor.bulk.value = "";
            editor.bulkError.textContent = "";
        }
    }

    function openEditForm(entry) {
        if (!mutationAllowed()) {
            return;
        }

        const orderId = selectedOrderId;
        const entryId = entry.id;
        const epoch = selectionEpoch;
        const existing = document.getElementById("player-edit-form");
        if (existing) {
            existing.remove();
        }

        const form = document.createElement("form");
        form.id = "player-edit-form";
        form.className = "lineup-edit-form";

        const title = document.createElement("h3");
        title.textContent = "Edit Jersey Player";
        form.appendChild(title);

        const nameLabel = document.createElement("label");
        nameLabel.textContent = "Player Name";
        nameLabel.style.display = "block";
        nameLabel.style.marginTop = "12px";
        const nameInput = document.createElement("input");
        nameInput.type = "text";
        nameInput.maxLength = 60;
        nameInput.value = entry.playerName;
        nameInput.required = true;
        nameLabel.appendChild(nameInput);
        form.appendChild(nameLabel);

        const numberLabel = document.createElement("label");
        numberLabel.textContent = "Jersey Number";
        numberLabel.style.display = "block";
        numberLabel.style.marginTop = "12px";
        const numberInput = document.createElement("input");
        numberInput.type = "text";
        numberInput.maxLength = 4;
        numberInput.value = entry.jerseyNumber;
        numberInput.required = true;
        numberLabel.appendChild(numberInput);
        form.appendChild(numberLabel);

        const sizeLabel = document.createElement("label");
        sizeLabel.textContent = "Jersey Size";
        sizeLabel.style.display = "block";
        sizeLabel.style.marginTop = "12px";
        const sizeInput = document.createElement("select");
        SIZES.forEach(function (size) {
            const option = document.createElement("option");
            option.value = size;
            option.textContent = size;
            sizeInput.appendChild(option);
        });
        sizeInput.value = entry.size;
        sizeInput.required = true;
        sizeLabel.appendChild(sizeInput);
        form.appendChild(sizeLabel);

        const error = document.createElement("p");
        error.className = "error";
        form.appendChild(error);

        const save = document.createElement("button");
        save.type = "submit";
        save.className = "primary";
        save.textContent = "Save Changes";
        const cancel = document.createElement("button");
        cancel.type = "button";
        cancel.textContent = "Cancel";
        cancel.addEventListener("click", function () {
            form.remove();
        });
        form.appendChild(save);
        form.appendChild(cancel);

        form.addEventListener("submit", function (event) {
            event.preventDefault();

            if (
                mutationPending ||
                !current ||
                !current.order ||
                current.order.id !== orderId ||
                selectedOrderId !== orderId ||
                epoch !== selectionEpoch ||
                current.summary.readOnly === true
            ) {
                form.remove();
                notify("That line-up is no longer active. The edit was not sent.");
                return;
            }

            const stillPresent = (current.entries || []).some(function (candidate) {
                return candidate.id === entryId;
            });
            if (!stillPresent) {
                form.remove();
                notify("That player is no longer in this line-up. The edit was not sent.");
                return;
            }

            const name = nameInput.value;
            const number = numberInput.value;
            const size = sizeInput.value;
            if (name.trim() === "" || number === "" || size === "") {
                error.textContent = "Player name, jersey number, and size are required.";
                return;
            }

            mutate("api/lineup/save.php", {
                action: "edit",
                orderId: orderId,
                entryId: entryId,
                playerName: name,
                jerseyNumber: number,
                size: size,
            }, "Player saved.", error).then(function (saved) {
                // A rejected request for the same order keeps unsaved values.
                if (saved && epoch === selectionEpoch && selectedOrderId === orderId) {
                    form.remove();
                }
            });
        });

        const tableWrap = editor.entries.closest(".table-wrap");
        tableWrap.parentNode.insertBefore(form, tableWrap);
        form.scrollIntoView({ behavior: "smooth", block: "nearest" });
        nameInput.focus();
        applyControlStates();
    }

    async function deleteEntry(entry) {
        if (!mutationAllowed()) {
            return;
        }
        if (!window.confirm("Delete " + entry.playerName + " from this line-up?")) {
            return;
        }
        await mutate("api/lineup/save.php", {
            action: "delete",
            orderId: selectedOrderId,
            entryId: entry.id,
        }, "Player deleted.", null);
    }

    async function validateLineup() {
        if (!mutationAllowed()) {
            return;
        }
        const status = current.review && current.review.status
            ? current.review.status
            : current.summary.status;
        if (current.summary.canValidate !== true || (status !== "Draft" && status !== "Validated")) {
            editor.verificationError.textContent = "Validation is not available for this line-up.";
            return;
        }
        if (!checkboxes().every(function (checkbox) {
            return checkbox.checked;
        })) {
            editor.verificationError.textContent = "Confirm all four verification checks before validating.";
            return;
        }
        const payload = {
            action: "validate",
            orderId: selectedOrderId,
        };
        VERIFICATION_FIELDS.forEach(function (field, index) {
            payload[field] = checkboxes()[index].checked;
        });
        await mutate("api/lineup/review.php", payload, "Line-up validated.", editor.verificationError);
    }

    async function recordCustomerConfirmation() {
        if (!mutationAllowed()) {
            return;
        }
        const status = current.review && current.review.status
            ? current.review.status
            : current.summary.status;
        if (status !== "Validated") {
            editor.verificationError.textContent = "Customer confirmation requires a validated line-up.";
            return;
        }
        if (!editor.confirmBox.checked) {
            editor.verificationError.textContent =
                "Confirm that the customer confirmed the line-up outside the system.";
            return;
        }
        await mutate("api/lineup/review.php", {
            action: "customer_confirm",
            orderId: selectedOrderId,
            customerConfirmed: true,
        }, "Customer confirmation recorded.", editor.verificationError);
    }

    async function approveForPrinting() {
        if (!isOwner) {
            return;
        }
        if (!mutationAllowed()) {
            return;
        }
        if (!current || current.order.id !== selectedOrderId) {
            return;
        }
        const authoritativeStatus = current.review && current.review.status
            ? current.review.status
            : current.summary.status;
        if (authoritativeStatus !== "Customer Confirmed") {
            editor.verificationError.textContent = "Final approval requires a customer-confirmed line-up.";
            return;
        }
        await mutate("api/lineup/review.php", {
            action: "approve",
            orderId: selectedOrderId,
        }, "Line-up approved for printing.", editor.verificationError);
    }

    function printValue(value) {
        return value === null || value === undefined || value === "" ? "—" : String(value);
    }

    function renderPrintSheet(data) {
        const sheet = document.getElementById("lineup-sheet");
        if (!sheet) {
            return;
        }
        sheet.replaceChildren();

        const heading = document.createElement("h1");
        heading.textContent = "Danpotch Sportswear";
        sheet.appendChild(heading);
        const title = document.createElement("h2");
        title.textContent = "Customer Lineup Confirmation Sheet";
        sheet.appendChild(title);

        const meta = document.createElement("div");
        meta.className = "sheet-meta";
        sheet.appendChild(meta);
        const addMeta = function (label, value, wrap) {
            const paragraph = document.createElement("p");
            const labelNode = document.createElement("strong");
            labelNode.textContent = label + ": ";
            paragraph.appendChild(labelNode);
            const valueNode = document.createElement("span");
            valueNode.textContent = printValue(value);
            if (wrap) {
                valueNode.className = "sheet-wrap";
            }
            paragraph.appendChild(valueNode);
            meta.appendChild(paragraph);
        };

        addMeta("Order ID", data.order.id, false);
        addMeta("Customer Name", data.order.customerName, false);
        addMeta("Team Name", data.order.team, false);
        addMeta("Order Quantity", data.order.quantity, false);
        addMeta("Design / Colors", data.order.design, true);
        addMeta("Size Breakdown", data.order.sizes, true);
        addMeta("Due Date", data.order.due, false);
        addMeta("Lineup Review Status", data.review.status || data.summary.status, false);

        const table = document.createElement("table");
        const head = document.createElement("thead");

        const referenceRow = document.createElement("tr");
        const reference = document.createElement("th");
        reference.colSpan = 4;
        reference.className = "sheet-order-reference";
        reference.textContent = "Order: " + printValue(data.order.id);
        referenceRow.appendChild(reference);
        head.appendChild(referenceRow);

        const headRow = document.createElement("tr");
        ["No.", "Player Name", "Jersey Number", "Size"].forEach(function (label) {
            const th = document.createElement("th");
            th.textContent = label;
            headRow.appendChild(th);
        });
        head.appendChild(headRow);
        table.appendChild(head);

        const body = document.createElement("tbody");
        (data.entries || []).forEach(function (entry, index) {
            const row = document.createElement("tr");
            [String(index + 1), entry.playerName, entry.jerseyNumber, entry.size]
                .forEach(function (value, column) {
                    const td = document.createElement("td");
                    td.textContent = printValue(value);
                    if (column === 1) {
                        td.className = "sheet-wrap";
                    }
                    row.appendChild(td);
                });
            body.appendChild(row);
        });
        table.appendChild(body);
        sheet.appendChild(table);

        const statement = document.createElement("p");
        statement.textContent =
            "I confirm that the player names, jersey numbers, and sizes listed above are correct for this order.";
        sheet.appendChild(statement);

        const signatures = document.createElement("div");
        signatures.className = "sheet-signatures";
        ["Customer Signature", "Date"]
            .forEach(function (label) {
                const line = document.createElement("p");
                line.className = "signature-line";
                line.textContent = label;
                signatures.appendChild(line);
            });
        sheet.appendChild(signatures);
    }

    function releasePrintState() {
        printPending = false;
        printOrderId = null;
        printEpoch = null;
    }

    function cleanupPrintSheet() {
        // Idempotent: unrelated or repeated print events must not interfere.
        if (!printPending && !document.body.classList.contains("printing-sheet")) {
            return;
        }
        const sheet = document.getElementById("lineup-sheet");
        if (sheet) {
            sheet.hidden = true;
            sheet.replaceChildren();
        }
        document.body.classList.remove("printing-sheet");
        if (
            dialog.open
            && selectedOrderId !== null
            && selectedOrderId === printOrderId
            && printEpoch === selectionEpoch
        ) {
            dialog.scrollTop = printScrollTop;
        }
        releasePrintState();
        applyControlStates();
    }

    async function openPrintSheet() {
        if (!sessionReady || !editor || !dialog.open || printPending || mutationPending) {
            return;
        }
        if (
            lineupLoading || lineupError || refreshRequired
            || current === null || selectedOrderId === null
            || current.order.id !== selectedOrderId
            || current.summary.confirmationSheetEligible !== true
        ) {
            return;
        }

        const orderId = selectedOrderId;
        const epoch = selectionEpoch;
        printPending = true;
        printOrderId = orderId;
        printEpoch = epoch;
        printScrollTop = dialog.scrollTop;
        applyControlStates();

        try {
            const data = await DanpotchAuth.request(
                "api/lineup/index.php?orderId=" + encodeURIComponent(orderId),
                "GET"
            );
            if (epoch !== selectionEpoch || selectedOrderId !== orderId || !dialog.open) {
                cleanupPrintSheet();
                return;
            }
            if (
                !data || !data.order || data.order.id !== orderId || !data.summary
                || data.summary.confirmationSheetEligible !== true
            ) {
                notify("A confirmation sheet is not available for this line-up.");
                cleanupPrintSheet();
                return;
            }

            renderPrintSheet(data);
            const sheet = document.getElementById("lineup-sheet");
            if (!sheet) {
                cleanupPrintSheet();
                return;
            }
            sheet.hidden = false;
            document.body.classList.add("printing-sheet");
            // printPending stays active until afterprint fires; some browsers
            // return from window.print() before the preview is closed.
            try {
                window.print();
            } catch (error) {
                editor.verificationError.textContent =
                    "Unable to open the print dialog. " + (error.message || "Please try again.");
                cleanupPrintSheet();
            }
        } catch (error) {
            if (epoch === selectionEpoch && selectedOrderId === orderId && dialog.open) {
                handleError(error, editor.verificationError);
            }
            cleanupPrintSheet();
        }
    }

    addButton.addEventListener("click", function () {
        openLineup(null);
    });

    search.addEventListener("input", renderOrders);

    dialog.addEventListener("cancel", function (event) {
        if (mutationPending || printPending) {
            event.preventDefault();
        }
    });

    dialog.addEventListener("close", function () {
        selectionEpoch += 1;
        current = null;
        removeEditForm();
        applyControlStates();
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
            isEmployee = session.user.role === "Employee";
            sessionReady = isOwner || isEmployee;
            userRole.textContent = session.user.username + " · " + session.user.role;
            userRole.hidden = false;
            if (!sessionReady) {
                notify("Access denied: this account role cannot manage line-ups.");
                return;
            }
            toolbar.hidden = false;
            ordersPanel.hidden = false;

            editor = buildEditor();
            editor.close.addEventListener("click", function () {
                if (!mutationPending && !printPending) {
                    dialog.close();
                }
            });
            editor.orderSelect.addEventListener("change", function () {
                if (mutationPending || printPending) {
                    editor.orderSelect.value = selectedOrderId;
                    return;
                }
                selectionEpoch += 1;
                selectedOrderId = editor.orderSelect.value;
                clearForms();
                editor.entries.replaceChildren();
                current = null;
                loadLineup(selectedOrderId, selectionEpoch);
            });
            editor.reload.addEventListener("click", function () {
                if (mutationPending || selectedOrderId === null) {
                    return;
                }
                selectionEpoch += 1;
                loadLineup(selectedOrderId, selectionEpoch);
            });
            editor.entryAdd.addEventListener("click", addPlayer);
            editor.bulkAdd.addEventListener("click", addBulkPlayers);
            editor.validate.addEventListener("click", validateLineup);
            editor.confirm.addEventListener("click", recordCustomerConfirmation);
            editor.approve.addEventListener("click", approveForPrinting);
            editor.printSheet.addEventListener("click", openPrintSheet);
            window.addEventListener("afterprint", function () {
                // A print event from another workflow must not cancel a
                // pending lineup sheet request that has not been shown yet.
                if (document.body.classList.contains("printing-sheet")) {
                    cleanupPrintSheet();
                }
            });
            checkboxes().forEach(function (checkbox) {
                checkbox.addEventListener("change", applyControlStates);
            });
            editor.confirmBox.addEventListener("change", applyControlStates);

            applyControlStates();
            await loadOrders();
        } catch (error) {
            handleError(error);
        }
    })();
});
