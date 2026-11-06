document.addEventListener("DOMContentLoaded", function () {
    setupCrud({
        getRows: function (data) { return data.payments.slice().sort(function (a, b) { return b.date.localeCompare(a.date); }); },
        searchText: function (item) { return item.id + " " + item.orderId + " " + item.method; },
        filterValue: function (item) { return item.method; },
        filters: ["Cash", "GCash", "Maya", "Bank Transfer"].map(function (method) { return { value: method, label: method }; }),
        prepare: function (form, data, record) {
            setSelect(form.elements.orderId, data.orders.map(function (order) { return { value: order.id, label: order.id + " — " + order.team + " (Balance " + money(remainingBalance(data, order)) + ")" }; }), record ? record.orderId : undefined);
            setSelect(form.elements.method, ["Cash", "GCash", "Maya", "Bank Transfer"].map(function (method) { return { value: method, label: method }; }), record ? record.method : undefined);
            if (!record) form.elements.date.value = new Date().toISOString().slice(0, 10);
        },
        renderRow: function (row, item) {
            [item.id, item.orderId, item.date, money(item.amount), item.method].forEach(function (value) { cell(row, value); });
        },
        detail: function (item, data) {
            const order = getRecord(data.orders, item.orderId);
            const customer = order && getRecord(data.customers, order.customerId);
            return ["Payment: " + item.id, "Order: " + item.orderId, "Customer: " + (customer ? customer.name : "Unknown"), "Date: " + item.date, "Amount: " + money(item.amount), "Method: " + item.method, "Reference: " + item.reference, "Notes: " + item.notes, "Remaining balance: " + (order ? money(remainingBalance(data, order)) : "N/A")];
        },
        save: function (data, values, id) {
            values.amount = Number(values.amount);
            const order = getRecord(data.orders, values.orderId);
            if (!order || !values.date || invalidNumber(values.amount, false)) return "Choose an order, date, and positive payment amount.";
            const otherPayments = data.payments.filter(function (payment) { return payment.orderId === order.id && payment.id !== id; }).reduce(function (sum, payment) { return sum + Number(payment.amount); }, 0);
            if (otherPayments + values.amount > orderTotal(order) + 0.001) return "Payment exceeds the remaining order balance.";
            values.id = id || nextId(data.payments, "PAY");
            if (id) Object.assign(getRecord(data.payments, id), values);
            else data.payments.push(values);
            return "";
        },
        remove: function (data, item) {
            data.payments = data.payments.filter(function (record) { return record.id !== item.id; });
            return "";
        }
    });
});
