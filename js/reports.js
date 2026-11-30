document.addEventListener("DOMContentLoaded", function () {
    // Minimal navigation-only session check. Report business logic remains
    // legacy demo data and is scheduled for Phase 6.
    (async function applyNavigationRole() {
        try {
            const session = await DanpotchAuth.session();
            if (window.DanpotchNav) window.DanpotchNav.applyRole(session.user);
        } catch (error) {
            // Restricted navigation stays hidden when the session cannot load.
        }
    })();
    const start = document.getElementById("date-from");
    const end = document.getElementById("date-to");
    function report() {
        const data = loadData();
        const orders = data.orders.filter(function (order) { return (!start.value || order.date >= start.value) && (!end.value || order.date <= end.value); });
        const sales = orders.reduce(function (sum, order) { return sum + orderTotal(order); }, 0);
        const costs = orders.reduce(function (sum, order) { return sum + orderCost(order); }, 0);
        const expenses = data.expenses.filter(function (expense) { return (!start.value || expense.date >= start.value) && (!end.value || expense.date <= end.value); }).reduce(function (sum, expense) { return sum + Number(expense.amount); }, 0);
        const paid = data.payments.filter(function (payment) { return (!start.value || payment.date >= start.value) && (!end.value || payment.date <= end.value); }).reduce(function (sum, payment) { return sum + Number(payment.amount); }, 0);
        const inventoryValue = data.inventory.reduce(function (sum, item) { return sum + item.quantity * item.cost; }, 0);
        const stats = [["Orders", orders.length], ["Sales", money(sales)], ["Production Costs", money(costs)], ["Other Expenses", money(expenses)], ["Estimated Gross Profit", money(sales - costs)], ["Estimated Net Profit", money(sales - costs - expenses)], ["Payments Received in Period", money(paid)], ["Inventory Value (Current)", money(inventoryValue)]];
        const metrics = document.getElementById("report-metrics");
        metrics.replaceChildren();
        stats.forEach(function (stat) {
            const card = document.createElement("div");
            card.className = "metric";
            const label = document.createElement("span");
            label.textContent = stat[0];
            const value = document.createElement("strong");
            value.textContent = stat[1];
            card.append(label, value);
            metrics.appendChild(card);
        });
        const products = document.getElementById("report-products");
        const customers = document.getElementById("report-customers");
        products.replaceChildren();
        customers.replaceChildren();
        data.products.forEach(function (product) {
            const selected = orders.filter(function (order) { return order.productId === product.id; });
            if (!selected.length) return;
            const row = document.createElement("tr");
            const qty = selected.reduce(function (sum, order) { return sum + order.quantity; }, 0);
            const amount = selected.reduce(function (sum, order) { return sum + orderTotal(order); }, 0);
            [product.name, selected.length, qty, money(amount)].forEach(function (value) { cell(row, value); });
            products.appendChild(row);
        });
        data.customers.forEach(function (customer) {
            const selected = orders.filter(function (order) { return order.customerId === customer.id; });
            if (!selected.length) return;
            const row = document.createElement("tr");
            [customer.name, selected.length, money(selected.reduce(function (sum, order) { return sum + orderTotal(order); }, 0))].forEach(function (value) { cell(row, value); });
            customers.appendChild(row);
        });
        return { orders: orders, stats: stats };
    }
    start.addEventListener("change", report);
    end.addEventListener("change", report);
    document.getElementById("clear-dates").addEventListener("click", function () { start.value = ""; end.value = ""; report(); });
    document.getElementById("print-report").addEventListener("click", function () { window.print(); });
    document.getElementById("export-csv").addEventListener("click", function () {
        const rows = [["Order ID", "Customer ID", "Order Date", "Sales", "Production Cost", "Estimated Profit"]];
        report().orders.forEach(function (order) { rows.push([order.id, order.customerId, order.date, orderTotal(order), orderCost(order), orderTotal(order) - orderCost(order)]); });
        const csv = rows.map(function (row) { return row.map(function (value) { return '"' + String(value).replaceAll('"', '""') + '"'; }).join(","); }).join("\n");
        downloadText("jersey-report.csv", csv, "text/csv;charset=utf-8");
    });
    report();
});
