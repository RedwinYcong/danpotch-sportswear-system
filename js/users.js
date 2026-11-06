/* Shared, beginner-friendly record editor for the new frontend modules. */
document.addEventListener("DOMContentLoaded", function () {
    const moduleName = document.body.dataset.page;
    const storageName = "jersey-v4-" + moduleName;
    const table = document.getElementById("records");
    const dialog = document.getElementById("editor");
    const form = document.getElementById("record-form");
    const search = document.getElementById("search");
    const errorBox = document.getElementById("form-error");
    let records = JSON.parse(localStorage.getItem(storageName) || "[]");

    if (moduleName === "designs") {
        const orderSelect = document.getElementById("entry-order");
        loadData().orders.forEach(function (order) {
            const option = document.createElement("option");
            option.value = order.id;
            option.textContent = order.id + " — " + order.team;
            orderSelect.appendChild(option);
        });
    }

    function save() {
        localStorage.setItem(storageName, JSON.stringify(records));
    }

    function render() {
        table.replaceChildren();
        const query = search.value.toLowerCase();
        const filtered = records.filter(function (record) {
            return Object.values(record).join(" ").toLowerCase().includes(query);
        });
        document.getElementById("empty-state").hidden = filtered.length > 0;
        filtered.forEach(function (record) {
            const row = document.createElement("tr");
            const columns = moduleName === "designs"
                ? [record.orderId, record.playerName, record.number, record.size, record.approval]
                : [record.name, record.username, record.role, record.status];
            columns.forEach(function (value) {
                const column = document.createElement("td");
                column.textContent = value || "";
                row.appendChild(column);
            });
            const actions = document.createElement("td");
            actionButton(actions, "Edit", function () { openEditor(record); });
            actionButton(actions, "Delete", function () {
                if (!confirm("Delete this record?")) return;
                records = records.filter(function (item) { return item.id !== record.id; });
                save();
                render();
            });
            row.appendChild(actions);
            table.appendChild(row);
        });
    }

    function openEditor(record) {
        form.reset();
        errorBox.textContent = "";
        form.elements.id.value = record ? record.id : "";
        if (record) {
            Object.keys(record).forEach(function (key) {
                if (form.elements[key]) form.elements[key].value = record[key];
            });
        }
        document.getElementById("dialog-title").textContent = record ? "Edit Record" : "Add Record";
        dialog.showModal();
    }

    form.addEventListener("submit", function (event) {
        event.preventDefault();
        if (!form.reportValidity()) return;
        const record = Object.fromEntries(new FormData(form).entries());
        if (moduleName === "users") {
            const duplicate = records.some(function (item) {
                return item.username.toLowerCase() === record.username.toLowerCase() && item.id !== record.id;
            });
            if (duplicate) {
                errorBox.textContent = "Username already exists.";
                return;
            }
        }
        if (record.id) {
            const index = records.findIndex(function (item) { return item.id === record.id; });
            if (index < 0) return;
            records[index] = record;
        } else {
            record.id = moduleName.toUpperCase().slice(0, 3) + "-" + Date.now();
            records.push(record);
        }
        save();
        dialog.close();
        render();
    });
    document.getElementById("add-button").addEventListener("click", function () { openEditor(null); });
    document.getElementById("close-dialog").addEventListener("click", function () { dialog.close(); });
    document.getElementById("cancel-dialog").addEventListener("click", function () { dialog.close(); });
    search.addEventListener("input", render);
    render();
});
