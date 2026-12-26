# Titanium ERP — System Design & Arsitektur (Modul 1 → Modul 2)

**Terakhir Diperbarui:** 2026-12-27  
**Cakupan Saat Ini:** Modul 1 (*Completed*) + Modul 2 (*Approved Spec*) + Titik Kait Modul 3–5  
**Studi Kasus:** **PT Titanium Jaya Distribusi** — Single-Company Internal B2B Wholesale/Trading ERP (Multi-Gudang)  
**Tech Stack:** PHP 8.2+ · Laravel 12 · PostgreSQL · Inertia.js v2 · Vue 3 (`<script setup lang="ts">`) · Tailwind CSS v3 · Radix-Vue · Spatie Permission & Activitylog

> **Kenapa Living Architecture ini ditulis dengan Mermaid.js di Markdown?**  
> Berbeda dengan file gambar eksternal (seperti `.drawio` / `.png`) yang mudah terpisah dan cepat basi ketika kode berubah, diagram Mermaid dirender secara *native* oleh GitHub langsung di dalam repository, bisa di-*review* lewat `git diff` di setiap commit/PR, dan terus bertumbuh dari Modul 1 hingga Modul 5 sebagai bukti pemahaman arsitektur untuk portofolio & *technical interview*.

---

## 1. Peta Evolusi 5 Modul MVP (*Big Picture*)

Diagram ini menunjukkan bagaimana setiap modul dibangun bertahap di atas fondasi modul sebelumnya sehingga tidak ada fitur yang berdiri sendiri sebagai CRUD dangkal:

```mermaid
flowchart LR
    subgraph M1["Modul 1: Core Foundation (Completed)"]
        A1["Hardened Internal Auth & Auto-Logout"]
        A2["6 System Roles + Spatie RBAC"]
        A3["Company Profile Singleton"]
        A4["Read-Only Forensic Audit Log (IP/UA)"]
    end

    subgraph M2["Modul 2: Master Data & Catalog (Approved Spec)"]
        B1["Warehouses + Staff Warehouse Scoping"]
        B2["Categories (Flat) + Single Base UoM"]
        B3["Products (SKU, Ref Price IDR, Min Stock)"]
        B4["Suppliers (AP Terms) & Customers (Credit SoD)"]
    end

    subgraph M3["Modul 3: Inventory & Stock Ledger (Planned)"]
        C1["Per-Warehouse Stock Balances"]
        C2["Inter-Warehouse Transfers & Stock Opname"]
        C3["Immutable Append-Only Stock Card"]
    end

    subgraph M4["Modul 4: Procurement P2P (Planned)"]
        D1["Purchase Order + Manager Approval"]
        D2["Goods Receipt (Auto Stock-In)"]
        D3["Supplier Accounts Payable (AP)"]
    end

    subgraph M5["Modul 5: Sales O2C & Executive (Planned)"]
        E1["Sales Order (Stock & Credit Limit Check)"]
        E2["Delivery Order (Auto Stock-Out)"]
        E3["Sales Invoice, AR Payments & Dashboard"]
    end

    M1 -->|"User, RBAC, Audit Core"| M2
    B1 -->|"accessibleBy / canAccessWarehouse"| M3
    B2 -->|"Single Base UoM (Zero Rounding Drift)"| M3
    B3 -->|"SKU & Min Stock"| M3
    B4 -->|"Supplier Payment Terms"| M4
    B4 -->|"Customer Credit Limit & Terms"| M5
    M3 -->|"Stock-In Hook"| M4
    M3 -->|"Stock-Out & Availability Hook"| M5
```

---

## 2. Arsitektur Lapisan Aplikasi & Request Security Pipeline

Titanium ERP memakai arsitektur **Monolit Modular Per-Domain** (*Inertia.js Server-Driven SPA*). Vue 3 + `usePermission()` hanya bertugas membantu UX (menyembunyikan menu/tombol), sedangkan **seluruh otorisasi dan integritas bisnis ditegakkan mutlak di backend Laravel**.

