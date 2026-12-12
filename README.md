# CampusGlide

A web-based fleet management system for NVSU's motor pool, built as a capstone project.

> ⚠️ **Work in progress.** This README is updated as development continues.

## Overview

CampusGlide digitizes the request, scheduling, and approval workflow for university-owned vehicles, replacing the manual Trip Ticket process. It covers vehicle requests, vehicle-driver allocation, trip scheduling, driver trip progress, shared rides, maintenance monitoring, and reports.

## Roles

| Role | Key | What they can do |
|---|---|---|
| **Super Admin** | `super_admin` | Everything an Admin can do, plus user and role management, Audit Log (view and print), Backup & Restore, and adding, editing or removing vehicles. Only one Super Admin exists at a time. |
| **Admin** | `administrator` | Approve or disapprove vehicle requests, direct (on-site) bookings, allocate and reassign trips, decide Date Change Requests, maintenance, Reports, and Shared With Me. |
| **Staff** | `staff` | Allocate requests an Admin already approved, reassign trips (vehicle, driver and date), decide Date Change Requests, mark trips as shared rides, view the Trip Schedule, and print or send trip tickets. Staff cannot approve vehicle requests. |
| **Driver** | `driver` | See the trips assigned to them (My Trips, My Trip Calendar) and record each step of a trip (departed, arrived, back on campus, finished). |
| **Faculty / Requester** | `faculty` | Submit and track their own vehicle requests, request date changes, and follow their trips, including the driver's latest status. |

On an existing installation, bootstrap a Super Admin from an active Admin account through the server CLI before using governance pages: `php artisan users:promote-super-admin admin@example.edu`. The bootstrap event is written to Audit Logs as a system action; ongoing account and role changes are recorded there as well.

Admin and Super Admin roles cannot be assigned during account creation or ordinary account edits. A Super Admin can transfer either role from User Management after re-entering their password; the outgoing holder is downgraded to Staff or deactivated, and all of their sessions are revoked. Transfer details are retained in Audit Logs.

## Modules

Sidebar order for Admins: Dashboard › Vehicle Requests › Allocations › Trip Schedule › Date Change Requests › Maintenance › Shared With Me › Reports. Super Admins also see Users, Audit Log, and Backup & Restore.

| Module | What it covers | Status |
|---|---|---|
| Auth / RBAC | Username sign-in, role-based pages and API routes | ✅ Working |
| Vehicle Requests | Submit, edit, approve or disapprove requests; direct (on-site) bookings | ✅ Working |
| Vehicle-Driver Allocation | Allocate approved requests, reassign, conflict checks, fleet availability, shared rides, print or send trip tickets | ✅ Working |
| Trip Scheduling | Month, week, and list views of trips; trip details with driver progress | ✅ Working |
| Date Change Requests | Faculty request changes; Admins and Staff approve or disapprove before the deadline | ✅ Working |
| Driver Trip Progress | Drivers record each step of a trip on My Trips | ✅ Working |
| Maintenance Monitoring | Maintenance records, preventive checklists, overdue and upcoming work | ✅ Working |
| Shared With Me | Inbox for trip requests and reports other administrators send you | ✅ Working |
| Reports | Trip activity and maintenance reports to print or send | ✅ Working |
| Audit Log | Account and fleet activity (Super Admin), printable | ✅ Working |
| Backup & Restore | Encrypted database backups (Super Admin) | ✅ Working |

### How the main features work

**Filters.** The work pages (Vehicle Requests, Allocations, Trip Schedule, Date Change Requests, Maintenance) share one filter layout: search, trip type, status, and vehicle or driver where it applies. Month and year ranges appear only where you look back over a period: Reports, Audit Log, and the faculty My Trip Schedule. Every page uses the same vehicle list and the same vehicle label ("Toyota Vios · AEF 6098"); removed vehicles do not appear in any list.

**Shared With Me.** When an administrator sends a trip request (from Allocations) or a report (from Reports), it lands in the recipient's Shared With Me page. There are two tabs, *Trip requests* and *Reports*. The sidebar badge counts items not opened yet, and unopened items are tagged **New**. Opening an item marks it read; **Remove** only hides it from your own inbox.

**Reports.** There are two tabs:
- *Trip activity*: trips with totals for trips in results, completed trips, and completed mileage.
- *Maintenance*: maintenance records with totals for records, completed records, and completed cost.

Both tabs filter by month and year range, and each has **Print / Send**. A report sent to another administrator opens on the right tab with the sender's filters applied. The Audit Log has its own print-only report, because only the Super Admin may read audit logs.

**Driver trip progress (My Trips).** Each trip is a card. Ongoing trips come first, then upcoming trips (soonest first), then completed trips. The card's *Trip progress* tracker shows the steps already recorded, the current step, and what comes next.

```
Departed campus → Arrived at destination → Trip finished
                        │
                        ├─ Staying with passengers (multi-day) → Returning to campus or Trip finished
                        └─ Returning to campus (enter pickup time) → Back on campus
                               → Leaving to pick up passengers → Trip finished
```

- **Departed campus** can be recorded from the trip day onward.
- Between **Back on campus** and the planned pickup, the vehicle and driver are free. Other trips can be booked in that *free window*, and the driver's trip card lists them.
- A trip with no recorded steps is completed automatically after its end time (`trips:complete-finished`).

**Shared rides.** On Allocations, **Share** marks a scheduled or ongoing trip as shareable along a route (Admins manage routes with **Routes**). Approved requests heading the same way can then ride along on the going leg, the return leg, or both. Riders, their stops, and the seats left are shown in the trip details and on My Trips.

## Tech Stack

