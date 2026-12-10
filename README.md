# ElectroTrack – Electronics Inventory & Serial Number Tracking

A PHP + MySQL application for XAMPP, focused on laptops and computers. Every unit is tracked by its serial number; stock is received by scanning barcodes with a paired phone.

## Requirements
- XAMPP (MySQL, optionally Apache) and PHP 8.1+ (XAMPP includes PHP)
- A phone and the computer on the same Wi-Fi for phone scanning

## Installation
1. Extract the `electrotrack` folder into `C:\xampp\htdocs\` (or any folder you serve from).
2. Start **MySQL** in the XAMPP Control Panel.
3. In phpMyAdmin, import `database/electronics_inventory_db.sql`.
   - **Upgrading an existing database?** Nothing to import. New columns and the sales fix below are applied automatically the first time you sign in.
4. Check `config/database.php` (XAMPP default: host `localhost`, user `root`, blank password).
5. Start the site, from the folder that CONTAINS `electrotrack`:
   - Apache (XAMPP): open `http://localhost/electrotrack/`
   - or PHP's built-in server, listening on the network so the phone can reach it:
     `php -S 0.0.0.0:8000`, then open `http://localhost:8000/electrotrack/`
   - Allow it through Windows Firewall (private networks) when asked.
6. Sign in with the initial administrator account: username `admin`, password `ChangeMe123!`. Change this password immediately after the first sign-in.
7. Create staff and portal accounts from the administrator dashboard (see **Account setup** below).
8. Delete `test_db.php`.

If you cannot sign in, run this in phpMyAdmin (SQL tab) on `electronics_inventory_db`:
```sql
UPDATE users SET password='$2y$10$be/VWuaRxw0aruzTtJ.NU.hscePvgG5kVpPJERa1ypmUBfcxZ2FuC' WHERE username='admin';
```


## Account and profile features (updated)
- There is one login page for administrators, staff, customers, and suppliers. After authentication, each account is sent to its matching dashboard.
- Public staff registration is disabled. Only the administrator can create Warehouse and Sales accounts through **User Management**.
- Only the administrator can create or reset customer and supplier portal credentials through **Portal Accounts**. Each customer or supplier must already exist as a record under Products > Customers or Products > Suppliers.
- Staff can edit only their contact number and address in **My profile**. Their name, username, email, and role are managed by the administrator.
- Password fields include show/hide controls. Login and form errors use shake/invalid-field feedback; successful login shows a welcome notification.
- Forgot password uses a 6-digit email OTP that expires after 5 minutes. The OTP is stored as a password hash, limited to 5 verification attempts, and a new code invalidates the previous code. A 60-second per-account resend cooldown is applied. Gmail SMTP must be configured with PHPMailer before email recovery can work.
- Admins can create and delete users. Deletion is blocked for the current admin, the last admin, and users referenced by inventory transaction history to preserve audit records.
- Existing databases are upgraded automatically when a user signs in. Back up the database before testing.

### Account setup
- **Initial administrator (fresh database only):** username `admin`; password `ChangeMe123!`. Change this password immediately. If you already have an ElectroTrack database, use the administrator credentials already stored in that database; importing the SQL again is not necessary and may overwrite your setup.
- **Staff:** sign in as admin, open **User Management**, create a Warehouse or Sales account, and choose its username and password. There are no preset staff credentials.
- **Customer:** add the customer under Products > Customers, then open **Portal Accounts** as admin, choose Customer, select that customer, and set a username and password.
- **Supplier:** add the supplier under Products > Suppliers, then open **Portal Accounts** as admin, choose Supplier, select that supplier, and set a username and password.
- There are no default customer or supplier credentials. Use the usernames and passwords you create in Portal Accounts.

## Layout
Sidebar: Dashboard, Products, Sales & transactions, Reports.
Inside **Products** (tabs): Products, Inventory, Receive product, Suppliers, Customers.

## Products
- **Add product** (button): name, brand, model, category, tracking, price, minimum stock, plus:
  - **Product barcode (EAN/UPC)**: the barcode on the box. Used to confirm the right product when receiving. Must be unique.
  - **Serial prefix** (optional): how this product's serial numbers start, e.g. `PF`. Serials that do not start with it are rejected.
- **Edit**: turns the whole table into editable fields. Change as many rows as you like, then **Save all changes** (or Cancel). If one row has a problem, nothing is saved and what you typed is kept.
- **Remove** (trash icon, admin only): only works for products with no units and no stock history, so records stay accurate.
- Admin and warehouse users can add and edit; only admin can remove.

