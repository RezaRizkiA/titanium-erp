# Titanium ERP

Single-company internal B2B wholesale distribution ERP modeling **PT Titanium Jaya Distribusi**. Built with Laravel 12, PostgreSQL, Inertia.js v2, Vue 3, TypeScript, Tailwind CSS v3, and Radix-Vue.

## Status

- **Module 1 — Core Foundation, RBAC, Company Profile & Audit Log:** Complete & verified
  - Hardened internal auth (no public registration or self-deletion, active-session enforcement, inactive SMTP reset guard)
  - Staff management with temporary password workflow, persistent reminder banner, and anti-lockout rules
  - 6-role RBAC matrix with `Super Admin` protection and delegated-permission escalation guards (`spatie/laravel-permission`)
  - Company profile settings with locked `IDR` currency, safe logo uploads, and live sidebar branding
  - Read-only forensic audit log viewer (`spatie/laravel-activitylog`) with IP, User-Agent, and diff details

## Prerequisites

- PHP 8.2+ (with `pdo_pgsql`, `gd`, and `fileinfo` extensions)
- Composer
- Node.js 20+ & npm
- PostgreSQL 16+

## Local Setup

```bash
composer install
npm install
cp .env.example .env
php artisan key:generate
```

Configure PostgreSQL credentials in `.env`, then migrate, seed, build assets, and link public storage (required for uploaded company logos):

```bash
php artisan migrate:fresh --seed
php artisan storage:link
npm run build
```

Run the development servers:

```bash
composer dev
```

## Demo Accounts

All seeded demo accounts use the initial password `password`:

| Email | Role | Active | Temp Password Banner |
| :--- | :--- | :---: | :---: |
| `admin@titanium-erp.test` | `Super Admin` | Yes | No |
| `manager@titanium-erp.test` | `Operational Manager` | Yes | No |
| `purchasing@titanium-erp.test` | `Purchasing` | Yes | No |
| `warehouse@titanium-erp.test` | `Warehouse` | Yes | No |
| `sales@titanium-erp.test` | `Sales` | Yes | No |
| `finance@titanium-erp.test` | `Finance` | Yes | No |
| `newstaff@titanium-erp.test` | `Sales` | Yes | Yes |
| `inactive@titanium-erp.test` | `Warehouse` | No | No |

## Verification

Ensure the PostgreSQL test database (`titanium_erp_testing` by default in `phpunit.xml`) exists before running tests:

```bash
php artisan test
npx vue-tsc --noEmit
npm run build
./vendor/bin/pint --test
```
