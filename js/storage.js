/* Shared localStorage data and calculations. No server/database is used. */
const STORE_KEY = "jersey-management-v2";
const STAGES = ["Pending", "Design Preparation", "Design Approved", "Printing", "Cutting", "Sewing", "Quality Checking", "Ready for Pickup", "Completed"];

function demoData() {
    return {
        customers: [
            { id: "CUS-1001", name: "Juan Dela Cruz", phone: "09171234567", email: "juan@example.com", team: "Imus Basketball Club", address: "Imus, Cavite", notes: "" },
            { id: "CUS-1002", name: "Mark Santos", phone: "09182345678", email: "", team: "Southside Basketball League", address: "Bacoor, Cavite", notes: "" },
            { id: "CUS-1003", name: "Angela Reyes", phone: "09193456789", email: "", team: "Cavite Volleyball Team", address: "Dasmariñas, Cavite", notes: "" },
            { id: "CUS-1004", name: "Carlo Mendoza", phone: "09174567890", email: "", team: "Eagles Esports", address: "General Trias, Cavite", notes: "" },
            { id: "CUS-1005", name: "Patricia Garcia", phone: "09185678901", email: "", team: "Warriors Training Club", address: "Kawit, Cavite", notes: "" }
        ],
        products: [
            { id: "PRD-1001", name: "Basketball Jersey", category: "Basketball", price: 550, fabric: 180, printing: 75, labor: 55, additional: 10 },
            { id: "PRD-1002", name: "Volleyball Jersey", category: "Volleyball", price: 480, fabric: 145, printing: 65, labor: 50, additional: 10 },
            { id: "PRD-1003", name: "Esports Jersey", category: "Esports", price: 620, fabric: 190, printing: 85, labor: 60, additional: 15 },
            { id: "PRD-1004", name: "Training Shirt", category: "Training", price: 350, fabric: 100, printing: 45, labor: 35, additional: 10 }
        ],
        inventory: [
            { id: "MAT-1001", name: "Dry-Fit Jersey Fabric", category: "Fabric", quantity: 65, unit: "meters", cost: 125, minimum: 20, supplier: "Cavite Textile Supply" },
            { id: "MAT-1002", name: "Sublimation Ink", category: "Printing", quantity: 8, unit: "liters", cost: 850, minimum: 10, supplier: "PrintPro Supplies" },
            { id: "MAT-1003", name: "Transfer Paper", category: "Printing", quantity: 120, unit: "sheets", cost: 18, minimum: 40, supplier: "PrintPro Supplies" },
            { id: "MAT-1004", name: "Polyester Thread", category: "Sewing", quantity: 12, unit: "spools", cost: 75, minimum: 15, supplier: "Cavite Textile Supply" }
        ],
        orders: [
            { id: "ORD-1001", customerId: "CUS-1001", team: "Imus Basketball Club", productId: "PRD-1001", design: "Blue and white home kit", quantity: 15, sizes: "S:3 M:7 L:5", price: 550, cost: 320, date: "2026-10-20", due: "2026-11-04", notes: "Include player numbers", stage: "Printing" },
            { id: "ORD-1002", customerId: "CUS-1003", team: "Cavite Volleyball Team", productId: "PRD-1002", design: "Maroon tournament uniform", quantity: 20, sizes: "S:5 M:10 L:5", price: 480, cost: 270, date: "2026-10-22", due: "2026-11-08", notes: "", stage: "Design Approved" },
            { id: "ORD-1003", customerId: "CUS-1004", team: "Eagles Esports", productId: "PRD-1003", design: "Black team jersey", quantity: 12, sizes: "M:8 L:4", price: 620, cost: 350, date: "2026-10-24", due: "2026-11-12", notes: "", stage: "Pending" },
            { id: "ORD-1004", customerId: "CUS-1002", team: "Southside Basketball League", productId: "PRD-1001", design: "Red away kit", quantity: 10, sizes: "M:6 L:4", price: 550, cost: 320, date: "2026-10-10", due: "2026-10-27", notes: "", stage: "Completed" }
        ],
        payments: [
            { id: "PAY-1001", orderId: "ORD-1001", date: "2026-10-20", amount: 3000, method: "GCash", reference: "GC-84201", notes: "Down payment" },
            { id: "PAY-1002", orderId: "ORD-1002", date: "2026-10-22", amount: 4800, method: "Cash", reference: "", notes: "50% deposit" },
            { id: "PAY-1003", orderId: "ORD-1004", date: "2026-10-11", amount: 5500, method: "Bank Transfer", reference: "BT-19510", notes: "Fully paid" }
        ],
        designs: [],

        production: [
            { id: "PRO-1001", orderId: "ORD-1001", stage: "Printing", staff: "Rico", notes: "" },
            { id: "PRO-1002", orderId: "ORD-1002", stage: "Design Approved", staff: "Mika", notes: "" },
            { id: "PRO-1003", orderId: "ORD-1003", stage: "Pending", staff: "", notes: "" },
            { id: "PRO-1004", orderId: "ORD-1004", stage: "Completed", staff: "Rico", notes: "" }
        ],
        archivedOrders: [],
        deletedOrders: [],
        movements: [],
        expenses: [],
        settings: { businessName: "Cavite Custom Jerseys", contact: "09170000000", address: "Imus, Cavite", defaultStage: "Pending", threshold: 10 }
    };
}

