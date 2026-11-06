/* Small shared UI helpers; feature logic belongs in each module. */
function notify(message) {
    const element = document.getElementById("notification");
    if (!element) return;
    element.textContent = message;
    element.hidden = false;
}

function cell(row, value) {
    const td = document.createElement("td");
    td.textContent = String(value === undefined || value === null ? "" : value);
    row.appendChild(td);
    return td;
}

function actionButton(parent, label, callback) {
    const button = document.createElement("button");
    button.type = "button";
    button.textContent = label;
    button.addEventListener("click", callback);
    parent.appendChild(button);
}

function setSelect(select, options, selected) {
    select.replaceChildren();
    options.forEach(function (option) {
        const element = document.createElement("option");
        element.value = option.value;
        element.textContent = option.label;
        select.appendChild(element);
    });
    if (selected !== undefined) select.value = selected;
}

function downloadText(filename, text, mime) {
    const file = new Blob([text], { type: mime });
    const url = URL.createObjectURL(file);
    const link = document.createElement("a");
    link.href = url;
    link.download = filename;
    link.click();
    URL.revokeObjectURL(url);
}

document.addEventListener("DOMContentLoaded", function () {
    const toggle = document.getElementById("menu-toggle");
    const sidebar = document.getElementById("sidebar");
    if (toggle && sidebar) {
        toggle.addEventListener("click", function () {
            sidebar.classList.toggle("open");
        });
    }
});
