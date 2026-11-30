document.addEventListener("DOMContentLoaded", async function () {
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
        if (window.DanpotchNav) window.DanpotchNav.applyRole(session.user);
        document.querySelector(".user-role").textContent =
            session.user.fullName + " · " + session.user.role;
    } catch (error) {
        if (error.status === 401) {
            window.location.replace("login.html");
            return;
        }
        if (error.code === "PASSWORD_CHANGE_REQUIRED") {
            window.location.replace("change-password.html");
            return;
        }
        notify(error.message || "Unable to load your account.");
        return;
    }

    const data = loadData();
    const totalSales = data.orders.reduce(function (sum, order) { return sum + orderTotal(order); }, 0);
    const costs = data.orders.reduce(function (sum, order) { return sum + orderCost(order); }, 0);
    const expenses = data.expenses.reduce(function (sum, expense) { return sum + Number(expense.amount); }, 0);
    const paid = data.payments.reduce(function (sum, payment) { return sum + Number(payment.amount); }, 0);
    const low = data.inventory.filter(function (item) { return item.quantity <= item.minimum; });
    const stats = [
        ["Total Orders", data.orders.length],
        ["Pending Orders", data.orders.filter(function (order) { return order.stage === "Pending"; }).length],
        ["In Production", data.orders.filter(function (order) { return order.stage !== "Pending" && order.stage !== "Completed"; }).length],
        ["Completed Orders", data.orders.filter(function (order) { return order.stage === "Completed"; }).length],
        ["Total Sales", money(totalSales)],
        ["Production Costs + Expenses", money(costs + expenses)],
        ["Estimated Net Profit", money(totalSales - costs - expenses)],
        ["Outstanding Balances", money(totalSales - paid)]
    ];
    stats.push(["Low Stock Materials", low.length]);
    const container = document.getElementById("metrics");
    stats.forEach(function (stat) {
        const metric = document.createElement("div");
        metric.className = "metric";
        const label = document.createElement("span");
        label.textContent = stat[0];
        const value = document.createElement("strong");
        value.textContent = stat[1];
        metric.append(label, value);
        container.appendChild(metric);
    });
    data.orders.slice().sort(function (a, b) { return b.date.localeCompare(a.date); }).slice(0, 6).forEach(function (order) {
        const row = document.createElement("tr");
        const customer = getRecord(data.customers, order.customerId);
        [order.id, customer ? customer.name : "Unknown", money(orderTotal(order)), order.due, order.stage].forEach(function (value) { cell(row, value); });
        document.getElementById("recent-orders").appendChild(row);
    });
    function line(parentId, value) {
        const paragraph = document.createElement("p");
        paragraph.className = "summary-line";
        paragraph.textContent = value;
        document.getElementById(parentId).appendChild(paragraph);
    }
    data.orders.filter(function (order) { return order.stage !== "Completed"; }).sort(function (a, b) { return a.due.localeCompare(b.due); }).slice(0, 5).forEach(function (order) { line("deadlines", order.id + " · " + order.due + " · " + order.stage); });
    if (!low.length) line("low-stock", "All materials are above minimum stock.");
    low.forEach(function (item) { line("low-stock", item.name + " · " + item.quantity + " " + item.unit + " remaining"); });
    data.payments.slice().reverse().slice(0, 4).forEach(function (payment) { line("recent-payments", payment.orderId + " · " + money(payment.amount) + " · " + payment.method); });
});
