
/*
 * Jersey Management System V4
 * Production Improvements
 *
 * Features:
 * 1. Pre-print verification
 * 2. Production queue
 * 3. Defect and rework tracking
 * 4. Material requirement checking
 *
 * Frontend demo only - uses localStorage.
 */

document.addEventListener("DOMContentLoaded", function () {
    const page = document.body.dataset.page;

    if (page !== "designs" && page !== "production") {
        return;
    }

    const main = document.querySelector(".main-content");
    if (!main) return;

    const panel = document.createElement("section");
    panel.className = "panel";
    panel.style.marginTop = "24px";
    panel.style.padding = "24px";

    main.appendChild(panel);

   function getDesigns() {
    const data = loadData();
    return data.designs || [];
}

    function saveDesigns(designs) {
    const data = loadData();
    data.designs = designs;
    saveData(data);
}

    function getDefects() {
        return JSON.parse(
            localStorage.getItem("jersey-v4-defects") || "[]"
        );
    }

    function saveDefects(defects) {
        localStorage.setItem(
            "jersey-v4-defects",
            JSON.stringify(defects)
        );
    }

    function addButton(parent, label, action) {
        const button = document.createElement("button");
        button.type = "button";
        button.textContent = label;
        button.style.margin = "6px";
        button.addEventListener("click", action);
        parent.appendChild(button);
        return button;
    }

    function addText(parent, text, tag = "p") {
        const element = document.createElement(tag);
        element.textContent = text;
        parent.appendChild(element);
        return element;
    }

    function addDivider(parent) {
        parent.appendChild(document.createElement("hr"));
    }

    // ----------------------------------------
    // FEATURE 1: PRE-PRINT VERIFICATION
    // ----------------------------------------

    function showDesignVerification() {
        panel.replaceChildren();

        addText(panel, "Pre-Print Verification", "h2");

        addText(
            panel,
            "Verify the player name, number, size, " +
            "and design before approving printing."
        );

        const designs = getDesigns();

        if (!designs.length) {
            addText(
                panel,
                "No jersey designs yet. Add a record above first."
            );
            return;
        }

        designs.forEach(function (design) {
            const container = document.createElement("div");
            container.style.padding = "12px 0";

            addText(
                container,
                design.orderId + " — " +
                design.playerName + " #" + design.number,
                "h3"
            );

            addText(
                container,
                "Size: " + design.size +
                " | Approval: " + design.approval
            );

            const checks = [
                ["nameChecked", "Player name spelling verified"],
                ["numberChecked", "Jersey number verified"],
                ["sizeChecked", "Jersey size verified"],
                ["designChecked", "Design and colors approved"]
            ];

            const inputs = [];

            checks.forEach(function (entry) {
                const label = document.createElement("label");
                label.style.display = "block";
                label.style.margin = "8px 0";

                const checkbox = document.createElement("input");
                checkbox.type = "checkbox";
                checkbox.checked = design[entry[0]] === true;
                checkbox.style.marginRight = "8px";

                label.appendChild(checkbox);
                label.appendChild(
                    document.createTextNode(entry[1])
                );

                container.appendChild(label);
                inputs.push([entry[0], checkbox]);
            });

            addButton(
                container,
                "Save Verification",
                function () {
                    inputs.forEach(function (entry) {
                        design[entry[0]] = entry[1].checked;
                    });

                    const allChecked = inputs.every(function (entry) {
                        return entry[1].checked;
                    });

                    design.approval = allChecked
                        ? "Approved for Printing"
                        : "Pending";

                    saveDesigns(designs);

                    alert(
                        allChecked
                            ? "Design approved for printing."
                            : "Verification saved. Approval is pending."
                    );

                    showDesignVerification();
                }
            );

            panel.appendChild(container);
            addDivider(panel);
        });
    }

    // ----------------------------------------
    // FEATURE 2: PRODUCTION QUEUE
    // ----------------------------------------

    function showProductionQueue() {
        panel.replaceChildren();

        addText(panel, "Production Queue", "h2");
        addText(
            panel,
            "Orders are automatically arranged by deadline."
        );

        const data = loadData();

        const orders = data.orders
            .filter(function (order) {
                return order.stage !== "Completed";
            })
            .sort(function (a, b) {
                return a.due.localeCompare(b.due);
            });

        if (!orders.length) {
            addText(panel, "No pending production orders.");
            return;
        }

        const today = new Date().toISOString().slice(0, 10);

        orders.forEach(function (order, index) {
            const container = document.createElement("div");
            container.style.padding = "12px 0";

            addText(
                container,
                (index + 1) + ". " +
                order.id + " — " + order.team,
                "h3"
            );

            addText(
                container,
                "Quantity: " + order.quantity +
                " | Stage: " + order.stage
            );

            addText(container, "Deadline: " + order.due);

            if (order.due < today) {
                const warning = addText(
                    container,
                    "OVERDUE — requires attention"
                );
                warning.style.color = "#b42318";
                warning.style.fontWeight = "bold";
            }

            addButton(
                container,
                "Check Materials",
                function () {
                    checkMaterials(order);
                }
            );

            panel.appendChild(container);
            addDivider(panel);
        });

        addButton(
            panel,
            "View Defects and Rework",
            showDefects
        );
    }

    // ----------------------------------------
    // FEATURE 3: DEFECT / REWORK TRACKING
    // ----------------------------------------

    function showDefects() {
        panel.replaceChildren();

        addText(panel, "Defect and Rework Tracking", "h2");

        addButton(
            panel,
            "Back to Production Queue",
            showProductionQueue
        );

        addButton(panel, "Report Defect", function () {
            const data = loadData();

            const orderId = prompt("Enter Order ID:");
            if (orderId === null) return;

            const order = data.orders.find(function (item) {
                return item.id === orderId.trim();
            });

            if (!order) {
                alert("Order not found.");
                return;
            }

            const reason = prompt("Describe the defect:");
            if (reason === null || !reason.trim()) return;

            const quantityText = prompt(
                "Number of defective jerseys:"
            );

            if (quantityText === null) return;

            const quantity = Number(quantityText);

            if (
                !Number.isInteger(quantity) ||
                quantity < 1 ||
                quantity > Number(order.quantity)
            ) {
                alert("Enter a valid defective quantity.");
                return;
            }

            const costText = prompt(
                "Estimated rework cost in PHP:",
                "0"
            );

            if (costText === null) return;

            const cost = Number(costText);

            if (!Number.isFinite(cost) || cost < 0) {
                alert("Invalid rework cost.");
                return;
            }

            const defects = getDefects();

            defects.push({
                id: "DEF-" + Date.now(),
                orderId: order.id,
                reason: reason.trim(),
                quantity: quantity,
                cost: cost,
                status: "Pending Rework",
                date: new Date().toISOString().slice(0, 10)
            });

            saveDefects(defects);
            showDefects();
        });

        const defects = getDefects();

        if (!defects.length) {
            addText(panel, "No reported defects.");
            return;
        }

        defects.forEach(function (defect) {
            const container = document.createElement("div");
            container.style.padding = "12px 0";

            addText(
                container,
                defect.orderId + " — " + defect.reason,
                "h3"
            );

            addText(
                container,
                "Quantity: " + defect.quantity +
                " | Rework Cost: " + money(defect.cost)
            );

            addText(container, "Status: " + defect.status);

            if (defect.status !== "Resolved") {
                addButton(
                    container,
                    "Mark as Resolved",
                    function () {
                        if (!confirm("Confirm rework is completed?")) {
                            return;
                        }

                        defect.status = "Resolved";
                        saveDefects(defects);
                        showDefects();
                    }
                );
            }

            panel.appendChild(container);
            addDivider(panel);
        });
    }

    // ----------------------------------------
    // FEATURE 4: MATERIAL REQUIREMENTS
    // ----------------------------------------

    function checkMaterials(order) {
        const data = loadData();

        // Example material consumption per jersey.
        // Adjust using actual business measurements.
        const requirements = [
            { id: "MAT-1001", perJersey: 1.5 },
            { id: "MAT-1002", perJersey: 0.02 },
            { id: "MAT-1003", perJersey: 2 },
            { id: "MAT-1004", perJersey: 0.05 }
        ];

        let message = "Material Check: " + order.id + "\n\n";
        let enoughStock = true;

        requirements.forEach(function (requirement) {
            const material = data.inventory.find(function (item) {
                return item.id === requirement.id;
            });

            if (!material) {
                enoughStock = false;
                message += requirement.id +
                    ": Material record missing\n";
                return;
            }

            const needed = Number(
                (order.quantity * requirement.perJersey).toFixed(3)
            );

            const available = Number(material.quantity);
            const shortage = Math.max(0, needed - available);

            message += material.name + "\n";
            message += "Required: " + needed +
                " " + material.unit + "\n";
            message += "Available: " + available +
                " " + material.unit + "\n";

            if (shortage > 0) {
                enoughStock = false;
                message += "SHORTAGE: " + shortage +
                    " " + material.unit + "\n";
            } else {
                message += "Status: Sufficient\n";
            }

            message += "\n";
        });

        message += enoughStock
            ? "All configured materials are sufficient."
            : "Insufficient materials. Review before production.";

        alert(message);
    }

    // ----------------------------------------
    // INITIALIZE
    // ----------------------------------------

    if (page === "designs") {
        showDesignVerification();
    }

    if (page === "production") {
        showProductionQueue();
    }
});
