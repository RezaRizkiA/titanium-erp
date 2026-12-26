# Titanium ERP — PRD & Spesifikasi Desain Modul 2: Master Data & Katalog

**Tanggal:** 2026-12-27  
**Status:** Approved  
**Studi Kasus Bisnis:** Perusahaan Distribusi / Trading B2B Multi-Gudang (*PT Titanium Jaya Distribusi*)  
**Model Sistem:** Single-Company Internal ERP (Non-SaaS, Multi-Gudang)  
**Prasyarat:** Modul 1 (*Core Foundation, RBAC, Company Profile & Audit Log*) selesai & terverifikasi.

---

## 1. Tujuan & Ruang Lingkup Modul 2 (*Intent, Goals, Non-Goals, Anti-Goals*)

### 1.1 Tujuan & Latar Belakang (*Intent & Why*)
Modul 2 membangun fondasi data referensi operasional bagi **PT Titanium Jaya Distribusi** yang akan menjadi tulang punggung transaksi Kartu Stok (Modul 3), Pembelian / PO & AP (Modul 4), serta Penjualan / SO, Surat Jalan & AR (Modul 5). Selaras dengan visi portofolio Titanium ERP, modul ini tidak sekadar menyediakan enam tabel CRUD terpisah, melainkan menanamkan aturan kontrol internal distribusi B2B yang nyata: pembatasan cakupan gudang per staf (*Staff-to-Warehouse Scoping*), satuan dasar tunggal yang konsisten untuk integritas kartu stok (*Single Base UoM*), pemisahan wewenang plafon kredit pelanggan (*Credit Segregation of Duties*), pelestarian integritas referensi historis tanpa *hard-delete*, serta jejak audit forensik penuh.

### 1.2 Goals Modul 2
1. **Master Gudang & Staff-to-Warehouse Scoping:** Menyediakan pengelolaan Master Gudang (`Warehouses`) sekaligus memperluas manajemen staf (`/admin/users`) agar setiap staf dapat diberi akses **All Warehouses** atau ditugaskan ke **1 atau lebih gudang spesifik** (`user_warehouse`), lengkap dengan helper & query scope yang siap dipakai ulang pada Modul 3–5.
2. **Katalog Produk Terstruktur:** Menyediakan Master **Categories** (flat 1 tingkat), **Units of Measure (UoM)** (*Single Base UoM*), dan **Products** (SKU unik, harga beli/jual referensi IDR, stok minimum) dengan validasi status aktif pada relasi katalog.
3. **Mitra Bisnis B2B & Kontrol Kredit:** Menyediakan Master **Suppliers** (termin pembayaran AP) dan **Customers** (termin pembayaran AR & plafon kredit IDR) dengan pemisahan wewenang khusus (`customers.manage-credit`) sehingga staf `Sales` tidak dapat menaikkan batas kredit pelanggan secara sepihak.
4. **Aktivasi Matriks RBAC Operasional:** Menambahkan permission standar Modul 2 ke `SystemPermission` dan mengisi hak akses default yang realistis bagi seluruh 6 *System Roles* (termasuk menghidupkan peran `Purchasing`, `Warehouse`, dan `Sales`).
5. **Integrasi Navigasi & Audit Log Forensik:** Menambahkan seksi navigasi **Master Data** di sidebar sesuai permission user, mencatat seluruh perubahan 6 entitas master dan perubahan cakupan gudang staf ke Audit Log (`ip_address` & `user_agent`), serta memperluas filter kategori di `/admin/audit-logs`.
6. **Portfolio Demo Seeder Siap Pamer:** Memperluas `DatabaseSeeder` dengan data B2B realistis PT Titanium Jaya Distribusi (termasuk staf gudang yang ter-scope ke gudang spesifik dan variasi customer COD vs kredit aktif) yang langsung siap diuji lewat satu perintah `php artisan migrate:fresh --seed`.

### 1.3 Non-Goals Modul 2
* **Konversi Multi-UoM Kemasan:** Tidak ada tabel konversi satuan alternatif (`1 Karton = 24 Pcs`); setiap SKU memakai tepat 1 UoM utama.
* **Hierarki Kategori Bertingkat (*Nested Tree*):** Kategori produk bersifat flat 1 tingkat tanpa `parent_id`.
* **Foto Produk, Barcode Scanner & Varian SKU:** Tidak ada unggah gambar produk atau matriks varian ukuran/warna di MVP.
* **Saldo Stok, Mutasi, PO, SO & Perhitungan Piutang Berjalan:** Penegakan pengecekan saldo stok fisik, stok menipis aktual, dan akumulasi piutang terhadap `credit_limit` adalah cakupan Modul 3–5. Modul 2 menyiapkan data master, field referensi, dan batasannya.
* **Multi-Currency & Multi-Pricelist per Customer:** Seluruh harga referensi dan plafon kredit memakai mata uang tunggal perusahaan (`IDR`).
* **Hard-Delete / Soft-Delete Master Data:** Seluruh entitas master data tidak dapat dihapus demi keutuhan FK dan histori transaksi/audit; penonaktifan dilakukan eksklusif lewat `is_active = false`.

