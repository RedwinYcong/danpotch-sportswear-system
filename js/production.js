document.addEventListener("DOMContentLoaded", function () {
    setupCrud({
        getRows: function (data) { return data.orders.map(function (order) { return data.production.find(function (record) { return record.orderId === order.id; }) || { id: "", orderId: order.id, stage: order.stage, staff: "", notes: "" }; }); },
        searchText: function (item, data) { const order = getRecord(data.orders, item.orderId); return item.orderId + " " + (order ? order.team : "") + " " + item.staff; },
        filterValue: function (item) { return item.stage; },
        filters: STAGES.map(function (stage) { return { value: stage, label: stage }; }),
        prepare: function (form, data, record) {
            setSelect(form.elements.orderId, data.orders.map(function (order) { return { value: order.id, label: order.id + " — " + order.team }; }), record ? record.orderId : undefined);
            setSelect(form.elements.stage, STAGES.map(function (stage) { return { value: stage, label: stage }; }), record ? record.stage : undefined);
            if (record) form.elements.orderId.disabled = true;
            else form.elements.orderId.disabled = false;
        },
        renderRow: function (row, item, data) {
            const order = getRecord(data.orders, item.orderId);
            const customer = order && getRecord(data.customers, order.customerId);
            [item.orderId, customer ? customer.name : "Unknown", order ? order.team : "", order ? order.due : "", item.stage, item.staff].forEach(function (value) { cell(row, value); });
        },
        detail: function (item, data) {
            const order = getRecord(data.orders, item.orderId);
            return ["Order: " + item.orderId, "Team: " + (order ? order.team : ""), "Quantity: " + (order ? order.quantity : ""), "Stage: " + item.stage, "Assigned staff: " + item.staff, "Notes: " + item.notes];
        },
        save: function (data, values, id) {
            if (id) {
                const existing = getRecord(data.production, id);
                if (!existing) return "Production record not found.";
                values.orderId = existing.orderId;
            }

            const order = getRecord(data.orders, values.orderId);

            if (!order || !STAGES.includes(values.stage)) {
                return "Select a valid order and production stage.";
            }

            // Prevent printing until jersey designs are verified.
            const protectedStages = [
                "Printing",
                "Cutting",
                "Sewing",
                "Quality Checking",
                "Ready for Pickup",
                "Completed"
            ];

            if (protectedStages.includes(values.stage)) {
                const designs = data.designs || [];

                const orderDesigns = designs.filter(function (design) {
                    return design.orderId === order.id;
                });

                // Require a jersey design for every ordered jersey.
                if (orderDesigns.length < Number(order.quantity)) {
                    return "Printing blocked! Please add and verify " +
                        "all jersey designs before proceeding.";
                }

                // Check whether every jersey design is approved.
                const allApproved = orderDesigns.every(function (design) {
                    return design.approval === "Approved for Printing" &&
                        design.nameChecked === true &&
                        design.numberChecked === true &&
                        design.sizeChecked === true &&
                        design.designChecked === true;
                });

                if (!allApproved) {
                    return "Printing blocked! Please complete the " +
                        "pre-print verification checklist first.";
                }
            }

            const existing = data.production.find(function (record) { return record.orderId === values.orderId; });
            if (existing) Object.assign(existing, { stage: values.stage, staff: values.staff, notes: values.notes });
            else data.production.push({ id: nextId(data.production, "PRO"), orderId: values.orderId, stage: values.stage, staff: values.staff, notes: values.notes });
            order.stage = values.stage;
            return "";
        }
    });
});
