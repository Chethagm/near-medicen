# Medimap — Complete PHP/MySQL College Project

A responsive pharmacy directory and medicine search web app based on the Medimap synopsis.

## Features
- User registration and login with password hashing
- Pharmacy-owner registration, profile management, and medicine listings
- Admin dashboard with counts, user management, pharmacy approval, and deletion
- Search pharmacies by name, city, address, or medicine name
- Pharmacy owners can report medicine batch numbers, expiry dates, quantities, and prices
- Pharmacy staff have a private, pharmacy-scoped dashboard with live database statistics, inventory search/filtering, expiry alerts, and stock activity
- Medicine category and configurable per-medicine minimum stock levels drive inventory status and reports
- Inventory, low/out-of-stock, expiry, stock movement, and customer request/reply reports can be printed or exported as CSV
- Customers can view every listed medicine, usable stock totals, status, and the last reported time
- Expired batches are excluded from customer-visible usable quantities, and stock changes are recorded
- Customers can send medicine/quantity requests to an approved pharmacy and see the stock snapshot checked when the request was sent
- Pharmacy owners can view incoming requests, automatically check for new messages, and reply with availability, price, and collection instructions
- Customers see pharmacy replies, in-app notifications, and their message history
- Stock is deducted only when pharmacy staff record a confirmed dispensing; batch quantities and stock history update transactionally
- Customers can call the pharmacy directly to confirm availability
- Browser geolocation and approximate straight-line distance calculation
- Sort nearby pharmacy results by distance after location access is granted
- Interactive Leaflet map using OpenStreetMap tiles
- Google Maps directions link for each pharmacy
- Pharmacy-owner listings remain hidden until an administrator approves them
- PDO prepared statements, output escaping, CSRF tokens on forms
- Responsive layout for desktop and mobile

## Requirements
- Windows 10/11
- XAMPP (Apache, PHP 8+, MySQL/MariaDB)
- VS Code (optional)
- Internet connection for map tiles, Leaflet CDN, and Google Fonts

## Installation on Windows
1. Install and open XAMPP.
2. Start **Apache** and **MySQL**.
3. Create `C:\xampp\htdocs\medimap_project\`, then copy all files from this project folder directly into it.
4. Open `http://localhost/phpmyadmin`.
5. Choose **Import**, select `schema.sql` from the project folder, and run the import. The script creates the `medimap` database, pharmacy staff, inventory, movement, message/reply/notification tables, and demo stock. To upgrade an existing installation, import this updated `schema.sql` again; the included migration adds missing medicine category and minimum-level columns and existing records are retained.
6. Open `config.php`. If your MySQL root account has a password, update `DB_PASS`.
7. Open `http://localhost/medimap_project/`.

## Admin account setup
The schema includes a seeded admin hash for demonstration, but password hashes can vary by PHP version and should not be relied on as a universal password. For a dependable local setup, run the included CLI-only helper from the project directory:

```powershell
C:\xampp\php\php.exe .\create_admin.php
```

For Laragon, use its installed PHP executable instead. Web requests to this helper are blocked. After the account is created, delete `create_admin.php` or change the demo password immediately. Log in with:
- Email: `admin@medimap.local`
- Password: `Admin@123`

Change this demo password before any real deployment.

## Pharmacy messaging and stock workflow
1. Register a customer account and a separate pharmacy-owner account.
2. Log in with the pharmacy owner account (or register a pharmacy account), complete its pharmacy profile, then have an administrator approve the pharmacy listing.
3. Use **Dashboard** for current MySQL-backed medicine, usable stock, low/out-of-stock, expiry, and pending-request statistics. Open **Medicine inventory** to add medicines with a category and minimum-stock threshold, then add batch number, expiry, quantity, and unit price.
4. As a customer, open the pharmacy directory and choose **Message pharmacy**. Select the pharmacy, enter the medicine name (matching a pharmacy listing), requested quantity, and a message.
5. The request page stores an availability result using that pharmacy's current unexpired stock. A request is private to the selected pharmacy and visible to its linked pharmacy admin; the inbox polls for new messages every 10 seconds.
6. The pharmacy owner replies with availability, a quoted price, and collection instructions. The customer sees the reply in **My messages** and receives an in-app notification. Customer message history is private to the signed-in customer.
7. Stock is not reserved or reduced when sending a request. After the sale/collection is actually confirmed, pharmacy staff select **Record confirmed dispensing**. This checks stock again and, in one database transaction, deducts quantity from earliest-expiring unexpired batches and writes stock-history and stock-movement records. If stock changed and is no longer sufficient, no quantity is deducted.
8. Use **Reports** to view and print/export inventory, low-stock, out-of-stock, expiry, stock-movement, and customer request/reply reports.