### 1.4 Anti-Goals (Kondisi Gagal Meskipun Kode Jalan)
* Staf gudang dengan cakupan gudang spesifik masih bisa melihat atau mengubah gudang lain (lewat UI maupun menembak URL backend langsung).
* Staf `Sales` tanpa `customers.manage-credit` bisa menyelipkan `credit_limit` atau `payment_terms_days` lewat manipulasi payload HTTP.
* Master data yang akan direferensikan oleh Kartu Stok / PO / SO bisa di-*hard-delete* sehingga relasi historis berisiko rusak.
* Perubahan master data atau perubahan cakupan gudang staf lolos dari rekaman Audit Log.

---

## 2. Daftar Permission & Matriks Hak Akses Default Modul 2

### 2.1 Daftar Permission Baru (`App\Enums\SystemPermission`)
Mengikuti konvensi Modul 1 `<resource>.<action>`, seluruh permission baru didaftarkan pada enum `SystemPermission` dan dikelompokkan per resource pada `SystemPermission::grouped()` agar otomatis tampil pada matriks `/admin/roles`:

* **Warehouses:**
  * `warehouses.view` — Melihat daftar gudang (terfilter sesuai cakupan gudang user).
  * `warehouses.create` — Menambahkan gudang baru.
  * `warehouses.update` — Mengubah profil gudang dan mengubah status Aktif/Nonaktif gudang (dibatasi pada gudang yang dapat diakses user).
* **Categories:**
  * `categories.view` — Melihat daftar kategori produk.
  * `categories.create` — Menambahkan kategori baru.
  * `categories.update` — Mengubah kategori dan status Aktif/Nonaktif.
* **Units of Measure:**
  * `uoms.view` — Melihat daftar satuan (UoM).
  * `uoms.create` — Menambahkan satuan baru.
  * `uoms.update` — Mengubah satuan dan status Aktif/Nonaktif.
* **Products:**
  * `products.view` — Melihat daftar katalog produk.
  * `products.create` — Menambahkan produk/SKU baru.
  * `products.update` — Mengubah data produk/SKU dan status Aktif/Nonaktif.
* **Suppliers:**
  * `suppliers.view` — Melihat daftar supplier.
  * `suppliers.create` — Menambahkan supplier baru.
  * `suppliers.update` — Mengubah data supplier dan status Aktif/Nonaktif.
* **Customers:**
  * `customers.view` — Melihat daftar customer beserta informasi termin & plafon kreditnya.
  * `customers.create` — Mendaftarkan customer baru (profil dasar; tanpa `customers.manage-credit` maka termin & plafon kredit dikunci `0` / COD).
  * `customers.update` — Mengubah profil dasar customer dan status Aktif/Nonaktif.
  * `customers.manage-credit` — Mengatur/mengubah `credit_limit` dan `payment_terms_days` customer.

### 2.2 Matriks Hak Akses Default 6 System Roles (Modul 2)
*(Hak akses Modul 1 tetap dipertahankan; tabel di bawah adalah tambahan permission Modul 2 pada `RoleAndPermissionSeeder`.)*

| Role | Warehouses | Categories | UoM | Products | Suppliers | Customers |
| :--- | :--- | :--- | :--- | :--- | :--- | :--- |
| `Super Admin` | Full (`Gate::before`), selalu **All Warehouses** | Full | Full | Full | Full | Full + `manage-credit` |
| `Operational Manager` | `view`, `create`, `update` | `view`, `create`, `update` | `view`, `create`, `update` | `view`, `create`, `update` | `view`, `create`, `update` | `view`, `create`, `update`, `manage-credit` |
| `Purchasing` | `view` | `view`, `create`, `update` | `view`, `create`, `update` | `view`, `create`, `update` | `view`, `create`, `update` | — |
| `Warehouse` | `view` *(ter-scope)* | `view` | `view` | `view` | `view` | `view` |
| `Sales` | `view` *(sesuai cakupan)* | `view` | `view` | `view` | — | `view`, `create`, `update` *(tanpa `manage-credit`)* |
| `Finance` | `view` | — | — | `view` | `view` | `view`, `manage-credit` |

