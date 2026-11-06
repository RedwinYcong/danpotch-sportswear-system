document.addEventListener("DOMContentLoaded", function () {
    setupCrud({
        getRows: function (data) { return data.inventory; },
        searchText: function (item) { return item.name + " " + item.category + " " + item.supplier; },
        filterValue: function (item) { return Number(item.quantity) <= Number(item.minimum) ? "low" : "ok"; },
       filters: [{ value: "low", label: "Low Stock" }, { value: "ok", label: "In Stock" }],
        prepare: function () {},
        renderRow: function (row, item) {
            [item.id, item.name, item.quantity + " " + item.unit, item.minimum + " " + item.unit, money(item.quantity * item.cost), item.quantity <= item.minimum ? "Low Stock" : "In Stock"].forEach(function (value) { cell(row, value); });
        },
        detail: function (item, data) {
            const history = data.movements.filter(function (movement) { return movement.materialId === item.id; });
            return ["Material: " + item.name, "Supplier: " + item.supplier, "Available: " + item.quantity + " " + item.unit, "Cost per unit: " + money(item.cost), "Minimum: " + item.minimum, "Stock movement history:", ...(history.map(function (movement) { return movement.date + " — " + movement.type + " " + movement.amount; }))];
        },
        save: function (data, values, id) {
            numericFields(values, ["quantity", "cost", "minimum"]);
            if (!values.name.trim() || !values.unit.trim()) return "Material name and unit are required.";
            if ([values.quantity, values.cost, values.minimum].some(function (value) { return invalidNumber(value, true); })) return "Stock and costs cannot be negative.";
            values.id = id || nextId(data.inventory, "MAT");
            if (id) {
                const existing = getRecord(data.inventory, id);
                if (existing.quantity !== values.quantity) data.movements.push({ materialId: id, date: new Date().toISOString().slice(0, 10), type: "Adjustment", amount: values.quantity - existing.quantity });
                Object.assign(existing, values);
            } else data.inventory.push(values);
            return "";
        },
        remove: function (data, item) {
            data.inventory = data.inventory.filter(function (record) { return record.id !== item.id; });
            return "";
        }
    });
    
    // Stock In / Out management
    const heading = document.querySelector(".toolbar");

    const stockButton = document.createElement("button");
    stockButton.type = "button";
    stockButton.textContent = "Record Stock In / Out";

    heading.appendChild(stockButton);

    // Create stock movement dialog
    const stockDialog = document.createElement("dialog");
    stockDialog.id = "stock-movement-dialog";

    stockDialog.innerHTML = `
        <form id="stock-movement-form">
            <div class="dialog-heading">
                <h2>Record Stock Movement</h2>
                <button type="button" id="close-stock-dialog">
                    Close
                </button>
            </div>

            <div class="form-grid">
                <label>
                    Material
                    <select id="stock-material" required></select>
                </label>

                <label>
                    Movement Type
                    <select id="stock-type" required>
                        <option value="in">Stock In</option>
                        <option value="out">Stock Out</option>
                    </select>
                </label>

                <label>
                    Quantity
                    <input
                        id="stock-quantity"
                        type="number"
                        min="0.001"
                        step="any"
                        required
                    >
                </label>

                <label>
                    Reason / Notes
                    <input
                        id="stock-reason"
                        type="text"
                        placeholder="e.g. Purchased fabric"
                    >
                </label>
            </div>

            <p id="stock-error" class="error" role="alert"></p>

            <div class="dialog-actions">
                <button type="button" id="cancel-stock">
                    Cancel
                </button>

                <button type="submit" class="primary">
                    Save Stock Movement
                </button>
            </div>
        </form>
    `;

    document.body.appendChild(stockDialog);

    const stockForm = document.getElementById("stock-movement-form");
    const materialSelect = document.getElementById("stock-material");
    const stockType = document.getElementById("stock-type");
    const stockQuantity = document.getElementById("stock-quantity");
    const stockReason = document.getElementById("stock-reason");
    const stockError = document.getElementById("stock-error");

    // Open the form
    stockButton.addEventListener("click", function () {

        const data = loadData();

        materialSelect.replaceChildren();

        data.inventory.forEach(function (item) {
            const option = document.createElement("option");

            option.value = item.id;
            option.textContent =
                item.id + " — " + item.name +
                " (Available: " + item.quantity + " " + item.unit + ")";

            materialSelect.appendChild(option);
        });

        if (!data.inventory.length) {
            alert("Please add an inventory material first.");
            return;
        }

        stockForm.reset();
        stockError.textContent = "";

        stockDialog.showModal();
    });

    // Close buttons
    document.getElementById("close-stock-dialog")
        .addEventListener("click", function () {
            stockDialog.close();
        });

    document.getElementById("cancel-stock")
        .addEventListener("click", function () {
            stockDialog.close();
        });

    // Save stock movement
    stockForm.addEventListener("submit", function (event) {

        event.preventDefault();

        stockError.textContent = "";

        const data = loadData();

        const item = getRecord(
            data.inventory,
            materialSelect.value
        );

        if (!item) {
            stockError.textContent = "Material not found.";
            return;
        }

        const quantity = Number(stockQuantity.value);

        if (!Number.isFinite(quantity) || quantity <= 0) {
            stockError.textContent =
                "Please enter a valid quantity greater than zero.";
            return;
        }

        const movementType = stockType.value;

        const amount = movementType === "in"
            ? quantity
            : -quantity;

        const currentQuantity = Number(item.quantity);

        if (currentQuantity + amount < 0) {
            stockError.textContent =
                "Insufficient stock. Available: " +
                currentQuantity + " " + item.unit;
            return;
        }

        item.quantity = currentQuantity + amount;

        if (!Array.isArray(data.movements)) {
            data.movements = [];
        }

        data.movements.push({
            materialId: item.id,
            date: new Date().toISOString().slice(0, 10),
            type: movementType === "in" ? "Stock In" : "Stock Out",
            amount: amount,
            reason: stockReason.value.trim()
        });

        saveData(data);

        stockDialog.close();

        location.reload();
    });
});
