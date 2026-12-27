# Titanium ERP — PRD & Spesifikasi Desain Modul 4: Procurement (Procure-to-Pay)

**Tanggal:** 2026-12-27  
**Status:** Approved  
**Studi Kasus Bisnis:** Perusahaan Distribusi / Trading B2B Multi-Gudang (*PT Titanium Jaya Distribusi*)  
**Model Sistem:** Single-Company Internal ERP (Non-SaaS, Multi-Gudang)  
**Prasyarat:** Modul 1 (*Completed*), Modul 2 (*Completed*), dan Modul 3 (*Spec Approved & Plan Ready* — kontrak `StockLedgerService`, `StockMovementType`, dan generator nomor dokumen atomik `document_sequences`).

---

## 1. Tujuan & Ruang Lingkup Modul 4 (*Intent, Goals, Non-Goals, Anti-Goals*)

### 1.1 Tujuan & Latar Belakang (*Intent & Why*)
Modul 4 membangun siklus **Procure-to-Pay (P2P)** penuh bagi **PT Titanium Jaya Distribusi**: `Purchase Order (PO) → Manager Approval → Goods Receipt (Stok Masuk) → Supplier Invoice (Strict 3-Way Matching) → AP Payment (+ Void Payment)`. Modul ini menjadi penggerak utama pengisian persediaan di Modul 3 sekaligus pencatatan kewajiban utang usaha operasional (*Accounts Payable / AP*) kepada supplier berdasarkan Master Data Modul 2 (`suppliers`, `products`, `warehouses`, dan *Staff-to-Warehouse Scoping*).

Sesuai standar kontrol internal ERP distribusi B2B, Modul 4 menegakkan pemisahan wewenang (*Segregation of Duties*) lintas 4 divisi (`Purchasing` → `Operational Manager` → `Warehouse` → `Finance`), *Strict 3-Way Matching* tanpa selisih harga (*no PPV*) sehingga valuasi stok (*Moving Average Cost*) dan nilai AP selalu sinkron tanpa buku besar akuntansi (*Double-Entry GL*), pemisahan PPN agar HPP persediaan tetap murni berbasis harga bersih (DPP), perlindungan *anti-double-billing* & *anti-overpayment* hingga level PostgreSQL, serta jejak audit forensik tanpa *hard-delete* dokumen transaksi.

### 1.2 Goals Modul 4
1. **Purchase Orders & Manager Approval (`/procurement/purchase-orders`):** Mengelola dokumen pesanan pembelian dengan *snapshot* `payment_terms_days` dari master supplier, `tax_rate` bertipe `decimal(5,2)` (default `11.00%`), siklus persetujuan *Maker-Checker* praktis tanpa batas nominal, penerimaan bertahap (*Partial Goods Receipt*), `Cancel PO` (khusus `Approved` dengan `received_qty = 0`), dan `Close Short` (khusus `Partially Received` dengan alasan wajib).
2. **Goods Receipts & Integrasi Ledger (`/procurement/goods-receipts`):** Mencatat penerimaan fisik per gudang (ter-scope `accessibleWarehouseIds()`), menegakkan batas *anti-over-receive*, memposting stok masuk atomik melalui `StockLedgerService` (`goods_receipt_in`) memakai harga bersih PO sebelum PPN (DPP), serta menyediakan fitur **`Cancel Posted GR`** khusus level Manager (`goods-receipts.cancel-posted`) dengan 4 syarat pengaman ketat dan jurnal pembalik `goods_receipt_cancel_out`.
3. **Supplier Invoices & *Strict 3-Way Matching* (`/procurement/supplier-invoices`):** Menggunakan penamaan konsisten **`Supplier Invoice`** (sejajar dengan `Sales Invoice` di Modul 5). Menautkan ≥1 `Goods Receipt` berstatus `Posted` dari PO yang sama melalui pivot `supplier_invoice_goods_receipts` berproteksi *partial unique index* PostgreSQL (*anti-double-billing*), mengagregasi `supplier_invoice_items` menjadi 1 baris per SKU / PO item dengan `unit_price` dikunci ketat mengikuti harga PO, memisahkan PPN (`grand_total = subtotal + tax_amount`), mencegah duplikasi nomor faktur fisik supplier per `supplier_id` pada invoice aktif, mendukung `due_date` dinamis (`default invoice_date + po.payment_terms_days`, dapat disesuaikan saat `Draft` selama `due_date >= invoice_date`), mengelola siklus `Draft → Unpaid → Partially Paid → Paid` (+ `Cancelled` dari `Draft` dan `Void` hanya saat `paid_amount = 0`), menghitung status `Overdue` secara dinamis, serta menampilkan **3 kartu KPI AP** (*Outstanding AP*, *Overdue AP*, *Overdue Count*) dan filter `Overdue`.
4. **AP Payments & *Void Payment* (`/procurement/supplier-payments` & Panel Detail Invoice):** Mencatat pembayaran cicilan maupun pelunasan utang supplier secara atomik (`DB::transaction` + `lockForUpdate()`, *anti-overpayment*), menyediakan halaman register pembayaran lintas faktur bagi Finance/Manager, serta fitur **`Void Payment`** (`supplier-payments.void`, wajib `void_reason`) tanpa edit/hapus yang menghitung ulang `paid_amount` dan status faktur secara atomik.
5. **Matriks RBAC, Navigasi, Deep-Link Kartu Stok & Audit Log Forensik:** Mendaftarkan 16 permission baru pada `SystemPermission`, mengatur hak akses default 6 *System Roles*, menambahkan seksi menu **Procurement** di Sidebar, mengaktifkan deep-link Kartu Stok (`/inventory/stock-movements`) untuk `reference_type = 'goods_receipt'` ke `/procurement/goods-receipts/{id}`, serta memperluas `AuditLogController::CATEGORIES` dengan 4 kategori dokumen P2P.
6. **Portfolio Demo Seeder (`ProcurementSeeder`):** Memperluas `DatabaseSeeder` (dijalankan setelah `InventorySeeder`) dengan 6 skenario PO realistis PT Titanium Jaya Distribusi yang idempoten dan memposting GR lewat `GoodsReceiptService` → `StockLedgerService`.

### 1.3 Non-Goals Modul 4
* **Purchase Requisition (PR), RFQ, & Tender/Perbandingan Harga Supplier:** Di luar cakupan MVP; pengadaan dimulai langsung dari `Purchase Order`.
* **Purchase Return (Retur Pembelian Pasca-Invoice):** Penanganan barang salah posting sebelum ditagihkan ditangani lewat `Cancel Posted GR`; kerusakan fisik pasca-penerimaan dicatat lewat *Stock Opname* (`Periodic Count`) di Modul 3.
* **Purchase Price Variance (PPV), Debit/Credit Note, Landed Cost, Diskon Bertingkat, & PPh 23:** Harga di `Supplier Invoice` dikunci 100% mengikuti harga bersih (DPP) PO tanpa potongan bertingkat maupun alokasi biaya kirim.
* **Multi-Currency:** Seluruh dokumen P2P menggunakan mata uang tunggal `IDR`.
* **Jurnal Akuntansi *Double-Entry General Ledger*, Integrasi Bank/Payment Gateway, & e-Faktur Pajak:** Selaras dengan *Global Non-Goals* di `AGENTS.md`.

### 1.4 Anti-Goals (Kondisi Gagal Meskipun Kode Jalan)
* `paid_amount` melebihi `grand_total` (*overpayment*), termasuk ketika dua pembayaran dicatat bersamaan (*concurrency race condition*).
* Satu `Goods Receipt` berhasil masuk ke lebih dari 1 `Supplier Invoice` aktif (termasuk dua `Draft` yang dibuat bersamaan — *double-billing*).
* PPN (*tax*) ikut masuk ke `unit_cost` yang dikirim ke `StockLedgerService` sehingga menggelembungkan HPP / *Moving Average Cost*.
* `unit_price` pada `Supplier Invoice` menyimpang dari harga bersih baris `Purchase Order` terkait.
* Dua `Supplier Invoice` aktif (`draft`/`unpaid`/`partially_paid`/`paid`) milik supplier yang sama berhasil memakai `supplier_invoice_number` yang sama (termasuk perbedaan huruf besar/kecil).
* `Cancel Posted GR` berhasil dijalankan padahal GR sudah diklaim `Supplier Invoice`, PO sudah berstatus `Closed`, atau stok gudang tidak mencukupi.
* `Supplier Invoice` dapat di-`Void` ketika `paid_amount > 0`, atau riwayat GR / pembayaran hilang karena *hard-delete* atau *nulling* FK.
* Staf `Warehouse` dengan cakupan gudang spesifik dapat melihat PO/GR gudang lain atau memposting/membatalkan dokumen di luar `accessibleWarehouseIds()` miliknya.

