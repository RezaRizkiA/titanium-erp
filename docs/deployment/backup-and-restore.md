# Runbook Backup & Restore PostgreSQL — Titanium ERP

Panduan operasional backup, verifikasi drill, dan pemulihan bencana (*disaster recovery*) untuk database PostgreSQL **Titanium ERP** pada mode produksi (`DEMO_MODE=false`).

> **Catatan Mode Demo:** Pada instalasi portofolio (`DEMO_MODE=true`), data di-reset otomatis setiap hari pukul `03:00 Asia/Jakarta` oleh `demo:reset`, sehingga backup rutin tidak wajib. Runbook ini ditujukan untuk deployment produksi (`DEMO_MODE=false`) yang menyimpan data transaksi riil.

---

## 1. Prasyarat

- Deployment berjalan dengan `DEMO_MODE=false` di file `.env` (`chmod 600 .env`).
- Stack Docker Compose aktif dan container database `titanium_erp_db` berstatus `healthy`:
  ```bash
  docker compose -f docker-compose.prod.yml ps db
  ```
- Script memiliki izin eksekusi:
  ```bash
  ls -la scripts/backup-db.sh scripts/restore-db.sh
  ```
- Utilitas `sha256sum` (Linux) atau `shasum` (macOS) tersedia di host.
- Pastikan direktori backup memiliki ruang disk memadai dan disinkronkan secara berkala ke penyimpanan *off-site* (misalnya S3/object storage atau server cadangan terpisah).

> **Aturan VPS Bersama:** Jika aplikasi berjalan di VPS bersama, koordinasikan jadwal cron/systemd timer di level host agar tidak mengganggu konfigurasi milik aplikasi lain.

---

## 2. Backup Manual

Script [`scripts/backup-db.sh`](../../scripts/backup-db.sh) membuat dump format kustom PostgreSQL (`pg_dump -Fc`), menulis checksum SHA-256 (`.sha256`), memindahkan file secara atomik, dan memangkas backup lama sesuai retensi.

Jalankan dari root repositori:

```bash
cd /home/al/app_laravel/titanium-erp
./scripts/backup-db.sh
```

Output yang dihasilkan di `./backups/postgres/` (izin file `0600` melalui `umask 077`):

- `<DB_DATABASE>_<UTC_TIMESTAMP>.dump`
- `<DB_DATABASE>_<UTC_TIMESTAMP>.dump.sha256`

### Variabel Environment Opsional

Script membaca nilai default dari environment terlebih dahulu; jika tidak di-set, script membaca key yang relevan secara aman dari `.env` (tanpa `eval`/`source`).

| Variabel | Default | Keterangan |
| :--- | :--- | :--- |
| `COMPOSE_FILE` | `docker-compose.prod.yml` | Path file Docker Compose produksi |
| `BACKUP_DIR` | `./backups/postgres` | Direktori penyimpanan `.dump` dan `.sha256` |
| `RETENTION_DAYS` | `14` | Umur maksimum file backup (bilangan bulat positif, dalam hari) |
| `DB_DATABASE` | `titanium_erp` | Nama database target backup |
| `DB_USERNAME` | `titanium_erp` | User PostgreSQL untuk `pg_dump` |

Contoh override untuk backup khusus sebelum migrasi besar:

```bash
BACKUP_DIR=/var/backups/titanium-erp RETENTION_DAYS=30 ./scripts/backup-db.sh
```

---

## 3. Backup Terjadwal

### Opsi A — Cron (Contoh Harian Pukul `02:00`)

Gunakan hanya jika diizinkan pada VPS target:

```cron
0 2 * * * cd /home/al/app_laravel/titanium-erp && ./scripts/backup-db.sh >> /var/log/titanium-erp-backup.log 2>&1
```

### Opsi B — `systemd` Service & Timer

`/etc/systemd/system/titanium-erp-backup.service`:

```ini
[Unit]
Description=Titanium ERP PostgreSQL Backup
Requires=docker.service
After=docker.service

[Service]
Type=oneshot
WorkingDirectory=/home/al/app_laravel/titanium-erp
ExecStart=/home/al/app_laravel/titanium-erp/scripts/backup-db.sh
```

`/etc/systemd/system/titanium-erp-backup.timer`:

```ini
[Unit]
Description=Daily Titanium ERP PostgreSQL Backup

[Timer]
OnCalendar=*-*-* 02:00:00
Persistent=true

[Install]
WantedBy=timers.target
```

Aktifkan timer:

```bash
sudo systemctl daemon-reload
sudo systemctl enable --now titanium-erp-backup.timer
sudo systemctl list-timers titanium-erp-backup.timer
```

---

## 4. Drill Verifikasi Restore (`--verify-only`)