> **Catatan:** Sama seperti Modul 1, seluruh permission untuk 5 *System Roles* non-`Super Admin` tetap dapat disesuaikan oleh *Super Admin* melalui UI `/admin/roles`.

---

## 3. Spesifikasi Fungsional & Aturan Bisnis Detail

### 3.1 Aturan Umum Seluruh Entitas Master Data
1. **Normalisasi Kode Unik *(Keputusan Builder)*:** Seluruh kolom kode (`warehouses.code`, `categories.code`, `uoms.code`, `products.sku`, `suppliers.code`, `customers.code`) otomatis dinormalisasi `trim` + `UPPERCASE` melalui Eloquent Mutator/Attribute sebelum disimpan, dan validasi uniknya bersifat *case-insensitive* (sehingga `wh-jkt-01` dan `WH-JKT-01` terdeteksi sebagai duplikat di PostgreSQL).
2. **Normalisasi Email:** Kolom `email` pada `suppliers` dan `customers` (opsional) otomatis di-`trim` + `mb_strtolower`, konsisten dengan model `User`.
3. **Tanpa Hard-Delete:** Setiap entitas memiliki kolom `is_active` (`boolean`, default `true`) dan endpoint `PATCH /master/<resource>/{model}/toggle-status` (membutuhkan `<resource>.update`). Tidak ada route `DELETE` pada 6 entitas master data.
4. **Standar Pencarian, Filter & Pagination *(Keputusan Builder)*:** Seluruh halaman daftar menggunakan pencarian *case-insensitive* kompatibel PostgreSQL (`LOWER(...) LIKE ?`), filter status (`All` / `Active` / `Inactive`), pagination **15 baris per halaman** dengan `withQueryString()` dan komponen `TablePagination`.
5. **Format Nominal Keuangan *(Keputusan Builder)*:** Field moneter (`purchase_price`, `selling_price`, `credit_limit`) disimpan sebagai `decimal(15,2)` non-negatif (`>= 0`, default `0.00`) di database dan diformat sebagai mata uang `IDR` pada UI tabel.

### 3.2 Master Warehouses (`/master/warehouses`) & Staff-to-Warehouse Scoping

#### A. Struktur Data `warehouses`
| Kolom | Tipe & Batasan | Keterangan |
| :--- | :--- | :--- |
| `code` | `string(30)`, wajib, unik | Kode gudang manual (auto-uppercase), misal `WH-JKT-01`. |
| `name` | `string(150)`, wajib | Nama gudang, misal `Jakarta Central Warehouse`. |
| `address` | `text`, opsional | Alamat fisik gudang. |
| `phone` | `string(30)`, opsional | Nomor telepon operasional gudang. |
| `pic_name` | `string(100)`, opsional | Nama penanggung jawab / kepala gudang (teks ringkas). |
| `is_active` | `boolean`, default `true` | Status operasional gudang. |

#### B. Model Staff-to-Warehouse Scoping (Opsi A — Dipilih)
1. **Skema Relasi:**
   * Tambahkan kolom `has_all_warehouse_access` (`boolean`, default `true`) pada tabel `users`.
   * Tambahkan tabel pivot `user_warehouse` (`user_id` FK ke `users`, `warehouse_id` FK ke `warehouses`, *composite primary key* `(user_id, warehouse_id)` + timestamps).
