# Titanium ERP — PRD & Spesifikasi Desain Fase System Hardening & Operational Resilience

**Tanggal:** 2026-12-30  
**Status:** Approved  
**Studi Kasus Bisnis:** Perusahaan Distribusi / Trading B2B Multi-Gudang (*PT Titanium Jaya Distribusi*)  
**Model Sistem:** Single-Company Internal ERP (Non-SaaS, Multi-Gudang)  
**Prasyarat:** Modul 1–5 & Fase Production Live Demo (*Completed & Verified*)

---

## 1. Tujuan & Ruang Lingkup (*Intent, Goals, Non-Goals, Anti-Goals*)

### 1.1 Tujuan & Latar Belakang (*Intent & Why*)
Setelah 5 modul MVP **Titanium ERP** (`Core Foundation`, `Master Data`, `Inventory`, `Procurement`, `Sales & Executive Dashboard`) dan deployment *Public Live Demo* berjalan di production, audit sistem desain mendalam terhadap codebase mengungkap beberapa celah arsitektural nyata pada 3 pilar utama:
1. **Pilar 3 — Authorization & Trust Boundaries:** sesi & `remember_token` tidak gugur saat password diubah/di-reset, ketidaksinkronan *warehouse scoping* pada AP/AR, Dashboard KPI/Pending Actions, Audit Log, dan daftar User, belum adanya *privilege ceiling* untuk delegasi admin non-SuperAdmin, serta belum lengkapnya HTTP security headers, `TRUSTED_PROXIES` pinning, dan rate limiting.
2. **Pilar 1 — Concurrency & Idempotency:** risiko *duplicate partial payment* (AP/AR) dan *duplicate draft document* pada double-submit/retry, serta *READ COMMITTED split-read anomaly* pada `CustomerCreditService::evaluate()` yang dapat meloloskan SO melebihi *credit limit* atau menyebabkan *double-count* eksposur.
3. **Pilar 5 — Operational Resilience (Production + Public Live Demo):** permukaan sabotase pada *Public Live Demo* (system roles permissions, defacement Company Profile di `/login`, perubahan atribut 8 akun seed, penonaktifan seluruh master data, spam SMTP/Cartesian-join DoS), `demo:reset` yang non-atomic (memicu HTTP 500 storm) serta berisiko OOM-kill di container `scheduler` `128m`, healthcheck `/up` yang tidak memeriksa kesiapan schema, ketidakcocokan thread/memory FrankenPHP di container `512m`, belum adanya custom error page Inertia, dan belum adanya skrip/runbook backup PostgreSQL.

Fase ini memaketkan seluruh perbaikan ketiga pilar tersebut menjadi satu inisiatif **System Hardening & Operational Resilience** tanpa menambah komponen infrastruktur eksternal (tetap murni **Laravel 12 + PostgreSQL + FrankenPHP**).

### 1.2 Goals
1. **Track A — Security & Authorization Trust Boundaries:** Menutup celah pencabutan sesi pasca-ubah/reset password, menyelaraskan *warehouse-scoped fallback* (Opsi A+) pada AP/AR, Dashboard, Audit Log, dan Users, menerapkan *privilege ceiling* bagi delegasi admin non-SuperAdmin, serta melengkapi HTTP security headers, `TRUSTED_PROXIES` pinning, dan rate limiting.
2. **Track B — Concurrency, Credit-Limit Consistency & Idempotency:** Menghilangkan *split-read anomaly* kredit customer lewat konsistensi lock `customers`, membangun engine *idempotency key* reusable untuk Payment & Create Dokumen (backend + composable frontend), dan melengkapi DB-level constraint minor.
3. **Track C — Public Demo Surgical Guardrails & Atomic Reset:** Melindungi aset inti demo agar tidak bisa disabotase/di-DoS pengunjung tanpa mematikan pengalaman eksplorasi fitur, serta menjadikan `demo:reset` atomic dengan halaman `503` bersih, headroom RAM `scheduler` aman, dan healthcheck `/up` yang *schema-aware*.
4. **Track D — Production Runtime, Error UX & Backup:** Menyelaraskan tuning FrankenPHP/PHP untuk container `512m`, caching `CompanyProfile` di Inertia, `statement_timeout` PostgreSQL, custom Inertia `Error.vue` + Blade fallback, penyelarasan `QUEUE_CONNECTION`, jadwal opt-in `activitylog:clean`, serta skrip + runbook backup/restore PostgreSQL.

### 1.3 Non-Goals
* **Tidak menambah infrastruktur baru:** Tidak menambahkan container Redis, message broker, maupun dedicated queue worker container di fase ini.
* **Tidak membangun fitur bisnis/UI baru:** Cetak PDF, ekspor Excel/CSV, Retur (Credit/Debit Note), Double-Entry General Ledger, dan redesain UI berada di luar cakupan fase ini dan akan dibahas di fase berikutnya.
* **Tidak mengubah mode runtime FrankenPHP:** Tetap menggunakan *classic PHP mode* (bukan Octane/Worker mode) demi keamanan state Spatie Permission, Auth, dan Inertia.