---

## 2. Daftar Permission & Matriks Hak Akses Default Modul 4

### 2.1 Daftar Permission Baru (`App\Enums\SystemPermission`)
Mengikuti konvensi `<resource>.<action>` Modul 1–3, **16 permission baru** didaftarkan pada `App\Enums\SystemPermission` dan dikelompokkan di `SystemPermission::grouped()` agar otomatis tampil pada matriks `/admin/roles`:

* **Purchase Orders:**
  * `purchase-orders.view` — Melihat daftar dan detail PO sesuai cakupan gudang dan aturan visibilitas role.
  * `purchase-orders.create` — Membuat `Draft` PO, mengedit `Draft`, membatalkan `Draft` (`cancel-draft`), dan mengirim (`Submit`: `Draft` → `Pending Approval`).
  * `purchase-orders.approve` — **Izin *Maker-Checker*:** Menyetujui (`Approved`) atau menolak (`Rejected` dengan alasan wajib) PO berstatus `Pending Approval`.
  * `purchase-orders.cancel` — Membatalkan PO berstatus `Approved` yang belum pernah diterima (`received_qty = 0`), wajib alasan.
  * `purchase-orders.close` — Menutup sisa PO berstatus `Partially Received` (`Close Short`), wajib alasan.
* **Goods Receipts:**
  * `goods-receipts.view` — Melihat daftar dan detail dokumen GR sesuai cakupan gudang user.
  * `goods-receipts.create` — Membuat `Draft` GR, mengedit `Draft`, dan membatalkan `Draft` pada gudang yang dapat diakses user.
  * `goods-receipts.post` — Memposting (`Draft` → `Posted`) GR yang langsung menambah saldo stok dan memperbarui *Moving Average Cost* melalui `StockLedgerService`.
  * `goods-receipts.cancel-posted` — **Izin khusus level Manager:** Membatalkan GR berstatus `Posted` (selama 4 syarat pengaman terpenuhi) dengan jurnal pembalik `goods_receipt_cancel_out`.
* **Supplier Invoices:**
  * `supplier-invoices.view` — Melihat daftar KPI AP, filter `Overdue`, dan detail `Supplier Invoice`.
  * `supplier-invoices.create` — Membuat `Draft` `Supplier Invoice`, mengedit `Draft`, dan membatalkan `Draft` (`Cancel Draft` yang melepas kunci klaim GR).
  * `supplier-invoices.post` — Memposting (`Draft` → `Unpaid`) `Supplier Invoice` menjadi tagihan AP resmi.
  * `supplier-invoices.void` — Membatalkan (`Unpaid` → `Void`, wajib `void_reason`) `Supplier Invoice` yang belum memiliki pembayaran (`paid_amount = 0`) sehingga GR terkait bebas kembali.
* **Supplier Payments:**
  * `supplier-payments.view` — Melihat register pembayaran AP (`/procurement/supplier-payments`) dan riwayat pembayaran pada detail invoice.
  * `supplier-payments.create` — Mencatat pembayaran cicilan maupun pelunasan (`AP Payment`) pada `Supplier Invoice` berstatus `Unpaid` atau `Partially Paid`.
  * `supplier-payments.void` — Membatalkan pembayaran salah input (`Posted` → `Void`, wajib `void_reason`) dengan rekalkulasi atomik `paid_amount` dan status faktur.

### 2.2 Matriks Hak Akses Default 6 System Roles (Modul 4)
*(Hak akses Modul 1–3 tetap dipertahankan; tabel di bawah adalah tambahan permission Modul 4 pada `RoleAndPermissionSeeder`.)*

| Role | Purchase Orders | Goods Receipts | Supplier Invoices | Supplier Payments |
| :--- | :--- | :--- | :--- | :--- |
| `Super Admin` | Full (`Gate::before`), selalu **All Warehouses** | Full | Full | Full |
| `Operational Manager` | `view`, `create`, `approve`, `cancel`, `close` | `view`, `create`, `post`, `cancel-posted` | `view` | `view`, `void` |
| `Purchasing` | `view`, `create`, `cancel`, `close` *(tanpa `approve`)* | `view` | `view` | `view` |
| `Warehouse` *(ter-scope)* | `view` *(khusus gudang sendiri & status pasca-approval)* | `view`, `create`, `post` *(tanpa `cancel-posted`)* | — | — |
| `Finance` | `view` | `view` | `view`, `create`, `post`, `void` | `view`, `create`, `void` |
| `Sales` | — | — | — | — |

> **Catatan:** Sama seperti Modul 1–3, seluruh permission untuk 5 *System Roles* non-`Super Admin` tetap dapat disesuaikan oleh *Super Admin* melalui UI `/admin/roles`.

---

## 3. Spesifikasi Skema Data, Service Layer, Protokol Concurrency & Aturan Bisnis Detail

### 3.1 Kontrak Integrasi Modul 3 (`StockLedgerService`, `StockMovementType`, Deep-Link & Penomoran Atomik)
> **Urutan Implementasi:** Selaras dengan roadmap MVP (*strictly one module at a time*), **implementasi kode Modul 3 wajib diselesaikan terlebih dahulu** sebelum eksekusi rencana implementasi Modul 4 dimulai. Dengan demikian, Modul 4 tidak membangun ulang fondasi ledger maupun penomoran dokumen, melainkan langsung mengonsumsi kelas konkret `StockLedgerService`, enum `StockMovementType`, dan `DocumentNumberGenerator` / `document_sequences` hasil implementasi Modul 3.

1. **Penambahan 2 Case `App\Enums\StockMovementType`** *(tanpa alter schema DB karena kolom `stock_movements.movement_type` bertipe `string(40)`)*:
   * `goods_receipt_in` (`+`): Dipanggil oleh `GoodsReceiptService::post(...)`. Menggunakan `unit_cost = purchase_order_items.unit_price` (**harga bersih DPP sebelum PPN**). Memperbarui *Moving Average Cost* di `inventory_stocks` menggunakan rumus rata-rata tertimbang Modul 3.
   * `goods_receipt_cancel_out` (`-`): Dipanggil oleh `GoodsReceiptService::cancelPosted(...)`. Menggunakan cabang **True Cost Reversal** khusus pada `StockLedgerService` (agar pembatalan GR salah harga tidak meninggalkan *phantom overvaluation* pada *Moving Average Cost*):
     * `stock_movements.unit_cost` mencatat `goods_receipt_items.unit_cost` asli (harga bersih DPP pada GR yang dibatalkan).
     * Hitung `qty_baru = qty_lama - qty_batal` (tolak `422` bila `qty_baru < 0`).
     * Hitung `new_total_value = (qty_lama * average_cost_lama) - (qty_batal * unit_cost_gr)` dengan presisi `bcmath`/sen (tolak `422` bila `new_total_value < 0`, minta penyesuaian melalui *Stock Opname* karena sudah ada mutasi keluar sela).
     * Jika `qty_baru === 0`, pertahankan `average_cost_after = average_cost_lama` (konsisten dengan aturan Modul 3).
     * Jika `qty_baru > 0`, hitung ulang `average_cost_after = round(new_total_value / qty_baru, 2)` (*half-up*).
2. **Metadata Referensi Ledger:**
   * `reference_type = 'goods_receipt'`
   * `reference_id = goods_receipts.id`
   * `reference_number = goods_receipts.receipt_number` (misal `GRN-20261227-0001`).
3. **Deep-Link Kartu Stok (`/inventory/stock-movements`):**
   * Baris mutasi dengan `reference_type === 'goods_receipt'` merender `reference_number` sebagai tautan klik ke `/procurement/goods-receipts/{reference_id}` apabila user memiliki permission `goods-receipts.view`, atau teks badge biasa bila tidak.
4. **Penomoran Dokumen Atomik (`DocumentNumberGenerator` / `document_sequences`):**
   * Menggunakan mekanisme atomik Modul 3 di dalam `DB::transaction`:
     * Purchase Order: `PO-YYYYMMDD-XXXX`
     * Goods Receipt: `GRN-YYYYMMDD-XXXX`
     * Supplier Invoice: `SINV-YYYYMMDD-XXXX`
     * Supplier Payment: `PAY-YYYYMMDD-XXXX`

