# Playbook Deployment VPS Bersama — Titanium ERP

Panduan operasional untuk menayangkan **Titanium ERP** di `https://erp.rezarizkiakbar.my.id` menggunakan stack Docker Compose terisolasi di VPS bersama (`/home/al/app_laravel/titanium-erp`) dengan prinsip **zero blast radius** terhadap aplikasi saudara yang berjalan di host yang sama.

---

## 1. Ringkasan Isolasi & Alokasi Resource

| Resource | Alokasi Titanium ERP | Catatan Isolasi |
| :--- | :--- | :--- |
| **Project / Network** | `titanium-erp` / `titanium_erp_net` | Terpisah penuh dari container lain |
| **Container Web (`app`)** | `titanium_erp_app` → `127.0.0.1:8090:8080` | Hanya mendengar dari Nginx host (bukan publik) |
| **Container Database (`db`)** | `titanium_erp_db` (`postgres:19-alpine`) | **Tanpa `ports:`** ke host; tidak bentrok dengan PG host `5432` |
| **Container Scheduler** | `titanium_erp_scheduler` (`php artisan schedule:work`) | Menjalankan `demo:reset` harian tanpa menyentuh `crontab` host |
| **Named Volumes** | `titanium_erp_pgdata:/var/lib/postgresql`, `titanium_erp_storage:/app/storage/app/public` | PostgreSQL 19 menyimpan `PGDATA` di bawah `/var/lib/postgresql/19/docker` |
| **Batas RAM Total** | `1.152 MiB` (`db 512m` + `app 512m` + `scheduler 128m`) | Aman pada VPS dengan `~12 GiB` free RAM |
| **Batas CPU Total** | `1.50 vCPU` (`db 0.50` + `app 0.75` + `scheduler 0.25`) | Mencegah satu service memonopoli CPU |
| **Rotasi Log Docker** | `json-file` (`max-size: 10m`, `max-file: 3`) | Maksimal `90 MiB` total di semua container |

---

## 2. Aturan Emas VPS Bersama

Karena VPS digunakan bersama aplikasi produksi milik saudara pada user SSH yang sama (`al`), **seluruh aturan ini wajib dipatuhi tanpa pengecualian**:

1. **Akses Repositori:** Clone menggunakan akun GitLab saudara (role **`Reporter`**) ke direktori `/home/al/app_laravel/titanium-erp`. Jangan menyalin SSH key pribadi ke VPS.
2. **Dilarang Menyentuh Konfigurasi Global / Host:**
   - **Jangan** mengubah `~/.ssh` atau `git config --global`.
   - **Jangan** menambah atau mengedit `crontab` host VPS (penjadwalan demo berjalan di container `titanium_erp_scheduler`).
   - **Jangan** mengedit file konfigurasi Nginx, PHP host, PostgreSQL host, atau MariaDB milik aplikasi saudara.
   - **Jangan** menjalankan `sudo systemctl restart nginx` — selalu gunakan `sudo systemctl reload nginx` setelah `sudo nginx -t` lolos.
3. **Dilarang Docker Prune Global:**
   - **Jangan pernah** menjalankan `docker system prune`, `docker volume prune`, `docker network prune`, atau `docker image prune -a` karena dapat menghapus data atau image milik aplikasi saudara.
   - Jika perlu membersihkan artefak Docker milik Titanium ERP, targetkan nama image/volume/project secara spesifik.
4. **Dilarang Membuka Port Bentrok:** Pastikan container tidak pernah mem-bind port `22`, `80`, `443`, `3000`, `3001`, `3306`, `5432`, `8080`, atau `8081` di host.

---

## 3. Setup Pertama Kali

### 3.1 Clone Repositori

```bash
mkdir -p /home/al/app_laravel
cd /home/al/app_laravel
git clone <URL_REPO_GITLAB_REPORTER> titanium-erp
cd /home/al/app_laravel/titanium-erp
```

### 3.2 Buat dan Amankan File `.env`

```bash
cp .env.production.example .env
chmod 600 .env
```

Generate `APP_KEY` dan `DB_PASSWORD` acak yang kuat:

```bash
echo "APP_KEY=base64:$(openssl rand -base64 32)"
echo "DB_PASSWORD=$(openssl rand -hex 24)"
```

Buka `.env` (`nano .env`), isi nilai `APP_KEY` dan `DB_PASSWORD` hasil perintah di atas, dan pastikan konfigurasi berikut sudah sesuai:

- `APP_ENV=production`
- `APP_DEBUG=false`
- `APP_URL=https://erp.rezarizkiakbar.my.id`
- `APP_PORT=8090`
- `TRUSTED_PROXIES=*`
- `SESSION_SECURE_COOKIE=true`
- `DB_HOST=db`
- `DB_PORT=5432`
- `DB_DATABASE=titanium_erp`
- `DB_USERNAME=titanium_erp`
- `DEMO_MODE=true`
- `DEMO_RESET_TIME=03:00`
- `DEMO_RESET_TIMEZONE=Asia/Jakarta`

> **Catatan:** Jangan mengosongkan `DB_PASSWORD`; image `postgres:19-alpine` akan menolak start jika password kosong. Jika `APP_PORT=8090` suatu saat bentrok, ubah nilainya di `.env` sekaligus samakan `proxy_pass` di vhost Nginx.

### 3.3 Build, Boot, Migrate & Seed

```bash
docker compose -f docker-compose.prod.yml up -d --build
docker compose -f docker-compose.prod.yml ps
docker compose -f docker-compose.prod.yml exec app php artisan migrate --force --seed
```

> `docker/entrypoint.sh` otomatis memastikan direktori `storage/*` dan `bootstrap/cache` tersedia, membuat symlink `public/storage -> /app/storage/app/public`, serta menjalankan `php artisan optimize` **khusus** saat proses `frankenphp` berjalan (bukan pada `scheduler` atau CLI one-off).

### 3.4 Verifikasi Lokal VPS (Sebelum Pasang Nginx)

```bash
curl -i http://127.0.0.1:8090/up
docker compose -f docker-compose.prod.yml logs --tail=30 app scheduler
```

Pastikan `/up` mengembalikan status `200 OK` (menandakan FrankenPHP dan konektivitas PostgreSQL 19 sehat).

---

## 4. Konfigurasi Domain Hostinger, Nginx Vhost & SSL Certbot

### 4.1 DNS Hostinger

Tambahkan **`A record`** pada panel DNS Hostinger untuk domain `rezarizkiakbar.my.id`:

| Type | Name | Points to | TTL |
| :--- | :--- | :--- | :--- |
| `A` | `erp` | `<IP_PUBLIK_VPS>` | Default / `300` |

Pastikan propagasi DNS sudah mengarah ke IP VPS:

```bash
dig +short erp.rezarizkiakbar.my.id
```

### 4.2 Pasang Nginx Vhost (Konvensi Host VPS: Tanpa Suffix `.conf`)

Salin template vhost dari repositori ke `/etc/nginx/sites-available/erp.rezarizkiakbar.my.id` (tanpa suffix `.conf`), lalu buat symlink ke `/etc/nginx/sites-enabled/`:

```bash
sudo cp /home/al/app_laravel/titanium-erp/docs/deployment/nginx-erp.rezarizkiakbar.my.id.conf \
    /etc/nginx/sites-available/erp.rezarizkiakbar.my.id
sudo ln -s /etc/nginx/sites-available/erp.rezarizkiakbar.my.id \
    /etc/nginx/sites-enabled/erp.rezarizkiakbar.my.id
sudo nginx -t
sudo systemctl reload nginx
```

> Template ini **tidak** menggunakan `default_server`, membatasi upload `client_max_body_size 5M;`, dan meneruskan header `Host`, `X-Real-IP`, `X-Forwarded-For`, serta `X-Forwarded-Proto` ke `http://127.0.0.1:8090`.

### 4.3 Pasang Sertifikat SSL (1x Saja)

Certbot `4.0.0` sudah terpasang di VPS. Jalankan sekali untuk menerbitkan sertifikat HTTPS dan mengonfigurasi redirect HTTP → HTTPS otomatis pada file vhost `erp.rezarizkiakbar.my.id`:

```bash
sudo certbot --nginx -d erp.rezarizkiakbar.my.id
```