```mermaid
flowchart TD
    Browser["Browser · Vue 3 + TypeScript + Radix-Vue"]
    Shell["AppShell · AppSidebar (Platform, Master Data, Administration) · TemporaryPasswordBanner"]

    subgraph MW["Layer 2 · Global & Route Security Pipeline (Backend)"]
        M_Auth["1. auth Middleware (Session Check)"]
        M_Active["2. EnsureUserIsActive (Instant Auto-Logout if Inactive)"]
        M_Inertia["3. HandleInertiaRequests (Shared: company, auth.permissions, auth.warehouse_scope)"]
        M_RBAC["4. Spatie RBAC (Gate::before Super Admin + permission:resource.action)"]
    end

    subgraph Routes["Layer 3 · Domain Route & Controller Groups"]
        R_Admin["/admin/* (routes/admin.php) · Users (+Warehouse Scope), Roles, Company Profile, Audit Logs"]
        R_Master["/master/* (routes/master.php) · Warehouses, Categories, UoMs, Products, Suppliers, Customers"]
    end

    subgraph Guards["Layer 4 · Domain Invariants & Guards"]
        G_Lock["Anti-Lockout Guard (DB::transaction + lockForUpdate last Super Admin)"]
        G_Scope["Warehouse Scoping (Warehouse::accessibleBy + canAccessWarehouse + Anti-Escalation)"]
        G_SoD["Credit Segregation of Duties (customers.manage-credit + COD/Credit Cross-Validation)"]
        G_Norm["Data Hygiene (UPPERCASE Code/SKU, Active Relation Check, No Hard-Delete)"]
    end

    subgraph Audit["Layer 5 · Cross-Cutting Forensic Audit"]
        A_Tap["AuditLogger::bootForensicTap (Inject ip_address & user_agent, Strip Secrets)"]
        A_Log["Spatie LogsActivity + Explicit Pivot/SoD Events"]
    end

    DB[("PostgreSQL · Single-Company DB · FK restrictOnDelete · decimal(15,2)")]

    Browser --> Shell
    Shell -->|"Inertia XHR / HTTP (Ziggy route)"| M_Auth
    M_Auth --> M_Active
    M_Active --> M_Inertia
    M_Inertia --> M_RBAC
    M_RBAC --> R_Admin
    M_RBAC --> R_Master
    R_Admin --> G_Lock
    R_Admin --> G_Scope
    R_Master --> G_Scope
    R_Master --> G_SoD
    R_Master --> G_Norm
    G_Lock --> A_Log
    G_Scope --> A_Log
    G_SoD --> A_Log
    G_Norm --> A_Log
    A_Log --> A_Tap
    A_Tap --> DB
```

### Pemisahan Domain Route (`/admin/*` vs `/master/*`)
| Prefix | File Route | Controller Namespace | Pengguna Utama | Peran Arsitektur |
| :--- | :--- | :--- | :--- | :--- |
| `/admin/*` | `routes/admin.php` | `App\Http\Controllers\Admin\*` | `Super Admin`, `Operational Manager`, `Finance` | Administrasi sistem, siklus hidup staf (+ penugasan gudang), matriks RBAC, profil perusahaan, dan audit log *read-only*. |
| `/master/*` | `routes/master.php` | `App\Http\Controllers\Master\*` | Seluruh 6 peran operasional sesuai matriks permission | Data referensi harian (Gudang, Kategori, UoM, Produk, Supplier, Customer) yang kelak dirujuk transaksi Modul 3–5. |

---

## 3. Entity Relationship Diagram (ERD) — Modul 1 + Modul 2

Diagram ERD berikut menggambarkan skema database PostgreSQL setelah Modul 2 digabungkan di atas fondasi Modul 1. Perhatikan bagaimana tabel `users` menjadi jembatan antara **RBAC (Modul 1)** dan **Warehouse Scoping (Modul 2)** melalui pivot `user_warehouse`.

