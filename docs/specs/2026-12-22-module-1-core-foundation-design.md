# Titanium ERP — Peta Produk Induk & PRD Modul 1: Core Foundation, RBAC & Audit Log

**Tanggal:** 2026-12-22  
**Status:** Approved  
**Studi Kasus Bisnis:** Perusahaan Distribusi / Trading B2B Multi-Gudang (*PT Titanium Jaya Distribusi*)  
**Model Sistem:** Single-Company Internal ERP (Non-SaaS, Multi-Gudang)

---

## 1. Visi Produk & Peta Induk MVP (Master Product Context)

### 1.1 Tujuan & Latar Belakang (*Intent & Why*)
Titanium ERP dibangun sebagai proyek portofolio kelas *production* sekaligus sarana pembelajaran *software engineering* ERP dari nol hingga selesai. Alih-alih membuat aplikasi "ERP generik" yang hanya berisi CRUD tabel dangkal, sistem ini memodelkan operasional nyata **Perusahaan Distribusi / Trading B2B Multi-Gudang** yang membeli barang dari *Supplier*, menyimpan dan memindahkan stok lintas *Gudang*, serta menjual barang ke *Customer* dengan kontrol persetujuan (*approval*), batas piutang, dan jejak audit ketat.

### 1.2 Peta Urutan 5 Modul MVP (*Sub-Project Roadmap*)
Setiap modul dirancang, dibuatkan PRD/spesifikasi, direncanakan, dan diimplementasikan sampai tuntas secara berurutan satu per satu:

1. **Modul 1 — Core Foundation, RBAC, Company Profile & Audit Log *(Fokus Dokumen Ini)***  
   Penguncian akses internal, manajemen akun staf + pengingat ganti password sementara & reset password mandiri via SMTP, 6 peran standar distribusi dengan kontrol izin (*permission*), profil identitas perusahaan, rekam jejak aktivitas (*audit log* + IP/User-Agent), dan *demo seeder* siap pamer.
2. **Modul 2 — Master Data & Katalog**  
   Master Gudang (+ penugasan staf ke gudang tertentu), Kategori, Satuan (*Unit of Measure*), Katalog Produk (SKU, harga referensi, stok minimum), serta Master *Supplier* & *Customer* (termasuk plafon kredit & jatuh tempo).
3. **Modul 3 — Inventory & Kartu Stok (*Stock Ledger*)**  
   Saldo stok per gudang, Mutasi/Transfer Barang antar Gudang, *Stock Opname* (penyesuaian selisih fisik), dan Kartu Stok yang bersifat *append-only / immutable*.
4. **Modul 4 — Pembelian (*Procure-to-Pay*)**  
   *Purchase Order (PO)* $\rightarrow$ *Approval Manager* $\rightarrow$ Penerimaan Barang di Gudang (*Goods Receipt*, otomatis menambah stok) $\rightarrow$ Pencatatan Hutang Supplier (*Accounts Payable*).
5. **Modul 5 — Penjualan (*Order-to-Cash*) & Dashboard Eksekutif**  
   *Sales Order (SO)* + validasi stok & plafon kredit $\rightarrow$ Surat Jalan (*Delivery Order*, otomatis memotong stok) $\rightarrow$ *Sales Invoice* & Pembayaran Piutang (*Accounts Receivable*) + Dashboard ringkasan operasional.

### 1.3 Global Non-Goals & Anti-Goals
* **Global Non-Goals (Sengaja Tidak Dibuat di MVP):**
  * Bukan aplikasi SaaS *multi-tenant* (tidak ada registrasi perusahaan baru, isolasi *tenant*, atau sistem *subscription billing*).
  * Tidak mencakup modul HR / Absensi / *Payroll* karyawan.
  * Tidak mencakup Akuntansi Buku Besar penuh (*Full Double-Entry General Ledger*, Neraca, Laba-Rugi akuntansi)—pencatatan finansial di MVP dibatasi pada kontrol operasional Hutang Supplier (AP), Piutang Customer (AR), dan nilai stok.
  * Tidak mencakup layar kasir ritel (*Point of Sale* / POS *barcode scanner* toko eceran).
