---
description: Project context, ERP domain invariants, roadmap status, and engineering rules for Titanium ERP.
---

# Titanium ERP — Agent Guidelines & Project Context

## 1. Project Identity & Domain Model
- **Product:** Titanium ERP — a production-grade portfolio and reference ERP system modeling **PT Titanium Jaya Distribusi** (a B2B wholesale/trading distribution company operating multiple warehouses).
- **Deployment Model:** **Single-Company Internal ERP** (non-SaaS, no multi-tenant `company_id` isolation; multi-warehouse operations belong to one company).
- **Language Policy:**
  - **Chat / Docs (PRD Specs):** Bahasa Indonesia (pragmatic, clear engineering explanations).
  - **Application UI Copy, Code, Tests & Git Commits:** Consistent Business **English**.

## 2. 5-Module MVP Roadmap & Current Status
Build **strictly one module at a time** (PRD Spec $\rightarrow$ Implementation Plan $\rightarrow$ TDD Execution $\rightarrow$ Verification). Keep this section updated as modules progress:

1. **Module 1 — Core Foundation, RBAC, Company Profile & Audit Log**
   - **Spec (Approved):** `docs/specs/2026-12-22-module-1-core-foundation-design.md`
   - **Plan (Ready):** `docs/plans/2026-12-22-module-1-core-foundation.md`
   - **Status:** Completed (`7/7` tasks completed & verified).
2. **Module 2 — Master Data & Catalog**
   - **Spec (Approved):** `docs/specs/2026-12-27-module-2-master-data-design.md`
   - **Plan (Ready):** `docs/plans/2026-12-27-module-2-master-data.md`
   - **Status:** Completed (`7/7` tasks completed & verified).  
   Warehouses (+ staff-to-warehouse scoping), Categories, Units of Measure (UoM), Products (SKU, reference prices, min stock), Suppliers, and Customers (credit limits & payment terms).
3. **Module 3 — Inventory & Immutable Stock Ledger**
   - **Spec (Approved):** `docs/specs/2026-12-27-module-3-inventory-design.md`
   - **Plan (Ready):** `docs/plans/2026-12-27-module-3-inventory.md`
   - **Status:** Completed (`7/7` tasks completed & verified).  
   Per-warehouse stock balances, Inter-Warehouse Stock Transfers, Stock Opname adjustments, and append-only Stock Card (`stock_movements`).
4. **Module 4 — Procurement (Procure-to-Pay)**
   - **Spec (Approved):** `docs/specs/2026-12-27-module-4-procurement-design.md`
   - **Plan (Ready):** `docs/plans/2026-12-27-module-4-procurement.md`
   - **Status:** Completed (`7/7` tasks completed & verified).  
   Purchase Order (PO) $\rightarrow$ Manager Approval $\rightarrow$ Goods Receipt (increases stock) $\rightarrow$ Supplier Invoice (Strict 3-Way Matching) & Accounts Payable (AP) Payments.
5. **Module 5 — Sales (Order-to-Cash) & Executive Dashboard**
   - **Spec (Approved):** `docs/specs/2026-12-28-module-5-sales-dashboard-design.md`
   - **Plan (Ready):** `docs/plans/2026-12-28-module-5-sales-dashboard.md`
   - **Status:** Completed (`8/8` tasks completed & verified).  
   Sales Order (SO) with stock/credit check $\rightarrow$ Delivery Order (deducts stock) $\rightarrow$ Sales Invoice & Accounts Receivable (AR) payments $\rightarrow$ Executive summary dashboard.

**Global Non-Goals (Out of MVP Scope):** Multi-tenant SaaS/billing, HR & Payroll, Full Double-Entry General Ledger accounting (MVP tracks operational AP/AR and inventory valuation only), and retail barcode POS cashier screens.

