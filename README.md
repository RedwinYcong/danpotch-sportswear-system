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
All pages now have consistent inline SVG sidebar icons and links to Jersey Designs and User Management. Jersey Designs remains a frontend record editor saved in localStorage. User Management is now a MariaDB-backed, Owner-only account directory (see Phase 2B-4); it no longer uses localStorage or displays Demo Mode. Design approval is not yet a printing gate; integrate that workflow and real authorization with PHP/MySQL later.

Open index.html with Live Server. The original application pages remain a frontend-only localStorage demo.

## Phase 2A: authentication and role policies

Phase 2A adds PHP 8.2 authentication endpoints and a minimal sign-in/password-change UI. Serve the project through XAMPP Apache, not VS Code Live Server, because the PHP API must run. `index.html` now opens `login.html`.

### Initial setup

1. Keep Apache and MariaDB running and retain the Phase 1 `config/database.local.php` settings. Phase 2A does not change database credentials, schema, grants, or existing records.
2. Allow the XAMPP Apache account to create throttle files while keeping the protected directory inaccessible to other accounts. For the confirmed `daemon` account, run `sudo chown -R daemon:daemon storage/auth-throttle` and `sudo chmod 750 storage/auth-throttle` from the project root. Runtime JSON files are ignored by Git, and `storage/.htaccess` denies all web access. Authentication fails closed with a safe server error if this storage is unwritable.
3. Review `scripts/bootstrap-owner.php`. After explicit approval, run it interactively from the project root with `/Applications/XAMPP/bin/php scripts/bootstrap-owner.php`. It is CLI-only, hides password input, accepts no piped credentials, and refuses to proceed if any Owner already exists. A MariaDB advisory lock serializes concurrent bootstrap attempts through transaction commit. It has not been executed by the implementation process.
4. The script creates no default credentials. It prompts for the first Owner's name, username, and a 12–72 character password (maximum 72 UTF-8 bytes), then creates an Active Owner with `must_change_password` enabled. The initial password cannot be reused during that forced change.
5. Open `http://localhost/jersey-management-system-v4/` through Apache. Sign in and change the initial password. Use HTTPS for deployment; the session cookie's Secure flag is enabled automatically on HTTPS requests.

### API routes

All JSON responses use `{ ok, data }` for success and `{ ok, error: { code, message } }` for errors. Obtain a CSRF token from `GET api/auth/session.php`; send it in `X-CSRF-Token` for every POST. Request bodies use `Content-Type: application/json`.

| Route | Method | Access |
| --- | --- | --- |
| `api/auth/session.php` | GET | Current session state, safe user fields, and CSRF token |
| `api/auth/login.php` | POST | Owner/Employee login with CSRF |
| `api/auth/logout.php` | POST | Logout with CSRF; GET is rejected |
| `api/auth/change-password.php` | POST | Authenticated Active user with CSRF, including a user with a pending forced change |

Only Active users with supported `password_hash` values can authenticate. Login failures use a generic message and one verification against a fixed non-account dummy hash when no usable account hash is available. Passwords use `password_hash()` and `password_verify()` and are never placed in localStorage. Sessions use strict, HTTP-only, SameSite=Strict cookies, periodic ID regeneration, and regeneration on login, password change, and logout.

Failed login and current-password guesses use persistent file-backed throttling: 5 failures for one username/account and IP, or 30 failures for one IP, within 15 minutes triggers a 15-minute HTTP 429 block with `Retry-After`. Only the direct `REMOTE_ADDR` is trusted; forwarded headers are ignored until a trusted proxy is explicitly configured. Files contain hashed keys and timestamps, not plaintext identifiers or passwords. A successful login/password change clears that account's user-specific failure bucket without erasing the shared IP history.

### Authorization policies

