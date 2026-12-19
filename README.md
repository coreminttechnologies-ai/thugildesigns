# Thugil Designs store

The complete Thugil Designs storefront with direct website checkout, a server-side admin dashboard, and automatic order alerts. Supabase PostgreSQL is the database. Customer WhatsApp messaging is not required to submit an order.

## Architecture

- Existing responsive HTML/CSS/JavaScript storefront with products, cart, checkout and customer order history.
- PHP 8.2+ API calculates order prices and validates stock on the server, uses a server session for admin access, and stores orders transactionally in Supabase.
- Private PostgreSQL schema, one row per order, unique checkout request ID, and database-backed notification state. The browser does not receive database credentials or public access to the order table.
- The admin Orders and Alerts views refresh about every three seconds. Configured SMTP, WhatsApp Business Cloud API and Web Push deliveries are attempted after commit. A cron worker retries failed delivery.
- No service-role key, third-party notification credential, customer order exports or production configuration belongs in Git.

## Quick deployment

1. The production Supabase schema, restricted role and original catalog were prepared. For a new database only, apply the migrations in `supabase/migrations/` in order. Activate the prepared `thugil_app` role with a unique password when deploying the PHP backend (see **HOSTING-STEPS.txt**).
2. Deploy this repository to PHP hosting with HTTPS, PHP 8.2+, PDO PostgreSQL, and outbound access to Supabase. This is **not** a GitHub Pages-only website; the PHP API must run on a server.
3. Copy `config.example.php` to `thugil-config.php` **outside public_html**, configure the database Session pooler/direct connection, SSL root certificate, and unique initial admin password. Never commit the filled file.
4. Use `php server/database-check.php` to verify access, then open `https://YOUR-DOMAIN/#admin`, log in, and test checkout from another browser.
5. Configure the optional owner alert providers and retry cron as described in **HOSTING-STEPS.txt**.

## Operational checks

- A CI workflow is included for PHP syntax, JS syntax, the SQL migration, private schema privileges and database integration against an **ephemeral PostgreSQL test instance**. It will run after being pushed to GitHub.
- `php server/smoke-test.php` tests checkout logic in memory without submitting live orders.
- `php server/database-check.php` verifies the database and initializes the seed catalog if necessary.
- `server/integration-test.php` is for an isolated test database only; never execute it on production.
- Preserve any older local order records or the older JSON database before switching. The new deployment does not silently migrate or overwrite old customer data. Ask for a controlled migration if needed.

See HOSTING-STEPS.txt for the full setup and verification checklist.
