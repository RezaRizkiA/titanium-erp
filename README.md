# Titanium ERP

[![Tests](https://github.com/RezaRizkiA/titanium-erp/actions/workflows/tests.yml/badge.svg)](https://github.com/RezaRizkiA/titanium-erp/actions/workflows/tests.yml)
[![Lint](https://github.com/RezaRizkiA/titanium-erp/actions/workflows/lint.yml/badge.svg)](https://github.com/RezaRizkiA/titanium-erp/actions/workflows/lint.yml)
![PHP 8.2+](https://img.shields.io/badge/PHP-8.2%2B-777BB4?logo=php&logoColor=white)
![Laravel 12](https://img.shields.io/badge/Laravel-12-FF2D20?logo=laravel&logoColor=white)
![Vue 3](https://img.shields.io/badge/Vue-3-4FC08D?logo=vuedotjs&logoColor=white)
![PostgreSQL 16](https://img.shields.io/badge/PostgreSQL-16%2B-4169E1?logo=postgresql&logoColor=white)
![License: MIT](https://img.shields.io/badge/License-MIT-blue.svg)

A production-grade portfolio and reference **internal ERP system** modeling **PT Titanium Jaya Distribusi**, a B2B wholesale/trading distribution company operating multiple warehouses.

[Overview](#overview) • [Roadmap](#5-module-mvp-roadmap) • [Features](#implemented-features-module-1) • [Tech Stack](#tech-stack) • [Architecture](#project-architecture--key-invariants) • [Getting Started](#getting-started) • [Demo Accounts](#demo-accounts--quick-walkthrough) • [Testing & CI](#testing-code-quality--ci)

---

## Overview

Titanium ERP is designed as a **Single-Company Internal ERP** (non-SaaS): all operational users, roles, and future warehouses belong to one organization with no multi-tenant `company_id` isolation. The project is built strictly **one module at a time** using a spec-driven, TDD workflow (PRD Spec → Implementation Plan → PHPUnit RED→GREEN → Code Review).

**Explicitly Out of MVP Scope:**
- Multi-tenant SaaS, subscriptions, or billing
- HR & Payroll management
- Full double-entry General Ledger accounting (MVP tracks operational AP/AR and inventory valuation only)
- Retail barcode POS cashier screens

---

## 5-Module MVP Roadmap

| Module | Scope | Status | Documentation |
| :--- | :--- | :---: | :--- |
| **Module 1** | Core Foundation, RBAC, Company Profile & Forensic Audit Log | Completed & Verified | [PRD Spec](docs/specs/2026-12-22-module-1-core-foundation-design.md) |
| **Module 2** | Master Data & Catalog (Warehouses, Categories, UoM, Products, Suppliers, Customers) | Planned | — |
| **Module 3** | Inventory & Immutable Stock Ledger (Balances, Transfers, Opname, Stock Card) | Planned | — |
| **Module 4** | Procurement / Procure-to-Pay (PO → Approval → Goods Receipt → Supplier AP) | Planned | — |
| **Module 5** | Sales / Order-to-Cash & Executive Dashboard (SO → Delivery Order → Invoice & AR) | Planned | — |

---

## Implemented Features (Module 1)

### 1. Hardened Internal Authentication
- `/` redirects automatically to `/dashboard` (authenticated) or `/login` (guest).
- Public self-registration (`/register`) and self-account deletion (`DELETE /settings/profile`) are permanently disabled.
- `EnsureUserIsActive` middleware immediately logs out, invalidates sessions, and redirects any user deactivated mid-session to `/login`.
- Inactive accounts (`is_active = false`) cannot log in, cannot request SMTP password reset links, and cannot replay previously issued reset tokens.
- Email addresses are normalized to lowercase across input validation, Eloquent mutators, and authentication lookups (preventing PostgreSQL case-sensitivity issues).

### 2. Staff Lifecycle & Anti-Lockout Protections
- Non-destructive staff management (`/admin/users`): accounts are **never** hard-deleted or soft-deleted so historical foreign keys and audit trails stay intact. Access is revoked solely via `is_active`.
- Search, role/status filtering, and 15/page pagination.
- Temporary password onboarding & admin reset with a generator/copy helper: accounts flagged `must_change_password = true` keep normal app access and display a persistent `TemporaryPasswordBanner` until they update their password via `/settings/password` (`different:current_password`) or complete an SMTP reset.
- Atomic row-locked (`DB::transaction` + `lockForUpdate`) **anti-lockout** rules block self-deactivation and any role change or deactivation that would leave `0` active `Super Admin` accounts.
- **Delegated-permission escalation guards:** non-`Super Admin` users delegated `users.create` or `users.update` cannot create, promote, edit, deactivate, or reset the password of any `Super Admin` account.

### 3. Role & Permission Matrix (RBAC)
- Powered by `spatie/laravel-permission` ^8.0 with **exactly 1 Role per user** (`syncRoles`).
- `Super Admin` bypasses permission checks via `Gate::before` and is immutable in the UI and backend.
- 6 protected **System Roles** (`is_system = true`) cannot be renamed or deleted; **Custom Roles** can be created, edited, and deleted only when assigned to `0` users (active or inactive), protected by row-level locking.
- Immediate permission cache invalidation (`forgetCachedPermissions()`) ensures role edits take effect on the very next request.

#### Default System Role Matrix (Module 1)

| Permission | Super Admin | Operational Manager | Purchasing | Warehouse | Sales | Finance |
| :--- | :---: | :---: | :---: | :---: | :---: | :---: |
| `users.view` | ✅ | ✅ | — | — | — | — |
| `users.create` | ✅ | — | — | — | — | — |
| `users.update` | ✅ | — | — | — | — | — |
| `roles.view` | ✅ | ✅ | — | — | — | — |
| `roles.manage` | ✅ | — | — | — | — | — |
| `company-profile.view` | ✅ | ✅ | — | — | — | ✅ |
| `company-profile.update` | ✅ | — | — | — | — | — |
| `audit-logs.view` | ✅ | ✅ | — | — | — | — |

### 4. Company Profile & Live Sidebar Branding
- Singleton company record (`/admin/company-profile`) with `currency_code` server-locked to `IDR`.
- Validated logo upload (`jpg`, `jpeg`, `png`, `webp`, max 2 MB; rejects `.pdf`, `.svg`, and oversized files) with preview and removal.
- Transactional DB updates with automatic cleanup of replaced, removed, or orphaned files on the `public` disk (and `store() === false` failure protection).
- Read-only Inertia shared `company` prop updates the top-left sidebar logo and company name in real time.

### 5. Read-Only Forensic Audit Log Viewer
- Powered by `spatie/laravel-activitylog` ^5.0 at `/admin/audit-logs`.
- **100% read-only** — zero update or delete routes or UI actions, even for `Super Admin`.
- Automatically captures HTTP `ip_address` and `user_agent` into `properties` (safely skipped in non-test CLI/seeder runs).
- Explicitly strips `password` and `remember_token` from both `attribute_changes` and `properties`.
- Filters by actor, category (`User`, `Role`, `CompanyProfile`, `Auth`), event, and PostgreSQL-safe strict `Y-m-d` date range (rejects invalid dates and year `0000`), with a **View Details** dialog displaying request context and structured Old vs New diffs.
- Unauthenticated blocked inactive login attempts are recorded with `causer: null` (never attributed to the target account prior to password verification).

---

## Tech Stack

| Layer | Technologies |
| :--- | :--- |
| **Backend** | PHP 8.2+ (CI runs on 8.4), Laravel 12, `spatie/laravel-permission` ^8.0, `spatie/laravel-activitylog` ^5.0, Inertia.js Laravel ^2.0, Ziggy ^2.4 |
| **Database** | PostgreSQL 16+ |
| **Frontend** | Vue 3.5 (`<script setup lang="ts">`), Inertia.js Vue 3 v2, TypeScript 5, Tailwind CSS 3.4, Radix-Vue, Lucide Vue Next, Vite 6 |
| **Testing & Quality** | PHPUnit 11.5 (against PostgreSQL), `vue-tsc`, Laravel Pint, ESLint, Prettier, GitHub Actions CI |

---

## Project Architecture & Key Invariants

Standard Laravel 12 directory structure organized cleanly by domain (no external `Modules/` package split):

```text
app/
├── Enums/                    # SystemRole, SystemPermission
├── Http/
│   ├── Controllers/Admin/    # UserController, RoleController, CompanyProfileController, AuditLogController
│   ├── Middleware/           # EnsureUserIsActive, HandleInertiaRequests
│   └── Requests/Admin/       # FormRequests for staff, roles, company profile
├── Models/                   # User, Role, CompanyProfile
└── Support/                  # AuditLogger (forensic tap & credential stripping)
database/
└── seeders/                  # RoleAndPermissionSeeder, CompanyProfileSeeder, DatabaseSeeder
resources/js/
├── components/               # AppLogo (live branding), AppSidebar, TemporaryPasswordBanner, ui/*
├── composables/              # usePermission()
├── pages/admin/              # users/, roles/, company-profile/, audit-logs/
└── types/                    # SharedData, CompanyBranding, User, Auth
routes/
└── admin.php                 # Permission-gated /admin/* routes
tests/Feature/
├── Admin/                    # UserManagementTest, RoleManagementTest, CompanyProfileTest, AuditLogViewerTest
├── Auth/                     # AuthHardeningTest + starter auth tests
└── Core/                     # RbacFoundationTest, AuditLogFoundationTest, PortfolioDemoSeederTest
```

**Core Invariants:**
- **Defense in depth:** Vue `usePermission().can(...)` hides unauthorized UI controls as a UX aid, while every backend route/controller enforces permissions (`403 Forbidden`).
- **Deterministic row locking:** Concurrent admin mutations lock `roles` (`ORDER BY id` when locking multiple) before `users` using `FOR UPDATE`, preventing both deadlocks and anti-lockout races.
- **Forensic integrity:** Users and audit logs are never deleted; credentials (`password`, `remember_token`) never enter `activity_log`.
- **Consistent Business English:** Application UI, code, tests, and commits use English; PRD specs are written in Bahasa Indonesia.

---

## Getting Started

### Prerequisites
- PHP 8.2+ with `pdo_pgsql`, `gd` (with WebP support), and `fileinfo` extensions
- Composer 2+
- Node.js 20+ & npm
- PostgreSQL 16+

### Local Setup

1. **Clone the repository and install dependencies**
   ```bash
   git clone https://github.com/RezaRizkiA/titanium-erp.git
   cd titanium-erp
   composer install
   npm install
   ```

2. **Create and configure `.env`**
   ```bash
   cp .env.example .env
   php artisan key:generate
   ```
   Update the database configuration in `.env` to point to PostgreSQL:
   ```env
   DB_CONNECTION=pgsql
   DB_HOST=127.0.0.1
   DB_PORT=5432
   DB_DATABASE=titanium_erp
   DB_USERNAME=postgres
   DB_PASSWORD=your_password
   ```

3. **Create the PostgreSQL databases**
   Create `titanium_erp` for local development and `titanium_erp_testing` for running PHPUnit tests.

4. **Migrate, seed demo data, link public storage, and build assets**
   ```bash
   php artisan migrate:fresh --seed
   php artisan storage:link
   npm run build
   ```
   > **Note:** `php artisan storage:link` creates `public/storage -> storage/app/public`, which is required so uploaded company logos render in the sidebar and profile page.

5. **Run the development environment**
   ```bash
   composer dev
   ```
   This runs `php artisan serve`, `php artisan queue:listen`, `php artisan pail`, and `npm run dev` concurrently. Open `http://127.0.0.1:8000`.

---

## Demo Accounts & Quick Walkthrough

`DatabaseSeeder` is idempotent and provisions **PT Titanium Jaya Distribusi** (`IDR`), all 6 system roles with 8 Module 1 permissions, and 8 demo accounts (all with initial password **`password`**):

| Email | Role | Status | Temp Password Banner |
| :--- | :--- | :---: | :---: |
| `admin@titanium-erp.test` | `Super Admin` | Active | No |
| `manager@titanium-erp.test` | `Operational Manager` | Active | No |
| `purchasing@titanium-erp.test` | `Purchasing` | Active | No |
| `warehouse@titanium-erp.test` | `Warehouse` | Active | No |
| `sales@titanium-erp.test` | `Sales` | Active | No |
| `finance@titanium-erp.test` | `Finance` | Active | No |
| `newstaff@titanium-erp.test` | `Sales` | Active | Yes |
| `inactive@titanium-erp.test` | `Warehouse` | Inactive | No |

**Recommended Walkthrough:**
1. Sign in as **`admin@titanium-erp.test`** to explore Staff Management, Role & Permission Matrix, Company Profile logo upload (updates the sidebar instantly), and Audit Logs.
2. Sign in as **`manager@titanium-erp.test`** to verify read-only access across Staff, Roles, Company Profile, and Audit Log filtering/diff inspection.
3. Sign in as **`finance@titanium-erp.test`** to confirm read-only Company Profile access and `403` enforcement on restricted modules.
4. Sign in as **`newstaff@titanium-erp.test`** to see the persistent temporary password reminder banner and clear it via **Settings → Password**.
5. Attempt to sign in as **`inactive@titanium-erp.test`** to verify login rejection and audit logging.

---

## Testing, Code Quality & CI

PHPUnit runs against **PostgreSQL** (`titanium_erp_testing`, configured in `phpunit.xml`). GitHub Actions runs tests (`.github/workflows/tests.yml` with `postgres:16`) and linting (`.github/workflows/lint.yml`) on every push and pull request to `main` and `develop`.

```bash
# Backend test suite (PHPUnit 11.5 on PostgreSQL)
php artisan test

# TypeScript strict typecheck
npx vue-tsc --noEmit

# Production Vite build
npm run build

# PHP code style check (Laravel Pint)
./vendor/bin/pint --test

# Frontend formatting check (Prettier)
npm run format:check
```

---

## Documentation

- [Module 1 PRD & Design Specification](docs/specs/2026-12-22-module-1-core-foundation-design.md) *(Bahasa Indonesia)*
- [Agent Guidelines & Domain Invariants](AGENTS.md)

## License

This project is open-sourced software licensed under the [MIT license](https://opensource.org/licenses/MIT).
