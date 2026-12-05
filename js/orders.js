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
    // The backend-authoritative workflow: only the immediate next step may be requested.
    const NEXT_STATUS = {
        "Pending": "Design Preparation",
        "Design Preparation": "Design Approved",
        "Design Approved": "In Production",
        "In Production": "Quality Checking",
        "Quality Checking": "Ready for Pickup",
        "Ready for Pickup": "Completed"
    };
    // Production-relevant order fields become immutable at release. Notes and
    // deadlines remain editable under the existing lifecycle rules.
    const PRODUCTION_LOCKED_STATUSES = [
        "In Production", "Quality Checking", "Ready for Pickup", "Completed"
    ];
    // Same payment methods used by the dedicated Payments page.
    const PAYMENT_METHODS = ["Cash", "GCash", "Maya", "Bank Transfer"];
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
    const priceAdjustmentsPanel = document.getElementById("price-adjustments-panel");
    const priceAdjustmentEmpty = document.getElementById("price-adjustments-empty");
    const priceRequestDialog = document.getElementById("price-request-dialog");
    const priceRequestForm = document.getElementById("price-request-form");
    const priceRequestError = document.getElementById("price-request-error");
    const priceRequestSubmit = priceRequestForm.querySelector("button[type=submit]");
    const priceReviewDialog = document.getElementById("price-review-dialog");
    const priceReviewForm = document.getElementById("price-review-form");
    const priceReviewError = document.getElementById("price-review-error");
    const approvePriceRequestButton = document.getElementById("approve-price-request");
    const rejectPriceRequestButton = document.getElementById("reject-price-request");
    const proposedDiscountType = document.getElementById("proposed-discount-type");
    const proposedDiscountValue = document.getElementById("proposed-discount-value");
    const priceDetailsDialog = document.getElementById("price-details-dialog");
    const priceDetailsContent = document.getElementById("price-details-content");
    const quoteButton = document.getElementById("quote-button");
    const quoteDialog = document.getElementById("quote-dialog");
    const quoteForm = document.getElementById("quote-form");
    const quoteProduct = document.getElementById("quote-product");
    const quoteQuantity = document.getElementById("quote-quantity");
    const quotePrice = document.getElementById("quote-price");
    const quoteCost = document.getElementById("quote-cost");
    const quoteDiscountType = document.getElementById("quote-discount-type");
    const quoteDiscountValue = document.getElementById("quote-discount-value");
    const quoteResult = document.getElementById("quote-result");
    const quoteError = document.getElementById("quote-error");
    const quoteSubmit = document.getElementById("calculate-quote");
    const sortSelect = document.createElement("select");
    let orders = [];
    let customers = [];
    let products = [];
    let priceAdjustmentRequests = [];
    let priceAdjustmentRequestsLoaded = false;
    let isOwner = false;
    let isEmployee = false;
    let mutationPending = false;
    let acknowledgement = null;
    let acknowledgementGeneration = 0;
    let acknowledgementState = "idle";
    let statusCurrentValue = "";
    let quotePending = false;
    let quoteGeneration = 0;
    let refreshGeneration = 0;
    let editingOrder = null;
    let priceRequestOrder = null;
    let reviewingPriceRequest = null;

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
    // Status options are populated per order in openStatus() from NEXT_STATUS.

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

    function validInitialDownPayment(value) {
        if (typeof value !== "string") return false;
        const trimmed = value.trim();
        return /^\d{1,11}(?:\.\d{1,2})?$/.test(trimmed) && toCents(trimmed) > 0n;
    }

    function initialDownPaymentValue() {
        const input = document.getElementById("field-down-payment");
        if (!input) return null;
        const raw = input.value.trim();
        if (raw === "") return null;
        return validInitialDownPayment(raw) ? fromCents(toCents(raw)) : null;
    }

    function resetDownPaymentFields() {
        const amount = document.getElementById("field-down-payment");
        const method = document.getElementById("field-down-payment-method");
        if (amount) amount.value = "";
        if (method) method.value = "";
    }

    function applyEditorRoleVisibility() {
        const costLabel = document.querySelector('label[for="field-cost"]');
        if (costLabel) costLabel.hidden = isOwner !== true;
        const costInput = document.getElementById("field-cost");
        if (costInput) costInput.value = isOwner === true ? costInput.value : "";
        const editing = editingOrder !== null;
        ["label-down-payment", "label-down-payment-method"].forEach(function (id) {
            const label = document.getElementById(id);
            if (label) label.hidden = editing;
        });
        ["field-down-payment", "field-down-payment-method"].forEach(function (id) {
            const field = document.getElementById(id);
            if (field) field.disabled = editing;
        });
        const method = document.getElementById("field-down-payment-method");
        if (method) {
            const amount = document.getElementById("field-down-payment");
            method.disabled = editing || !amount || amount.value.trim() === "";
        }
    }

    function applyRoleNavigation(user) {
        // The button is hidden in the HTML until an Owner session is verified.
        if (quoteButton) quoteButton.hidden = isOwner !== true;
        if (window.DanpotchNav && typeof window.DanpotchNav.applyRole === "function") {
            window.DanpotchNav.applyRole(user);
        }
    }

    // Acknowledgement UI is created here so no backend or HTML template change
    // is required. Tokens always come from the server and are never generated.
    const acknowledgementBox = document.createElement("div");
    acknowledgementBox.id = "status-acknowledgement";
    acknowledgementBox.hidden = true;
    const acknowledgementText = document.createElement("p");
    acknowledgementBox.appendChild(acknowledgementText);
    const acknowledgementLabel = document.createElement("label");
    const acknowledgementConfirm = document.createElement("input");
    acknowledgementConfirm.type = "checkbox";
    acknowledgementConfirm.id = "status-ack-confirm";
    acknowledgementLabel.appendChild(acknowledgementConfirm);
    acknowledgementLabel.appendChild(document.createTextNode(" I acknowledge the missing material configuration"));
    acknowledgementBox.appendChild(acknowledgementLabel);
    const acknowledgementRetry = document.createElement("button");
    acknowledgementRetry.type = "button";
    acknowledgementRetry.id = "status-ack-retry";
    acknowledgementRetry.textContent = "Retry Loading Configuration";
    acknowledgementRetry.hidden = true;
    acknowledgementBox.appendChild(acknowledgementRetry);
    statusError.parentNode.insertBefore(acknowledgementBox, statusError);

    function refreshStatusSaveButton() {
        const next = NEXT_STATUS[statusCurrentValue] || null;
        const selected = document.getElementById("status-value").value;
        const blocking = selected === "In Production" && isOwner && (
            acknowledgementState === "loading"
            || acknowledgementState === "failed"
            || acknowledgementState === "invalidated"
            || (acknowledgementState === "required" && !acknowledgementConfirm.checked)
        );
        statusSaveButton.disabled = next === null || blocking;
    }

    function clearAcknowledgement(state) {
        acknowledgementGeneration += 1;
        acknowledgement = null;
        acknowledgementConfirm.checked = false;
        acknowledgementConfirm.disabled = true;
        acknowledgementRetry.hidden = true;
        acknowledgementBox.hidden = true;
        acknowledgementText.textContent = "";
        acknowledgementState = state || "idle";
        refreshStatusSaveButton();
    }

    function retryAcknowledgement() {
        const orderId = document.getElementById("status-order-id").value;
        if (document.getElementById("status-value").value === "In Production") {
            fetchAcknowledgement(orderId, "In Production");
        }
    }
    acknowledgementRetry.addEventListener("click", retryAcknowledgement);
    acknowledgementConfirm.addEventListener("change", refreshStatusSaveButton);

    function validAcknowledgementInfo(info) {
        return !!info && typeof info === "object"
            && typeof info.requiresAcknowledgement === "boolean"
            && Array.isArray(info.missingTasks)
            && typeof info.token === "string"
            && /^[0-9a-f]{64}$/.test(info.token)
            && typeof info.orderId === "string"
            && typeof info.productId === "string"
            && info.orderId === document.getElementById("status-order-id").value;
    }

    async function fetchAcknowledgement(orderId, requestedStatus) {
        clearAcknowledgement("idle");
        if (!isOwner || requestedStatus !== "In Production") {
            acknowledgementState = "ready";
            refreshStatusSaveButton();
            return;
        }
        const generation = acknowledgementGeneration;
        acknowledgementState = "loading";
        acknowledgementBox.hidden = false;
        acknowledgementText.textContent = "Checking material configuration…";
        acknowledgementConfirm.disabled = true;
        acknowledgementRetry.hidden = true;
        refreshStatusSaveButton();
        try {
            const data = await DanpotchAuth.request(
                "api/orders/status.php?orderId=" + encodeURIComponent(orderId), "GET"
            );
            if (
                generation !== acknowledgementGeneration ||
                document.getElementById("status-order-id").value !== orderId ||
                document.getElementById("status-value").value !== requestedStatus
            ) {
                return;
            }
            const info = data && data.usage;
            if (!validAcknowledgementInfo(info)) {
                acknowledgement = null;
                acknowledgementState = "failed";
                acknowledgementBox.hidden = false;
                acknowledgementText.textContent =
                    "Unexpected acknowledgement information. Use Retry Loading Configuration.";
                acknowledgementConfirm.disabled = true;
                acknowledgementRetry.hidden = false;
                refreshStatusSaveButton();
                return;
            }
            if (info.requiresAcknowledgement !== true) {
                clearAcknowledgement("ready");
                return;
            }
            acknowledgement = {
                orderId: orderId,
                status: requestedStatus,
                token: info.token,
                missingTasks: info.missingTasks || []
            };
            acknowledgementState = "required";
            acknowledgementText.textContent =
                "Missing material configuration: " + acknowledgement.missingTasks.join(", ");
            acknowledgementConfirm.disabled = false;
            acknowledgementRetry.hidden = true;
            refreshStatusSaveButton();
        } catch (error) {
            if (generation !== acknowledgementGeneration) return;
            if (error.status === 401) { window.location.replace("login.html"); return; }
            if (error.code === "PASSWORD_CHANGE_REQUIRED") {
                window.location.replace("change-password.html");
                return;
            }
            acknowledgement = null;
            acknowledgementState = "failed";
            acknowledgementText.textContent =
                "Material configuration could not be verified. Use Retry Loading Configuration before releasing.";
            acknowledgementConfirm.disabled = true;
            acknowledgementRetry.hidden = false;
            refreshStatusSaveButton();
        }
    }

    // Changing any quotation input, closing the dialog, or reopening it
    // invalidates in-flight responses and removes confidential results/errors.
    function invalidateQuote() {
        quoteGeneration += 1;
        quoteError.textContent = "";
        quoteResult.textContent = "Select a product and quantity, then choose Calculate Estimate.";
    }

    function quoteSelectedProduct() {
        return products.find(function (product) { return product.id === quoteProduct.value; });
    }

    function updateQuoteFinancialDisplay() {
        const product = quoteSelectedProduct();
        quotePrice.value = product ? money(product.sellingPrice) : "";
        quoteCost.value = product && isOwner === true ? money(product.unitCost) : "";
    }

    function updateQuoteDiscountInput() {
        const none = quoteDiscountType.value === "NONE";
        quoteDiscountValue.disabled = none;
        if (none) quoteDiscountValue.value = "0.00";
        else if (quoteDiscountValue.value.trim() === "") quoteDiscountValue.value = "0.00";
    }

    function openQuoteDialog() {
        if (isOwner !== true) return;
        if (products.length === 0) {
            notify("Add an active Product before creating an estimate.");
            return;
        }
        invalidateQuote();
        quoteForm.reset();
        setSelect(quoteProduct, products.map(function (product) {
            return {
                value: product.id,
                label: product.name + " — " + product.category + " (" + money(product.sellingPrice) + ")"
            };
        }));
        quoteQuantity.value = 1;
        quoteDiscountType.value = "NONE";
        updateQuoteFinancialDisplay();
        updateQuoteDiscountInput();
        quoteDialog.showModal();
    }

    function quoteRow(label, value) {
        const row = document.createElement("p");
        const name = document.createElement("strong");
        name.textContent = label + ": ";
        row.appendChild(name);
        row.appendChild(document.createTextNode(value));
        return row;
    }

    function discountLabel(type, value) {
        if (type === "PERCENTAGE") return "Percentage (" + value + "%)";
        if (type === "FIXED") return "Fixed (" + money(value) + ")";
        return "None";
    }

    function renderQuoteResult(estimate) {
        quoteResult.replaceChildren();
        const heading = document.createElement("strong");
        heading.textContent = "Estimated result — simulation only; not saved.";
        quoteResult.appendChild(heading);
        [
            ["Product", estimate.productName],
            ["Quantity", String(estimate.quantity)],
            ["Unit selling price", money(estimate.unitSellingPrice)],
            ["Unit production cost", money(estimate.unitProductionCost)],
            ["Discount", discountLabel(estimate.discountType, estimate.discountValue)],
            ["Gross amount", money(estimate.grossAmount)],
            ["Discount amount", money(estimate.discountAmount)],
            ["Estimated revenue", money(estimate.estimatedRevenue)],
            ["Estimated production cost", money(estimate.estimatedProductionCost)],
            ["Estimated profit", money(estimate.estimatedProfit)]
        ].forEach(function (row) {
            quoteResult.appendChild(quoteRow(row[0], row[1]));
        });
        const note = document.createElement("p");
        note.textContent = "No order ID or payment was created. Creating an order is a separate action.";
        quoteResult.appendChild(note);
    }

    function validateQuoteInput() {
        const quantity = quoteQuantity.value.trim();
        if (
            !/^[1-9]\d*$/.test(quantity)
            || quantity.length > 10
            || Number(quantity) > 4294967295
        ) {
            return "Quantity must be a positive whole number within the supported limit.";
        }
        const type = quoteDiscountType.value;
        if (!["NONE", "PERCENTAGE", "FIXED"].includes(type)) {
            return "Select None, Percentage, or Fixed for the discount.";
        }
        const value = quoteDiscountValue.value.trim();
        if (!validAdjustmentMoney(value)) {
            return "Enter a nonnegative discount value with no more than two decimal places.";
        }
        if (type === "NONE" && compareMoney(value, "0.00") !== 0) {
            return "A discount type of None requires a zero discount value.";
        }
        if (type === "PERCENTAGE" && compareMoney(value, "100.00") > 0) {
            return "Percentage discount cannot exceed 100.";
        }
        const product = quoteSelectedProduct();
        if (!product) return "Select an active product.";
        if (
            type === "FIXED"
            && compareMoney(value, multiplyMoney(product.sellingPrice, quantity)) > 0
        ) {
            return "Fixed discount cannot exceed the gross amount.";
        }
        return null;
    }

    async function submitQuote(event) {
        event.preventDefault();
        if (isOwner !== true || quotePending) return;
        const error = validateQuoteInput();
        if (error !== null) {
            quoteError.textContent = error;
            return;
        }
        // Capture the session/input generation before awaiting: a response
        // that arrives after inputs changed, dialog closed, or role changed
        // must never be rendered.
        const generation = quoteGeneration;
        quotePending = true;
        quoteSubmit.disabled = true;
        quoteError.textContent = "";
        try {
            const data = await DanpotchAuth.request("api/orders/quote.php", "POST", {
                productId: quoteProduct.value,
                quantity: quoteQuantity.value.trim(),
                discountType: quoteDiscountType.value,
                discountValue: quoteDiscountValue.value.trim()
            });
            if (isOwner !== true || !quoteDialog.open || generation !== quoteGeneration) return;
            renderQuoteResult(data);
        } catch (err) {
            if (isOwner !== true || !quoteDialog.open || generation !== quoteGeneration) return;
            handleError(err, quoteError);
        } finally {
            quotePending = false;
            quoteSubmit.disabled = false;
        }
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
            payment.className = "order-status-label";
            payment.classList.add(
                item.paymentStatus === "Fully Paid" ? "status-positive" :
                item.paymentStatus === "Partially Paid" ? "status-warning" :
                item.paymentStatus === "Unpaid" ? "status-negative" :
                "status-neutral"
            );
            balanceCell.appendChild(payment);
            const dueCell = cell(row, item.due);
            if (item.deadlinePriority) {
                dueCell.appendChild(document.createElement("br"));
                const deadline = document.createElement("small");
                deadline.textContent = item.deadlinePriority;
                deadline.className = "order-status-label";
                deadline.classList.add(
                    item.deadlinePriority === "On Schedule" ? "status-positive" :
                    item.deadlinePriority === "Urgent" ? "status-warning" :
                    item.deadlinePriority === "Overdue" ? "status-negative" :
                    "status-neutral"
                );
                if (item.daysRemaining !== null) {
                    deadline.textContent += " (" + item.daysRemaining + " days)";
                }
                dueCell.appendChild(deadline);
            }
            const workflowStatusCell = cell(row, item.status);
            const pendingAdjustment = pendingPriceRequest(item.id);
            if (pendingAdjustment) {
                workflowStatusCell.appendChild(document.createElement("br"));
                const adjustmentStatus = document.createElement("small");
                adjustmentStatus.textContent = "Price adjustment pending";
                adjustmentStatus.className = "order-status-label status-warning";
                workflowStatusCell.appendChild(adjustmentStatus);
            }

            if (viewSelect.value === "deleted") {
                const retained = document.createElement("small");
                retained.textContent = "Retained until restored";
                retained.className = "order-status-label status-neutral";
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
                if (isEmployee && item.status !== "Completed") {
                    if (pendingAdjustment) {
                        actionButton(actions, "Adjustment Pending", function () {});
                        actions.lastElementChild.disabled = true;
                    } else {
                        actionButton(actions, "Request Price Adjustment", function () {
                            openPriceRequest(item);
                        });
                    }
                }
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

    function pendingPriceRequest(orderId) {
        return priceAdjustmentRequests.find(function (request) {
            return request.orderId === orderId && request.status === "Pending";
        }) || null;
    }

    async function refreshPriceAdjustmentRequests() {
        const data = await DanpotchAuth.request("api/orders/price-adjustments/index.php", "GET");
        priceAdjustmentRequests = data.requests;
        priceAdjustmentRequestsLoaded = true;
        renderPriceAdjustmentRequests();
        render();
    }

    let priceHistoryPage = 1;
    const priceHistoryPageSize = 5;

    function renderPriceAdjustmentRequests() {
        const tbody = document.getElementById("price-adjustment-records");
        priceAdjustmentsPanel.hidden = !(isOwner || isEmployee);
        tbody.replaceChildren();
        // Sort a copy for presentation; preserve the complete request array.
        const sortedRequests = priceAdjustmentRequests.slice().sort(function (a, b) {
            return String(b.createdAt || "").localeCompare(String(a.createdAt || ""));
        });

        const total = sortedRequests.length;
        const pending = sortedRequests.filter(function (request) {
            return request.status === "Pending";
        }).length;

        const totalPages = Math.max(1, Math.ceil(total / priceHistoryPageSize));
        priceHistoryPage = Math.max(1, Math.min(priceHistoryPage, totalPages));

        const start = (priceHistoryPage - 1) * priceHistoryPageSize;
        const end = Math.min(start + priceHistoryPageSize, total);

        document.getElementById("price-history-count").textContent =
            priceAdjustmentRequestsLoaded
                ? total + (total === 1 ? " request" : " requests") + " · " + pending + " pending"
                : "Loading requests…";

        const pagination = document.getElementById("price-history-pagination");
        const previous = document.getElementById("price-history-prev");
        const next = document.getElementById("price-history-next");

        pagination.hidden = total <= priceHistoryPageSize;
        previous.disabled = priceHistoryPage <= 1;
        next.disabled = priceHistoryPage >= totalPages;

        document.getElementById("price-history-page-info").textContent =
            total ? "Showing " + (start + 1) + "–" + end + " of " + total + " requests" : "";

        previous.onclick = function () {
            priceHistoryPage--;
            renderPriceAdjustmentRequests();
        };

        next.onclick = function () {
            priceHistoryPage++;
            renderPriceAdjustmentRequests();
        };

        sortedRequests.slice(start, end).forEach(function (request) {
            const row = document.createElement("tr");
            cell(row, request.id);
            cell(row, request.orderId);
            cell(row, request.requesterName);
            cell(row, money(request.originalUnitPrice));
            cell(row, money(request.proposedUnitPrice));
            const reasonCell = cell(row, request.reason);
            reasonCell.title = request.reason;
            cell(row, request.createdAt);
            cell(row, request.status);
            const notesCell = cell(row, request.reviewNotes || "—");
            if (request.reviewNotes) {
                notesCell.title = request.reviewNotes;
            }
            const actions = document.createElement("td");
            actionButton(actions, "View Details", function () {
                openPriceDetails(request);
            });
            if (isOwner && request.status === "Pending") {
                actionButton(actions, "Review", function () {
                    openPriceReview(request);
                });
            }
            row.appendChild(actions);
            tbody.appendChild(row);
        });
        priceAdjustmentEmpty.hidden = priceAdjustmentRequests.length > 0;
        priceAdjustmentEmpty.textContent = priceAdjustmentRequestsLoaded
            ? "No price adjustment requests found."
            : "Loading price adjustment requests…";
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
                            ? "—"
                            : String(field[1]);

                    wrapper.append(label, value);
                    grid.appendChild(wrapper);
                });

                section.appendChild(grid);
                container.appendChild(section);
            }

            addSection("Order Information", [
                ["Order ID", item.id],
                ["Customer", item.customerName +
                    (item.customerPhone ? " — " + item.customerPhone : "")],
                ["Team", item.team],
                ["Product", item.productName + " — " + item.productCategory],
                ["Quantity", item.quantity + " configured units"],
                ["Size Breakdown", item.sizes],
                ["Design Description", item.design, true]
            ]);

            addSection("Pricing and Payment Summary", [
                ["Unit selling price", money(item.unitSellingPrice)],
                ["Gross amount", money(item.grossAmount)],
                ["Discount type", item.discountType],
                ["Discount value", item.discountValue],
                ["Discount amount", money(item.discountAmount)],
                ["Total amount", money(item.totalAmount)],
                ["Down payment recorded", money(item.downPayment)],
                ["Total payments received", money(item.paymentsReceived)],
                ["Remaining balance", money(item.remainingBalance)],
                ["Payment status", item.paymentStatus]
            ]);

            // Preserve strict Owner-only financial visibility.
            if (isOwner === true) {
                addSection("Production Cost and Profit — Owner Only", [
                    ["Shorts cost snapshot", money(item.shortsCost)],
                    ["Upper jersey cost snapshot", money(item.upperJerseyCost)],
                    ["Cutting labor rate snapshot", money(item.cuttingLaborRate)],
                    ["Heat pressing labor rate snapshot", money(item.heatPressingLaborRate)],
                    ["Printing labor rate snapshot", money(item.printingLaborRate)],
                    ["Unit production cost", money(item.unitProductionCost)],
                    ["Estimated production cost", money(item.estimatedProductionCost)],
                    ["Estimated profit", money(item.estimatedProfit)]
                ]);
            }

            addSection("Schedule and Order Status", [
                ["Order status", item.status],
                ["Lifecycle", item.lifecycle],
                ["Order date", item.date],
                ["Due date", item.due],
                ["Deadline", deadline, true]
            ]);

            addSection("Notes", [
                ["Order notes", item.notes, true]
            ]);

            const history = document.createElement("section");
            history.className = "record-detail-section";

            const heading = document.createElement("h3");
            heading.textContent = "Status History";
            history.appendChild(heading);

            if (item.statusHistory.length === 0) {
                const paragraph = document.createElement("p");
                paragraph.textContent = "No status history recorded.";
                history.appendChild(paragraph);
            } else {
                item.statusHistory.forEach(function (entry) {
                    const paragraph = document.createElement("p");
                    paragraph.className = "record-history-entry";

                    const previous = entry.previousStatus || "Initial status";
                    const actor = entry.changedByName || entry.changedBy || "System";

                    paragraph.textContent = entry.changedAt + ": " +
                        previous + " → " + entry.newStatus + " by " +
                        actor + (entry.notes ? " — " + entry.notes : "");

                    history.appendChild(paragraph);
                });
            }

            container.appendChild(history);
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
        const cost = isOwner === true
            ? (record ? record.unitProductionCost : product ? product.unitCost : "0.00")
            : "0.00";
        document.getElementById("field-price").value = price;
        const costInput = document.getElementById("field-cost");
        if (costInput) costInput.value = cost;
        applyEditorRoleVisibility();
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
        applyEditorRoleVisibility();
        const quantity = form.elements.quantity.value;
        const preview = document.getElementById("order-preview");
        if (!/^[1-9]\d*$/.test(quantity)) {
            preview.textContent = "Enter a positive whole-number quantity.";
            return;
        }
        const price = document.getElementById("field-price").value || "0.00";
        const gross = multiplyMoney(price, quantity);
        const discount = discountFromGross(
            gross,
            editingOrder ? editingOrder.discountType : "NONE",
            editingOrder ? editingOrder.discountValue : "0.00"
        );
        const total = subtractMoney(gross, discount);
        const parts = [
            "Gross sales: " + money(gross),
            "Discount: " + money(discount),
            "Total sales: " + money(total)
        ];

        // Production cost and estimated profit are Owner-only. Unknown roles
        // are treated as restricted, matching the API's fail-closed rule.
        if (isOwner === true) {
            const cost = document.getElementById("field-cost").value || "0.00";
            const production = multiplyMoney(cost, quantity);
            parts.push("Production cost: " + money(production));
            parts.push("Estimated profit: " + money(subtractMoney(total, production)));
        }

        if (editingOrder) {
            // Saved values are authoritative. Remaining balance includes all
            // recorded payments, not just the initial down payment.
            parts.push("Saved total: " + money(editingOrder.totalAmount));
            parts.push("Payments received: " + money(editingOrder.paymentsReceived));
            parts.push("Saved remaining balance: " + money(editingOrder.remainingBalance));
            if (String(editingOrder.quantity) !== quantity) {
                parts.push("Proposed quantity: " + quantity +
                    " — totals and balances are recalculated by the server and " +
                    "cannot fall below recorded payments.");
            }
        } else {
            const raw = document.getElementById("field-down-payment").value.trim();
            const down = initialDownPaymentValue() || "0.00";
            if (raw !== "" && !validInitialDownPayment(raw)) {
                parts.push("Invalid down payment: enter a positive amount with no more than two decimal places.");
            } else if (compareMoney(down, "0.00") > 0) {
                parts.push("Down payment: " + money(down));
            }
            if (compareMoney(down, "0.00") > 0 && compareMoney(down, total) > 0) {
                parts.push("Down payment cannot exceed the total order amount.");
            }
            const balance = compareMoney(down, total) > 0 ? "0.00" : subtractMoney(total, down);
            parts.push("Remaining balance: " + money(balance));
        }
        preview.textContent = parts.join(" | ");
    }

    function validAdjustmentMoney(value) {
        return /^\d{1,11}(?:\.\d{1,2})?$/.test(value);
    }

    function priceRequestCalculation(record) {
        const proposedPriceInput = document.getElementById("proposed-unit-price").value.trim();
        const discountTypeInput = proposedDiscountType.value;
        const unitPrice = proposedPriceInput === "" ? record.unitSellingPrice : proposedPriceInput;
        const discountType = discountTypeInput === "" ? record.discountType : discountTypeInput;
        const discountValue = discountTypeInput === ""
            ? record.discountValue
            : proposedDiscountValue.value.trim();
        if (!validAdjustmentMoney(unitPrice)) {
            throw new Error("Enter a nonnegative proposed price with no more than two decimal places.");
        }
        if (!validAdjustmentMoney(discountValue)) {
            throw new Error("Enter a nonnegative discount value with no more than two decimal places.");
        }
        const gross = multiplyMoney(unitPrice, record.quantity);
        if (discountType === "PERCENTAGE" && compareMoney(discountValue, "100.00") > 0) {
            throw new Error("Percentage discount cannot exceed 100.");
        }
        if (discountType === "FIXED" && compareMoney(discountValue, gross) > 0) {
            throw new Error("Fixed discount cannot exceed the proposed gross amount.");
        }
        const discount = discountFromGross(gross, discountType, discountValue);
        const total = subtractMoney(gross, discount);
        if (compareMoney(total, "0.00") < 0) {
            throw new Error("The proposed total cannot be negative.");
        }
        const profit = isOwner === true
            ? subtractMoney(total, record.estimatedProductionCost)
            : null;
        const changed = compareMoney(gross, record.grossAmount) !== 0 ||
            compareMoney(discount, record.discountAmount) !== 0 ||
            compareMoney(total, record.totalAmount) !== 0 ||
            (isOwner === true && compareMoney(profit, record.estimatedProfit) !== 0);
        if (!changed) {
            throw new Error("The proposal must produce an actual financial change.");
        }
        return {
            unitPrice: unitPrice,
            discountType: discountType,
            discountValue: discountValue,
            gross: gross,
            discount: discount,
            total: total,
            profit: profit
        };
    }

    function discountSummary(type, value, amount) {
        if (type === "PERCENTAGE") return value + "% (" + money(amount) + ")";
        if (type === "FIXED") return "Fixed " + money(amount);
        return "None (" + money(amount) + ")";
    }

    function updatePriceRequestPreview() {
        const preview = document.getElementById("price-request-preview");
        if (!priceRequestOrder) return;
        try {
            const proposed = priceRequestCalculation(priceRequestOrder);
            preview.replaceChildren();
            const current = document.createElement("span");
            current.textContent = "Current — Unit price: " + money(priceRequestOrder.unitSellingPrice) +
                " | Gross: " + money(priceRequestOrder.grossAmount) +
                " | Discount: " + discountSummary(priceRequestOrder.discountType,
                    priceRequestOrder.discountValue, priceRequestOrder.discountAmount) +
                " | Total: " + money(priceRequestOrder.totalAmount);
            const next = document.createElement("span");
            next.textContent = "Proposed — Unit price: " + money(proposed.unitPrice) +
                " | Gross: " + money(proposed.gross) +
                " | Discount: " + discountSummary(proposed.discountType,
                    proposed.discountValue, proposed.discount) +
                " | Total: " + money(proposed.total);
            if (isOwner === true) {
                current.textContent += " | Production cost: " +
                    money(priceRequestOrder.estimatedProductionCost) +
                    " | Estimated profit: " + money(priceRequestOrder.estimatedProfit);
                next.textContent += " | Production cost: " +
                    money(priceRequestOrder.estimatedProductionCost) +
                    " | Estimated profit: " + money(proposed.profit);
            }
            preview.appendChild(current);
            preview.appendChild(document.createElement("br"));
            preview.appendChild(next);
        } catch (error) {
            preview.textContent = error.message;
        }
    }

    function updatePriceRequestDiscountInput() {
        const type = proposedDiscountType.value;
        const enabled = type === "PERCENTAGE" || type === "FIXED";
        proposedDiscountValue.disabled = !enabled;
        if (type === "PERCENTAGE") {
            proposedDiscountValue.max = "100";
            proposedDiscountValue.placeholder = "0 to 100";
        } else {
            proposedDiscountValue.removeAttribute("max");
            proposedDiscountValue.placeholder = "0.00";
        }
        if (type === "NONE") proposedDiscountValue.value = "0.00";
        if (type === "") proposedDiscountValue.value = "";
        updatePriceRequestPreview();
    }

    function openPriceRequest(item) {
        if (mutationPending || !isEmployee || viewSelect.value !== "active" || pendingPriceRequest(item.id)) return;
        priceRequestOrder = item;
        priceRequestForm.reset();
        priceRequestError.textContent = "";
        document.getElementById("price-request-order").textContent = item.id + " — " + item.customerName;
        updatePriceRequestDiscountInput();
        priceRequestDialog.showModal();
    }

    function openPriceReview(request) {
        if (mutationPending || !isOwner || request.status !== "Pending") return;
        reviewingPriceRequest = request;
        priceReviewForm.reset();
        priceReviewError.textContent = "";
        const content = document.getElementById("price-review-content");
        content.replaceChildren();

        const requestInfo = document.createElement("div");
        requestInfo.className = "price-review-request";
        [
            ["Request ID: ", request.id],
            ["Order ID: ", request.orderId],
            ["Requested By: ", request.requesterName],
            ["Request Date: ", request.createdAt],
            ["Reason: ", request.reason]
        ].forEach(function (item) {
            const paragraph = document.createElement("p");
            paragraph.textContent = item[0] + item[1];
            requestInfo.appendChild(paragraph);
        });
        content.appendChild(requestInfo);

        function addComparisonRow(column, label, value) {
            const row = document.createElement("div");
            row.className = "price-review-row";
            const labelElement = document.createElement("span");
            labelElement.textContent = label;
            const valueElement = document.createElement("span");
            valueElement.textContent = value;
            row.append(labelElement, valueElement);
            column.appendChild(row);
        }

        const comparison = document.createElement("div");
        comparison.className = "price-review-comparison";

        const currentColumn = document.createElement("div");
        currentColumn.className = "price-review-column";
        const currentHeading = document.createElement("h3");
        currentHeading.textContent = "Current";
        currentColumn.appendChild(currentHeading);
        addComparisonRow(currentColumn, "Unit selling price", money(request.currentUnitPrice));
        addComparisonRow(currentColumn, "Gross sales", money(request.currentGrossAmount));
        addComparisonRow(currentColumn, "Discount", discountSummary(request.currentDiscountType,
            request.currentDiscountValue, request.currentDiscountAmount));
        addComparisonRow(currentColumn, "Total sales", money(request.currentTotalAmount));
        addComparisonRow(currentColumn, "Production cost", money(request.currentEstimatedProductionCost));
        addComparisonRow(currentColumn, "Estimated profit", money(request.currentEstimatedProfit));

        const proposedColumn = document.createElement("div");
        proposedColumn.className = "price-review-column";
        const proposedHeading = document.createElement("h3");
        proposedHeading.textContent = "Proposed";
        proposedColumn.appendChild(proposedHeading);
        addComparisonRow(proposedColumn, "Unit selling price", money(request.proposedUnitPrice));
        addComparisonRow(proposedColumn, "Gross sales", money(request.proposedGrossAmount));
        addComparisonRow(proposedColumn, "Discount", discountSummary(request.proposedDiscountType,
            request.proposedDiscountValue, request.proposedDiscountAmount));
        addComparisonRow(proposedColumn, "Total sales", money(request.proposedTotalAmount));
        addComparisonRow(proposedColumn, "Production cost", money(request.proposedEstimatedProductionCost));
        addComparisonRow(proposedColumn, "Estimated profit", money(request.proposedEstimatedProfit));

        comparison.append(currentColumn, proposedColumn);
        content.appendChild(comparison);

        const difference = document.createElement("p");
        difference.className = "price-review-difference";
        const differenceLabel = document.createElement("span");
        differenceLabel.textContent = "Estimated Profit Difference (Proposed − Current): ";
        const differenceValue = document.createElement("strong");
        differenceValue.textContent = money(subtractMoney(
            request.proposedEstimatedProfit,
            request.currentEstimatedProfit
        ));
        difference.append(differenceLabel, differenceValue);
        content.appendChild(difference);

        priceReviewDialog.showModal();
    }

    function openPriceDetails(request) {
        if (!request) return;
        const content = priceDetailsContent;
        content.replaceChildren();

        const originalEstimatedProfit = isOwner === true
            ? subtractMoney(request.originalTotalAmount, request.originalEstimatedProductionCost)
            : null;

        const requestInfo = document.createElement("div");
        requestInfo.className = "price-review-request";
        [
            ["Request ID: ", request.id],
            ["Order ID: ", request.orderId],
            ["Requested By: ", request.requesterName],
            ["Request Date: ", request.createdAt],
            ["Status: ", request.status],
            ["Reason: ", request.reason]
        ].forEach(function (item) {
            const paragraph = document.createElement("p");
            paragraph.textContent = item[0] + item[1];
            requestInfo.appendChild(paragraph);
        });
        content.appendChild(requestInfo);

        function addComparisonRow(column, label, value) {
            const row = document.createElement("div");
            row.className = "price-review-row";
            const labelElement = document.createElement("span");
            labelElement.textContent = label;
            const valueElement = document.createElement("span");
            valueElement.textContent = value;
            row.append(labelElement, valueElement);
            column.appendChild(row);
        }

        const comparison = document.createElement("div");
        comparison.className = "price-review-comparison";

        const originalColumn = document.createElement("div");
        originalColumn.className = "price-review-column";
        const originalHeading = document.createElement("h3");
        originalHeading.textContent = "Original";
        originalColumn.appendChild(originalHeading);
        addComparisonRow(originalColumn, "Unit selling price", money(request.originalUnitPrice));
        addComparisonRow(originalColumn, "Gross sales", money(request.originalGrossAmount));
        addComparisonRow(originalColumn, "Discount", discountSummary(request.originalDiscountType,
            request.originalDiscountValue, request.originalDiscountAmount));
        addComparisonRow(originalColumn, "Total sales", money(request.originalTotalAmount));
        if (isOwner === true) {
            addComparisonRow(originalColumn, "Production cost", money(request.originalEstimatedProductionCost));
            addComparisonRow(originalColumn, "Estimated profit", money(originalEstimatedProfit));
        }

        const proposedColumn = document.createElement("div");
        proposedColumn.className = "price-review-column";
        const proposedHeading = document.createElement("h3");
        proposedHeading.textContent = "Proposed";
        proposedColumn.appendChild(proposedHeading);
        addComparisonRow(proposedColumn, "Unit selling price", money(request.proposedUnitPrice));
        addComparisonRow(proposedColumn, "Gross sales", money(request.proposedGrossAmount));
        addComparisonRow(proposedColumn, "Discount", discountSummary(request.proposedDiscountType,
            request.proposedDiscountValue, request.proposedDiscountAmount));
        addComparisonRow(proposedColumn, "Total sales", money(request.proposedTotalAmount));
        if (isOwner === true) {
            addComparisonRow(proposedColumn, "Production cost", money(request.proposedEstimatedProductionCost));
            addComparisonRow(proposedColumn, "Estimated profit", money(request.proposedEstimatedProfit));
        }

        comparison.append(originalColumn, proposedColumn);
        content.appendChild(comparison);

        if (isOwner === true) {
            const difference = document.createElement("p");
            difference.className = "price-review-difference";
            const differenceLabel = document.createElement("span");
            differenceLabel.textContent = "Estimated Profit Difference (Proposed − Original): ";
            const differenceValue = document.createElement("strong");
            differenceValue.textContent = money(subtractMoney(
                request.proposedEstimatedProfit,
                originalEstimatedProfit
            ));
            difference.append(differenceLabel, differenceValue);
            content.appendChild(difference);
        }

        const reviewInfo = document.createElement("div");
        reviewInfo.className = "price-review-request";
        const notes = document.createElement("p");
        const notesLabel = document.createElement("strong");
        notesLabel.textContent = "Owner Review Notes: ";
        notes.appendChild(notesLabel);
        notes.appendChild(document.createTextNode(request.reviewNotes || "—"));
        reviewInfo.appendChild(notes);
        const reviewer = document.createElement("p");
        reviewer.textContent = "Reviewer: " + (request.reviewerName || "—")
            + " | Review Date: " + (request.reviewedAt || "—");
        reviewInfo.appendChild(reviewer);
        content.appendChild(reviewInfo);

        priceDetailsDialog.showModal();
    }

    async function submitPriceRequest(event) {
        event.preventDefault();
        if (mutationPending || !priceRequestOrder) return;
        const reason = document.getElementById("price-request-reason").value.trim();
        if (reason === "") {
            priceRequestError.textContent = "A reason for the price adjustment is required.";
            return;
        }
        let proposed;
        try {
            proposed = priceRequestCalculation(priceRequestOrder);
        } catch (error) {
            priceRequestError.textContent = error.message;
            return;
        }

        mutationPending = true;
        priceRequestSubmit.disabled = true;
        priceRequestError.textContent = "";
        try {
            const priceInput = document.getElementById("proposed-unit-price").value.trim();
            const discountInput = proposedDiscountType.value;
            await DanpotchAuth.request("api/orders/price-adjustments/request.php", "POST", {
                orderId: priceRequestOrder.id,
                proposedUnitPrice: priceInput === "" ? null : priceInput,
                proposedDiscountType: discountInput === "" ? null : discountInput,
                proposedDiscountValue: discountInput === "" ? null : proposed.discountValue,
                reason: reason
            });
            priceRequestDialog.close();
            notify("Price adjustment request submitted.");
            await Promise.all([refresh(), refreshPriceAdjustmentRequests()]);
        } catch (error) {
            handleError(error, priceRequestDialog.open ? priceRequestError : null);
        } finally {
            mutationPending = false;
            priceRequestSubmit.disabled = false;
        }
    }

    async function reviewPriceRequest(action) {
        if (mutationPending || !reviewingPriceRequest) return;
        mutationPending = true;
        approvePriceRequestButton.disabled = true;
        rejectPriceRequestButton.disabled = true;
        priceReviewError.textContent = "";
        try {
            await DanpotchAuth.request("api/orders/price-adjustments/review.php", "POST", {
                id: reviewingPriceRequest.id,
                action: action,
                reviewNotes: document.getElementById("price-review-notes").value
            });
            priceReviewDialog.close();
            notify("Price adjustment request " + (action === "approve" ? "approved." : "rejected."));
            await Promise.all([refresh(), refreshPriceAdjustmentRequests()]);
        } catch (error) {
            handleError(error, priceReviewDialog.open ? priceReviewError : null);
        } finally {
            mutationPending = false;
            approvePriceRequestButton.disabled = false;
            rejectPriceRequestButton.disabled = false;
        }
    }

    function productionLockNote() {
        let note = document.getElementById("production-lock-note");
        if (!note) {
            note = document.createElement("p");
            note.id = "production-lock-note";
            note.className = "form-preview";
            formError.parentNode.insertBefore(note, formError);
        }
        return note;
    }

    function applyProductionFieldLock(item) {
        const locked = Boolean(item) && PRODUCTION_LOCKED_STATUSES.includes(item.status) &&
            item.lifecycle === "active";
        ["customerId", "team", "design", "sizes", "quantity"].forEach(function (name) {
            const field = form.elements[name];
            if (field) field.disabled = locked;
        });
        const note = productionLockNote();
        if (locked) {
            note.textContent = "Production has been released for this order. Customer, product, " +
                "quantity, team, design, and size breakdown are frozen. Notes and due date remain editable.";
            note.hidden = false;
        } else {
            note.textContent = "";
            note.hidden = true;
        }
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
        resetDownPaymentFields();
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
        applyProductionFieldLock(item || null);
        updateFinancialDisplay(item || null);
        editor.showModal();
    }

    function openStatus(item) {
        if (item.lifecycle !== "active") {
            notify("Restore the order before changing its status.");
            return;
        }
        const next = NEXT_STATUS[item.status] || null;
        const options = [{ value: item.status, label: item.status + " (current)" }];
        if (next) options.push({ value: next, label: next + " (next step)" });
        statusForm.reset();
        statusError.textContent = "";
        document.getElementById("status-order-id").value = item.id;
        setSelect(document.getElementById("status-value"), options, item.status);
        statusCurrentValue = item.status;
        clearAcknowledgement("idle");
        if (next === null) {
            statusError.textContent = item.status === "Completed"
                ? "Completed orders cannot change status."
                : "No further transition is available for this order.";
        }
        statusDialog.showModal();
        if (next === "In Production") fetchAcknowledgement(item.id, "In Production");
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

        const creating = !form.elements.id.value;
        let downPayment = null;
        let downPaymentMethod = null;
        if (creating) {
            const raw = document.getElementById("field-down-payment").value.trim();
            if (raw !== "") {
                if (!validInitialDownPayment(raw)) {
                    formError.textContent =
                        "Enter a positive down payment with no more than two decimal places.";
                    return;
                }
                downPayment = fromCents(toCents(raw));
                downPaymentMethod = document.getElementById("field-down-payment-method").value.trim();
                if (!PAYMENT_METHODS.includes(downPaymentMethod)) {
                    formError.textContent = "Select a valid payment method.";
                    return;
                }
                const price = document.getElementById("field-price").value || "0.00";
                if (compareMoney(downPayment, multiplyMoney(price, quantity)) > 0) {
                    formError.textContent = "Down payment cannot exceed the total order amount.";
                    return;
                }
            }
        }

        mutationPending = true;
        saveButton.disabled = true;
        formError.textContent = "";
        try {
            const payload = {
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
            };
            if (downPayment !== null) {
                payload.downPayment = downPayment;
                payload.downPaymentMethod = downPaymentMethod;
            }
            const data = await DanpotchAuth.request("api/orders/save.php", "POST", payload);
            editor.close();
            const saved = data && data.order ? data.order : null;
            notify(saved
                ? "Record saved successfully. Down payment: " + money(saved.downPayment) +
                    " · Payments received: " + money(saved.paymentsReceived) +
                    " · Remaining balance: " + money(saved.remainingBalance) +
                    " (" + saved.paymentStatus + ")."
                : "Record saved successfully.");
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
        if (mutationPending || statusSaveButton.disabled) return;
        const orderId = document.getElementById("status-order-id").value;
        const status = document.getElementById("status-value").value;
        statusError.textContent = "";
        if (status === "In Production" && isOwner) {
            const validToken = acknowledgement
                && /^[0-9a-f]{64}$/.test(String(acknowledgement.token || ""))
                && acknowledgement.orderId === orderId
                && acknowledgement.status === status;
            // Fail closed: only ready, or required with a current server token
            // and explicit confirmation, may release.
            const allowed = acknowledgementState === "ready"
                || (acknowledgementState === "required" && validToken && acknowledgementConfirm.checked);
            if (!allowed) {
                if (acknowledgementState === "loading") {
                    statusError.textContent = "Still checking material configuration. Wait for the result.";
                } else if (acknowledgementState === "failed" || acknowledgementState === "invalidated") {
                    statusError.textContent =
                        "Material configuration could not be verified. Use Retry Loading Configuration first.";
                } else {
                    statusError.textContent = "Confirm the current material configuration before release.";
                }
                return;
            }
        }
        mutationPending = true;
        Array.prototype.forEach.call(statusForm.querySelectorAll("input, select, button"), function (element) {
            element.disabled = true;
        });
        acknowledgementRetry.disabled = true;
        statusSaveButton.disabled = true;
        const payload = { id: orderId, status: status };
        if (status === "In Production" && isOwner && acknowledgementState === "required"
            && acknowledgementConfirm.checked) {
            payload.usageAcknowledgement = acknowledgement.token;
        }
        let saved = false;
        try {
            await DanpotchAuth.request("api/orders/status.php", "POST", payload);
            saved = true;
            clearAcknowledgement("idle");
            statusDialog.close();
            notify("Order status updated.");
            await refresh();
        } catch (error) {
            if (saved) {
                notify("Order status updated, but the display could not be refreshed. "
                    + "Refresh data before making another change.");
            } else {
                clearAcknowledgement(status === "In Production" && isOwner ? "invalidated" : "idle");
                if (status === "In Production" && isOwner) {
                    acknowledgementBox.hidden = false;
                    acknowledgementText.textContent =
                        "The acknowledgement was rejected or is stale. Retry loading configuration, then confirm again.";
                    acknowledgementConfirm.disabled = true;
                    acknowledgementRetry.hidden = false;
                }
                if (status === "In Production" && !isOwner && error.code === "USAGE_ACKNOWLEDGEMENT_REQUIRED") {
                    statusError.textContent =
                        "Material configuration is incomplete. Contact the Owner to acknowledge it before release.";
                } else {
                    handleError(error, statusDialog.open ? statusError : null);
                }
            }
        } finally {
            mutationPending = false;
            Array.prototype.forEach.call(statusForm.querySelectorAll("input, select, button"), function (element) {
                element.disabled = false;
            });
            acknowledgementRetry.disabled = false;
            refreshStatusSaveButton();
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
        resetDownPaymentFields();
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
    priceRequestForm.addEventListener("submit", submitPriceRequest);
    priceRequestForm.addEventListener("input", updatePriceRequestPreview);
    proposedDiscountType.addEventListener("change", updatePriceRequestDiscountInput);
    document.getElementById("close-price-request").addEventListener("click", function () {
        priceRequestDialog.close();
    });
    document.getElementById("cancel-price-request").addEventListener("click", function () {
        priceRequestDialog.close();
    });
    priceRequestDialog.addEventListener("close", function () {
        priceRequestOrder = null;
    });
    priceReviewForm.addEventListener("submit", function (event) {
        event.preventDefault();
    });
    approvePriceRequestButton.addEventListener("click", function () {
        reviewPriceRequest("approve");
    });
    rejectPriceRequestButton.addEventListener("click", function () {
        reviewPriceRequest("reject");
    });
    document.getElementById("close-price-review").addEventListener("click", function () {
        priceReviewDialog.close();
    });
    document.getElementById("cancel-price-review").addEventListener("click", function () {
        priceReviewDialog.close();
    });
    priceReviewDialog.addEventListener("close", function () {
        reviewingPriceRequest = null;
    });
    document.getElementById("close-price-details").addEventListener("click", function () {
        priceDetailsDialog.close();
    });
    document.getElementById("cancel-price-details").addEventListener("click", function () {
        priceDetailsDialog.close();
    });
    quoteButton.addEventListener("click", openQuoteDialog);
    document.getElementById("close-quote").addEventListener("click", function () {
        quoteDialog.close();
    });
    document.getElementById("cancel-quote").addEventListener("click", function () {
        quoteDialog.close();
    });
    quoteForm.addEventListener("submit", submitQuote);
    quoteProduct.addEventListener("change", updateQuoteFinancialDisplay);
    quoteDiscountType.addEventListener("change", updateQuoteDiscountInput);
    [quoteProduct, quoteQuantity, quoteDiscountType, quoteDiscountValue].forEach(function (input) {
        input.addEventListener("input", invalidateQuote);
        input.addEventListener("change", invalidateQuote);
    });
    quoteDialog.addEventListener("close", invalidateQuote);
    document.getElementById("status-value").addEventListener("change", function () {
        if (mutationPending) return;
        clearAcknowledgement("idle");
        const orderId = document.getElementById("status-order-id").value;
        if (document.getElementById("status-value").value === "In Production") {
            fetchAcknowledgement(orderId, "In Production");
        } else {
            acknowledgementState = "ready";
            refreshStatusSaveButton();
        }
    });
    statusDialog.addEventListener("close", function () {
        if (!mutationPending) clearAcknowledgement("idle");
    });
    statusDialog.addEventListener("cancel", function (event) {
        if (mutationPending) event.preventDefault();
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
            isEmployee = session.user.role === "Employee";
            setSelect(
                document.getElementById("field-down-payment-method"),
                [{ value: "", label: "Select payment method" }].concat(
                    PAYMENT_METHODS.map(function (method) {
                        return { value: method, label: method };
                    })
                ),
                ""
            );
            applyRoleNavigation(session.user);
            renderPriceAdjustmentRequests();
            document.querySelector(".user-role").textContent =
                session.user.username + " · " + session.user.role;
            await Promise.all([loadOptions(), refresh(), refreshPriceAdjustmentRequests()]);
        } catch (error) {
            handleError(error);
        }
    })();
});
