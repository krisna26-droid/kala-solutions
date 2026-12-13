# Kala Solutions PMS

Property Management System (PMS) SaaS multi-tenant untuk hotel, villa, dan guest house di Bali. Targetnya adalah alur kerja harian setara Cloudbeds dalam skala yang lebih kecil, dengan pembayaran lokal dan internasional lewat Xendit dan Flywire.

Status per modul dibandingkan Cloudbeds dicatat di [docs/cloudbeds-parity-audit.md](docs/cloudbeds-parity-audit.md).

## Fitur utama

- **Multi-tenant dan multi-properti**: isolasi data per tenant secara fail-closed, beberapa properti per tenant, dan portal platform admin dengan impersonasi read-only.
- **Reservasi**: tape chart interaktif, halaman detail reservasi, ubah tanggal dan pindah kamar dengan hitung ulang harga, tamu pendamping, jumlah tamu, sumber booking, serta riwayat audit.
- **Kebijakan pembatalan dan deposit**: ketentuan disalin ke tiap booking. Biaya batal dan no-show otomatis masuk folio. Pembebasan biaya hanya oleh peran keuangan.
- **Inventaris dan tarif**: inventaris harian per tipe kamar, rate plan, restriksi (CTA, CTD, LOS, stop sell), dan out-of-order.
- **Folio dan keuangan**: ledger append-only dalam satuan minor, pajak Bali (service charge dan PB1), split folio, cash shift, dan Night Audit.
- **Pembayaran**: link pembayaran Xendit dan Flywire per properti, card hold (authorize, capture, release, refund), dan webhook idempoten.
- **Booking engine publik**: cari ketersediaan, pesan, bayar deposit, halaman konfirmasi, dan email.
- **Channel manager**: push ARI dan penerimaan booking OTA lewat webhook HMAC. Integrasi Channex menyusul.
- **Kepatuhan**: dokumen identitas terenkripsi dengan auto purge, laporan APOA, dan hak hapus data tamu (UU PDP).
- **Keamanan akses**: RBAC berbasis Spatie Permission (owner, manager, front_desk, housekeeping, finance), 2FA TOTP, rate limiting, dan trusted proxy.
- **Dwibahasa**: antarmuka staf dalam bahasa Indonesia dan Inggris.

## Stack

| Lapisan | Teknologi |
| --- | --- |
| Backend | Laravel 13, PHP 8.4 |
| Frontend | Inertia v3, React 19, Tailwind CSS 4, Vite |
| Database | MySQL 8.4 |
| Cache, queue, realtime | Redis 7, Laravel Reverb |
| Infrastruktur | Docker Compose, Nginx, Traefik (opsional) |

## Struktur repository

```
.
├── src/                    Aplikasi Laravel (app, routes, resources/js, tests)
├── docker/                 Konfigurasi image PHP, Nginx, MySQL, Redis
├── docs/                   Audit kesetaraan Cloudbeds dan ADR
├── scripts/                Deploy dan backup produksi
├── docker-compose.yml      Lingkungan pengembangan lokal
└── docker-compose.prod.yml Lingkungan produksi
```

## Menjalankan secara lokal

Prasyarat: Docker Desktop (atau Docker Engine dengan Compose v2) dan Git.

```bash
git clone https://github.com/krisna26-droid/kala-solutions.git
cd kala-solutions

# 1. Siapkan file environment dari template (jangan pernah di-commit)
cp .env.docker.example .env
cp src/.env.example src/.env

# 2. Jalankan kontainer
docker compose up -d --build

# 3. Instal dependensi dan siapkan aplikasi
docker compose exec app composer install
docker compose exec app php artisan key:generate
docker compose exec app php artisan migrate
docker compose exec app php artisan db:seed --class=KalaPilotSeeder   # data contoh, opsional

# 4. Build frontend
docker compose exec app npm install
docker compose exec app npm run build
```

Aplikasi berjalan di <http://localhost:8080>. Port bisa diubah lewat `APP_PORT` di `.env`. Akun owner untuk data contoh tercantum di `src/database/seeders/KalaPilotSeeder.php` dan hanya untuk lingkungan lokal.

## Testing

Semua perubahan ditulis test-first. Test baru harus terbukti gagal di kode lama sebelum perbaikan diterapkan.

```bash
docker compose exec app php artisan test
docker compose exec app php artisan test --filter=BookingPolicyTest
```

CI (GitHub Actions) menjalankan seluruh test suite dengan MySQL 8.4 setiap kali ada push ke `master` dan setiap pull request ke `master`.

## Deploy produksi

Produksi memakai `docker-compose.prod.yml` dengan image yang dibangun ulang (immutable) dan `scripts/deploy.sh`.

1. Salin `.env.production.example` menjadi `.env.production` di server, lalu isi semua nilai `REPLACE_`.
2. **Backup database** dengan `scripts/backup-mysql.sh` sebelum setiap deploy yang membawa migration, dan **backup storage** (logo properti, dokumen identitas tamu yang terenkripsi) dengan `scripts/backup-storage.sh`.
3. Jalankan `scripts/deploy.sh`.

Catatan penting:
- Jangan pernah mengganti `APP_KEY` di produksi. Kunci ini mengenkripsi secret 2FA dan kredensial payment gateway per properti.
- Port MySQL dan Redis tidak boleh dipublikasikan ke host.
- Backup terjadwal: jalankan kedua script backup dari cron di server, misalnya pukul 06.30 dan 18.30, dari folder `/opt/kala-solutions`. Backup storage hanya bisa dipulihkan pada instalasi dengan `APP_KEY` yang sama, karena dokumen tamu tetap terenkripsi.

## Keamanan

- File `.env` dan `.env.*` tidak pernah di-commit. Hanya template `*.example` yang ada di repository.
- Kredensial Xendit dan Flywire disimpan terenkripsi per properti di database, bukan di file environment.
- Laporkan celah keamanan secara pribadi ke pemilik repository, bukan lewat issue publik.

## Alur kerja

- Satu fitur per branch dan pull request, dengan nama seperti `feat/...`, `fix/...`, atau `chore/...`.
- PR hanya di-merge jika seluruh test lolos.
- Keputusan arsitektur dicatat sebagai ADR di `docs/adr/`.

## Lisensi

Belum ada lisensi. Hak cipta dimiliki pemilik repository, dan kode ini tidak boleh dipakai ulang tanpa izin tertulis.
