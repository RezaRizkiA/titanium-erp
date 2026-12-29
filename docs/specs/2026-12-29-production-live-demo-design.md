# Titanium ERP — PRD & Spesifikasi Desain Fase Production Readiness, Shared-VPS Docker & Live Demo Showcase

**Tanggal:** 2026-12-29  
**Status:** Approved  
**Studi Kasus Bisnis:** Perusahaan Distribusi / Trading B2B Multi-Gudang (*PT Titanium Jaya Distribusi*)  
**Model Sistem:** Single-Company Internal ERP (Non-SaaS, Multi-Gudang)  
**Target Deployment:** Shared VPS (`/home/al/app_laravel/titanium-erp`, user SSH bersama `al`, 15 GiB RAM / 12 GiB free / 194 GiB disk, host Nginx di port `80`/`443`, host PostgreSQL di `127.0.0.1:5432`) + portabel ke Railway/Render  
**Target Domain:** `https://erp.rezarizkiakbar.my.id` (DNS Hostinger)  
**Prasyarat:** Modul 1–5 (*Completed & Verified*)

---

## 1. Tujuan & Ruang Lingkup (*Intent, Goals, Non-Goals, Anti-Goals*)

### 1.1 Tujuan & Latar Belakang (*Intent & Why*)
Setelah seluruh 5 modul MVP **Titanium ERP** selesai dan terverifikasi (`Core Foundation`, `Master Data`, `Inventory`, `Procurement`, dan `Sales & Executive Dashboard`), fase ini menyiapkan aplikasi agar siap tayang sebagai **live public portfolio demo** di `https://erp.rezarizkiakbar.my.id` bagi recruiter dan klien.

Karena VPS tujuan digunakan bersama aplikasi produksi milik saudara dengan **1 user SSH yang sama (`al`)** serta sudah memiliki host Nginx (`80`/`443`), PostgreSQL (`127.0.0.1:5432`), MariaDB (`3306`), PHP host (`8080`/`8081`), dan container Docker lain (`3000`/`3001`), desain infrastruktur berfokus penuh pada prinsip **zero blast radius**: isolasi total lewat Docker Compose ber-prefix unik, tanpa menyentuh runtime host, config Git/SSH global, ataupun `crontab` VPS, dan tetap portabel untuk PaaS seperti Railway/Render. Seluruh perilaku Demo Mode hanya aktif bila `DEMO_MODE=true`; saat `DEMO_MODE=false`, aplikasi tetap berjalan 100% sebagai ERP internal standar.

### 1.2 Goals
1. **Reverse-Proxy, HTTPS & Healthcheck Hardening:** Mengonfigurasi `TRUSTED_PROXIES` agar URL/Ziggy/Inertia dan `ip_address` pada Forensic Audit Log akurat di balik reverse proxy, memaksa skema `https` saat `APP_URL` berawalan `https://`, menambahkan pengecekan konektivitas PostgreSQL pada endpoint `/up`, serta merapikan `.env.example` ke PostgreSQL dan menambahkan `.env.production.example`.
2. **Demo Mode Engine & Guardrail Ringan:** Membangun `config/demo.php`, helper `App\Support\DemoMode`, guardrail backend `422` pada 8 akun demo bawaan (pengunjung tetap bebas menguji seluruh fitur ERP dan membuat user baru), command `php artisan demo:reset` yang terkunci oleh `DEMO_MODE=true`, serta penjadwalan reset harian di dalam container `scheduler`.
3. **Demo Mode UX:** Menambahkan `DemoModeBanner.vue` di layout terautentikasi (`AppSidebarLayout.vue`) dan panel **Quick-Fill Demo Accounts** di halaman Login (`Login.vue`) yang sepenuhnya nonaktif dan tidak dikirim ke payload Inertia ketika `DEMO_MODE=false`.
4. **Isolated Docker Production Stack:** Menyediakan `Dockerfile` 3-stage berbasis FrankenPHP (`dunglas/frankenphp:1-php8.5-alpine`), `docker/Caddyfile`, `docker/php.ini`, `docker/entrypoint.sh`, `.dockerignore`, dan `docker-compose.prod.yml` ber-prefix `titanium_erp_*`, bind hanya ke `127.0.0.1:${APP_PORT:-8090}:8080`, nol port host untuk PostgreSQL, batas RAM/CPU ketat, dan rotasi log Docker.
5. **Shared-VPS Deployment Playbook & Portfolio Showcase:** Menyediakan template vhost Nginx host (`docs/deployment/nginx-erp.rezarizkiakbar.my.id.conf`), panduan deploy aman (`docs/deployment/vps-shared-deployment.md`), dan memperbarui `README.md` dengan seksi **Live Demo**, diagram arsitektur Mermaid, dan panduan **Production Docker Deployment**.