### 1.4 Anti-Goals (Kondisi Gagal Meskipun Kode Jalan)
* Sesi lama atau cookie `remember_web_*` masih dapat mengakses ERP setelah Admin me-reset password atau user mengganti password-nya.
* User terbatas gudang (`has_all_warehouse_access = false`) masih dapat melihat atau memutasi AP/AR, KPI/Pending Actions Dashboard, Audit Log, atau daftar staff milik gudang lain.
* Pembayaran parsial (AP/AR) atau pembuatan draft dokumen tercatat ganda ketika request dikirim ulang dengan `Idempotency-Key` yang sama, atau pembayaran cicilan ke-2 yang sah di modal yang sama gagal karena key tidak di-rotate.
* Transaksi paralel `SalesInvoiceService::post()` dan `SalesOrderService::confirm()` meloloskan order melebihi `credit_limit`.
* Pengunjung Public Demo (`DEMO_MODE=true`) dapat menghapus permission 5 system role, mengubah nama/logo Company Profile di `/login`, mengubah nama/telepon/jabatan 8 akun seed, mengakali proteksi master data lewat *rename-then-deactivate*, mengirim email SMTP nyata, atau memicu Cartesian-join DoS di Dashboard.
* Eksekusi `demo:reset` menimbulkan raw HTTP 500 pada request live, mengalami OOM-kill di container `scheduler`, meninggalkan `/up` tetap `200 OK` saat tabel inti hilang, atau menghapus flag `demo-resetting.json` aktif ketika container lain restart.
* Penambahan CSP di production mematahkan Vite HMR di local dev (`docker-compose.dev.yml`), inline `@routes` Ziggy, atau `fonts.bunny.net`.

---

## 2. Pendekatan Arsitektur yang Dipertimbangkan (*Approaches*)

### Pendekatan 1 — Zero-Extra-Infra Modular Hardening (1 Spec Terpadu, 4 Track Terurut) *(Dipilih)*
* **Gambaran:** Seluruh hardening dibangun langsung di atas modular monolith **Laravel 12 + PostgreSQL + FrankenPHP** dalam 4 track berurutan (A → B → C → D) tanpa menambah service container baru.
* **Alasan Dipilih:** Selaras dengan keputusan menggabungkan ketiga pilar dalam satu fase, zero overhead RAM tambahan di shared VPS, tidak menambah titik kegagalan baru, dan menghindari modifikasi berulang pada file inti yang saling beririsan (`bootstrap/app.php`, `HandleInertiaRequests`, `UserController`, `RoleController`, `ExecutiveDashboardService`).
* **Trade-off:** Cakupan 1 proyek penuh (~8–10 task TDD terstruktur), sehingga harus dieksekusi disiplin per track dengan verifikasi PHPUnit + `vue-tsc` + `npm run build` di tiap langkah.

### Pendekatan 2 — Infrastructure-First (Tambah Redis + Edge Offloading) *(Tidak Dipilih)*
* **Gambaran:** Memindahkan `sessions`, `cache`, rate limiter, dan `idempotency_keys` ke container Redis baru serta memindahkan sebagian besar proteksi ke Nginx/Caddy.
* **Alasan Ditolak:** Menambah konsumsi RAM dan failure mode baru di shared VPS, serta *over-engineering* untuk beban internal B2B ERP. Selain itu, `idempotency_keys` lebih kuat secara konsistensi bila berada di PostgreSQL yang sama dengan ledger transaksi.

### Pendekatan 3 — Split Menjadi 2 Proyek Terpisah *(Tidak Dipilih)*
* **Gambaran:** Memisahkan *Backend Security & Concurrency* dan *Demo & Ops Resilience* ke dua siklus Spec/Plan/MR terpisah.
* **Alasan Ditolak:** Banyak komponen inti yang disentuh berulang kali di dua siklus, dan pengguna memilih memaketkan ketiga pilar sekaligus sebelum beralih ke pengembangan fitur/UI.

---

## 3. Track A — Security & Authorization Trust Boundaries

### A.1 Pencabutan Sesi & `remember_token` Pasca-Ubah/Reset Password
1. **`bootstrap/app.php`:** Daftarkan `Illuminate\Session\Middleware\AuthenticateSession` di middleware stack `web` (setelah `StartSession`) agar ketidakcocokan password hash otomatis menggugurkan sesi lain secara native.
2. **`Admin\UserController::resetPassword()`:** Di dalam `DB::transaction()` setelah `lockForUpdate()`, rotasi `$lockedUser->setRememberToken(Str::random(60))` bersamaan dengan update password + `must_change_password = true`, lalu hapus seluruh baris sesi milik `$lockedUser->id` di tabel `sessions` (ketika `config('session.driver') === 'database'`).
3. **`Settings\PasswordController::update()`:** Rotasi `remember_token`, simpan password baru, hapus seluruh baris `sessions` lain milik `$user->id` (`where('id', '!=', $request->session()->getId())`), panggil `Auth::logoutOtherDevices($validated['password'])` (ketika guard session aktif), dan panggil `$request->session()->regenerate()`.
4. **`Auth\NewPasswordController::store()`:** Pertahankan rotasi `remember_token` yang sudah ada dan tambahkan penghapusan seluruh baris `sessions` milik `$user->id` setelah reset berhasil.

