# Titanium ERP

[![Tests](https://github.com/RezaRizkiA/titanium-erp/actions/workflows/tests.yml/badge.svg)](https://github.com/RezaRizkiA/titanium-erp/actions/workflows/tests.yml)
[![Lint](https://github.com/RezaRizkiA/titanium-erp/actions/workflows/lint.yml/badge.svg)](https://github.com/RezaRizkiA/titanium-erp/actions/workflows/lint.yml)
![PHP 8.2+](https://img.shields.io/badge/PHP-8.2%2B-777BB4?logo=php&logoColor=white)
![Laravel 12](https://img.shields.io/badge/Laravel-12-FF2D20?logo=laravel&logoColor=white)
![Vue 3](https://img.shields.io/badge/Vue-3-4FC08D?logo=vuedotjs&logoColor=white)
![PostgreSQL 16](https://img.shields.io/badge/PostgreSQL-16%2B-4169E1?logo=postgresql&logoColor=white)
![License: MIT](https://img.shields.io/badge/License-MIT-blue.svg)

A production-grade portfolio and reference **internal ERP system** modeling **PT Titanium Jaya Distribusi**, a B2B wholesale/trading distribution company operating multiple warehouses.

[Overview](#overview) • [Roadmap](#5-module-mvp-roadmap) • [Features](#implemented-features) • [Tech Stack](#tech-stack) • [Architecture](#project-architecture--key-invariants) • [Getting Started](#getting-started) • [Demo Accounts](#demo-accounts--quick-walkthrough) • [Testing & CI](#testing-code-quality--ci)

---

## Overview

Titanium ERP is designed as a **Single-Company Internal ERP** (non-SaaS): all operational users, roles, warehouses, and master data belong to one organization with no multi-tenant `company_id` isolation. The project is built strictly **one module at a time** using a spec-driven, TDD workflow (PRD Spec → Implementation Plan → PHPUnit RED→GREEN → Code Review).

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
| **Module 2** | Master Data & Catalog (Warehouses, Categories, UoM, Products, Suppliers, Customers) | Completed & Verified | [PRD Spec](docs/specs/2026-12-27-module-2-master-data-design.md) |
| **Module 3** | Inventory & Immutable Stock Ledger (Balances, Transfers, Opname, Stock Card) | Spec Approved & Plan Ready | [PRD Spec](docs/specs/2026-12-27-module-3-inventory-design.md) |
| **Module 4** | Procurement / Procure-to-Pay (PO → Approval → Goods Receipt → 3-Way Matching Invoice & AP) | Spec Approved & Plan Ready | [PRD Spec](docs/specs/2026-12-27-module-4-procurement-design.md) |
| **Module 5** | Sales / Order-to-Cash & Executive Dashboard (SO → Delivery Order → Invoice & AR) | Planned | — |

---

## Implemented Features

### Module 1 — Core Foundation, RBAC, Company Profile & Audit Log

#### 1. Hardened Internal Authentication
- `/` redirects automatically to `/dashboard` (authenticated) or `/login` (guest).
- Public self-registration (`/register`) and self-account deletion (`DELETE /settings/profile`) are permanently disabled.
- `EnsureUserIsActive` middleware immediately logs out, invalidates sessions, and redirects any user deactivated mid-session to `/login`.
- Inactive accounts (`is_active = false`) cannot log in, cannot request SMTP password reset links, and cannot replay previously issued reset tokens.
- Email addresses are normalized to lowercase across input validation, Eloquent mutators, and authentication lookups (preventing PostgreSQL case-sensitivity issues).

#### 2. Staff Lifecycle & Anti-Lockout Protections
- Non-destructive staff management (`/admin/users`): accounts are **never** hard-deleted or soft-deleted so historical foreign keys and audit trails stay intact. Access is revoked solely via `is_active`.
- Search, role/status filtering, warehouse scope assignment, and 15/page pagination.
- Temporary password onboarding & admin reset with a generator/copy helper: accounts flagged `must_change_password = true` keep normal app access and display a persistent `TemporaryPasswordBanner` until they update their password via `/settings/password` (`different:current_password`) or complete an SMTP reset.
- Atomic row-locked (`DB::transaction` + `lockForUpdate`) **anti-lockout** rules block self-deactivation and any role change or deactivation that would leave `0` active `Super Admin` accounts.
- **Delegated-permission escalation guards:** non-`Super Admin` users delegated `users.create` or `users.update` cannot create, promote, edit, deactivate, or reset the password of any `Super Admin` account.

#### 3. Role & Permission Matrix (RBAC)
- Powered by `spatie/laravel-permission` ^8.0 with **exactly 1 Role per user** (`syncRoles`).
- `Super Admin` bypasses permission checks via `Gate::before` and is immutable in the UI and backend.
- 6 protected **System Roles** (`is_system = true`) cannot be renamed or deleted; **Custom Roles** can be created, edited, and deleted only when assigned to `0` users (active or inactive), protected by row-level locking.
- Immediate permission cache invalidation (`forgetCachedPermissions()`) ensures role edits take effect on the very next request.

#### 4. Company Profile & Live Sidebar Branding
- Singleton company record (`/admin/company-profile`) with `currency_code` server-locked to `IDR`.
- Validated logo upload (`jpg`, `jpeg`, `png`, `webp`, max 2 MB; rejects `.pdf`, `.svg`, and oversized files) with preview and removal.
- Transactional DB updates with automatic cleanup of replaced, removed, or orphaned files on the `public` disk (and `store() === false` failure protection).
- Read-only Inertia shared `company` prop updates the top-left sidebar logo and company name in real time.

#### 5. Read-Only Forensic Audit Log Viewer
- Powered by `spatie/laravel-activitylog` ^5.0 at `/admin/audit-logs`.
- **100% read-only** — zero update or delete routes or UI actions, even for `Super Admin`.
- Automatically captures HTTP `ip_address` and `user_agent` into `properties` (safely skipped in non-test CLI/seeder runs).
- Explicitly strips `password` and `remember_token` from both `attribute_changes` and `properties`.
- Filters by actor, category (`User`, `Role`, `CompanyProfile`, `Auth`, `Warehouse`, `Category`, `Uom`, `Product`, `Supplier`, `Customer`), event, and PostgreSQL-safe strict `Y-m-d` date range (rejects invalid dates and year `0000`), with a **View Details** dialog displaying request context and structured Old vs New diffs.
- Unauthenticated blocked inactive login attempts are recorded with `causer: null` (never attributed to the target account prior to password verification).

---

### Module 2 — Master Data & Catalog

#### 1. Warehouses & Staff-to-Warehouse Scoping
- Multi-warehouse directory (`/master/warehouses`) with uppercase-normalized unique `code` (e.g. `WH-JKT-01`), address, phone, PIC name, search/status filters, and non-destructive `is_active` toggle.
- Staff-to-warehouse access scoping managed in `/admin/users` via `has_all_warehouse_access` and the `user_warehouse` pivot table.
- **Scoped-staff guards:** `Super Admin` always retains `has_all_warehouse_access = true`; scoped staff (`has_all_warehouse_access = false`) must have at least 1 active warehouse assigned; deactivating a warehouse is blocked under row locking if it is the sole active warehouse assigned to any active scoped staff member.

#### 2. Categories & Units of Measure (UoM)
- Product Categories (`/master/categories`) and Units of Measure (`/master/uoms`) with uppercase-normalized unique codes (`CAT-*`, `PCS`, `BOX`, `DRUM`, `ROLL`, `SET`), search/status filtering, and non-destructive `is_active` toggle.
- Referential integrity protects historical catalog items: creating/updating products requires active categories and UoMs while preserving grandfathered inactive references on edits when unchanged.

#### 3. Product Catalog
- SKU-driven catalog (`/master/products`) with uppercase-normalized unique `sku`, category and UoM relations, reference `purchase_price` and `selling_price` (`decimal(15,2)` in IDR), `min_stock` reorder threshold, description, and non-destructive status toggle.
- Filterable by SKU/name search, category, UoM, and active/inactive status.

#### 4. Suppliers & Customers (with Credit Governance SoD)
- B2B Suppliers (`/master/suppliers`) and Customers (`/master/customers`) with uppercase-normalized unique codes (`SUP-*`, `CUST-*`), contact person, lowercased email, phone, address, NPWP (`tax_id`), `payment_terms_days`, and `notes`.
- **Segregation of Duties (SoD):** `Sales` can create and maintain basic customer profiles (`customers.create`, `customers.update`), while `credit_limit` (`decimal(15,2)`) and `payment_terms_days` are governed exclusively by `customers.manage-credit` on a dedicated endpoint (`PATCH /master/customers/{customer}/credit-terms`) granted to `Finance`, `Operational Manager`, and `Super Admin`.

#### 5. Non-Destructive Lifecycle & Audit Coverage
- Zero hard-delete or soft-delete endpoints across all 6 master data entities; deactivation uses `is_active = false`.
- All master data creations, updates, status toggles, customer credit-term updates, and staff warehouse scope changes are logged to the forensic audit trail.

---

#### Default System Role Matrix (Modules 1 & 2 — 27 Permissions)

| Resource | Super Admin | Operational Manager | Purchasing | Warehouse | Sales | Finance |
| :--- | :---: | :---: | :---: | :---: | :---: | :---: |
| **Users** | All | `view` | — | — | — | — |
| **Roles** | All | `view` | — | — | — | — |
| **Company Profile** | All | `view` | — | — | — | `view` |
| **Audit Logs** | All | `view` | — | — | — | — |
| **Warehouses** | All | `view`, `create`, `update` | `view` | `view` | `view` | `view` |
| **Categories** | All | `view`, `create`, `update` | `view`, `create`, `update` | `view` | `view` | — |
| **Units of Measure** | All | `view`, `create`, `update` | `view`, `create`, `update` | `view` | `view` | — |
| **Products** | All | `view`, `create`, `update` | `view`, `create`, `update` | `view` | `view` | `view` |
| **Suppliers** | All | `view`, `create`, `update` | `view`, `create`, `update` | `view` | — | `view` |
| **Customers** | All | `view`, `create`, `update`, `manage-credit` | — | `view` | `view`, `create`, `update` | `view`, `manage-credit` |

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
│   ├── Controllers/
│   │   ├── Admin/            # UserController, RoleController, CompanyProfileController, AuditLogController
│   │   └── Master/           # WarehouseController, CategoryController, UomController, ProductController, SupplierController, CustomerController
│   ├── Middleware/           # EnsureUserIsActive, HandleInertiaRequests
│   └── Requests/
│       ├── Admin/            # FormRequests for staff, roles, company profile
│       └── Master/           # FormRequests for warehouses, categories, uoms, products, suppliers, customers & credit terms
├── Models/                   # User, Role, CompanyProfile, Warehouse, Category, Uom, Product, Supplier, Customer
└── Support/                  # AuditLogger (forensic tap & credential stripping)
database/
└── seeders/                  # RoleAndPermissionSeeder, CompanyProfileSeeder, MasterDataSeeder, DatabaseSeeder
resources/js/
├── components/               # AppLogo (live branding), AppSidebar, TemporaryPasswordBanner, ui/*
├── composables/              # usePermission()
├── pages/
│   ├── admin/                # users/, roles/, company-profile/, audit-logs/
│   └── master/               # warehouses/, categories/, uoms/, products/, suppliers/, customers/
└── types/                    # SharedData, CompanyBranding, User, Auth
routes/
├── admin.php                 # Permission-gated /admin/* routes
└── master.php                # Permission-gated /master/* routes
tests/Feature/
├── Admin/                    # UserManagementTest, UserWarehouseScopingTest, RoleManagementTest, CompanyProfileTest, AuditLogViewerTest
├── Auth/                     # AuthHardeningTest + starter auth tests
├── Core/                     # RbacFoundationTest, AuditLogFoundationTest, PortfolioDemoSeederTest
└── Master/                   # WarehouseManagementTest, CategoryManagementTest, UomManagementTest, ProductManagementTest, SupplierManagementTest, CustomerManagementTest
```

**Core Invariants:**
- **Defense in depth:** Vue `usePermission().can(...)` hides unauthorized UI controls as a UX aid, while every backend route/controller enforces permissions (`403 Forbidden`).
- **Deterministic row locking:** Concurrent admin mutations lock `roles` (`ORDER BY id` when locking multiple) before `users` using `FOR UPDATE`, preventing both deadlocks and anti-lockout races; warehouse deactivation locks scoped-staff assignments atomically.
- **Non-destructive lifecycle & forensic integrity:** Users, audit logs, and all master data records are never hard-deleted or soft-deleted; credentials (`password`, `remember_token`) never enter `activity_log`.
- **Segregation of Duties (SoD):** Customer credit limits and payment terms are isolated behind `customers.manage-credit` on a separate endpoint from general customer profile updates.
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

`DatabaseSeeder` is idempotent and provisions **PT Titanium Jaya Distribusi** (`IDR`), all 6 system roles with **27 permissions**, 8 demo accounts (all with initial password **`password`**), and realistic B2B master data (**3 warehouses**, **5 categories**, **5 UoMs**, **10 products**, **4 suppliers**, and **5 customers**):

| Email | Role | Warehouse Scope | Status | Temp Password Banner |
| :--- | :--- | :---: | :---: | :---: |
| `admin@titanium-erp.test` | `Super Admin` | All Warehouses | Active | No |
| `manager@titanium-erp.test` | `Operational Manager` | All Warehouses | Active | No |
| `purchasing@titanium-erp.test` | `Purchasing` | All Warehouses | Active | No |
| `warehouse@titanium-erp.test` | `Warehouse` | `WH-JKT-01` | Active | No |
| `sales@titanium-erp.test` | `Sales` | All Warehouses | Active | No |
| `finance@titanium-erp.test` | `Finance` | All Warehouses | Active | No |
| `newstaff@titanium-erp.test` | `Sales` | All Warehouses | Active | Yes |
| `inactive@titanium-erp.test` | `Warehouse` | `WH-SBY-01` | Inactive | No |

**Recommended Walkthrough:**
1. Sign in as **`admin@titanium-erp.test`** to explore Staff Management (including warehouse scope assignment), Role & Permission Matrix, Company Profile logo upload (updates the sidebar instantly), Master Data modules, and Audit Logs.
2. Sign in as **`purchasing@titanium-erp.test`** to manage Categories, UoMs, Products, and Suppliers while observing read-only Warehouse access.
3. Sign in as **`sales@titanium-erp.test`** to create/edit Customers (basic profile only — credit limit & payment terms are locked) and compare with **`finance@titanium-erp.test`**, which has dedicated `Manage Credit Terms` access alongside read-only Company Profile, Products, and Suppliers.
4. Sign in as **`warehouse@titanium-erp.test`** to inspect read-only Master Data access and its single-warehouse assignment (`WH-JKT-01`).
5. Sign in as **`newstaff@titanium-erp.test`** to see the persistent temporary password reminder banner and clear it via **Settings → Password**.
6. Attempt to sign in as **`inactive@titanium-erp.test`** to verify login rejection and audit logging.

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
- [Module 2 PRD & Design Specification](docs/specs/2026-12-27-module-2-master-data-design.md) *(Bahasa Indonesia)*
- [Module 3 PRD & Design Specification](docs/specs/2026-12-27-module-3-inventory-design.md) *(Bahasa Indonesia)*
- [Module 4 PRD & Design Specification](docs/specs/2026-12-27-module-4-procurement-design.md) *(Bahasa Indonesia)*
- [Agent Guidelines & Domain Invariants](AGENTS.md)

## License

This project is open-sourced software licensed under the [MIT license](https://opensource.org/licenses/MIT).