### 1.3 Non-Goals
* **Playwright Browser E2E Tests:** Dipisahkan ke fase berikutnya agar deployment live demo tetap terfokus dan cepat rilis.
* **Fitur Bisnis ERP Modul 6+:** Cetak PDF, ekspor Excel/CSV, laporan AR/AP Aging, Retur (Credit/Debit Note), dan Double-Entry General Ledger berada di luar cakupan fase ini.
* **FrankenPHP Octane / Worker Mode:** Sengaja menggunakan *classic PHP mode* di FrankenPHP agar bebas dari risiko *state leak* lintas request pada `spatie/laravel-permission`, Auth, dan Inertia shared props.
* **CI/CD Auto-Deploy ke VPS Bersama:** Deployment dilakukan manual dan terkontrol (`git pull` + `docker compose -f docker-compose.prod.yml up -d --build`) demi menjaga keamanan VPS bersama.

### 1.4 Anti-Goals (Kondisi Gagal Meskipun Kode Jalan)
* Container membuka port `5432`, `80`, `443`, `8080`, `8081`, `3000`, atau `3001` ke host VPS.
* Container berjalan tanpa batas RAM/CPU (`mem_limit`, `cpus`) atau tanpa rotasi log (`max-size`, `max-file`).
* Command `php artisan demo:reset` dapat dijalankan saat `DEMO_MODE=false` (baik secara tidak sengaja maupun lewat flag).
* Pengunjung demo dapat mengganti password, email, role, cakupan gudang, atau status aktif/nonaktif salah satu dari 8 akun demo bawaan ketika `DEMO_MODE=true`.
* Banner demo atau kredensial quick-fill muncul di UI maupun payload JSON Inertia ketika `DEMO_MODE=false`.
* Muncul URL *mixed-content* `http://` di balik HTTPS, atau `AuditLogger` mencatat IP proxy Docker/Nginx alih-alih IP asli klien.
* Proses deploy menyentuh `~/.ssh`, `git config --global`, `crontab` host, file config Nginx milik aplikasi saudara, atau menjalankan `docker system prune` global.

---

## 2. Pendekatan Arsitektur yang Dipertimbangkan (*Approaches*)

### Pendekatan 1 — Single-Container FrankenPHP + Isolated Docker Compose *(Dipilih)*
* **Gambaran:** Satu `Dockerfile` 3-stage menghasilkan image FrankenPHP (`dunglas/frankenphp:1-php8.5-alpine` dengan `pdo_pgsql`, `bcmath`, `gd`, `pcntl`; OPcache bawaan core PHP 8.5). `docker-compose.prod.yml` menjalankan 3 service aktif: `titanium_erp_app` (bind `127.0.0.1:${APP_PORT:-8090}:8080`), `titanium_erp_db` (`postgres:19-alpine`, internal network only), dan `titanium_erp_scheduler` (`php artisan schedule:work`). Host Nginx tetap menjadi reverse proxy publik untuk `erp.rezarizkiakbar.my.id` dengan SSL Certbot (mengikuti pola container saudara di port `3000`/`3001`).
* **Kelebihan:** Paling hemat RAM (~1,15 GiB batas atas dari 12 GiB free RAM), tidak perlu sinkronisasi volume `public/build` antara container Nginx dan PHP-FPM, konfigurasi ringkas, dan image `app` langsung portabel ke Railway/Render melalui env `$PORT`.
* **Trade-off:** FrankenPHP (berbasis Caddy) sedikit berbeda dari stack tradisional Nginx + PHP-FPM apabila ingin melakukan kustomisasi server tingkat lanjut secara manual di dalam container.