```mermaid
erDiagram
    roles {
        bigint id PK
        varchar name UK
        varchar guard_name
        boolean is_system
    }

    permissions {
        bigint id PK
        varchar name UK
        varchar guard_name
    }

    users {
        bigint id PK
        varchar name
        varchar email UK
        varchar phone
        varchar position
        boolean is_active
        boolean must_change_password
        boolean has_all_warehouse_access "Added in M2"
        timestamp last_login_at
    }

    company_profiles {
        bigint id PK "Singleton id=1"
        varchar name
        varchar tax_id
        varchar email
        varchar phone
        text address
        varchar currency_code "IDR"
        varchar logo_path
    }

    activity_log {
        bigint id PK
        varchar log_name "10 Categories (M1+M2)"
        varchar event
        text description
        varchar subject_type
        bigint subject_id
        bigint causer_id FK
        json properties "ip_address, user_agent"
        json attribute_changes "old vs attributes"
    }

    warehouses {
        bigint id PK
        varchar code UK "UPPERCASE max 30"
        varchar name
        text address
        varchar phone
        varchar pic_name
        boolean is_active
    }

    user_warehouse {
        bigint user_id PK,FK
        bigint warehouse_id PK,FK
        timestamp created_at
        timestamp updated_at
    }

    categories {
        bigint id PK
        varchar code UK "UPPERCASE max 30"
        varchar name UK "CI unique"
        text description
        boolean is_active
    }

    uoms {
        bigint id PK
        varchar code UK "UPPERCASE max 20"
        varchar name
        boolean is_active
    }

    products {
        bigint id PK
        varchar sku UK "UPPERCASE max 50"
        varchar name
        bigint category_id FK "restrictOnDelete"
        bigint uom_id FK "restrictOnDelete"
        decimal purchase_price "decimal(15,2) IDR"
        decimal selling_price "decimal(15,2) IDR"
        int min_stock "unsigned"
        text description
        boolean is_active
    }

    suppliers {
        bigint id PK
        varchar code UK "UPPERCASE max 30"
        varchar name
        varchar contact_person
        varchar email "lowercase"
        varchar phone
        text address
        varchar tax_id "NPWP"
        int payment_terms_days "0=COD, 1..365=NET"
        text notes
        boolean is_active
    }

    customers {
        bigint id PK
        varchar code UK "UPPERCASE max 30"
        varchar name
        varchar contact_person
        varchar email "lowercase"
        varchar phone
        text address
        varchar tax_id "NPWP"
        int payment_terms_days "0=COD, 1..365=NET"
        decimal credit_limit "decimal(15,2) 0=COD Only"
        text notes
        boolean is_active
    }

    roles ||--o{ users : "assigned (1 role/user)"
    roles }o--o{ permissions : "role_has_permissions"
    users ||--o{ activity_log : "causes"
    users ||--o{ user_warehouse : "scoped via"
    warehouses ||--o{ user_warehouse : "grants access to"
    categories ||--o{ products : "categorizes"
    uoms ||--o{ products : "measures (Single Base UoM)"
```

### Jembatan Data Kunci (Modul 1 → Modul 2 → Modul 3–5)
1. **`users` + `user_warehouse` + `warehouses`:** Memisahkan *feature permission* (Spatie RBAC) dari *row-level data access* (gudang mana yang boleh diakses staf). Helper `$user->accessibleWarehouseIds()` dan `Warehouse::accessibleBy($user)` langsung dipakai ulang untuk memfilter Kartu Stok, Mutasi Gudang, Goods Receipt, dan Delivery Order di Modul 3–5.
2. **`uoms` + `categories` → `products`:** Memakai `restrictOnDelete()` dan *Single Base UoM* per SKU sehingga Kartu Stok *append-only* di Modul 3 selalu mencatat kuantitas dalam satu satuan yang sama tanpa celah pembulatan konversi kemasan.
3. **`suppliers` & `customers`:** Menyediakan kontrak termin jatuh tempo (`payment_terms_days`) untuk AP Modul 4 dan AR Modul 5, serta plafon piutang (`credit_limit`) yang akan divalidasi otomatis saat pembuatan *Sales Order* di Modul 5.
4. **`activity_log`:** Memperluas `AuditLogController::CATEGORIES` dari 4 kategori Modul 1 menjadi 10 kategori (menambah `Warehouse`, `Category`, `Uom`, `Product`, `Supplier`, `Customer`), ditambah event eksplisit untuk perubahan pivot (`warehouse_access_updated`) dan perubahan kredit (`credit_terms_updated`).