### A.2 *Warehouse-Scoped Fallback* pada AP/AR, Dashboard, Audit Log & Users (Keputusan #1 — Opsi A+)
* **Model & Scope AP/AR:**
  * Tambahkan `scopeVisibleTo(Builder $query, User $user)` dan `isVisibleTo(User $user): bool` pada `SupplierInvoice`, `SupplierInvoicePayment`, `SalesInvoice`, dan `CustomerPayment`:
    * Jika `$user->accessibleWarehouseIds() === null` (`has_all_warehouse_access = true`): query tidak difilter (100% *company-wide*, mempertahankan perilaku penuh untuk `Super Admin` & `Finance` pusat).
    * Jika `$user->accessibleWarehouseIds()` berupa array ID gudang: filter melalui relasi parent `purchase_orders.warehouse_id` (untuk AP) atau `sales_orders.warehouse_id` (untuk AR).
* **Enforcement 3 Lapis pada AP/AR:**
  * Ditegakkan pada FormRequests, Controllers (`SupplierInvoiceController`, `SupplierPaymentController`, `SalesInvoiceController`, `CustomerPaymentController` di seluruh aksi `index`, `create`, `store`, `show`, `edit`, `update`, `cancel`, `post`, `void`), **dan** di dalam `DB::transaction()` setelah `lockForUpdate()` pada `SupplierInvoiceService` & `SalesInvoiceService` (`abort_unless($actor->canAccessWarehouse($warehouseId), 403)`).
  * **Blind Spot #4 (Konflik Nomor Faktur Supplier):** Pesan error duplikat `supplier_invoices_active_supplier_number_unique` dipastikan tetap generik (`"This supplier invoice number is already recorded for the selected supplier."`) tanpa membocorkan nomor dokumen, PO, atau gudang lain.