### Pendekatan 2 — Klasik Nginx + PHP-FPM 8.5 Terpisah *(Tidak Dipilih)*
* **Gambaran:** Memisahkan web server `nginx:alpine` dan runtime `php:8.5-fpm-alpine` menjadi dua container di dalam Compose.
* **Kelebihan:** Config `nginx.conf` dan `php-fpm` familiar secara tradisional.
* **Trade-off:** Menambah jumlah container, pemakaian RAM, dan kompleksitas sinkronisasi aset statis (`public/build`) antar-container, serta kurang portabel untuk deployment single-container di Railway/Render.

---

## 3. Spesifikasi Teknis Aplikasi (Laravel 12 + Vue 3 / Inertia)

### 3.1 Reverse-Proxy, HTTPS & Healthcheck (`/up`)
1. **`config/trustedproxy.php`:**
   * Laravel 12's built-in `Illuminate\Http\Middleware\TrustProxies` secara native membaca `config('trustedproxy.proxies')` sehingga tetap aman saat `php artisan config:cache` / `optimize` (berbeda dengan memanggil `env()` langsung di `bootstrap/app.php`). Konfigurasi `proxies` dari env `TRUSTED_PROXIES`:
     * Kosong / tidak diset (`null`): tidak mempercayai proxy (default aman lokal & test).
     * `*`: mempercayai seluruh upstream proxy (digunakan pada container produksi Docker karena host Nginx meneruskan request melalui IP gateway bridge Docker `172.x.x.x`, dan container `app` hanya bind ke `127.0.0.1:8090`).
     * Daftar IP/CIDR dipisahkan koma (mis. `127.0.0.1,10.0.0.0/8`): di-parse menjadi array string.
   * Dengan `config('trustedproxy.proxies')` aktif, `request()->ip()` otomatis mengambil IP asli klien dari header `X-Forwarded-For` untuk `AuditLogger::bootForensicTap()`, dan `request()->isSecure()` mengenali `X-Forwarded-Proto: https`.
2. **`app/Providers/AppServiceProvider.php`:**
   * Panggil `URL::forceScheme('https')` apabila `str_starts_with((string) config('app.url'), 'https://')` agar seluruh URL Ziggy/Inertia/asset bebas *mixed-content*.
   * Daftarkan event listener `Illuminate\Foundation\Events\DiagnosingHealth` yang menjalankan `DB::select('SELECT 1')` sehingga endpoint `/up` ikut memverifikasi kesiapan PostgreSQL bagi Docker `HEALTHCHECK` dan load balancer.
3. **`.env.example`:**
   * Perbarui default agar mencerminkan arsitektur proyek: `APP_NAME="Titanium ERP"`, `DB_CONNECTION=pgsql`, `DB_HOST=127.0.0.1`, `DB_PORT=5432`, `DB_DATABASE=titanium_erp`, `DB_USERNAME=postgres`, `DB_PASSWORD=`, `TRUSTED_PROXIES=`, `DEMO_MODE=false`, `DEMO_RESET_TIME=03:00`, `DEMO_RESET_TIMEZONE=Asia/Jakarta`.
4. **`.env.production.example`:**
   * Template khusus VPS bersama: `APP_NAME="Titanium ERP"`, `APP_ENV=production`, `APP_DEBUG=false`, `APP_URL=https://erp.rezarizkiakbar.my.id`, `APP_PORT=8090`, `TRUSTED_PROXIES=*`, `SESSION_SECURE_COOKIE=true`, `LOG_CHANNEL=stderr`, `DB_CONNECTION=pgsql`, `DB_HOST=db`, `DB_PORT=5432`, `DB_DATABASE=titanium_erp`, `DB_USERNAME=titanium_erp`, `DEMO_MODE=true`, `DEMO_RESET_TIME=03:00`, `DEMO_RESET_TIMEZONE=Asia/Jakarta`, serta placeholder kosong untuk `APP_KEY` dan `DB_PASSWORD` (wajib digenerate acak saat setup VPS).

