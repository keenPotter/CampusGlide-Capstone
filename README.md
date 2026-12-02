# CampusGlide

A web-based fleet management system for NVSU's motor pool, built as a capstone project.

> ⚠️ **Work in progress** — this README will be updated as development continues.

## Overview

CampusGlide digitizes the request, scheduling, and approval workflow for university-owned vehicles, replacing the manual Trip Ticket process. It covers vehicle requests, trip scheduling, maintenance monitoring, and vehicle-driver allocation.

## Roles

- **Super Admin** (`super_admin`): system governance, user/role management, and audit-log access. Backup and restore is planned but is not available yet.
- **Admin** (`administrator`): motorpool approvals, fleet and allocation management, schedules, and printable trip tickets.
- **Staff** (`staff`): add/edit fleet records, allocate already-approved requests, view schedules, and print trip tickets; cannot approve requests or date changes.
- **Driver** (`driver`): view only trips assigned to the linked fleet driver profile.
- **Faculty / Requester** (`faculty`): submit and track their own vehicle and date-change requests and view their trips.

On an existing installation, bootstrap a Super Admin from an active Admin account through the server CLI before using governance pages: `php artisan users:promote-super-admin admin@example.edu`. The bootstrap event is written to Audit Logs as a system action; ongoing account and role changes are recorded there as well.

Admin and Super Admin roles cannot be assigned during account creation or ordinary account edits. A Super Admin can transfer either role from User Management after re-entering their password; the outgoing holder is downgraded to Staff or deactivated, and all of their sessions are revoked. Transfer details are retained in Audit Logs.

Run `php artisan migrate` from the backend directory after deploying the role-transfer changes to add the audit metadata schema.

## Tech Stack

- **Frontend:** Vue.js + Vite, Tailwind CSS
- **Backend:** Laravel + Sanctum
- **Database:** MySQL

## Modules

| Module | Description | Status |
|---|---|---|
| Auth / RBAC / Vehicle Request | Login, role-based access, vehicle request submission & approval | 🔧 In progress |
| Trip Scheduling | Scheduling approved trips | 🔧 In progress |
| Maintenance Monitoring | Vehicle maintenance tracking | ⏳ Not started |
| Vehicle-Driver Allocation | Assigning vehicles/drivers to approved trips | ⏳ Not started |

## Getting Started

### Prerequisites

- PHP 8.x, Composer
- Node.js, npm
- MySQL

### Backend Setup

```bash
cd backend
composer install
cp .env.example .env
php artisan key:generate
php artisan migrate
php artisan serve
```

### Frontend Setup

```bash
cd frontend
npm install
npm run dev
```

## Branching Strategy

- `main` — stable, release-ready code
- `develop` — integration branch for all in-progress module work
- `feature/<module>-<layer>` — individual work branches (e.g. `feature/vehicle-request-backend`)

**Workflow:** branch off `develop` → commit your work → push → open a PR into `develop`. Never push directly to `main`.

## API Documentation

API contract templates are located in `docs/api/`.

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
- [ ] Add testing instructions
