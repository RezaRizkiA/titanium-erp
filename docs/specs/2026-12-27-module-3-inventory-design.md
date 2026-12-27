# Titanium ERP — PRD & Spesifikasi Desain Modul 3: Inventory & Immutable Stock Ledger

**Tanggal:** 2026-12-27  
**Status:** Approved  
**Studi Kasus Bisnis:** Perusahaan Distribusi / Trading B2B Multi-Gudang (*PT Titanium Jaya Distribusi*)  
**Model Sistem:** Single-Company Internal ERP (Non-SaaS, Multi-Gudang)  
**Prasyarat:** Modul 1 (*Core Foundation, RBAC, Company Profile & Audit Log*) dan Modul 2 (*Master Data & Katalog*) selesai & terverifikasi.

---

## 1. Tujuan & Ruang Lingkup Modul 3 (*Intent, Goals, Non-Goals, Anti-Goals*)

### 1.1 Tujuan & Latar Belakang (*Intent & Why*)
Modul 3 membangun **mesin kebenaran stok tunggal (*single source of truth*) dan valuasi persediaan operasional** bagi **PT Titanium Jaya Distribusi**. Modul ini menjadi jembatan transaksi kritis antara fondasi Master Data & *Staff-to-Warehouse Scoping* (Modul 2) dengan alur penerimaan barang pembelian (*Goods Receipt* PO di Modul 4) serta pengecekan ketersediaan & pengiriman penjualan (*Sales Order / Delivery Order* di Modul 5).

Sesuai standar portofolio ERP B2B distribusi multi-gudang, Modul 3 menegakkan disiplin kontrol internal nyata: buku besar Kartu Stok yang 100% *append-only / immutable*, saldo fisik anti-minus dengan penguncian baris PostgreSQL (`SELECT ... FOR UPDATE`), valuasi persediaan *Moving Average Cost* per gudang, transfer antar gudang 2 tahap dengan status *In-Transit* yang selaras dengan isolasi gudang antar cabang, pembatasan *Cancel In-Transit* khusus level Manager, pemisahan wewenang *Maker-Checker* pada *Stock Opname*, serta pembatasan ketat *Opening Stock* agar tidak dapat disalahgunakan memanipulasi HPP rata-rata.

### 1.2 Goals Modul 3
1. **Saldo Stok & Valuasi Persediaan per Gudang (`/inventory/stocks`):** Menyediakan tabel saldo stok per pasangan gudang × produk (`inventory_stocks`) menggunakan metode **Moving Average Cost** (`decimal(15,2)`), lengkap dengan query matriks `CROSS JOIN` + `LEFT JOIN` agar SKU aktif yang bersaldo `0` (*Out of Stock*) dan stok menipis (`<= min_stock`) selalu terpantau, plus ringkasan total valuasi persediaan (IDR).
2. **Kartu Stok *Append-Only / Immutable* (`/inventory/stock-movements`):** Menyediakan buku besar mutasi stok (`stock_movements`) yang tidak pernah bisa diubah atau dihapus, merekam perubahan kuantitas (`quantity_delta`), saldo sebelum/sesudah, snapshot `unit_cost` & `average_cost_after`, pelaku, waktu transaksi, dan referensi dokumen sumber melalui satu pintu layanan terpusat `App\Services\Inventory\StockLedgerService` yang siap langsung dipanggil oleh Modul 4 & Modul 5.
3. **Transfer Stok Antar Gudang 2 Tahap (`/inventory/transfers`):** Mengelola pengiriman antar gudang dengan siklus `Draft` → `Shipped` (*In-Transit*) → `Received` (plus `Cancelled`), menegakkan *warehouse scoping* pengirim vs penerima, serta membatasi pembatalan kiriman *In-Transit* khusus pemegang izin level Manager (`stock-transfers.cancel-in-transit`) yang menulis jurnal balik `transfer_cancel_in` dan menghitung ulang *weighted average* di gudang asal.
4. ***Stock Opname* & Saldo Awal dengan *Maker-Checker* (`/inventory/stock-opnames`):** Mengelola dokumen hitung fisik (`Periodic Count`) dan inisialisasi saldo awal (`Opening Stock`) dengan alur `Draft` → `Pending Approval` → `Approved` / `Rejected` / `Cancelled`, menegakkan pemisahan wewenang `stock-opnames.approve`, membatasi tipe `Opening Stock` secara ketat hanya bagi pasangan `(warehouse_id, product_id)` yang belum memiliki histori di `stock_movements`, serta menerapkan *Stale Count Guard* saat persetujuan.
5. **Matriks RBAC Operasional, Navigasi & Audit Log Forensik:** Mendaftarkan 10 permission Modul 3 pada `SystemPermission`, mengatur hak akses default 6 *System Roles* (termasuk akses baca Saldo Stok, Kartu Stok, dan Transfer bagi `Purchasing`), menambahkan seksi menu **Inventory** di Sidebar, dan memperluas `AuditLogController::CATEGORIES` dengan `StockTransfer` dan `StockOpname`.
6. **Portfolio Demo Seeder (`InventorySeeder`):** Memperluas `DatabaseSeeder` dengan data inventaris B2B realistis PT Titanium Jaya Distribusi lintas `WH-JKT-01` dan `WH-SBY-01` (saldo awal *approved*, variasi *In Stock* / *Low Stock* / *Out of Stock*, Transfer *Received* / *Shipped (In-Transit)* / *Draft*, serta Opname *Approved* / *Pending Approval*) yang idempoten via `php artisan migrate:fresh --seed`.

### 1.3 Non-Goals Modul 3
* **Transaksi Pembelian (*PO / Goods Receipt*) & Penjualan (*SO / Delivery Order*):** Dikerjakan di Modul 4 dan Modul 5; Modul 3 menyiapkan kontrak `StockLedgerService` dan enum `StockMovementType` agar siap dipanggil langsung oleh kedua modul tersebut.
* **Pelacakan Batch / Lot, Serial Number, Expiry Date & Lokasi Rak (*Bin / Rack Location*):** Di luar cakupan MVP distribusi B2B; pelacakan stok dilakukan pada level `(warehouse_id, product_id)`.
* **Reservasi Stok Mengambang (*Soft Reservation / Allocated Qty*):** Modul 3 melacak saldo fisik aktual (`qty_on_hand`).
* **Jurnal Akuntansi *Double-Entry General Ledger*:** Selaras dengan *Global Non-Goals* di `AGENTS.md`, MVP melacak kuantitas dan valuasi persediaan operasional (*Moving Average Cost*) tanpa posting jurnal debit/kredit GL.
* ***Partial Receive* pada Satu Dokumen Transfer Antar Gudang:** Penerimaan dilakukan utuh per dokumen transfer; apabila terjadi kerusakan atau kehilangan fisik di perjalanan, dokumen tetap di-`Receive` penuh untuk menutup status *In-Transit* secara bersih lalu selisih rusaknya dicatat eksplisit melalui *Stock Opname* (`Periodic Count`) di gudang tujuan agar jejak kerugian fisik terpisah dan teraudit jelas.