### 3.2 Konfigurasi `config/demo.php` & Helper `App\Support\DemoMode`
1. **`config/demo.php`:**
   * `enabled`: `(bool) env('DEMO_MODE', false)`
   * `reset_time`: `(string) env('DEMO_RESET_TIME', '03:00')`
   * `reset_timezone`: `(string) env('DEMO_RESET_TIMEZONE', 'Asia/Jakarta')`
   * `protected_emails`: 8 email akun demo bawaan dari `database/seeders/DatabaseSeeder.php`:
     * `admin@titanium-erp.test`
     * `manager@titanium-erp.test`
     * `purchasing@titanium-erp.test`
     * `warehouse@titanium-erp.test`
     * `sales@titanium-erp.test`
     * `finance@titanium-erp.test`
     * `newstaff@titanium-erp.test`
     * `inactive@titanium-erp.test`
   * `accounts`: daftar metadata untuk panel Quick-Fill di `/login` (`label`, `role`, `email`, `password` = `'password'`, `badge`/`note` opsional — mencakup 6 role utama serta `newstaff@titanium-erp.test` dengan catatan *Temp Password Banner* dan `inactive@titanium-erp.test` dengan catatan *Blocked Login Demo*).
2. **`App\Support\DemoMode`:**
   * `isEnabled(): bool`
   * `isProtectedEmail(?string $email): bool` (normalisasi `mb_strtolower(trim($email))`)
   * `isProtectedUser(?User $user): bool`
   * `loginAccounts(): array` — **wajib** mengembalikan `[]` bila `! self::isEnabled()`.
   * Konstanta pesan error Business English:
     `"This action is disabled for seeded demo accounts in Demo Mode. You may create a new staff account to test this feature."`

### 3.3 Guardrail Ringan 8 Akun Demo (Aktif Hanya Saat `DEMO_MODE=true`)
Saat `DEMO_MODE=true`, seluruh aksi destruktif/penguncian terhadap 8 akun demo bawaan ditolak di backend dengan HTTP `422` (`ValidationException`) tanpa menyentuh fitur operasional ERP (PO, SO, GR, DO, Invoice, Payment, Transfer, Opname, Master Data, maupun pembuatan/pengelolaan staff baru):

| Titik Enforcement | Aksi yang Diblokir pada Akun Demo Terlindungi | Key Error |
| :--- | :--- | :--- |
| `Admin\UserController::update()` | Perubahan `email`, `role`, `has_all_warehouse_access`, atau `warehouse_ids` (dicek di dalam transaksi setelah lock `roles → users`, sebelum mutasi) | `email` / `role` / `warehouse_ids` |
| `Admin\UserController::toggleStatus()` | Aktivasi atau deaktivasi akun demo | `status` |
| `Admin\UserController::resetPassword()` | Reset *temporary password* oleh admin | `password` |
| `Settings\PasswordController::update()` | Mengganti password sendiri lewat `/settings/password` | `current_password` |
| `Settings\ProfileController::update()` | Mengganti `email` sendiri lewat `/settings/profile` | `email` |
| `Auth\PasswordResetLinkController::store()` & `Auth\NewPasswordController::store()` | Mengajukan atau mengeksekusi reset password SMTP pada email demo terlindungi | `email` |

**Keputusan Desain (*Design Calls*):**
* *Seluruh 8 akun (termasuk `newstaff` dan `inactive`) dilindungi:* menjaga agar skenario walkthrough banner temporary password (`newstaff`) dan penolakan login akun nonaktif (`inactive`) selalu konsisten bagi pengunjung berikutnya. Pengunjung tetap dapat membuat akun baru di `/admin/users` untuk menguji edit role, reset password, perubahan password, dan deaktivasi.
* *Perubahan nama/telepon/jabatan pada akun demo diizinkan:* hanya field identitas akses (`email`, `role`, `warehouse scope`, `password`, `is_active`) yang dikunci.
* *Matriks Role (`/admin/roles`) tetap dapat diedit untuk Custom Role / non-Super Admin:* menjaga eksplorasi RBAC penuh; seluruh perubahan dikembalikan bersih oleh `demo:reset` harian.