## Receiving stock with the paired phone
1. Products > **Receive product**. Choose the product (and optionally supplier and warehouse), press **Start**.
2. A QR code appears. Scan it with the phone camera. The scanner page needs no login; the link only works for this session and expires after 4 hours.
3. **Step 1 on the phone:** scan the product's box barcode. It must match the product chosen on the computer ("Success: right product"). A different product's barcode is rejected as the wrong product. (Products with no barcode saved skip this step.)
4. **Step 2:** scan each unit's serial barcode. Rejected: serials that are already registered, already scanned, a product barcode, or not starting with the product's serial prefix.
5. On the computer, remove any wrong scan, then press **Confirm and save stock**. Only the computer saves.
The computer's "Skip product check" button lets you continue when a box barcode is missing or damaged.

### Live camera needs a secure (https) address
Phones only allow live camera on https. Without it the phone page offers **Scan from a photo instead**, which opens the normal camera app and works over plain http.
To scan live, open the site through XAMPP Apache over https (XAMPP ships with a self-signed certificate):
1. Start **Apache** in XAMPP (allow `httpd.exe` through Windows Firewall on private networks).
2. On the computer, press **Use https (for live camera)** under the QR on the Receive page, and make sure the address is your Wi-Fi IP (run `ipconfig`).
3. Scan the QR. The phone shows a certificate warning because the certificate is self-signed: choose **Advanced**, then **Proceed** (Safari: Show Details > visit this website). Live scanning then works.
On Android Chrome you can alternatively add your http address under `chrome://flags` > "Insecure origins treated as secure".
A USB barcode scanner also works: it types into the "Scan here" box on the computer.


### Configure Gmail OTP email (one-time setup)
1. Enable Google 2-Step Verification and create a Google App Password at https://myaccount.google.com/apppasswords. Use the App Password, not your normal Gmail password. Never send it to anyone.
2. Open a terminal in the `electrotrack` project folder and run: `composer install` (or `composer require phpmailer/phpmailer`).
3. Copy `config/mail.example.php` to `config/mail.php`.
4. Edit `config/mail.php` locally and enter your Gmail address and 16-character App Password. Do not upload/share `config/mail.php`.
5. Start Apache and MySQL, then test Forgot Password using an email address saved in the `users` table.
6. The OTP table is created automatically by ElectroTrack's safe schema upgrade. Existing users and inventory records are not deleted.

If email delivery fails, check the PHP/Apache error log and verify the Gmail address, App Password, port 587, and TLS settings.

## Dashboard
- Calendar: month view with dots for days that had stock received (blue) or sales (green); click a day for its summary.
- **Inventory activity**: bar graph of units received vs sold per month (last 6 months).
- **Most purchased products**: line graph of units sold per month for the top 5 products.
- Totals for products, available and sold units, and low-stock products.

## Reports (admin downloads)
Reports > **Download data**: every category as **CSV** (Excel/Sheets) or **TXT** (readable table in Notepad):
- Catalog: products, inventory summary, serial numbers
- Sales and receiving: sales per unit, monthly sales by product, stock received per unit
- History: unit status history, stock movements
- Contacts: suppliers, customers
Optional From/To dates limit the sales, receiving and history downloads. **All data** gives one TXT file, or a ZIP of CSV files sorted into folders (if PHP's zip extension is on). User accounts and passwords are never exported.

## Try it with demo data
Sign in as admin and open `http://localhost:8000/electrotrack/admin/demo.php` (also linked on the empty Products page).
1. **Load demo products**: 4 laptops, 1 desktop, 1 all-in-one, with product barcodes and serial prefixes, plus a demo supplier and customer. Safe to repeat.
2. Open the **barcode sheet**: print it or show it on screen. Each product has a product barcode and five serial barcodes.
3. Receive them as described above.
4. Optional: **Load sample sales history** fills the last 6 months so the graphs and downloads have data. It can be removed again (marked `DEMO-HIST`).
Demo products are named with "(Demo)" so you can delete them later.

## Fixes in this version
- **Sales of received units failed.** The database allowed each unit to be linked to only one transaction line, but a unit needs one link when received and another when sold. Every sale of a received unit failed with "Sale not completed". The rule is removed automatically; sale errors now say which serial is the problem.
- Dashboard and report charts did not draw (Chart.js loaded after the code that used it) and the old "Inventory activity" graph used invented numbers. Both are fixed; graphs now use real history.
- Bootstrap, icons, Chart.js and the scanner libraries are bundled, so the system works without internet.
- Photo scanning now uses two decoders (ZBar, then ZXing); live scanning runs both together.

## Notes
- Receiving is for serialized products only. Quantity-only products, returns and sale cancellation are not built yet.
- Back up the database before bulk operations.
- Third-party libraries: see `THIRD_PARTY_NOTICES.md`.

## Notifications
- The bell in the top bar shows unread notifications for the signed-in staff member.
- Low-stock alerts are created for administrators and warehouse staff when a product reaches its minimum stock level.
- Successful receiving, sales, and manual adjustments generate staff notifications.
- Open the bell to view recent alerts, select an alert to open its related page, or mark all notifications as read. Use **View notification history** to see older notifications.
- The notification table is added automatically when an existing database is used; back up the database before upgrading as usual.