2. **Aturan Bisnis Penugasan di Manajemen Staf (`/admin/users`):**
   * **Kunci Super Admin:** Setiap user dengan role `Super Admin` selalu dipaksa `has_all_warehouse_access = true` dan pivot `user_warehouse`-nya dikosongkan. Jika role user diubah menjadi `Super Admin`, backend otomatis mengatur `has_all_warehouse_access = true` dan mengosongkan pivotnya. Di UI form Staff, kontrol Warehouse Scope otomatis terkunci ke `All Warehouses` saat role `Super Admin` dipilih.
   * **Mode `All Warehouses` (`has_all_warehouse_access = true`):** User dapat mengakses seluruh gudang (aktif maupun historis yang sudah ada); pivot `user_warehouse` dikosongkan.
   * **Mode `Specific Warehouses` (`has_all_warehouse_access = false`):** Admin wajib memilih minimal 1 gudang (`warehouse_ids` minimal 1 elemen). Setiap gudang **baru** yang ditambahkan harus berstatus `is_active = true`; namun saat mengedit user yang sudah terlanjur tertaut ke gudang yang belakangan dinonaktifkan, gudang lama tersebut tetap diizinkan bertahan sampai dicabut oleh Admin.
   * **Penonaktifan Gudang (`toggle-status`):** Menonaktifkan gudang tidak menghapus baris pada `user_warehouse` agar histori penugasan tidak hilang. Gudang yang `Inactive` tidak bisa dipilih untuk penugasan baru maupun transaksi Modul 3–5.
   * **Batas Delegasi & Anti-Eskalasi Cakupan Gudang *(Keputusan Builder)*:** Selaras dengan proteksi `Super Admin` di Modul 1 (`abortUnlessCanTouchSuperAdmin`), pengguna non-`Super Admin` yang memiliki `users.create`/`users.update` tetapi dirinya sendiri dibatasi pada *Specific Warehouses* (`has_all_warehouse_access = false`) dilarang (`403 Forbidden`) memberikan akses `All Warehouses`, menugaskan gudang di luar `accessibleWarehouseIds()` miliknya, maupun mengubah cakupan gudang staf yang memegang `All Warehouses` atau gudang di luar jangkauannya.
   * **Tampilan & Filter di `/admin/users` *(Keputusan Builder)*:** Tabel staf menambahkan kolom **Warehouse Access** (badge `All Warehouses` atau daftar singkat kode gudang misal `WH-JKT-01` / `WH-JKT-01 +1`) serta dropdown filter gudang dengan pilihan: semua staf (kosong), **All Warehouses** (`has_all_warehouse_access = true`), atau **gudang spesifik** (menyaring staf yang secara eksplisit ditugaskan ke gudang tersebut via `user_warehouse`).
   * **Audit Log Scoping:** Perubahan mode `has_all_warehouse_access` atau daftar gudang pada `UserController@store` / `UserController@update` mencatat event `warehouse_access_assigned` / `warehouse_access_updated` melalui `AuditLogger::record(...)` dengan `old` vs `attributes` berisi `{ scope: 'all'|'specific', warehouses: ['WH-JKT-01', ...] }`.
3. **Penegakan Scoping & Helper Reusable untuk Modul 3–5:**
   * Model `User` menyediakan:
     * `warehouses(): BelongsToMany`
     * `hasAllWarehouseAccess(): bool` (selalu `true` jika role `Super Admin` atau `has_all_warehouse_access === true`)
     * `accessibleWarehouseIds(): ?array` (`null` bila akses seluruh gudang; array `int[]` bila spesifik)
     * `canAccessWarehouse(Warehouse|int $warehouse): bool`
   * Model `Warehouse` menyediakan local query scope `scopeAccessibleBy(Builder $query, User $user)` yang menyaring ke `whereIn('id', $ids)` apabila user tidak memiliki akses seluruh gudang.
   * Pada `GET /master/warehouses`, query wajib menerapkan `Warehouse::accessibleBy($request->user())`.
   * Pada `POST /master/warehouses` *(Keputusan Builder)*, pembukaan gudang cabang baru merupakan aksi tingkat kantor pusat sehingga wajib membutuhkan `hasAllWarehouseAccess() === true` (user dengan cakupan gudang spesifik ditolak dengan `403 Forbidden` dan tombol *Add Warehouse* disembunyikan di UI).
   * Pada `PUT /master/warehouses/{warehouse}` dan `PATCH /master/warehouses/{warehouse}/toggle-status`, backend wajib memeriksa `$request->user()->canAccessWarehouse($warehouse)` dan mengembalikan `403 Forbidden` jika tidak berhak.
   * `HandleInertiaRequests` membagikan ringkasan `auth.warehouse_scope` (`has_all_access: bool`, `warehouse_ids: int[]`) agar UI Modul 2–5 dapat menyesuaikan tampilan secara konsisten.

### 3.3 Master Categories (`/master/categories`)
* **Struktur Data (`categories`):** `code` (`string(30)`, wajib, unik, uppercase), `name` (`string(100)`, wajib, unik case-insensitive), `description` (`text`, opsional), `is_active` (`boolean`, default `true`).
* **Fitur UI & Endpoint:** Tabel daftar + jumlah produk tertaut (`products_count`), search (`code`, `name`), filter status, Create/Edit via Dialog, Toggle Status (`PATCH /master/categories/{category}/toggle-status`).

