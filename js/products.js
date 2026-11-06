document.addEventListener("DOMContentLoaded", function () {
    setupCrud({
        getRows: function (data) { return data.products; },
        searchText: function (item) { return item.name + " " + item.category; },
        filterValue: function () { return ""; },
        prepare: function () {},
        renderRow: function (row, item) {
            [item.id, item.name, item.category, money(item.price), money(productCost(item)), money(item.price - productCost(item))].forEach(function (value) { cell(row, value); });
        },
        detail: function (item) {
            return ["Product: " + item.name, "Category: " + item.category, "Selling price: " + money(item.price), "Fabric: " + money(item.fabric), "Printing: " + money(item.printing), "Labor: " + money(item.labor), "Additional: " + money(item.additional), "Total cost: " + money(productCost(item)), "Estimated profit per piece: " + money(item.price - productCost(item))];
        },
        save: function (data, values, id) {
            numericFields(values, ["price", "fabric", "printing", "labor", "additional"]);
            if (!values.name.trim() || !values.category.trim()) return "Product name and category are required.";
            if ([values.price, values.fabric, values.printing, values.labor, values.additional].some(function (value) { return invalidNumber(value, true); })) return "Prices and costs must be non-negative numbers.";
            values.id = id || nextId(data.products, "PRD");
            if (id) Object.assign(getRecord(data.products, id), values);
            else data.products.push(values);
            return "";
        },
        remove: function (data, item) {
            if (data.orders.some(function (order) { return order.productId === item.id; })) return "Cannot delete a product used by orders.";
            data.products = data.products.filter(function (record) { return record.id !== item.id; });
            return "";
        }
    });
});
