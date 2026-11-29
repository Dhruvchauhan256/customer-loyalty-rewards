# VeroBox Rewards — User Guide

This guide covers standard workflows for both **Customers** and **Administrators** in VeroBox Rewards.

> **Demo / Initial Accounts:** No passwords are published in documentation. For local testing, run `php sql/seed.php` and sign in using the accounts created by your local `.env` / seed configuration, or register a new customer account from the registration page.

---

## Customer Guide

### 1. Registration and Sign-In
1. Open `/register.php` to create a customer account (full name, email, phone, and password).
2. Sign in at `/login.php`.
3. After signing in, you are redirected to `/customer/dashboard.php`.

### 2. Claiming a Product Box Code
1. Navigate to **Claim Box Code** (`/customer/claim.php`).
2. Enter the unique **box code** printed on your product packaging (e.g., `VBX-...`) and purchase details.
3. Upload a clear receipt image (`.jpg`, `.png`, `.webp`, or `.pdf` depending on allowed upload rules) when prompted.
4. Submit the claim. Duplicate, already-claimed, expired, or invalid box codes are rejected automatically and logged for fraud review.
5. Track claim status (`pending`, `approved`, `rejected`) on **My Claims** (`/customer/claims.php`).

### 3. Loyalty Points & Ledger
- Points are credited only after a purchase claim is **approved** (or via verified admin adjustment).
- View your current balance and itemized credit/debit history on **Points History** (`/customer/points.php`).

### 4. Browsing & Redeeming Rewards
1. Open **Rewards Catalog** (`/customer/rewards.php`) to browse active rewards, point costs, and stock availability.
2. Select a reward and submit a redemption request (along with any required delivery details).
3. Points are deducted safely within a database transaction. If an admin rejects a pending redemption, points are refunded automatically.
4. Track redemption fulfillment (`pending`, `approved`, `dispatched`, `completed`, `rejected`) on **My Redemptions** (`/customer/redemptions.php`).

### 5. Notifications, Profile & Support
- **Notifications** (`/customer/notifications.php`): View in-app updates for claim decisions, point credits, reward fulfillment, and support replies, and mark items as read.
- **Profile & Password** (`/customer/profile.php`): Update contact information and change your password.
- **Support Tickets** (`/customer/support.php`): Submit a support ticket (Account, Purchase Claim, Points, Rewards, Technical Issue, Other) with priority (`Low`, `Medium`, `High`), view your ticket conversation history, and reply to open/in-progress tickets.

---

## Administrator Guide

Sign in via `/login.php` with an `admin` role account to access `/admin/dashboard.php`.

### 1. Admin Dashboard
- `/admin/dashboard.php` provides real-time KPIs: total customers, pending claims, pending redemptions, open support tickets, fraud alerts, and recent activity.

### 2. Products, Batches & Box Codes
- **Products** (`/admin/products.php`): Create and manage eligible products, SKUs, point values, and active status.
- **Batches & Box Codes** (`/admin/batches.php`): Create manufacturing batches and generate unique cryptographically random box codes (`product_codes`), filter by status, or export/print batch codes.

### 3. Reviewing Purchase Claims & Fraud Alerts
- **Purchase Claims** (`/admin/claims.php`): Filter pending/approved/rejected claims, inspect uploaded receipts securely via the authenticated receipt viewer, and approve or reject with notes. Approving a claim credits loyalty points atomically.
- **Fraud Alerts** (`/admin/fraud.php`): Review repeated failed claim attempts, duplicate/suspicious submissions, and resolve or dismiss alerts.

### 4. Customer Management
- **Customers** (`/admin/customers.php`): Search customers, inspect balances/activity, and activate or suspend customer accounts. Suspended customers are immediately blocked from active sessions.

### 5. Rewards & Redemption Fulfillment
- **Rewards** (`/admin/rewards.php`): Create rewards, set point costs, manage stock quantities, and toggle availability.
- **Redemptions** (`/admin/redemptions.php`): Approve or reject pending redemptions (rejections refund points atomically), and advance approved redemptions to `dispatched` and `completed`.

### 6. Reports & CSV Exports
- **Reports** (`/admin/reports.php`): Filter analytics by date range, product, and status across claims, revenue/purchase activity, customer growth, points earned/redeemed, and redemption fulfillment.
- Export filtered reports to CSV with built-in spreadsheet formula-injection neutralization.

### 7. Support Tickets & Notifications
- **Support Management** (`/admin/support.php`): Search/filter customer tickets, post replies, and update ticket statuses (`Open`, `In Progress`, `Resolved`, `Closed`) with transactional audit logging and customer notifications.
- **Notifications** (`/admin/notifications.php`): Inspect notification delivery and email outbox status.