* **Anti-Goals (Kondisi Gagal Meskipun Kode Jalan):**
  * Aplikasi terasa seperti kumpulan CRUD tutorial tanpa aturan integritas bisnis.
  * Data historis rusak atau jejak audit hilang karena adanya fitur *hard-delete* pada akun staf atau dokumen transaksi.
  * Proyek berhenti di tengah jalan karena ruang lingkup membengkak (*scope creep*) di luar 5 modul MVP.

---

## 2. Ruang Lingkup PRD Modul 1: Core Foundation, RBAC & Audit Log

### 2.1 Goals Modul 1
1. **Mengunci Gerbang Autentikasi Internal:** Menutup pendaftaran publik (`/register`) dan menutup fitur hapus akun mandiri agar sistem murni menjadi aplikasi internal perusahaan.
2. **Manajemen Siklus Hidup Staf:** Memungkinkan *Super Admin* mendaftarkan staf baru menggunakan password sementara (dilengkapi *banner* pengingat ganti password tanpa menghambat akses kerja), mendukung reset password mandiri via email (SMTP) maupun reset darurat oleh Admin, serta menonaktifkan akses staf yang *resign* tanpa menghapus datanya.
3. **Kontrol Hak Akses Berbasis Peran (RBAC):** Menyediakan 6 peran operasional distribusi siap pakai beserta antarmuka UI untuk mengatur matriks *permission* dan menyembunyikan menu/aksi yang tidak diizinkan.
4. **Identitas Perusahaan Terpusat:** Menyediakan pengaturan *Company Profile* (nama PT, logo, alamat, kontak, NPWP) yang tampil pada identitas aplikasi dan siap dipakai untuk kop dokumen cetak pada Modul 4–5.
5. **Jejak Audit (*Audit Trail*) Transparan:** Mencatat secara otomatis siapa mengubah data apa (*sebelum vs sesudah*) beserta kejadian login/keamanan penting, lengkap dengan halaman pemantauan *read-only* bagi *Super Admin* dan *Operational Manager*.
6. **Kemudahan Demo Portofolio:** Menyediakan *seeder* satu perintah yang langsung menyiapkan profil perusahaan realistis beserta akun contoh untuk seluruh skenario peran dan status staf.

### 2.2 Non-Goals Modul 1
* **Penugasan Staf ke Gudang Spesifik (*Warehouse Scoping*):** Ditunda ke **Modul 2** saat tabel dan modul Master Gudang (`warehouses`) dibuat.
* **Undangan Pendaftaran Staf Baru via Email:** Pendaftaran akun staf baru tetap dibuat langsung oleh *Super Admin* dengan password sementara (bukan sistem kirim undangan registrasi via email), sedangkan fitur *Forgot Password* mandiri menggunakan pengiriman email (SMTP / Mailer Laravel).
* **Pembuatan Nama Permission Baru via UI *(Keputusan Builder)*:** Daftar *permission* didefinisikan melalui kode/seeder sistem karena setiap *permission* terikat langsung dengan proteksi di kode *route/controller*. Melalui UI, *Super Admin* dapat membuat/mengedit *Role* dan memilih *permission* mana saja yang diberikan ke *Role* tersebut.
* **Autentikasi Dua Faktor (2FA / OTP) & SSO OAuth:** Di luar cakupan MVP.

---

## 3. Peran Pengguna (*User Personas*) & Matriks Hak Akses Modul 1

### 3.1 Daftar 6 Role Standar Sistem
Keenam role di bawah ini otomatis tersedia sejak instalasi awal dan ditandai sebagai **System Roles** (namanya tidak dapat diubah dan role-nya tidak dapat dihapus agar integritas alur bisnis modul berikutnya terjaga):