### 1.4 Anti-Goals (Kondisi Gagal Meskipun Kode Jalan)
* Saldo `qty_on_hand` pada gudang mana pun dapat menjadi negatif (`< 0`), termasuk ketika dua request pengiriman atau penyesuaian dieksekusi bersamaan (*concurrency race condition*).
* Baris `stock_movements` dapat diubah atau dihapus lewat model Eloquent, endpoint HTTP, atau UI (bahkan oleh `Super Admin`), atau ada controller yang mengubah `inventory_stocks` secara langsung tanpa melewati `StockLedgerService`.
* Staf `Warehouse` tanpa izin level Manager dapat membatalkan transfer berstatus `Shipped` (*In-Transit*) atau menyetujui dokumen *Stock Opname* sendiri.
* Dokumen *Stock Opname* bertipe `Opening Stock` berhasil dipakai pada pasangan `(warehouse_id, product_id)` yang sudah pernah memiliki histori mutasi di `stock_movements`.
* Staf gudang dengan cakupan gudang spesifik dapat melihat saldo/kartu stok gudang lain atau mengeksekusi aksi (`Ship`, `Receive`, `Create/Approve Opname`) pada gudang di luar `accessibleWarehouseIds()` miliknya.
* SKU aktif yang belum pernah memiliki transaksi stok tidak tampak di halaman *Stock Balances* sehingga tim operasional tidak menyadari bahwa produk tersebut berstatus `Out of Stock (0)`.

---

## 2. Daftar Permission & Matriks Hak Akses Default Modul 3

### 2.1 Daftar Permission Baru (`App\Enums\SystemPermission`)
Mengikuti konvensi `<resource>.<action>` Modul 1–2, 10 permission baru didaftarkan pada enum `SystemPermission` dan dikelompokkan dalam `SystemPermission::grouped()` agar otomatis tampil pada matriks `/admin/roles`:

* **Inventory Stocks:**
  * `inventory-stocks.view` — Melihat halaman *Stock Balances*, status stok (`In Stock` / `Low Stock` / `Out of Stock`), dan nilai persediaan (*Moving Average Cost* & *Total Value*) sesuai cakupan gudang user.
* **Stock Movements:**
  * `stock-movements.view` — Melihat halaman Kartu Stok *read-only* (`stock_movements`) sesuai cakupan gudang user.
* **Stock Transfers:**
  * `stock-transfers.view` — Melihat daftar dan detail dokumen Transfer Antar Gudang sesuai cakupan gudang user.
  * `stock-transfers.create` — Membuat `Draft` transfer, mengedit `Draft`, dan membatalkan `Draft` untuk gudang asal yang dapat diakses user.
  * `stock-transfers.ship` — Mengirim (`Draft` → `Shipped` / *In-Transit*) transfer dari gudang asal yang dapat diakses user.
  * `stock-transfers.receive` — Menerima (`Shipped` → `Received`) transfer di gudang tujuan yang dapat diakses user.
  * `stock-transfers.cancel-in-transit` — **Izin khusus level Manager:** Membatalkan transfer yang sudah `Shipped` (*In-Transit*), menulis jurnal pembalik `transfer_cancel_in` ke gudang asal, dan menghitung ulang *weighted average* gudang asal.
* **Stock Opnames:**
  * `stock-opnames.view` — Melihat daftar dan detail dokumen *Stock Opname* sesuai cakupan gudang user.
  * `stock-opnames.create` — Membuat `Draft`, mengedit `Draft`, membatalkan `Draft`, dan mengirim (`Submit`: `Draft` → `Pending Approval`) *Stock Opname* pada gudang yang dapat diakses user.
  * `stock-opnames.approve` — **Izin *Maker-Checker*:** Menyetujui (`Approved` → posting mutasi Kartu Stok) atau menolak (`Rejected` dengan alasan wajib) dokumen *Stock Opname* berstatus `Pending Approval` pada gudang yang dapat diakses user.

### 2.2 Matriks Hak Akses Default 6 System Roles (Modul 3)
*(Hak akses Modul 1 dan Modul 2 tetap dipertahankan; tabel di bawah adalah tambahan permission Modul 3 pada `RoleAndPermissionSeeder`.)*

| Role | Inventory Stocks | Stock Movements (Stock Card) | Stock Transfers | Stock Opnames |
| :--- | :--- | :--- | :--- | :--- |
| `Super Admin` | Full (`Gate::before`), selalu **All Warehouses** | Full | Full (termasuk `cancel-in-transit`) | Full (termasuk `approve`) |
| `Operational Manager` | `view` | `view` | `view`, `create`, `ship`, `receive`, `cancel-in-transit` | `view`, `create`, `approve` |
| `Warehouse` *(ter-scope)* | `view` | `view` | `view`, `create`, `ship`, `receive` *(tanpa `cancel-in-transit`)* | `view`, `create` *(tanpa `approve`)* |
| `Purchasing` | `view` | `view` | `view` | — |
| `Sales` | `view` | — | — | — |
| `Finance` | `view` | `view` | `view` | `view` |

> **Catatan:** Sama seperti Modul 1–2, seluruh permission untuk 5 *System Roles* non-`Super Admin` tetap dapat disesuaikan oleh *Super Admin* melalui UI `/admin/roles`.

---

## 3. Spesifikasi Skema Data, Mesin Ledger & Aturan Bisnis Detail

### 3.1 Mesin Inti `StockLedgerService`, Skema Ledger & Rumus *Moving Average Cost*

#### A. Struktur Tabel `inventory_stocks` (Saldo & Valuasi Berjalan)
| Kolom | Tipe & Batasan | Keterangan |
| :--- | :--- | :--- |
| `id` | `bigIncrements` PK | Primary key. |
| `warehouse_id` | `foreignId` → `warehouses.id`, `restrictOnDelete()` | Gudang lokasi stok. |
| `product_id` | `foreignId` → `products.id`, `restrictOnDelete()` | SKU produk (*Single Base UoM*). |
| `qty_on_hand` | `integer`, default `0`, `CHECK (qty_on_hand >= 0)` | Saldo fisik aktual saat ini (dilarang minus). |
| `average_cost` | `decimal(15,2)`, default `0.00`, `CHECK (average_cost >= 0)` | *Moving Average Cost* berjalan per unit di gudang ini (IDR). |
| `created_at`, `updated_at` | `timestamps` | Waktu penciptaan dan mutasi terakhir. |

* **Constraint & Index:** `UNIQUE (warehouse_id, product_id)`, index pada `product_id`.