- **Frontend:** Vue 3 + Vite, Pinia, Vue Router, Tailwind CSS
- **Backend:** Laravel 12 + Sanctum
- **Database:** MySQL / MariaDB (XAMPP)

## Getting Started

### Prerequisites

- PHP 8.x and Composer
- Node.js and npm
- MySQL or MariaDB (for example XAMPP)

### Backend Setup

```bash
cd backend
composer install
cp .env.example .env
php artisan key:generate
```

`.env.example` defaults to SQLite. Point it at MySQL in `backend/.env`:

```env
DB_CONNECTION=mysql
DB_HOST=127.0.0.1
DB_PORT=3306
DB_DATABASE=campusglide_db
DB_USERNAME=root
DB_PASSWORD=
```

Then create the tables, load the sample data, and start the API:

```bash
php artisan migrate --seed
php artisan serve
```

Run `php artisan migrate` again whenever you pull changes that add migrations.

### Frontend Setup

```bash
cd frontend
npm install
npm run dev
```

The app runs at `http://localhost:5173`.

### Scheduled tasks

Some features need Laravel's scheduler. For local development, keep this running in a separate terminal:

```bash
cd backend
php artisan schedule:work
```

In production, run `php artisan schedule:run` every minute (cron or Windows Task Scheduler).

| Command | When | What it does |
|---|---|---|
| `trips:complete-finished` | Every minute | Marks trips completed after their scheduled return time |
| `backups:create` | Daily, 2:00 AM | Creates an encrypted database backup |
| `users:process-deletions` | Daily | Anonymizes accounts whose 30-day deletion period has ended |

## Sample Accounts

`php artisan migrate --seed` creates sample accounts. Everyone signs in with a **username**, and every seeded password is `password`.

| Role | Username(s) |
|---|---|
| Super Admin | `superadmin` |
| Admin | `tony.basatan`, `jayson.pimentel` |
| Staff | `reonel.makil` |
| Faculty | `wilfredo.dumale` (University President) and others |
| Driver | `juan.reyes`, `pedro.bautista`, `carlos.mendoza`, `ernesto.villanueva`, `rolando.dizon`, `armando.cabrera` |

- Driver accounts are created in `DriverSeeder`, together with each driver's profile, not in `UserSeeder`.
- `UatTesterSeeder` adds spare staff and faculty accounts so several testers can work at the same time.
- `ernesto.villanueva` has an ongoing trip with a free window, which is useful for trying the driver flow.

Change these passwords before deploying anywhere other than a local machine.

## Database Backup and Restore

- The Super Admin **Backup & Restore** page can create and download encrypted MySQL/MariaDB database backups.
- A backup also runs daily at 2:00 AM, and backups older than 14 days are removed. This needs the scheduler (see *Scheduled tasks*).
- Backups are stored under Laravel's private `storage/app/private/system-backups` directory and encrypted with `APP_KEY`.
  - A `.backup.gz.enc` file is unreadable text in an editor; only the app can open it, using the same `APP_KEY`.
  - Keep the app key protected and unchanged. If it changes, existing backups can no longer be restored.
  - Copy important backups off the server.
- New backups use Laravel's configured PHP MySQL/MariaDB connection to capture and restore tables, views, triggers, routines, and data. The MySQL command-line clients are not needed for new `.backup.gz.enc` files.
- To restore in the web interface, select a backup, click **Restore**, and type `RESTORE` to confirm.
  - The restore runs immediately in the request, enters maintenance mode, and creates a safety backup before replacing the database. No queue worker is required.
  - Keep the page open; large restores may exceed web-server or proxy request timeouts.
  - Native restores remove database-specific view definers and update legacy driver views to use the current `users.driver_id` relationship. Other views that still cannot be recreated are skipped and reported as warnings; other database objects and data continue restoring.
  - Other restore failures leave the app in maintenance mode for inspection.
- The CLI command `php artisan backups:restore <backup-filename> --force` remains available for server-side recovery.
- Older `.sql.gz.enc` backups remain supported through the MySQL `mysql` command-line client. On Windows, the app checks the default XAMPP path (`C:/xampp/mysql/bin`); otherwise add `mysql` to `PATH` or set `MYSQL_BINARY` in `backend/.env`.
- `SYSTEM_BACKUP_RETENTION_DAYS` and `SYSTEM_BACKUP_TIMEOUT` can also be configured.

## Testing

Backend tests run on an in-memory SQLite database (see `backend/phpunit.xml`), so PHP needs the `pdo_sqlite` extension. In XAMPP, enable `extension=pdo_sqlite` and `extension=sqlite3` in `php.ini`.

```bash
cd backend
php artisan test
```

To check that the frontend compiles:

```bash
cd frontend
npm run build
```

Manual test notes for recent UI changes are in [`CAMPUSGLIDE-IMPROVEMENTS-TESTING.md`](CAMPUSGLIDE-IMPROVEMENTS-TESTING.md).

## Branching Strategy

- `main`: stable, release-ready code
- `develop`: integration branch for all in-progress module work
- `feature/<module>-<layer>`: individual work branches (for example `feature/vehicle-request-backend`)

**Workflow:** branch off `develop` → commit your work → push → open a PR into `develop`. Never push directly to `main`.

## API Documentation

Not written yet. The API routes are defined in `backend/routes/api.php`; run `php artisan route:list --path=api` in `backend` to list them.

## Team

| Name | Module(s) |
|---|---|
| Keen Potter H. Ngamoy | Vehicle Request |
| Erick Justine T. Garcia | Trip Scheduling |
| Xyrylle M. Molina | Maintenance Monitoring |
| Evangeline N. Cosep | Vehicle-Driver Allocation |

## TODO

- [ ] Finalize API documentation for all modules
- [ ] Add database schema diagram
- [ ] Add deployment instructions