### 3.4 Master Units of Measure (`/master/uoms`)
* **Struktur Data (`uoms`):** `code` (`string(20)`, wajib, unik, uppercase, misal `PCS`, `BOX`, `DRUM`, `ROLL`), `name` (`string(100)`, wajib, misal `Pieces`, `Box`), `is_active` (`boolean`, default `true`).
* **Fitur UI & Endpoint:** Tabel daftar + jumlah produk tertaut (`products_count`), search (`code`, `name`), filter status, Create/Edit via Dialog, Toggle Status (`PATCH /master/uoms/{uom}/toggle-status`).

### 3.5 Master Products (`/master/products`)
* **Struktur Data (`products`):**
  * `sku` (`string(50)`, wajib, unik, uppercase, misal `ELK-CBL-NYM315`)
  * `name` (`string(200)`, wajib)
  * `category_id` (FK wajib ke `categories.id`, `restrictOnDelete()`)
  * `uom_id` (FK wajib ke `uoms.id`, `restrictOnDelete()`)
  * `purchase_price` (`decimal(15,2)`, wajib, `>= 0`, default `0.00`)
  * `selling_price` (`decimal(15,2)`, wajib, `>= 0`, default `0.00`)
  * `min_stock` (`unsignedInteger`, wajib, `>= 0`, default `0`)
  * `description` (`text`, opsional)
  * `is_active` (`boolean`, default `true`)
* **Aturan Bisnis:**
  * **Single Base UoM (Dipilih):** Setiap produk hanya memiliki 1 `uom_id`.
  * **Validasi Relasi Aktif:** Saat Create Product, `category_id` dan `uom_id` harus berstatus `is_active = true`. Saat Update Product, `category_id` / `uom_id` yang dipilih harus aktif **kecuali** nilainya tidak berubah dari nilai yang sudah tersimpan pada produk tersebut (dropdown menandai item nonaktif lama dengan label `(Inactive)`).
  * **Indikator Margin *(Keputusan Builder)*:** Backend tidak memblokir `selling_price < purchase_price` (karena skenario clearance/promo B2B dimungkinkan), namun UI menampilkan peringatan visual ringan (*warning badge*) pada baris/form jika `selling_price < purchase_price`.
  * **Filter & Tabel:** Search (`sku`, `name`), filter `category_id`, filter `uom_id`, filter `status` (`Active`/`Inactive`), kolom menampilkan SKU, Name, Category, UoM, Ref. Purchase Price, Ref. Selling Price, Min Stock, Status.

### 3.6 Master Suppliers (`/master/suppliers`)
* **Struktur Data (`suppliers`):**
  * `code` (`string(30)`, wajib, unik, uppercase, misal `SUP-001`)
  * `name` (`string(200)`, wajib)
  * `contact_person` (`string(120)`, opsional)
  * `email` (`string(150)`, opsional, format email valid, lowercase)
  * `phone` (`string(30)`, opsional)
  * `address` (`text`, opsional)
  * `tax_id` (`string(50)`, opsional — NPWP)
  * `payment_terms_days` (`unsignedSmallInteger`, wajib, `0..365`, default `0`; `0` berarti COD/Cash)
  * `notes` (`text`, opsional)
  * `is_active` (`boolean`, default `true`)
* **Fitur UI & Endpoint:** Tabel menampilkan Code, Name, Contact (PIC / Phone / Email), Payment Terms (`COD` atau `NET {N} Days`), Status. Search (`code`, `name`, `contact_person`, `email`), filter status, Create/Edit via Dialog, Toggle Status.

### 3.7 Master Customers (`/master/customers`) & Credit Segregation of Duties
* **Struktur Data (`customers`):**
  * `code` (`string(30)`, wajib, unik, uppercase, misal `CUST-001`)
  * `name` (`string(200)`, wajib)
  * `contact_person` (`string(120)`, opsional)
  * `email` (`string(150)`, opsional, format email valid, lowercase)
  * `phone` (`string(30)`, opsional)
  * `address` (`text`, opsional)
  * `tax_id` (`string(50)`, opsional — NPWP)
  * `payment_terms_days` (`unsignedSmallInteger`, wajib, `0..365`, default `0`; `0` = COD)
  * `credit_limit` (`decimal(15,2)`, wajib, `>= 0`, default `0.00`; `0.00` = khusus tunai/COD tanpa fasilitas kredit)
  * `notes` (`text`, opsional)
  * `is_active` (`boolean`, default `true`)