### 3.4 Command `php artisan demo:reset` & Penjadwalan (`routes/console.php`)
1. **`App\Console\Commands\ResetDemoEnvironment` (signature: `demo:reset`):**
   * **Hard guard:** bila `! DemoMode::isEnabled()`, cetak pesan error dan keluar dengan `self::FAILURE` (tidak menyediakan flag `--force` untuk mem-bypass guard ini).
   * **Atomic lock:** gunakan `Cache::lock('titanium:demo-reset', 300)` agar eksekusi manual dan terjadwal tidak pernah bertabrakan. Bila lock sedang dipegang, cetak peringatan dan keluar aman (`self::FAILURE` / non-destruktif).
   * **Urutan eksekusi reset:**
     1. Hapus direktori `company-logos` pada disk `public` (bila ada) agar file logo upload pengunjung tidak menumpuk.
     2. Jalankan `Artisan::call('migrate:fresh', ['--force' => true, '--seed' => true])` (mereset seluruh tabel, sequence PostgreSQL, dan session lama secara bersih).
     3. Jalankan `Artisan::call('permission:cache-reset')` dan `Artisan::call('cache:clear')`.
     4. Lepas lock di blok `finally` dan tulis ringkasan waktu selesai ke output command.
2. **`routes/console.php`:**
   * Daftarkan jadwal hanya bila `(bool) config('demo.enabled') === true`:
     ```php
     Schedule::command('demo:reset')
         ->dailyAt((string) config('demo.reset_time', '03:00'))
         ->timezone((string) config('demo.reset_timezone', 'Asia/Jakarta'))
         ->withoutOverlapping();
     ```
   * Dieksekusi sepenuhnya oleh container `titanium_erp_scheduler` (`php artisan schedule:work`) tanpa menyentuh `crontab` host VPS.

### 3.5 Frontend Demo Mode UI (Business English)
1. **`app/Http/Middleware/HandleInertiaRequests.php`:**
   * Tambahkan shared prop `demo`:
     * Saat `DEMO_MODE=false`: `['enabled' => false]`.
     * Saat `DEMO_MODE=true`: `['enabled' => true, 'reset_time' => config('demo.reset_time'), 'reset_timezone' => config('demo.reset_timezone')]`.
2. **`app/Http/Controllers/Auth/AuthenticatedSessionController.php`:**
   * Pada `create()`, kirim prop tambahan `'demoAccounts' => DemoMode::loginAccounts()` ke `auth/Login`.
3. **`resources/js/types/index.ts`:**
   * Tambahkan interface `DemoConfig` dan `DemoAccountOption`, serta properti `demo: DemoConfig` pada `SharedData`.
4. **`resources/js/components/DemoModeBanner.vue`:**
   * Strip informatif ringan dengan skema warna `sky`/`blue` (berbeda dari `amber` milik `TemporaryPasswordBanner.vue`) yang tampil hanya bila `page.props.demo?.enabled` bernilai `true`.
   * Contoh teks: `"Public Demo Mode — Explore freely. Seeded demo accounts are protected and data resets daily at 03:00 Asia/Jakarta."`
   * Dipasang di `resources/js/layouts/app/AppSidebarLayout.vue` tepat di atas `<TemporaryPasswordBanner />`.
5. **`resources/js/pages/auth/Login.vue`:**
   * Tambahkan kartu **"Quick-Fill Demo Accounts"** (hanya dirender jika `demoAccounts.length > 0`).
   * Menampilkan grid tombol role + label email & catatan singkat (termasuk badge `Temp Password` untuk `newstaff` dan `Inactive` untuk `inactive`).
   * Mengklik tombol hanya **mengisi** `form.email` dan `form.password` (tidak auto-submit) sehingga pengunjung dapat melihat kredensial secara transparan sebelum menekan tombol **Log in**.

---

## 4. Spesifikasi Infrastruktur Docker & Isolasi VPS Bersama

### 4.1 Multi-Stage `Dockerfile`
* **Stage 1 (`vendor` — `composer:2`):**
  * Salin `composer.json`, `composer.lock`, jalankan `composer install --no-dev --no-interaction --prefer-dist --optimize-autoloader --no-scripts`.
