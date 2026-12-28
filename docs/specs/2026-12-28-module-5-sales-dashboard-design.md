# Titanium ERP — PRD & Spesifikasi Desain Modul 5: Sales (Order-to-Cash) & Executive Dashboard

**Tanggal:** 2026-12-28  
**Status:** Draft — Pending Approval  
**Studi Kasus Bisnis:** Perusahaan Distribusi / Trading B2B Multi-Gudang (*PT Titanium Jaya Distribusi*)  
**Model Sistem:** Single-Company Internal ERP (Non-SaaS, Multi-Gudang)  
**Prasyarat:** Modul 1–4 (*Completed & Verified* — invarian `Customer` COD/Kredit, `StockLedgerService`, `StockMovementType`, `DocumentNumberGenerator` / `document_sequences`, enum `PaymentMethod`, `AuditLogger`, dan *Staff-to-Warehouse Scoping*).

---

## 1. Tujuan & Ruang Lingkup Modul 5 (*Intent, Goals, Non-Goals, Anti-Goals*)

### 1.1 Tujuan & Latar Belakang (*Intent & Why*)
Modul 5 menuntaskan siklus **Order-to-Cash (O2C)** penuh bagi **PT Titanium Jaya Distribusi**: `Sales Order (SO) → Credit/COD Check & Approval Override → Delivery Order (Stok Keluar + Snapshot COGS) → Sales Invoice (Strict Delivery-Linked Invoicing) → Customer Payment / AR Receipt (+ Void Payment)`, sekaligus mengubah `/dashboard` menjadi **Permission-Adaptive Executive Dashboard** lintas modul (Sales, Procurement, Inventory, dan Pending Actions) tanpa buku besar akuntansi (*Double-Entry GL*).

Modul ini menutup seluruh rantai operasional distribusi B2B dengan kontrol internal nyata: pemisahan wewenang kredit (*Segregation of Duties* `sales-orders.approve-credit`), pencegahan kebocoran plafon kredit & *race condition* hingga level `SELECT ... FOR UPDATE` pada baris `customers`, perlindungan stok anti-minus saat pengiriman barang, pencatatan *snapshot* HPP/COGS pada `Delivery Order` & `Sales Invoice` sehingga profitabilitas kotor (*Gross Profit / Margin*) dapat dihitung presisi tanpa *Double-Entry GL*, perlindungan *anti-double-billing* & *anti-overpayment* di PostgreSQL, isolasi data finansial/margin lintas role hingga level payload JSON Inertia, serta jejak audit forensik tanpa *hard-delete* dokumen transaksi.

### 1.2 Goals Modul 5
1. **Sales Orders & Kontrol Kredit/COD (`/sales/sales-orders`):** Mengelola pesanan penjualan dengan referensi opsional `customer_po_number` (`nullable string(100)`, non-unik), *snapshot* `payment_terms_days` & `tax_rate` (default `11.00%`), *Auto-Confirm* untuk SO aman vs eskalasi ke `Pending Credit Approval` saat melanggar plafon kredit, memiliki tagihan `Overdue`, atau customer COD masih memiliki tagihan belum lunas, rumus `credit_exposure` anti-*double-counting* (termasuk `Posted DO` belum tertagih pada SO `closed`), *soft warning* ketersediaan stok, `unit_price > 0` (prefill `products.selling_price` + *warning* visual jika di bawah harga beli referensi), `Cancel Draft`, `Cancel SO` (`delivered_qty = 0`), dan `Close Short` (`partially_delivered`, wajib alasan).
2. **Delivery Orders, Integrasi Ledger & Snapshot COGS (`/sales/delivery-orders`):** Mencatat surat jalan pengiriman per gudang (ter-scope `accessibleWarehouseIds()`), menegakkan batas *anti-over-deliver*, memposting stok keluar atomik melalui `StockLedgerService` (`delivery_order_out`, *hard-block* anti-minus `422`), menyimpan *snapshot* `unit_cost >= 0` dari `average_cost` gudang pada `delivery_order_items`, serta menyediakan **`Cancel Posted DO`** khusus level Manager (`delivery-orders.cancel-posted`) dengan 4 syarat pengaman ketat dan jurnal pembalik `delivery_order_cancel_in` (*weighted average*).
3. **Sales Invoices & *Strict Delivery-Linked Invoicing* (`/sales/sales-invoices`):** Company-wide Finance dengan nomor internal **`INV-YYYYMMDD-XXXX`** (tanpa nomor faktur eksternal). Menautkan ≥1 `Delivery Order` berstatus `Posted` dari SO yang sama melalui pivot `sales_invoice_delivery_orders` berproteksi *partial unique index* PostgreSQL (*anti-double-billing*), mengagregasi `sales_invoice_items` menjadi 1 baris per SO item lengkap dengan `cogs_total` dan agregat `total_cogs` di header, mengunci `unit_price` & `tax_rate` dari SO, mengunci **`due_date === invoice_date` untuk customer COD** (`payment_terms_days === 0`), memisahkan visibilitas HPP/margin melalui permission **`sales-invoices.view-margin`**, mengelola siklus `Draft → Unpaid → Partially Paid → Paid` (+ `Cancelled` dari `Draft` dan `Void` hanya saat `paid_amount = 0`), menghitung status `Overdue` secara dinamis, serta menampilkan **3 kartu KPI AR** (*Outstanding AR*, *Overdue AR*, *Overdue Count*).
4. **Customer Payments / AR Receipts & `Void Payment` (`/sales/customer-payments` & Panel Detail Invoice):** Prefix dokumen **`RCP-YYYYMMDD-XXXX`** (terpisah dari `PAY` milik Supplier Payment Modul 4), mencatat penerimaan pembayaran cicilan maupun pelunasan secara atomik (`DB::transaction` + `lockForUpdate()`, *anti-overpayment*), register pembayaran AR lintas faktur bagi Finance/Manager/Sales, fitur **`Void Payment`** (`customer-payments.void`, wajib `void_reason`) tanpa edit/hapus yang menghitung ulang `paid_amount` dan status faktur secara atomik, serta memakai ulang enum `App\Enums\PaymentMethod` Modul 4.
5. **Permission-Adaptive Executive Dashboard (`/dashboard`):** Digerakkan `ExecutiveDashboardService` secara *live on-demand* dalam 1 response Inertia (tanpa cache/tabel ringkasan yang rawan *drift*). Mengisolasi query & payload per permission (mengembalikan `null` bila tidak berizin — tidak hanya `v-if` di Vue), memisahkan *Period Metrics* (`This Month`, `Last 30 Days`, `This Quarter`, `Year to Date`) dari *Live Snapshot (*As of today*)*, menyajikan grafik **SVG + Tailwind ringan 6 bulan terakhir** (*zero* dependency npm baru, *zero-scale guard*, dukungan dark/light mode, tooltip hover, aman untuk Gross Profit negatif), 7 antrean *Pending Actions* ber-deep-link, *Top 5 Customers*, widget *Stock Attention* yang memakai ulang query matriks `CROSS JOIN + LEFT JOIN` dari `InventoryStockQueryService` (identik 100% dengan `/inventory/stocks`), serta kartu *Welcome & Quick Shortcuts* sebagai fallback bagi *Custom Role* tanpa KPI.
6. **Matriks RBAC, Navigasi Sidebar, Deep-Link Kartu Stok, Audit Log Forensik & `SalesSeeder`:** Mendaftarkan 17 permission baru pada `SystemPermission`, mengatur hak akses default 6 *System Roles*, menambahkan seksi menu **Sales** di Sidebar, mengaktifkan deep-link Kartu Stok (`/inventory/stock-movements`) untuk `reference_type = 'delivery_order'` ke `/sales/delivery-orders/{id}`, memperluas `AuditLogController::CATEGORIES` menjadi **20 kategori** (`SalesOrder`, `DeliveryOrder`, `SalesInvoice`, `CustomerPayment`), serta menyediakan `SalesSeeder` idempoten lintas 3 bulan terakhir.

### 1.3 Non-Goals Modul 5
* **Quotation, CRM Pipeline & Diskon Bertingkat / Multi-Pricelist per Customer:** Pesanan dimulai langsung dari `Sales Order` menggunakan harga satuan bersih per baris.
* **Sales Return / Retur Penjualan & Credit Note Pasca-Invoice:** Penanganan salah posting pengiriman sebelum ditagihkan ditangani lewat `Cancel Posted DO`; pengembalian/kerusakan fisik pasca-invoice dicatat lewat *Stock Opname* (`Periodic Count`) di Modul 3.
* ***Soft Stock Reservation* / Allocated Qty Mengambang:** Konsisten dengan Modul 3, sistem hanya melacak saldo fisik aktual (`qty_on_hand`).
* **PPh 22/23, Biaya Pengiriman (*Freight Charge*), & Multi-Currency:** Seluruh dokumen O2C menggunakan mata uang tunggal `IDR`.
* **Jurnal Akuntansi *Double-Entry General Ledger*, Integrasi Payment Gateway, & e-Faktur Pajak:** Selaras dengan *Global Non-Goals* di `AGENTS.md`.
* **Ekspor PDF / Excel Faktur & Surat Jalan:** Di luar cakupan MVP.