#### B. Struktur Tabel `stock_movements` (Kartu Stok *Append-Only / Immutable*)
| Kolom | Tipe & Batasan | Keterangan |
| :--- | :--- | :--- |
| `id` | `bigIncrements` PK | Urutan kronologis posting yang ketat (*tie-breaker* untuk `occurred_at`). |
| `warehouse_id` | `foreignId` → `warehouses.id`, `restrictOnDelete()` | Gudang tempat mutasi terjadi. |
| `product_id` | `foreignId` → `products.id`, `restrictOnDelete()` | SKU produk yang bermutasi. |
| `movement_type` | `string(40)`, wajib | Didukung enum `App\Enums\StockMovementType`. |
| `quantity_delta` | `integer`, `CHECK (quantity_delta <> 0)` | Positif (`> 0`) untuk stok masuk; negatif (`< 0`) untuk stok keluar. Baris bernilai `0` tidak pernah ditulis. |
| `balance_before` | `integer`, `CHECK (balance_before >= 0)` | Saldo `qty_on_hand` tepat sebelum mutasi. |
| `balance_after` | `integer`, `CHECK (balance_after >= 0 AND balance_after = balance_before + quantity_delta)` | Saldo berjalan (*running balance*) tepat setelah mutasi. |
| `unit_cost` | `decimal(15,2)`, `CHECK (unit_cost >= 0)` | Snapshot biaya per unit yang berlaku pada mutasi ini (IDR). |
| `average_cost_after` | `decimal(15,2)`, `CHECK (average_cost_after >= 0)` | Snapshot `average_cost` gudang tepat setelah mutasi ini selesai (IDR). |
| `reference_type` | `string(60)`, wajib | Jenis dokumen sumber: `'stock_transfer'`, `'stock_opname'` (siap ditambah `'goods_receipt'`, `'delivery_order'` pada Modul 4–5). |
| `reference_id` | `unsignedBigInteger`, wajib | ID dokumen header sumber. |
| `reference_number` | `string(50)`, wajib | Nomor dokumen ter-denormalisasi (misal `TRF-20261227-0001`, `OPN-20261227-0001`) untuk pencarian cepat. |
| `notes` | `text`, opsional | Catatan baris/dokumen sumber. |
| `actor_id` | `foreignId` → `users.id`, `restrictOnDelete()` | User yang mengeksekusi transisi pemutasi stok (*shipper*, *receiver*, manager *cancel in-transit*, atau *opname approver*). |
| `occurred_at` | `timestamp`, wajib | Waktu posting mutasi. |
| `created_at` | `timestamp`, wajib | **Tanpa `updated_at` dan tanpa `deleted_at`** (`const UPDATED_AT = null`). |

* **Indexes:** Composite index `(warehouse_id, product_id, id)` untuk Kartu Stok kronologis, index `(reference_type, reference_id)`, index `occurred_at`, index `movement_type`.
* **Proteksi *Immutability*:** Model `StockMovement` memasang *model hook* `updating` dan `deleting` yang selalu melempar `LogicException('Stock movements are immutable and cannot be updated or deleted.')`. Tidak ada endpoint `PUT`/`PATCH`/`DELETE` maupun aksi UI edit/hapus untuk `stock_movements`.

#### C. Enum `App\Enums\StockMovementType`
* Nilai aktif Modul 3:
  * `opening_stock` (`+`) — Saldo awal dari *Stock Opname* bertipe `opening_stock` yang `Approved`.
  * `adjustment_in` (`+`) — Penyesuaian surplus fisik dari *Stock Opname* bertipe `periodic_count` yang `Approved`.
  * `adjustment_out` (`-`) — Penyesuaian defisit/rusak/hilang fisik dari *Stock Opname* bertipe `periodic_count` yang `Approved`.
  * `transfer_out` (`-`) — Barang keluar dari gudang asal saat Transfer Antar Gudang di-`Ship`.
  * `transfer_in` (`+`) — Barang masuk ke gudang tujuan saat Transfer Antar Gudang di-`Receive`.
  * `transfer_cancel_in` (`+`) — Jurnal pembalik pengembalian barang ke gudang asal saat Transfer *In-Transit* dibatalkan oleh Manager.
* *(Ekstensibilitas Modul 4–5: karena kolom DB memakai `string(40)`, penambahan case baru seperti `goods_receipt_in` di Modul 4 dan `delivery_order_out` di Modul 5 tidak memerlukan alter schema.)*

#### D. Protokol Transaksi, Anti-Race-Condition & Anti-Deadlock pada `StockLedgerService`
Seluruh mutasi stok **wajib** dieksekusi melalui `App\Services\Inventory\StockLedgerService` (controller tidak boleh memodifikasi `inventory_stocks` atau `stock_movements` secara langsung):
1. **Satu Transaksi Atomik:** Seluruh perubahan status dokumen, pembaruan `inventory_stocks`, dan penambahan `stock_movements` berjalan dalam satu `DB::transaction(...)`.
2. **Urutan Kunci Deterministik *(Anti-Deadlock)*:** Apabila satu dokumen memutasi banyak pasangan `(warehouse_id, product_id)`, seluruh pasangan wajib diurutkan berdasarkan `(warehouse_id ASC, product_id ASC)` sebelum kunci baris diambil.
3. **Inisialisasi Baris Idempoten + `lockForUpdate()` *(Anti-Race-Condition Baris Baru)*:** Sebelum mengunci baris `inventory_stocks`, service menjalankan `insertOrIgnore` (`ON CONFLICT (warehouse_id, product_id) DO NOTHING`) dengan `qty_on_hand = 0, average_cost = 0.00` agar baris pasti eksis, lalu segera mengambilnya dengan `InventoryStock::query()->where(...)->lockForUpdate()->firstOrFail()`.
4. **Penegakan Saldo Anti-Minus:** Jika `balance_before + quantity_delta < 0`, service segera menggagalkan transaksi dengan `ValidationException` (`422 Unprocessable Entity`) yang menyebutkan SKU dan selisih kekurangannya.

#### E. Rumus *Moving Average Cost* (Presisi Moneter `decimal(15,2)`)
Seluruh perhitungan biaya memakai aritmetika desimal presisi (`bcmath` / skala sen dengan pembulatan *half-up* ke 2 desimal) agar terbebas dari *floating-point drift*:
1. **Mutasi Masuk Pembawa Biaya** (`opening_stock`, `transfer_in`, `transfer_cancel_in`, serta kelak `goods_receipt_in` di Modul 4):
   * Jika `qty_lama = 0`, maka `average_cost_baru = unit_cost_masuk`.
   * Jika `qty_lama > 0`, maka:
     $$\text{average\_cost\_baru} = \text{round}\left(\frac{(\text{qty\_lama} \times \text{average\_cost\_lama}) + (\text{qty\_masuk} \times \text{unit\_cost\_masuk})}{\text{qty\_lama} + \text{qty\_masuk}},\ 2\right)$$