`Auth::requireUser()` is the entry point for protected application APIs and returns HTTP 403 with `PASSWORD_CHANGE_REQUIRED` until a forced change is complete. `Authorization::requireOwner()` and `Authorization::requireEmployee()` provide role checks. `Authorization::requireMasterFinancialEditor()` is Owner-only and must guard master selling prices, product production costs, and labor rates. `Authorization::requirePriceAdjustmentReviewer()` is Owner-only and must guard price/discount adjustment approval or rejection. There are no Customer or Developer roles.

### Deliberate Phase 2A boundary

The existing `dashboard.html`, `designs.html`, `inventory.html`, `production.html`, `payments.html`, `reports.html`, and `settings.html` remain **directly accessible and unprotected**. Their localStorage records and behavior are unchanged. `users.html` is now connected to MariaDB and its APIs enforce Owner-only access, but the static HTML itself remains directly accessible; client-side redirects do not secure static HTML or replace server API authorization. Existing sessions on other devices cannot be individually revoked because the Phase 1 schema has no session registry.

## Phase 2B-1: MariaDB-backed customers

`customers.html` uses authenticated PHP APIs and the existing MariaDB `customers` table. This was the first hybrid migration step. No browser or demo records are imported or synchronized, and an empty database does not trigger demo seeding. Modules that have not yet been migrated remain separate from MariaDB records. Orders integration is documented in Phase 2B-3 below.

Customer list totals include active database orders only and use their gross amount. Customer deletion checks orders in every lifecycle. Customer IDs are allocated with the existing `id_sequences` table, and create, update, and delete operations write corresponding `audit_log` entries in the same database transaction. The schema and authentication accounts are unchanged.

| Route | Method | Access |
| --- | --- | --- |
| `api/customers/index.php` | GET | Owner/Employee customer list, or detail when `id` is supplied |
| `api/customers/save.php` | POST | Owner/Employee create or update with JSON and CSRF |
| `api/customers/delete.php` | POST | Owner-only deletion with JSON and CSRF |

Name and phone are required. The server also enforces the existing database field lengths and validates nonempty email addresses. Optional blank fields are stored as `NULL`. The Customers page redirects unauthenticated users for convenience, but every API independently enforces authentication, role authorization, forced-password-change handling, and CSRF where applicable.

## Phase 2B-2: MariaDB-backed products and costs

`products.html` uses authenticated PHP APIs and the existing MariaDB `products` table. Reports, Settings, and other modules that have not yet been migrated continue using their existing browser localStorage products and legacy cost calculations. Database products are not synchronized into those modules. The MariaDB Orders integration in Phase 2B-3 uses these actual database products. No browser demo products or legacy Fabric, Printing, Labor, or Additional Cost values are imported or converted.

The database model uses one selling price per configured product unit and five per-unit production-cost components: shorts, upper jersey, cutting labor, heat-pressing labor, and printing labor. Unit production cost is their sum, and estimated profit per unit is selling price minus unit production cost. SQL performs the decimal calculations; zero amounts and negative estimated profit are supported. Jersey Top Only products require shorts cost to be `0.00`. Complete Uniform Set products expose and include both garment-cost components, while other categories remain supported without an exclusive type restriction.

| Route | Method | Access |
| --- | --- | --- |
| `api/products/index.php` | GET | Owner/Employee product list, or detail when `id` is supplied |
| `api/products/save.php` | POST | Owner-only create or update with JSON and CSRF |
| `api/products/delete.php` | POST | Owner-only deletion with JSON and CSRF |

All product mutations use `Authorization::requireMasterFinancialEditor()`. New products default to active, and updates preserve the existing `is_active` value. Product IDs use the existing `id_sequences` table. Create, update, and delete operations write `product.create`, `product.update`, and `product.delete` audit entries in their respective transactions. Deletion is blocked by references from any database order or `product_material_usage` rule. Master product changes do not modify existing order cost snapshots or labor entries.

The Products page redirects unauthenticated users for convenience, but every API independently enforces authentication and authorization. Employee access is read-only. No activation/deactivation workflow, real client prices, cost seed data, schema changes, or labor-entry editor is included in this phase.