### 1.4 Anti-Goals (Kondisi Gagal Meskipun Kode Jalan)
* Dua konfirmasi `Sales Order` paralel berhasil menembus `credit_limit` karena tidak mengunci baris `customers` dengan `lockForUpdate()`.
* *Double-counting* atau *blind-spot* pada `credit_exposure` (misalnya `Posted DO` milik SO `closed` yang belum dibuatkan invoice terposting tidak masuk exposure sehingga batas kredit sementara tampak longgar).
* Customer COD (`payment_terms_days === 0`) berhasil memundurkan `due_date > invoice_date` saat `Draft`, atau lolos *auto-confirm* padahal masih memiliki tagihan COD belum lunas.
* Satu `Delivery Order` berhasil masuk ke lebih dari 1 `Sales Invoice` aktif (termasuk dua `Draft` paralel — *double-billing*).
* `paid_amount` melebihi `grand_total` (*overpayment*), atau `Sales Invoice` berhasil di-`Void` saat `paid_amount > 0`.
* Kebocoran data finansial, COGS, Gross Profit, atau Margin % di payload JSON Inertia kepada `Sales`, `Warehouse`, atau *Custom Role* yang tidak memiliki `sales-invoices.view-margin` / `sales-invoices.view` / `supplier-invoices.view`.
* Saldo `qty_on_hand` gudang menjadi negatif (`< 0`) saat `Post DO`, atau `Cancel Posted DO` gagal hanya karena `unit_cost = 0.00` (dari `Opening Stock`).
* Staf `Warehouse` dengan cakupan gudang spesifik dapat melihat/memproses SO/DO gudang lain atau melihat stok gudang lain pada widget Executive Dashboard.

---

## 2. Daftar Permission & Matriks Hak Akses Default Modul 5

### 2.1 Daftar Permission Baru (`App\Enums\SystemPermission`)
Mengikuti konvensi `<resource>.<action>` Modul 1–4, **17 permission baru** didaftarkan pada `App\Enums\SystemPermission` dan dikelompokkan di `SystemPermission::grouped()` agar otomatis tampil pada matriks `/admin/roles`:

* **Sales Orders (5):**
  * `sales-orders.view` — Melihat daftar dan detail SO sesuai cakupan gudang dan aturan visibilitas role.
  * `sales-orders.create` — Membuat `Draft` SO, mengedit `Draft`, membatalkan `Draft` (`cancel-draft`), dan mengonfirmasi (`Confirm`: *auto-confirm* atau eskalasi ke `Pending Credit Approval`).
  * `sales-orders.approve-credit` — **Izin *Segregation of Duties* Kredit:** Menyetujui (*credit override* dengan catatan wajib) atau menolak (`Rejected`, alasan wajib) SO berstatus `Pending Credit Approval`.
  * `sales-orders.cancel` — Membatalkan SO berstatus `Confirmed` yang belum pernah dikirim (`delivered_qty = 0`), wajib alasan.
  * `sales-orders.close` — Menutup sisa SO berstatus `Partially Delivered` (`Close Short`), wajib alasan.
* **Delivery Orders (4):**
  * `delivery-orders.view` — Melihat daftar dan detail surat jalan DO sesuai cakupan gudang user.
  * `delivery-orders.create` — Membuat `Draft` DO, mengedit `Draft`, dan membatalkan `Draft` pada gudang yang dapat diakses user.
  * `delivery-orders.post` — Memposting (`Draft` → `Posted`) DO yang langsung mengurangi saldo stok via `StockLedgerService` dan menyimpan *snapshot* `unit_cost` (COGS).
  * `delivery-orders.cancel-posted` — **Izin khusus level Manager:** Membatalkan DO berstatus `Posted` (selama 4 syarat pengaman terpenuhi) dengan jurnal pembalik `delivery_order_cancel_in`.
* **Sales Invoices (5):**
  * `sales-invoices.view` — Melihat daftar KPI AR, filter `Overdue`, dan detail `Sales Invoice` (tanpa informasi COGS/HPP/Margin jika tidak memiliki `sales-invoices.view-margin`).
  * `sales-invoices.view-margin` — **Izin isolasi profitabilitas:** Melihat `total_cogs`, `cogs_total` per item, *Gross Profit*, dan *Gross Margin %* baik di detail `Sales Invoice` maupun di Executive Dashboard.
  * `sales-invoices.create` — Membuat `Draft` `Sales Invoice`, mengedit `Draft`, dan membatalkan `Draft` (`Cancel Draft` yang melepas kunci klaim DO).
  * `sales-invoices.post` — Memposting (`Draft` → `Unpaid`) `Sales Invoice` menjadi piutang AR resmi.
  * `sales-invoices.void` — Membatalkan (`Unpaid` → `Void`, wajib `void_reason`) `Sales Invoice` yang belum memiliki pembayaran (`paid_amount = 0`) sehingga DO terkait bebas kembali.
* **Customer Payments (3):**
  * `customer-payments.view` — Melihat register penerimaan pembayaran AR (`/sales/customer-payments`) dan riwayat pembayaran pada detail invoice.
  * `customer-payments.create` — Mencatat pembayaran cicilan maupun pelunasan (`AR Receipt`) pada `Sales Invoice` berstatus `Unpaid` atau `Partially Paid`.
  * `customer-payments.void` — Membatalkan pembayaran salah input (`Posted` → `Void`, wajib `void_reason`) dengan rekalkulasi atomik `paid_amount` dan status faktur.

### 2.2 Matriks Hak Akses Default 6 System Roles (Modul 5)
*(Hak akses Modul 1–4 tetap dipertahankan; tabel di bawah adalah tambahan permission Modul 5 pada `RoleAndPermissionSeeder`.)*

| Role | Sales Orders | Delivery Orders | Sales Invoices | Customer Payments |
| :--- | :--- | :--- | :--- | :--- |
| `Super Admin` | Full (`Gate::before`), selalu **All Warehouses** | Full | Full (termasuk `view-margin`) | Full |
| `Operational Manager` | `view`, `create`, `approve-credit`, `cancel`, `close` | `view`, `create`, `post`, `cancel-posted` | `view`, `view-margin` | `view`, `void` |
| `Sales` | `view`, `create`, `cancel`, `close` *(tanpa `approve-credit`)* | `view` | `view` *(tanpa `view-margin`)* | `view` |
| `Warehouse` *(ter-scope)* | `view` *(khusus gudang sendiri & status pasca-confirm)* | `view`, `create`, `post` *(tanpa `cancel-posted`)* | — | — |
| `Finance` | `view`, `approve-credit` | `view` | `view`, `view-margin`, `create`, `post`, `void` | `view`, `create`, `void` |
| `Purchasing` | — | — | — | — |

> **Catatan:** Sama seperti Modul 1–4, seluruh permission untuk 5 *System Roles* non-`Super Admin` tetap dapat disesuaikan oleh *Super Admin* melalui UI `/admin/roles`.

---

## 3. Spesifikasi Skema Data, Service Layer, Protokol Concurrency, Aturan Bisnis & Executive Dashboard

### 3.1 Kontrak Integrasi Modul 3 (`StockLedgerService`, `StockMovementType`, Deep-Link & Penomoran Atomik)
1. **Penambahan 2 Case `App\Enums\StockMovementType`** *(tanpa alter schema DB karena kolom `stock_movements.movement_type` bertipe `string(40)`)*:
   * `delivery_order_out` (`-`):
     * `StockMovementType`: `isInbound() = false`, `recalculatesMovingAverage() = false`, `isCostReversalOutbound() = false`; pada `StockLedgerService::requiresExplicitUnitCost()` bernilai `false`.
     * Dipanggil oleh `DeliveryOrderService::post(...)`. Menggunakan `inventory_stocks.average_cost` saat transaksi berjalan, menegakkan *hard-block* anti-minus (`422`), dan mengembalikan `StockMovement->unit_cost` untuk disimpan sebagai *snapshot* COGS pada `delivery_order_items.unit_cost`.
   * `delivery_order_cancel_in` (`+`):
     * `StockMovementType`: `isInbound() = true`, `recalculatesMovingAverage() = true`, `isCostReversalOutbound() = false`; pada `StockLedgerService::requiresExplicitUnitCost()` bernilai `true`.
     * Dipanggil oleh `DeliveryOrderService::cancelPosted(...)`. Mengikuti pola `transfer_cancel_in`: mengizinkan `unit_cost >= 0.00` (penting agar pembatalan DO dari stok `Opening Stock` bersaldo biaya `0.00` tidak gagal) dan menghitung ulang `average_cost_after` gudang asal menggunakan rumus rata-rata tertimbang (*weighted average*).
2. **Metadata Referensi Ledger:**
   * `reference_type = 'delivery_order'`
   * `reference_id = delivery_orders.id`
   * `reference_number = delivery_orders.delivery_number` (misal `DO-20261228-0001`).
3. **Deep-Link Kartu Stok (`/inventory/stock-movements`):**
   * Baris mutasi dengan `reference_type === 'delivery_order'` merender `reference_number` sebagai tautan klik ke `/sales/delivery-orders/{reference_id}` apabila user memiliki permission `delivery-orders.view`, atau teks badge biasa bila tidak.
4. **Penomoran Dokumen Atomik (`DocumentNumberGenerator` / `document_sequences`):**
   * Menggunakan mekanisme atomik Modul 3 di dalam `DB::transaction`:
     * Sales Order: `SO-YYYYMMDD-XXXX`
     * Delivery Order: `DO-YYYYMMDD-XXXX`
     * Sales Invoice: `INV-YYYYMMDD-XXXX`
     * Customer Payment (AR Receipt): **`RCP-YYYYMMDD-XXXX`** *(dipisahkan dari `PAY` milik Supplier Payment Modul 4)*

### 3.2 Arsitektur 4 Domain Services Sales + `InventoryStockQueryService` + `ExecutiveDashboardService` & *Canonical Lock Order*
Seluruh mutasi status, pengecekan kredit, stok, klaim DO, COGS, dan nilai moneter **wajib** berjalan di dalam *service* transaksional khusus:
1. `App\Services\Sales\CustomerCreditService` — *Caller-locked* & *reusable* untuk evaluasi *credit exposure* dan status kelayakan *auto-confirm* (mendukung `excludeSalesOrderId` agar tidak *double-count* saat konfirmasi/override maupun *read-only preview* pada form/detail SO).
2. `App\Services\Sales\SalesOrderService` — Mengelola siklus hidup SO (`create`, `update`, `cancelDraft`, `confirm`, `approveCreditOverride`, `rejectCredit`, `cancel`, `closeShort`).
3. `App\Services\Sales\DeliveryOrderService` — Mengelola siklus hidup DO dan memanggil `StockLedgerService` di dalam transaksi yang sama.
4. `App\Services\Sales\SalesInvoiceService` — Mengelola `Sales Invoice`, klaim pivot DO, agregasi `total_cogs`, `Customer Payment` (AR Receipt), dan `Void Payment`.
5. `App\Services\Inventory\InventoryStockQueryService` — Ekstraksi query matriks `CROSS JOIN + LEFT JOIN` dari `InventoryStockController` agar dipakai ulang bersama oleh `ExecutiveDashboardService` (menjamin angka valuasi & *Stock Attention* 100% identik tanpa duplikasi SQL).
6. `App\Services\Dashboard\ExecutiveDashboardService` — Menghitung KPI *period* & *live snapshot*, tren 6 bulan, *Top 5 Customers*, *Stock Attention*, dan 7 antrean *Pending Actions* secara *live on-demand* berdasarkan permission user.