---

## 4. Alur Kontrol Bisnis Kritis (*Sequence Diagrams*)

### 4.1 Staff-to-Warehouse Scoping & Anti-Eskalasi
Alur ini memperlihatkan bagaimana sistem menegakkan isolasi gudang pada level SQL dan Controller (mencegah IDOR lintas cabang) serta bagaimana perubahan cakupan staf di `/admin/users` direkam ke Audit Log.

```mermaid
sequenceDiagram
    actor WH as Warehouse Staff (Scope: WH-JKT-01)
    actor SA as Super Admin (All Warehouses)
    participant MW as Auth + Active + RBAC Middleware
    participant WC as WarehouseController
    participant UC as UserController
    participant DB as PostgreSQL
    participant AL as AuditLogger

    Note over WH,DB: Skenario 1 - Melihat Daftar Gudang (Ter-scope di SQL)
    WH->>MW: GET /master/warehouses
    MW->>WC: Lolos warehouses.view
    WC->>DB: Warehouse::accessibleBy(WH) -> WHERE id IN (WH-JKT-01)
    DB-->>WC: Hanya 1 baris (WH-JKT-01)
    WC-->>WH: 200 OK (WH-SBY-01 & WH-BDG-01 tidak pernah dikirim)

    Note over WH,DB: Skenario 2 - Mencoba Akses / Buat Gudang di Luar Scope
    WH->>MW: POST /master/warehouses (atau PUT /master/warehouses/WH-SBY-01)
    MW->>WC: Cek hasAllWarehouseAccess() / canAccessWarehouse()
    WC-->>WH: 403 Forbidden (Ditolak di Backend)

    Note over SA,AL: Skenario 3 - Super Admin Mengubah Cakupan Gudang Staf
    SA->>MW: PUT /admin/users/{andi} (Specific: WH-JKT-01, WH-SBY-01)
    MW->>UC: Lolos users.update + Anti-Escalation Check
    UC->>DB: DB::transaction -> Update flag & sync user_warehouse pivot
    UC->>AL: AuditLogger::record("User", "warehouse_access_updated", old vs new)
    AL->>DB: Simpan activity_log + ip_address & user_agent
    UC-->>SA: 302 Redirect + Flash Success
```

### 4.2 Customer Credit Segregation of Duties (`customers.manage-credit`)
Alur ini menggambarkan pemisahan wewenang antara tim `Sales` (pembuat pesanan/profil pelanggan) dan tim `Finance` / `Operational Manager` (pengontrol risiko piutang).

```mermaid
sequenceDiagram
    actor Sales as Sales Staff (Tanpa manage-credit)
    actor Fin as Finance Staff (Ada manage-credit)
    participant MW as Permission Middleware
    participant CC as CustomerController
    participant Val as UpdateCustomerCreditTermsRequest
    participant DB as PostgreSQL
    participant AL as AuditLogger

    Note over Sales,DB: Skenario 1 - Sales Membuat Customer (Walau Payload Kredit Disisipkan)
    Sales->>MW: POST /master/customers (name, credit_limit=500jt, terms=30)
    MW->>CC: Lolos customers.create
    CC->>CC: User tidak punya customers.manage-credit -> Paksa credit_limit=0 & terms=0 (COD)
    CC->>DB: INSERT customers (credit_limit=0.00, payment_terms_days=0)
    DB->>AL: LogsActivity (Customer created)
    CC-->>Sales: 302 Redirect (Tersimpan sebagai COD Only)

    Note over Sales,MW: Skenario 2 - Sales Menembak Endpoint Credit Terms Langsung
    Sales->>MW: PATCH /master/customers/{id}/credit-terms
    MW-->>Sales: 403 Forbidden (Missing permission: customers.manage-credit)

    Note over Fin,AL: Skenario 3 - Finance Mengatur Plafon Kredit & Termin
    Fin->>MW: PATCH /master/customers/{id}/credit-terms
    MW->>Val: Lolos customers.manage-credit
    alt Kombinasi Timpang (misal NET 30 tapi credit_limit = 0)
        Val-->>Fin: 422 Unprocessable Entity (Wajib COD 0/0 atau Kredit >0/>0)
    else Kombinasi Valid (misal NET 30 & credit_limit = Rp 150jt)
        Val->>CC: Validated
        CC->>DB: UPDATE customers SET payment_terms_days=30, credit_limit=150000000
        CC->>AL: AuditLogger::record("Customer", "credit_terms_updated", old vs new)
        AL->>DB: Simpan activity_log + ip_address & user_agent
        CC-->>Fin: 302 Redirect + Flash Success
    end
```