* **Stage 2 (`assets` — `node:26-alpine`):** *(Active LTS "Lithium", selaras dengan lokal `v26.14.0` dan CI)*
  * Salin `package.json`, `package-lock.json`, jalankan `npm ci`.
  * Salin `vite.config.ts`, `tsconfig.json`, `tailwind.config.js`, `postcss.config.js`, `resources/`, dan `public/`, lalu jalankan `npm run build` (aman dibangun tanpa `vendor/` karena `vite.config.ts` tidak mengimpor `vendor/tightenco/ziggy`).
* **Stage 3 (`runtime` — `dunglas/frankenphp:1-php8.5-alpine`):**
  * Install ekstensi PHP: `pdo_pgsql`, `bcmath`, `gd`, `pcntl` (OPcache sudah *built-in* di core PHP 8.5 sehingga tidak perlu dipasang lewat `install-php-extensions`).
  * Salin source code aplikasi, `vendor/` dari Stage 1, dan `public/build/` dari Stage 2.
  * Jalankan `php artisan package:discover --ansi` tanpa bergantung pada `.env`.
  * Salin `$PHP_INI_DIR/php.ini-production` ke `$PHP_INI_DIR/php.ini`, lalu salin `docker/Caddyfile`, `docker/php.ini` (ke `/usr/local/etc/php/conf.d/99-titanium.ini`), dan `docker/entrypoint.sh` (`chmod +x`).
  * `EXPOSE 8080` dan `HEALTHCHECK` menuju `http://127.0.0.1:${PORT:-8080}/up`.
  * `ENTRYPOINT ["/usr/local/bin/entrypoint.sh"]`, `CMD ["frankenphp", "run", "--config", "/etc/caddy/Caddyfile"]`.

### 4.2 File Pendukung Docker (`docker/` & `.dockerignore`)
* **`docker/Caddyfile`:**
  * Global option `auto_https off` (SSL ditangani Nginx + Certbot host atau PaaS).
  * Listen pada `:{$PORT:8080}`, `root * /app/public`, `encode zstd br gzip`.
  * Cache header `Cache-Control: public, max-age=31536000, immutable` untuk `/build/*`.
  * Handler `php_server` (classic PHP mode).
* **`docker/php.ini`** *(disalin ke `/usr/local/etc/php/conf.d/99-titanium.ini`)*:
  * OPcache production (`opcache.enable=1`, `opcache.validate_timestamps=0`, `opcache.memory_consumption=128`). **Catatan PHP 8.5:** OPcache sudah *built-in* di core sehingga baris `zend_extension=opcache.so` telah *deprecated* dan **tidak boleh** ditambahkan.
  * `memory_limit=256M`, `upload_max_filesize=8M`, `post_max_size=10M`, `expose_php=Off`.
* **`docker/entrypoint.sh`:**
  * Pastikan direktori `storage/app/public`, `storage/framework/cache`, `storage/framework/sessions`, `storage/framework/views`, dan `storage/logs` tersedia dan *writable*.
  * Pastikan symlink `public/storage -> /app/storage/app/public` dibuat bila belum ada.
  * Jalankan `php artisan optimize` hanya ketika command yang dijalankan adalah server web (`frankenphp`), agar proses `scheduler` maupun CLI one-off (`demo:reset`) tidak memicu race penulisan cache.
  * **Tidak** menjalankan `migrate:fresh` otomatis saat container restart.
  * Akhiri dengan `exec "$@"`.
* **`.dockerignore`:**
  * Mengabaikan `.git`, `.env`, `.env.*` (kecuali `.env.example`), `node_modules`, `vendor`, `public/build`, `public/storage`, `storage/logs/*`, `storage/framework/*`, `tests`, `docs`.