| Nama Role | Deskripsi Peran Bisnis | Hak Akses Default di Modul 1 |
| :--- | :--- | :--- |
| `Super Admin` | Pemilik sistem / IT Administrator tertinggi | Akses penuh ke seluruh fitur (`Gate::before`), satu-satunya role yang terkunci penuh (tidak bisa dicabut permission-nya). |
| `Operational Manager` | Manajer operasional & *approver* transaksi | Dashboard, Lihat Daftar Staf (`users.view`), Lihat Role (`roles.view`), Lihat Profil Perusahaan (`company-profile.view`), Lihat Audit Log (`audit-logs.view`). |
| `Purchasing` | Staf pengadaan barang ke supplier | Dashboard & Pengaturan Profil/Password Pribadi. |
| `Warehouse` | Kepala / Admin operasional gudang | Dashboard & Pengaturan Profil/Password Pribadi. |
| `Sales` | Staf penjualan & pembuat pesanan | Dashboard & Pengaturan Profil/Password Pribadi. |
| `Finance` | Staf penagihan, piutang & pembayaran | Dashboard, Lihat Profil Perusahaan (`company-profile.view`), & Pengaturan Profil/Password Pribadi. |

> **Custom Roles *(Keputusan Builder)*:** Selain 6 *System Roles* di atas, *Super Admin* dapat menambahkan *Custom Role* baru (misalnya `Junior Sales` atau `Auditor Eksternal`), mengatur kombinasi *permission*-nya, dan menghapus *Custom Role* tersebut **selama** tidak ada satu pun user (aktif maupun nonaktif) yang sedang memegang role tersebut.

### 3.2 Daftar Permission Modul 1
Menggunakan format penamaan `<resource>.<action>` yang akan diteruskan secara konsisten ke Modul 2–5:

* **Users (Manajemen Staf):**
  * `users.view` — Melihat daftar dan detail akun staf.
  * `users.create` — Menambahkan akun staf baru.
  * `users.update` — Mengubah profil/role staf, mereset password sementara, dan mengubah status Aktif/Nonaktif staf.
* **Roles & Permissions:**
  * `roles.view` — Melihat daftar role beserta matriks permission-nya.
  * `roles.manage` — Membuat custom role, mengubah permission pada role (selain `Super Admin`), dan menghapus custom role yang tidak terpakai.
* **Company Profile:**
  * `company-profile.view` — Melihat halaman profil identitas perusahaan.
  * `company-profile.update` — Mengubah informasi perusahaan serta mengunggah/menghapus logo perusahaan.
* **Audit Logs:**
  * `audit-logs.view` — Melihat dan memfilter daftar serta detail perubahan pada Audit Log.

---

## 4. Spesifikasi Fungsional & Aturan Bisnis Detail

### 4.1 Penguncian Autentikasi Internal (*Auth Hardening*)
1. **Penutupan Registrasi Publik:** Route `GET /register` dan `POST /register` dihapus dari sistem. Tautan *"Sign up"* pada halaman Login dihilangkan.
2. **Halaman Utama (`/`):** *(Keputusan Builder)* Karena ini sistem ERP internal perusahaan (bukan website promosi publik), akses ke `/` langsung mengarahkan pengguna ke `/dashboard` (jika sudah login) atau `/login` (jika belum login), menggantikan halaman *Welcome* bawaan Laravel.
3. **Penghapusan Fitur "Delete Account" Mandiri:** Endpoint `DELETE /settings/profile`, method `ProfileController@destroy`, dan komponen `DeleteUser.vue` pada halaman pengaturan profil pribadi dihapus sepenuhnya. Staf tetap bisa mengubah nama, email (selama unik), tampilan tema (*light/dark mode*), dan password pribadinya sendiri.
4. **Reset Password Mandiri via SMTP & Pengaman Akun Nonaktif:**
   * Route `/forgot-password` dan `/reset-password/{token}` tetap aktif menggunakan mailer bawaan Laravel (mendukung SMTP pada server produksi maupun `log` / Mailpit saat pengembangan lokal).
   * **Proteksi Staf Nonaktif:** Permintaan tautan reset password maupun eksekusi simpan password baru dari token email **wajib ditolak** apabila akun berstatus `is_active = false`, sehingga mantan staf yang sudah dinonaktifkan tidak dapat memulihkan aksesnya lewat email.
   * Admin tetap memiliki fitur cadangan **Reset Temporary Password** di halaman Manajemen Staf apabila email staf sedang bermasalah.