---

## 5. Siklus Hidup Entitas Master Data (*No Hard-Delete State*)

Seluruh 6 entitas master data mengikuti siklus hidup yang sama dengan model `User` di Modul 1 untuk menjamin integritas *foreign key* dokumen transaksi Modul 3–5.

```mermaid
stateDiagram-v2
    [*] --> Active : Create (Kode UPPERCASE + Cek Relasi Aktif)
    Active --> Inactive : PATCH toggle-status (is_active = false)
    Inactive --> Active : PATCH toggle-status (is_active = true)

    note right of Active
        Boleh dipilih pada form baru
        (Produk baru, Penugasan Gudang baru,
        PO/SO/Mutasi di Modul 3-5)
    end note

    note right of Inactive
        Tidak pernah di-hard-delete.
        Tetap utuh pada produk lama,
        penugasan staf historis, dan
        dokumen transaksi terdahulu.
        Diblokir untuk referensi baru.
    end note
```

---

## 6. Ringkasan Keputusan Arsitektur (*Trade-Offs untuk Diskusi Interview*)

| Keputusan Desain | Alternatif yang Ditolak | Alasan & Dampak Bisnis/Teknis |
| :--- | :--- | :--- |
| **Single-Company Internal ERP** | Multi-tenant SaaS (`company_id` di semua tabel) | Fokus penuh pada kedalaman aturan distribusi multi-gudang tanpa beban isolasi tenant/billing yang di luar studi kasus PT Titanium Jaya Distribusi. |
| **Monolit Per-Domain (`/admin/*`, `/master/*`)** | *Strict Modular Monolith* (`Modules/*`) atau gabung semua di `/admin/*` | Memisahkan administrasi IT vs operasional harian secara jelas, namun tetap minim gesekan *tooling* Laravel + Inertia + TypeScript. |
| **No Hard-Delete (`is_active` + `restrictOnDelete`)** | Hard-delete atau Soft-delete (`deleted_at`) | Di ERP, penghapusan data master mematahkan FK histori & audit. Toggle `is_active` menjaga seluruh laporan & kartu stok lama tetap konsisten selamanya. |
| **Warehouse Scope M:N (`user_warehouse` + `has_all_warehouse_access`)** | Kolom tunggal `users.warehouse_id` | Mendukung staf HQ (*All Warehouses*), staf cabang tunggal (`1` gudang), maupun supervisor regional (`2+` gudang) secara bersih. |
| **Single Base UoM per SKU** | Multi-UoM dengan tabel faktor konversi | Menghindari bug pembulatan pecahan desimal pada Kartu Stok *append-only* (Modul 3) serta menjaga 5 modul MVP selesai tuntas tanpa *scope creep*. |
| **Credit Segregation of Duties (`customers.manage-credit`)** | Menyatu di `customers.update` | Kontrol internal B2B nyata: `Sales` tidak dapat menaikkan batas kredit pelanggan sendiri; perubahan kredit lewat endpoint & event audit tersendiri + validasi konsisten COD vs Kredit. |
| **PostgreSQL `decimal(15,2)` & `LOWER(...) LIKE`** | `float`/`double` & `LIKE` polos | Menjamin akurasi nilai uang IDR bebas *floating-point drift* dan memastikan pencarian tetap *case-insensitive* di PostgreSQL. |
