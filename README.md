# Titanium ERP

[![Tests](https://github.com/RezaRizkiA/titanium-erp/actions/workflows/tests.yml/badge.svg)](https://github.com/RezaRizkiA/titanium-erp/actions/workflows/tests.yml)
[![Lint](https://github.com/RezaRizkiA/titanium-erp/actions/workflows/lint.yml/badge.svg)](https://github.com/RezaRizkiA/titanium-erp/actions/workflows/lint.yml)
![PHP 8.5+](https://img.shields.io/badge/PHP-8.5%2B-777BB4?logo=php&logoColor=white)
![Laravel 12](https://img.shields.io/badge/Laravel-12-FF2D20?logo=laravel&logoColor=white)
![Vue 3](https://img.shields.io/badge/Vue-3-4FC08D?logo=vuedotjs&logoColor=white)
![PostgreSQL 19+](https://img.shields.io/badge/PostgreSQL-19%2B-4169E1?logo=postgresql&logoColor=white)
![License: MIT](https://img.shields.io/badge/License-MIT-blue.svg)

A production-grade portfolio and reference **internal ERP system** modeling **PT Titanium Jaya Distribusi**, a B2B wholesale/trading distribution company operating multiple warehouses.

[Overview](#overview) • [Live Demo](#live-demo) • [Roadmap](#5-module-mvp-roadmap) • [Features](#implemented-features) • [Tech Stack](#tech-stack) • [System Architecture](#system-architecture) • [Getting Started](#getting-started) • [Docker Deployment](#production-docker-deployment) • [Demo Accounts](#demo-accounts--quick-walkthrough) • [Testing & CI](#testing-code-quality--ci)

---

## Overview

Titanium ERP is designed as a **Single-Company Internal ERP** (non-SaaS): all operational users, roles, warehouses, and master data belong to one organization with no multi-tenant `company_id` isolation. The project is built strictly **one module at a time** using a spec-driven, TDD workflow (PRD Spec → Implementation Plan → PHPUnit RED→GREEN → Code Review).

**Explicitly Out of MVP Scope:**
- Multi-tenant SaaS, subscriptions, or billing
- HR & Payroll management
- Full double-entry General Ledger accounting (MVP tracks operational AP/AR and inventory valuation only)
- Retail barcode POS cashier screens

---

## Live Demo

Explore the live portfolio showcase at **[https://erp.rezarizkiakbar.my.id](https://erp.rezarizkiakbar.my.id)**.

- **Quick-Fill Login:** Use the **Quick-Fill Demo Accounts** panel on `/login` to populate any of the 8 seeded role accounts transparently before signing in (see [Demo Accounts](#demo-accounts--quick-walkthrough)).
- **Demo Mode Guardrails:** Visitors can freely test Procurement, Inventory, Sales, Executive Dashboard, Master Data, Role Matrix changes, and creating new staff accounts. The 8 seeded demo accounts are protected against destructive edits (`email`, `role`, warehouse scope, password changes, deactivation, and SMTP password resets return `422`).
- **Automatic Daily Reset:** Uploaded demo logos and database changes reset automatically every day at **`03:00 Asia/Jakarta`** via `php artisan demo:reset`.
- **Standard Internal ERP Mode:** When `DEMO_MODE=false`, the exact same codebase runs as a standard internal ERP with zero demo banners, zero quick-fill payloads, and all guardrails disabled.

---

## System Architecture

```mermaid
flowchart LR
    Browser["Browser (HTTPS)"] --> Nginx["Host Nginx + Certbot (TLS)"]
    Nginx -->|"proxy_pass 127.0.0.1:8090"| App["FrankenPHP Container (titanium_erp_app)"]
    App -->|"titanium_erp_net"| DB["PostgreSQL 19 Container (titanium_erp_db)"]
    Scheduler["Scheduler Container (schedule:work)"] -->|"titanium_erp_net"| DB
```

- **Zero-Blast-Radius Isolation:** `docker-compose.prod.yml` isolates all containers on `titanium_erp_net`, binds the web container strictly to `127.0.0.1:${APP_PORT:-8090}:8080`, never exposes PostgreSQL to the host, caps RAM (`1,152 MiB`) and CPU (`1.50 vCPU`), and rotates container logs (`json-file`, `10m × 3`).
- **Reverse-Proxy & Healthcheck Hardening:** `TRUSTED_PROXIES` preserves real client IP addresses in Forensic Audit Logs and recognizes HTTPS behind Nginx, `URL::forceScheme('https')` prevents mixed-content URLs, and `/up` verifies live PostgreSQL connectivity (`SELECT 1`).
- **Classic PHP Mode:** FrankenPHP runs in classic PHP mode (no Octane worker state leakage across requests) with built-in PHP 8.5 OPcache enabled.

---

## 5-Module MVP Roadmap

| Module | Scope | Status | Documentation |
| :--- | :--- | :---: | :--- |
| **Module 1** | Core Foundation, RBAC, Company Profile & Forensic Audit Log | Completed & Verified | [PRD Spec](docs/specs/2026-12-22-module-1-core-foundation-design.md) |
| **Module 2** | Master Data & Catalog (Warehouses, Categories, UoM, Products, Suppliers, Customers) | Completed & Verified | [PRD Spec](docs/specs/2026-12-27-module-2-master-data-design.md) |
| **Module 3** | Inventory & Immutable Stock Ledger (Balances, Transfers, Opname, Stock Card) | Completed & Verified | [PRD Spec](docs/specs/2026-12-27-module-3-inventory-design.md) |
| **Module 4** | Procurement / Procure-to-Pay (PO → Approval → Goods Receipt → 3-Way Matching Invoice & AP) | Completed & Verified | [PRD Spec](docs/specs/2026-12-27-module-4-procurement-design.md) |
| **Module 5** | Sales / Order-to-Cash & Executive Dashboard (SO → Delivery Order → Sales Invoice & AR → Executive Dashboard) | Completed & Verified | [PRD Spec](docs/specs/2026-12-28-module-5-sales-dashboard-design.md) |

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
- Filters by actor, category (`User`, `Role`, `CompanyProfile`, `Auth`, `Warehouse`, `Category`, `Uom`, `Product`, `Supplier`, `Customer`, `StockTransfer`, `StockOpname`, `PurchaseOrder`, `GoodsReceipt`, `SupplierInvoice`, `SupplierInvoicePayment`, `SalesOrder`, `DeliveryOrder`, `SalesInvoice`, `CustomerPayment`), event, and PostgreSQL-safe strict `Y-m-d` date range (rejects invalid dates and year `0000`), with a **View Details** dialog displaying request context and structured Old vs New diffs.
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

### Module 3 — Inventory & Immutable Stock Ledger

#### 1. Dual-Table Immutable Stock Ledger & Moving Average Engine
- Single transactional entry point `StockLedgerService` (`record()`, `recordMany()`, `calculateWeightedAverage()`) mutates `inventory_stocks` (`qty_on_hand`, `average_cost` `decimal(15,2)`) and appends immutable `stock_movements` (never updated or deleted).
- Deterministic deadlock-free row locking (`insertOrIgnore` + `SELECT ... FOR UPDATE` sorted by `(warehouse_id ASC, product_id ASC)`), PostgreSQL `CHECK (qty_on_hand >= 0)` and `CHECK (average_cost >= 0)` anti-negative guards (`422`), and integer-cents `bcmath` half-up rounding.
- Atomic sequential document numbering via `DocumentNumberGenerator` and row-locked `document_sequences` (`TRF-YYYYMMDD-XXXX`, `OPN-YYYYMMDD-XXXX`).

#### 2. Stock Balances Matrix & Valuation KPIs (`/inventory/stocks`)
- Warehouse-scoped `CROSS JOIN` + `LEFT JOIN` matrix surfacing every active SKU per accessible warehouse (including uninitialized `0`-qty `Out of Stock` and `Low Stock` items against `min_stock`).
- Live KPI cards (`Total SKUs`, `Total Units`, `Total Valuation (IDR)`, `Low Stock`, `Out of Stock`), filters (`search`, `warehouse_id`, `category_id`, `stock_status`), and 15/page pagination.

#### 3. Read-Only Immutable Stock Card Viewer (`/inventory/stock-movements`)
- 100% read-only ledger viewer (zero edit/delete routes) scoped to `accessibleWarehouseIds()`, showing `qty_before`, `quantity_delta`, `qty_after`, `unit_cost`, `average_cost_after`, actor, and permission-gated deep-links to source Stock Transfers and Stock Opnames.
- Filterable by `search`, `warehouse_id`, `product_id`, `movement_type`, and PostgreSQL-safe strict `Y-m-d` date ranges.

#### 4. 2-Step In-Transit Inter-Warehouse Stock Transfers (`/inventory/transfers`)
- Lifecycle: `Draft` → `Shipped (In-Transit)` → `Received`, plus `Cancel Draft` and Manager-only **`Cancel In-Transit`** (`stock-transfers.cancel-in-transit`, mandatory `cancellation_reason`).
- Shipping locks source stock and logs `transfer_out` at source `average_cost`; receiving posts `transfer_in` at shipped `unit_cost` and recalculates destination weighted Moving Average Cost; Manager `Cancel In-Transit` returns stock via `transfer_cancel_in` at the original shipped cost.
- Enforces source/destination warehouse scoping and records `StockTransfer` forensic audit events.

#### 5. Maker-Checker Stock Opnames & Opening Stock (`/inventory/stock-opnames`)
- Supports `Opening Stock` (initial balance + unit cost) and `Periodic Count` (physical count vs system snapshot) across `Draft` → `Pending Approval` → `Approved` / `Rejected` (plus `Cancel Draft`).
- **3-Layer Opening Stock Guard** (`OpeningStockEligibility`): blocks Opening Stock for any `(warehouse, product)` with prior stock movements, existing `qty_on_hand > 0`, or another open (`draft`/`pending_approval`) Opening Stock document.
- **Stale Count Guard:** rejects approval (`422`) if live `qty_on_hand` changed between submission and approval, preventing silent overwrites from concurrent transfers or adjustments.

---

### Module 4 — Procurement (Procure-to-Pay)

#### 1. Purchase Orders & Manager Approval (`/procurement/purchase-orders`)
- Lifecycle: `Draft` → `Pending Approval` → `Approved` → `Partially Received` → `Received`, plus `Rejected`, `Cancel Draft`, `Cancel PO` (when `received_qty = 0`), and `Close Short` (on `Partially Received` with mandatory reason).
- Atomic `PO-YYYYMMDD-XXXX` sequential numbering via `DocumentNumberGenerator`, `bcmath` half-up `decimal(15,2)` totals with `<= 9999999999999.99` overflow guard, warehouse scoping, and `PurchaseOrder` forensic audit events.

#### 2. Warehouse-Scoped Goods Receipts & True Cost Reversal (`/procurement/goods-receipts`)
- Atomic stock-in (`GR-YYYYMMDD-XXXX`) integrated directly with `StockLedgerService` (`goods_receipt_in`), anti-over-receive validation, and automatic PO status progression.
- Manager-only **`Cancel Posted GR`** (`goods-receipts.cancel-posted`, mandatory `cancellation_reason`) posts `goods_receipt_cancel_out` with true Moving Average Cost reversal and active-invoice / non-closed-PO safety guards.

#### 3. Strict 3-Way Matching Supplier Invoices & AP KPIs (`/procurement/supplier-invoices`)
- Company-wide Accounts Payable (`SINV-YYYYMMDD-XXXX`) linking ≥1 posted Goods Receipts from the same PO via `supplier_invoice_goods_receipts`, backed by a PostgreSQL partial unique index (`WHERE is_active_claim = true`) preventing double-billing.
- Locks `unit_price` and `tax_rate` from the PO, preserves claim history (`is_active_claim = false`) on `Cancel Draft` / `Void` (`paid_amount = 0`, mandatory `void_reason`), computes dynamic `Overdue` status, and surfaces live AP KPI cards (*Outstanding AP*, *Overdue AP*, *Overdue Count*).

#### 4. Atomic AP Payments & Void Payment (`/procurement/supplier-payments`)
- Atomic partial and full settlements (`PAY-YYYYMMDD-XXXX`) via `PaymentMethod` with `lockForUpdate()` anti-overpayment guards (`Unpaid` → `Partially Paid` → `Paid`).
- Company-wide Payment Register and **`Void Payment`** (`supplier-payments.void`, mandatory `void_reason`) that atomically recalculates `paid_amount` and invoice status with zero edit/delete endpoints.

---

### Module 5 — Sales (Order-to-Cash) & Executive Dashboard

#### 1. Sales Orders & Customer Credit Governance (`/sales/sales-orders`)
- Lifecycle: `Draft` → `Confirmed` (auto-confirm when credit/COD rules pass) or `Pending Credit Approval` → `Confirmed` / `Rejected` → `Partially Delivered` → `Delivered`, plus `Cancel Draft`, `Cancel SO` (when `delivered_qty = 0`), and `Close Short` (on `Partially Delivered` with mandatory reason).
- `CustomerCreditService` computes real-time exposure across **`unpaid_ar + unbilled_active_so + unbilled_closed_so`** (eliminating the closed-SO unbilled DO blind spot) under `customers` `lockForUpdate()`. Escalates automatically to `Pending Credit Approval` on `over_credit_limit`, `has_overdue_invoices`, or `cod_unpaid_balance` (COD customers with `payment_terms_days = 0` and any unpaid invoice) for `Operational Manager` / `Finance` override or rejection (`sales-orders.approve-credit`).
- Atomic `SO-YYYYMMDD-XXXX` sequential numbering, `bcmath` half-up `decimal(15,2)` totals, warehouse scoping with post-confirm visibility for scoped warehouse staff, and `status=ready_to_deliver` deep-link filter alias.

#### 2. Warehouse-Scoped Delivery Orders & COGS Snapshot (`/sales/delivery-orders`)
- Atomic stock-out (`DO-YYYYMMDD-XXXX`) integrated directly with `StockLedgerService` (`delivery_order_out`, hard-block anti-negative `422`), capturing per-line `delivery_order_items.unit_cost` (`>= 0.00`) COGS snapshots, progressing SO delivery status automatically, and surfacing Stock Card deep-links (`reference_type = 'delivery_order'`).
- Manager-only **`Cancel Posted DO`** (`delivery-orders.cancel-posted`, mandatory `cancellation_reason`) enforces 4 safety guards (posted status, non-closed SO, no active invoice claim, mandatory reason) and reverses stock via weighted-average `delivery_order_cancel_in` (supporting `'0.00'` snapshots from Opening Stock).

#### 3. Delivery-Linked Sales Invoices, Margin Isolation & AR KPIs (`/sales/sales-invoices`)
- Company-wide Accounts Receivable (`INV-YYYYMMDD-XXXX`) linking ≥1 posted Delivery Orders from the same SO via `sales_invoice_delivery_orders`, backed by a PostgreSQL partial unique index (`WHERE is_active_claim = true`) preventing double-billing while preserving claim history (`is_active_claim = false`) on `Cancel Draft` / `Void`.
- Enforces strict **COD `due_date === invoice_date`** locking (`422` on mismatch), computes `total_cogs`, `gross_profit`, and `gross_margin_percent` strictly gated behind `sales-invoices.view-margin` (sending `null` in Inertia JSON for `Sales` and other unauthorized roles), computes dynamic `Overdue` (`due_date < today`), and surfaces live AR KPI cards (*Outstanding AR*, *Overdue AR*, *Overdue Count*).

#### 4. Atomic Customer Payments & Void Payment (`/sales/customer-payments`)
- Atomic partial and full AR receipts (`RCP-YYYYMMDD-XXXX`) via `PaymentMethod` with `lockForUpdate()` anti-overpayment guards (`Unpaid` → `Partially Paid` → `Paid`).
- Company-wide Customer Payment Register and **`Void Payment`** (`customer-payments.void`, mandatory `void_reason`, locking `sales_invoices` before `customer_payments`) that atomically recalculates `paid_amount` and invoice status with zero edit/delete endpoints.

#### 5. Permission-Adaptive Executive Dashboard (`/dashboard`)
- Live on-demand `ExecutiveDashboardService` reusing `InventoryStockQueryService`, with period filters (`this_month`, `last_30_days`, `this_quarter`, `ytd`) clearly distinguishing **Period Metrics** (*Net Sales DPP*, *COGS*, *Gross Profit*, *Gross Margin %*, *Top 5 Customers*) from **Live Snapshots (*As of today*)** (*Outstanding/Overdue AR & AP*, *Inventory Valuation*, *Stock Attention*, and 7 deep-linked *Pending Actions*).
- Strict permission isolation: unauthorized dashboard blocks skip DB queries entirely and serialize as `null`; inventory KPIs, Stock Attention, and warehouse-relevant Pending Actions respect `accessibleWarehouseIds()`; custom roles without KPI access receive a `Welcome & Quick Shortcuts` fallback card.
- Zero-dependency pure SVG + Tailwind **6-Month Sales & Purchases Trend** chart (`SalesPurchaseTrendChart.vue`) with zero-scale guard, negative `gross_profit` baseline rendering, dark/light mode tokens, and interactive IDR tooltips.

---

#### Default System Role Matrix (Modules 1–5 — 70 Permissions)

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
| **Inventory Stocks** | All | `view` | `view` | `view` | `view` | `view` |
| **Stock Movements (Card)** | All | `view` | `view` | `view` | — | `view` |
| **Stock Transfers** | All | `view`, `create`, `ship`, `receive`, `cancel-in-transit` | `view` | `view`, `create`, `ship`, `receive` | — | `view` |
| **Stock Opnames** | All | `view`, `create`, `approve` | — | `view`, `create` | — | `view` |
| **Purchase Orders** | All | `view`, `create`, `approve`, `cancel`, `close` | `view`, `create`, `cancel`, `close` | `view` | — | `view` |
| **Goods Receipts** | All | `view`, `create`, `post`, `cancel-posted` | `view` | `view`, `create`, `post` | — | `view` |
| **Supplier Invoices** | All | `view` | `view` | — | — | `view`, `create`, `post`, `void` |
| **Supplier Payments** | All | `view`, `void` | `view` | — | — | `view`, `create`, `void` |
| **Sales Orders** | All | `view`, `create`, `approve-credit`, `cancel`, `close` | — | `view` | `view`, `create`, `cancel`, `close` | `view`, `approve-credit` |
| **Delivery Orders** | All | `view`, `create`, `post`, `cancel-posted` | — | `view`, `create`, `post` | `view` | `view` |
| **Sales Invoices** | All | `view`, `view-margin` | — | — | `view` | `view`, `view-margin`, `create`, `post`, `void` |
| **Customer Payments** | All | `view`, `void` | — | — | `view` | `view`, `create`, `void` |

---

## Tech Stack

| Layer | Technologies |
| :--- | :--- |
| **Backend** | PHP 8.5+ (`ext-bcmath`), Laravel 12, `spatie/laravel-permission` ^8.0, `spatie/laravel-activitylog` ^5.0, Inertia.js Laravel ^2.0, Ziggy ^2.4 |
| **Database** | PostgreSQL 19+ |
| **Frontend** | Vue 3.5 (`<script setup lang="ts">`), Inertia.js Vue 3 v2, TypeScript 5, Tailwind CSS 3.4, Radix-Vue, Lucide Vue Next, Vite 6 |
| **Testing & Quality** | PHPUnit 11.5 (against PostgreSQL), `vue-tsc`, Laravel Pint, ESLint, Prettier, GitHub Actions CI |

---

## Project Architecture & Key Invariants

Standard Laravel 12 directory structure organized cleanly by domain (no external `Modules/` package split):

```text
app/
├── Enums/                    # SystemRole, SystemPermission, StockMovementType, StockTransferStatus, StockOpnameType, StockOpnameStatus, PurchaseOrderStatus, GoodsReceiptStatus, SupplierInvoiceStatus, SupplierPaymentStatus, SalesOrderStatus, DeliveryOrderStatus, SalesInvoiceStatus, CustomerPaymentStatus, PaymentMethod
├── Http/
│   ├── Controllers/
│   │   ├── DashboardController.php
│   │   ├── Admin/            # UserController, RoleController, CompanyProfileController, AuditLogController
│   │   ├── Inventory/        # InventoryStockController, StockMovementController, StockTransferController, StockOpnameController
│   │   ├── Master/           # WarehouseController, CategoryController, UomController, ProductController, SupplierController, CustomerController
│   │   ├── Procurement/      # PurchaseOrderController, GoodsReceiptController, SupplierInvoiceController, SupplierPaymentController
│   │   └── Sales/            # SalesOrderController, DeliveryOrderController, SalesInvoiceController, CustomerPaymentController
│   ├── Middleware/           # EnsureUserIsActive, HandleInertiaRequests
│   └── Requests/
│       ├── Admin/            # FormRequests for staff, roles, company profile
│       ├── Inventory/        # FormRequests for stock transfers & stock opnames
│       ├── Master/           # FormRequests for warehouses, categories, uoms, products, suppliers, customers & credit terms
│       ├── Procurement/      # FormRequests for purchase orders, goods receipts, supplier invoices & AP payments
│       └── Sales/            # FormRequests for sales orders, delivery orders, sales invoices & customer payments
├── Models/                   # User, Role, CompanyProfile, Warehouse, Category, Uom, Product, Supplier, Customer, InventoryStock, StockMovement, StockTransfer, StockTransferItem, StockOpname, StockOpnameItem, PurchaseOrder, PurchaseOrderItem, GoodsReceipt, GoodsReceiptItem, SupplierInvoice, SupplierInvoiceItem, SupplierInvoicePayment, SalesOrder, SalesOrderItem, DeliveryOrder, DeliveryOrderItem, SalesInvoice, SalesInvoiceItem, CustomerPayment
├── Services/
│   ├── Dashboard/            # ExecutiveDashboardService
│   ├── Inventory/            # StockLedgerService, StockLedgerEntryData, InventoryStockQueryService, DocumentNumberGenerator, OpeningStockEligibility
│   ├── Procurement/          # PurchaseOrderService, GoodsReceiptService, SupplierInvoiceService
│   └── Sales/                # CustomerCreditService, SalesOrderService, DeliveryOrderService, SalesInvoiceService
└── Support/                  # AuditLogger (forensic tap & credential stripping), QueryFilter
database/
└── seeders/                  # RoleAndPermissionSeeder, CompanyProfileSeeder, MasterDataSeeder, InventorySeeder, ProcurementSeeder, SalesSeeder, DatabaseSeeder
resources/js/
├── components/               # AppLogo (live branding), AppSidebar, TemporaryPasswordBanner, dashboard/SalesPurchaseTrendChart.vue, ui/*
├── composables/              # usePermission()
├── pages/
│   ├── Dashboard.vue         # Permission-adaptive Executive Dashboard
│   ├── admin/                # users/, roles/, company-profile/, audit-logs/
│   ├── inventory/            # stocks/, stock-movements/, transfers/, stock-opnames/
│   ├── master/               # warehouses/, categories/, uoms/, products/, suppliers/, customers/
│   ├── procurement/          # purchase-orders/, goods-receipts/, supplier-invoices/, supplier-payments/
│   └── sales/                # sales-orders/, delivery-orders/, sales-invoices/, customer-payments/
└── types/                    # SharedData, CompanyBranding, User, Auth
routes/
├── admin.php                 # Permission-gated /admin/* routes
├── inventory.php             # Permission-gated /inventory/* routes
├── master.php                # Permission-gated /master/* routes
├── procurement.php           # Permission-gated /procurement/* routes
└── sales.php                 # Permission-gated /sales/* routes
tests/Feature/
├── Admin/                    # UserManagementTest, UserWarehouseScopingTest, RoleManagementTest, CompanyProfileTest, AuditLogViewerTest
├── Auth/                     # AuthHardeningTest + starter auth tests
├── Core/                     # RbacFoundationTest, AuditLogFoundationTest, PortfolioDemoSeederTest
├── Dashboard/                # ExecutiveDashboardTest
├── Inventory/                # StockLedgerServiceTest, StockBalanceViewerTest, StockCardViewerTest, StockTransferWorkflowTest, StockOpnameWorkflowTest
├── Master/                   # WarehouseManagementTest, CategoryManagementTest, UomManagementTest, ProductManagementTest, SupplierManagementTest, CustomerManagementTest
├── Procurement/              # PurchaseOrderWorkflowTest, GoodsReceiptWorkflowTest, SupplierInvoiceWorkflowTest, SupplierPaymentWorkflowTest
└── Sales/                    # SalesOrderWorkflowTest, DeliveryOrderWorkflowTest, SalesInvoiceWorkflowTest, CustomerPaymentWorkflowTest
```

**Core Invariants:**
- **Defense in depth:** Vue `usePermission().can(...)` hides unauthorized UI controls as a UX aid, while every backend route/controller enforces permissions (`403 Forbidden`).
- **Deterministic row locking:** Concurrent admin mutations lock `roles` (`ORDER BY id` when locking multiple) before `users` using `FOR UPDATE`, preventing both deadlocks and anti-lockout races; warehouse deactivation locks scoped-staff assignments atomically.
- **Non-destructive lifecycle & forensic integrity:** Users, audit logs, and all master data records are never hard-deleted or soft-deleted; credentials (`password`, `remember_token`) never enter `activity_log`.
- **Segregation of Duties (SoD):** Customer credit limits and payment terms are isolated behind `customers.manage-credit` on a separate endpoint from general customer profile updates.
- **Immutable stock ledger & deterministic locking:** All stock balance and movement mutations flow solely through `StockLedgerService` (`(warehouse_id ASC, product_id ASC)` row locking, integer-cents `bcmath` Moving Average Cost, anti-negative PostgreSQL `CHECK` constraints), complemented by the Stale Count Guard and 3-Layer Opening Stock Guard.
- **Strict 3-Way Matching & AP atomicity:** Supplier Invoices link posted Goods Receipts via a PostgreSQL partial unique index (`WHERE is_active_claim = true`) preventing double-billing while preserving claim history on cancel/void; AP payments and voids enforce `lockForUpdate()` anti-overpayment/recalculation guards; Manager `Cancel Posted GR` executes true Moving Average Cost reversal (`goods_receipt_cancel_out`).
- **O2C Canonical Lock Order, Credit Governance & Margin Anti-Leak:** All Sales mutations follow a single Canonical Lock Order (`customers → sales_orders → sales_order_items → delivery_orders → sales_invoices → inventory_stocks`); Delivery-Linked Sales Invoices enforce anti-double-billing via partial unique index (`WHERE is_active_claim = true`) and strict COD `due_date === invoice_date` locking; COGS/margin fields (`unit_cost`, `total_cogs`, `gross_profit`, `gross_margin_percent`) and unauthorized `/dashboard` blocks are strictly serialized as `null` (with unauthorized Dashboard queries skipped).
- **Consistent Business English:** Application UI, code, tests, and commits use English; PRD specs are written in Bahasa Indonesia.

---

## Getting Started

### Prerequisites
- PHP 8.5+ with `pdo_pgsql`, `bcmath`, `gd` (with WebP support), and `fileinfo` extensions
- Composer 2+
- Node.js 26+ & npm
- PostgreSQL 19+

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

## Production Docker Deployment

Titanium ERP ships a 3-stage FrankenPHP production image (`Dockerfile`) and an isolated Docker Compose stack (`docker-compose.prod.yml`):

- **Stage 1 (`vendor`):** `composer:2` installs `--no-dev` optimized autoloader dependencies.
- **Stage 2 (`assets`):** `node:26-alpine` runs `npm ci && npm run build` for Vue 3 / Vite production assets.
- **Stage 3 (`runtime`):** `dunglas/frankenphp:1-php8.5-alpine` with `pdo_pgsql`, `bcmath`, `gd`, `pcntl`, and built-in PHP 8.5 OPcache. Listens on `$PORT` (default `8080`) for portability across shared VPS Docker hosts and PaaS platforms (Railway/Render).

Validate the Compose configuration against the production template:

```bash
docker compose -f docker-compose.prod.yml --env-file .env.production.example config --quiet
```

For full step-by-step instructions covering shared-VPS isolation rules, `.env` hardening, first boot, Hostinger DNS, Nginx vhost setup, Certbot SSL, routine updates, manual `demo:reset`, and clean uninstall:

- [Shared-VPS Docker Deployment Playbook](docs/deployment/vps-shared-deployment.md) *(Bahasa Indonesia)*
- [Nginx Vhost Template (`erp.rezarizkiakbar.my.id`)](docs/deployment/nginx-erp.rezarizkiakbar.my.id.conf)

---

## Demo Accounts & Quick Walkthrough

`DatabaseSeeder` is idempotent and provisions **PT Titanium Jaya Distribusi** (`IDR`), all 6 system roles with **70 permissions**, 8 demo accounts (all with initial password **`password`**), realistic B2B master data (**3 warehouses**, **5 categories**, **5 UoMs**, **10 products**, **4 suppliers**, and **5 customers**), seeded **Inventory** records via `InventorySeeder` (Opening Stocks for `WH-JKT-01` & `WH-SBY-01` including `Out of Stock` `PPE-KIT-STD` and `Low Stock` `LUB-GRS-EP2` / `PPE-HLM-IND`, 3 Inter-Warehouse Stock Transfers `TRF-20261227-0001` Received / `TRF-20261227-0002` Shipped In-Transit / `TRF-20261227-0003` Draft, and 2 Periodic Stock Opnames `OPN-20261227-0003` Approved / `OPN-20261227-0004` Pending Approval), seeded **Procurement** records via `ProcurementSeeder` (6 Purchase Orders across `Received`, `Partially Received`, `Approved`, `Pending Approval`, `Closed Short`, and `Draft`; Goods Receipts including an unbilled Surabaya GR for 3-way match demo; `Paid`, overdue `Partially Paid`, and `Unpaid` Supplier Invoices; and AP Payments), and seeded **Sales** records via `SalesSeeder` spanning 3 months (7 Sales Orders across `Delivered` + `Paid` in T-2 months, `Partially Delivered` + overdue `Partially Paid` + unbilled DO in T-1 month, `Delivered` + `Unpaid` in current month, `Pending Credit Approval` triggered by overdue AR, COD `Confirmed` ready to deliver, `Closed Short` with an unbilled posted DO demonstrating `unbilled_closed_so`, and `Draft`):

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
1. Sign in as **`admin@titanium-erp.test`** to explore the full **Executive Dashboard** (all KPIs, Gross Margin, 6-Month Sales & Purchases SVG trend chart, Top 5 Customers, Stock Attention, and Pending Actions), Staff Management (with warehouse scope assignment), Role & Permission Matrix (70 permissions), Company Profile logo upload, Master Data, and 20-category Forensic Audit Logs.
2. Sign in as **`purchasing@titanium-erp.test`** to manage Categories, UoMs, Products, Suppliers, and Purchase Orders (Draft/Pending Approval/Close Short) while observing the Procurement-scoped Dashboard and read-only Warehouse & AP views.
3. Sign in as **`sales@titanium-erp.test`** to manage Customers (basic profile only — credit terms locked), create/confirm Sales Orders (observe `Pending Credit Approval` on `CUST-002`), and verify that COGS/Gross Margin are strictly hidden on Sales Invoices, Delivery Orders, and `/dashboard`.
4. Sign in as **`finance@titanium-erp.test`** to manage Customer Credit Terms (`Manage Credit Terms`), approve/reject SO credit overrides, post 3-Way Matching Supplier Invoices and Delivery-Linked Sales Invoices (including unbilled DOs and full Gross Margin visibility), and record/void AP & AR Payments.
5. Sign in as **`warehouse@titanium-erp.test`** to inspect scoped Inventory (`WH-JKT-01`), post Goods Receipts and Delivery Orders (including COD SO ready to deliver), view Stock Balances & Stock Card deep-links, create/ship Draft transfers or submit Stock Opnames, and verify `/dashboard` shows only `WH-JKT-01` inventory widgets.
6. Sign in as **`manager@titanium-erp.test`** to approve pending Purchase Orders, SO credit overrides, and Stock Opnames (`OPN-20261227-0004`), cancel posted Goods Receipts or Delivery Orders, or receive/cancel in-transit Stock Transfer `TRF-20261227-0002`.
7. Sign in as **`newstaff@titanium-erp.test`** to see the persistent temporary password reminder banner and clear it via **Settings → Password**.
8. Attempt to sign in as **`inactive@titanium-erp.test`** to verify login rejection and audit logging.

---

## Testing, Code Quality & CI

PHPUnit runs against **PostgreSQL** (`titanium_erp_testing`, configured in `phpunit.xml`). GitHub Actions runs tests (`.github/workflows/tests.yml` with `postgres:19`) and linting (`.github/workflows/lint.yml`) on every push and pull request to `main` and `develop`.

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
- [Module 5 PRD & Design Specification](docs/specs/2026-12-28-module-5-sales-dashboard-design.md) *(Bahasa Indonesia)*
- [Production Live Demo & Docker Deployment PRD Spec](docs/specs/2026-12-29-production-live-demo-design.md) *(Bahasa Indonesia)*
- [Shared-VPS Docker Deployment Playbook](docs/deployment/vps-shared-deployment.md) *(Bahasa Indonesia)*
- [Agent Guidelines & Domain Invariants](AGENTS.md)

## License

This project is open-sourced software licensed under the [MIT license](https://opensource.org/licenses/MIT).