**Canonical Lock Order Tunggal Modul 5 (*Anti-Deadlock & Anti-Race-Condition*):**  
Setiap transaksi lintas tabel di Modul 5 wajib mengambil `SELECT ... FOR UPDATE` (`lockForUpdate()`) mengikuti urutan hierarki tunggal berikut:

```text
1. customers          (by id ASC)
2. sales_orders       (by id ASC)
3. sales_order_items  (by id ASC)
4. delivery_orders    (by id ASC)
5. sales_invoices     (by id ASC)
6. inventory_stocks   (by warehouse_id ASC, product_id ASC — via StockLedgerService)
```

Penerapan kunci pada operasi kritis:
* **`SalesOrderService::confirm(so)`:** Lock `customer` → `sales_order` → `sales_order_items (id ASC)` → validasi status `draft` & master aktif → panggil `CustomerCreditService::evaluate($customer, $so->grand_total, $so->id)` → simpan snapshot kredit → transisi ke `confirmed` (jika aman) atau `pending_credit_approval` (beserta `credit_check_triggers`).
* **`SalesOrderService::approveCreditOverride(so)`:** Lock `customer` → `sales_order` → `sales_order_items (id ASC)` → validasi status `pending_credit_approval`, alasan override wajib, & master aktif → hitung ulang `CustomerCreditService::evaluate($customer, $so->grand_total, $so->id)` di bawah lock → simpan snapshot terbaru & catatan override → transisi ke `confirmed`.
* **`SalesOrderService::cancel / closeShort`:** Lock `sales_order` → `sales_order_items (id ASC)` → pastikan tidak ada `delivery_orders` berstatus `draft` menggantung → verifikasi `confirmed` + total `delivered_qty === 0` (`cancel`) atau `partially_delivered` (`closeShort`).
* **`DeliveryOrderService::post(do)`:** Lock `sales_order` → `sales_order_items (id ASC)` → `delivery_order` → validasi status SO/DO & sisa `ordered_qty - delivered_qty` → panggil `StockLedgerService` (`delivery_order_out`, terurut `warehouse_id ASC, product_id ASC`; gagal `422` bila stok tidak cukup) → simpan `delivery_order_items.unit_cost` dari `StockMovement->unit_cost` → update `delivered_qty` & status SO (`partially_delivered` / `delivered`).
* **`DeliveryOrderService::cancelPosted(do)`:** Lock `sales_order` → `sales_order_items (id ASC)` → `delivery_order` → cek 4 syarat pengaman (`do.status === 'posted'`, `so.status !== 'closed'`, tidak ada `sales_invoice_delivery_orders` dengan `is_active_claim = true`, `cancellation_reason` wajib) → panggil `StockLedgerService` (`delivery_order_cancel_in` dengan `unit_cost = delivery_order_items.unit_cost >= 0.00`, terurut `warehouse_id ASC, product_id ASC`) → turunkan `delivered_qty` & hitung ulang status SO (`confirmed` bila total `delivered_qty === 0`, selainnya `partially_delivered`).
* **`SalesInvoiceService::createDraft / updateDraft`:** Lock `sales_order` → `sales_order_items (id ASC)` → seluruh `delivery_orders` terkait (`id ASC`, termasuk DO lama saat edit) → jika `updateDraft`, lock `sales_invoice` → verifikasi setiap DO berstatus `posted`, milik `sales_order_id` yang sama, dan tidak diklaim aktif (`is_active_claim = true`) oleh invoice lain → sinkronkan pivot & agregasi `sales_invoice_items` (termasuk `cogs_total`) → hitung ulang `subtotal`, `tax_amount`, `grand_total`, dan `total_cogs`.
* **`SalesInvoiceService::post / cancelDraft / void`:** Lock `sales_order` → `delivery_orders (id ASC)` yang tertaut → `sales_invoice` → ubah status (`post`: `draft` → `unpaid`; `cancelDraft`: `draft` → `cancelled` + `is_active_claim = false`; `void`: wajib `status === 'unpaid' && paid_amount == 0.00` → `void` + `is_active_claim = false`).
* **`SalesInvoiceService::recordPayment / voidPayment`:** Lock `sales_invoice` → (`voidPayment`: lock `customer_payment`) → validasi status & sisa `grand_total - paid_amount` (`recordPayment`) atau `payment.status === 'posted'` (`voidPayment`) → simpan/void pembayaran → hitung ulang `paid_amount = SUM(amount) WHERE status = 'posted'` dan perbarui status invoice (`unpaid` / `partially_paid` / `paid`).

**Presisi Moneter & Guard Overflow:** Seluruh kolom uang menggunakan `decimal(15,2)` dengan perhitungan `bcmath`, pembulatan *half-up* ke 2 desimal, serta guard anti-overflow `<= 9999999999999.99` (konsisten dengan perbaikan Modul 4).

---

### 3.3 Sales Orders (`/sales/sales-orders`) & Mesin Kontrol Kredit (`CustomerCreditService`)

#### A. Struktur Data `sales_orders` & `sales_order_items`
* **`sales_orders`:**
  * `id` (`bigIncrements` PK)
  * `so_number` (`string(40)`, wajib, unik — `SO-YYYYMMDD-XXXX`)
  * `customer_id` (`foreignId` → `customers.id`, `restrictOnDelete()`)
  * `warehouse_id` (`foreignId` → `warehouses.id`, `restrictOnDelete()`) — gudang pengiriman.
  * `customer_po_number` (`nullable string(100)`) — referensi nomor PO dari pembeli B2B (non-unik, ikut tampil di detail DO & `Sales Invoice`).
  * `order_date` (`date`, wajib)
  * `expected_delivery_date` (`nullable date`, validasi `>= order_date` bila diisi)
  * `payment_terms_days` (`integer`, default `0`, `CHECK (payment_terms_days >= 0)`) — **snapshot** dari `customers.payment_terms_days` saat SO dibuat (disegarkan saat `customer_id` berubah di status `draft`).
  * `tax_rate` (`decimal(5,2)`, default `11.00`, `CHECK (tax_rate >= 0 AND tax_rate <= 100)`) — persen PPN (`0.00–100.00`).
  * `subtotal` (`decimal(15,2)`, default `0.00`, `CHECK (subtotal >= 0)`) — total DPP seluruh baris SO.
  * `tax_amount` (`decimal(15,2)`, default `0.00`, `CHECK (tax_amount >= 0)`) — `round(subtotal * tax_rate / 100, 2)`.
  * `grand_total` (`decimal(15,2)`, default `0.00`, `CHECK (grand_total = subtotal + tax_amount)`)
  * `status` (`string(35)`, enum `App\Enums\SalesOrderStatus`: `draft`, `pending_credit_approval`, `confirmed`, `partially_delivered`, `delivered`, `closed`, `rejected`, `cancelled`)
  * `credit_check_triggers` (`nullable jsonb`) — daftar pemicu eskalasi (misal `["over_credit_limit", "has_overdue_invoices"]` atau `["cod_unpaid_balance"]`).
  * `credit_limit_snapshot` (`nullable decimal(15,2)`) — plafon kredit customer saat `Confirm` atau `Approve Credit Override`.
  * `credit_exposure_snapshot` (`nullable decimal(15,2)`) — `projected_exposure` saat `Confirm` atau `Approve Credit Override`.
  * `notes` (`text`, opsional)
  * `created_by` (`foreignId` → `users.id`, `restrictOnDelete()`)
  * `submitted_by` (`nullable foreignId` → `users.id`, `restrictOnDelete()`), `submitted_at` (`nullable timestamp`)
  * `confirmed_by` (`nullable foreignId` → `users.id`, `restrictOnDelete()`), `confirmed_at` (`nullable timestamp`)
  * `credit_approved_by` (`nullable foreignId` → `users.id`, `restrictOnDelete()`), `credit_approved_at` (`nullable timestamp`), `credit_override_reason` (`nullable text`)
  * `rejected_by` (`nullable foreignId` → `users.id`, `restrictOnDelete()`), `rejected_at` (`nullable timestamp`), `rejection_reason` (`nullable text`)
  * `closed_by` (`nullable foreignId` → `users.id`, `restrictOnDelete()`), `closed_at` (`nullable timestamp`), `close_reason` (`nullable text`)
  * `cancelled_by` (`nullable foreignId` → `users.id`, `restrictOnDelete()`), `cancelled_at` (`nullable timestamp`), `cancellation_reason` (`nullable text`)
  * `timestamps`
  * **Indexes:** composite index `(customer_id, status)`, composite index `(warehouse_id, status)`, index `order_date`.
* **`sales_order_items`:**
  * `id` (`bigIncrements` PK)
  * `sales_order_id` (`foreignId` → `sales_orders.id`, `cascadeOnDelete()` — header SO tidak pernah dihapus; hanya baris item yang disinkronkan saat mengedit `draft`)
  * `product_id` (`foreignId` → `products.id`, `restrictOnDelete()`)
  * `ordered_qty` (`integer`, `CHECK (ordered_qty > 0)`)
  * `delivered_qty` (`integer`, default `0`, `CHECK (delivered_qty >= 0 AND delivered_qty <= ordered_qty)`)
  * `unit_price` (`decimal(15,2)`, `CHECK (unit_price > 0)`) — harga jual bersih satuan sebelum PPN (DPP), default prefill dari `products.selling_price`.
  * `line_total` (`decimal(15,2)`, `CHECK (line_total > 0)`) — `ordered_qty * unit_price`.
  * `notes` (`string(255)`, opsional)
  * `timestamps`
  * **Unique Constraint:** `UNIQUE (sales_order_id, product_id)`.

