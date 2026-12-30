# Panduan Docker Lokal — Development Harian & Uji Coba Deploy VPS

Panduan menjalankan **Titanium ERP** di mesin lokal menggunakan Docker dengan dua mode terpisah yang tidak saling bentrok dan tidak mengganggu konfigurasi produksi VPS di `docker-compose.prod.yml`.

---

## 1. Perbandingan Mode Docker

| Aspek | Mode Dev Harian (`dev`) | Mode Uji Deploy VPS Lokal (`prod-local`) | Produksi VPS (`prod`) |
| :--- | :--- | :--- | :--- |
| **File Compose** | `docker-compose.dev.yml` | `docker-compose.prod.yml` + `docker-compose.prod.local.yml` | `docker-compose.prod.yml` |
| **Image App** | `Dockerfile.dev` (bind-mount `.:/app`, Composer, `opcache.validate_timestamps=1`) | `Dockerfile` produksi persis seperti VPS (multi-stage build, `opcache.validate_timestamps=0`, `php artisan optimize`) | `Dockerfile` produksi |
| **File `.env`** | `.env` utama (Opsi A — 1 file env) | `.env.docker-prod-local` (terpisah, gitignored) | `.env` di VPS |
| **URL Web** | `http://localhost:8000` | `http://localhost:8090` | `https://erp.rezarizkiakbar.my.id` |
| **Vite HMR** | Aktif (`http://localhost:5173`) | Nonaktif (aset hasil `npm run build` di dalam image) | Nonaktif |
| **Port Postgres Host** | `127.0.0.1:5433` (terpisah dari PG host `5432`) | Tidak diekspos ke host | Tidak diekspos ke host |
| **Project / Volume** | `titanium-erp-dev` | `titanium-erp-prod-local` | `titanium-erp` |

---

## 2. Mode 1 — Development Harian (`docker-compose.dev.yml`)

Mode ini menggunakan pola **Opsi A (Hybrid Single `.env`)**:
- Di `.env` lokal, `DB_HOST=127.0.0.1` dan `DB_PORT=5433` agar perintah `php artisan test`, `php artisan tinker`, atau DB client di **terminal host** langsung tersambung ke Postgres 19 di dalam Docker.
- Di dalam container `app`, `docker-compose.dev.yml` otomatis meng-override `DB_HOST=db` dan `DB_PORT=5432` lewat `environment:` (tanpa `env_file`, sehingga `phpunit.xml` tetap bekerja normal di dalam container).

### 2.1 Penyesuaian `.env` Lokal (1x Saja)

Pastikan baris berikut di `.env` sudah sesuai:

```dotenv
APP_ENV=local
APP_DEBUG=true
APP_URL=http://localhost:8000

DB_CONNECTION=pgsql
DB_HOST=127.0.0.1
DB_PORT=5433
DB_DATABASE=titanium_erp
DB_USERNAME=postgres
DB_PASSWORD=secret
```

> **Catatan:** `DB_PASSWORD` **tidak boleh kosong** karena image `postgres:19-alpine` menolak start tanpa password (jika dibiarkan kosong di `.env`, Compose otomatis menggunakan fallback `secret` di container `db` dan `app`, namun CLI host tetap membutuhkan nilai yang sama di `.env`).

### 2.2 Menjalankan Stack Dev

```bash
docker compose -f docker-compose.dev.yml up -d --build
docker compose -f docker-compose.dev.yml exec app php artisan migrate --seed
```

Buka `http://localhost:8000` di browser (Vite HMR berjalan otomatis di `http://localhost:5173`).

### 2.3 Perintah Harian

- **Menjalankan PHPUnit (bisa dari host maupun dari dalam container):**
  ```bash
  # Langsung dari terminal host (selama container db menyala)
  php artisan test

  # Atau dari dalam container app
  docker compose -f docker-compose.dev.yml exec app php artisan test
  ```
  > Database `titanium_erp_testing` dibuat otomatis saat volume Postgres dev pertama kali diinisialisasi lewat `docker/postgres/init-testing-db.sql`.
- **Menjalankan Composer / Artisan di container:**
  ```bash
  docker compose -f docker-compose.dev.yml exec app composer install
  docker compose -f docker-compose.dev.yml exec app php artisan tinker
  ```
- **Melihat log & menghentikan stack:**
  ```bash
  docker compose -f docker-compose.dev.yml logs -f app vite
  docker compose -f docker-compose.dev.yml down
  ```
  *(Tambahkan `-v` pada `down -v` hanya jika ingin menghapus volume database dev.)*

---

## 3. Mode 2 — Uji Coba Deploy VPS Lokal (`prod-local`)

Gunakan mode ini sebelum push/deploy ke VPS untuk memastikan **image produksi yang persis sama** (`Dockerfile` + `docker-compose.prod.yml`) aman di-build dan berjalan tanpa error.

### 3.1 Siapkan `.env.docker-prod-local` (1x Saja)

```bash
cp .env.docker-prod-local.example .env.docker-prod-local
sed -i "s|^APP_KEY=.*|APP_KEY=base64:$(openssl rand -base64 32)|" .env.docker-prod-local
```

File ini sudah masuk `.gitignore` dan tidak menyentuh `.env` development lokal.

### 3.2 Build, Boot & Checklist Verifikasi

```bash
COMPOSE="docker compose --env-file .env.docker-prod-local -f docker-compose.prod.yml -f docker-compose.prod.local.yml"

# 1. Build image produksi & jalankan semua container hingga healthy
$COMPOSE up -d --build --wait

# 2. Migrasi & seed database produksi lokal
$COMPOSE exec app php artisan migrate --force --seed

# 3. Verifikasi healthcheck (/up -> 200 OK)
curl -i http://127.0.0.1:8090/up

# 4. Uji halaman login & pastikan aset hasil Vite build termuat
curl -fsS http://127.0.0.1:8090/login | grep -o "/build/assets/[^\"]*" | head -n 5

# 5. Uji command demo:reset & cek log scheduler
$COMPOSE exec app php artisan demo:reset
$COMPOSE logs --tail=20 scheduler
```

Buka `http://localhost:8090/login` di browser dan pastikan:
- Panel **Quick-Fill Demo Accounts** muncul.
- Login sebagai `admin@titanium-erp.test` berhasil dan `DemoModeBanner` tampil di atas workspace.

### 3.3 Bersihkan Setelah Uji Coba

```bash
docker compose --env-file .env.docker-prod-local -f docker-compose.prod.yml -f docker-compose.prod.local.yml down -v
```

---

## 4. Troubleshooting

- **Port bentrok di host:** Override sementara lewat `.env` dengan variabel `DEV_APP_PORT`, `DEV_DB_PORT`, `DEV_VITE_PORT` (untuk mode `dev`) atau `APP_PORT` di `.env.docker-prod-local` (untuk mode `prod-local`).
- **Database `titanium_erp_testing` belum ada** (misalnya volume Postgres dev sudah terlanjur dibuat sebelum script init ada):
  ```bash
  docker compose -f docker-compose.dev.yml exec db psql -U postgres -c "CREATE DATABASE titanium_erp_testing;"
  ```
- **Aset dev masih menunjuk ke Vite saat berhenti dari mode `dev`:** Hapus file `public/hot` jika tertinggal (`rm -f public/hot`). Untuk build produksi (`prod-local` dan VPS), `public/hot` sudah otomatis diabaikan oleh `.dockerignore`.