### 3.2 Arsitektur 3 Domain Services & Protokol Penguncian Deterministik (*Anti-Deadlock & Anti-Race-Condition*)
Seluruh mutasi status, stok, klaim GR, dan nilai moneter **wajib** berjalan di dalam 3 *service* transaksional khusus (controller tidak boleh memanipulasi ledger atau saldo secara langsung):
1. `App\Services\Procurement\PurchaseOrderService`
2. `App\Services\Procurement\GoodsReceiptService` (memanggil `StockLedgerService` di dalam transaksi yang sama)
3. `App\Services\Procurement\SupplierInvoiceService` (mengelola `Supplier Invoice`, klaim pivot GR, `AP Payment`, dan `Void Payment`)

**Urutan Penguncian Global Wajib (*Canonical Lock Order*):**  
Setiap transaksi lintas tabel wajib mengambil `SELECT ... FOR UPDATE` (`lockForUpdate()`) mengikuti urutan hierarki tunggal berikut untuk menghilangkan risiko *deadlock* dan *race condition*:

```text
1. purchase_orders             (by id ASC)
2. purchase_order_items        (by id ASC)
3. goods_receipts              (by id ASC)
4. supplier_invoices           (by id ASC)
5. inventory_stocks            (by warehouse_id ASC, product_id ASC — via StockLedgerService)
```

Penerapan kunci pada operasi kritis:
* **`GoodsReceiptService::post(gr)`:** Lock `purchase_order` → `purchase_order_items (id ASC)` → `goods_receipt` → validasi status PO/GR & sisa `ordered_qty - received_qty` → update `received_qty` & status PO → panggil `StockLedgerService` (`goods_receipt_in`, terurut `warehouse_id ASC, product_id ASC`).
* **`GoodsReceiptService::cancelPosted(gr)`:** Lock `purchase_order` → `purchase_order_items (id ASC)` → `goods_receipt` → cek 4 syarat (`gr.status === 'posted'`, `po.status !== 'closed'`, tidak ada `supplier_invoice_goods_receipts` dengan `is_active_claim = true`, `cancellation_reason` wajib) → panggil `StockLedgerService` (`goods_receipt_cancel_out` dengan *True Cost Reversal* memakai `goods_receipt_items.unit_cost` asli, terurut `warehouse_id ASC, product_id ASC`; gagal `422` bila `qty_baru < 0` atau `new_total_value < 0`) → turunkan `received_qty` & hitung ulang status PO (`approved` bila total `received_qty === 0`, selainnya `partially_received`).
* **`SupplierInvoiceService::createDraft / updateDraft`:** Lock `purchase_order` → `purchase_order_items (id ASC)` → seluruh `goods_receipts` terkait (`id ASC`, termasuk GR lama saat edit) → jika `updateDraft`, lock `supplier_invoice` → verifikasi setiap GR berstatus `posted`, milik `purchase_order_id` yang sama, dan tidak sedang diklaim aktif (`is_active_claim = true`) oleh invoice lain → sinkronkan pivot & agregasi `supplier_invoice_items` → hitung ulang `subtotal`, `tax_amount`, `grand_total`.
* **`SupplierInvoiceService::post / cancelDraft / void`:** Lock `purchase_order` (bila diperlukan untuk konsistensi referensi) → `goods_receipts (id ASC)` yang tertaut → `supplier_invoice` → ubah status (`post`: `draft` → `unpaid`; `cancelDraft`: `draft` → `cancelled` + set `is_active_claim = false`; `void`: wajib `status === 'unpaid' && paid_amount == 0.00` → `void` + set `is_active_claim = false`).
* **`PurchaseOrderService::cancel / closeShort`:** Lock `purchase_order` → `purchase_order_items (id ASC)` → cek tidak ada GR `draft` menggantung → verifikasi `approved` + total `received_qty === 0` (`cancel`) atau `partially_received` (`closeShort`).
* **`SupplierInvoiceService::recordPayment / voidPayment`:** Lock `supplier_invoice` → validasi status & sisa `grand_total - paid_amount` (`recordPayment`) atau status `payment === 'posted'` (`voidPayment`) → simpan/void pembayaran → hitung ulang `paid_amount` dari `SUM(amount) WHERE status = 'posted'` dan turunkan ulang status invoice (`unpaid` / `partially_paid` / `paid`).

**Presisi Moneter:** Seluruh kolom uang menggunakan `decimal(15,2)` dengan perhitungan `bcmath` / integer-sen dan pembulatan *half-up* ke 2 desimal (bebas *floating-point drift*).

---

### 3.3 Purchase Orders (`/procurement/purchase-orders`)

#### A. Struktur Data `purchase_orders` & `purchase_order_items`
* **`purchase_orders`:**
  * `id` (`bigIncrements` PK)
  * `po_number` (`string(40)`, wajib, unik — `PO-YYYYMMDD-XXXX`)
  * `supplier_id` (`foreignId` → `suppliers.id`, `restrictOnDelete()`)
  * `warehouse_id` (`foreignId` → `warehouses.id`, `restrictOnDelete()`) — gudang tujuan pengiriman.
  * `order_date` (`date`, wajib)
  * `expected_delivery_date` (`nullable date`, validasi `>= order_date` bila diisi)
  * `payment_terms_days` (`integer`, default `0`, `CHECK (payment_terms_days >= 0)`) — **snapshot** dari `suppliers.payment_terms_days` saat PO dibuat (tidak berubah bila master supplier diedit belakangan).
  * `tax_rate` (`decimal(5,2)`, default `11.00`, `CHECK (tax_rate >= 0 AND tax_rate <= 100)`) — persen PPN (0.00–100.00).
  * `subtotal` (`decimal(15,2)`, default `0.00`, `CHECK (subtotal >= 0)`) — total DPP seluruh baris PO.
  * `tax_amount` (`decimal(15,2)`, default `0.00`, `CHECK (tax_amount >= 0)`) — `round(subtotal * tax_rate / 100, 2)`.
  * `grand_total` (`decimal(15,2)`, default `0.00`, `CHECK (grand_total = subtotal + tax_amount)`)
  * `status` (`string(30)`, enum `App\Enums\PurchaseOrderStatus`: `draft`, `pending_approval`, `approved`, `partially_received`, `received`, `closed`, `rejected`, `cancelled`)
  * `notes` (`text`, opsional)
  * `created_by` (`foreignId` → `users.id`, `restrictOnDelete()`)
  * `submitted_by` (`nullable foreignId` → `users.id`, `restrictOnDelete()`), `submitted_at` (`nullable timestamp`)
  * `approved_by` (`nullable foreignId` → `users.id`, `restrictOnDelete()`), `approved_at` (`nullable timestamp`)
  * `rejected_by` (`nullable foreignId` → `users.id`, `restrictOnDelete()`), `rejected_at` (`nullable timestamp`), `rejection_reason` (`nullable text`)
  * `closed_by` (`nullable foreignId` → `users.id`, `restrictOnDelete()`), `closed_at` (`nullable timestamp`), `close_reason` (`nullable text`)
  * `cancelled_by` (`nullable foreignId` → `users.id`, `restrictOnDelete()`), `cancelled_at` (`nullable timestamp`), `cancellation_reason` (`nullable text`)
  * `timestamps`
  * **Indexes:** index `(warehouse_id, status)`, index `supplier_id`, index `order_date`.
* **`purchase_order_items`:**
  * `id` (`bigIncrements` PK)
  * `purchase_order_id` (`foreignId` → `purchase_orders.id`, `cascadeOnDelete()` — header PO tidak pernah dihapus; hanya baris item yang disinkronkan ulang saat mengedit `draft`)
  * `product_id` (`foreignId` → `products.id`, `restrictOnDelete()`)
  * `ordered_qty` (`integer`, `CHECK (ordered_qty > 0)`)
  * `received_qty` (`integer`, default `0`, `CHECK (received_qty >= 0 AND received_qty <= ordered_qty)`)
  * `unit_price` (`decimal(15,2)`, `CHECK (unit_price > 0)`) — harga beli bersih satuan sebelum PPN (DPP), default prefill dari `products.purchase_price` saat input; wajib `> 0` untuk mencegah salah input harga nol yang dapat menjatuhkan *Moving Average Cost* maupun menimbulkan faktur nol rupiah.
  * `line_total` (`decimal(15,2)`, `CHECK (line_total > 0)`) — `ordered_qty * unit_price`.
  * `notes` (`string(255)`, opsional)
  * `timestamps`
  * **Unique Constraint:** `UNIQUE (purchase_order_id, product_id)`.