Existing pharmacy owner accounts are linked to their pharmacy by the schema import. To grant an additional staff login access to one pharmacy, first register a pharmacy account, then use an authorized MySQL admin account to create the staff relationship:

```sql
INSERT INTO pharmacy_admins (pharmacy_id, user_id, access_role)
VALUES (YOUR_PHARMACY_ID, YOUR_STAFF_USER_ID, 'staff');
```

Only users assigned to that pharmacy can access its dashboard, inventory, reports, and messages. The pharmacy owner alone can edit the pharmacy profile.

The app's in-app notifications are stored in MySQL and displayed in the customer message history/navigation. Email and SMS are not configured or sent.

### Workflow verification
For a manual end-to-end check, add a medicine named `Paracetamol` to the test pharmacy with a batch such as `DEMO-PARA-01`, expiry `2027-12-31`, quantity `20`, and price `25.00`.
- Request `5`: the customer should see **In Stock** and 20 available at request time.
- Request `25`: the customer should see **Insufficient** and 20 available.
- Send a request, then change stock before recording dispensing: sending the request must not change quantity. The pharmacy inbox should receive it within the next 10-second refresh.
- Reply with a price and collection instructions: the customer should see the reply in message history and a new in-app notification.
- Record confirmed dispensing of an eligible request: only then should the quantity decrease and a stock-history row be written. Repeat/insufficient dispensing must not deduct stock.
- Set a batch expiry date in the past: it must not count toward request availability or dispensing.

## Demo walkthrough
1. Open the homepage and search for `Paracetamol` or `Tumakuru`.
2. Click **Find pharmacies near my location** and allow browser location permission. On local development, use `http://localhost`, not an insecure LAN address, because geolocation generally requires HTTPS or localhost.
3. Click **Show on map** or **Get directions**.
4. Register a pharmacy-owner account and complete the Pharmacy panel. Add each medicine listing, then open **Add batch stock** under that medicine to enter its batch number, expiry, quantity, and price. The listing stays hidden until approved.
5. Log in as admin and approve the new pharmacy listing so it appears in public search results.
6. On the public directory, customers can see the pharmacy's listed medicines, usable batch quantity, stock status, and last-reported time. **Message pharmacy** starts the stock request workflow; **Call to confirm** opens a phone call.
7. Follow the pharmacy messaging and stock workflow above to test customer request submission, pharmacy receipt/reply, notifications, and confirmed dispensing.

## Important notes
- Demo pharmacies, phone numbers, coordinates, and medicine listings are sample data for testing. They are not verified real-world listings. Replace them with accurate, permissioned information before presenting the directory as live.
- Stock is pharmacy-reported, not a real-time inventory feed. Customers should use **Call to confirm** before travelling. Medicines without batch records are labeled as not reported; expired batches are not included in usable stock.
- Low-stock status uses the threshold in `config.php` (`LOW_STOCK_THRESHOLD`, default `5`).
- This is a college-project prototype, not a medical diagnosis or prescription service. Do not recommend medicines or doses automatically.
- Map distance is straight-line distance, not road distance or travel time. Directions open Google Maps search.
- The current version does not include OTP/email recovery, online payments, live pharmacy inventory integration, prescription uploads, or a routing API. These can be added as future enhancements.
- Before public hosting: enforce HTTPS, add rate limiting, configure secure session cookies, validate coordinates/price server-side, add privacy notices and consent, protect admin creation, and review applicable data-protection requirements.

## Project structure
```text
medimap_project/
├── index.php
├── login.php
├── register.php
├── logout.php
├── pharmacy.php
├── pharmacy_dashboard.php
├── pharmacy_messages.php
├── pharmacy_reports.php
├── messages.php
├── admin.php
├── config.php
├── schema.sql
├── README.md
└── assets/
    ├── app.js
    └── style.css
```
