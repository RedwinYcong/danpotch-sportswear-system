document.addEventListener("DOMContentLoaded", function () {
    const byId = function (id) { return document.getElementById(id); };
    const protectedContent = byId("protected-content");
    const recordsBody = byId("records");
    const usageBody = byId("usage-records");
    const historyBody = byId("history-records");
    const search = byId("search");
    const filter = byId("filter");
    const productSelect = byId("product-select");
    const historyFilter = byId("history-material-filter");

    let materials = [];
    let products = [];
    let usageRules = [];
    let movements = [];
    let isOwner = false;
    let mutationPending = false;
    let usageGeneration = 0;
    let historyGeneration = 0;
    let materialGeneration = 0;
    let boundUsageProduct = "";
    let lastProductSelection = "";
    let boundMovementId = null;
    let usageFailed = false;
    let usageLoading = false;
    let historyFailed = false;
    const stale = { materials: false, usage: false, history: false };

    function handleError(error, target) {
        if (!error) {
            notify("The request could not be completed.");
            return;
        }
        if (error.status === 401 || error.code === "AUTHENTICATION_REQUIRED") {
            window.location.replace("login.html");
            return;
        }
        if (error.code === "PASSWORD_CHANGE_REQUIRED") {
            window.location.replace("change-password.html");
            return;
        }
        if (error.status === 403 || error.code === "PERMISSION_DENIED") {
            window.location.replace("dashboard.html");
            return;
        }
        if (error.code === "CSRF_FAILED") {
            window.location.reload();
            return;
        }
        const message = error.message || "The request could not be completed.";
        if (target) target.textContent = message;
        else notify(message);
    }

    function isZeroQuantity(value) {
        const parts = String(value === null || value === undefined ? "" : value)
            .replace(/^[+-]/, "").split(".");
        return parts.length > 0 && parts.every(function (part) { return /^0*$/.test(part); });
    }

    function materialName(id) {
        for (let i = 0; i < materials.length; i += 1) {
            if (materials[i].id === id) return materials[i].name;
        }
        return id || "—";
    }

    function setBusy(button, busy) {
        if (!button) return;
        button.disabled = busy === true;
    }

    // A form cannot be changed or cancelled while its mutation is in flight.
    // Controls that were already disabled before the busy state must keep that
    // state afterwards (e.g. the product field while editing a usage rule).
    const busyDisabled = new WeakMap();
    function setFormBusy(form, busy) {
        if (!form) return;
        const controls = form.elements
            || (form.querySelector ? form.querySelector("form")?.elements : null);
        if (!controls) return;
        Array.prototype.forEach.call(controls, function (element) {
            if (busy === true) {
                if (!busyDisabled.has(element)) busyDisabled.set(element, element.disabled === true);
                element.disabled = true;
            } else if (busyDisabled.has(element)) {
                element.disabled = busyDisabled.get(element);
                busyDisabled.delete(element);
            }
        });
    }

    function markStale(section, isStale) {
        stale[section] = isStale === true;
        updateAddRuleState();
        byId("stale-" + section).hidden = !stale[section];
        if (section === "materials") {
            setBusy(byId("add-material"), stale.materials);
            setBusy(byId("new-movement"), stale.materials);
        } else if (section === "usage") {
            updateAddRuleState();
        }
        renderMaterials();
    }

    function handleRefreshFailure(section, savedDescription, additionalSections) {
        markStale(section, true);
        (additionalSections || []).forEach(function (name) { markStale(name, true); });
        notify(savedDescription + " The change was saved, but the display could not be refreshed; "
            + "data may be stale. Use Refresh Data to reload before making another change.");
    }

    // DanpotchAuth.request throws structured errors: network failures have no
    // status, malformed responses carry INVALID_RESPONSE, and 5xx responses
    // cannot prove that a POST did not persist.
    function isUncertainOutcome(error) {
        if (!error) return true;
        if (error.code === "NETWORK_ERROR" || error.code === "INVALID_RESPONSE") return true;
        if (typeof error.status !== "number") return true;
        return error.status >= 500;
    }

    function handleUncertainMutation(sections) {
        sections.forEach(function (name) { markStale(name, true); });
        notify("We could not confirm whether the change was saved. Refresh Data and review "
            + "the latest records before submitting another change.");
    }

    function assertFresh(section) {
        if (!stale[section]) return true;
        notify("Refresh Data before making another change.");
        return false;
    }

    function updateAddRuleState() {
        const hasProduct = products.some(function (p) { return p.isActive === true; });
        const hasMaterial = materials.some(function (m) { return m.archived !== true; });
        byId("add-rule").disabled = stale.usage || usageFailed || usageLoading || !hasProduct || !hasMaterial;
    }

    function setSection(name) {
        const sections = ["materials", "usage", "history"];
        sections.forEach(function (section) {
            const panel = byId("section-" + section);
            const tab = byId("tab-" + section);
            if (panel) panel.hidden = section !== name;
            if (tab) tab.setAttribute("aria-selected", section === name ? "true" : "false");
        });
    }

    function renderSummary() {
        let low = 0;
        let out = 0;
        materials.forEach(function (item) {
            if (item.lowStock === true) low += 1;
            if (isZeroQuantity(item.quantity)) out += 1;
        });
        byId("summary-active").textContent = String(materials.length);
        byId("summary-low").textContent = String(low);
        byId("summary-out").textContent = String(out);
    }

    function renderMaterials() {
        renderSummary();
        const query = search.value.toLowerCase().trim();
        const selected = filter.value;
        const matching = materials.filter(function (item) {
            const text = (item.name + " " + (item.category || "") + " " + (item.supplier || "")).toLowerCase();
            if (!text.includes(query)) return false;
            if (selected === "low") return item.lowStock === true;
            if (selected === "out") return isZeroQuantity(item.quantity);
            return true;
        });
        recordsBody.replaceChildren();
        matching.forEach(function (item) {
            const row = document.createElement("tr");
            cell(row, item.id);
            cell(row, item.name);
            cell(row, item.category || "—");
            cell(row, item.quantity + " " + item.unit);
            cell(row, item.minimumQuantity + " " + item.unit);
            cell(row, item.unitCost);
            const outOfStock = isZeroQuantity(item.quantity);
            const statusCell = document.createElement("td");
            const statusBadge = document.createElement("span");
            statusBadge.textContent = outOfStock ? "Out of Stock" : (item.lowStock ? "Low Stock" : "In Stock");
            statusBadge.className = (outOfStock || item.lowStock) ? "status low" : "status good";
            statusCell.style.verticalAlign = "middle";
            statusCell.appendChild(statusBadge);
            row.appendChild(statusCell);
            const actions = document.createElement("td");
            actionButton(actions, "View", function () { openMaterialDetail(item.id); });
            actionButton(actions, "Edit", function () { openEditor(item); });
            actionButton(actions, "Archive", function () { archiveMaterial(item); });
            row.appendChild(actions);
            recordsBody.appendChild(row);
        });
        byId("empty-state").hidden = matching.length > 0;
    }

    function openMaterialDetail(id) {
        const item = materials.find(function (m) { return m.id === id; });
        if (!item) {
            notify("Material not found.");
            return;
        }

        const container = byId("detail-content");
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

        addSection("Material Information", [
            ["ID", item.id],
            ["Material", item.name],
            ["Category", item.category || "—"],
            ["Supplier", item.supplier || "—"]
        ]);

        addSection("Stock Levels and Cost", [
            ["Available", item.quantity + " " + item.unit],
            ["Minimum quantity", item.minimumQuantity + " " + item.unit],
            ["Unit cost", item.unitCost],
            ["Low stock", item.lowStock ? "Yes" : "No"]
        ]);

        byId("detail-dialog").showModal();
    }

    function openEditor(item) {
        if (mutationPending || !isOwner || !assertFresh("materials")) return;
        const form = byId("record-form");
        form.reset();
        byId("form-error").textContent = "";
        byId("dialog-title").textContent = item ? "Edit Material" : "Add Material";
        byId("field-id").value = item ? item.id : "";
        byId("field-name").value = item ? item.name : "";
        byId("field-category").value = item && item.category ? item.category : "";
        byId("field-unit").value = item ? item.unit : "";
        byId("field-unitCost").value = item ? item.unitCost : "0.00";
        byId("field-minimumQuantity").value = item ? item.minimumQuantity : "0.000000";
        byId("field-supplier").value = item && item.supplier ? item.supplier : "";
        byId("editor").showModal();
    }

    async function saveMaterial(event) {
        event.preventDefault();
        if (mutationPending || !isOwner) return;
        const form = byId("record-form");
        const button = form.querySelector("button[type=submit]");
        const id = byId("field-id").value;
        const payload = {
            action: id ? "update" : "create",
            name: byId("field-name").value,
            category: byId("field-category").value,
            unit: byId("field-unit").value,
            unitCost: byId("field-unitCost").value.trim(),
            minimumQuantity: byId("field-minimumQuantity").value.trim(),
            supplier: byId("field-supplier").value
        };
        if (id) payload.id = id;
        let saved = false;
        mutationPending = true;
        try {
            setFormBusy(form, true);
            setBusy(button, true);
            byId("form-error").textContent = "";
            await DanpotchAuth.request("api/inventory/materials.php", "POST", payload);
            saved = true;
            byId("editor").close();
            notify("Material saved.");
            await refreshAll({ throwOnFailure: true });
            markStale("materials", false);
        } catch (error) {
            if (saved) handleRefreshFailure("materials", "The material was saved");
            else if (isUncertainOutcome(error)) handleUncertainMutation(["materials", "usage"]);
            else handleError(error, byId("editor").open ? byId("form-error") : null);
        } finally {
            mutationPending = false;
            setFormBusy(form, false);
            setBusy(button, false);
        }
    }

    async function archiveMaterial(item) {
        if (mutationPending || !isOwner || !assertFresh("materials")) return;
        if (!window.confirm("Archive " + item.name + "? This cannot be undone from Inventory.")) return;
        mutationPending = true;
        let saved = false;
        try {
            await DanpotchAuth.request("api/inventory/materials.php", "POST", {
                action: "archive", id: item.id
            });
            saved = true;
            notify("Material archived.");
            await refreshAll({ throwOnFailure: true });
            markStale("materials", false);
        } catch (error) {
            if (saved) handleRefreshFailure("materials", "The material was archived");
            else if (isUncertainOutcome(error)) handleUncertainMutation(["materials", "usage", "history"]);
            else handleError(error);
        } finally {
            mutationPending = false;
        }
    }

    function openMovementDialog() {
        if (mutationPending || !isOwner || !assertFresh("materials")) return;
        const select = byId("movement-material");
        select.replaceChildren();
        materials.forEach(function (item) {
            const option = document.createElement("option");
            option.value = item.id;
            option.textContent = item.id + " — " + item.name + " (available: " + item.quantity + " " + item.unit + ")";
            select.appendChild(option);
        });
        if (materials.length === 0) {
            notify("Add a material before recording a stock movement.");
            return;
        }
        byId("movement-form").reset();
        byId("movement-error").textContent = "";
        updateMovementHint();
        byId("movement-dialog").showModal();
    }

    function updateMovementHint() {
        const action = byId("movement-action").value;
        const label = action === "adjustment" ? "Corrected absolute stock quantity" : "Movement quantity";
        byId("movement-quantity-label").textContent = label;
        byId("movement-quantity-current").textContent = "—";
        const selected = materials.find(function (m) { return m.id === byId("movement-material").value; });
        if (selected) byId("movement-quantity-current").textContent = selected.quantity + " " + selected.unit;
    }

    async function saveMovement(event) {
        event.preventDefault();
        if (mutationPending || !isOwner) return;
        const button = byId("movement-form").querySelector("button[type=submit]");
        const action = byId("movement-action").value;
        const materialId = byId("movement-material").value;
        const value = byId("movement-quantity").value.trim();
        const reason = byId("movement-reason").value;
        const payload = { action: action, materialId: materialId, reason: reason };
        if (action === "adjustment") payload.correctedQuantity = value;
        else payload.quantity = value;
        let saved = false;
        mutationPending = true;
        try {
            setFormBusy(byId("movement-form"), true);
            setBusy(button, true);
            byId("movement-error").textContent = "";
            await DanpotchAuth.request("api/inventory/movements.php", "POST", payload);
            saved = true;
            byId("movement-dialog").close();
            notify("Stock movement recorded.");
            await refreshAll({ throwOnFailure: true });
            markStale("materials", false);
            markStale("history", false);
        } catch (error) {
            if (saved) handleRefreshFailure("materials", "The stock movement was saved", ["history"]);
            else if (isUncertainOutcome(error)) handleUncertainMutation(["materials", "history"]);
            else handleError(error, byId("movement-dialog").open ? byId("movement-error") : null);
        } finally {
            mutationPending = false;
            setFormBusy(byId("movement-form"), false);
            setBusy(button, false);
        }
    }

    function renderUsage() {
        usageBody.replaceChildren();
        usageRules.forEach(function (rule) {
            const row = document.createElement("tr");
            cell(row, rule.id);
            cell(row, rule.materialName || materialName(rule.materialId));
            cell(row, rule.productionTask);
            cell(row, rule.quantityPerPiece);
            const actions = document.createElement("td");
            actionButton(actions, "Edit", function () { openUsageDialog(rule); });
            actionButton(actions, "Remove", function () { removeUsageRule(rule); });
            row.appendChild(actions);
            usageBody.appendChild(row);
        });
        byId("usage-empty").hidden = usageFailed || usageRules.length > 0 || productSelect.value === "";
    }

    async function loadUsageRules(productId, options) {
        const throwOnFailure = !!(options && options.throwOnFailure);
        const generation = ++usageGeneration;
        boundUsageProduct = productId;
        usageRules = [];
        usageFailed = false;
        usageLoading = true;
        updateAddRuleState();
        renderUsage();
        byId("usage-loading").hidden = false;
        byId("usage-loading").textContent = "Loading usage rules…";
        if (!productId) {
            byId("usage-loading").hidden = true;
            byId("usage-empty").hidden = false;
            return true;
        }
        try {
            const data = await DanpotchAuth.request(
                "api/inventory/usage.php?productId=" + encodeURIComponent(productId), "GET"
            );
            if (generation !== usageGeneration || boundUsageProduct !== productSelect.value) return false;
            usageRules = data.usageRules || [];
            renderUsage();
            return true;
        } catch (error) {
            if (generation !== usageGeneration) return false;
            usageFailed = true;
            byId("usage-empty").hidden = true;
            byId("usage-loading").textContent = "Usage rules could not be loaded. Use Refresh Data to retry.";
            byId("usage-loading").hidden = false;
            if (throwOnFailure) throw error;
            handleError(error);
            return false;
        } finally {
            if (generation === usageGeneration) {
                usageLoading = false;
                updateAddRuleState();
                if (!usageFailed) byId("usage-loading").hidden = true;
            }
        }
    }

    function openUsageDialog(rule) {
        if (mutationPending || !isOwner || !assertFresh("usage") || usageFailed) return;
        const eligibleProducts = products.filter(function (p) { return p.isActive === true; });
        const eligibleMaterials = materials.filter(function (m) { return m.archived !== true; });
        if (eligibleProducts.length === 0 || eligibleMaterials.length === 0) {
            notify("An active product and an active material are required to configure usage.");
            return;
        }
        const form = byId("usage-form");
        form.reset();
        byId("usage-error").textContent = "";
        const editing = !!rule;
        byId("usage-dialog-title").textContent = editing ? "Edit Usage Rule" : "Add Usage Rule";
        byId("usage-rule-id").value = editing ? rule.id : "";
        const productField = byId("usage-product");
        productField.replaceChildren();
        products.forEach(function (product) {
            if (product.isActive !== true && editing && product.id !== rule.productId) return;
            if (product.isActive !== true && !editing) return;
            const option = document.createElement("option");
            option.value = product.id;
            option.textContent = product.id + " — " + product.name;
            productField.appendChild(option);
        });
        productField.value = editing ? rule.productId : productSelect.value;
        productField.disabled = editing;
        const materialField = byId("usage-material");
        materialField.replaceChildren();
        materials.forEach(function (material) {
            if (material.archived === true && (!editing || material.id !== rule.materialId)) return;
            const option = document.createElement("option");
            option.value = material.id;
            option.textContent = material.id + " — " + material.name;
            materialField.appendChild(option);
        });
        materialField.value = editing ? rule.materialId : "";
        byId("usage-task").value = editing ? rule.productionTask : "Printing";
        byId("usage-quantity").value = editing ? rule.quantityPerPiece : "0.000000";
        byId("usage-dialog").showModal();
    }

    async function saveUsageRule(event) {
        event.preventDefault();
        if (mutationPending || !isOwner) return;
        const button = byId("usage-form").querySelector("button[type=submit]");
        const id = byId("usage-rule-id").value;
        const productId = byId("usage-product").value;
        const payload = {
            action: id ? "update" : "create",
            productId: productId,
            materialId: byId("usage-material").value,
            productionTask: byId("usage-task").value,
            quantityPerPiece: byId("usage-quantity").value.trim()
        };
        if (id) payload.id = id;
        let saved = false;
        mutationPending = true;
        try {
            setFormBusy(byId("usage-form"), true);
            setBusy(button, true);
            byId("usage-error").textContent = "";
            await DanpotchAuth.request("api/inventory/usage.php", "POST", payload);
            saved = true;
            byId("usage-dialog").close();
            notify("Usage rule saved.");
            await loadUsageRules(productId, { throwOnFailure: true });
            markStale("usage", false);
        } catch (error) {
            if (saved) handleRefreshFailure("usage", "The usage rule was saved");
            else if (isUncertainOutcome(error)) handleUncertainMutation(["usage"]);
            else handleError(error, byId("usage-dialog").open ? byId("usage-error") : null);
        } finally {
            mutationPending = false;
            setFormBusy(byId("usage-form"), false);
            setBusy(button, false);
        }
    }

    async function removeUsageRule(rule) {
        if (mutationPending || !isOwner || !assertFresh("usage")) return;
        if (!window.confirm("Remove usage rule " + rule.id + "?")) return;
        mutationPending = true;
        const productId = rule.productId;
        let saved = false;
        try {
            await DanpotchAuth.request("api/inventory/usage.php", "POST", {
                action: "remove", id: rule.id
            });
            saved = true;
            notify("Usage rule removed.");
            await loadUsageRules(productId, { throwOnFailure: true });
            markStale("usage", false);
        } catch (error) {
            if (saved) handleRefreshFailure("usage", "The usage rule was removed");
            else if (isUncertainOutcome(error)) handleUncertainMutation(["usage"]);
            else handleError(error);
        } finally {
            mutationPending = false;
        }
    }

    function renderHistory() {
        const filterId = historyFilter.value;
        const matching = movements.filter(function (m) {
            return !filterId || m.materialId === filterId;
        }).slice().reverse();
        historyBody.replaceChildren();
        matching.forEach(function (movement) {
            const row = document.createElement("tr");
            cell(row, movement.occurredAt);
            cell(row, materialName(movement.materialId));
            const typeCell = cell(row, movement.movementType);
            if (movement.movementType === "Production Deduction") typeCell.className = "status";
            cell(row, movement.quantityDelta);
            cell(row, movement.quantityAfter);
            cell(row, movement.orderId || "—");
            cell(row, movement.productionTaskId || "—");
            cell(row, movement.reason || "—");
            const actions = document.createElement("td");
            actionButton(actions, "Details", function () { openMovementDetail(movement); });
            row.appendChild(actions);
            historyBody.appendChild(row);
        });
        byId("history-empty").hidden = historyFailed || matching.length > 0;
    }

    function openMovementDetail(movement) {
        const container = byId("movement-detail-content");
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

        addSection("Movement Information", [
            ["ID", movement.id],
            ["Material", materialName(movement.materialId) + " (" + movement.materialId + ")"],
            ["Type", movement.movementType],
            ["Change", movement.quantityDelta],
            ["Remaining stock", movement.quantityAfter]
        ]);

        addSection("Associated Order and Production", [
            ["Order", movement.orderId || "—"],
            ["Production task", movement.productionTaskId || "—"],
            ["Deduction key", movement.deductionKey || "—", true]
        ]);

        addSection("Audit Details", [
            ["Actor", movement.recordedBy || "—"],
            ["Recorded at", movement.occurredAt],
            ["Reason", movement.reason || "—", true]
        ]);

        boundMovementId = movement.id;
        byId("movement-detail-dialog").showModal();
    }

    async function loadMovements(options) {
        const throwOnFailure = !!(options && options.throwOnFailure);
        const generation = ++historyGeneration;
        historyFailed = false;
        byId("history-loading").hidden = false;
        byId("history-loading").textContent = "Loading movement history…";
        try {
            const data = await DanpotchAuth.request("api/inventory/movements.php", "GET");
            if (generation !== historyGeneration) return false;
            movements = data.movements || [];
            renderHistory();
            return true;
        } catch (error) {
            if (generation !== historyGeneration) return false;
            historyFailed = true;
            byId("history-empty").hidden = true;
            byId("history-loading").textContent = "Movement history could not be loaded. Use Refresh Data to retry.";
            byId("history-loading").hidden = false;
            if (throwOnFailure) throw error;
            handleError(error);
            return false;
        } finally {
            if (generation === historyGeneration && !historyFailed) byId("history-loading").hidden = true;
        }
    }

    function fillMovementFilter() {
        const current = historyFilter.value;
        historyFilter.replaceChildren();
        const all = document.createElement("option");
        all.value = "";
        all.textContent = "All materials";
        historyFilter.appendChild(all);
        materials.forEach(function (item) {
            const option = document.createElement("option");
            option.value = item.id;
            option.textContent = item.id + " — " + item.name;
            historyFilter.appendChild(option);
        });
        historyFilter.value = current;
    }

    async function refreshAll(options) {
        const throwOnFailure = !!(options && options.throwOnFailure);
        const generation = ++materialGeneration;
        const loadingState = byId("loading-state");
        loadingState.textContent = "Loading materials…";
        loadingState.hidden = false;

        let data;
        try {
            data = await DanpotchAuth.request("api/inventory/materials.php", "GET");
        } catch (error) {
            if (generation === materialGeneration) {
                loadingState.textContent = "Materials could not be loaded. Use Refresh Data to retry.";
                loadingState.hidden = false;
            }
            throw error;
        }

        if (generation !== materialGeneration) return false;
        materials = data.materials || [];
        renderMaterials();
        loadingState.hidden = true;
        fillMovementFilter();
        updateAddRuleState();
        const movementsOk = await loadMovements({ throwOnFailure: throwOnFailure });
        return generation === materialGeneration && movementsOk === true;
    }

    function refreshMaterialsView() {
        return refreshAll({ throwOnFailure: false }).then(function (ok) {
            // Only a confirmed successful authoritative refresh clears stale.
            if (ok === true) {
                markStale("materials", false);
                markStale("history", false);
                updateAddRuleState();
            }
            return ok === true;
        }, function () { return false; });
    }

    function refreshUsageView() {
        return loadUsageRules(productSelect.value, { throwOnFailure: false }).then(function (ok) {
            if (ok === true) {
                markStale("usage", false);
                updateAddRuleState();
            }
            return ok === true;
        }, function () { return false; });
    }

    function applyDeepLink() {
        const params = new URLSearchParams(window.location.search);
        const section = params.get("section");
        const productId = params.get("productId");
        if (section === "usage") setSection("usage");
        if (!productId) return null;
        const match = products.find(function (p) { return p.id === productId && p.isActive === true; });
        if (!match) {
            notify("The requested product is not available for usage configuration.");
            return null;
        }
        return productId;
    }

    ["materials", "usage", "history"].forEach(function (section) {
        byId("tab-" + section).addEventListener("click", function () { setSection(section); });
    });
    search.addEventListener("input", renderMaterials);
    filter.addEventListener("change", renderMaterials);
    byId("add-material").addEventListener("click", function () { openEditor(null); });
    byId("new-movement").addEventListener("click", openMovementDialog);
    byId("add-rule").addEventListener("click", function () { openUsageDialog(null); });
    byId("refresh-history").addEventListener("click", function () {
        if (stale.history) markStale("history", false);
        loadMovements();
    });
    byId("refresh-materials").addEventListener("click", refreshMaterialsView);
    byId("refresh-usage").addEventListener("click", refreshUsageView);
    productSelect.addEventListener("change", function () {
        if (stale.usage || usageFailed || mutationPending) {
            productSelect.value = lastProductSelection;
            notify("Refresh Data and resolve the pending change before switching products.");
            return;
        }
        lastProductSelection = productSelect.value;
        loadUsageRules(productSelect.value, { throwOnFailure: false });
    });
    historyFilter.addEventListener("change", renderHistory);
    byId("movement-action").addEventListener("change", updateMovementHint);
    byId("movement-material").addEventListener("change", updateMovementHint);
    byId("record-form").addEventListener("submit", saveMaterial);
    byId("movement-form").addEventListener("submit", saveMovement);
    byId("usage-form").addEventListener("submit", saveUsageRule);
    function guardedClose(dialog) {
        if (mutationPending) {
            notify("Please wait for the current change to finish.");
            return;
        }
        dialog.close();
    }
    byId("close-dialog").addEventListener("click", function () { guardedClose(byId("editor")); });
    byId("cancel-dialog").addEventListener("click", function () { guardedClose(byId("editor")); });
    byId("close-detail").addEventListener("click", function () { byId("detail-dialog").close(); });
    byId("close-movement").addEventListener("click", function () { guardedClose(byId("movement-dialog")); });
    byId("cancel-movement").addEventListener("click", function () { guardedClose(byId("movement-dialog")); });
    byId("close-usage").addEventListener("click", function () { guardedClose(byId("usage-dialog")); });
    byId("cancel-usage").addEventListener("click", function () { guardedClose(byId("usage-dialog")); });
    ["editor", "movement-dialog", "usage-dialog"].forEach(function (id) {
        byId(id).addEventListener("cancel", function (event) {
            if (mutationPending) event.preventDefault();
        });
    });
    byId("close-movement-detail").addEventListener("click", function () {
        boundMovementId = null;
        byId("movement-detail-dialog").close();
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
            if (session.user.role !== "Owner") {
                window.location.replace("dashboard.html");
                return;
            }
            isOwner = true;
            byId("user-role").textContent = session.user.username + " · " + session.user.role;
            if (window.DanpotchNav && typeof window.DanpotchNav.applyRole === "function") {
                window.DanpotchNav.applyRole(session.user);
            }
            protectedContent.hidden = false;
            const productData = await DanpotchAuth.request("api/products/index.php", "GET");
            products = productData.products || [];
            productSelect.replaceChildren();
            products.forEach(function (product) {
                const option = document.createElement("option");
                option.value = product.id;
                option.textContent = product.id + " — " + product.name;
                productSelect.appendChild(option);
            });
            await refreshAll();
            updateAddRuleState();
            const linkedProduct = applyDeepLink();
            if (linkedProduct || productSelect.value) {
                const selected = linkedProduct || productSelect.value;
                productSelect.value = selected;
                lastProductSelection = selected;
                await loadUsageRules(selected, { throwOnFailure: false });
                updateAddRuleState();
            } else {
                byId("usage-empty").textContent = "No active products are available for usage configuration.";
                byId("usage-empty").hidden = false;
                byId("usage-loading").hidden = true;
                updateAddRuleState();
            }
        } catch (error) {
            handleError(error);
        }
    })();
});