#### B. Siklus Status & Aturan Bisnis PO
1. **Snapshot `payment_terms_days`:** Diambil otomatis dari `suppliers.payment_terms_days` saat PO dibuat (`Store`). Jika `supplier_id` diganti selama status masih `draft` (`Update`), snapshot ikut disegarkan dari supplier baru; setelah `Submit`/`Approved`, nilai tidak berubah walau master supplier diperbarui.
2. **Approval Tanpa Threshold (*Maker-Checker* Praktis):** Seluruh PO melewati `Draft` → `Pending Approval` → `Approved` / `Rejected` (tanpa batas nominal). Konsisten dengan Modul 3, `Purchasing` tidak memiliki izin `purchase-orders.approve`, sedangkan pemegang `purchase-orders.approve` (`Operational Manager` / `Super Admin`) diizinkan menyetujui PO staf maupun PO darurat yang dibuatnya sendiri. Status `rejected` bersifat terminal agar alasan penolakan tetap utuh.
3. **Pemisahan `Cancel Draft` vs `Cancel PO` vs `Close Short`:**
   * **`Cancel Draft`** (`draft` → `cancelled`): Memakai permission `purchase-orders.create`, `cancellation_reason` opsional.
   * **`Cancel PO`** (`approved` → `cancelled`): Memakai permission `purchase-orders.cancel`. **Hanya** diizinkan bila total `received_qty === 0` dan tidak ada `Goods Receipt` berstatus `draft` yang menggantung; `cancellation_reason` wajib (`required|string|max:500`).
   * **`Close Short`** (`partially_received` → `closed`): Memakai permission `purchase-orders.close`. **Hanya** diizinkan bila status `partially_received` dan tidak ada `Goods Receipt` berstatus `draft` yang menggantung; `close_reason` wajib (`required|string|max:500`). Setelah `closed`, sistem memblokir pembuatan/posting GR baru serta `Cancel Posted GR` pada PO tersebut, **tetapi seluruh GR lama yang sudah `Posted` tetap wajib dapat dibuatkan `Supplier Invoice`.**
4. **Visibilitas Scoping Gudang:**
   * User dengan `All Warehouses` melihat seluruh PO.
   * User dengan *Specific Warehouses* (`$ids`) hanya melihat PO dengan `warehouse_id IN ($ids)` — dan khusus bila user hanya memegang `purchase-orders.view` tanpa `purchase-orders.create`/`approve` (profil staf `Warehouse`), daftar & detail PO dibatasi ke status `approved`, `partially_received`, `received`, dan `closed` agar `draft`/`pending_approval`/`rejected` internal Purchasing tidak muncul. Akses URL di luar scope mengembalikan `403 Forbidden`.

#### C. Endpoint Purchase Orders
| Endpoint | Permission | Status Asal → Tujuan | Aturan Kunci |
| :--- | :--- | :--- | :--- |
| `GET /procurement/purchase-orders` | `purchase-orders.view` | — | Pagination 15/halaman; filter `search` (`po_number`, nama supplier), `status`, `supplier_id`, `warehouse_id`, `date_from`/`date_to` (`Y-m-d` pada `order_date`). |
| `GET /procurement/purchase-orders/create` & `POST /procurement/purchase-orders` | `purchase-orders.create` | → `draft` | `supplier_id`, `warehouse_id`, dan semua `product_id` wajib `is_active = true`; cek `canAccessWarehouse(warehouse_id)`; minimal 1 item, tanpa duplikat SKU; snapshot `payment_terms_days`; hitung server-side `subtotal`, `tax_amount`, `grand_total`. |
| `GET /procurement/purchase-orders/{purchaseOrder}` | `purchase-orders.view` | — | Menampilkan header, ringkasan progress terima (`ordered_qty` vs `received_qty` vs `remaining_qty`), rincian item & pajak, daftar GR terkait, daftar `Supplier Invoice` terkait, timeline aktor, dan tombol aksi sesuai izin. |
| `GET /procurement/purchase-orders/{purchaseOrder}/edit` & `PUT /procurement/purchase-orders/{purchaseOrder}` | `purchase-orders.create` | `draft` → `draft` | Hanya saat `draft`; cek `canAccessWarehouse`; refresh `payment_terms_days` bila `supplier_id` berubah. |
| `POST /procurement/purchase-orders/{purchaseOrder}/submit` | `purchase-orders.create` | `draft` → `pending_approval` | Re-validasi supplier, gudang, dan seluruh produk masih `is_active = true`; cek `canAccessWarehouse`. |
| `POST /procurement/purchase-orders/{purchaseOrder}/cancel-draft` | `purchase-orders.create` | `draft` → `cancelled` | `cancellation_reason` opsional. |
| `POST /procurement/purchase-orders/{purchaseOrder}/approve` | `purchase-orders.approve` | `pending_approval` → `approved` | Lock PO; re-validasi supplier, gudang, dan produk masih `is_active = true`. |
| `POST /procurement/purchase-orders/{purchaseOrder}/reject` | `purchase-orders.approve` | `pending_approval` → `rejected` | Wajib `rejection_reason` (`required\|string\|max:500`). |
| `POST /procurement/purchase-orders/{purchaseOrder}/cancel` | `purchase-orders.cancel` | `approved` → `cancelled` | Wajib `received_qty = 0`, tidak ada GR `draft`, dan `cancellation_reason` wajib. |
| `POST /procurement/purchase-orders/{purchaseOrder}/close` | `purchase-orders.close` | `partially_received` → `closed` | Wajib tidak ada GR `draft` dan `close_reason` wajib. |

---

### 3.4 Goods Receipts (`/procurement/goods-receipts`)

#### A. Struktur Data `goods_receipts` & `goods_receipt_items`
* **`goods_receipts`:**
  * `id` (`bigIncrements` PK)
  * `receipt_number` (`string(40)`, wajib, unik — `GRN-YYYYMMDD-XXXX`)
  * `purchase_order_id` (`foreignId` → `purchase_orders.id`, `restrictOnDelete()`)
  * `warehouse_id` (`foreignId` → `warehouses.id`, `restrictOnDelete()`) — snapshot dari `purchase_orders.warehouse_id`.
  * `received_date` (`date`, wajib)
  * `supplier_delivery_note` (`nullable string(100)`) — nomor surat jalan fisik dari supplier.
  * `status` (`string(30)`, enum `App\Enums\GoodsReceiptStatus`: `draft`, `posted`, `cancelled`)
  * `notes` (`text`, opsional)
  * `created_by` (`foreignId` → `users.id`, `restrictOnDelete()`)
  * `posted_by` (`nullable foreignId` → `users.id`, `restrictOnDelete()`), `posted_at` (`nullable timestamp`)
  * `cancelled_by` (`nullable foreignId` → `users.id`, `restrictOnDelete()`), `cancelled_at` (`nullable timestamp`), `cancellation_reason` (`nullable text`)
  * `timestamps`
  * **Indexes:** index `(purchase_order_id, status)`, index `(warehouse_id, received_date)`.
* **`goods_receipt_items`:**
  * `id` (`bigIncrements` PK)
  * `goods_receipt_id` (`foreignId` → `goods_receipts.id`, `cascadeOnDelete()`)
  * `purchase_order_item_id` (`foreignId` → `purchase_order_items.id`, `restrictOnDelete()`)
  * `product_id` (`foreignId` → `products.id`, `restrictOnDelete()`)
  * `quantity` (`integer`, `CHECK (quantity > 0)`)
  * `unit_cost` (`decimal(15,2)`, `CHECK (unit_cost > 0)`) — dikunci ke `purchase_order_items.unit_price` (**DPP sebelum PPN**).
  * `notes` (`string(255)`, opsional)
  * `timestamps`
  * **Unique Constraint:** `UNIQUE (goods_receipt_id, purchase_order_item_id)`.

#### B. Aturan Bisnis & Endpoint Goods Receipts
Seluruh endpoint memvalidasi `$user->canAccessWarehouse($warehouseId)` (`403 Forbidden` jika di luar cakupan gudang user):