#### B. Rumus `CustomerCreditService::evaluate(Customer $customer, string $additionalAmount = '0.00', ?int $excludeSalesOrderId = null)`
Dipanggil *caller-locked* (setelah `customers` dikunci `lockForUpdate()` oleh `SalesOrderService` saat mutasi) maupun *read-only* untuk pratinjau kredit pada form/detail SO:

1. **`unpaid_ar`:** `SUM(grand_total - paid_amount)` dari `sales_invoices` milik customer dengan status `unpaid` atau `partially_paid`.
2. **`active_unpaid_invoices_count`:** `COUNT(*)` dari `sales_invoices` milik customer dengan status `unpaid` atau `partially_paid`.
3. **`overdue_invoices_count` & `overdue_ar`:** `COUNT(*)` dan `SUM(grand_total - paid_amount)` dari `sales_invoices` milik customer dengan status `unpaid` / `partially_paid` dan `due_date < CURRENT_DATE`.
4. **`unbilled_active_so`:** Untuk setiap SO milik customer berstatus `confirmed`, `partially_delivered`, atau `delivered` (kecuali `$excludeSalesOrderId`):
   $$\text{unbilled\_active\_so} = \sum \max\big(0,\ \text{so.grand\_total} - \text{total\_posted\_invoices\_for\_so}\big)$$
   di mana `total_posted_invoices_for_so = SUM(grand_total)` dari `sales_invoices` milik SO tersebut berstatus `unpaid`, `partially_paid`, atau `paid`.
5. **`unbilled_closed_so` (*Koreksi Anti-Blind-Spot Close Short*):** Untuk setiap SO milik customer berstatus `closed` (kecuali `$excludeSalesOrderId`), jumlahkan nilai bruto (DPP + PPN sesuai `so.tax_rate`) dari seluruh baris `delivery_order_items` pada `Delivery Order` berstatus `posted` yang **belum** tertaut melalui `sales_invoice_delivery_orders` (`is_active_claim = true`) ke `Sales Invoice` **terposting** (`unpaid`, `partially_paid`, `paid`). *(Catatan: DO yang masih `Unbilled` maupun masih berada di `Draft` invoice tetap masuk exposure; begitu invoice diposting, nilainya langsung berpindah ke `unpaid_ar` tanpa jeda maupun double-counting.)*
6. **Total Exposure:**
   * `current_exposure = unpaid_ar + unbilled_active_so + unbilled_closed_so`
   * `projected_exposure = current_exposure + additionalAmount`
7. **Syarat *Auto-Confirm* vs Eskalasi (`triggers`):**
   * **Customer Kredit (`credit_limit > 0` dan `payment_terms_days > 0`):**
     * Jika `projected_exposure > credit_limit` → tambahkan `'over_credit_limit'`.
     * Jika `overdue_invoices_count > 0` → tambahkan `'has_overdue_invoices'`.
   * **Customer COD (`credit_limit == 0` dan `payment_terms_days == 0`):**
     * Jika `active_unpaid_invoices_count > 0` → tambahkan `'cod_unpaid_balance'`.
   * **Keputusan:** Jika `triggers === []`, SO langsung *auto-confirm* (`confirmed`); jika tidak kosong, SO dieskalasi ke `pending_credit_approval`.

#### C. Aturan Bisnis Tambahan & Visibilitas SO
* **Soft Warning Stok:** Saat Create/Edit/Show SO, backend menyertakan `qty_on_hand` gudang terpilih per item dan menampilkan *warning* visual informasional bila `ordered_qty > qty_on_hand` (non-blocking agar *partial delivery / indent* tetap jalan). *Hard-block* anti-minus ditegakkan saat `Post DO`.
* **Warning Margin Harga Jual:** Bila `unit_price < product.purchase_price`, UI form/detail SO menampilkan *warning* visual ringan tanpa memblokir backend.
* **Status Terminal & Pembatalan:** Status `rejected` bersifat terminal. `Cancel Draft` memakai `sales-orders.create`; `Cancel SO` (`confirmed` dengan `delivered_qty = 0`) memakai `sales-orders.cancel` + alasan wajib; `Close Short` (`partially_delivered`) memakai `sales-orders.close` + alasan wajib; keduanya menolak (`422`) bila masih ada `Draft DO` menggantung.
* **Visibilitas Scoping Gudang:** User *All Warehouses* melihat seluruh SO. User *Specific Warehouses* (`$ids`) hanya melihat `warehouse_id IN ($ids)` — khusus profil staf `Warehouse` (memegang `sales-orders.view` tanpa `sales-orders.create` maupun `sales-orders.approve-credit`), daftar & detail SO dibatasi ke status pasca-confirm (`confirmed`, `partially_delivered`, `delivered`, `closed`). URL di luar cakupan mengembalikan `403 Forbidden`.

#### D. Endpoint Sales Orders
| Endpoint | Permission | Status Asal → Tujuan | Aturan Kunci |
| :--- | :--- | :--- | :--- |
| `GET /sales/sales-orders` | `sales-orders.view` | — | Pagination 15/halaman; filter `search` (`so_number`, `customer_po_number`, nama customer), `status` (termasuk alias **`ready_to_deliver`** = `confirmed` + `partially_delivered` untuk deep-link Dashboard), `customer_id`, `warehouse_id`, `date_from`/`date_to` (`order_date`). |
| `GET /sales/sales-orders/create` & `POST /sales/sales-orders` | `sales-orders.create` | → `draft` | `customer_id`, `warehouse_id`, dan semua `product_id` wajib `is_active = true`; cek `canAccessWarehouse(warehouse_id)`; minimal 1 item, tanpa duplikat SKU; snapshot `payment_terms_days`; hitung server-side `subtotal`, `tax_amount`, `grand_total`. |
| `GET /sales/sales-orders/{salesOrder}` | `sales-orders.view` | — | Header, `customer_po_number`, panel ringkasan kredit (*read-only preview* via `CustomerCreditService` termasuk pemicu/snapshot), progress kirim, daftar DO & `Sales Invoice` terkait, timeline aktor, dan tombol aksi sesuai izin. |
| `GET /sales/sales-orders/{salesOrder}/edit` & `PUT /sales/sales-orders/{salesOrder}` | `sales-orders.create` | `draft` → `draft` | Hanya saat `draft`; cek `canAccessWarehouse`; refresh `payment_terms_days` bila `customer_id` berubah. |
| `POST /sales/sales-orders/{salesOrder}/confirm` | `sales-orders.create` | `draft` → `confirmed` / `pending_credit_approval` | Lock `customer` → `so` → `items`; re-validasi master aktif; evaluasi `CustomerCreditService`; auto-confirm bila aman atau eskalasi dengan `credit_check_triggers` & snapshot. |
| `POST /sales/sales-orders/{salesOrder}/cancel-draft` | `sales-orders.create` | `draft` → `cancelled` | `cancellation_reason` opsional. |
| `POST /sales/sales-orders/{salesOrder}/approve-credit` | `sales-orders.approve-credit` | `pending_credit_approval` → `confirmed` | Lock `customer` → `so` → `items`; wajib `credit_override_reason` (`required\|string\|max:500`); hitung ulang exposure terkini & simpan snapshot; re-validasi master aktif. |
| `POST /sales/sales-orders/{salesOrder}/reject-credit` | `sales-orders.approve-credit` | `pending_credit_approval` → `rejected` | Wajib `rejection_reason` (`required\|string\|max:500`). |
| `POST /sales/sales-orders/{salesOrder}/cancel` | `sales-orders.cancel` | `confirmed` → `cancelled` | Wajib `delivered_qty = 0`, tidak ada DO `draft`, dan `cancellation_reason` wajib. |
| `POST /sales/sales-orders/{salesOrder}/close` | `sales-orders.close` | `partially_delivered` → `closed` | Wajib tidak ada DO `draft` dan `close_reason` wajib. |

---

### 3.4 Delivery Orders (`/sales/delivery-orders`)

#### A. Struktur Data `delivery_orders` & `delivery_order_items`
* **`delivery_orders`:**
  * `id` (`bigIncrements` PK)
  * `delivery_number` (`string(40)`, wajib, unik — `DO-YYYYMMDD-XXXX`)
  * `sales_order_id` (`foreignId` → `sales_orders.id`, `restrictOnDelete()`)
  * `warehouse_id` (`foreignId` → `warehouses.id`, `restrictOnDelete()`) — snapshot dari `sales_orders.warehouse_id`.
  * `delivery_date` (`date`, wajib)
  * `recipient_name` (`nullable string(150)`)
  * `shipping_address` (`nullable text`) — default prefill dari `customers.address`.
  * `vehicle_number` (`nullable string(50)`)
  * `status` (`string(30)`, enum `App\Enums\DeliveryOrderStatus`: `draft`, `posted`, `cancelled`)
  * `notes` (`text`, opsional)
  * `created_by` (`foreignId` → `users.id`, `restrictOnDelete()`)
  * `posted_by` (`nullable foreignId` → `users.id`, `restrictOnDelete()`), `posted_at` (`nullable timestamp`)
  * `cancelled_by` (`nullable foreignId` → `users.id`, `restrictOnDelete()`), `cancelled_at` (`nullable timestamp`), `cancellation_reason` (`nullable text`)
  * `timestamps`
  * **Indexes:** composite index `(sales_order_id, status)`, composite index `(warehouse_id, delivery_date)`.