## 3. Mandatory Engineering Workflow
- **Resuming Work:** Always check `docs/specs/` and the active plan in `docs/plans/` ( plus GitHub Issues/PRs) first. Execute unchecked tasks (`- [ ]`) in order and mark them `- [x]` as each task's tests and commit succeed.
- **New Modules / Major Features:** Never jump straight into coding. Run `superpowers:brainstorming` to write & get approval on the module's PRD/Design Spec, then `superpowers:writing-plans` to decompose into TDD tasks.
- **TDD Task Cycle:** Write failing PHPUnit test $\rightarrow$ run test to confirm failure $\rightarrow$ write minimal idiomatic implementation $\rightarrow$ run tests/typecheck to confirm green $\rightarrow$ commit cleanly.
- **Git & Push Workflow (GitLab Primary → GitHub Mirror):**
  - `origin` is GitLab (`rezariski.akbar/titanium-erp`, Private — VPS deploy source); `github` is mirrored one-way from GitLab protected branches. Do not push directly to `github` or edit `main` on GitHub web (prevents mirror divergence).
  - **Never push directly to `main`** (`main` is protected on GitLab with direct push & force-push disabled; merging into `main` is the VPS deploy and GitHub mirror gate).
  - Daily flow: branch off `main` (`git checkout -b feat/<slug>` or `fix/<slug>`) → commit cleanly → `git push -u origin <branch>` → open a Merge Request (`glab mr create --fill`) → merge into `main` only after verification passes.

## 4. Architecture & ERP Domain Invariants
- **Directory Structure:** Standard Laravel 12 directories grouped cleanly by domain (`app/Enums`, `app/Models`, `app/Support`, `app/Http/Controllers/Admin`, `app/Http/Requests/Admin`, `routes/admin.php`, `resources/js/pages/admin/*`) — do **not** split into external `Modules/` packages.
- **Auth & Staff Lifecycle Invariants:**
  - Public `/register` and self-account deletion (`DELETE /settings/profile`) are permanently disabled; `/` redirects to `/dashboard` or `/login`.
  - **Never hard-delete or soft-delete `User` records** (or committed ERP transaction ledgers) so historical foreign keys and audit trails never break. Access is revoked exclusively via `is_active = false`.
  - Inactive users (`is_active = false`) cannot log in, are forcibly logged out on their next HTTP request if deactivated mid-session, and cannot request or execute SMTP password reset links/tokens.
  - Admin-created or Admin-reset accounts get `must_change_password = true`: do **not** block navigation; show the persistent `TemporaryPasswordBanner` until the user updates their password via `/settings/password` (`different:current_password`) or completes an SMTP password reset.
- **RBAC (`spatie/laravel-permission`):**
  - Every user holds **exactly 1 Role** (`syncRoles([$role])`).
  - 6 protected System Roles (`Super Admin`, `Operational Manager`, `Purchasing`, `Warehouse`, `Sales`, `Finance`) have `is_system = true` (cannot be renamed or deleted). `Super Admin` bypasses checks via `Gate::before` and is immutable in Role UI.
  - **Anti-Lockout:** Users cannot deactivate themselves, and the system must reject any deactivation or role change that leaves `0` active `Super Admin` accounts.
  - Permission naming convention: `<resource>.<action>` (e.g. `users.view`, `roles.manage`, `company-profile.update`, `audit-logs.view`). Vue `usePermission().can(...)` hides unauthorized UI controls, while backend routes/controllers **must** enforce permissions (`403`).
- **Forensic Audit Log (`spatie/laravel-activitylog`):**
  - 100% read-only (no update/delete endpoints or UI, even for `Super Admin`).
  - Automatically injects HTTP `ip_address` and `user_agent` into `properties` when an HTTP request is active (with safe fallback in CLI/seeders).
  - **Never** log plaintext or hashed `password` or `remember_token` values in `properties`.

## 5. Tech Stack & Verification Commands
- **Backend:** PHP 8.5+, Laravel 12, PostgreSQL.
- **Frontend:** Inertia.js v2 (`@inertiajs/vue3`), Vue 3 (`<script setup lang="ts">`), TypeScript, Tailwind CSS v3, Radix-Vue components (`resources/js/components/ui/*`), Lucide icons, Ziggy `route()`.
- **Testing Framework:** **PHPUnit 11.5** (`class FooTest extends Tests\TestCase` with `RefreshDatabase`) — **do not** write Pest closure tests (`pestphp/pest` is not installed, despite the leftover `tests/Pest.php` stub).
- **Commands:**
  - Backend tests: `php artisan test`
  - TypeScript typecheck: `npx vue-tsc --noEmit`
  - Production frontend build: `npm run build`
  - Code style check: `./vendor/bin/pint --test` / `npm run format:check`