2. **Mutasi Keluar** (`transfer_out`, `adjustment_out`, serta kelak `delivery_order_out` di Modul 5):
   * `unit_cost` yang dicatat pada `stock_movements` adalah `average_cost_lama` gudang tersebut saat mutasi berlangsung.
   * `average_cost_after` tetap sama dengan `average_cost_lama` (termasuk ketika `qty_on_hand` turun menjadi `0`, `average_cost` terakhir tetap dipertahankan sebagai jejak biaya historis terakhir; nanti ketika stok baru masuk saat `qty_lama = 0`, aturan #1 langsung menyetelnya ke `unit_cost_masuk` yang baru).
3. **Mutasi Masuk Surplus *Periodic Count*** (`adjustment_in`):
   * `unit_cost` yang dipakai adalah `average_cost_lama > 0 ? average_cost_lama : product.purchase_price`.
   * Diterapkan ke rumus rata-rata tertimbang #1 (sehingga apabila gudang sudah memiliki `average_cost_lama > 0` nilainya tetap stabil, sedangkan apabila gudang tersebut sebelumnya `qty_lama = 0` dan `average_cost_lama = 0.00`, maka `average_cost` terinisialisasi bersih ke `product.purchase_price`).

---

### 3.2 Halaman *Stock Balances* (`/inventory/stocks`)
* **Route & Middleware:** `GET /inventory/stocks` (`permission:inventory-stocks.view`).
* **Query Matriks `CROSS JOIN` + `LEFT JOIN` *(Keputusan Wajib)*:**
  * Query membangun matriks pasangan `warehouses` (disaring ketat melalui `Warehouse::accessibleBy($user)`) `CROSS JOIN products` (dengan join ke `categories` dan `uoms`), lalu `LEFT JOIN inventory_stocks ON inventory_stocks.warehouse_id = warehouses.id AND inventory_stocks.product_id = products.id`.
  * Kolom turunan SQL:
    * `qty_on_hand = COALESCE(inventory_stocks.qty_on_hand, 0)`
    * `average_cost = COALESCE(inventory_stocks.average_cost, 0.00)`
    * `total_value = COALESCE(inventory_stocks.qty_on_hand, 0) * COALESCE(inventory_stocks.average_cost, 0.00)`
  * **Aturan Visibilitas Gudang/Produk Nonaktif *(Keputusan Builder)*:** Matriks menyertakan seluruh pasangan dengan `(warehouses.is_active = true AND products.is_active = true)` **ATAU** pasangan mana pun (termasuk gudang/produk yang sudah dinonaktifkan) yang masih memiliki `COALESCE(inventory_stocks.qty_on_hand, 0) > 0`. Dengan demikian:
    1. Seluruh SKU aktif pada gudang aktif yang belum pernah punya mutasi tetap tampil dengan `qty_on_hand = 0` (`Out of Stock`).
    2. Gudang tutup seperti `WH-BDG-01` yang tidak menyimpan barang tidak membanjiri daftar dengan baris `0` palsu.
    3. Jika ada barang tertinggal pada gudang/SKU yang belakangan dinonaktifkan, stok tersebut tetap terlihat agar nilai aset perusahaan tidak pernah hilang dari pantauan.
* **Klasifikasi Status Stok (`stock_status`):**
  * `out_of_stock` (**Out of Stock**): `qty_on_hand = 0`
  * `low_stock` (**Low Stock**): `qty_on_hand > 0 AND products.min_stock > 0 AND qty_on_hand <= products.min_stock`
  * `in_stock` (**In Stock**): `qty_on_hand > 0 AND (products.min_stock = 0 OR qty_on_hand > products.min_stock)`
* **Fitur UI & Filter:**
  * **3 Kartu Ringkasan KPI** (terhitung sesuai cakupan gudang user & filter gudang aktif): *Total Inventory Valuation (IDR)*, *Low Stock Items*, dan *Out of Stock Items*.
  * **Filter:** `search` (`LOWER(...) LIKE ?` pada `products.sku`, `products.name`, `warehouses.code`, `warehouses.name`), `warehouse_id` (dropdown gudang yang dapat diakses user), `category_id`, dan `stock_status` (`all` | `attention` [gabungan `low_stock` + `out_of_stock`] | `in_stock` | `low_stock` | `out_of_stock`).
  * **Kolom Tabel:** Warehouse (`code` + `name`), SKU & Product Name, Category, UoM, On Hand (`qty_on_hand`), Min Stock, Status Badge, Avg Cost (IDR), Total Value (IDR), dan aksi cepat **Stock Card** (tautan ke `/inventory/stock-movements?warehouse_id=...&product_id=...` yang muncul bila `can('stock-movements.view')`).
  * Pagination standar **15 baris per halaman** dengan `TablePagination` & `withQueryString()`.

---

### 3.3 Halaman *Stock Card / Stock Movements* (`/inventory/stock-movements`)
* **Route & Middleware:** `GET /inventory/stock-movements` (`permission:stock-movements.view`). 100% *read-only*.
* **Scoping:** Wajib memfilter `stock_movements.warehouse_id` ke `$user->accessibleWarehouseIds()` bila user tidak memiliki `All Warehouses`. Apabila parameter filter `warehouse_id` di query string berada di luar cakupan user, backend mengabaikan atau mengembalikan `403 Forbidden` (ditetapkan: jika `warehouse_id` eksplisit di luar scope user, kembalikan `403 Forbidden` agar tidak ada kebocoran eksistensi data).
* **Filter & Validasi:**
  * `search` (`LOWER(...) LIKE ?` pada `reference_number`, `products.sku`, `products.name`)
  * `warehouse_id` (dropdown gudang yang dapat diakses)
  * `product_id` (dropdown produk)
  * `movement_type` (sesuai enum `StockMovementType`)
  * `date_from` & `date_to` (validasi ketat `date_format:Y-m-d` dan `date_to >= date_from` demi keamanan PostgreSQL, konsisten dengan `AuditLogController` Modul 1)
* **Urutan & Kolom Tabel:** Urutan terbaru di atas (`occurred_at DESC, id DESC`), 15 baris/halaman. Menampilkan Date/Time, Warehouse, Product (`SKU` + `Name` + `UoM`), Movement Type (badge berwarna), Reference (`reference_number` menjadi tautan klik ke `/inventory/transfers/{id}` atau `/inventory/stock-opnames/{id}` apabila user memiliki izin `*.view` dokumen terkait, atau teks badge saja bila tidak), Qty Delta (`+N` hijau / `-N` merah), Balance Before → After, Unit Cost (IDR), Avg Cost After (IDR), dan Actor.

---

### 3.4 Transfer Stok Antar Gudang (`/inventory/transfers`)

#### A. Struktur Data `stock_transfers` & `stock_transfer_items`
* **`stock_transfers`:**
  * `id` (`bigIncrements` PK)
  * `transfer_number` (`string(40)`, wajib, unik — auto-generated `TRF-YYYYMMDD-XXXX`)
  * `source_warehouse_id` (`foreignId` → `warehouses.id`, `restrictOnDelete()`)
  * `destination_warehouse_id` (`foreignId` → `warehouses.id`, `restrictOnDelete()`, PostgreSQL `CHECK (source_warehouse_id <> destination_warehouse_id)`)
  * `status` (`string(30)`, enum `App\Enums\StockTransferStatus`: `draft`, `shipped`, `received`, `cancelled`)
  * `notes` (`text`, opsional)
  * `created_by` (`foreignId` → `users.id`, `restrictOnDelete()`)
  * `shipped_by` (`nullable foreignId` → `users.id`, `restrictOnDelete()`), `shipped_at` (`nullable timestamp`)
  * `received_by` (`nullable foreignId` → `users.id`, `restrictOnDelete()`), `received_at` (`nullable timestamp`)
  * `cancelled_by` (`nullable foreignId` → `users.id`, `restrictOnDelete()`), `cancelled_at` (`nullable timestamp`), `cancellation_reason` (`nullable text`)
  * `timestamps`
* **`stock_transfer_items`:**
  * `id` (`bigIncrements` PK)
  * `stock_transfer_id` (`foreignId` → `stock_transfers.id`, `cascadeOnDelete()` — header dokumen tidak pernah dihapus; hanya baris item yang disinkronkan ulang saat mengedit dokumen `draft`)
  * `product_id` (`foreignId` → `products.id`, `restrictOnDelete()`)
  * `quantity` (`integer`, `CHECK (quantity > 0)`)
  * `unit_cost` (`decimal(15,2)`, nullable saat `draft`, dikunci otomatis ke `average_cost` gudang asal saat `Ship`)
  * `notes` (`string(255)`, opsional)
  * `timestamps`
  * **Unique Constraint:** `UNIQUE (stock_transfer_id, product_id)` (mencegah duplikasi SKU dalam satu dokumen transfer).

#### B. Siklus Status & Endpoint Transfer
| Endpoint | Permission | Status Asal → Tujuan | Syarat Scoping & Aturan Bisnis |
| :--- | :--- | :--- | :--- |
| `GET /inventory/transfers` | `stock-transfers.view` | — | Daftar terpaginasi (15/halaman), filter `search` (`transfer_number`), `status`, `warehouse_id` (asal atau tujuan). |
| `GET /inventory/transfers/create` & `POST /inventory/transfers` | `stock-transfers.create` | → `draft` | Wajib `canAccessWarehouse(source_warehouse_id)`. `source_warehouse_id` ≠ `destination_warehouse_id`; keduanya & seluruh `product_id` wajib `is_active = true`; minimal 1 baris item, `quantity >= 1`, tanpa SKU duplikat. Dropdown `destination_warehouse_id` menampilkan seluruh gudang `Active` perusahaan selain gudang asal agar staf cabang dapat mengirim ke cabang lain. |
| `GET /inventory/transfers/{transfer}` | `stock-transfers.view` | — | Menampilkan header, timeline status & aktor, tabel baris SKU (beserta `unit_cost` & subtotal nilai bila sudah `shipped`/`received`), serta tombol transisi sesuai izin & status. |
| `GET /inventory/transfers/{transfer}/edit` & `PUT /inventory/transfers/{transfer}` | `stock-transfers.create` | `draft` → `draft` | Hanya bila `status === 'draft'` dan `canAccessWarehouse(source_warehouse_id)`. Mengganti header & baris item dalam transaksi DB. |
| `POST /inventory/transfers/{transfer}/cancel` | `stock-transfers.create` | `draft` → `cancelled` | Khusus pembatalan `draft` (0 mutasi Kartu Stok). Wajib `canAccessWarehouse(source_warehouse_id)`. `cancellation_reason` opsional. |
| `POST /inventory/transfers/{transfer}/ship` | `stock-transfers.ship` | `draft` → `shipped` | Mengunci baris `stock_transfers` (`lockForUpdate()`), cek `status === 'draft'`, cek `canAccessWarehouse(source_warehouse_id)`, validasi ulang kedua gudang & semua SKU masih `is_active = true`. Memanggil `StockLedgerService`: menolak (`422`) bila saldo asal kurang untuk SKU mana pun, mengunci `item.unit_cost = stock.average_cost`, memotong stok gudang asal, dan menulis `transfer_out`. |
| `POST /inventory/transfers/{transfer}/receive` | `stock-transfers.receive` | `shipped` → `received` | Mengunci baris `stock_transfers` (`lockForUpdate()`), cek `status === 'shipped'`, cek `canAccessWarehouse(destination_warehouse_id)`. Tetap diizinkan walau gudang/produk sempat dinonaktifkan saat barang sudah di jalan agar stok *in-transit* tidak menggantung. Memanggil `StockLedgerService`: menambah stok gudang tujuan memakai `item.unit_cost`, menghitung ulang `average_cost` tujuan secara tertimbang, dan menulis `transfer_in`. |
| `POST /inventory/transfers/{transfer}/cancel-in-transit` | `stock-transfers.cancel-in-transit` | `shipped` → `cancelled` | **Khusus level Manager *(Keputusan Wajib)*:** Endpoint terpisah diproteksi `permission:stock-transfers.cancel-in-transit` (staf `Warehouse` ditolak `403`). Mengunci baris `stock_transfers` (`lockForUpdate()`), cek `status === 'shipped'`, cek `canAccessWarehouse(source_warehouse_id)`, wajib `cancellation_reason` (`required\|string\|max:500`). Memanggil `StockLedgerService`: mengembalikan `item.quantity` ke `source_warehouse_id` menggunakan `item.unit_cost` kiriman, **menghitung ulang `average_cost` gudang asal secara *weighted average***, dan menulis jurnal pembalik `transfer_cancel_in`. |

* **Aturan Visibilitas Scoping Daftar & Detail Transfer *(Keputusan Builder)*:**
  * User dengan `All Warehouses` melihat semua transfer.
  * User dengan *Specific Warehouses* (`$ids`) melihat transfer apabila `source_warehouse_id IN ($ids)` **ATAU** (`destination_warehouse_id IN ($ids)` **DAN** `status <> 'draft'`). Dengan demikian, draft internal yang belum dikirim gudang lain tidak membingungkan gudang tujuan, namun begitu dikirim (`shipped`) hingga `received` atau `cancelled` pasca-kirim, gudang tujuan dapat memantau status kiriman tersebut. Menembak URL transfer di luar aturan ini mengembalikan `403 Forbidden`.

---

### 3.5 *Stock Opname* & Saldo Awal (`/inventory/stock-opnames`)

#### A. Struktur Data `stock_opnames` & `stock_opname_items`
* **`stock_opnames`:**
  * `id` (`bigIncrements` PK)
  * `opname_number` (`string(40)`, wajib, unik — auto-generated `OPN-YYYYMMDD-XXXX`)
  * `warehouse_id` (`foreignId` → `warehouses.id`, `restrictOnDelete()`)
  * `type` (`string(30)`, enum `App\Enums\StockOpnameType`: `opening_stock`, `periodic_count`)
  * `status` (`string(30)`, enum `App\Enums\StockOpnameStatus`: `draft`, `pending_approval`, `approved`, `rejected`, `cancelled`)
  * `counted_at` (`date`, wajib — tanggal hitung fisik / tanggal cut-off saldo awal)
  * `notes` (`text`, opsional)
  * `created_by` (`foreignId` → `users.id`, `restrictOnDelete()`)
  * `submitted_by` (`nullable foreignId` → `users.id`, `restrictOnDelete()`), `submitted_at` (`nullable timestamp`)
  * `approved_by` (`nullable foreignId` → `users.id`, `restrictOnDelete()`), `approved_at` (`nullable timestamp`)
  * `rejected_by` (`nullable foreignId` → `users.id`, `restrictOnDelete()`), `rejected_at` (`nullable timestamp`), `rejection_reason` (`nullable text`)
  * `cancelled_by` (`nullable foreignId` → `users.id`, `restrictOnDelete()`), `cancelled_at` (`nullable timestamp`)
  * `timestamps`
* **`stock_opname_items`:**
  * `id` (`bigIncrements` PK)
  * `stock_opname_id` (`foreignId` → `stock_opnames.id`, `cascadeOnDelete()`)
  * `product_id` (`foreignId` → `products.id`, `restrictOnDelete()`)
  * `system_qty` (`integer`, `CHECK (system_qty >= 0)`)
  * `counted_qty` (`integer`, `CHECK (counted_qty >= 0)`)
  * `difference_qty` (`integer`, `CHECK (difference_qty = counted_qty - system_qty)`)
  * `unit_cost` (`decimal(15,2)`, `CHECK (unit_cost >= 0)`, default `0.00`)
  * `notes` (`string(255)`, opsional)
  * `timestamps`
  * **Unique Constraint:** `UNIQUE (stock_opname_id, product_id)`.

#### B. Aturan Bisnis Ketat per Tipe Opname
1. **Tipe `opening_stock` (*Opening Stock* — Pembatasan Wajib):**
   * **Hanya diizinkan bagi pasangan `(warehouse_id, product_id)` yang BELUM pernah memiliki 1 baris pun pada `stock_movements`** (`NOT EXISTS` di `stock_movements`), serta tidak sedang tercantum dalam dokumen `opening_stock` lain berstatus `pending_approval` untuk gudang yang sama.
   * Penegakan 3 lapis:
     1. **UI Create/Edit:** Ketika tipe `Opening Stock` dan gudang dipilih, dropdown SKU hanya mengizinkan (atau menonaktifkan dengan label *"Already initialized"*) produk aktif yang belum memiliki histori mutasi di gudang tersebut, dan mengisi default `unit_cost` dari `products.purchase_price` (dapat disesuaikan sebelum *Submit*).
     2. **Validasi Backend (`Store`, `Update Draft`, `Submit`):** Menolak (`422`) bila ada `product_id` yang sudah memiliki histori di `stock_movements` pada `warehouse_id` tersebut atau sedang *pending* di dokumen `opening_stock` lain, atau jika `counted_qty < 1`.
     3. **Re-validasi Atomik saat `Approve`:** Di dalam `DB::transaction` setelah mengunci baris `inventory_stocks`, sistem memverifikasi ulang bahwa `stock_movements` untuk `(warehouse_id, product_id)` masih berjumlah `0` (`422` jika sementara menunggu approval ternyata sudah ada mutasi lain masuk).
   * Nilai kolom: `system_qty = 0`, `counted_qty >= 1`, `difference_qty = counted_qty`, `unit_cost >= 0`. Saat `Approve`, memposting `movement_type = opening_stock` dan menginisialisasi `average_cost = unit_cost`.

2. **Tipe `periodic_count` (*Periodic Physical Count*):**
   * Boleh memilih produk aktif mana pun di gudang aktif tersebut (`counted_qty >= 0`).
   * **Snapshot `system_qty`:** Saat `Create`/`Update Draft`, `system_qty` diambil dari `COALESCE(inventory_stocks.qty_on_hand, 0)` (tidak dipercaya dari payload client). Saat `Submit` (`draft` → `pending_approval`), backend menyegarkan ulang `system_qty` dari saldo aktual saat submit dan menghitung `difference_qty = counted_qty - system_qty`.
   * ***Stale Count Guard* saat `Approve`:** Di dalam `DB::transaction` setelah mengunci baris `stock_opnames` dan seluruh baris `inventory_stocks` terkait (terurut `product_id ASC`), sistem memeriksa bahwa `inventory_stocks.qty_on_hand` saat ini **masih persis sama** dengan `item.system_qty` pada setiap baris. Bila di antara waktu *Submit* dan *Approve* sempat terjadi mutasi stok lain pada SKU mana pun di dokumen tersebut, approval ditolak (`422`) dengan menyebutkan SKU yang saldonya berubah agar Manager me-*Reject* dan staf melakukan penghitungan ulang tanpa menimpa mutasi sela.
   * **Posting Ledger saat `Approve`:**
     * `difference_qty === 0`: tetap tersimpan sebagai catatan bukti verifikasi fisik; **tidak** menulis baris ke `stock_movements` (konsisten dengan constraint `quantity_delta <> 0`).
     * `difference_qty > 0`: menulis `adjustment_in` dengan `unit_cost = stock.average_cost > 0 ? stock.average_cost : product.purchase_price` (disimpan juga ke `stock_opname_items.unit_cost`).
     * `difference_qty < 0`: menulis `adjustment_out` dengan `unit_cost = stock.average_cost` (disimpan juga ke `stock_opname_items.unit_cost`).

#### C. Endpoint & Pemisahan Wewenang *Stock Opname*
Seluruh endpoint memvalidasi `$user->canAccessWarehouse($warehouseId)` (`403 Forbidden` jika di luar cakupan gudang user):
* `GET /inventory/stock-opnames` (`stock-opnames.view`) — Daftar terpaginasi (15/halaman), filter `search` (`opname_number`), `warehouse_id`, `type`, `status`.
* `GET /inventory/stock-opnames/create` & `POST /inventory/stock-opnames` (`stock-opnames.create`) — Membuat `draft` (gudang & seluruh produk wajib `is_active = true`).
* `GET /inventory/stock-opnames/{stockOpname}` (`stock-opnames.view`) — Halaman detail lengkap: header, ringkasan jumlah item/total selisih/estimasi nilai penyesuaian, tabel perbandingan `System Qty` vs `Counted Qty` vs `Difference`, timeline aktor, dan tombol aksi (`Edit`, `Submit`, `Cancel`, `Approve`, `Reject`) sesuai izin & status.
* `GET /inventory/stock-opnames/{stockOpname}/edit` & `PUT /inventory/stock-opnames/{stockOpname}` (`stock-opnames.create`) — Hanya untuk status `draft`.
* `POST /inventory/stock-opnames/{stockOpname}/cancel` (`stock-opnames.create`) — `draft` → `cancelled` (0 mutasi stok).
* `POST /inventory/stock-opnames/{stockOpname}/submit` (`stock-opnames.create`) — `draft` → `pending_approval` (re-validasi gudang & produk aktif, refresh `system_qty`, validasi aturan `opening_stock`).
* `POST /inventory/stock-opnames/{stockOpname}/approve` (`stock-opnames.approve`) — `pending_approval` → `approved` (posting atomik via `StockLedgerService`).
* `POST /inventory/stock-opnames/{stockOpname}/reject` (`stock-opnames.approve`) — `pending_approval` → `rejected` (wajib `rejection_reason`, `required|string|max:500`; status `rejected` bersifat terminal agar jejak pengajuan dan alasan penolakan tetap utuh).
* **Aturan *Maker-Checker* Praktis *(Keputusan Builder)*:** Staf `Warehouse` hanya memiliki `stock-opnames.create` sehingga selalu memerlukan persetujuan pemegang `stock-opnames.approve`. Pemegang `stock-opnames.approve` (`Operational Manager` / `Super Admin`) diizinkan menyetujui pengajuan staf maupun dokumen *Opening Stock* / opname yang dibuatnya sendiri agar perusahaan skala menengah tidak terhambat saat hanya ada satu Manager bertugas.

---

### 3.6 Integrasi Sidebar, Audit Log Forensik & Generator Nomor Dokumen
1. **Domain Route (`routes/inventory.php`):** Didaftarkan di `bootstrap/app.php` dengan middleware `['web', 'auth']`, prefix `'inventory'`, dan name prefix `'inventory.'`, sejajar dengan `routes/admin.php` dan `routes/master.php`.
2. **Sidebar (`AppSidebar.vue`):** Menambahkan seksi navigasi **Inventory** (urutan: *Platform* → *Inventory* → *Master Data* → *Administration*, disembunyikan otomatis bila user tidak memegang satu pun permission `*.view` Inventory) berisi 4 menu sesuai permission:
   * `Stock Balances` (`inventory-stocks.view`)
   * `Stock Card` (`stock-movements.view`)
   * `Stock Transfers` (`stock-transfers.view`)
   * `Stock Opnames` (`stock-opnames.view`)
3. **Audit Log Forensik (`AuditLogger` & `AuditLogController`):**
   * `AuditLogController::CATEGORIES` diperluas dari 10 kategori Modul 1–2 menjadi 12 kategori dengan menambahkan `'StockTransfer'` dan `'StockOpname'`.
   * Setiap peristiwa siklus hidup dokumen dicatat melalui `AuditLogger::record(...)` (otomatis memperoleh `ip_address` & `user_agent`):
     * `StockTransfer`: `created`, `updated`, `cancelled`, `shipped`, `received`, `cancelled_in_transit` (beserta metadata `transfer_number`, `source_warehouse`, `destination_warehouse`, `items_count`, dan `cancellation_reason` bila ada).
     * `StockOpname`: `created`, `updated`, `cancelled`, `submitted`, `approved`, `rejected` (beserta metadata `opname_number`, `warehouse`, `type`, `items_count`, `posted_movements_count`, dan `rejection_reason` bila ditolak).
4. **Generator Nomor Dokumen Atomik *(Keputusan Builder)*:**
   * Format: `TRF-YYYYMMDD-XXXX` (misal `TRF-20261227-0001`) dan `OPN-YYYYMMDD-XXXX` (misal `OPN-20261227-0001`).
   * Dibangkitkan di dalam `DB::transaction` menggunakan mekanisme penguncian atomik PostgreSQL (misal tabel counter `document_sequences` dengan `lockForUpdate()` per `(prefix, period_key)` atau PostgreSQL advisory transaction lock `pg_advisory_xact_lock`) sehingga dua pembuatan dokumen paralel di detik yang sama tidak pernah menabrak unique index.

---

### 3.7 Portfolio Demo Seeder (`InventorySeeder` dipanggil dari `DatabaseSeeder`)
Menjalankan `php artisan migrate:fresh --seed` memanggil `InventorySeeder` setelah `MasterDataSeeder` secara idempoten (tidak menggandakan mutasi bila dijalankan ulang) dengan memposting seluruh saldo melalui `StockLedgerService` agar `inventory_stocks` dan `stock_movements` 100% sinkron:
* **Opening Stock (Approved oleh `Operational Manager`):**
  * 1 dokumen `Opening Stock` (`Approved`) untuk `WH-JKT-01` mencakup 8 dari 9 produk aktif (menyisakan 1 produk aktif sengaja belum memiliki mutasi agar status `Out of Stock (0)` dari `LEFT JOIN` dan kelayakan `Opening Stock` langsung dapat didemonstrasikan; serta 2 produk dibuat berada pada rentang `Low Stock <= min_stock`).
  * 1 dokumen `Opening Stock` (`Approved`) untuk `WH-SBY-01` mencakup 6 produk aktif dengan sedikit variasi `unit_cost` pada 1–2 SKU untuk memperlihatkan kalkulasi *Moving Average Cost* saat menerima transfer dari Jakarta.
* **Stock Transfers (3 status kunci):**
  * 1 transfer `Received` (`WH-JKT-01` → `WH-SBY-01`, dikirim oleh staf `Warehouse` Jakarta & diterima oleh `Operational Manager`) — memperlihatkan pasangan `transfer_out` + `transfer_in` dan pembaruan *weighted average* di `WH-SBY-01`.
  * 1 transfer `Shipped` (*In-Transit*, `WH-JKT-01` → `WH-SBY-01`) — siap untuk diuji aksi **Receive** atau **Cancel In-Transit (Manager)** pada demo portofolio.
  * 1 transfer `Draft` (`WH-JKT-01` → `WH-SBY-01`) — siap diuji edit, `Ship`, atau `Cancel Draft`.
* **Stock Opnames (2 status kunci selain Opening Stock):**
  * 1 `Periodic Count` (`Approved`) di `WH-JKT-01` memuat 1 baris defisit rusak (`adjustment_out`) dan 1 baris selisih `0` (verifikasi fisik tanpa menulis baris ke `stock_movements`).
  * 1 `Periodic Count` (`Pending Approval`) yang dibuat & disubmit oleh `warehouse@titanium-erp.test` (`Andi Wijaya` di `WH-JKT-01`) — siap langsung diuji aksi **Approve** atau **Reject** oleh `Operational Manager` saat demo.

---

## 4. Batasan Teknis (*Constraints*) & Pendekatan Arsitektur

### 4.1 Constraints
* **Tech Stack:** PHP 8.2+, Laravel 12, PostgreSQL, Inertia.js v2 (`@inertiajs/vue3`), Vue 3 `<script setup lang="ts">`, TypeScript, Tailwind CSS v3 + Radix-Vue (`resources/js/components/ui/*`), Lucide icons, Ziggy `route()`, dan PHPUnit 11.5 (`RefreshDatabase`).
* **Bahasa UI & Kode:** Seluruh teks UI, label status, pesan validasi, nama route, kode, dan test menggunakan **Bahasa Inggris bisnis yang konsisten**.
* **Keamanan Backend:** Setiap route `/inventory/*` diproteksi middleware `auth` + `permission:<resource>.<action>` serta pengecekan `Warehouse::accessibleBy()` / `canAccessWarehouse()` di controller/service agar manipulasi HTTP langsung selalu mengembalikan `403` atau `422`.
* **Kompatibilitas PostgreSQL:** Pencarian menggunakan `LOWER(...) LIKE ?`, filter tanggal divalidasi ketat `Y-m-d`, constraint `CHECK` dan `lockForUpdate()` memakai semantik PostgreSQL standar, dan perhitungan uang memakai presisi `decimal(15,2)`.

### 4.2 Approaches Considered (Pilihan Pendekatan yang Dipertimbangkan)

1. **Pendekatan 1: *Dual-Table Transactional Ledger* (`inventory_stocks` + `stock_movements`) via Terpusat `StockLedgerService` (`SELECT ... FOR UPDATE`) + Halaman Penuh (`Index`/`Create`/`Edit`/`Show`) untuk Dokumen Multi-Item *(Dipilih)***
   * **Gambaran:** Menyimpan saldo & *Moving Average Cost* berjalan di `inventory_stocks` yang selalu disinkronkan secara atomik bersama buku besar *append-only* `stock_movements` lewat satu service `StockLedgerService` di dalam `DB::transaction` dengan penguncian baris deterministik `lockForUpdate()`. Domain baru `routes/inventory.php` (`/inventory/*`); halaman baca-saja (`Stock Balances`, `Stock Card`) memakai pola tabel standar, sedangkan dokumen multi-item (`Stock Transfers`, `Stock Opnames`) memakai halaman dedikasi `Index`, `Create`, `Edit` (Draft), dan `Show`.
   * **Trade-off & Alasan Dipilih:** Membutuhkan disiplin pengujian invarian sinkronisasi antara `inventory_stocks` dan `SUM(stock_movements.quantity_delta)`, serta menambah beberapa halaman Vue dibanding pola modal tunggal. Namun pendekatan ini memberikan performa query *Stock Balances* & filter *Low Stock* instan, perhitungan *Moving Average Cost* yang bersih, proteksi anti-minus *concurrency-safe* di PostgreSQL, kontrak layanan siap pakai untuk Modul 4 & 5, dan UX dokumen multi-SKU ber-URL langsung dari Kartu Stok.

2. **Pendekatan 2: *Pure Ledger-Only* (`stock_movements` Saja Tanpa Tabel `inventory_stocks`, Saldo Dihitung Agregasi SQL / View) + Halaman Penuh Dokumen *(Tidak Dipilih)***
   * **Trade-off:** Menghilangkan kemungkinan drift dua tabel, tetapi kalkulasi *Moving Average Cost* yang bergantung urutan kronologis sangat mahal dan rumit bila dihitung ulang di SQL setiap request, serta penguncian anti-minus membutuhkan *advisory lock* manual karena tidak ada baris saldo per `(warehouse_id, product_id)`.

3. **Pendekatan 3: *Dual-Table Ledger* Dipicu *Eloquent Model Observers* + Seluruh Form Dokumen di Dalam *Modal Dialog* *(Tidak Dipilih)***
   * **Trade-off:** Menghemat beberapa file Vue, tetapi *Observer* menyembunyikan efek samping mutasi ledger (rawan terpanggil tidak sengaja di test/factory dan sulit diorkestrasi lintas Modul 4–5), form tabel banyak SKU di dalam modal terasa sempit, dan referensi dokumen pada Kartu Stok kehilangan URL detail langsung (`/inventory/transfers/{id}`).

---

## 5. Keputusan yang Dikunci vs Builder Calls vs Ruang Keputusan Implementer

### 5.1 Keputusan yang Sudah Dikunci Bersama
* **Alur Transfer Antar Gudang (Opsi A):** 2 tahap dengan status *In-Transit* (`Draft` → `Shipped` → `Received`, plus `Cancelled`).
* **Kontrol *Stock Opname* (Opsi A):** *Maker-Checker* dengan persetujuan Manager (`Draft` → `Pending Approval` → `Approved` / `Rejected` / `Cancelled`).
* **Metode Valuasi Persediaan (Opsi A):** *Moving Average Cost* per gudang (`inventory_stocks.average_cost`) + snapshot `unit_cost` di `stock_movements`.
* **Pendekatan Arsitektur:** **Pendekatan 1** (*Dual-Table Ledger* via `StockLedgerService` dengan `SELECT ... FOR UPDATE` + domain `routes/inventory.php` + halaman penuh `Index`/`Create`/`Edit`/`Show` untuk dokumen multi-item).
* **Koreksi Wajib 1 (`Cancel In-Transit`):** Pembatalan transfer berstatus `Shipped` (*In-Transit*) dibatasi khusus pemegang izin level Manager (`stock-transfers.cancel-in-transit`), dilarang bagi staf `Warehouse`, dan jurnal pembaliknya (`transfer_cancel_in`) **wajib menghitung ulang *Moving Average Cost* secara *weighted average*** di gudang asal.
* **Koreksi Wajib 2 (`Stock Balances` untuk SKU Bersaldo `0`):** Query halaman `/inventory/stocks` menggunakan matriks `CROSS JOIN` + `LEFT JOIN inventory_stocks` sehingga SKU aktif tanpa histori mutasi tetap muncul bersaldo `0` (`Out of Stock`).
* **Koreksi Wajib 3 (Pembatasan `Opening Stock`):** Tipe `Opening Stock` dibatasi ketat **hanya** untuk pasangan `(warehouse_id, product_id)` yang belum memiliki satu pun baris di `stock_movements` (divalidasi saat input/submit dan diverifikasi ulang di bawah lock saat approval).
* **Tambahan RBAC `Purchasing`:** Selain `inventory-stocks.view`, role `Purchasing` juga diberikan `stock-movements.view` (Kartu Stok) dan `stock-transfers.view` (Transfer Antar Gudang).

### 5.2 Daftar Keputusan Default oleh Builder (*Builder Calls — Dapat Dikoreksi*)
1. **Visibilitas Entitas Nonaktif di `/inventory/stocks`:** Matriks `CROSS JOIN + LEFT JOIN` menampilkan semua pasangan gudang aktif × produk aktif, ditambah pasangan nonaktif mana pun yang masih memiliki `qty_on_hand > 0` agar aset yang tersisa tidak pernah tersembunyi tanpa membanjiri tabel dengan baris `0` gudang tutup (`WH-BDG-01`).
2. **Visibilitas `Draft` Transfer Lintas Cabang:** User ter-scope gudang spesifik melihat dokumen transfer apabila gudangnya adalah `source_warehouse_id` ATAU (`destination_warehouse_id` DAN `status <> 'draft'`), sehingga draft internal yang belum dikirim cabang lain tidak membingungkan penerima.
3. **Penerimaan / Pembatalan Barang Sudah *In-Transit* Jika Master Dinonaktifkan:** Dokumen yang sudah terlanjur `Shipped` tetap dapat di-`Receive` (atau `Cancel In-Transit` oleh Manager) walau gudang/SKU dinonaktifkan di tengah jalan, agar barang fisik *in-transit* tidak terjebak permanen.
4. **Kebijakan *Stale Count Guard* & *Maker-Checker* Praktis pada *Stock Opname*:** Saat `Approve`, backend memastikan `qty_on_hand` terkini masih sama persis dengan `system_qty` saat `Submit` (`422` jika ada mutasi sela). Pemegang `stock-opnames.approve` (`Operational Manager` / `Super Admin`) diizinkan menyetujui dokumen yang diajukan staf maupun dokumen *Opening Stock* / opname yang dibuatnya sendiri.
5. **Kolom Tambahan Audit Ledger (`balance_before` & `average_cost_after`):** Disimpan di `stock_movements` bersama `balance_after` & `unit_cost` agar rekonsiliasi historis tiap baris Kartu Stok self-contained.
6. **Penomoran Dokumen Atomik:** Nomor otomatis `TRF-YYYYMMDD-XXXX` dan `OPN-YYYYMMDD-XXXX` dibangkitkan secara atomik di dalam transaksi DB (kebal tabrakan *concurrency*).
7. **Urutan Sidebar & Pagination:** Menu **Inventory** ditempatkan di antara *Platform* dan *Master Data*, dengan pagination standar 15 baris/halaman konsisten Modul 1–2.
8. **Visibilitas Kolom Rupiah Valuasi (`Average Cost` & `Total Value`):** Ditampilkan bagi seluruh pemegang `inventory-stocks.view` (konsisten dengan `products.purchase_price` di Modul 2 yang dapat dilihat oleh role operasional).

### 5.3 Diserahkan kepada Implementer (*Left to the Builder*)
* Pilihan mekanisme implementasi penomoran atomik (`document_sequences` table dengan `lockForUpdate()` vs `pg_advisory_xact_lock`) serta penggunaan `bcmath` vs integer-sen selama presisi `decimal(15,2)` bebas *float drift* dan lolos uji *concurrency*.
* Tata letak rinci komponen form dinamis baris SKU (tambah/hapus baris, autocomplete/select produk, tampilan live stok gudang saat memilih SKU di Transfer/Opname), ikon Lucide per menu, dan desain badge status.
* Pembagian *Action/Service* pendukung (`StockTransferService`, `StockOpnameService`, `DocumentNumberGenerator`), urutan task TDD, dan struktur detail file migrasi & factory selama seluruh skema, constraint DB, permission, audit log, dan aturan bisnis pada spesifikasi ini terpenuhi 100%.
