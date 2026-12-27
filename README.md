# GoalSpace: Futsal Booking System

GoalSpace is a futsal court booking site. Players find a court, pick a time, and pay. Managers look after their own courts and their income. Admins run the whole platform. It is plain PHP with MySQL and vanilla JavaScript. No framework, no build step, no npm. It runs on XAMPP, on any regular PHP host, and even on an Android phone.

## The three roles

| Role | What they can do |
|------|------------------|
| **Admin** | Runs everything: users and roles, every court on the platform, every booking, settlements and payment history, walk-in bookings, announcements, legal pages, reviews, contact messages, and the revenue dashboard. |
| **Manager** | Owns their courts: add, edit, and delete courts with photos and a map pin, set prices and opening hours, block whole dates, confirm or cancel bookings, take walk-ins with slot holds, create promo codes, pay their subscription, and track income with PDF invoices. |
| **Player** | Books slots: browse and search courts, book a single slot or a weekly repeat, join a waitlist when a slot is full, pay online with eSewa or at the court with a QR code, reschedule or cancel, download receipts, review a visit, invite friends to a match, and manage notifications. |

## What it can do

**Booking engine**
- Hourly slots with a 5 minute hold, so two people cannot grab the same slot at once.
- Double bookings are blocked on the server, not just hidden in the browser.
- Weekly repeat bookings in one go.
- Waitlist for full slots. When someone cancels, the freed slot notifies everyone on the waitlist.
- Calendar export as an .ics file.

**Money**
- eSewa checkout, switchable between test and live in `.env`.
- Pay at the court, or scan a QR code and pay later.
- Printable receipts plus PDF receipts for players.
- Admin settlements and payment history, with overdue flags and reminders.
- Manager invoices as PDFs.

**Manager tools**
- Court editor with photos, map location, prices, and open and close times.
- Blocked dates mini calendar to close a court for whole days.
- Promo codes with usage caps, validity windows, and per code redemption history.
- Walk-in bookings and manual slot holds for cash customers.
- Subscription page: pay, leave a transaction reference, download invoices, renew. An overdue subscription hides the manager's courts from players.

**Admin tools**
- User management with role changes, activation, deletion, and CSV or Excel export.
- Platform wide bookings list with filters, bulk cancel, and export that respects the filters.
- Announcements to everyone or to one role, with recipient counts, a preview, and delivery history.
- Legal and CMS page editor with default content and a one click reset.
- Reviews moderation, contact messages, and a walk-in booking form.
- Dashboard with revenue stats and drill down links into the lists that produced them.

**Player extras**
- Favorites, match invitations with RSVP, and helpful votes on reviews.
- Settings split into account, notifications, and preferences.
- Security page for password and email changes, protected by OTP codes.
- Google sign in on top of the normal email and password login.

**Under the hood**
- Every page checks the role on the server before it does anything.
- CSRF tokens, security headers, bcrypt password hashing, and login throttling with lockouts.
- Emails go through a queue so pages never wait on SMTP. `tools/queue_worker.php` drains it.
- CSV and Excel export with no extra libraries, and hand written PDF generation.
- Leaflet map with a server side place search proxy, so API keys never reach the browser.
- Photos are converted to WebP on upload.
- Mobile first: a bottom navigation bar on phones, with landscape aware spacing.

## Run it locally

Any PHP and MySQL setup works. The common paths:

**XAMPP (Windows)**
1. Copy the `futsal` folder into `htdocs`.
2. Start Apache and MySQL.
3. Open phpMyAdmin, create a database, and import `database.sql`.
4. Copy `.env.example` to `.env` and fill in your database credentials. SMTP, Google, and eSewa are optional.
5. Copy `config/db.example.php` to `config/db.php`.
6. Visit `http://localhost/futsal`.

**Any PHP host**
Same steps, just point your virtual host's document root at the project folder.

**On an Android phone (Termux)**
```bash
pkg install php mariadb
mysql -e "CREATE DATABASE futsal_booking"
mysql futsal_booking < database.sql
# fill in .env, then:
bash start-server.sh
```
The script starts MariaDB and a PHP server on port 8080. Open `http://localhost:8080` in your phone browser.

## Seeded logins

Importing `database.sql` gives you three test accounts, all with the password `password123`:

| Role | Email |
|------|-------|
| Admin | admin@futsal.com |
| Manager | manager@futsal.com |
| Player | john@example.com |

Change these passwords after your first login. Everything works without SMTP, Google, and eSewa credentials. Those only power the optional integrations.

## Project structure

```
futsal/
├── index.php            Home page
├── database.sql         Schema and seed data (start here)
├── .env.example         Config template: database, SMTP, Google, eSewa
├── config/              env loader, db.php, mail settings
├── includes/            header, footer, functions, view templates
│   ├── lib/             auth, notify, exports, holds, security, list tools
│   └── views/           shared view partials
├── assets/              css, javascript modules, leaflet
├── ajax/                search suggest, place search proxy, favorites, RSVP, review votes
├── auth/                Google OAuth callback
├── pages/               player pages: book, courts, ground, receipts, settings, OTP flows
├── admin/               15 pages: dashboard, users, grounds, bookings, settlements, walkin, announce, pages editor
├── manager/             10 pages: dashboard, grounds, bookings, promos, walkin, subscription
├── tools/               system check, queue worker, cron helpers, migrations
├── deploy/              InfinityFree guide, FTP uploader, host specific SQL
├── uploads/             images land here (gitignored, keep the folder)
└── start-server.sh      MariaDB and PHP server for phone development
```

## Tools worth knowing

- `tools/system_check.php` checks the PHP version, extensions, config, and tables. Pages link to it when something is missing.
- `tools/queue_worker.php` sends queued emails. Run it from cron every few minutes, with `--limit=100` to cap a run.
- `tools/auto_cancel_unpaid.php` frees slots when payment never arrived.
- `tools/send_reminders.php` sends booking reminders.
- `tools/backup_db.php` writes a timestamped MySQL dump into `backups/` (CLI only).
- `tools/migrate.php`, `tools/migrate_v2.php`, and `tools/migrate_v3.php` upgrade older live databases. Run `php tools/migrate_v3.php` after deploying to add the latest booking, refund, and list-page schema changes.

## Deploying

`deploy/README-DEPLOY.md` walks through hosting on InfinityFree, a free host, including the `database_infinityfree.sql` variant and an FTP upload helper. Any host with PHP and MySQL works, as long as `uploads/` stays writable.

## Docs

- `deploy/README-DEPLOY.md`: the InfinityFree hosting walkthrough.
- `tools/system_check.php`: live PHP/extension/config/table health check.

## Local demo checklist

- Start Apache and MySQL (or run `php -S 127.0.0.1:8081 router.php`).
- Open `http://localhost/futsal/` and confirm the home, courts, and login pages load.
- Use a seeded player/manager account for the walkthrough.
- Reset `login_count` before presenting so OTP prompts do not interrupt the flow.