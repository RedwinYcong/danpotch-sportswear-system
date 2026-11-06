/* Shared form plumbing, called by each feature's own JavaScript file. */
function setupCrud(config) {
    const search = document.getElementById("search");
    const filter = document.getElementById("filter");
    const dialog = document.getElementById("editor");
    const detail = document.getElementById("detail-dialog");
    const form = document.getElementById("record-form");
    let editingId = "";

    function refresh() {
        const data = loadData();
        const tbody = document.getElementById("records");
        tbody.replaceChildren();
        const records = config.getRows(data);
        const query = search.value.toLowerCase().trim();
        const matching = records.filter(function (record) {
            return config.searchText(record, data).toLowerCase().includes(query) &&
                (!filter.value || config.filterValue(record, data) === filter.value);
        });
        matching.forEach(function (record) {
            const row = document.createElement("tr");
            config.renderRow(row, record, data);
            const actions = document.createElement("td");
            actionButton(actions, "View", function () {
                const container = document.getElementById("detail-content");
                container.replaceChildren();
                config.detail(record, data).forEach(function (line) {
                    const paragraph = document.createElement("p");
                    paragraph.textContent = line;
                    container.appendChild(paragraph);
                });
                detail.showModal();
            });
            if (!config.allowEdit || config.allowEdit(record)) {
                actionButton(actions, "Edit", function () {
                    openEditor(record);
                });
            }
            if (config.extraActions) {
                config.extraActions(actions, record, data, refresh);
            }
            if (config.remove) {
                actionButton(actions, "Delete", function () {
                    if (!confirm("Delete " + record.id + "? This cannot be undone.")) return;
                    const latest = loadData();
                    const error = config.remove(latest, record);
                    if (error) {
                        notify(error);
                        return;
                    }
                    saveData(latest);
                    notify("Record deleted.");
                    refresh();
                });
            }
            row.appendChild(actions);
            tbody.appendChild(row);
        });
        document.getElementById("empty-state").hidden = matching.length > 0;
    }

    function openEditor(record) {
        editingId = record ? record.id : "";
        form.reset();
        document.getElementById("form-error").textContent = "";
        document.getElementById("dialog-title").textContent = record ? "Edit Record" : "Add Record";
        config.prepare(form, loadData(), record);
        if (record) {
            Object.keys(record).forEach(function (key) {
                if (form.elements[key]) form.elements[key].value = record[key];
            });
        }
        if (config.preview) config.preview(form);
        dialog.showModal();
    }

    form.addEventListener("input", function () {
        if (config.preview) config.preview(form);
    });
    form.addEventListener("change", function () {
        if (config.preview) config.preview(form);
    });
    form.addEventListener("submit", function (event) {
        event.preventDefault();
        const values = Object.fromEntries(new FormData(form).entries());
        const data = loadData();
        const error = config.save(data, values, editingId);
        if (error) {
            document.getElementById("form-error").textContent = error;
            return;
        }
        saveData(data);
        dialog.close();
        notify("Record saved successfully.");
        refresh();
    });

    search.addEventListener("input", refresh);
    filter.addEventListener("change", refresh);
    document.getElementById("add-button").addEventListener("click", function () {
        openEditor(null);
    });
    document.getElementById("close-dialog").addEventListener("click", function () {
        dialog.close();
    });
    document.getElementById("cancel-dialog").addEventListener("click", function () {
        dialog.close();
    });
    document.getElementById("close-detail").addEventListener("click", function () {
        detail.close();
    });
    if (config.filters) setSelect(filter, [{ value: "", label: "All records" }].concat(config.filters));
    refresh();
    return refresh;
}

function numericFields(values, keys) {
    keys.forEach(function (key) {
        values[key] = Number(values[key]);
    });
}

function invalidNumber(value, allowZero) {
    return !Number.isFinite(value) || (allowZero ? value < 0 : value <= 0);
}