* **Penyelarasan `ExecutiveDashboardService` & `Dashboard.vue` (Blind Spot #1):**
  * `buildPendingActions()`: wajib menerapkan `->visibleTo($user)` pada `so_pending_credit_approval`, `po_pending_approval`, `unbilled_posted_dos`, dan `unbilled_posted_grs` agar 100% konsisten dengan halaman drill-down.
  * `buildSalesKpis()`, `buildProcurementKpis()`, `buildMonthlyTrend()`, dan `buildTopCustomers()`: bila `$user->accessibleWarehouseIds() !== null`, lakukan join ke `sales_orders` / `purchase_orders` dan filter `whereIn('warehouse_id', $warehouseIds)`.
  * Tambahkan field `is_warehouse_scoped: bool` pada payload Dashboard, dan tampilkan indikator jelas di `resources/js/pages/Dashboard.vue` (*"Showing figures scoped to your assigned warehouses"*) saat bernilai `true`.
* **Pembatasan Audit Log & Daftar Staff (Blind Spot #2):**
  * `Admin\AuditLogController::index()`: wajib `$request->user()->hasAllWarehouseAccess()` (`abort(403)` jika false). Di frontend sidebar, sembunyikan menu **Audit Logs** bila `!auth.user.has_all_warehouse_access`.
  * `Admin\UserController::index()`: bila `$actor->accessibleWarehouseIds() !== null`, filter daftar user sehingga hanya menampilkan diri sendiri dan staff non-SuperAdmin dengan `has_all_warehouse_access = false` yang seluruh gudangnya berada di dalam cakupan gudang actor (tidak membocorkan Super Admin atau staff cabang lain).
* **Trade-Off Bisnis Terdokumentasi (Blind Spot #3):**
  * `CustomerCreditService::evaluate()` **tetap menghitung eksposur kredit secara company-wide** (tidak difilter per gudang) agar customer tidak dapat membypass `credit_limit` dengan membuat order bersamaan di beberapa gudang.

### A.3 *Privilege Ceiling* pada Delegasi Admin Non-SuperAdmin *(Design Call — Diperluas ke Target Eksisting)*
* **Aturan Inti:** Seorang user non-SuperAdmin tidak boleh memberikan, mencabut, atau mengambil alih hak akses yang lebih tinggi dari himpunan permission miliknya sendiri.
* **`Admin\UserController` (`store`, `update`, `toggleStatus`, `resetPassword`, `index`):**
  * Larang user mengubah **role miliknya sendiri** pada `update()` (`403` / `422`).
  * Untuk actor non-SuperAdmin:
    * Pada `store()` & `update()`: larang menetapkan role target yang memiliki permission di luar himpunan permission actor (`array_diff($targetRolePerms, $actorPerms) !== []` → `403`).
    * Pada `update()`, `toggleStatus()`, dan `resetPassword()`: larang memutasi target user yang role **saat ini** memiliki permission di luar himpunan permission actor (`403`) — menutup celah *account takeover* terhadap role yang lebih tinggi (misal `Operational Manager` dengan `users.update` me-reset password `Finance`).
    * Pada `index()`: filter daftar `roles` yang dapat dipilih di form create/edit agar hanya menampilkan role yang memenuhi *privilege ceiling* actor.
* **`Admin\RoleController` (`store`, `update`, `destroy`):**
  * Untuk actor non-SuperAdmin:
    * Pada `store()` & `update()`: larang menetapkan permission di luar himpunan permission actor (`403`).
    * Pada `update()` & `destroy()`: larang memodifikasi atau menghapus role miliknya sendiri, maupun role yang permission **saat ini** melampaui himpunan permission actor (`403`).

### A.4 HTTP Security Headers, Trusted Proxies, Rate Limiting & Logo Upload
1. **Pemisahan Header Caddy vs Laravel CSP *(Design Call)*:**
   * **`docker/Caddyfile`** (dipakai bersama oleh `Dockerfile` prod dan `Dockerfile.dev`): hanya menyetel header keamanan non-CSP (`X-Frame-Options: DENY`, `X-Content-Type-Options: nosniff`, `Referrer-Policy: strict-origin-when-cross-origin`, `Permissions-Policy: camera=(), microphone=(), geolocation=()`) agar aset statis (`/storage/*`, `/build/*`) terlindungi tanpa mematahkan Vite HMR di local dev.
   * **Middleware `App\Http\Middleware\SecurityHeaders`** (terdaftar di `bootstrap/app.php` stack `web`):
     * Memastikan header non-CSP di atas selalu hadir pada semua respons HTML/Inertia (termasuk saat dijalankan tanpa Caddy).
     * Mengelola **`Content-Security-Policy` secara eksklusif** (tidak diduplikasi di Caddyfile):
       * Dilewati (*skip*) saat `app()->isLocal()` agar Vite HMR (`localhost:5173` / `ws://`) berjalan normal.
       * Di non-local/production: menggunakan per-request nonce via `Vite::useCspNonce()` dan meneruskannya ke `@routes(nonce: \Illuminate\Support\Facades\Vite::cspNonce())` di `resources/views/app.blade.php` (bila Ziggy mendukung atribut `nonce` pada directive `@routes`, atau passing nonce via Blade `@routes(nonce: ...)`).
       * Policy: `default-src 'self'; script-src 'self' 'nonce-{nonce}'; style-src 'self' 'unsafe-inline' https://fonts.bunny.net; img-src 'self' data: blob:; font-src 'self' data: https://fonts.bunny.net; connect-src 'self'; frame-ancestors 'none'; base-uri 'self'; form-action 'self'`. *(Catatan untuk builder: verifikasi kompatibilitas `@routes(nonce: ...)` di versi `tightenco/ziggy` terpasang saat planning; jika perlu helper/atribut manual, pastikan zero console CSP violation pada `npm run build`.)*
2. **`TRUSTED_PROXIES` & Template Nginx:**
   * Ubah `.env.production.example`: `TRUSTED_PROXIES=127.0.0.1,172.16.0.0/12` (menggantikan `*`).
   * Perbarui `docs/deployment/nginx-erp.rezarizkiakbar.my.id.conf`: gunakan `proxy_set_header X-Forwarded-For $remote_addr;` (mencegah IP spoofing dari header klien eksternal; dokumentasikan catatan bila memakai Cloudflare), tambah `proxy_set_header X-Forwarded-Host $host;`, dan sertakan komentar rekomendasi HSTS setelah Certbot aktif.
3. **Named Rate Limiters (`AppServiceProvider::boot()`):**
   * `auth-sensitive`: `5` request/menit per `ip|email` (atau `ip|user_id`) diterapkan pada `POST /forgot-password`, `POST /reset-password`, `POST /confirm-password`, `PUT /settings/password`.
   * `erp-writes`: `60` request/menit per `user_id|ip` (`30` request/menit saat `DEMO_MODE=true`) diterapkan pada seluruh route mutasi (`POST`/`PUT`/`PATCH`/`DELETE`) di `routes/{admin,master,inventory,procurement,sales,settings}.php`.
4. **Hardening Upload Logo Perusahaan:**
   * Tambahkan aturan `image`, `dimensions:max_width=2048,max_height=2048` pada `UpdateCompanyProfileRequest`.
   * Kunci baris `CompanyProfile::query()->whereKey(1)->lockForUpdate()->first()` di dalam `DB::transaction()` saat mengganti/menghapus logo di `CompanyProfileController` untuk mencegah *orphan file* akibat upload konkuren.

---

## 4. Track B — Concurrency, Credit-Limit Consistency & Idempotency

### B.1 Menutup *READ COMMITTED Split-Read Anomaly* pada `CustomerCreditService`
* **Akar Masalah:** `CustomerCreditService::evaluate()` menjalankan 3 query `SELECT` terpisah (`unpaid_ar`, `unbilled_active_so`, `unbilled_closed_so`) pada isolasi default PostgreSQL `READ COMMITTED`. Saat `SalesOrderService::confirm()` memegang lock `customers`, mutasi Invoice dan `closeShort`/`cancel` pada SO tidak mengunci `customers`, sehingga commit yang terjadi di tengah 3 query tersebut dapat menghilangkan nilai transaksi (bypass credit limit) atau menghitungnya dua kali (*false credit escalation*).
* **Solusi (Deadlock-Free Parent-First Lock Graph):**
  * Standarisasi lock order Sales: `customers → sales_orders → sales_order_items → delivery_orders (id ASC) → sales_invoices → customer_payments`.
  * Kunci baris `customers` **paling pertama** di dalam `DB::transaction()` (`Customer::query()->whereKey($customerId)->lockForUpdate()->firstOrFail()`) disertai verifikasi ulang `$locked->customer_id === $customer->id` (mengikuti pola `SalesOrderService::confirm()`) pada 6 metode berikut:
    1. `SalesInvoiceService::post()`
    2. `SalesInvoiceService::void()`
    3. `SalesInvoiceService::recordPayment()`
    4. `SalesInvoiceService::voidPayment()`
    5. `SalesOrderService::closeShort()`
    6. `SalesOrderService::cancel()`

### B.2 Reusable Idempotency Engine (Keputusan #3 — Opsi A)
1. **Migrasi Tabel `idempotency_keys`:**
   * Kolom: `id`, `user_id` (FK `users` cascade/restrict), `route_name` (`string(120)`), `key` (`string(64)`), `request_hash` (`char(64)`), `status` (`string(20)` — `'processing'` | `'completed'`), `response_status` (`smallInteger` nullable), `redirect_url` (`text` nullable), `flash_success` (`text` nullable), `flash_error` (`text` nullable), `expires_at` (`timestamp`), `timestamps`.
   * Constraint & Index: `UNIQUE (user_id, route_name, key)` dan index `expires_at`.
2. **Middleware `App\Http\Middleware\EnsureIdempotentRequest` (alias `idempotent`):**
   * Dipasang pada 10 route `POST` finansial & pembuatan dokumen:
     * **Payments:** `procurement.supplier-invoices.payments.store`, `sales.sales-invoices.payments.store`
     * **Procurement Create:** `procurement.purchase-orders.store`, `procurement.goods-receipts.store`, `procurement.supplier-invoices.store`
     * **Sales Create:** `sales.sales-orders.store`, `sales.delivery-orders.store`, `sales.sales-invoices.store`
     * **Inventory Create:** `inventory.transfers.store`, `inventory.stock-opnames.store`
   * **Perilaku Header:**
     * Membaca header `Idempotency-Key` (trimmed).
     * Jika header **tidak dikirim**: request tetap diproses normal (menjaga kompatibilitas test & direct call lama).
     * Jika header **dikirim** tapi tidak valid (harus format UUID standar): kembalikan `422`.
   * **Canonical Request Hash:** SHA-256 dari JSON payload input yang key-nya diurutkan secara rekursif (mengecualikan `_token`, `_method`, `idempotency_key`).
   * **Eksekusi Atomik:**
     1. `INSERT` baris baru dengan `status = 'processing'`, `expires_at = now()->addHours(24)`.
     2. Jika kena unique violation (`23505`): baca baris eksisting:
        * Jika `expires_at <= now()`: hapus baris kedaluwarsa dan ulangi `INSERT` satu kali.
        * Jika `request_hash` tidak sama: tolak (`409` untuk JSON / redirect back dengan flash error `"Idempotency key conflict: please refresh and try again."` untuk Inertia/web).
        * Jika `status === 'processing'`: tolak aman (`409` / redirect back dengan flash error `"This request is already being processed."`).
        * Jika `status === 'completed'`: **replay** redirect ke `redirect_url` (fallback `back()`) beserta flash `success`/`error` yang tersimpan tanpa mengeksekusi controller ulang.
     3. Jalankan `$next($request)` dalam blok `try/catch`:
        * Jika sukses (`2xx` atau redirect `3xx` **tanpa** session `errors`): update baris menjadi `status = 'completed'`, simpan `response_status`, `redirect_url`, `flash_success`, dan `flash_error`.
        * Jika gagal (exception, status `>= 400`, atau redirect membawa session validation `errors`): **hapus baris `processing`** agar user dapat memperbaiki input dan submit ulang dengan aman.
3. **Frontend Composable `resources/js/composables/useIdempotencyKey.ts`:**
   * Menghasilkan UUID v4 (`crypto.randomUUID()` dengan fallback aman bila dijalankan di non-secure context lokal).
   * Mengekspos `{ key, headers, rotate }`; seluruh form Vue untuk 10 endpoint di atas wajib menyertakan `headers: idempotency.headers()` dan memanggil `idempotency.rotate()` di `onSuccess`.
   * **Aturan Wajib Modal Berulang** (modal *Record Payment* di halaman detail `SupplierInvoice` & `SalesInvoice`): panggil `rotate()` baik saat modal dibuka ulang (`watch(isOpen, (open) => { if (open) rotate(); })`) maupun saat `onSuccess`, sehingga pencatatan cicilan ke-2 yang sah di modal yang sama selalu memakai key baru.
4. **Pruning Terjadwal:**
   * Command `php artisan idempotency:prune` menghapus baris dengan `expires_at < now()`, dijadwalkan harian di `routes/console.php` (aktif baik di demo maupun non-demo).

### B.3 Minor DB-Level & Concurrency Hardening
* **Migrasi Additive:**
  * `customers`: tambah `CHECK (credit_limit >= 0)` dan `CHECK (payment_terms_days >= 0)`.
  * `stock_movements`: tambah partial unique index `(warehouse_id, product_id) WHERE movement_type = 'opening_stock'`.
* **Master `toggleStatus()` Lock:** Bungkus mutasi `toggleStatus()` di seluruh 6 Master Controller (khususnya `CustomerController::toggleStatus()`) dalam `DB::transaction()` + `lockForUpdate()`.

---

## 5. Track C — Public Demo Surgical Guardrails & Atomic Reset

### C.1 Perluasan Surgical Guardrails `DemoMode` (Keputusan #2 — Opsi A, Aktif Hanya Saat `DEMO_MODE=true`)
1. **System Roles (`is_system = true`):** `Admin\RoleController::update()` memblokir perubahan permission pada 5 system role bawaan (`Operational Manager`, `Purchasing`, `Warehouse`, `Sales`, `Finance`) dengan HTTP `422` dan pesan Business English jelas. Pengunjung tetap bebas membuat, mengedit, dan menghapus *custom roles*.
2. **Company Profile Read-Only:** `Admin\CompanyProfileController::update()` dan `destroyLogo()` menolak mutasi saat `DEMO_MODE=true` dengan `422`. Di `resources/js/pages/admin/company-profile/Edit.vue`, tampilkan pemberitahuan informatif dan nonaktifkan tombol simpan/upload/hapus logo saat `demo.enabled === true`.
3. **Full Lock 8 Akun Demo Seed:** Perluas guard `DemoMode` pada `Admin\UserController::update()` dan `Settings\ProfileController::update()` sehingga field `name`, `phone`, dan `position` pada 8 akun seed juga tidak dapat diubah.
4. **Proteksi Master Data Seed & Anti-Empty *(Design Call — `DEMO_MODE=true` Only)*:**
   * Definisikan daftar kode record master data **aktif bawaan seed** di `config/demo.php` (`protected_master_codes`: `warehouses`, `categories`, `uoms`, `products`, `suppliers`, `customers` — mengecualikan 5 record yang memang sengaja di-seed inactive: `WH-BDG-01`, `CAT-PLB`, `PLB-VLV-BRS25`, `SUP-004`, `CUST-005` agar tetap bisa diuji untuk aktivasi/filter).
   * Saat `DEMO_MODE=true`:
     * Di `update()` ke-6 Master Controller: **bekukan perubahan `code` (atau `sku` pada Product)** untuk record yang kodenya termasuk `protected_master_codes` (`422`) — menutup celah *rename-then-deactivate*.
     * Di `toggleStatus()` ke-6 Master Controller: tolak penonaktifan record yang kodenya termasuk `protected_master_codes` **atau** bila penonaktifan akan menyisakan `0` record aktif pada entitas tersebut (`422`). Record baru buatan pengunjung tetap 100% bebas di-toggle.
   * Saat `DEMO_MODE=false`: aturan ini tidak aktif sehingga ERP produksi nyata dan test eksisting tidak terpengaruh.
5. **Kill-Switch Outbound SMTP di Demo Mode:**
   * Di `AppServiceProvider::boot()`: bila `DemoMode::isEnabled()` bernilai `true`, paksa `config(['mail.default' => 'log'])` agar tidak pernah mengirim email keluar meskipun env SMTP terisi.
   * Di `config/mail.php`: set default `smtp.timeout` menjadi `(int) env('MAIL_TIMEOUT', 15)` agar koneksi SMTP yang hang di non-demo production tidak mengunci worker PHP selamanya.
6. **Anti-DoS Payload & Batas Pertumbuhan Demo:**
   * Tambahkan `'max:100'` pada validasi `items` di seluruh 6 transactional `Store*Request` & `Update*Request` (PO, SO, GR, DO, Transfer, Opname) — berlaku di semua mode.
   * Saat `DEMO_MODE=true`: terapkan soft quota pada `WarehouseController::store()` (maks. `15` total warehouse) dan `ProductController::store()` (maks. `200` total product) dengan pesan `422` yang jelas, sehingga kombinasi `warehouses crossJoin products` di `InventoryStockQueryService` terbatasi ketat (maks. `3.000` baris) dan tidak bisa dieksploitasi menjadi *Cartesian amplification DoS*.
   * Pada `Admin\AuditLogController::index()`: batasi query dropdown `users` (hanya user yang tercatat sebagai `causer_id` di `activity_log` atau maksimal 200 user terbaru).

### C.2 Atomic `demo:reset`, Headroom RAM Scheduler & Schema-Aware `/up` *(Design Call)*
1. **Shared Runtime Volume Lintas Container (`app` ↔ `scheduler`):**
   * Tambahkan named volume `titanium_erp_runtime:/app/storage/framework/runtime` pada service `app` dan `scheduler` di `docker-compose.prod.yml`.
   * Pastikan `docker/entrypoint.sh` membuat `/app/storage/framework/runtime` dan **hanya** menghapus `demo-resetting.json` apabila file tersebut benar-benar stale (usia mtime `>= 300` detik) — tidak menghapus secara buta saat container restart agar tidak memutus reset yang sedang berlangsung di container lain.
2. **Middleware `App\Http\Middleware\EnsureDemoNotResetting`:**
   * Didaftarkan di paling depan stack `web` (`prepend` sebelum `StartSession` & `HandleInertiaRequests`) di `bootstrap/app.php`.
   * Memeriksa `storage_path('framework/runtime/demo-resetting.json')`. Bila file ada dan `started_at` berusia `< 300` detik: langsung mengembalikan HTTP `503 Service Unavailable`, header `Retry-After: 15`, dan halaman HTML standalone `resources/views/errors/demo-resetting.blade.php` (tanpa query DB, tanpa session, tanpa Vite bundle) dengan tombol *Refresh*.
3. **Refaktor `App\Console\Commands\ResetDemoEnvironment` & `routes/console.php`:**
   * Pindahkan path `flock` ke `storage_path('framework/runtime/demo-reset.lock')` (agar bersama di shared volume) dan pertahankan `pg_try_advisory_lock`. Hapus `Cache::lock` berbasis database yang sebelumnya ikut hilang saat `migrate:fresh`.
   * Di `routes/console.php`, tetap gunakan `->withoutOverlapping()` dengan **`->useCacheStore('file')`** (tidak lagi menyentuh tabel DB `cache_locks` yang di-drop oleh `migrate:fresh`).
   * Tulis `demo-resetting.json` (`started_at`, `pid`) tepat setelah lock diperoleh (sebelum menghapus logo/DB), hapus di blok `finally`, dan catat `Log::critical('demo:reset failed', [...])` ke `stderr` apabila proses gagal.
4. **Headroom RAM `scheduler`:**
   * Naikkan batas RAM service `scheduler` di `docker-compose.prod.yml` dari `mem_limit: 128m` menjadi **`mem_limit: 384m`** (total batas atas 3 container tetap ~1,4 GiB dari 12 GiB free RAM VPS).
5. **Schema-Aware `/up` Healthcheck:**
   * Perbarui listener `DiagnosingHealth` di `AppServiceProvider`: tolak (throw exception → `503`) jika flag `demo-resetting.json` aktif (< 300s), lalu verifikasi konektivitas DB **dan** keberadaan tabel inti (`Schema::hasTable('users') && Schema::hasTable('company_profiles')` / query ringan ke `company_profiles`).

---

## 6. Track D — Production Runtime, Error UX & Backup Strategy

### D.1 Tuning FrankenPHP & PHP untuk Container `512m`
* **`docker/Caddyfile`:** Tambahkan konfigurasi thread cap FrankenPHP yang dapat dioverride via env agar tidak auto-spawn `2 × host CPU cores`:
  ```caddyfile
  {
      auto_https off
      frankenphp {
          num_threads {$FRANKENPHP_NUM_THREADS:4}
          max_threads {$FRANKENPHP_MAX_THREADS:8}
      }
  }
  ```
* **`docker/php.ini`:** Sesuaikan menjadi `opcache.memory_consumption=96`, `memory_limit=128M`, `max_execution_time=30` agar 4–8 thread konkuren aman berada di bawah batas `mem_limit: 512m` container `app`.

### D.2 Caching `CompanyProfile` di Inertia & PostgreSQL `statement_timeout`
* **`HandleInertiaRequests.php`:** Bungkus pembacaan profil perusahaan dengan `Cache::remember('company_profile:shared', 300, fn () => CompanyProfile::query()->find(1))`, dibungkus fallback aman saat cache/DB belum siap, serta invalidasi `Cache::forget('company_profile:shared')` pada `CompanyProfileController::update()`, `destroyLogo()`, dan `ResetDemoEnvironment`.
* **`config/database.php` (`pgsql`):** Tambahkan `PDO::ATTR_TIMEOUT => 5` pada `options` serta support env `DB_STATEMENT_TIMEOUT` (default `15000` ms / 15 detik, diterapkan lewat `options` / koneksi pgsql agar query nakal tidak mengunci worker).

### D.3 Custom Error Page (`Error.vue` + Blade Fallback)
* Daftarkan exception response handler pada `bootstrap/app.php` (`withExceptions`):
  * Untuk status `403`, `404`, `419`, `429`, `500`, `503`:
    * Pada `403`, `404`, `429`, `503` (dan `500` saat `! app()->hasDebugModeEnabled()`): render `resources/js/pages/Error.vue` via Inertia dengan pesan Business English yang ramah dan tombol kembali ke `/dashboard` atau `/login`.
    * Untuk `419` (CSRF token expired): redirect back dengan flash error `"The page expired, please try again."` (standar UX Inertia).
    * Jika rendering Inertia/DB/Session itu sendiri gagal (misal Postgres sedang restart): fallback otomatis ke template Blade statis `resources/views/errors/503.blade.php` (zero DB/session dependency) agar tidak pernah menampilkan raw HTML exception iframe di Inertia.

### D.4 Queue Alignment, Log Hygiene & Audit Log Retention *(Design Call)*
* **`.env.production.example`:** Ubah `QUEUE_CONNECTION=database` → `QUEUE_CONNECTION=sync` (disertai komentar jelas untuk mengembalikan ke `database` + menambah container `queue:work` jika suatu saat ada job `ShouldQueue`).
* **Audit Log Retention (`AUDIT_LOG_CLEAN_ENABLED`):** Tambahkan env opt-in `AUDIT_LOG_CLEAN_ENABLED=false` (default `false` demi menghormati ekspektasi immutability audit log). Jika diset `true` dan `! DemoMode::isEnabled()`, `routes/console.php` menjadwalkan `activitylog:clean --force` mingguan (Minggu `04:00` `Asia/Jakarta`). Eksekusi manual CLI tetap tersedia bagi administrator sistem.
* **`config/logging.php`:** Izinkan `LOG_EMERGENCY_PATH` default ke `php://stderr` ketika `LOG_CHANNEL=stderr` (atau fallback `storage_path('logs/laravel.log')` di lokal) agar tidak menulis file tak terotasi di filesystem kontainer.

### D.5 Strategi Backup & Restore PostgreSQL (`DEMO_MODE=false` Production)
* Sediakan 2 skrip operasional siap pakai + dokumentasi:
  1. **`scripts/backup-db.sh`:** Menjalankan `docker compose -f docker-compose.prod.yml exec -T db pg_dump -U "$DB_USERNAME" -d "$DB_DATABASE" -Fc` ke direktori backup lokal terkonfigurasi (`BACKUP_DIR`), menghasilkan file `.dump` + checksum `.sha256`, dan merotasi otomatis backup yang lebih tua dari `14` hari (`RETENTION_DAYS=14`).
  2. **`scripts/restore-db.sh`:** Menerima argumen file `.dump`, memverifikasi checksum SHA-256 (bila tersedia), menolak berjalan tanpa konfirmasi eksplisit `--confirm`, dan mendukung mode `--verify-only` (restore ke database sementara lalu drop untuk *drill test* rutin).
  3. **`docs/deployment/backup-and-restore.md`:** Runbook ringkas cara penjadwalan backup (opsional via systemd timer/cron terpisah saat non-demo), verifikasi restore berkala, dan prosedur pemulihan bencana (*disaster recovery*).

---

## 7. Ringkasan Keputusan & Bagian yang Diserahkan ke Builder

### Keputusan Pemilik Proyek (*Decided by User*)
1. **Warehouse Scope AP/AR (Opsi A+):** AP/AR + Dashboard KPI/Chart/Pending Actions ikut warehouse-scoped saat user terbatas gudang; `/admin/audit-logs` khusus `has_all_warehouse_access = true`; `UserController::index` diselaraskan; `CustomerCreditService` tetap company-wide.
2. **Public Demo Guardrails (Opsi A — Surgical Guardrails):** Demo tetap interaktif untuk uji transaksi/RBAC/CRUD, sambil mengunci system roles, Company Profile, 8 akun seed (termasuk `name`/`phone`/`position`), proteksi master data seed & anti-empty, blokir SMTP outbound, dan anti-DoS cap.
3. **Idempotency (Opsi A):** Reusable `idempotency_keys` + middleware `EnsureIdempotentRequest` + composable `useIdempotencyKey()` untuk Payment (AP/AR) dan semua endpoint Create Dokumen.
4. **Pendekatan Arsitektur (Pendekatan 1):** Zero-Extra-Infra Modular Hardening (tanpa Redis/worker baru) dalam 1 spec terpadu (4 track berurutan).

### Keputusan Teknis (*Design Calls* — Dapat Dikoreksi Saat Review)
1. **CSP vs Caddyfile:** Non-CSP headers di `docker/Caddyfile`, CSP eksklusif di middleware `SecurityHeaders` (skip di `local`, izinkan `fonts.bunny.net`, nonce untuk `script-src`).
2. **Privilege Ceiling pada Target Eksisting:** Non-SuperAdmin diblokir memutasi user/role eksisting yang permission-nya melampaui permission actor.
3. **`demo:reset` Lock & Entrypoint:** `withoutOverlapping()` menggunakan `useCacheStore('file')`, `flock` pindah ke shared volume `framework/runtime`, dan `entrypoint.sh` hanya membersihkan flag stale (`>= 300s`).
4. **Master Data Seed Protection:** Berlaku khusus `DEMO_MODE=true`; `code`/`sku` pada record seed aktif dibekukan di `update()`, sedangkan 5 record seed inactive tetap dapat diuji aktivasi/toggle-nya.
5. **`AUDIT_LOG_CLEAN_ENABLED=false`:** Hanya meng-gate jadwal otomatis mingguan di `routes/console.php`.

### Diserahkan ke Builder (Saat Planning & Implementasi)
* Penamaan exact file migrasi, urutan task TDD per track (A → B → C → D), struktur detail test PHPUnit untuk masing-masing invarian/race/guardrail, serta verifikasi sintaks `frankenphp { num_threads ... }` pada image `dunglas/frankenphp:1-php8.5-alpine` yang terpasang.

---

## 8. Kriteria Verifikasi Menyeluruh
1. Seluruh suite test eksisting + test baru untuk Track A–D lulus (`php artisan test`).
2. Zero error TypeScript (`npx vue-tsc --noEmit`), build production sukses (`npm run build`), dan format kode rapi (`./vendor/bin/pint --test` & `npm run format:check`).
3. Uji simulasi lokal untuk: (a) session revocation pasca-reset/ubah password, (b) warehouse-scoped user tidak bisa akses/mutasi AP/AR, Dashboard global, Audit Log, atau staff lintas gudang, (c) replay `Idempotency-Key` pada partial payment tidak menggandakan `paid_amount` & modal rotate sukses untuk cicilan ke-2, (d) guard `DEMO_MODE=true` vs `DEMO_MODE=false`, dan (e) middleware `EnsureDemoNotResetting` mengembalikan `503` bersih tanpa menyentuh DB.