* **Aturan Pemisahan Wewenang Kredit (`customers.manage-credit` — Opsi A Dipilih):**
  * **Create Customer (`POST /master/customers`, izin `customers.create`):**
    * Jika pemanggil **tidak** memiliki `customers.manage-credit` (misal `Sales`), backend memaksa `credit_limit = 0` dan `payment_terms_days = 0` (mengabaikan field kredit bila disisipkan lewat payload HTTP, atau menolak jika tidak sah — ditetapkan: field kredit tidak divalidasi/tidak diterima dari non-pemegang `customers.manage-credit` dan selalu disimpan `0` / COD).
    * Jika pemanggil **memiliki** `customers.manage-credit` (misal `Operational Manager` / `Super Admin`), form Create boleh sekaligus mengisikan `credit_limit` dan `payment_terms_days` awal (default `0`).
  * **Update Profil Dasar (`PUT /master/customers/{customer}`, izin `customers.update`):**
    * Hanya memperbarui profil dasar (`code`, `name`, `contact_person`, `email`, `phone`, `address`, `tax_id`, `notes`). **Tidak pernah** mengubah `credit_limit` maupun `payment_terms_days`.
  * **Manage Credit Terms (`PATCH /master/customers/{customer}/credit-terms`, izin `customers.manage-credit`) *(Keputusan Builder)*:**
    * Endpoint khusus untuk mengubah `credit_limit` dan `payment_terms_days`, diproteksi ketat `middleware('permission:customers.manage-credit')` (user tanpa izin mendapat `403 Forbidden`).
    * **Konsistensi Pasangan COD vs Kredit *(Keputusan Builder)*:** Validasi lintas-field (berlaku pada Create oleh pemegang `customers.manage-credit` maupun endpoint `credit-terms`) memastikan tidak ada kombinasi kontradiktif: customer hanya boleh berupa **COD** (`payment_terms_days = 0` dan `credit_limit = 0`) **atau** **Fasilitas Kredit** (`payment_terms_days > 0` dan `credit_limit > 0`). Kombinasi timpang (misal `NET 30` dengan `credit_limit = 0`, atau `COD` dengan `credit_limit > 0`) ditolak dengan `422 Unprocessable Entity` agar pengecekan kredit Sales Order di Modul 5 tidak pernah ambigu.
    * Perubahan melalui endpoint ini wajib terekam pada Audit Log (`logName: 'Customer'`, `event: 'credit_terms_updated'`, `old` vs `attributes` untuk `credit_limit` dan `payment_terms_days`).
  * **UI Customer:** Tabel menampilkan Code, Name, Contact, Payment Terms (`COD` / `NET {N} Days`), Credit Limit (`COD Only` / nominal `Rp ...`), Status. Tombol aksi **Credit Terms** hanya muncul bila `can('customers.manage-credit')` (termasuk bagi role `Finance` yang hanya memiliki `customers.view` + `customers.manage-credit` tanpa `customers.update`!).

### 3.8 Integrasi Audit Log & Sidebar
1. **Audit Log:** Keenam model (`Warehouse`, `Category`, `Uom`, `Product`, `Supplier`, `Customer`) menggunakan trait `LogsActivity` dengan `useLogName('<ModelName>')`, `logFillable()`, `logOnlyDirty()`, dan `dontLogEmptyChanges()`, serta otomatis memperoleh metadata `ip_address` & `user_agent` dari `AuditLogger::bootForensicTap()`.
2. **Filter Audit Log Viewer:** `AuditLogController::CATEGORIES` diperluas menjadi:  
   `['User', 'Role', 'CompanyProfile', 'Auth', 'Warehouse', 'Category', 'Uom', 'Product', 'Supplier', 'Customer']`.
3. **Sidebar (`AppSidebar.vue`):** Menambahkan grup menu **Master Data** (di antara *Platform* dan *Administration*, disembunyikan otomatis jika kosong) berisi tautan sesuai izin `*.view`: `Warehouses`, `Categories`, `Units of Measure`, `Products`, `Suppliers`, `Customers`.

### 3.9 Portfolio Demo Seeder (`MasterDataSeeder` dipanggil dari `DatabaseSeeder`)
Menjalankan `php artisan migrate:fresh --seed` wajib menghasilkan data master realistis dan idempoten untuk **PT Titanium Jaya Distribusi**:
* **3 Warehouses:**
  * `WH-JKT-01` — Jakarta Central Warehouse *(Active)*
  * `WH-SBY-01` — Surabaya Branch Warehouse *(Active)*
  * `WH-BDG-01` — Bandung Transit Warehouse *(Inactive — demo status nonaktif)*