5. **Penegakan Status Aktif (`is_active`):**
   * User dengan `is_active = false` ditolak saat mencoba login dengan pesan error jelas bahwa akun telah dinonaktifkan.
   * **Auto-Logout Sesi Aktif:** Sebuah middleware memeriksa `is_active` pada setiap request pengguna yang sedang login. Jika *Super Admin* menonaktifkan akun seorang staf yang kebetulan sedang aktif login, maka pada klik/request berikutnya staf tersebut langsung di-*logout* otomatis, sesinya dihapus, dan diarahkan ke `/login` dengan pesan pemberitahuan.

### 4.2 Alur Pengingat Password Sementara (*Temporary Password Reminder Banner*)
1. Setiap akun staf baru yang dibuat *Super Admin* (atau yang di-reset password sementaranya oleh Admin) otomatis memiliki status `must_change_password = true` dan `email_verified_at` terisi waktu saat itu.
2. Ketika user dengan `must_change_password = true` login:
   * User **tidak diblokir** dari halaman mana pun: ia tetap bebas bekerja mengakses seluruh fitur sesuai *Role*-nya, serta dapat *logout* dan *login* kembali di hari berikutnya menggunakan password sementara yang sama selama belum diganti.
   * Selama `must_change_password = true` (dibagikan melalui Inertia *shared props*), sistem menampilkan **Persistent Warning Banner** di bagian atas *App Layout* pada setiap halaman internal, berisi pemberitahuan bahwa akun masih memakai password sementara beserta tautan langsung menuju halaman `/settings/password`.
3. **Penyelesaian Status Password Sementara:**
   * Ketika staf memperbarui password pribadinya melalui `/settings/password` (wajib memasukkan `current_password`, minimal 8 karakter + konfirmasi, dan **password baru wajib berbeda dari `current_password`**) **atau** menyelesaikan reset password mandiri via tautan email (`/reset-password/{token}`), sistem otomatis mengubah `must_change_password = false`, menyembunyikan *banner* pengingat, dan mencatat perubahan tersebut di Audit Log.

### 4.3 Manajemen Staf Internal (`/admin/users`)
1. **Tabel Daftar Staf:** Menampilkan Nama, Email, Telepon/Jabatan singkat, Badge Role, Badge Status (`Active` / `Inactive`), status apakah masih menunggu ganti password awal, dan waktu login terakhir (`last_login_at`). Mendukung pencarian teks (nama/email), filter Role, filter Status, dan pagination (15 baris per halaman — *Keputusan Builder*).
2. **Tambah Staf Baru:**
   * Field: `Name` (wajib), `Email` (wajib, unik), `Phone` (opsional), `Position / Job Title` (opsional, teks bebas misal *"Kepala Gudang Surabaya"*), `Role` (wajib, pilih 1 Role dari dropdown — *Keputusan Builder: setiap user memegang tepat 1 Role agar batas wewenang di perusahaan distribusi jelas dan tidak tumpang tindih*), serta `Temporary Password` (wajib min. 8 karakter, dilengkapi tombol bantu *Generate Password* di UI agar Admin mudah menyalin password sementara untuk diberikan ke staf).
3. **Edit Data & Role Staf:** Mengubah nama, email, telepon, jabatan teks, dan role staf.
4. **Reset Temporary Password:** Aksi khusus pada baris/detail staf (membutuhkan `users.update`) tempat Admin memasukkan/men-generate password sementara baru untuk staf tersebut, yang otomatis mengubah `must_change_password = true`.
5. **Aktifkan / Nonaktifkan Staf & Aturan Anti-Lockout:**
   * Admin dapat mengubah status `is_active` staf (`Active` $\leftrightarrow$ `Inactive`), **tanpa ada fitur hapus user**.
   * **Aturan Anti-Lockout:**
     * Seorang user **tidak boleh** menonaktifkan akunnya sendiri.
     * Seorang user **tidak boleh** mengubah role miliknya sendiri dari `Super Admin` menjadi role lain jika ia adalah satu-satunya `Super Admin` yang berstatus `Active`.
     * Sistem menolak penonaktifan atau pencabutan role `Super Admin` apabila tindakan tersebut menyisakan **0 akun `Super Admin` aktif** di dalam database.