### 4.4 Verifikasi Publik End-to-End

```bash
curl -I https://erp.rezarizkiakbar.my.id/up
```

Lakukan pengecekan singkat di browser:
- `https://erp.rezarizkiakbar.my.id/login` tampil tanpa peringatan SSL maupun error *mixed-content* `http://`.
- Panel **Quick-Fill Demo Accounts** muncul di halaman login.
- Setelah login, `DemoModeBanner` tampil di atas workspace dan mencatat jadwal reset `03:00 Asia/Jakarta`.
- Setelah login sebagai `admin@titanium-erp.test`, buka **Audit Logs** dan pastikan kolom `ip_address` mencatat IP publik asli browser (bukan IP bridge Docker `172.x.x.x` atau `127.0.0.1`).

---

## 5. Operasional Rutin

### 5.1 Update Kode (Deploy Rilis Baru)

Tidak perlu mengubah Nginx atau Certbot lagi:

```bash
cd /home/al/app_laravel/titanium-erp
git pull
docker compose -f docker-compose.prod.yml up -d --build
docker compose -f docker-compose.prod.yml exec app php artisan migrate --force
```

Verifikasi kesehatan setelah deploy:

```bash
docker compose -f docker-compose.prod.yml ps
curl -fsS http://127.0.0.1:8090/up >/dev/null && echo "OK"
```

### 5.2 Reset Demo Manual

Reset otomatis dijalankan setiap hari pukul `03:00 Asia/Jakarta` oleh container `titanium_erp_scheduler` (hanya ketika `DEMO_MODE=true`). Untuk memicu reset manual kapan saja:

```bash
cd /home/al/app_laravel/titanium-erp
docker compose -f docker-compose.prod.yml exec app php artisan demo:reset
```

Command ini menolak berjalan apabila `DEMO_MODE=false`, dan dilindungi tiga lapis lock agar eksekusi manual dan terjadwal tidak pernah bertabrakan: `storage/framework/demo-reset.lock` (`flock`) bersifat lokal di dalam container (karena `/app/storage/framework` tidak di-share antara `titanium_erp_app` dan `titanium_erp_scheduler`), sedangkan PostgreSQL `pg_try_advisory_lock` (`titanium:demo-reset`) serta lapis sekunder `Cache::lock` berbasis database menyerialisasi eksekusi lintas container.

### 5.3 Melihat Log & Status

```bash
cd /home/al/app_laravel/titanium-erp
docker compose -f docker-compose.prod.yml ps
docker compose -f docker-compose.prod.yml logs -f --tail=100 app scheduler db
```

---

## 6. Prosedur Uninstall Bersih

Untuk menghapus Titanium ERP sepenuhnya tanpa menyentuh aplikasi saudara, runtime host, atau resource Docker lain:

1. **Hentikan dan hapus container, network, dan volume milik Titanium ERP saja:**
   ```bash
   cd /home/al/app_laravel/titanium-erp
   # Gunakan `down` tanpa `-v` jika masih ingin menyimpan data database & logo
   docker compose -f docker-compose.prod.yml down -v
   ```
2. **Hapus Nginx vhost & reload (bukan restart):**
   ```bash
   sudo rm -f /etc/nginx/sites-enabled/erp.rezarizkiakbar.my.id
   sudo rm -f /etc/nginx/sites-available/erp.rezarizkiakbar.my.id
   sudo nginx -t
   sudo systemctl reload nginx
   ```
3. **Hapus sertifikat SSL khusus subdomain:**
   ```bash
   sudo certbot delete --cert-name erp.rezarizkiakbar.my.id
   ```
4. **Hapus folder proyek & DNS record:**
   ```bash
   rm -rf /home/al/app_laravel/titanium-erp
   ```
   Terakhir, hapus `A record` `erp` di panel DNS Hostinger. Jika ingin menghapus image Docker lokal bekas Titanium ERP, periksa dulu sebelum menghapus folder proyek dengan `docker compose -f docker-compose.prod.yml images`, lalu hapus kedua tag hasil build Compose secara spesifik: `docker image rm titanium-erp-app titanium-erp-scheduler` (jangan menjalankan `docker system prune`).