* **`delivery_order_items`:**
  * `id` (`bigIncrements` PK)
  * `delivery_order_id` (`foreignId` → `delivery_orders.id`, `cascadeOnDelete()`)
  * `sales_order_item_id` (`foreignId` → `sales_order_items.id`, `restrictOnDelete()`)
  * `product_id` (`foreignId` → `products.id`, `restrictOnDelete()`)
  * `quantity` (`integer`, `CHECK (quantity > 0)`)
  * `unit_cost` (`nullable decimal(15,2)`, `CHECK (unit_cost IS NULL OR unit_cost >= 0)`) — *snapshot* COGS per unit dari `inventory_stocks.average_cost` saat `Post DO`; mengizinkan `0.00` untuk stok `Opening Stock` tanpa harga awal.
  * `notes` (`string(255)`, opsional)
  * `timestamps`
  * **Unique Constraint:** `UNIQUE (delivery_order_id, sales_order_item_id)`.

#### B. Endpoint & Aturan Bisnis Delivery Orders
Seluruh endpoint memvalidasi `$user->canAccessWarehouse($warehouseId)` (`403 Forbidden` jika di luar cakupan gudang user):

| Endpoint | Permission | Status Asal → Tujuan | Aturan Kunci |
| :--- | :--- | :--- | :--- |
| `GET /sales/delivery-orders` | `delivery-orders.view` | — | Pagination 15/halaman; filter `search` (`delivery_number`, `so_number`, `customer_po_number`, `recipient_name`), `status`, `warehouse_id`, `billing_status` (`all` \| `unbilled` \| `billed`), `date_from`/`date_to` (`delivery_date`). |
| `GET /sales/delivery-orders/create` & `POST /sales/delivery-orders` | `delivery-orders.create` | → `draft` | Mendukung prefill `?sales_order_id=...`. SO wajib `confirmed` atau `partially_delivered` dan dalam cakupan gudang user. Minimal 1 baris `quantity >= 1` dan `<= (ordered_qty - delivered_qty)`. |
| `GET /sales/delivery-orders/{deliveryOrder}` | `delivery-orders.view` | — | Menampilkan header, `customer_po_number` dari SO, info pengiriman, status tagihan (*Unbilled* vs tautan ke `Sales Invoice` pengklaim aktif), rincian SKU (`unit_cost` hanya ditampilkan bagi pemegang `sales-invoices.view-margin`), timeline aktor, dan tombol aksi sesuai izin. |
| `GET /sales/delivery-orders/{deliveryOrder}/edit` & `PUT /sales/delivery-orders/{deliveryOrder}` | `delivery-orders.create` | `draft` → `draft` | Hanya saat `draft` dan SO masih `confirmed`/`partially_delivered`. Validasi ulang *anti-over-deliver*. |
| `POST /sales/delivery-orders/{deliveryOrder}/cancel` | `delivery-orders.create` | `draft` → `cancelled` | Khusus pembatalan `draft` (0 mutasi stok & 0 perubahan `delivered_qty`). `cancellation_reason` opsional. |
| `POST /sales/delivery-orders/{deliveryOrder}/post` | `delivery-orders.post` | `draft` → `posted` | **Canonical Lock Order** (`SO → SO items → DO → inventory_stocks`). Cek SO masih `confirmed`/`partially_delivered` dan tiap baris `quantity <= ordered_qty - delivered_qty`. Memanggil `StockLedgerService` (`delivery_order_out`, hard-block anti-minus `422`), menyimpan `unit_cost = movement.unit_cost` ke `delivery_order_items`, menaikkan `delivered_qty`, dan memutakhirkan status SO (`partially_delivered` / `delivered`). Tetap diizinkan walau master customer/product sempat dinonaktifkan pasca-confirm agar pengiriman fisik tidak tertahan. |
| `POST /sales/delivery-orders/{deliveryOrder}/cancel-posted` | `delivery-orders.cancel-posted` | `posted` → `cancelled` | **Khusus level Manager.** **Canonical Lock Order**. Wajib 4 syarat ketat: (1) `do.status === 'posted'`, (2) `so.status !== 'closed'`, (3) tidak ada baris `sales_invoice_delivery_orders` dengan `is_active_claim = true`, (4) `cancellation_reason` wajib (`required\|string\|max:500`). Memanggil `StockLedgerService` (`delivery_order_cancel_in` dengan `unit_cost = delivery_order_items.unit_cost >= 0.00` & *weighted average*), menurunkan `delivered_qty`, dan mengembalikan status SO ke `confirmed` (jika total `delivered_qty === 0`) atau `partially_delivered`. |

---

### 3.5 Sales Invoices & *Strict Delivery-Linked Invoicing* (`/sales/sales-invoices`)

#### A. Struktur Data `sales_invoices`, Pivot `sales_invoice_delivery_orders`, & `sales_invoice_items`
* **`sales_invoices`:**
  * `id` (`bigIncrements` PK)
  * `invoice_number` (`string(40)`, wajib, unik — **`INV-YYYYMMDD-XXXX`**, internal tanpa nomor faktur eksternal)
  * `sales_order_id` (`foreignId` → `sales_orders.id`, `restrictOnDelete()`)
  * `customer_id` (`foreignId` → `customers.id`, `restrictOnDelete()`) — snapshot dari `sales_orders.customer_id`.
  * `invoice_date` (`date`, wajib)
  * `due_date` (`date`, wajib, PostgreSQL `CHECK (due_date >= invoice_date)`) — jika `so.payment_terms_days === 0` (**COD**), dikunci ketat **`due_date === invoice_date`** (tidak boleh dimundurkan saat `Draft`); untuk customer Kredit, default `invoice_date + so.payment_terms_days` dan boleh disesuaikan Finance saat `Draft` selama `due_date >= invoice_date`.
  * `tax_rate` (`decimal(5,2)`, `CHECK (tax_rate >= 0 AND tax_rate <= 100)`) — snapshot dari `sales_orders.tax_rate`.
  * `subtotal` (`decimal(15,2)`, `CHECK (subtotal >= 0)`) — Net Sales (DPP) dari item DO tertaut × `so_item.unit_price`.
  * `tax_amount` (`decimal(15,2)`, `CHECK (tax_amount >= 0)`) — `round(subtotal * tax_rate / 100, 2)`.
  * `grand_total` (`decimal(15,2)`, `CHECK (grand_total = subtotal + tax_amount)`)
  * `total_cogs` (`decimal(15,2)`, default `0.00`, `CHECK (total_cogs >= 0)`) — agregat `SUM(sales_invoice_items.cogs_total)`.
  * `paid_amount` (`decimal(15,2)`, default `0.00`, `CHECK (paid_amount >= 0 AND paid_amount <= grand_total)`)
  * `status` (`string(30)`, enum `App\Enums\SalesInvoiceStatus`: `draft`, `unpaid`, `partially_paid`, `paid`, `cancelled`, `void`) — *status `Overdue` dihitung dinamis*.
  * `notes` (`text`, opsional)
  * `created_by` (`foreignId` → `users.id`, `restrictOnDelete()`)
  * `posted_by` (`nullable foreignId` → `users.id`, `restrictOnDelete()`), `posted_at` (`nullable timestamp`)
  * `cancelled_by` (`nullable foreignId` → `users.id`, `restrictOnDelete()`), `cancelled_at` (`nullable timestamp`), `cancellation_reason` (`nullable text`)
  * `voided_by` (`nullable foreignId` → `users.id`, `restrictOnDelete()`), `voided_at` (`nullable timestamp`), `void_reason` (`nullable text`)
  * `timestamps`
  * **Indexes:** composite index `(status, invoice_date)`, composite index `(status, due_date)`, composite index `(customer_id, status)`, index `sales_order_id`.
* **`sales_invoice_delivery_orders` (Pivot Klaim DO *Anti-Double-Billing* + Audit Histori Utuh):**
  * `id` (`bigIncrements` PK)
  * `sales_invoice_id` (`foreignId` → `sales_invoices.id`, `cascadeOnDelete()`)
  * `delivery_order_id` (`foreignId` → `delivery_orders.id`, `restrictOnDelete()`)
  * `is_active_claim` (`boolean`, default `true`)
  * `timestamps`
  * **Unique Constraint 1:** `UNIQUE (sales_invoice_id, delivery_order_id)`.
  * **Unique Constraint 2 (PostgreSQL Partial Unique Index):**  
    `CREATE UNIQUE INDEX sales_invoice_delivery_orders_active_do_unique ON sales_invoice_delivery_orders (delivery_order_id) WHERE is_active_claim = true;`
  * `Cancel Draft` / `Void Unpaid` **wajib** mengubah `is_active_claim = false` tanpa menghapus baris pivot agar DO bebas ditagihkan ulang sementara bukti historis tetap utuh selamanya.
* **`sales_invoice_items` (Agregasi 1 Baris per SKU / SO Item + COGS):**
  * `id` (`bigIncrements` PK)
  * `sales_invoice_id` (`foreignId` → `sales_invoices.id`, `cascadeOnDelete()`)
  * `sales_order_item_id` (`foreignId` → `sales_order_items.id`, `restrictOnDelete()`)
  * `product_id` (`foreignId` → `products.id`, `restrictOnDelete()`)
  * `quantity` (`integer`, `CHECK (quantity > 0)`) — `SUM(delivery_order_items.quantity)` dari seluruh DO tertaut untuk `sales_order_item_id` terkait.
  * `unit_price` (`decimal(15,2)`, `CHECK (unit_price > 0)`) — dikunci mengikuti `sales_order_items.unit_price` (DPP).
  * `line_total` (`decimal(15,2)`, `CHECK (line_total > 0)`) — `quantity * unit_price`.
  * `cogs_total` (`decimal(15,2)`, default `0.00`, `CHECK (cogs_total >= 0)`) — `SUM(delivery_order_items.quantity * delivery_order_items.unit_cost)` dari DO tertaut.
  * `timestamps`
  * **Unique Constraint:** `UNIQUE (sales_invoice_id, sales_order_item_id)`.