### 4.4 Manajemen Role & Permission (`/admin/roles`)
1. **Daftar Role:** Menampilkan nama Role, label tipe (`System` vs `Custom`), jumlah staf yang memegang role tersebut, dan ringkasan jumlah permission aktif.
2. **Matriks Permission:** Saat membuat *Custom Role* atau mengedit Role, daftar permission ditampilkan terkelompok rapi per modul/kategori (*Users, Roles, Company Profile, Audit Logs*) dengan checkbox.
3. **Aturan Proteksi:**
   * Role `Super Admin` tidak dapat diedit maupun dihapus (seluruh akses otomatis aktif).
   * Lima *System Roles* lainnya (`Operational Manager`, `Purchasing`, `Warehouse`, `Sales`, `Finance`) namanya dikunci dan tidak dapat dihapus, namun daftar checkbox *permission*-nya dapat disesuaikan oleh pengguna berizin `roles.manage`.
   * *Custom Role* dapat diubah namanya, diubah permission-nya, dan dihapus **hanya jika** jumlah user pemegang role tersebut adalah `0`.

### 4.5 Profil Perusahaan (`/admin/company-profile`)
1. Mengelola satu entitas tunggal identitas perusahaan (*singleton row*) dengan field:
   * `name` (Nama tampilan perusahaan, wajib, misal: *PT Titanium Jaya Distribusi*)
   * `tax_id` (NPWP, opsional)
   * `email` & `phone` resmi perusahaan (opsional)
   * `address` (Alamat lengkap kantor pusat, opsional)
   * `currency_code` (Read-only / dikunci `'IDR'` pada MVP)
   * `logo_path` (Opsional; unggah file gambar `jpg, jpeg, png, webp` maksimal `2 MB` yang disimpan di storage `public`, dilengkapi pratinjau dan opsi hapus logo).
2. *(Keputusan Builder)* Nama perusahaan dan logo (jika diunggah) dibagikan melalui Inertia *shared props* agar langsung muncul menggantikan nama/ikon generik starter kit pada pojok kiri atas Sidebar aplikasi.

### 4.6 Audit Log Viewer (`/admin/audit-logs`)
1. **Cakupan Pencatatan Otomatis:**
   * **Perubahan Model `User`:** Dibuat, diubah profil/status aktifnya, direset password sementaranya (hanya mencatat kejadian *"Temporary password reset"*, **dilarang keras** mencatat nilai hash maupun plaintext kolom `password` dan `remember_token`), serta perubahan Role staf (mencatat nama role lama vs role baru).
   * **Perubahan `Role` & Permission:** Role baru dibuat, role dihapus, dan sinkronisasi permission pada role (mencatat daftar permission sebelum vs sesudah diubah).
   * **Perubahan `CompanyProfile`:** Mencatat field sebelum vs sesudah diubah.
   * **Aktivitas Autentikasi:** Login berhasil (sekaligus memperbarui `last_login_at`), percobaan login pada akun nonaktif, perubahan password pribadi / penyelesaian reset password via email, dan logout.
   * **Konteks Forensik Perangkat (`ip_address` & `user_agent`):** Setiap entri Audit Log yang terjadi melalui HTTP request secara otomatis menyimpan `ip_address` dan `user_agent` pemanggil ke dalam metadata `properties` log (tanpa perlu tabel tambahan).