* **Penugasan Gudang Staf Demo *(Keputusan Builder)*:**
  * `admin@titanium-erp.test`, `manager@titanium-erp.test`, `purchasing@titanium-erp.test`, `sales@titanium-erp.test`, `finance@titanium-erp.test`, `newstaff@titanium-erp.test` $\rightarrow$ **All Warehouses**.
  * `warehouse@titanium-erp.test` (`Andi Wijaya`) $\rightarrow$ **Specific Warehouses** (`WH-JKT-01`), sehingga login dengan akun demo Warehouse langsung memperlihatkan efek scoping gudang.
  * `inactive@titanium-erp.test` (`Fajar Hidayat`) $\rightarrow$ **Specific Warehouses** (`WH-SBY-01`).
* **5 Categories:** `CAT-ELK` (Electrical & Cables), `CAT-FST` (Industrial Fasteners), `CAT-LUB` (Lubricants & Chemicals), `CAT-PPE` (Safety Equipment), `CAT-PLB` (Plumbing & Valves — *Inactive* atau 1 kategori tambahan nonaktif untuk demo filter).
* **5 Units of Measure:** `PCS` (Pieces), `BOX` (Box), `DRUM` (Drum), `ROLL` (Roll), `SET` (Set).
* **10 Products:** SKU realistis lintas kategori & UoM dengan harga beli/jual IDR dan `min_stock` bervariasi (9 Active, 1 Inactive).
* **4 Suppliers:** Mitra pemasok B2B Indonesia dengan variasi `payment_terms_days` (`0`, `14`, `30`, `45`, termasuk 1 Inactive).
* **5 Customers:** Mitra pembeli B2B Indonesia dengan variasi `COD` (`credit_limit = 0`, `payment_terms_days = 0`) dan fasilitas kredit (`NET 14`, `NET 30`, `NET 60` dengan `credit_limit` Rp 50 jt – Rp 500 jt), termasuk 1 Inactive.

---

## 4. Batasan Teknis (*Constraints*) & Pendekatan Arsitektur

### 4.1 Constraints
* **Tech Stack:** PHP 8.2+, Laravel 12, PostgreSQL, Inertia.js v2 (`@inertiajs/vue3`), Vue 3 `<script setup lang="ts">`, TypeScript, Tailwind CSS v3 + Radix-Vue (`resources/js/components/ui/*`), Lucide icons, Ziggy `route()`, dan PHPUnit 11.5 (`RefreshDatabase`).
* **Bahasa UI & Kode:** Seluruh label UI, tombol, tabel, pesan validasi, nama route, kode, dan test menggunakan **Bahasa Inggris bisnis yang konsisten**.
* **Keamanan Backend:** Setiap route `/master/*` diproteksi middleware `auth` + `permission:<resource>.<action>` (ditambah validasi scoping gudang dan pemisahan `customers.manage-credit` di level backend) agar penembakan HTTP langsung selalu mengembalikan `403` atau `422`.
* **Kompatibilitas PostgreSQL:** Pencarian menggunakan `LOWER(...) LIKE ?` (bukan bergantung collation MySQL) dan validasi keunikan kode/SKU memperhitungkan normalisasi uppercase di level aplikasi + unique index database.

### 4.2 Approaches Considered (Pilihan Pendekatan yang Dipertimbangkan)

1. **Pendekatan 1: Domain `/master/*` Terpisah + Pola Tabel & Dialog Seragam *(Dipilih)***
   * **Gambaran:** File route baru `routes/master.php` ber-prefix `/master` dan name prefix `master.` di `bootstrap/app.php` (sejajar dengan `routes/admin.php`), controller di `App\Http\Controllers\Master\*`, form request di `App\Http\Requests\Master\*`, serta 6 halaman `resources/js/pages/master/{warehouses,categories,uoms,products,suppliers,customers}/Index.vue` yang memakai pola tabel + filter + `TablePagination` + scrollable *Dialog* seragam dengan Modul 1 (plus dialog/endpoint khusus **Manage Credit Terms** untuk Customer). Kode master diinput manual (auto-uppercase + trim).
   * **Trade-off & Alasan Dipilih:** Memisahkan area operasional harian `/master/*` secara tegas dari administrasi IT `/admin/*`, menjaga konsistensi UX dan kecepatan input Modul 1 tanpa loncat halaman, serta tetap membuka ruang ekspansi halaman detail `Show.vue` secara inkremental di Modul 3–5 bila kelak dibutuhkan tab Kartu Stok / Piutang.