| Endpoint | Permission | Status Asal → Tujuan | Aturan Kunci |
| :--- | :--- | :--- | :--- |
| `GET /procurement/goods-receipts` | `goods-receipts.view` | — | Pagination 15/halaman; filter `search` (`receipt_number`, `supplier_delivery_note`, `po_number`), `status`, `warehouse_id`, `billing_status` (`all` \| `unbilled` \| `billed`), `date_from`/`date_to` (`received_date`). |
| `GET /procurement/goods-receipts/create` & `POST /procurement/goods-receipts` | `goods-receipts.create` | → `draft` | Mendukung prefill query `?purchase_order_id=...`. PO wajib berstatus `approved` atau `partially_received` dan dalam cakupan gudang user. Minimal 1 baris dengan `quantity >= 1` dan `quantity <= (ordered_qty - received_qty)`. `unit_cost` diisi server-side dari `po_item.unit_price` (mengabaikan input client). |
| `GET /procurement/goods-receipts/{goodsReceipt}` | `goods-receipts.view` | — | Menampilkan detail header, surat jalan, status tagihan (*Unbilled* vs tautan ke `Supplier Invoice` pengklaim aktif), rincian SKU & DPP, timeline aktor, dan tombol `Edit`/`Post`/`Cancel Draft`/`Cancel Posted GR`. |
| `GET /procurement/goods-receipts/{goodsReceipt}/edit` & `PUT /procurement/goods-receipts/{goodsReceipt}` | `goods-receipts.create` | `draft` → `draft` | Hanya saat `draft` dan PO masih `approved`/`partially_received`. Validasi ulang *anti-over-receive*. |
| `POST /procurement/goods-receipts/{goodsReceipt}/cancel` | `goods-receipts.create` | `draft` → `cancelled` | Khusus pembatalan `draft` (0 mutasi stok & 0 perubahan `received_qty`). `cancellation_reason` opsional. |
| `POST /procurement/goods-receipts/{goodsReceipt}/post` | `goods-receipts.post` | `draft` → `posted` | Mengikuti **Canonical Lock Order** (`PO → PO items → GR → inventory_stocks`). Cek PO masih `approved`/`partially_received` dan tiap baris `quantity <= ordered_qty - received_qty`. Tetap diizinkan walau master supplier/product sempat dinonaktifkan setelah PO `Approved` agar barang fisik yang tiba tidak tertahan. Menambah `po_item.received_qty`, memutakhirkan status PO (`partially_received` / `received`), dan memanggil `StockLedgerService` (`goods_receipt_in`, `unit_cost = po_item.unit_price` DPP). |
| `POST /procurement/goods-receipts/{goodsReceipt}/cancel-posted` | `goods-receipts.cancel-posted` | `posted` → `cancelled` | **Khusus level Manager.** Mengikuti **Canonical Lock Order**. Wajib memenuhi **4 syarat ketat**: (1) `gr.status === 'posted'`, (2) `po.status !== 'closed'`, (3) tidak ada baris `supplier_invoice_goods_receipts` dengan `is_active_claim = true`, (4) `cancellation_reason` wajib (`required\|string\|max:500`). Memanggil `StockLedgerService` (`goods_receipt_cancel_out` dengan **True Cost Reversal** memakai `goods_receipt_items.unit_cost` asli; gagal `422` bila `qty_baru < 0` atau `new_total_value < 0`), menurunkan `po_item.received_qty`, dan mengembalikan status PO ke `approved` (jika total `received_qty === 0`) atau `partially_received`. |

---

### 3.5 Supplier Invoices & *Strict 3-Way Matching* (`/procurement/supplier-invoices`)

#### A. Struktur Data `supplier_invoices`, Pivot `supplier_invoice_goods_receipts`, & `supplier_invoice_items`
* **`supplier_invoices`:**
  * `id` (`bigIncrements` PK)
  * `invoice_number` (`string(40)`, wajib, unik — `SINV-YYYYMMDD-XXXX`)
  * `supplier_invoice_number` (`string(100)`, wajib) — nomor faktur fisik dari supplier.
  * `purchase_order_id` (`foreignId` → `purchase_orders.id`, `restrictOnDelete()`)
  * `supplier_id` (`foreignId` → `suppliers.id`, `restrictOnDelete()`) — snapshot dari `purchase_orders.supplier_id`.
  * `invoice_date` (`date`, wajib)
  * `due_date` (`date`, wajib, PostgreSQL `CHECK (due_date >= invoice_date)`) — default `invoice_date + po.payment_terms_days` (mendukung `0` hari / COD); boleh disesuaikan Finance selama `Draft`.
  * `tax_rate` (`decimal(5,2)`, `CHECK (tax_rate >= 0 AND tax_rate <= 100)`) — snapshot dari `purchase_orders.tax_rate`.
  * `subtotal` (`decimal(15,2)`, `CHECK (subtotal >= 0)`) — **dihitung dari item GR yang ditautkan × `po_item.unit_price`** (bukan total PO).
  * `tax_amount` (`decimal(15,2)`, `CHECK (tax_amount >= 0)`) — `round(subtotal * tax_rate / 100, 2)`.
  * `grand_total` (`decimal(15,2)`, `CHECK (grand_total = subtotal + tax_amount)`)
  * `paid_amount` (`decimal(15,2)`, default `0.00`, `CHECK (paid_amount >= 0 AND paid_amount <= grand_total)`)
  * `status` (`string(30)`, enum `App\Enums\SupplierInvoiceStatus`: `draft`, `unpaid`, `partially_paid`, `paid`, `cancelled`, `void`) — *status `Overdue` **bukan** enum DB, dihitung dinamis*.
  * `notes` (`text`, opsional)
  * `created_by` (`foreignId` → `users.id`, `restrictOnDelete()`)
  * `posted_by` (`nullable foreignId` → `users.id`, `restrictOnDelete()`), `posted_at` (`nullable timestamp`)
  * `cancelled_by` (`nullable foreignId` → `users.id`, `restrictOnDelete()`), `cancelled_at` (`nullable timestamp`), `cancellation_reason` (`nullable text`)
  * `voided_by` (`nullable foreignId` → `users.id`, `restrictOnDelete()`), `voided_at` (`nullable timestamp`), `void_reason` (`nullable text`)
  * `timestamps`
  * **PostgreSQL Partial Unique Index (Anti-Duplikasi Faktur Aktif):**  
    `CREATE UNIQUE INDEX supplier_invoices_active_supplier_number_unique ON supplier_invoices (supplier_id, LOWER(supplier_invoice_number)) WHERE status NOT IN ('cancelled', 'void');`
  * **Indexes:** index `(status, due_date)`, index `purchase_order_id`, index `invoice_date`.

* **`supplier_invoice_goods_receipts` (Pivot Klaim GR *Anti-Double-Billing* + Audit Histori Utuh):**
  * `id` (`bigIncrements` PK)
  * `supplier_invoice_id` (`foreignId` → `supplier_invoices.id`, `cascadeOnDelete()`)
  * `goods_receipt_id` (`foreignId` → `goods_receipts.id`, `restrictOnDelete()`)
  * `is_active_claim` (`boolean`, default `true`)
  * `timestamps`
  * **Unique Constraint 1:** `UNIQUE (supplier_invoice_id, goods_receipt_id)` (mencegah 1 GR dicantumkan 2× di invoice yang sama).
  * **Unique Constraint 2 (PostgreSQL Partial Unique Index):**  
    `CREATE UNIQUE INDEX supplier_invoice_goods_receipts_active_gr_unique ON supplier_invoice_goods_receipts (goods_receipt_id) WHERE is_active_claim = true;`
  * **Siklus Klaim Pivot:**
    * `Create Draft`: menyisipkan baris dengan `is_active_claim = true` sehingga GR langsung terkunci dari `Draft` invoice lain.
    * `Update Draft`: boleh menyinkronkan ulang (menambah/menghapus) baris pivot milik invoice `Draft` tersebut.
    * `Cancel Draft` / `Void Unpaid`: **jangan menghapus baris pivot**; ubah `is_active_claim = false` agar GR langsung bebas ditagihkan ulang sementara bukti historis GR pada invoice `Cancelled`/`Void` tetap utuh selamanya.

* **`supplier_invoice_items` (Agregasi 1 Baris per SKU / PO Item):**
  * `id` (`bigIncrements` PK)
  * `supplier_invoice_id` (`foreignId` → `supplier_invoices.id`, `cascadeOnDelete()`)
  * `purchase_order_item_id` (`foreignId` → `purchase_order_items.id`, `restrictOnDelete()`)
  * `product_id` (`foreignId` → `products.id`, `restrictOnDelete()`)
  * `quantity` (`integer`, `CHECK (quantity > 0)`) — agregasi `SUM(goods_receipt_items.quantity)` dari seluruh GR yang tertaut pada invoice ini untuk `purchase_order_item_id` terkait.
  * `unit_price` (`decimal(15,2)`, `CHECK (unit_price > 0)`) — **dikunci ketat mengikuti `purchase_order_items.unit_price`** (DPP, tanpa PPV).
  * `line_total` (`decimal(15,2)`, `CHECK (line_total > 0)`) — `quantity * unit_price`.
  * `timestamps`
  * **Unique Constraint:** `UNIQUE (supplier_invoice_id, purchase_order_item_id)`. *(Rincian kuantitas per masing-masing surat jalan tetap dapat ditelusuri langsung lewat pivot `supplier_invoice_goods_receipts` → `goods_receipt_items`. Karena `unit_price > 0` dikunci dari hulu pada `purchase_order_items`, `grand_total` `Supplier Invoice` dijamin `> 0` pada `Store`/`Update`/`Post`.)*