#### B. Cakupan Akses (*Company-Wide AR*), Isolasi Margin (`sales-invoices.view-margin`) & UI Index
* **Akses *Company-Wide*:** Seluruh endpoint `sales-invoices.*` (termasuk 3 KPI AR) bersifat *company-wide*, murni berbasis RBAC permission (tidak difilter `accessibleWarehouseIds()`).
* **Isolasi Payload JSON Inertia:** Bila user **tidak** memiliki `sales-invoices.view-margin`, controller **wajib** mengirim `null` pada `total_cogs`, `gross_profit`, `gross_margin_percent`, serta `cogs_total` per item (bukan hanya disembunyikan lewat `v-if` di Vue).
* **`balance_due` & `is_overdue` dinamis:** `balance_due = grand_total - paid_amount`; `is_overdue = in_array(status, ['unpaid', 'partially_paid']) && due_date < CURRENT_DATE`.
* **3 Kartu KPI AR di `/sales/sales-invoices`** (mengikuti filter `customer_id` bila dipilih, dari seluruh invoice `unpaid` & `partially_paid`):
  1. **Outstanding AR (IDR):** `SUM(grand_total - paid_amount)`
  2. **Overdue AR (IDR):** `SUM(grand_total - paid_amount) WHERE due_date < CURRENT_DATE`
  3. **Overdue Invoices Count:** `COUNT(*) WHERE due_date < CURRENT_DATE`
* **Filter:** `search` (`invoice_number`, `so_number`, `customer_po_number`, nama customer), `customer_id`, `status` (`all` | `draft` | `unpaid` | `partially_paid` | `overdue` [dinamis] | `paid` | `cancelled` | `void`), `date_from`/`date_to` (`invoice_date`). Pagination 15 baris/halaman.

#### C. Endpoint Sales Invoices
| Endpoint | Permission | Status Asal → Tujuan | Aturan Kunci |
| :--- | :--- | :--- | :--- |
| `GET /sales/sales-invoices` | `sales-invoices.view` | — | Daftar terpaginasi + 3 KPI AR + filter `overdue` dinamis. |
| `GET /sales/sales-invoices/create` & `POST /sales/sales-invoices` | `sales-invoices.create` | → `draft` | Mendukung prefill `?sales_order_id=...`. Wajib ≥1 DO `posted` belum diklaim aktif dari SO yang sama (termasuk SO `closed`). Jika `so.payment_terms_days === 0` (COD), `due_date` dipaksa `=== invoice_date` (ditolak `422` bila client mengirim tanggal berbeda). Server membangun agregasi item, `cogs_total`, `total_cogs`, `subtotal`, `tax_amount`, `grand_total`. |
| `GET /sales/sales-invoices/{salesInvoice}` | `sales-invoices.view` | — | Header, `customer_po_number`, badge `Overdue` dinamis, ringkasan finansial & margin (*null* jika tanpa `sales-invoices.view-margin`), tabel item agregasi, tabel *Linked Delivery Orders*, panel *Payment History*, modal *Record Payment*, serta tombol aksi sesuai izin. |
| `GET /sales/sales-invoices/{salesInvoice}/edit` & `PUT /sales/sales-invoices/{salesInvoice}` | `sales-invoices.create` | `draft` → `draft` | Hanya saat `draft`. Sync pivot DO di bawah **Canonical Lock Order**; tetap kunci `due_date === invoice_date` untuk COD. |
| `POST /sales/sales-invoices/{salesInvoice}/cancel` | `sales-invoices.create` | `draft` → `cancelled` | Set `is_active_claim = false` pada pivot (baris pivot tetap disimpan). `cancellation_reason` opsional. |
| `POST /sales/sales-invoices/{salesInvoice}/post` | `sales-invoices.post` | `draft` → `unpaid` | Lock SO → DO → Invoice; verifikasi seluruh DO tertaut masih `posted` & `is_active_claim = true`; ubah status ke `unpaid`. |
| `POST /sales/sales-invoices/{salesInvoice}/void` | `sales-invoices.void` | `unpaid` → `void` | Wajib `status === 'unpaid'` dan `paid_amount == 0.00` (tolak `422` bila masih ada pembayaran aktif). Wajib `void_reason` (`required\|string\|max:500`). Set `is_active_claim = false` pada pivot. |

---

### 3.6 Customer Payments / AR Receipts (`/sales/customer-payments`)

#### A. Struktur Data `customer_payments`
| Kolom | Tipe & Batasan | Keterangan |
| :--- | :--- | :--- |
| `id` | `bigIncrements` PK | Primary key. |
| `payment_number` | `string(40)`, wajib, unik | Auto-generated **`RCP-YYYYMMDD-XXXX`**. |
| `sales_invoice_id` | `foreignId` → `sales_invoices.id`, `restrictOnDelete()` | Faktur penjualan yang dibayar. |
| `payment_date` | `date`, wajib | Tanggal penerimaan pembayaran. |
| `amount` | `decimal(15,2)`, `CHECK (amount > 0)` | Nominal pembayaran (IDR). |
| `payment_method` | `string(30)`, wajib | Reuse enum `App\Enums\PaymentMethod`: `bank_transfer`, `cash`, `giro`, `cheque`. |
| `reference_number` | `nullable string(100)` | Nomor referensi transfer / giro / cek. |
| `notes` | `nullable text` | Catatan pembayaran. |
| `status` | `string(20)`, default `'posted'` | Enum `App\Enums\CustomerPaymentStatus`: `posted`, `void`. |
| `created_by` | `foreignId` → `users.id`, `restrictOnDelete()` | User pencatat pembayaran. |
| `voided_by` | `nullable foreignId` → `users.id`, `restrictOnDelete()` | User pembatal pembayaran. |
| `voided_at` | `nullable timestamp` | Waktu pembatalan. |
| `void_reason` | `nullable text` | Alasan pembatalan (wajib saat `Void`). |
| `created_at`, `updated_at` | `timestamps` | Tanpa `deleted_at`. |

* **Indexes:** composite index `(sales_invoice_id, status)`, index `payment_date`.
* **No Edit / No Delete:** Tidak ada endpoint `PUT`/`PATCH`/`DELETE`; koreksi salah input wajib melalui **`Void Payment`**.

#### B. Cakupan Akses (*Company-Wide AR*) & Endpoint
| Endpoint | Permission | Aturan Bisnis & Penguncian Atomik |
| :--- | :--- | :--- |
| `GET /sales/customer-payments` | `customer-payments.view` | Register pembayaran AR lintas faktur, pagination 15/halaman; filter `search` (`payment_number`, `invoice_number`, `reference_number`, nama customer), `customer_id`, `payment_method`, `status` (`all`/`posted`/`void`), `date_from`/`date_to` (`payment_date`). |
| `POST /sales/sales-invoices/{salesInvoice}/payments` | `customer-payments.create` | `DB::transaction` + `lockForUpdate()` pada `sales_invoices`. Menolak (`422`) bila invoice bukan `unpaid`/`partially_paid` atau `amount > (grand_total - paid_amount)`. Membuat baris `posted`, hitung ulang `paid_amount`, perbarui status (`paid` atau `partially_paid`). |
| `POST /sales/customer-payments/{customerPayment}/void` | `customer-payments.void` | `DB::transaction` + `lockForUpdate()` pada `sales_invoices` **terlebih dahulu**, lalu `customer_payments`. Wajib `status === 'posted'` dan `void_reason` (`required\|string\|max:500`). Ubah status pembayaran ke `void`, hitung ulang `paid_amount` invoice dari baris `posted` tersisa, mundurkan status ke `partially_paid` atau `unpaid`. |

---

### 3.7 Executive Dashboard (`/dashboard` — `DashboardController` & `ExecutiveDashboardService`)
* **Route & Middleware:** `GET /dashboard` (`auth`, tanpa permission wajib agar seluruh role tetap mendarat di `/dashboard` tanpa `403`).
* **Filter Periode (`?period=...`, default `this_month`):**
  * `this_month`: tanggal 1 bulan berjalan s/d hari ini.
  * `last_30_days`: 29 hari ke belakang s/d hari ini (total 30 hari inklusif).
  * `this_quarter`: hari pertama kuartal berjalan s/d hari ini.
  * `ytd`: 1 Januari tahun berjalan s/d hari ini.
* **Period Metrics vs Live Snapshot (*As of today*):**
  * **Period Metrics** (mengikuti filter `period`, eksklusif dari `Sales Invoice` terposting `unpaid`/`partially_paid`/`paid` berdasarkan `invoice_date`): `Net Sales (DPP = SUM(subtotal))`, `COGS (SUM(total_cogs))`, `Gross Profit (Net Sales - COGS)`, `Gross Margin %`, dan `Top 5 Customers`.
  * **Live Snapshot (*As of today*, berlabel kecil *"As of today"* di UI):** `Outstanding AR`, `Overdue AR`, `Overdue AR Count`, `Outstanding AP`, `Overdue AP`, `Overdue AP Count`, `Inventory Valuation`, `Low Stock Count`, `Out of Stock Count`, `Stock Attention`, dan seluruh 7 antrean `Pending Actions`.
