# Panduan Docker Lokal — Development Harian

Panduan menjalankan **Titanium ERP** di mesin lokal menggunakan satu stack Docker development (`docker-compose.dev.yml`) yang runtime-nya setara dengan produksi VPS (`docker-compose.prod.yml`): **FrankenPHP + PHP 8.5 + PostgreSQL 19 + Caddy**.

---

## 1. Perbandingan Lokal vs Produksi VPS

| Aspek | Lokal Development (`dev`) | Produksi VPS (`prod`) |
| :--- | :--- | :--- |
| **File Compose** | `docker-compose.dev.yml` | `docker-compose.prod.yml` |
| **Image App** | `Dockerfile.dev` (bind-mount `.:/app`, Composer, `opcache.validate_timestamps=1`) | `Dockerfile` produksi (multi-stage build, `opcache.validate_timestamps=0`, `php artisan optimize`) |
| **File `.env`** | `.env` lokal | `.env` di VPS |
| **URL Web** | `http://localhost:8000` | `https://erp.rezarizkiakbar.my.id` |
| **Vite HMR** | Aktif (`http://localhost:5173`) | Nonaktif (aset hasil `npm run build` di dalam image) |
| **Port Postgres Host** | `127.0.0.1:5433` (terpisah dari PG lokal `5432`) | Tidak diekspos ke host |
| **Project / Volume** | `titanium-erp-dev` | `titanium-erp` |

---

## 2. Konfigurasi `.env` Lokal (1x Saja)

Di `.env` lokal, gunakan `DB_HOST=127.0.0.1` dan `DB_PORT=5433` agar perintah dari terminal host (`php artisan test`, `php artisan tinker`, atau DB client seperti DBeaver/TablePlus) langsung terhubung ke Postgres 19 di dalam Docker. Di dalam container `app`, `docker-compose.dev.yml` otomatis meng-override koneksi ke `db:5432`.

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

> **Catatan:** `DB_PASSWORD` **tidak boleh kosong** karena image `postgres:19-alpine` menolak start tanpa password.

---

## 3. Menjalankan Stack Dev

```bash
docker compose -f docker-compose.dev.yml up -d --build
docker compose -f docker-compose.dev.yml exec app php artisan migrate --seed
```

Buka `http://localhost:8000` di browser (Vite HMR berjalan otomatis di `http://localhost:5173`).

---

## 4. Perintah Harian

- **Menjalankan PHPUnit (bisa dari terminal host maupun dari dalam container):**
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

## 5. Troubleshooting

- **Database `titanium_erp_testing` belum ada** (misalnya volume Postgres dev sudah terlanjur dibuat sebelum script init ada):
  ```bash
  docker compose -f docker-compose.dev.yml exec db psql -U postgres -c "CREATE DATABASE titanium_erp_testing;"
  ```
- **Aset dev masih menunjuk ke Vite saat berhenti dari mode `dev`:** Hapus file `public/hot` jika tertinggal (`rm -f public/hot`). Untuk build produksi VPS, `public/hot` sudah otomatis diabaikan oleh `.dockerignore`.