#### B. Cakupan Akses (*Company-Wide AP*), `is_overdue` & `balance_due`
* **Akses *Company-Wide*:** Seluruh endpoint `supplier-invoices.*` (termasuk perhitungan 3 KPI AP) bersifat **lintas gudang / company-wide** — murni dikontrol oleh RBAC permission dan **tidak** difilter `accessibleWarehouseIds()`, karena pengelolaan utang usaha dilakukan terpusat per supplier oleh `Finance`.
* `balance_due = grand_total - paid_amount`
* `is_overdue = in_array(status, ['unpaid', 'partially_paid']) && due_date < CURRENT_DATE`
* Tidak pernah disimpan sebagai nilai status statis di database agar tidak memerlukan cron job dan tidak pernah basi melewati tengah malam.

#### C. UI Halaman Index `/procurement/supplier-invoices` (Selaras Pola `/inventory/stocks`)
* **3 Kartu Ringkasan KPI AP** (mengikuti filter `supplier_id` bila dipilih, dihitung dari seluruh invoice berstatus `unpaid` & `partially_paid`):
  1. **Outstanding AP (IDR):** `SUM(grand_total - paid_amount)`
  2. **Overdue AP (IDR):** `SUM(grand_total - paid_amount) WHERE due_date < CURRENT_DATE`
  3. **Overdue Invoices Count:** `COUNT(*) WHERE due_date < CURRENT_DATE`
* **Filter:** `search` (`LOWER(...) LIKE ?` pada `invoice_number`, `supplier_invoice_number`, `po_number`, nama supplier), `supplier_id`, `status` (`all` | `draft` | `unpaid` | `partially_paid` | `overdue` [dinamis] | `paid` | `cancelled` | `void`), `date_from` & `date_to` (`date_format:Y-m-d` pada `invoice_date`).
* **Pagination:** 15 baris/halaman dengan `TablePagination` & `withQueryString()`.

#### D. Endpoint Supplier Invoices
| Endpoint | Permission | Status Asal → Tujuan | Aturan Kunci |
| :--- | :--- | :--- | :--- |
| `GET /procurement/supplier-invoices` | `supplier-invoices.view` | — | Daftar terpaginasi + 3 KPI AP + filter `overdue` dinamis. |
| `GET /procurement/supplier-invoices/create` & `POST /procurement/supplier-invoices` | `supplier-invoices.create` | → `draft` | Mendukung prefill `?purchase_order_id=...`. Wajib pilih ≥1 GR berstatus `posted` yang belum memiliki `is_active_claim = true` dari PO yang sama (termasuk PO berstatus `closed` yang masih punya GR `posted` belum ditagihkan). `supplier_invoice_number` divalidasi unik case-insensitive pada invoice aktif. `due_date` default `invoice_date + po.payment_terms_days`, boleh diubah selama `>= invoice_date`. Server membangun agregasi `supplier_invoice_items`, `subtotal`, `tax_amount`, `grand_total`. |
| `GET /procurement/supplier-invoices/{supplierInvoice}` | `supplier-invoices.view` | — | Menampilkan header, badge `Overdue` dinamis, ringkasan `subtotal`/`tax_amount`/`grand_total`/`paid_amount`/`balance_due`, tabel item agregasi per SKU, tabel *Linked Goods Receipts* (surat jalan), panel *Payment History*, modal *Record Payment*, serta tombol aksi sesuai izin. |
| `GET /procurement/supplier-invoices/{supplierInvoice}/edit` & `PUT /procurement/supplier-invoices/{supplierInvoice}` | `supplier-invoices.create` | `draft` → `draft` | Hanya saat `draft`. Sync pivot GR di bawah **Canonical Lock Order** dan bangun ulang agregasi item & total. |
| `POST /procurement/supplier-invoices/{supplierInvoice}/cancel` | `supplier-invoices.create` | `draft` → `cancelled` | Set `is_active_claim = false` pada pivot (baris pivot tetap disimpan). `cancellation_reason` opsional. |
| `POST /procurement/supplier-invoices/{supplierInvoice}/post` | `supplier-invoices.post` | `draft` → `unpaid` | Lock PO → GR → Invoice; verifikasi seluruh GR tertaut masih `posted` & `is_active_claim = true`, `supplier_invoice_number` tetap unik aktif; ubah status ke `unpaid`. |
| `POST /procurement/supplier-invoices/{supplierInvoice}/void` | `supplier-invoices.void` | `unpaid` → `void` | **Wajib** `status === 'unpaid'` dan `paid_amount == 0.00` (ditolak `422` bila sudah ada pembayaran aktif; pembayaran harus di-void lebih dahulu). Wajib `void_reason` (`required\|string\|max:500`). Set `is_active_claim = false` pada pivot sehingga GR bebas kembali. |

---

### 3.6 AP Payments & Register Pembayaran (`/procurement/supplier-payments`)

#### A. Struktur Data `supplier_invoice_payments`
| Kolom | Tipe & Batasan | Keterangan |
| :--- | :--- | :--- |
| `id` | `bigIncrements` PK | Primary key. |
| `payment_number` | `string(40)`, wajib, unik | Auto-generated `PAY-YYYYMMDD-XXXX`. |
| `supplier_invoice_id` | `foreignId` → `supplier_invoices.id`, `restrictOnDelete()` | Faktur supplier yang dibayar. |
| `payment_date` | `date`, wajib | Tanggal realisasi pembayaran. |
| `amount` | `decimal(15,2)`, `CHECK (amount > 0)` | Nominal pembayaran (IDR). |
| `payment_method` | `string(30)`, wajib | Enum `App\Enums\PaymentMethod`: `bank_transfer`, `cash`, `giro`, `cheque`. |
| `reference_number` | `nullable string(100)` | Nomor referensi transfer / giro / cek. |
| `notes` | `nullable text` | Catatan pembayaran. |
| `status` | `string(20)`, default `'posted'` | Enum `App\Enums\SupplierPaymentStatus`: `posted`, `void`. |
| `created_by` | `foreignId` → `users.id`, `restrictOnDelete()` | User pencatat pembayaran. |
| `voided_by` | `nullable foreignId` → `users.id`, `restrictOnDelete()` | User pembatal pembayaran. |
| `voided_at` | `nullable timestamp` | Waktu pembatalan. |
| `void_reason` | `nullable text` | Alasan pembatalan (wajib saat `Void`). |
| `created_at`, `updated_at` | `timestamps` | Tanpa `deleted_at`. |

* **Indexes:** index `(supplier_invoice_id, status)`, index `payment_date`.
* **No Edit / No Delete:** Tidak ada endpoint `PUT`/`PATCH`/`DELETE` untuk `supplier_invoice_payments`. Koreksi salah input wajib melalui **`Void Payment`**.

#### B. Cakupan Akses (*Company-Wide AP*), Endpoint & Transaksi Atomik Pembayaran
Seluruh endpoint `supplier-payments.*` bersifat **company-wide** (murni berbasis RBAC permission, **tidak** difilter `accessibleWarehouseIds()`).

| Endpoint | Permission | Aturan Bisnis & Penguncian Atomik |
| :--- | :--- | :--- |
| `GET /procurement/supplier-payments` | `supplier-payments.view` | Register pembayaran AP lintas faktur, pagination 15/halaman; filter `search` (`payment_number`, `invoice_number`, `supplier_invoice_number`, `reference_number`, nama supplier), `supplier_id`, `payment_method`, `status` (`all`/`posted`/`void`), `date_from`/`date_to` (`payment_date`). |
| `POST /procurement/supplier-invoices/{supplierInvoice}/payments` | `supplier-payments.create` | Berjalan dalam `DB::transaction` dengan `lockForUpdate()` pada `supplier_invoices`. Menolak (`422`) bila invoice bukan `unpaid`/`partially_paid` atau `amount > (grand_total - paid_amount)`. Membuat baris `posted`, menghitung ulang `paid_amount = SUM(amount) WHERE status = 'posted'`, dan memperbarui status invoice (`paid` bila `paid_amount == grand_total`, selainnya `partially_paid`). |
| `POST /procurement/supplier-payments/{supplierPayment}/void` | `supplier-payments.void` | Berjalan dalam `DB::transaction` dengan `lockForUpdate()` pada `supplier_invoices` **terlebih dahulu**, lalu `supplier_invoice_payments` (menjaga urutan lock seragam dengan `recordPayment`). Wajib `payment.status === 'posted'` dan `void_reason` (`required\|string\|max:500`). Mengubah status pembayaran menjadi `void`, menghitung ulang `paid_amount` invoice dari baris `posted` tersisa, dan memundurkan status invoice ke `partially_paid` (bila `> 0`) atau `unpaid` (bila `== 0`). |