2. **Tampilan & Keamanan Audit Log:**
   * Bersifat **100% Read-Only** (tidak ada endpoint/tombol edit maupun hapus, bahkan untuk `Super Admin`).
   * Tabel menampilkan: Waktu (`created_at`), Pelaku (`causer`, atau `"System"` jika via seeder/CLI), Kategori/Subjek (`User`, `Role`, `CompanyProfile`, `Auth`), Event (`created`, `updated`, `deleted`, `login`, `password_reset`, dll.), Deskripsi singkat, dan tombol **View Details** yang membuka *dialog/drawer* berisi info `IP Address` & `User-Agent` beserta perbandingan nilai lama (`old`) vs nilai baru (`attributes`).
   * Filter berdasarkan: Pelaku (User), Subjek/Kategori, Event, serta Rentang Tanggal (`date_from` – `date_to`), dengan pagination.

### 4.7 Portfolio Demo Seeder (`DatabaseSeeder`)
Menjalankan `php artisan migrate:fresh --seed` wajib menghasilkan lingkungan demo yang langsung siap diuji tanpa setup tambahan:
* Data `CompanyProfile`: **PT Titanium Jaya Distribusi** (Alamat kawasan industri Jakarta, telepon, email, NPWP format standar).
* Seluruh *Permissions* Modul 1 dan 6 *System Roles* sesuai matriks default Bagian 3.1.
* Akun Demo (seluruhnya menggunakan password awal `password`):
  1. `admin@titanium-erp.test` — `Super Admin` (`Active`, `must_change_password = false`)
  2. `manager@titanium-erp.test` — `Operational Manager` (`Active`, `must_change_password = false`)
  3. `purchasing@titanium-erp.test` — `Purchasing` (`Active`, `must_change_password = false`)
  4. `warehouse@titanium-erp.test` — `Warehouse` (`Active`, `must_change_password = false`)
  5. `sales@titanium-erp.test` — `Sales` (`Active`, `must_change_password = false`)
  6. `finance@titanium-erp.test` — `Finance` (`Active`, `must_change_password = false`)
  7. `newstaff@titanium-erp.test` — `Sales` (`Active`, `must_change_password = true` — khusus untuk langsung mendemokan munculnya *banner* pengingat password sementara saat login)
  8. `inactive@titanium-erp.test` — `Warehouse` (`Inactive` — khusus untuk langsung mendemokan penolakan login staf nonaktif)

---

## 5. Batasan Teknis (*Constraints*) & Pendekatan Arsitektur

### 5.1 Constraints
* **Tech Stack Eksisting:** PHP 8.2+, Laravel 12, SQLite (dev & automated testing) / kompatibel MySQL & PostgreSQL, Inertia.js v2 (`@inertiajs/vue3`), Vue 3 Composition API + TypeScript, Tailwind CSS v3 + komponen Radix-Vue (`resources/js/components/ui/*`), Ziggy, dan PHPUnit 11.5 (`php artisan test`) untuk *testing*.
* **Bahasa Antarmuka (UI Copy) *(Keputusan Builder)*:** Seluruh label UI, tombol, tabel, dan pesan validasi aplikasi menggunakan **Bahasa Inggris bisnis yang konsisten** agar menyatu mulus dengan komponen/halaman starter kit yang sudah ada (`Login`, `Dashboard`, `Profile`, `Password`, `Appearance`) dan profesional untuk portofolio global maupun lokal.
* **Keamanan Backend + UX Frontend:** Penyembunyian menu/tombol di Vue hanyalah bantuan UX; setiap route dan aksi backend wajib diproteksi middleware/policy permission Laravel (mengembalikan HTTP `403 Forbidden` jika user tak berizin menembak URL secara langsung).

### 5.2 Approaches Considered (Pilihan Pendekatan yang Dipertimbangkan)

