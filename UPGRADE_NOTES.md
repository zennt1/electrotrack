# ElectroTrack improvement package

## Included changes

- Added admin-only bulk selection and deletion for products, suppliers, and customers.
- Added admin-only bulk removal of eligible inventory serial units (available/defective units without transaction or movement history).
- Added server-side CSRF validation to supplier, customer, and inventory POST actions.
- Kept records with transaction, stock, serial, or movement history to protect audit history.
- Added supplier overview statistics (registered suppliers, suppliers with posted receipts, posted stock receipts).
- Added customer overview statistics (registered customers, purchasing customers, posted sales).
- Added show/hide controls for new and confirmation passwords on password reset.
- Added field-level invalid styling and shake feedback to authentication forms.
- Improved alert alignment and validation hover states.

## Before using

1. Back up your existing database and project folder.
2. Replace the project files with this package, preserving any local customizations.
3. Import the existing database only if you are setting up a fresh installation. This update does not require a new SQL import.
4. Configure `config/mail.php` using your own SMTP credentials. The package intentionally contains placeholder credentials only; never share a real app password in a ZIP file.
5. Sign in as an administrator to use bulk deletion controls.

## Deletion behavior

- Product deletion is blocked when stock units, transaction items, stock movements, or open receiving sessions exist.
- Supplier/customer deletion is blocked when transaction records refer to them.
- Inventory bulk deletion removes only available/defective serial units with no transaction-serial or serial-movement history. Other units remain.

## Testing note

All non-vendor PHP files passed `php -l`, and `assets/js/app.js` passed `node --check`. Runtime database/browser testing still needs to be completed in the local XAMPP/MySQL environment with a backed-up copy of the database.


## Stock movement history and inventory adjustments

- Added the Stock Movement History page at `stock-movements/` for administrators and warehouse users.
- The ledger shows the latest 250 stock movements with date, product, movement type, quantity change, reason/notes, and the staff account that posted it.
- Added manual stock-in and stock-out adjustments. Every adjustment creates a posted transaction, transaction item, and stock movement record in one database transaction.
- Serialized products require unique serial numbers for stock-in and existing available serial numbers for stock-out. Removed serialized units are retained with the `adjusted_out` status and serial movement history rather than being deleted.
- Quantity-tracked products use the new `products.stock_quantity` field. Stock-out adjustments cannot reduce quantity below zero.
- Existing databases receive the `stock_quantity` and `transactions.notes` columns and the `adjusted_out` serial status automatically when a logged-in user loads the application. Fresh installations receive the same schema from `database/electronics_inventory_db.sql`.
- Back up the database before upgrading.

## Customer and supplier portals

- Added separate customer and supplier sign-in routes at `/electrotrack/customer/login.php` and `/electrotrack/supplier/login.php`.
- Customer accounts can review purchase history, open a printable invoice for posted sales, and update contact/profile details.
- Supplier accounts can review products and delivery records linked to their supplier record and update supplier contact/profile details.
- Administrators can create or reset external portal credentials from **User management → Portal accounts** (`/electrotrack/admin/portal_accounts.php`). Create the customer/supplier directory record first, then assign a portal username and password. Passwords must be at least 8 characters.
- Portal credentials are stored in separate account tables and portal sessions are separate from staff sessions. Existing `admin`, `warehouse`, and `sales` roles and staff dashboards are unchanged.
- Existing databases create the portal account tables automatically through the incremental schema upgrade. Fresh installations receive the same tables from `database/electronics_inventory_db.sql`.
- Portal invoices are printable from the browser; choose **Print / Save PDF** to save a PDF copy. They are system purchase records, not tax invoices.

## Unified sign-in and staff account controls
- All account types now use `/electrotrack/auth/login.php` as the single sign-in page.
- Successful staff sign-in opens the staff workspace; customer sign-in opens the customer dashboard; supplier sign-in opens the supplier dashboard.
- Legacy customer and supplier login URLs redirect to the unified sign-in page.
- Public staff registration is disabled. The registration URL redirects to the sign-in page.
- Administrators create Warehouse and Sales staff accounts from **User management**. Ordinary staff account creation cannot assign the Administrator role; the existing administrator account remains the privileged account.
- Staff profile pages permit changes only to contact number and address. Name, username, email, and role are displayed as read-only account details.
- Sign-out clears every account type's session and returns to the unified sign-in page.

## In-app notification center

- Added a functional notification bell to the shared staff header with unread count, recent notifications, and a mark-all-as-read action.
- Added `api/notifications.php` for authenticated, per-user notification retrieval and read-state updates protected by the existing CSRF token.
- Added a notification history page at `notifications.php`.
- Low-stock alerts are generated for administrator and warehouse accounts when available stock is at or below each product's minimum stock. The alert is removed when stock recovers; read state is preserved while the alert remains active.
- Stock receiving, sales, and manual stock adjustments create notifications for staff accounts.
- The `notifications` table is created automatically by the incremental schema upgrade; no SQL re-import is required.


## Security, dashboard, and reporting improvements

- Hardened PHP sessions with strict mode, cookie-only sessions, HttpOnly and SameSite=Lax cookies, inactivity expiry after 30 minutes, and a 12-hour absolute session lifetime.
- Added baseline response headers to reduce MIME sniffing, framing, referrer leakage, and unnecessary browser permissions.
- Added sign-in throttling: five failed attempts for the same username/client-IP pair trigger a 15-minute lockout. The database stores a SHA-256 key rather than the raw username/IP pair. Successful sign-in clears the counter.
- Increased CSRF token entropy and rotate the token after successful authentication.
- Added retryable database migrations for login throttling and indexes used by serial, transaction, and transaction-item queries.
- Corrected the dashboard's Available units metric to include both available serialized units and quantity-tracked stock.
- Corrected low-stock calculations so both serialized and quantity-tracked products are included.
- Updated the product report and CSV/TXT inventory exports to include both tracking types and their current stock totals, and added a print-friendly report layout.
- Added quick client-side search to the recent sales/transaction list so staff can find records without leaving the page.
- Added clearer keyboard focus states and responsive table overflow behavior.

## Upgrade and verification notes

- The new `login_attempts` table and performance indexes are created automatically by the existing schema-upgrade routine. No fresh database import is required.
- Back up the database and project directory before replacing files. Keep the local `config/database.php` credentials and `config/mail.php` SMTP settings; do not overwrite them with example credentials.
- PHP syntax validation and JavaScript syntax validation were run for this package. A live MySQL/browser test was not possible in this environment; after deployment, verify staff/customer/supplier sign-in, lockout after repeated failures, session expiry, dashboard counts for both tracking types, stock receiving, sales, and report printing.
- For production hosting, use a dedicated least-privilege MySQL user rather than the default local-development `root` account, enable HTTPS (which activates Secure session cookies), and keep PHP/MySQL patched.

## Automatic stock movement ledger

- Completed serialized stock receipts, serialized sales, and verified manual stock corrections are recorded inside the same MySQL transaction as the inventory change.
- Each new movement stores the quantity before and after the change in `stock_movements.stock_before` and `stock_movements.stock_after`.
- Sales now create one summarized stock movement per product per sale, rather than one ledger row per serial number; serial-level status changes remain in `serial_movements`.
- The incremental schema upgrade adds the two snapshot columns automatically. Existing historical movement rows are retained; their before/after values remain blank because those historical quantities cannot be reconstructed reliably.
- Customer returns and supplier returns are not currently exposed as operational workflows in this project. When those workflows are added, they should write their movement in the same transaction as the return.