---

### 3.7 Integrasi Sidebar, Audit Log Forensik & Portfolio Demo Seeder (`ProcurementSeeder`)
1. **Domain Route (`routes/procurement.php`):** Didaftarkan di `bootstrap/app.php` dengan middleware `['web', 'auth']`, prefix `'procurement'`, dan name prefix `'procurement.'`, sejajar dengan `routes/admin.php`, `routes/master.php`, dan `routes/inventory.php`.
2. **Sidebar (`AppSidebar.vue`):** Menambahkan seksi navigasi **Procurement** (urutan: *Platform* → *Inventory* → *Procurement* → *Master Data* → *Administration*, disembunyikan otomatis bila user tidak memiliki satu pun permission `*.view` Procurement) berisi 4 menu sesuai permission:
   * `Purchase Orders` (`purchase-orders.view`)
   * `Goods Receipts` (`goods-receipts.view`)
   * `Supplier Invoices` (`supplier-invoices.view`)
   * `Supplier Payments` (`supplier-payments.view`)
3. **Audit Log Forensik (`AuditLogger` & `AuditLogController`):**
   * `AuditLogController::CATEGORIES` diperluas menjadi **16 kategori** dengan menambahkan: `'PurchaseOrder'`, `'GoodsReceipt'`, `'SupplierInvoice'`, dan `'SupplierInvoicePayment'`.
   * Peristiwa yang dicatat via `AuditLogger::record(...)` (otomatis menyimpan `ip_address` & `user_agent`):
     * `PurchaseOrder`: `created`, `updated`, `submitted`, `approved`, `rejected`, `cancelled_draft`, `cancelled`, `closed` (beserta `po_number`, `supplier`, `warehouse`, `grand_total`, serta alasan bila ada).
     * `GoodsReceipt`: `created`, `updated`, `cancelled_draft`, `posted`, `cancelled_posted` (beserta `receipt_number`, `po_number`, `warehouse`, `items_count`, `cancellation_reason`).
     * `SupplierInvoice`: `created`, `updated`, `cancelled_draft`, `posted`, `voided` (beserta `invoice_number`, `supplier_invoice_number`, `po_number`, `linked_gr_numbers`, `grand_total`, `void_reason`).
     * `SupplierInvoicePayment`: `created`, `voided` (beserta `payment_number`, `invoice_number`, `amount`, `payment_method`, `void_reason`).
4. **Portfolio Demo Seeder (`ProcurementSeeder` dipanggil dari `DatabaseSeeder` setelah `InventorySeeder`):**
   Seluruh transaksi dijalankan secara idempoten melalui service (`GoodsReceiptService` → `StockLedgerService` dan `SupplierInvoiceService`) sehingga saldo stok, Kartu Stok, status PO/GR, dan AP 100% sinkron:
   * **PO-1 (`Received` + `Paid` Invoice):** `SUP-001` (`WH-JKT-01`, PPN `11%`, `payment_terms_days = 30`) → 1 GR `Posted` penuh → 1 `Supplier Invoice` `Posted` → 1 `AP Payment` pelunasan penuh (`Paid`).
   * **PO-2 (`Partially Received` + 2 GR `Posted`):** `SUP-002` (`WH-SBY-01`, PPN `11%`, `payment_terms_days = 14`):
     * GR-1 `Posted` ditagihkan ke `Supplier Invoice` yang sudah lewat jatuh tempo (`due_date < hari ini`) dan baru dibayar 40% → **mendemonstrasikan `Partially Paid` + badge `Overdue` dinamis + KPI *Overdue AP***.
     * GR-2 `Posted` dibiarkan **Unbilled** → siap diuji `Create Supplier Invoice` (3-Way Matching) maupun `Cancel Posted GR` oleh Manager.
   * **PO-3 (`Approved`, `received_qty = 0`):** `SUP-003` (`WH-JKT-01`, PPN `11%`) → siap diuji `Create Goods Receipt` (termasuk partial) atau `Cancel PO`.
   * **PO-4 (`Pending Approval`):** Dibuat oleh `purchasing@titanium-erp.test` → siap diuji `Approve` atau `Reject` oleh `Operational Manager`.
   * **PO-5 (`Closed Short` + `Unpaid` Invoice):** `SUP-001` (`WH-JKT-01`, PPN `0%` non-PKP demo) → 1 GR `Posted` parsial, sisa ditutup via `Close Short`, dan GR lama tersebut sudah dibuatkan `Supplier Invoice` berstatus `Unpaid` (siap diuji `Record Payment` atau `Void Invoice`).
   * **PO-6 (`Draft`):** Dibuat oleh `purchasing@titanium-erp.test` → siap diuji edit, `Submit`, atau `Cancel Draft`.

---

## 4. Batasan Teknis (*Constraints*) & Pendekatan Arsitektur

### 4.1 Constraints
* **Tech Stack:** PHP 8.2+, Laravel 12, PostgreSQL, Inertia.js v2 (`@inertiajs/vue3`), Vue 3 `<script setup lang="ts">`, TypeScript, Tailwind CSS v3 + Radix-Vue (`resources/js/components/ui/*`), Lucide icons, Ziggy `route()`, dan PHPUnit 11.5 (`RefreshDatabase`).
* **Bahasa UI & Kode:** Seluruh teks UI, label status, pesan validasi, nama route, kode, dan test menggunakan **Bahasa Inggris bisnis yang konsisten**.
* **Keamanan Backend:** Seluruh route `/procurement/*` diproteksi middleware `auth` + `permission:<resource>.<action>` serta pengecekan `canAccessWarehouse()` pada PO dan GR agar manipulasi HTTP langsung selalu mengembalikan `403` atau `422`.
* **Kompatibilitas PostgreSQL:** Pencarian case-insensitive memakai `LOWER(...) LIKE ?`, filter tanggal divalidasi ketat `date_format:Y-m-d`, anti-double-billing & anti-duplikasi faktur ditegakkan dengan *partial unique index* PostgreSQL, `lockForUpdate()` menjaga atomisitas concurrency, dan seluruh angka uang memakai `decimal(15,2)`.

### 4.2 Approaches Considered (Pilihan Pendekatan yang Dipertimbangkan)

1. **Pendekatan 1: *3 Dedicated Domain Services* + Pivot Klaim GR dengan *Partial Unique Index* + `routes/procurement.php` & Halaman Penuh + Register `Supplier Payments` *(Dipilih)***
   * **Gambaran:** Memecah logika P2P ke `PurchaseOrderService`, `GoodsReceiptService` (memanggil `StockLedgerService`), dan `SupplierInvoiceService` dengan *Canonical Lock Order* tunggal. Klaim GR dikunci melalui pivot `supplier_invoice_goods_receipts` (`UNIQUE (supplier_invoice_id, goods_receipt_id)` + *partial unique index* `UNIQUE (goods_receipt_id) WHERE is_active_claim = true`). Domain `routes/procurement.php` menyediakan halaman penuh `Index`/`Create`/`Edit`/`Show` untuk PO, GR, dan `Supplier Invoice`, ditambah halaman register `/procurement/supplier-payments`.
   * **Trade-off & Alasan Dipilih:** Menambah 1 tabel pivot dan 1 halaman register pembayaran dibanding model minimal, tetapi menegakkan *anti-double-billing* sampai level database PostgreSQL, menjaga bukti histori GR pada invoice `Cancelled`/`Void` secara utuh, menjaga tiap service ramping dan mudah diuji TDD, serta menyambung mulus dengan deep-link Kartu Stok Modul 3.

2. **Pendekatan 2: *Single `ProcurementService`* + Nullable FK `goods_receipts.supplier_invoice_id` (Tanpa Pivot & Tanpa Register `Supplier Payments`) *(Tidak Dipilih)***
   * **Trade-off:** Lebih sedikit tabel dan 1 halaman Vue lebih sedikit, namun men-`NULL`-kan FK saat invoice `Cancelled`/`Void` menghapus jejak audit historis GR mana yang pernah diklaim invoice batal tersebut, satu service besar cepat padat, dan Finance kehilangan tampilan terpusat seluruh pembayaran keluar lintas faktur.