1. **Pendekatan 1: Struktur Laravel Per-Domain + Paket Standar Industri (`spatie/laravel-permission` & `spatie/laravel-activitylog`) *(Dipilih)***
   * **Gambaran:** Mempertahankan struktur direktori standar Laravel (`app/` & `resources/js/pages/`) yang dikelompokkan rapi per domain fitur + *Action classes* untuk operasi bisnis lintas-model, dipadukan dengan `spatie/laravel-permission` untuk RBAC (lengkap dengan *permission caching*) dan `spatie/laravel-activitylog` untuk rekam jejak perubahan data, serta pembagian *auth roles & permissions* ke Vue lewat `HandleInertiaRequests`.
   * **Trade-off & Alasan Dipilih:** Merupakan standar industri yang paling banyak dipakai di perusahaan Laravel nyata (nilai jual tinggi untuk portofolio), matang dan teruji keamanannya di Laravel 12, serta menghemat waktu agar fokus engineering tercurah pada aturan bisnis ERP (anti-lockout, kontrol akun staf & keamanan sesi, serta modul stok/transaksi berikutnya).

2. **Pendekatan 2: Custom RBAC & Audit Observer Buatan Sendiri (*Zero External Package*) *(Tidak Dipilih)***
   * **Trade-off:** Memberi kontrol penuh tanpa *dependency* tambahan, tetapi memaksa pembuatan ulang fitur *permission caching* dan serialisasi diff `old vs new` pada model observer yang rawan *bug* tepi dan menyita waktu dari pengembangan fitur inti ERP.

3. **Pendekatan 3: *Strict Modular Monolith* (`Modules/Core`, `Modules/Inventory`, dst.) *(Tidak Dipilih)***
   * **Trade-off:** Cocok untuk organisasi besar dengan puluhan developer yang bekerja paralel, namun untuk *solo developer* dengan Inertia + Vue TypeScript justru menambah gesekan konfigurasi path, *autoloading*, dan perpindahan folder yang berlebihan untuk skala 5 modul MVP.

---

## 6. Keputusan yang Dikunci vs Ruang Keputusan Builder

### 6.1 Keputusan yang Sudah Dikunci Bersama
* Studi kasus perusahaan distribusi B2B multi-gudang, model *Single-Company Internal ERP* (bukan SaaS).
* Peta produk MVP terdiri dari 5 modul berurutan; dikerjakan satu modul per satu modul mulai dari Modul 1.
* Empat pilar Modul 1 (Manajemen Staf Internal, 6 Role RBAC, Profil Perusahaan, Audit Log + rekaman `ip_address` & `user_agent`) + pencabutan fitur *Delete Account* mandiri + aturan *Anti-Lockout Super Admin* + *Portfolio Demo Seeder*.
* Pendaftaran staf baru memakai **Password Sementara dengan *Persistent Reminder Banner*** (tetap bebas masuk & beraktivitas tanpa paksaan blokir halaman), dipadukan dengan **Reset Password Mandiri via SMTP** (dengan proteksi penolakan untuk akun `Inactive`) serta fitur cadangan *Admin Reset Temporary Password*.
* Pendekatan teknis memakai **Pendekatan 1** (struktur Laravel terorganisasi + `spatie/laravel-permission` & `spatie/laravel-activitylog`).

### 6.2 Daftar Keputusan Default oleh Builder (*Builder Calls — Dapat Dikoreksi*)
1. Halaman root `/` langsung redirect ke `/login` atau `/dashboard` (tanpa landing page publik).
2. Setiap user memegang **tepat 1 Role** di UI agar wewenang staf jelas, dengan 6 *System Roles* yang tidak bisa dihapus + dukungan *Custom Roles* tambahan.
3. Daftar *Permission* dikelola dari kode/seeder (bukan membuat kode permission baru lewat UI), sementara UI digunakan untuk merangkai *permission* ke dalam *Role*.
4. Bahasa antarmuka aplikasi menggunakan **Bahasa Inggris** agar seragam dengan halaman starter kit yang sudah ada.

### 6.3 Diserahkan kepada Implementer (*Left to the Builder*)
* Penataan detail komponen visual tabel, *modal/dialog*, dan tata letak form selama konsisten menggunakan komponen Radix-Vue / Tailwind yang sudah ada di `resources/js/components/ui/`.
* Struktur pemecahan *Controller*, *FormRequest*, *Action class*, dan nama helper composable TypeScript (`usePermission`) yang akan dirinci pada dokumen *Implementation Plan*.