* **Kontrak Isolasi Payload Inertia (`null` bila tidak berizin — query *tidak* dijalankan):**
  * `sales_kpis` (`sales-invoices.view`):
    * `net_sales_dpp`, `invoice_count`, `outstanding_ar`, `overdue_ar`, `overdue_count`.
    * Sub-objek `margin` (hanya bila user **juga** memiliki `sales-invoices.view-margin`, selainnya `null`): `total_cogs`, `gross_profit`, `gross_margin_percent` (`null` bila `net_sales_dpp == 0`).
  * `procurement_kpis` (`supplier-invoices.view`): `outstanding_ap`, `overdue_ap`, `overdue_count`.
  * `inventory_kpis` (`inventory-stocks.view`, memakai `InventoryStockQueryService`, ter-scope `accessibleWarehouseIds()`): `total_valuation`, `low_stock_count`, `out_of_stock_count`.
  * `monthly_trend` (jendela tetap **6 bulan terakhir** termasuk bulan berjalan; `null` bila user tidak memiliki `sales-invoices.view` **maupun** `supplier-invoices.view`): array 6 objek `{ month_key, label, sales_dpp: string|null, purchases_dpp: string|null, gross_profit: string|null }` — tiap seri bernilai `null` bila izin bacanya tidak dimiliki (`sales_dpp`: `sales-invoices.view`; `purchases_dpp`: `supplier-invoices.view`; `gross_profit`: `sales-invoices.view` + `sales-invoices.view-margin`). Seluruh seri eksklusif dari invoice terposting (`unpaid`/`partially_paid`/`paid`) berdasarkan `invoice_date`.
  * `top_customers` (`sales-invoices.view`): maksimal 5 customer berdasarkan `SUM(subtotal)` DPP pada periode terpilih (`customer_id`, `customer_name`, `invoice_count`, `net_sales_dpp`).
  * `stock_attention` (`inventory-stocks.view`, memakai `InventoryStockQueryService`, ter-scope `accessibleWarehouseIds()`): maksimal 8 baris diurutkan `out_of_stock` terlebih dahulu lalu `low_stock`, dengan tautan ke `/inventory/stocks?stock_status=attention`.
  * `pending_actions` (hanya item yang permission-nya dimiliki user yang dihitung & dikirim; ter-scope gudang bila relevan):
    1. `SO Pending Credit Approval` (`sales-orders.approve-credit`) → `/sales/sales-orders?status=pending_credit_approval`
    2. `Confirmed SOs Ready to Deliver` (`delivery-orders.create`, ter-scope `accessibleWarehouseIds()`) → `/sales/sales-orders?status=ready_to_deliver`
    3. `Unbilled Posted DOs` (`sales-invoices.create`) → `/sales/delivery-orders?status=posted&billing_status=unbilled`
    4. `PO Pending Approval` (`purchase-orders.approve`) → `/procurement/purchase-orders?status=pending_approval`
    5. `Unbilled Posted GRs` (`supplier-invoices.create`) → `/procurement/goods-receipts?status=posted&billing_status=unbilled`
    6. `Stock Opname Pending` (`stock-opnames.approve`, ter-scope `accessibleWarehouseIds()`) → `/inventory/stock-opnames?status=pending_approval`
    7. `Transfers In-Transit` (`stock-transfers.view`, ter-scope `accessibleWarehouseIds()` sebagai pengirim atau penerima) → `/inventory/transfers?status=shipped`
  * `welcome_shortcuts`: selalu dikirim sebagai fallback kartu sambutan & tautan cepat (berisi daftar menu `*.view` yang dimiliki user) apabila user adalah *Custom Role* yang tidak memiliki satu pun blok KPI di atas.
* **Spesifikasi Grafik SVG `SalesPurchaseTrendChart.vue`:**
  * Zero dependency npm baru (SVG + Tailwind CSS v3 murni).
  * ***Zero-scale guard*:** Bila semua nilai `0`, sumbu Y memakai skala default aman (misal `0` s/d `1`) dan merender state *"No posted invoice activity in the last 6 months"* tanpa pembagian nol / `NaN`.
  * **Penanganan Gross Profit negatif:** Menentukan rentang dinamis `[minValue, maxValue]` dengan garis baseline `0` yang jelas sehingga bar/polyline `gross_profit < 0` tergambar di bawah garis `0` secara rapi.
  * **Dark/light mode & tooltip hover:** Memakai token warna Tailwind CSS v3 yang responsif dark mode serta tooltip interaktif menampilkan nominal IDR penuh saat hover/fokus.

---

### 3.8 Integrasi Sidebar, Audit Log Forensik & Portfolio Demo Seeder (`SalesSeeder`)
1. **Domain Route (`routes/sales.php`):** Didaftarkan di `bootstrap/app.php` dengan middleware `['web', 'auth']`, prefix `'sales'`, dan name prefix `'sales.'`, sejajar dengan `routes/admin.php`, `routes/master.php`, `routes/inventory.php`, dan `routes/procurement.php`.
2. **Sidebar (`AppSidebar.vue`):** Menambahkan seksi navigasi **Sales** (urutan: *Platform* → *Inventory* → *Procurement* → *Sales* → *Master Data* → *Administration*, disembunyikan otomatis bila user tidak memiliki satu pun permission `*.view` Sales) berisi 4 menu sesuai permission:
   * `Sales Orders` (`sales-orders.view`)
   * `Delivery Orders` (`delivery-orders.view`)
   * `Sales Invoices` (`sales-invoices.view`)
   * `Customer Payments` (`customer-payments.view`)
3. **Audit Log Forensik (`AuditLogger` & `AuditLogController`):**
   * `AuditLogController::CATEGORIES` diperluas dari 16 menjadi **20 kategori** dengan menambahkan: `'SalesOrder'`, `'DeliveryOrder'`, `'SalesInvoice'`, dan `'CustomerPayment'`.
   * Peristiwa yang dicatat via `AuditLogger::record(...)` (otomatis menyimpan `ip_address` & `user_agent`):
     * `SalesOrder`: `created`, `updated`, `cancelled_draft`, `confirmed`, `pending_credit_approval`, `credit_approved`, `credit_rejected`, `cancelled`, `closed` (beserta `so_number`, `customer`, `warehouse`, `grand_total`, `credit_check_triggers`, `credit_limit_snapshot`, `credit_exposure_snapshot`, serta alasan bila ada).
     * `DeliveryOrder`: `created`, `updated`, `cancelled_draft`, `posted`, `cancelled_posted` (beserta `delivery_number`, `so_number`, `warehouse`, `items_count`, `cancellation_reason`).
     * `SalesInvoice`: `created`, `updated`, `cancelled_draft`, `posted`, `voided` (beserta `invoice_number`, `so_number`, `linked_do_numbers`, `grand_total`, `total_cogs`, `void_reason`).
     * `CustomerPayment`: `created`, `voided` (beserta `payment_number`, `invoice_number`, `amount`, `payment_method`, `void_reason`).
4. **Portfolio Demo Seeder (`SalesSeeder` dipanggil dari `DatabaseSeeder` setelah `ProcurementSeeder`):**
   Seluruh transaksi dijalankan secara idempoten melalui domain services (`SalesOrderService`, `DeliveryOrderService` → `StockLedgerService`, dan `SalesInvoiceService`) sehingga saldo stok, Kartu Stok, COGS, exposure kredit, dan grafik tren 6 bulan langsung sinkron dan berisi:
   * **SO-1 (`Delivered` + `Paid` Invoice, *T-2 bulan*):** `CUST-001` (`WH-JKT-01`, `payment_terms_days = 60`, PPN `11%`) → 1 DO `Posted` penuh → 1 `Sales Invoice` terposting dengan `invoice_date` 2 bulan lalu → 1 `Customer Payment` pelunasan penuh (`RCP-...`).
   * **SO-2 (`Partially Delivered` + 2 DO `Posted`, *T-1 bulan*):** `CUST-002` (`WH-JKT-01`, `payment_terms_days = 30`, PPN `11%`):
     * DO-1 `Posted` ditagihkan ke `Sales Invoice` berstatus `Partially Paid` + **`Overdue`** (bayar 50%, `invoice_date` > 35 hari lalu, `due_date < hari ini`) → mengisi tren T-1 bulan, KPI *Overdue AR*, dan memicu kontrol `has_overdue_invoices`.
     * DO-2 `Posted` dibiarkan **`Unbilled`** → mengisi antrean *Unbilled Posted DOs* dan siap diuji `Create Sales Invoice` atau `Cancel Posted DO` oleh Manager.
   * **SO-3 (`Delivered` + `Unpaid` Invoice, *bulan berjalan*):** `CUST-003` (`WH-SBY-01`, `payment_terms_days = 14`, PPN `11%`) → 1 DO `Posted` penuh → 1 `Sales Invoice` terposting bulan berjalan berstatus `Unpaid` (siap diuji `Record Payment` atau `Void Invoice`).
   * **SO-4 (`Pending Credit Approval`):** `CUST-002` (`WH-JKT-01`) — eskalasi otomatis karena memiliki tagihan `Overdue` pada SO-2 (siap diuji `Approve Credit Override` atau `Reject Credit` oleh `Operational Manager` / `Finance`).
   * **SO-5 (`Confirmed`, Customer COD `CUST-004`):** `WH-JKT-01`, `payment_terms_days = 0`, `credit_limit = 0` → mengisi antrean *Confirmed SOs Ready to Deliver* dan siap diuji `Create Delivery Order` oleh staf `Warehouse` Jakarta.
   * **SO-6 (`Closed Short` + `Posted DO` belum ditagihkan):** `CUST-001` (`WH-JKT-01`) → 1 DO `Posted` parsial, sisa ditutup via `Close Short`, dan DO tersebut dibiarkan `Unbilled` untuk mendemonstrasikan *anti-blind-spot* `credit_exposure` sekaligus bahwa `Posted DO` milik SO `closed` tetap dapat dibuatkan `Sales Invoice`.
   * **SO-7 (`Draft`):** Dibuat oleh `sales@titanium-erp.test` → siap diuji edit, `Confirm`, atau `Cancel Draft`.

---

## 4. Batasan Teknis (*Constraints*) & Pendekatan Arsitektur

### 4.1 Constraints
* **Tech Stack:** PHP 8.2+, Laravel 12, PostgreSQL, Inertia.js v2 (`@inertiajs/vue3`), Vue 3 `<script setup lang="ts">`, TypeScript, Tailwind CSS v3 + Radix-Vue (`resources/js/components/ui/*`), Lucide icons, Ziggy `route()`, dan PHPUnit 11.5 (`RefreshDatabase`).
* **Bahasa UI & Kode:** Seluruh teks UI, label status, pesan validasi, nama route, kode, dan test menggunakan **Bahasa Inggris bisnis yang konsisten**.
* **Keamanan Backend:** Seluruh route `/sales/*` diproteksi middleware `auth` + `permission:<resource>.<action>` serta pengecekan `canAccessWarehouse()` pada SO dan DO; `/dashboard` hanya menjalankan query sesuai izin user dan mengirim `null` untuk blok yang tidak diizinkan.
* **Kompatibilitas & Performa PostgreSQL:** Pencarian case-insensitive memakai `LOWER(...) LIKE ?`, filter tanggal divalidasi ketat `date_format:Y-m-d`, anti-double-billing ditegakkan dengan *partial unique index* PostgreSQL, `lockForUpdate()` menjaga atomisitas concurrency, index komposit `(status, invoice_date)`, `(status, due_date)`, `(customer_id, status)` pada `sales_invoices` serta `(customer_id, status)` dan `(warehouse_id, status)` pada `sales_orders` mendukung query *live* Executive Dashboard, dan seluruh angka uang memakai `decimal(15,2)`.

