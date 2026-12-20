# Demo lokal

Data demo untuk laptop, tidak pernah untuk production. Seeder `KalaDemoSeeder` membangun properti
**Kala Surf Villas (KSV)** dengan menjalankan aplikasinya sendiri selama 10 hari terakhir: booking,
deposit, check-in, add-on, pembayaran, check-out, dan Night Audit setiap malam. Laporan punya riwayat
nyata, dan hari ini ada tamu datang, tamu pulang, serta tamu yang sedang menginap.

## Menyiapkan

Di `src/.env` lokal:

```
APP_URL=http://localhost:8080
MAIL_MAILER=smtp
MAIL_HOST=mailpit
MAIL_PORT=1025
PAYMENTS_LOCAL_CHECKOUT=true
```

Lalu (semua data lokal dihapus dan dibangun ulang):

```
docker compose up -d
docker compose exec app php artisan config:clear
docker compose exec app php artisan migrate:fresh --seed --seeder=KalaDemoSeeder
docker compose exec app npm run build
```

## Alamat

- Aplikasi staf: http://localhost:8080
- Booking engine: http://localhost:8080/book/KSV
- Kelola booking tamu: http://localhost:8080/book/KSV/manage
- Email yang terkirim (Mailpit): http://localhost:8025

## Login

Semua memakai kata sandi `KalaDemo2026!`.

| Peran | Email |
|---|---|
| Owner | owner@kala.demo |
| Manager | manager@kala.demo |
| Front desk | frontdesk@kala.demo |
| Housekeeping | housekeeping@kala.demo |
| Finance | finance@kala.demo |

## Isi data

- 3 tipe kamar (Garden Room, Ocean View Deluxe, Private Pool Villa), 11 kamar, deskripsi lengkap.
- Rate plan Best Available (Flexible, deposit 30%) dan Pay now and save 10% (Non-refundable).
- Pajak Service 10% dan PB1 10%.
- Add-on online: Breakfast, Airport pickup, Surf lesson, Surfboard rental. Item front desk: massage, Bintang, laundry.
- Kode promo: `SURF15` (15%), `STAY3` (IDR 300.000 untuk 3 malam atau lebih), `EARLYBIRD` (sudah berakhir).
- 30 reservasi dari booking engine, direct, Booking.com, Agoda, dan Expedia: 10 selesai, 1 no-show,
  2 batal (satu dibatalkan tamu online dengan deposit yang perlu di-refund), 6 sedang menginap
  (2 pulang hari ini, salah satunya masih punya tagihan), 3 datang hari ini, 8 akan datang.
- Pembayaran lewat payment gateway disimulasikan: tombol Pay Now membuka halaman pembayaran lokal.

Foto kamar tidak ikut di-seed. Upload sendiri di halaman Tarif, tombol Foto pada tiap tipe kamar.