## Phase 2B-3: MariaDB-backed orders

`orders.html` now uses authenticated PHP APIs and actual database Customers and Products. Browser demo orders, payments, lineups, production records, and other localStorage modules are not imported, synchronized, or overwritten. The Payments, Designs, Production, Dashboard, Reports, Inventory, and Settings pages remain on their existing behavior until their own approved integrations.

| Route | Method | Access |
| --- | --- | --- |
| `api/orders/index.php` | GET | Owner/Employee order list by lifecycle view, or detail with status history |
| `api/orders/save.php` | POST | Owner/Employee create and permitted active-order edits with CSRF |
| `api/orders/status.php` | POST | Owner/Employee informational status changes with CSRF |
| `api/orders/lifecycle.php` | POST | Owner/Employee archive and archived restore; Owner-only soft-delete and deleted restore |

At creation, the server locks the active product and copies its selling price and all five production-cost components into the order. Quantity represents configured product units. Discounts start as `NONE`/zero, and SQL calculates gross, total, estimated production cost, and estimated profit using decimal arithmetic. Browser-supplied financial values and workflow state are rejected. Existing snapshots never change when master products are later edited.

Ordinary edits allow customer, descriptive text, dates, and quantity, but not product, price, discount, or snapshot changes. Quantity recalculates from saved snapshots. It is blocked when lineup or production records exist, and no update may reduce the order total below recorded payments. New orders use the configured default status or `Pending`. Creation writes initial status history and `order.create` in the same transaction as `ORD` sequence allocation. Actual status changes append `order_status_history` and `order.status.update` atomically.

Orders use soft lifecycle changes only. Archived/deleted orders are view-only until restored, and deleted orders are retained without automatic 30-day purging or physical deletion. Lifecycle changes write `order.archive`, `order.delete`, or `order.restore` audit entries. Completing an order does not record payment, verify quality, create production work, or deduct stock.

Order balances are read-only calculations from MariaDB payments through `vw_order_financials`; down-payment totals are aggregated separately from `payments.payment_type`. No payment rows or deposit fields are created in this phase. With no payments, paid is zero, balance equals the full total, and status is `Unpaid`. Browser-local payments are not consulted.

Order creation does not create payments, lineup entries/reviews, production tasks, labor entries, or stock movements. Those workflows remain later integrations. Database orders do not appear in the still-localStorage Payments, Designs, Production, Dashboard, Reports, or Settings modules.

## Phase 2B-4: MariaDB-backed user management

`users.html` now uses authenticated PHP APIs and the existing MariaDB `users` table. It replaces the browser localStorage mock; no `jersey-v4-users` or other demo records are imported or synchronized. The page displays the signed-in user's actual full name and role and no longer shows Demo Mode. All User Management APIs require an authenticated Owner, and the static HTML remains directly accessible as in the rest of the application.

| Route | Method | Access |
| --- | --- | --- |
| `api/users/index.php` | GET | Owner-only user list |
| `api/users/save.php` | POST | Owner-only create or update with JSON and CSRF |
| `api/users/deactivate.php` | POST | Owner-only deactivation with JSON and CSRF |

Only the `Owner` and `Employee` roles are supported. New accounts require an initial password, which is validated with the existing password policy, hashed with `password_hash()`, and stored with `must_change_password` enabled. Password resets also force a first-login change. Usernames are unique (case-insensitive under the schema collation), IDs are random `USR-` values, and create/update/deactivate operations write `user.create`, `user.update`, and `user.deactivate` audit entries in the same database transaction. Password hashes are never returned to the browser or written to the audit log.

Deactivation sets `status` to `Inactive`; users are never permanently deleted. Self-deactivation, self-demotion, and removal of the last active Owner are rejected. The existing `red-admin` Owner account, its password hash, permissions, and all other database records are unchanged.