### 4.2 Approaches Considered (Pilihan Pendekatan yang Dipertimbangkan)

1. **Pendekatan 1: Domain `/sales/*` Simetris 4-Service (`CustomerCreditService` Terpisah) + `ExecutiveDashboardService` Live On-Demand (Single Inertia Response) *(Dipilih)***
   * **Gambaran:** Memecah logika O2C ke `CustomerCreditService`, `SalesOrderService`, `DeliveryOrderService`, dan `SalesInvoiceService` dengan *Canonical Lock Order* tunggal. Query matriks stok diekstrak ke `InventoryStockQueryService` untuk dipakai bersama `/inventory/stocks` dan `ExecutiveDashboardService` (*live on-demand* dalam 1 response Inertia). Grafik 6 bulan dirender dengan SVG + Tailwind ringan tanpa dependency npm baru.
   * **Trade-off & Alasan Dipilih:** Menambah 1 service khusus (`CustomerCreditService`) dibanding Modul 4, dan `/dashboard` menjalankan beberapa query agregasi terindeks tiap kali dibuka. Namun 100% bebas *stale cache/drift* terhadap transaksi *live*, kalkulasi *credit exposure* (termasuk edge case SO `closed`) mudah diuji terisolasi, dan pola UX/codebase 100% konsisten dengan Modul 1–4.

2. **Pendekatan 2: 3 Service Simetris Modul 4 (Logika Kredit di `SalesOrderService`) + Tabel Ringkasan / Cache Dashboard *(Tidak Dipilih)***
   * **Trade-off:** Lebih cepat di skala jutaan baris, tetapi mengharuskan penambahan *hook* invalidasi lintas Modul 3, 4, dan 5 (rawan selisih angka saat *void*, *cancel posted*, atau seeder) dan terlalu kompleks untuk Single-Company Internal ERP.

3. **Pendekatan 3: Tanpa Halaman Register `Customer Payments` + Dashboard Multi-Endpoint API Asinkron (`fetch` per Widget) *(Tidak Dipilih)***
   * **Trade-off:** Mengurangi 1 halaman Vue, tetapi mematahkan simetri register pembayaran Finance (`/procurement/supplier-payments` vs AR), menyulitkan rekonsiliasi penerimaan harian lintas customer, dan menyimpang dari pola *single-request* Inertia.js v2 yang dipakai di seluruh proyek.

---

## 5. Keputusan yang Dikunci vs Builder Calls vs Ruang Keputusan Implementer

### 5.1 Keputusan yang Sudah Dikunci Bersama
* **Alur SO & Kontrol Kredit (Opsi A + Pengetatan):** *Auto-Confirm* hanya bila Customer Kredit memenuhi `projected_exposure <= credit_limit` dan `0` invoice `Overdue`, atau Customer COD memiliki `0` invoice aktif belum lunas. Pelanggaran memicu `Pending Credit Approval` (`over_credit_limit`, `has_overdue_invoices`, `cod_unpaid_balance`). `credit_exposure` mencakup `unpaid_ar + unbilled_active_so + unbilled_closed_so` (*Posted DO* belum ditagihkan pada SO `closed`). `lockForUpdate()` pada `customers` saat `Confirm` & `Approve Credit Override`; snapshot disimpan ke dokumen & Audit Log; izin `sales-orders.approve-credit` pada `Operational Manager` & `Finance` (+ `Super Admin`), tanpa `Sales`.
* **Delivery Order & COGS (Opsi A + Pengetatan):** Simetris Modul 4 dengan `delivery_order_out` (hard-block anti-minus `422`), *snapshot* `delivery_order_items.unit_cost >= 0.00`, dan `Cancel Posted DO` khusus Manager (`delivery-orders.cancel-posted`, 4 syarat pengaman, `delivery_order_cancel_in` dengan *weighted average* dan `unit_cost >= 0.00`). `Cancel SO` & `Close Short` menolak jika ada `Draft DO`; `Posted DO` milik SO `closed` tetap dapat dibuatkan `Sales Invoice`.
* **Sales Invoice & Customer Payment:** Nomor internal `INV-YYYYMMDD-XXXX` (tanpa nomor faktur eksternal), `customer_po_number` opsional non-unik pada SO, prefix `RCP-YYYYMMDD-XXXX` untuk `Customer Payment`, pivot `sales_invoice_delivery_orders` ber-partial unique index (*anti-double-billing*), `due_date` terkunci `=== invoice_date` untuk COD, `total_cogs` di header & `cogs_total` per item, `Void Invoice` hanya saat `paid_amount = 0`, dan `Void Payment` atomik.
* **Canonical Lock Order Tunggal Modul 5:** `customers (id ASC) → sales_orders (id ASC) → sales_order_items (id ASC) → delivery_orders (id ASC) → sales_invoices (id ASC) → inventory_stocks (warehouse_id ASC, product_id ASC)`.
* **Executive Dashboard (Opsi A + Pengetatan):** *Permission-Adaptive* di `/dashboard`, isolasi margin lewat `sales-invoices.view-margin` (tanpa `Sales`), query tidak dijalankan & props `null` bila tidak berizin, *Period Metrics* vs *Live Snapshot (*As of today*)*, grafik SVG + Tailwind ringan 6 bulan terakhir (zero dependency, zero-scale guard, dark/light mode, tooltip hover, aman untuk Gross Profit negatif), 7 antrean *Pending Actions* deep-link, *Stock Attention* reuse `InventoryStockQueryService`, dan fallback *Welcome & Quick Shortcuts*.
* **Pendekatan & Catatan Arsitektur:** **Pendekatan 1** (`CustomerCreditService` *caller-locked* dengan `excludeSalesOrderId`, ekstraksi `InventoryStockQueryService`, index komposit PostgreSQL pendukung query live, deep-link Kartu Stok `reference_type = 'delivery_order'`, seksi **Sales** di Sidebar, dan perluasan `AuditLogController::CATEGORIES` ke 20 kategori).

### 5.2 Daftar Keputusan Default oleh Builder (*Builder Calls — Dapat Dikoreksi*)
1. **Pemisahan Endpoint `cancel-draft` vs `cancel` pada SO:** `POST .../cancel-draft` diproteksi `sales-orders.create`, sedangkan `POST .../cancel` (`confirmed` dengan `delivered_qty = 0`) diproteksi `sales-orders.cancel` (selaras Modul 4).
2. **Alias Filter `status=ready_to_deliver` di `/sales/sales-orders`:** Menyaring gabungan status `confirmed` dan `partially_delivered` agar deep-link *Confirmed SOs Ready to Deliver* dari Executive Dashboard tepat sasaran.
3. **Visibilitas SO untuk Staf `Warehouse` Ter-Scope:** User yang hanya memegang `sales-orders.view` tanpa `sales-orders.create` maupun `sales-orders.approve-credit` hanya melihat SO pada gudang miliknya dengan status `confirmed`, `partially_delivered`, `delivered`, atau `closed`.
4. **Kunci `unit_cost` pada Detail DO untuk Non-Pemegang `sales-invoices.view-margin`:** Selain pada detail `Sales Invoice`, kolom `unit_cost` (HPP) pada detail `Delivery Order` juga dikirim `null` dan disembunyikan bila user tidak memiliki `sales-invoices.view-margin`, agar HPP gudang tidak bocor ke staf `Sales` melalui tautan DO.
5. **Penyelesaian Dokumen Pasca-Nonaktif Master Data:** Setelah SO berstatus `Confirmed`, `Post Delivery Order` dan `Create/Post Sales Invoice` tetap diizinkan meskipun master `Customer` atau `Product` terkait belakangan dinonaktifkan, agar barang fisik yang siap kirim dan piutang sah tidak tersangkut.
6. **Urutan Sidebar & Pagination:** Menu **Sales** ditempatkan di antara **Procurement** dan **Master Data** (*Platform* → *Inventory* → *Procurement* → *Sales* → *Master Data* → *Administration*) dengan pagination standar 15 baris/halaman konsisten Modul 1–4.
7. **Batas Nilai `unit_cost` pada `StockLedgerService`:** `delivery_order_cancel_in` mengikuti perilaku `transfer_cancel_in` yang mengizinkan `unit_cost >= 0.00` (berbeda dari `goods_receipt_cancel_out` yang mewajibkan `> 0.00`).
8. **Fallback `welcome_shortcuts` pada `/dashboard`:** Menampilkan kartu sapaan personal dan daftar tombol cepat menuju halaman `*.view` yang dimiliki user hanya ketika user tidak memiliki akses ke blok KPI utama mana pun.

### 5.3 Diserahkan kepada Implementer (*Left to the Builder*)
* Tata letak rinci komponen form dinamis baris SKU (SO/DO/Invoice), modal *Credit Override* / *Reject* / *Cancel* / *Close Short* / *Record Payment* / *Void*, pemilihan ikon Lucide per menu, dan desain warna badge status.
* Desain visual detail komponen SVG `SalesPurchaseTrendChart.vue` (proporsi lebar bar vs garis, format sumbu Y ringkas misal `120M` / `1.2B`).
* Pemecahan class pendukung internal (`FormRequest`, helper formatting, migrasi, factory) dan urutan task TDD selama seluruh skema tabel, *partial unique index*, *Canonical Lock Order*, permission, isolasi JSON Inertia, deep-link Kartu Stok, dan aturan bisnis pada spesifikasi ini terpenuhi 100%.
