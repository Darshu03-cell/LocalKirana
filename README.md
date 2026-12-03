# Local Kirana Management Website

A multi-role kirana (neighbourhood grocery) management platform, built as a plain
**PHP + HTML** application — no build step, no Node/npm required.

Originally a Figma Make React/Vite prototype, it was converted to server-rendered PHP.

## Features

- **Customer landing** (`index.php`) — hero, nearby stores, product grid with search,
  and a session-based shopping cart (`cart.php`), checkout (`checkout.php`),
  delivery-address profile (`profile.php`) and order tracking / cancel (`orders.php`).
- **Login / sign-up** (`login.php`) — customers use Firebase phone OTP only; vendor,
  supplier and delivery accounts use email/password with email-OTP sign-up. Admin and
  superadmin access remains role-specific. PHP sessions are established only after
  customer ID tokens are verified server-side. The separate admin entry page is
  `admin-login.php`; it links to both admin roles.
- **Role dashboards** with tabbed navigation, stat cards, tables and charts:
  - `vendor.php`     — dashboard, products, orders, analytics, settings
  - `admin.php`      — dashboard, vendors, suppliers, delivery, customers, analytics
  - `supplier.php`   — dashboard, products, orders, vendors
  - `delivery.php`   — dashboard, active, completed, earnings
  - `superadmin.php` — overview, all orders (click any order for a full detail card,
    with status + payment control), return requests (approve / reject / refund), customers

Data is stored in a **SQLite database** at `data/localkirana.sqlite` (a single
portable file — copy it to back up or move the app). Tables are created
automatically on first run. Passwords are hashed. Nothing is seeded: the app
starts empty and fills up from real sign-ups and actions.

Tailwind (Play CDN), Lucide icons and Chart.js are loaded from CDNs, so an internet
connection is needed for full styling; the pages still render without it.

## Business account email OTP setup

Vendor, Supplier and Delivery sign-ups require a six-digit email code.
The code expires after 10 minutes, is limited to five verification attempts, and
can be resent once per minute. Account and role-specific records are created only
after the code is verified. First-time Admin/Super Admin registration remains
outside this OTP flow.

The app uses PHP's built-in `mail()` transport. Configure PHP/Hostinger to send mail
and set `SIGNUP_OTP_FROM_EMAIL` to a valid sender address. For GitHub deployment,
add that value as a repository Actions secret with the same name; the workflow
writes it to the ignored `includes/config.local.php` at deploy time. For local
development, set the environment variable or copy `includes/config.sample.php` to
`includes/config.local.php`. PHP `mail()` returning success only means the message
was accepted by the configured mail transport; verify actual delivery and sender
domain authentication (SPF/DKIM) with the hosting provider.

## Customer Firebase Phone Auth setup

Customer accounts use Firebase Phone Authentication and SMS OTP; there is no
customer email/password fallback. Until Firebase is configured, the customer login
page displays a setup-required state and does not send SMS. After a successful OTP,
the PHP server validates the Firebase ID token with Google's official Identity
Toolkit `accounts:lookup` endpoint before creating or restoring a local customer
session. A phone number that matches an unverified legacy customer record is not
automatically linked; that account requires support-assisted review.

Set these project **web app configuration** values in the PHP hosting environment,
or in the ignored `includes/config.local.php` file for local development. For
GitHub Actions deployment, add them as repository **Variables** (not secrets are
required for these public Firebase Web SDK identifiers) using the exact names
below; the deploy workflow copies them into the ignored server config:

```text
FIREBASE_WEB_API_KEY
FIREBASE_AUTH_DOMAIN
FIREBASE_PROJECT_ID
FIREBASE_APP_ID
```

In Firebase Console, create/select a Web app and enable **Authentication → Sign-in
method → Phone**. Add the exact production hostname (and any development hostname)
under **Authentication → Settings → Authorized domains**. Confirm the project's
SMS billing/usage requirements and configure SMS region policies. Use Firebase's
fictional test phone numbers/codes for non-delivery tests; do not use a real number
unless you intend to send an SMS. These web configuration values identify the
Firebase project and are not service-account credentials; never add service-account
keys or private credentials to the repository or browser code.

Firebase public configuration is passed from PHP to the page only when all required
fields are present. No Firebase project is configured by default, so real customer
phone login remains unavailable until the owner completes this setup.

## Walkthrough deck

The [compact Local Kirana review walkthrough](./LocalKirana-App-Walkthrough-Review-Compact-2026-11-24.pptx)
covers the six user roles, navigation, permissions, order flow, business rules,
known gaps, proposed workflows and a draft delivery schedule in 17 slides.
Screenshots use synthetic demo records, and each slide includes presenter notes.

## Project layout

```
index.php, login.php, logout.php                             # entry / auth
cart.php, cart-action.php, checkout.php, profile.php, orders.php   # customer flow
actions.php                                                   # central POST dispatcher (PRG)
vendor.php, admin.php, supplier.php, delivery.php, superadmin.php  # role dashboards
includes/   db.php (SQLite + schema), store.php (data access), accounts.php (logins),
            signup_otp.php (email sign-up verification),
            init.php (session/auth/cart), data.php (categories), dashboard.php (shell)
partials/   head.php (<head> + CDNs), foot.php
data/       localkirana.sqlite  (the database — git-ignored, created at runtime)
uploads/    vendor-uploaded product images (git-ignored, created at runtime)
```

Vendors can **upload a product image** (JPG/PNG/WebP/GIF, up to 3 MB) when adding or
editing a product; files are stored under `uploads/` and referenced from the database.

## Running the code

Any PHP 8+ runtime works. With PHP's built-in server:

```bash
php -S localhost:8000
```

On this machine PHP ships with XAMPP, so:

```bash
"C:\xampp\php\php.exe" -S localhost:8000
```

Then open **http://localhost:8000/**.

You can also drop the folder into XAMPP's `htdocs\` and browse via Apache at
`http://localhost/LocalKirana/`.

## Accounts

There are no seeded logins — the app starts empty. Customers sign in with a verified
phone number after Firebase is configured. Business roles pick their role tab and
choose **Sign Up**; passwords are hashed and stored in SQLite, so the same account
works on later runs (until `data/localkirana.sqlite` is deleted).

## License

Copyright © 2026 **ME-RIISE Foundation**. All rights reserved.
See [LICENSE](LICENSE) for the full terms.