2. **Pendekatan 2: Hybrid Halaman Terpisah (`Index`/`Create`/`Edit`) untuk Products, Suppliers & Customers + Dialog untuk Entitas Kecil *(Tidak Dipilih)***
   * **Trade-off:** Memberi ruang layar penuh untuk form, namun menggandakan jumlah route dan halaman Vue (~12–15 halaman) untuk entitas yang saat ini hanya memiliki 8–10 field sehingga berlebihan untuk Modul 2.

3. **Pendekatan 3: Gabung di `/admin/*` + Gabung Categories & UoM Bertab + Auto-Numbering Wajib *(Tidak Dipilih)***
   * **Trade-off:** Mengaburkan batas administrasi sistem vs operasional distribusi, mencampur dua pagination/permission berbeda di satu controller, dan generator kode kaku menyulitkan input SKU pabrikan/supplier nyata.

---

## 5. Keputusan yang Dikunci vs Builder Calls vs Ruang Keputusan Implementer

### 5.1 Keputusan yang Sudah Dikunci Bersama
* **Staff-to-Warehouse Scoping (Opsi A):** Mode **All Warehouses** vs **Specific Warehouses** (`1..N` gudang) via kolom `users.has_all_warehouse_access` + tabel pivot `user_warehouse`, dengan `Super Admin` dikunci di *All Warehouses*.
* **Produk & Satuan (Opsi A):** **Single Base UoM per SKU** (tanpa tabel konversi multi-UoM).
* **Kontrol Plafon Kredit Customer (Opsi A):** **Segregation of Duties** lewat izin khusus `customers.manage-credit` pada `Finance` & `Operational Manager` (dan `Super Admin`), terpisah dari pembuatan/edit profil dasar oleh `Sales`.
* **Kebijakan Siklus Hidup:** Tanpa *hard-delete* pada seluruh master data; nonaktifkan lewat `is_active`.
* **Pendekatan Implementasi:** **Pendekatan 1** (`routes/master.php`, namespace `Master`, 6 halaman `Index.vue` berbasis tabel + dialog konsisten Modul 1, kode input manual).

### 5.2 Daftar Keputusan Default oleh Builder (*Builder Calls — Dapat Dikoreksi*)
1. Kolom moneter (`purchase_price`, `selling_price`, `credit_limit`) menggunakan tipe `decimal(15,2)` non-negatif (`>= 0`) dengan format tampilan `IDR`.
2. Seluruh kode unik (`code`, `sku`) dinormalisasi `UPPERCASE` + `trim` dengan pengecekan unik *case-insensitive*.
3. **Categories** dibuat flat 1 tingkat; **Products** tanpa unggah foto di MVP; `selling_price < purchase_price` hanya menampilkan indikator visual ringan di UI (tidak diblokir backend).
4. Perubahan kredit Customer dipisah ke endpoint khusus `PATCH /master/customers/{customer}/credit-terms` (`customers.manage-credit`) dengan event audit `credit_terms_updated`; saat Create oleh user tanpa `customers.manage-credit`, nilai kredit dipaksa `0` (COD). Validasi lintas-field mewajibkan kombinasi konsisten: keduanya `0` (COD) atau keduanya `> 0` (Fasilitas Kredit), menolak kombinasi timpang dengan `422`.
5. Pembuatan gudang baru (`POST /master/warehouses`) dibatasi hanya untuk user dengan `hasAllWarehouseAccess() === true` (`403` jika ter-scope); dan pada `/admin/users`, admin delegasi yang ter-scope gudang spesifik dilarang (`403`) menaikkan/memberi akses di luar gudangnya sendiri, sementara filter gudang mendukung pilihan `All Warehouses` atau gudang spesifik yang ditugaskan eksplisit.
6. `MasterDataSeeder` menugaskan akun demo `warehouse@titanium-erp.test` ke gudang spesifik `WH-JKT-01` agar perilaku *warehouse scoping* langsung terlihat saat demo portofolio.
7. Pagination standar 15 baris/halaman di seluruh halaman Master Data.

### 5.3 Diserahkan kepada Implementer (*Left to the Builder*)
* Tata letak rinci grid form di dalam scrollable *Dialog*, ikon Lucide per menu Master Data, dan helper formatter angka/mata uang TypeScript (`formatCurrency`).
* Penamaan rinci file migrasi, urutan task TDD, dan apakah logika penugasan gudang staf diletakkan di method controller atau Action class selama seluruh aturan integritas, transaksi DB, dan audit log terpenuhi.