### 4.3 `docker-compose.prod.yml` (Zero-Blast-Radius Shared VPS)
* Nama project eksplisit: `name: titanium-erp`
* Network internal terisolasi: `titanium_erp_net`
* Named volumes khusus: `titanium_erp_pgdata`, `titanium_erp_storage`
* Standar logging di semua service: driver `json-file` dengan `max-size: "10m"` dan `max-file: "3"`.
* **Services:**
  1. `db` (`container_name: titanium_erp_db`, `image: postgres:19-alpine`):
     * **Tanpa `ports:`** (tidak terbuka ke host sama sekali).
     * Volume `titanium_erp_pgdata:/var/lib/postgresql` *(mulai PostgreSQL 18+/19, `PGDATA` default berada di `/var/lib/postgresql/19/docker`, sehingga named volume wajib di-mount ke direktori induk `/var/lib/postgresql`, bukan `/var/lib/postgresql/data`)*.
     * Healthcheck: `pg_isready -U ${DB_USERNAME:-titanium_erp} -d ${DB_DATABASE:-titanium_erp}`.
     * Limit: `mem_limit: 512m`, `cpus: 0.50`, `restart: unless-stopped`.
  2. `app` (`container_name: titanium_erp_app`, build `.`):
     * `env_file: .env`, `environment: { PORT: "8080" }`.
     * `ports: ["127.0.0.1:${APP_PORT:-8090}:8080"]` (hanya localhost VPS).
     * Volume `titanium_erp_storage:/app/storage/app/public`.
     * `depends_on: { db: { condition: service_healthy } }`.
     * Limit: `mem_limit: 512m`, `cpus: 0.75`, `restart: unless-stopped`.
  3. `scheduler` (`container_name: titanium_erp_scheduler`, build `.`):
     * `env_file: .env`.
     * `command: ["php", "artisan", "schedule:work"]`.
     * Volume `titanium_erp_storage:/app/storage/app/public`.
     * `depends_on: { db: { condition: service_healthy } }`.
     * `healthcheck: { disable: true }` (tidak melayani HTTP).
     * Limit: `mem_limit: 128m`, `cpus: 0.25`, `restart: unless-stopped`.

### 4.4 Tabel Alokasi Resource & Port di VPS Bersama

| Resource | Alokasi Titanium ERP | Status di VPS Saat Ini | Catatan Isolasi |
| :--- | :--- | :--- | :--- |
| **Host Port Web** | `127.0.0.1:8090` *(via `APP_PORT`)* | Kosong (terpakai: `22`, `80`, `443`, `3000`, `3001`, `3306`, `5432`, `8080`, `8081`) | Hanya menerima koneksi dari host Nginx |
| **Host Port DB** | Tidak diekspos | `127.0.0.1:5432` dipakai PostgreSQL host | Nol bentrok; akses hanya di `titanium_erp_net` |
| **RAM Limit Total** | `1.152 MiB` (`512 + 512 + 128`) | `12 GiB` kosong dari `15 GiB` | Aman bahkan pada traffic puncak |
| **CPU Limit Total** | `1.50 vCPU` (`0.75 + 0.50 + 0.25`) | Shared VPS | Mencegah 1 container memonopoli CPU |
| **Disk Log Cap** | Maks `90 MiB` (`3 x 10 MiB` x 3 container) | `194 GiB` filesystem `/` | Mencegah disk penuh akibat error loop |

---

## 5. Deployment Playbook & Portfolio Showcase

1. **`docs/deployment/nginx-erp.rezarizkiakbar.my.id.conf`:**
   * Template vhost Nginx terpisah (`server_name erp.rezarizkiakbar.my.id;`, tanpa `default_server`).
   * `client_max_body_size 5M;` (cukup untuk upload logo max 2 MB + overhead form).
   * `proxy_pass http://127.0.0.1:8090;` lengkap dengan header `Host`, `X-Real-IP`, `X-Forwarded-For`, dan `X-Forwarded-Proto`.
