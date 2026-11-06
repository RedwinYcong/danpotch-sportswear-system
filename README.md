# Custom Jersey Production Management System

A beginner-friendly frontend prototype for a Philippine custom jersey shop. It uses **HTML5, CSS3, vanilla JavaScript, and browser localStorage**. No frameworks or backend are required.

## Open in Visual Studio Code

1. Extract the ZIP archive.
2. Open Visual Studio Code → **File → Open Folder**.
3. Choose `jersey-management-system-v2`.
4. Open `index.html` to read the entry page, or `dashboard.html` for the actual dashboard markup.
5. Install the **Live Server** extension if needed.
6. Right-click `index.html` and choose **Open with Live Server**.

Do not open the ZIP directly. All HTML, CSS and JavaScript files are human-readable and indented using four spaces.

## Files

- `index.html`: entry point redirecting to the dashboard.
- `dashboard.html`: business overview.
- `orders.html`: order creation, editing, deletion, details, calculations.
- `customers.html`: customers and their order history.
- `products.html`: jersey types and cost breakdowns.
- `inventory.html`: materials, stock adjustments, movement history.
- `production.html`: production stage and staff assignments.
- `payments.html`: deposits and payment records.
- `reports.html`: filtered sales reporting, CSV and print.
- `settings.html`: business details, backup, import and demo reset.
- `css/style.css`: shared colors, typography, layout and controls.
- `css/sidebar.css`: sidebar navigation and mobile menu.
- `css/dashboard.css`: compact metric cards and dashboard layout.
- `css/forms.css`: input, dialog and form styles.
- `css/tables.css`: table presentation and overflow.
- `js/storage.js`: sample data, browser persistence and financial calculations.
- `js/main.js`: shared DOM helpers.
- `js/crud-helper.js`: reusable dialog and table interactions.
- `js/<page>.js`: feature-specific logic for each page.

## Editing colors

Change the CSS custom properties at the top of `css/style.css`. The navy sidebar uses `--navy`, and buttons use `--blue`.

## Data storage

Data is stored in the browser under the `jersey-management-v2` localStorage key. Changes persist across reloads in the same browser and origin. They do not synchronize across devices or staff accounts. Use Settings → Export JSON Backup to save a copy. Settings → Reset Demo Data restores the original sample records.

## Adding a feature

1. Add a page or section with semantic HTML.
2. Add a dedicated JavaScript file for the feature.
3. Read data using `loadData()` and save using `saveData(data)`.
4. Add a navigation link to each HTML page if introducing a new page.
5. Test calculations and record updates in Live Server.

## Important limitations

- This is a frontend demo, **not** secure authentication or a real database.
- Payments are tracked, but actual payment processing is not implemented.
- Inventory is adjusted manually; orders do not deduct stock automatically.
- Estimated profit is revenue minus estimated production costs and entered expenses, not audited realized profit.
- Expense records exist in the data model but there is no dedicated expense-entry page in this prototype.
- The dashboard and reports use the shared localStorage records; reporting is not accounting-grade.
- Deleting a customer or product referenced by an order is blocked.
- This is designed for local demo use, not production deployment.

## Future PHP and MySQL integration

Replace `loadData()` and `saveData()` with API requests to PHP endpoints backed by MySQL. Move all validation and financial checks to the server, use database transactions for payments and stock movements, and implement authenticated owner/staff roles and permission checks. Never treat localStorage as an authorization mechanism.


## Order archive and 30-day Recycle Bin (frontend prototype)

Open **Orders** and select **Active Orders**, **Archived Orders**, or **Recycle Bin**.
Use **Archive** to hide an order indefinitely; **Delete** moves it to the
Recycle Bin, where **Restore** returns it to Active Orders. Deleted orders
expire after 30 days; cleanup occurs on the next app load.

Archived and deleted orders are stored in separate localStorage arrays
(`archivedOrders` and `deletedOrders`) for later MySQL integration.
Payments are retained as historical audit records, even after an expired
order is removed; this is not a full accounting or legal retention system.
Use Settings > Export Data to save a JSON backup before clearing browser data.
This prototype has no server sync, background jobs, or reliable backups.


## V4 navigation additions
All pages now have consistent inline SVG sidebar icons and links to Jersey Designs and User Management. These new pages support adding, editing, searching, and deleting frontend records saved in localStorage. Jersey Designs links entries to existing order IDs. User Management is **only a mock account directory**: it does not authenticate users or enforce access permissions. Design approval is not yet a printing gate; integrate that workflow and real authorization with PHP/MySQL later.

Open index.html with Live Server. This is still a frontend-only demo.
