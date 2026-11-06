
/*
 * JERSEY DESIGNS — ORDER-BASED LINEUP MANAGEMENT
 *
 * One row per order.
 * Bulk player entry.
 * Individual jersey editing and deletion.
 * Order-level verification.
 *
 * Uses the existing jersey-management-v2 database.
 */

document.addEventListener("DOMContentLoaded", function () {

    const table = document.getElementById("records");
    const dialog = document.getElementById("editor");
    const search = document.getElementById("search");
    const addButton = document.getElementById("add-button");
    const emptyState = document.getElementById("empty-state");

    let selectedOrderId = null;

    const originalData = loadData();

    // Ensure the main database supports jersey designs.
    if (!Array.isArray(originalData.designs)) {
        originalData.designs = [];
    }

    // Preserve designs from the previous version.
    const oldDesigns = JSON.parse(
        localStorage.getItem("jersey-v4-designs") || "[]"
    );

    oldDesigns.forEach(function (design) {
        const exists = originalData.designs.some(function (item) {
            return item.id === design.id;
        });

        if (!exists) {
            originalData.designs.push(design);
        }
    });

    saveData(originalData);

    // Hide the original single-player form.
    // We will create a new order-based editor.
    const originalForm = document.getElementById("record-form");

    if (originalForm) {
        originalForm.remove();
    }

    // Replace the old table headings.
    const headings = document.querySelector("table thead tr");

    headings.replaceChildren();

    [
        "Order ID",
        "Team",
        "Order Quantity",
        "Lineup Entries",
        "Verification",
        "Actions"
    ].forEach(function (heading) {
        const th = document.createElement("th");
        th.textContent = heading;
        headings.appendChild(th);
    });

    addButton.textContent = "Manage Lineup";

    // Create the new editor.
    const editor = document.createElement("div");

    editor.innerHTML = `
        <div class="dialog-heading">
            <h2 id="lineup-title">Manage Jersey Lineup</h2>
            <button type="button" id="lineup-close">
                Close
            </button>
        </div>

        <div style="margin: 16px 0;">
            <label for="lineup-order">
                Select Order
            </label>

            <select id="lineup-order"
                    style="width: 100%; padding: 10px;">
            </select>
        </div>

        <div id="lineup-summary"
             style="margin: 16px 0;">
        </div>

        <h3>Bulk Player Entry</h3>

        <p>
            Enter one jersey per line using:
            Player Name, Jersey Number, Size
        </p>

        <textarea
            id="bulk-players"
            rows="7"
            placeholder="Juan Dela Cruz, 10, M&#10;Mark Santos, 7, L&#10;Carlo Reyes, 23, M"
            style="width: 100%; padding: 12px;">
        </textarea>

        <p id="bulk-error"
           class="error"
           role="alert">
        </p>

        <button type="button"
                class="primary"
                id="bulk-save">
            Add All Players
        </button>

        <hr style="margin: 24px 0;">

        <h3>Order Lineup</h3>

        <div class="table-wrap">
            <table>
                <thead>
                    <tr>
                        <th>Player Name</th>
                        <th>Number</th>
                        <th>Size</th>
                        <th>Status</th>
                        <th>Actions</th>
                    </tr>
                </thead>

                <tbody id="lineup-records"></tbody>
            </table>
        </div>

        <p id="lineup-empty" class="empty">
            No players added yet.
        </p>

        <div style="margin-top: 24px;">
            <h3>Pre-Print Verification</h3>

            <p>
                Review all player names, numbers, sizes,
                and jersey design details before approving.
            </p>

            <label style="display: block; margin: 12px 0;">
                <input type="checkbox" id="verify-name">
                All player names are correct
            </label>

            <label style="display: block; margin: 12px 0;">
                <input type="checkbox" id="verify-number">
                All jersey numbers are correct
            </label>

            <label style="display: block; margin: 12px 0;">
                <input type="checkbox" id="verify-size">
                All jersey sizes are correct
            </label>

            <label style="display: block; margin: 12px 0;">
                <input type="checkbox" id="verify-design">
                Jersey design and colors are approved
            </label>

            <p id="verification-error"
               class="error"
               role="alert">
            </p>

            <button type="button"
                    class="primary"
                    id="verify-all">
                Verify All for Printing
            </button>
        </div>
    `;

    dialog.appendChild(editor);

    const orderSelect = document.getElementById("lineup-order");
    const lineupRecords = document.getElementById("lineup-records");

    const validSizes = [
        "XS", "S", "M", "L", "XL", "2XL", "3XL"
    ];

    function createCell(row, value) {
        const td = document.createElement("td");
        td.textContent = String(value ?? "");
        row.appendChild(td);
        return td;
    }

    function createButton(label, callback) {
        const button = document.createElement("button");
        button.type = "button";
        button.textContent = label;
        button.addEventListener("click", callback);
        return button;
    }

    function getOrderDesigns(data, orderId) {
        return data.designs.filter(function (design) {
            return design.orderId === orderId;
        });
    }

    function isApproved(design) {
        return design.approval === "Approved for Printing" &&
            design.nameChecked === true &&
            design.numberChecked === true &&
            design.sizeChecked === true &&
            design.designChecked === true;
    }

    function resetApproval(design) {
        design.approval = "Pending";
        design.nameChecked = false;
        design.numberChecked = false;
        design.sizeChecked = false;
        design.designChecked = false;
    }

    function renderOrders() {

        const data = loadData();

        table.replaceChildren();

        const query = search.value.trim().toLowerCase();

        const orders = data.orders.filter(function (order) {
            return (
                order.id + " " + order.team
            ).toLowerCase().includes(query);
        });

        emptyState.hidden = orders.length > 0;

        orders.forEach(function (order) {

            const designs = getOrderDesigns(data, order.id);

            const approved = designs.filter(isApproved).length;

            const quantity = Number(order.quantity);

            const complete =
                designs.length === quantity &&
                approved === quantity &&
                quantity > 0;

            const row = document.createElement("tr");

            createCell(row, order.id);
            createCell(row, order.team);
            createCell(row, quantity);
            createCell(row, designs.length + " / " + quantity);

            createCell(
                row,
                complete
                    ? "Approved for Printing"
                    : approved + " / " + quantity + " Verified"
            );

            const actions = document.createElement("td");

            const manageButton = createButton(
                "Manage Lineup",
                function () {
                    openLineup(order.id);
                }
            );

            actions.appendChild(manageButton);
            row.appendChild(actions);

            table.appendChild(row);
        });
    }

    function populateOrders() {

        const data = loadData();

        orderSelect.replaceChildren();

        data.orders.forEach(function (order) {

            const option = document.createElement("option");

            option.value = order.id;
            option.textContent =
                order.id + " — " + order.team;

            orderSelect.appendChild(option);
        });
    }

    function openLineup(orderId) {

        populateOrders();

        if (!orderSelect.options.length) {
            alert("Please create an order first.");
            return;
        }

        selectedOrderId = orderId || orderSelect.options[0].value;

        orderSelect.value = selectedOrderId;

        document.getElementById("bulk-players").value = "";
        document.getElementById("bulk-error").textContent = "";

        renderLineup();

        if (!dialog.open) {
            dialog.showModal();
        }
    }

    function renderLineup() {

        const data = loadData();

        const order = data.orders.find(function (item) {
            return item.id === selectedOrderId;
        });

        if (!order) {
            alert("Order not found.");
            dialog.close();
            return;
        }

        const designs = getOrderDesigns(data, selectedOrderId);

        const approved = designs.filter(isApproved).length;

        document.getElementById("lineup-title").textContent =
            order.id + " — " + order.team;

        document.getElementById("lineup-summary").textContent =
            "Order Quantity: " + order.quantity +
            " | Jersey Entries: " + designs.length +
            " | Approved: " + approved;

        lineupRecords.replaceChildren();

        document.getElementById("lineup-empty").hidden =
            designs.length > 0;

        designs.forEach(function (design) {

            const row = document.createElement("tr");

            createCell(row, design.playerName);
            createCell(row, design.number);
            createCell(row, design.size);

            createCell(
                row,
                isApproved(design) ? "Approved" : "Pending"
            );

            const actions = document.createElement("td");

            actions.appendChild(
                createButton("Edit", function () {
                    editPlayer(design.id);
                })
            );

            actions.appendChild(
                createButton("Delete", function () {
                    deletePlayer(design.id);
                })
            );

            row.appendChild(actions);
            lineupRecords.appendChild(row);
        });

        // Reflect current approval in the checklist.
        const allApproved =
            designs.length === Number(order.quantity) &&
            designs.length > 0 &&
            designs.every(isApproved);

        [
            "verify-name",
            "verify-number",
            "verify-size",
            "verify-design"
        ].forEach(function (id) {
            document.getElementById(id).checked = allApproved;
        });

        document.getElementById("verification-error").textContent = "";

        renderOrders();
    }

    function addBulkPlayers() {

        const data = loadData();

        const order = data.orders.find(function (item) {
            return item.id === selectedOrderId;
        });

        if (!order) return;

        const input = document.getElementById("bulk-players");
        const errorBox = document.getElementById("bulk-error");

        errorBox.textContent = "";

        const lines = input.value.split(/\r?\n/)
            .map(function (line) {
                return line.trim();
            })
            .filter(Boolean);

        if (!lines.length) {
            errorBox.textContent = "Please enter at least one jersey.";
            return;
        }

        const newPlayers = [];

        for (let i = 0; i < lines.length; i++) {

            const fields = lines[i].split(",").map(function (field) {
                return field.trim();
            });

            if (fields.length !== 3) {
                errorBox.textContent =
                    "Line " + (i + 1) +
                    ": Use Player Name, Number, Size.";
                return;
            }

            const name = fields[0];
            const number = fields[1];
            const size = fields[2].toUpperCase();

            if (!name || !number || !validSizes.includes(size)) {
                errorBox.textContent =
                    "Line " + (i + 1) +
                    ": Check the player name, number, and size.";
                return;
            }

            if (name.length > 60 || number.length > 4) {
                errorBox.textContent =
                    "Line " + (i + 1) +
                    ": Name or jersey number is too long.";
                return;
            }

            const design = {
                id: "DES-" + Date.now() + "-" + i +
                    "-" + Math.random().toString(36).slice(2, 8),
                orderId: selectedOrderId,
                playerName: name,
                number: number,
                size: size
            };

            resetApproval(design);

            newPlayers.push(design);
        }

        const current = getOrderDesigns(data, selectedOrderId);

        if (
            current.length + newPlayers.length >
            Number(order.quantity)
        ) {
            errorBox.textContent =
                "This order requires only " + order.quantity +
                " jerseys. You currently have " + current.length +
                " and are trying to add " + newPlayers.length + ".";
            return;
        }

        // New lineup entries invalidate previous approval.
        current.forEach(resetApproval);

        data.designs.push(...newPlayers);

        saveData(data);

        input.value = "";

        renderLineup();

        alert(newPlayers.length + " jersey entries added successfully.");
    }

   

function editPlayer(designId) {

    const data = loadData();

    const design = data.designs.find(function (item) {
        return item.id === designId &&
            item.orderId === selectedOrderId;
    });

    if (!design) {
        alert("Jersey record not found.");
        return;
    }

    // Remove an existing edit form if one is open.
    const oldForm = document.getElementById("player-edit-form");

    if (oldForm) {
        oldForm.remove();
    }

    // Create an edit form inside Manage Lineup.
    const editForm = document.createElement("form");
    editForm.id = "player-edit-form";

    editForm.style.padding = "20px";
    editForm.style.margin = "20px 0";
    editForm.style.border = "1px solid #d1d5db";
    editForm.style.borderRadius = "10px";

    const title = document.createElement("h3");
    title.textContent = "Edit Jersey Player";
    editForm.appendChild(title);

    function addField(labelText, value, maxLength) {

        const label = document.createElement("label");
        label.textContent = labelText;
        label.style.display = "block";
        label.style.marginTop = "12px";

        const input = document.createElement("input");
        input.type = "text";
        input.value = value || "";
        input.required = true;
        input.maxLength = maxLength;

        input.style.display = "block";
        input.style.width = "100%";
        input.style.padding = "10px";
        input.style.marginTop = "6px";

        label.appendChild(input);
        editForm.appendChild(label);

        return input;
    }

    const nameInput = addField(
        "Player Name",
        design.playerName,
        60
    );

    const numberInput = addField(
        "Jersey Number",
        design.number,
        4
    );

    const sizeLabel = document.createElement("label");
    sizeLabel.textContent = "Jersey Size";
    sizeLabel.style.display = "block";
    sizeLabel.style.marginTop = "12px";

    const sizeInput = document.createElement("select");
    sizeInput.required = true;

    validSizes.forEach(function (size) {
        const option = document.createElement("option");
        option.value = size;
        option.textContent = size;
        sizeInput.appendChild(option);
    });

    sizeInput.value = design.size;
    sizeInput.style.display = "block";
    sizeInput.style.width = "100%";
    sizeInput.style.padding = "10px";
    sizeInput.style.marginTop = "6px";

    sizeLabel.appendChild(sizeInput);
    editForm.appendChild(sizeLabel);

    const errorMessage = document.createElement("p");
    errorMessage.className = "error";
    editForm.appendChild(errorMessage);

    const saveButton = document.createElement("button");
    saveButton.type = "submit";
    saveButton.className = "primary";
    saveButton.textContent = "Save Changes";
    saveButton.style.marginTop = "16px";

    const cancelButton = document.createElement("button");
    cancelButton.type = "button";
    cancelButton.textContent = "Cancel";
    cancelButton.style.marginLeft = "10px";

    cancelButton.addEventListener("click", function () {
        editForm.remove();
    });

    editForm.appendChild(saveButton);
    editForm.appendChild(cancelButton);

    // Save the edited player.
    editForm.addEventListener("submit", function (event) {

        event.preventDefault();

        const newName = nameInput.value.trim();
        const newNumber = numberInput.value.trim();
        const newSize = sizeInput.value;

        if (!newName || !newNumber || !validSizes.includes(newSize)) {
            errorMessage.textContent =
                "Please enter a valid player name, number, and size.";
            return;
        }

        const changed =
            design.playerName !== newName ||
            design.number !== newNumber ||
            design.size !== newSize;

        if (!changed) {
            editForm.remove();
            return;
        }

        // Ask for confirmation inside the form, not a browser popup.
        if (isApproved(design) &&
            !editForm.dataset.confirmed) {

            errorMessage.textContent =
                "This jersey is approved. Saving changes will reset " +
                "the entire order's verification to Pending. " +
                "Click Save Changes again to confirm.";

            editForm.dataset.confirmed = "true";
            return;
        }

        design.playerName = newName;
        design.number = newNumber;
        design.size = newSize;

        // Any lineup change requires verification again.
        getOrderDesigns(data, selectedOrderId).forEach(function (item) {
            resetApproval(item);
        });

        saveData(data);

        editForm.remove();
        renderLineup();
    });

    // Place the form above the player lineup table.
    const lineupTable = lineupRecords.closest(".table-wrap");

    lineupTable.parentNode.insertBefore(
        editForm,
        lineupTable
    );

    editForm.scrollIntoView({
        behavior: "smooth",
        block: "nearest"
    });

    nameInput.focus();
}



    function deletePlayer(designId) {

        if (!confirm("Delete this jersey entry?")) return;

        const data = loadData();

        data.designs = data.designs.filter(function (design) {
            return design.id !== designId ||
                design.orderId !== selectedOrderId;
        });

        // Deleting a jersey invalidates previous approval.
        getOrderDesigns(data, selectedOrderId)
            .forEach(resetApproval);

        saveData(data);

        renderLineup();
    }

    function verifyAll() {

        const data = loadData();

        const order = data.orders.find(function (item) {
            return item.id === selectedOrderId;
        });

        if (!order) return;

        const designs = getOrderDesigns(data, selectedOrderId);

        const errorBox =
            document.getElementById("verification-error");

        errorBox.textContent = "";

        if (designs.length !== Number(order.quantity)) {
            errorBox.textContent =
                "Verification blocked. Order requires " +
                order.quantity + " jerseys, but only " +
                designs.length + " entries exist.";
            return;
        }

        const checks = [
            "verify-name",
            "verify-number",
            "verify-size",
            "verify-design"
        ];

        const allChecked = checks.every(function (id) {
            return document.getElementById(id).checked;
        });

        if (!allChecked) {
            errorBox.textContent =
                "Please complete all four verification checks.";
            return;
        }

        if (!confirm(
            "Confirm all " + designs.length +
            " jersey entries are correct and approved for printing?"
        )) {
            return;
        }

        designs.forEach(function (design) {
            design.nameChecked = true;
            design.numberChecked = true;
            design.sizeChecked = true;
            design.designChecked = true;
            design.approval = "Approved for Printing";
        });

        saveData(data);

        renderLineup();

        alert("All jersey designs approved for printing.");
    }

    // Events
    addButton.addEventListener("click", function () {
        openLineup(null);
    });

    document.getElementById("lineup-close")
        .addEventListener("click", function () {
            dialog.close();
        });

    orderSelect.addEventListener("change", function () {
        selectedOrderId = orderSelect.value;
        document.getElementById("bulk-players").value = "";
        document.getElementById("bulk-error").textContent = "";
        renderLineup();
    });

    document.getElementById("bulk-save")
        .addEventListener("click", addBulkPlayers);

    document.getElementById("verify-all")
        .addEventListener("click", verifyAll);

    search.addEventListener("input", renderOrders);

    renderOrders();
});