2. **`docs/deployment/vps-shared-deployment.md` (Bahasa Indonesia):**
   * **Aturan Emas VPS Bersama:** clone menggunakan akun GitLab saudara (role `Reporter`) ke `/home/al/app_laravel/titanium-erp`, larangan mengubah `~/.ssh`, `git config --global`, `crontab` host, dan larangan keras `docker system prune` / `docker volume prune` / `docker image prune -a`.
   * **Setup Pertama Kali:** buat `.env` dari `.env.production.example`, generate `APP_KEY` & password DB acak, `chmod 600 .env`, jalankan `docker compose -f docker-compose.prod.yml up -d --build`, jalankan `migrate --force --seed`, verifikasi `curl -i http://127.0.0.1:8090/up`.
   * **Domain Hostinger, Nginx Vhost & Certbot:** tambah `A record` `erp.rezarizkiakbar.my.id` → IP VPS, salin 1 file vhost ke `/etc/nginx/sites-available/erp.rezarizkiakbar.my.id` + symlink ke `sites-enabled/`, uji `sudo nginx -t`, terapkan dengan `sudo systemctl reload nginx` (bukan `restart`), lalu pasang SSL 1x dengan `sudo certbot --nginx -d erp.rezarizkiakbar.my.id`.
   * **Operasional Rutin:** update kode (`git pull` + `docker compose -f docker-compose.prod.yml up -d --build` + `migrate --force` bila ada migrasi baru — tanpa menyentuh Nginx lagi), reset demo manual (`docker compose -f docker-compose.prod.yml exec app php artisan demo:reset`), serta prosedur uninstall bersih tanpa menyentuh aplikasi saudara.
3. **Pembaruan `README.md`:**
   * Tambahkan seksi **Live Demo** (`https://erp.rezarizkiakbar.my.id`), **System Architecture** (diagram alur Mermaid: Browser → Nginx + Certbot → FrankenPHP → PostgreSQL 19 + Scheduler), serta **Production Docker Deployment** yang menautkan ke `docs/deployment/vps-shared-deployment.md`.

---

## 6. Strategi Pengujian & Verifikasi (TDD)

1. **`tests/Feature/Core/HealthAndProxyTest.php`:**
   * Memastikan `/up` merespons `200 OK` ketika koneksi database sehat.
   * Memastikan konfigurasi `TRUSTED_PROXIES` meneruskan `X-Forwarded-For` ke `request()->ip()` dan `X-Forwarded-Proto: https` ke `request()->isSecure()`.
   * Memastikan `AppServiceProvider` memaksa skema `https` bila `app.url` diawali `https://`.
2. **`tests/Feature/Core/DemoModeTest.php`:**
   * Saat `DEMO_MODE=false`: prop `demo` hanya `['enabled' => false]`, `demoAccounts` kosong di `/login`, dan user biasa tetap dapat mengubah password/status/role sesuai aturan normal.
   * Saat `DEMO_MODE=true`: prop `demo.enabled === true`, `/login` mengirim daftar `demoAccounts`, serta seluruh 6 titik guardrail menolak mutasi terhadap 8 akun demo bawaan dengan `422` (termasuk `update` email/role/warehouse scope, `toggleStatus`, `resetPassword`, `Settings\PasswordController::update`, `Settings\ProfileController::update` email, `PasswordResetLinkController::store`, dan `NewPasswordController::store`).
   * Saat `DEMO_MODE=true`: pembuatan & pengelolaan **staff baru** (non-seeded) tetap berjalan normal tanpa terblokir guardrail.
3. **`tests/Feature/Core/DemoResetCommandTest.php`:**
   * Memastikan `demo:reset` gagal (`Command::FAILURE`) saat `DEMO_MODE=false`.
   * Memastikan `demo:reset` berjalan sukses saat `DEMO_MODE=true`, membersihkan folder `company-logos` pada disk fake `public`, memulihkan data seed secara utuh, dan menolak eksekusi paralel saat lock `titanium:demo-reset` sedang dipegang.
4. **Perintah Verifikasi Akhir Fase:**
   * `php artisan test`
   * `npx vue-tsc --noEmit`
   * `npm run build`
   * `./vendor/bin/pint --test`
   * `npm run format:check`
   * `docker compose -f docker-compose.prod.yml config` (serta `docker build` apabila Docker tersedia di environment lokal)

---

## 7. Hal yang Diserahkan ke Implementer (*Left to the Builder*)
* Tata letak visual halus kartu **Quick-Fill Demo Accounts** di `Login.vue` (tetap mengikuti token Tailwind/Radix-Vue & dukungan dark/light mode yang sudah ada).
* Penyesuaian kecil flag ekstensi `gd` (WebP/JPEG/PNG) sesuai base image `dunglas/frankenphp:1-php8.5-alpine` saat build `Dockerfile`.
* Format detail pesan log stdout pada `ResetDemoEnvironment` (tanpa membocorkan secret `.env`).