3. **Pendekatan 3: *Event-Driven P2P* (Domain Events & Listeners) + *Tabbed Procurement Hub* *(Tidak Dipilih)***
   * **Trade-off:** Terlihat *decoupled*, tetapi menyembunyikan batas `DB::transaction` dan urutan `lockForUpdate()` (rawan deadlock & efek samping tak disengaja saat seeding/test), serta UI ber-tab terasa sempit untuk dokumen multi-SKU dan memutus pola URL detail dokumen Modul 3.

---

## 5. Keputusan yang Dikunci vs Builder Calls vs Ruang Keputusan Implementer

### 5.1 Keputusan yang Sudah Dikunci Bersama
* **Penamaan & Model AP (Opsi A):** Menggunakan **`Supplier Invoice`** (sejajar `Sales Invoice` di Modul 5) dengan siklus `Draft` → `Unpaid` → `Partially Paid` → `Paid` (`Cancelled` dari `Draft`; `Void` hanya bila `paid_amount = 0`). Status `Overdue` dihitung dinamis.
* **Penerimaan & Penutupan PO (Opsi 2A):** Mendukung *Partial Goods Receipt* + `Cancel PO` (`Approved` dengan `received_qty = 0`, wajib alasan) + `Close Short` (`Partially Received`, wajib alasan; GR baru diblokir, GR lama `Posted` tetap dapat ditagihkan).
* ***Strict 3-Way Matching* & Anti-Double-Billing:** 1 `Supplier Invoice` menautkan ≥1 GR `Posted` dari PO yang sama; GR langsung terkunci sejak masuk `Draft` melalui pivot `supplier_invoice_goods_receipts` (`UNIQUE (supplier_invoice_id, goods_receipt_id)` + *partial unique index* `WHERE is_active_claim = true`). `Cancel Draft` / `Void Unpaid` mengubah `is_active_claim = false` tanpa menghapus baris pivot. `supplier_invoice_items` diagregasi 1 baris per SKU / PO item dengan `unit_price` dikunci mengikuti harga PO (tanpa PPV).
* **Snapshot `payment_terms_days` & `due_date`:** Disnapshot di PO dari master supplier; `due_date` invoice default `invoice_date + po.payment_terms_days` (mendukung `0` hari / COD) dan boleh disesuaikan Finance saat `Draft` selama `due_date >= invoice_date`.
* **Pemisahan PPN:** `tax_rate decimal(5,2)` rentang `0.00–100.00` (default `11.00%`); HPP di `StockLedgerService` memakai harga bersih sebelum PPN (DPP), sedangkan `grand_total` `Supplier Invoice` = `subtotal (item GR tertaut × po.unit_price) + tax_amount`.
* **Unik Faktur & Anti-Overpayment:** PostgreSQL partial unique index pada `(supplier_id, LOWER(supplier_invoice_number)) WHERE status NOT IN ('cancelled', 'void')`; pembayaran AP memakai `DB::transaction` + `lockForUpdate()`.
* **Approval PO Tanpa Threshold:** *Maker-Checker* praktis konsisten Modul 3 (`Purchasing` tanpa `approve`; `Operational Manager` / `Super Admin` boleh approve PO staf maupun PO darurat sendiri).
* **`Void Payment`:** Tidak ada edit/delete pada `supplier_invoice_payments`, namun wajib tersedia fitur `Void Payment` (`supplier-payments.void`, wajib `void_reason`) yang menghitung ulang `paid_amount` dan status invoice secara atomik.
* **`Cancel Posted GR` Khusus Manager (Opsi 3B) + *True Cost Reversal* (1A):** `goods-receipts.cancel-posted` dengan 4 syarat ketat (`gr.status === 'posted'`, `po.status !== 'closed'`, belum diklaim invoice aktif, serta `cancellation_reason` wajib). Jurnal `goods_receipt_cancel_out` mencatat `unit_cost = goods_receipt_items.unit_cost` asli dan menghitung ulang `average_cost_after` secara terbalik (tolak `422` bila `qty_baru < 0` atau `new_total_value < 0`; bila `qty_baru === 0`, pertahankan `average_cost` terakhir sesuai Modul 3).
* **AP Bersifat *Company-Wide* (2A):** Seluruh endpoint `supplier-invoices.*` (termasuk 3 KPI AP) dan `supplier-payments.*` murni berbasis RBAC permission (tidak difilter `accessibleWarehouseIds()`), sementara aturan visibilitas PO pasca-approval tetap berlaku untuk user ter-scope tanpa `purchase-orders.create`/`approve`.
* **Harga Wajib `> 0` dari Hulu (3A):** `CHECK (unit_price > 0)` pada `purchase_order_items` (menjamin `unit_cost > 0` pada GR serta `unit_price > 0` dan `grand_total > 0` pada `Supplier Invoice`), sekaligus mencegah kesalahan input harga nol yang dapat menjatuhkan *Moving Average Cost* gudang maupun menimbulkan faktur nol rupiah.
* **Pendekatan Arsitektur & Pengaman Integrasi:** **Pendekatan 1** + *Canonical Lock Order* konsisten (`PO → PO items → GR → Invoice → Inventory Stocks`), 3 KPI AP + filter `Overdue` di `/procurement/supplier-invoices`, perluasan `AuditLogController::CATEGORIES`, dan deep-link Kartu Stok untuk `reference_type = 'goods_receipt'` ke `/procurement/goods-receipts/{id}`.

### 5.2 Daftar Keputusan Default oleh Builder (*Builder Calls — Dapat Dikoreksi*)
1. **Normalisasi *Case-Insensitive* Nomor Faktur Supplier:** Partial unique index PostgreSQL memakai `LOWER(supplier_invoice_number)` agar variasi kapitalisasi seperti `"INV/001"` dan `"inv/001"` tidak dapat lolos sebagai dua faktur berbeda.
2. **Pemisahan Endpoint `cancel-draft` vs `cancel` pada PO:** `POST .../cancel-draft` diproteksi `purchase-orders.create`, sedangkan `POST .../cancel` (`Approved` dengan `received_qty = 0`) diproteksi `purchase-orders.cancel` agar middleware route bersih tanpa percabangan izin di controller.
3. **Blokir `Cancel PO` / `Close Short` Saat Ada GR `Draft`:** Kedua aksi ditolak (`422`) bila masih terdapat `Goods Receipt` berstatus `draft` pada PO terkait untuk mencegah dokumen draft yatim yang tidak dapat diposting.
4. **Penempatan Permission `cancel`, `close`, & `void` Default:** `purchase-orders.cancel` dan `purchase-orders.close` diberikan kepada `Purchasing` dan `Operational Manager`; `supplier-invoices.void` kepada `Finance`; `supplier-payments.void` kepada `Finance` dan `Operational Manager` (semua tetap dapat diubah *Super Admin* melalui `/admin/roles`).
5. **Visibilitas PO untuk Staf `Warehouse` Ter-Scope:** Pengguna yang hanya memiliki `purchase-orders.view` tanpa izin `create`/`approve` hanya melihat PO pada gudang miliknya dengan status `approved`, `partially_received`, `received`, atau `closed` (draft/pengajuan/penolakan internal Purchasing disembunyikan).
6. **Daftar Metode Pembayaran & Filter Tanggal Invoice:** Enum `PaymentMethod` berisi `bank_transfer`, `cash`, `giro`, dan `cheque`; filter rentang tanggal pada `/procurement/supplier-invoices` menyaring kolom `invoice_date`.
7. **Urutan Sidebar & Pagination:** Menu **Procurement** ditempatkan di antara **Inventory** dan **Master Data** (*Platform* → *Inventory* → *Procurement* → *Master Data* → *Administration*) dengan pagination standar 15 baris/halaman konsisten Modul 1–3.
8. **Penyelesaian Dokumen Pasca-Nonaktif Master Data:** Setelah PO berstatus `Approved`, `Post Goods Receipt` dan `Create/Post Supplier Invoice` tetap diizinkan meskipun master `Supplier` atau `Product` terkait belakangan dinonaktifkan, agar barang fisik yang terlanjur dikirim dan kewajiban utang tetap dapat diselesaikan tanpa tersangkut.

### 5.3 Diserahkan kepada Implementer (*Left to the Builder*)
* Detail tata letak komponen form dinamis baris SKU (PO/GR/Invoice), modal *Record Payment* dan *Void* / *Cancel* / *Close Short*, pemilihan ikon Lucide per menu, dan desain warna badge status.
* Pemecahan class pendukung internal (misal `FormRequest`, `Resource/DTO` inertia props, *enum helper labels*), struktur file migrasi & factory, serta urutan task TDD selama seluruh skema tabel, *partial unique index*, *Canonical Lock Order*, permission, audit log, deep-link Kartu Stok, dan aturan bisnis pada spesifikasi ini terpenuhi 100%.
