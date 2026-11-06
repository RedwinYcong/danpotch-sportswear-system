document.addEventListener("DOMContentLoaded", function () {
    setupCrud({
        getRows: function (data) { return data.customers; },
        searchText: function (item) { return item.id + " " + item.name + " " + item.team + " " + item.phone; },
        filterValue: function () { return ""; },
        prepare: function () {},
        renderRow: function (row, item, data) {
            const orders = data.orders.filter(function (order) { return order.customerId === item.id; });
            const value = orders.reduce(function (sum, order) { return sum + orderTotal(order); }, 0);
            [item.id, item.name, item.phone, item.team, orders.length, money(value)].forEach(function (value) { cell(row, value); });
        },
        detail: function (item, data) {
            const history = data.orders.filter(function (order) { return order.customerId === item.id; });
            return ["Customer: " + item.name, "Phone: " + item.phone, "Email: " + item.email, "Team: " + item.team, "Address: " + item.address, "Notes: " + item.notes, "Order history: " + (history.map(function (order) { return order.id + " (" + money(orderTotal(order)) + ")"; }).join(", ") || "No orders")];
        },
        save: function (data, values, id) {
            if (!values.name.trim() || !values.phone.trim()) return "Name and phone number are required.";
            values.id = id || nextId(data.customers, "CUS");
            if (id) Object.assign(getRecord(data.customers, id), values);
            else data.customers.push(values);
            return "";
        },
        remove: function (data, item) {
            if (data.orders.some(function (order) { return order.customerId === item.id; })) return "Cannot delete a customer with existing orders.";
            data.customers = data.customers.filter(function (record) { return record.id !== item.id; });
            return "";
        }
    });
});