function loadData() {
    const saved = localStorage.getItem(STORE_KEY);
    if (!saved) {
        const initial = demoData();
        saveData(initial);
        return initial;
    }
    try {
        const data = JSON.parse(saved);

if (!Array.isArray(data.archivedOrders)) {
    data.archivedOrders = [];
}

if (!Array.isArray(data.deletedOrders)) {
    data.deletedOrders = [];
}

if (!Array.isArray(data.designs)) {
    data.designs = [];
}
        if (cleanupExpiredOrders(data)) saveData(data);
        return data;
    } catch (error) {
        throw new Error("Stored data is invalid. Export or reset the browser data.");
    }
}

function saveData(data) {
    localStorage.setItem(STORE_KEY, JSON.stringify(data));
}

function getRecord(items, id) {
    return items.find(function (item) {
        return item.id === id;
    });
}

function nextId(items, prefix) {
    let maximum = 1000;
    items.forEach(function (item) {
        const number = Number(item.id.split("-")[1]);
        if (number > maximum) {
            maximum = number;
        }
    });
    return prefix + "-" + (maximum + 1);
}

function productCost(product) {
    return Number(product.fabric) + Number(product.printing) + Number(product.labor) + Number(product.additional);
}

function orderTotal(order) {
    return Number(order.quantity) * Number(order.price);
}

function orderCost(order) {
    return Number(order.quantity) * Number(order.cost);
}

function paymentsForOrder(data, orderId) {
    return data.payments.filter(function (payment) {
        return payment.orderId === orderId;
    }).reduce(function (sum, payment) {
        return sum + Number(payment.amount);
    }, 0);
}

function remainingBalance(data, order) {
    return Math.max(0, orderTotal(order) - paymentsForOrder(data, order.id));
}

function paymentStatus(data, order) {
    const received = paymentsForOrder(data, order.id);
    if (received === 0) return "Unpaid";
    if (received >= orderTotal(order)) return "Fully Paid";
    return "Partially Paid";
}

function money(value) {
    return new Intl.NumberFormat("en-PH", { style: "currency", currency: "PHP" }).format(Number(value) || 0);
}


/* Order lifecycle is kept separate from payment and production records.
   Cleanup runs when the application loads, not while the browser is closed. */
const ORDER_RETENTION_DAYS = 30;

function cleanupExpiredOrders(data) {
    const now = Date.now();
    const expiryMilliseconds = ORDER_RETENTION_DAYS * 24 * 60 * 60 * 1000;
    const expiredIds = data.deletedOrders.filter(function (order) {
        return now - new Date(order.deletedAt).getTime() >= expiryMilliseconds;
    }).map(function (order) {
        return order.id;
    });

    if (expiredIds.length === 0) return false;
    data.deletedOrders = data.deletedOrders.filter(function (order) {
        return !expiredIds.includes(order.id);
    });
    // Financial transactions are retained as audit records, even after an
    // order expires. A future backend should implement retention policies.
    data.production = data.production.filter(function (record) {
        return !expiredIds.includes(record.orderId);
    });
    return true;
}

function daysUntilDeletion(order) {
    const expiresAt = new Date(order.deletedAt).getTime() +
        ORDER_RETENTION_DAYS * 24 * 60 * 60 * 1000;
    return Math.max(0, Math.ceil((expiresAt - Date.now()) / 86400000));
}