Lakukan uji pulih berkala (minimal sebulan sekali) menggunakan flag `--verify-only` agar database produksi **tidak tersentuh**:

```bash
cd /home/al/app_laravel/titanium-erp
./scripts/restore-db.sh ./backups/postgres/<NAMA_FILE>.dump --verify-only
```

Yang dilakukan script pada mode `--verify-only`:

1. Memvalidasi file dump ada dan tidak kosong.
2. Memverifikasi bahwa `<NAMA_FILE>.dump.sha256` (jika tersedia) berisi tepat satu entri SHA-256 valid yang nama file targetnya cocok persis dengan nama file dump (mendukung format teks `  <file>` dan biner `*<file>`), lalu memverifikasi checksum-nya (pada mode `--verify-only`, file `.sha256` yang hilang hanya memunculkan peringatan; gunakan `--skip-checksum` untuk melewati verifikasi secara eksplisit).
3. Membuat database sementara `<DB_DATABASE>_verify_<UTC_TIMESTAMP>_<PID>`.
4. Menjalankan `pg_restore --exit-on-error --no-owner --no-privileges` ke database sementara.
5. Memastikan tabel inti (`public.users` dan `public.company_profiles`) tersedia.
6. Menghapus database sementara secara otomatis melalui `EXIT` trap (`DROP DATABASE IF EXISTS ... WITH (FORCE)`), baik saat berhasil maupun gagal.

---

## 5. Disaster Recovery / Restore Live (`--confirm`)

> **Peringatan:** Mode `--confirm` menjalankan `pg_restore --clean --if-exists --single-transaction --exit-on-error --no-owner --no-privileges` langsung ke database produksi (`DB_DATABASE`). Karena memakai `--single-transaction --exit-on-error`, seluruh proses restore berjalan secara atomik dalam satu transaksi (bila terjadi error di tengah proses, perubahan di-rollback). Script menolak restore live jika flag `--confirm` tidak diberikan, jika file `<NAMA_FILE>.dump.sha256` tidak ditemukan, atau jika isi `.sha256` tidak berisi tepat satu entri valid yang nama file targetnya cocok dengan `<NAMA_FILE>.dump` (kecuali flag eksplisit `--skip-checksum` diberikan).

Langkah pemulihan:

1. **Verifikasi dump terlebih dahulu dengan `--verify-only`:**
   ```bash
   cd /home/al/app_laravel/titanium-erp
   ./scripts/restore-db.sh ./backups/postgres/<NAMA_FILE>.dump --verify-only
   ```
2. **Hentikan service penulis (`app` dan `scheduler`) agar tidak ada transaksi/koneksi aktif selama restore:**
   ```bash
   docker compose -f docker-compose.prod.yml stop app scheduler
   ```
3. **Jalankan restore live dengan `--confirm` (pastikan file `<NAMA_FILE>.dump.sha256` berada di direktori yang sama):**
   ```bash
   ./scripts/restore-db.sh ./backups/postgres/<NAMA_FILE>.dump --confirm
   ```
   Jika file `.sha256` benar-benar hilang atau sengaja tidak tersedia setelah integritas dump dipastikan manual, tambahkan `--skip-checksum`:
   ```bash
   ./scripts/restore-db.sh ./backups/postgres/<NAMA_FILE>.dump --confirm --skip-checksum
   ```
4. **Jalankan kembali `app` dan `scheduler`:**
   ```bash
   docker compose -f docker-compose.prod.yml start app scheduler
   ```
5. **Verifikasi pasca-restore:**
   ```bash
   docker compose -f docker-compose.prod.yml ps
   curl -i http://127.0.0.1:${APP_PORT:-8090}/up
   docker compose -f docker-compose.prod.yml exec app php artisan migrate:status
   ```
   Pastikan endpoint `/up` mengembalikan `200 OK`, login admin berhasil, dan data transaksi utama sesuai titik waktu backup.

---

## 6. Pembersihan Audit Log Opsional (`activitylog:clean`)

Secara default, pembersihan otomatis audit log **dinonaktifkan** (`AUDIT_LOG_CLEAN_ENABLED=false`) untuk menjaga jejak forensik lengkap. Jika kebijakan retensi produksi mewajibkan penghapusan log lebih tua dari `clean_after_days` (`365` hari di `config/activitylog.php`):

1. Set `AUDIT_LOG_CLEAN_ENABLED=true` dan pastikan `DEMO_MODE=false` di `.env`.
2. Restart container `scheduler` agar membaca konfigurasi terbaru:
   ```bash
   docker compose -f docker-compose.prod.yml up -d scheduler
   ```
3. Scheduler akan menjalankan `activitylog:clean --force` setiap **Minggu pukul `04:00` `Asia/Jakarta`**.
