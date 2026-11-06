document.addEventListener("DOMContentLoaded", function () {
    function prepare(form, data, record) {
        setSelect(form.elements.customerId, data.customers.map(function (item) { return { value: item.id, label: item.name }; }), record ? record.customerId : undefined);
        setSelect(form.elements.productId, data.products.map(function (item) { return { value: item.id, label: item.name }; }), record ? record.productId : undefined);
        if (!record) {
            form.elements.date.value = new Date().toISOString().slice(0, 10);
            form.elements.quantity.value = 1;
            const product = data.products[0];
            if (product) {
                form.elements.price.value = product.price;
                form.elements.cost.value = productCost(product);
            }
        }
    }
    function preview(form) {
        const quantity = Number(form.elements.quantity.value);
        const price = Number(form.elements.price.value);
        const cost = Number(form.elements.cost.value);
        document.getElementById("order-preview").textContent = "Sales: " + money(quantity * price) + " | Production cost: " + money(quantity * cost) + " | Estimated profit: " + money(quantity * (price - cost));
    }
    const productSelect = document.getElementById("field-productId");
    productSelect.addEventListener("change", function () {
        const product = getRecord(loadData().products, productSelect.value);
        if (!product) return;
        const form = document.getElementById("record-form");
        form.elements.price.value = product.price;
        form.elements.cost.value = productCost(product);
        preview(form);
    });
    const viewSelect = document.getElementById("order-view");
    const archiveHelp = document.getElementById("order-view-help");


    // ORDER SORTING
    const sortSelect = document.createElement("select");
    sortSelect.id = "order-sort";
    sortSelect.setAttribute("aria-label", "Sort orders");

    const sortOptions = [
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
    ];

    sortOptions.forEach(function (optionData) {
        const option = document.createElement("option");
        option.value = optionData[0];
        option.textContent = optionData[1];
        sortSelect.appendChild(option);
    });

    // Default sorting: ealiest due date first.
    sortSelect.value = "due-asc";

    // Add the dropdown beside the existing search/filter controls.
    const toolbar = document.querySelector(".toolbar");
    const addRecordButton = document.getElementById("add-button");

    toolbar.insertBefore(sortSelect, addRecordButton);




    function moveOrder(id, destination, confirmation) {
        if (!confirm(confirmation)) return;
        const data = loadData();
        const collections = [data.orders, data.archivedOrders, data.deletedOrders];
        let found = null;
        collections.forEach(function (collection) {
            const order = getRecord(collection, id);
            if (order) found = order;
        });
        if (!found) return notify("Order not found.");
        collections.forEach(function (collection) {
            const index = collection.findIndex(function (order) { return order.id === id; });
            if (index !== -1) collection.splice(index, 1);
        });
        delete found.deletedAt;
        if (destination === "deletedOrders") found.deletedAt = new Date().toISOString();
        data[destination].push(found);
        saveData(data);
        notify("Order moved successfully.");
        refreshOrders();
    }

    function renderLifecycleActions(container, order, data, refresh) {
        const view = viewSelect.value;
        if (view === "active") {
            actionButton(container, "Archive", function () {
                moveOrder(order.id, "archivedOrders", "Archive " + order.id + "? You can restore it anytime.");
            });
            actionButton(container, "Delete", function () {
                moveOrder(order.id, "deletedOrders", "Move " + order.id + " to the Recycle Bin for 30 days?");
            });
        } else {
            actionButton(container, "Restore", function () {
                moveOrder(order.id, "orders", "Restore " + order.id + " to active orders?");
            });
            if (view === "archived") {
                actionButton(container, "Delete", function () {
                    moveOrder(order.id, "deletedOrders", "Move archived order to the 30-day Recycle Bin?");
                });
            }
        }
    }

    const refreshOrders = setupCrud({
        
        getRows: function (data) {

            const key = viewSelect.value === "archived"
                ? "archivedOrders"
                : viewSelect.value === "deleted"
                    ? "deletedOrders"
                    : "orders";

            const orders = data[key].slice();

            const sortType = sortSelect.value;

            orders.sort(function (a, b) {

                switch (sortType) {

                    case "due-desc":
                        return (b.due || "").localeCompare(a.due || "");

                    case "due-asc":
                        return (a.due || "").localeCompare(b.due || "");

                    case "id-desc":
                        return b.id.localeCompare(a.id, undefined, {
                            numeric: true
                        });

                    case "id-asc":
                        return a.id.localeCompare(b.id, undefined, {
                            numeric: true
                        });

                    case "quantity-desc":
                        return Number(b.quantity) - Number(a.quantity);

                    case "quantity-asc":
                        return Number(a.quantity) - Number(b.quantity);

                    case "total-desc":
                        return orderTotal(b) - orderTotal(a);

                    case "total-asc":
                        return orderTotal(a) - orderTotal(b);

                    case "balance-desc":
                        return remainingBalance(data, b) -
                            remainingBalance(data, a);

                    case "balance-asc":
                        return remainingBalance(data, a) -
                            remainingBalance(data, b);

                    default:
                        return (b.due || "").localeCompare(a.due || "");
                }
            });

            return orders;
        },

        extraActions: renderLifecycleActions,
        allowEdit: function () { return viewSelect.value === "active"; },
        searchText: function (item, data) { const customer = getRecord(data.customers, item.customerId); return item.id + " " + item.team + " " + (customer ? customer.name : ""); },
        filterValue: function (item) { return item.stage; },
        filters: STAGES.map(function (stage) { return { value: stage, label: stage }; }),
        prepare: prepare,
        preview: preview,
        renderRow: function (row, item, data) {
            const customer = getRecord(data.customers, item.customerId);
            [item.id, customer ? customer.name : "Unknown", item.team, item.quantity,
                money(orderTotal(item)), money(remainingBalance(data, item)), item.due,
                item.stage].forEach(function (value) { cell(row, value); });
            if (viewSelect.value === "deleted") {
                const expiry = document.createElement("small");
                expiry.textContent = "Deletes in " + daysUntilDeletion(item) + " days";
                row.cells[0].appendChild(document.createElement("br"));
                row.cells[0].appendChild(expiry);
            }
        },
        detail: function (item, data) {
            const customer = getRecord(data.customers, item.customerId);
            const product = getRecord(data.products, item.productId);
            return ["Order: " + item.id, "Customer: " + (customer ? customer.name + " — " + customer.phone : "Unknown"), "Team: " + item.team, "Product: " + (product ? product.name : "Unknown"), "Design: " + item.design, "Sizes: " + item.sizes, "Quantity: " + item.quantity, "Unit price: " + money(item.price), "Unit production cost: " + money(item.cost), "Total sales: " + money(orderTotal(item)), "Total production cost: " + money(orderCost(item)), "Estimated profit: " + money(orderTotal(item) - orderCost(item)), "Paid: " + money(paymentsForOrder(data, item.id)), "Balance: " + money(remainingBalance(data, item)), "Payment status: " + paymentStatus(data, item), "Production: " + item.stage, "Order date: " + item.date, "Due: " + item.due, "Notes: " + item.notes];
        },
        save: function (data, values, id) {
            numericFields(values, ["quantity", "price", "cost"]);
            if (!getRecord(data.customers, values.customerId) || !getRecord(data.products, values.productId)) return "Select a valid customer and product.";
            if (invalidNumber(values.quantity, false) || !Number.isInteger(values.quantity) || invalidNumber(values.price, true) || invalidNumber(values.cost, true)) return "Quantity must be a positive whole number and prices cannot be negative.";
            if (!values.date || !values.due || values.due < values.date) return "Enter valid dates; due date must not precede order date.";
            if (id && values.quantity * values.price < paymentsForOrder(data, id)) return "Order total cannot be less than payments already recorded.";
            values.id = id || nextId(data.orders, "ORD");
            if (id) Object.assign(getRecord(data.orders, id), values);
            else {
                values.stage = data.settings.defaultStage || "Pending";
                data.orders.push(values);
            }
            return "";
        },

    });
        sortSelect.addEventListener("change", function () {
        refreshOrders();
    });
    viewSelect.addEventListener("change", function () {
        const isActive = viewSelect.value === "active";
        document.getElementById("add-button").hidden = !isActive;
        archiveHelp.textContent = viewSelect.value === "deleted" ?
            "Deleted orders are recoverable for 30 days. Cleanup happens when the app opens." :
            viewSelect.value === "archived" ?
            "Archived orders remain available until you restore or delete them." :
            "Archive completed orders or move unwanted orders to the 30-day Recycle Bin.";
        refreshOrders();
    });
});
