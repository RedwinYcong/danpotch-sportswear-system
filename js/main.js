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

/* Responsive sidebar navigation */
document.addEventListener("DOMContentLoaded", function () {
    const toggle = document.getElementById("menu-toggle");
    const sidebar = document.getElementById("sidebar");

    if (!toggle || !sidebar) return;

    const mobile = window.matchMedia("(max-width: 800px)");
    const backdrop = document.createElement("div");

    backdrop.className = "sidebar-backdrop";
    backdrop.hidden = true;
    backdrop.setAttribute("aria-hidden", "true");
    document.body.appendChild(backdrop);

    toggle.setAttribute("aria-controls", "sidebar");
    toggle.setAttribute("aria-expanded", "false");
    toggle.setAttribute("aria-label", "Open navigation");

    function setMenu(open, restoreFocus) {
        open = open && mobile.matches;

        sidebar.classList.toggle("open", open);
        backdrop.hidden = !open;

        toggle.setAttribute("aria-expanded", String(open));
        toggle.setAttribute(
            "aria-label",
            open ? "Close navigation" : "Open navigation"
        );

        if (restoreFocus) toggle.focus();
    }

    toggle.addEventListener("click", function () {
        setMenu(!sidebar.classList.contains("open"), false);
    });

    backdrop.addEventListener("click", function () {
        setMenu(false, true);
    });

    document.addEventListener("keydown", function (event) {
        if (event.key === "Escape" &&
            sidebar.classList.contains("open")) {
            setMenu(false, true);
        }
    });

    mobile.addEventListener("change", function () {
        setMenu(false, false);
    });
});

/* Sidebar accessibility */
document.addEventListener("DOMContentLoaded", function () {
    document.querySelectorAll(
        ".sidebar .nav-link, .sidebar .sidebar-signout"
    ).forEach(function (element) {
        const label = element.textContent.trim();

        if (label) {
            element.setAttribute("aria-label", label);
            element.setAttribute("title", label);
        }
    });
});
