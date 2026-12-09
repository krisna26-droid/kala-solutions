# Audit Paritas Fitur: Kala PMS vs Cloudbeds

Tanggal audit: 2026-12-07 (setelah PR #15, `eba95fc`).
Target: fungsi dan alur kerja setara Cloudbeds untuk hotel kecil dan menengah di Bali,
dengan identitas, teks, dan desain Kala sendiri (fungsi ditiru, merek dan tampilan tidak).

Status: **Ada** = berfungsi dan teruji; **Sebagian** = ada tapi dangkal atau tanpa edit;
**Belum** = tidak ada.

Integrasi API sungguhan (Xendit live, Flywire live, Channex) sengaja ditunda sampai menjelang
go-live; selama pembangunan semua pembayaran dan OTA berjalan di mode simulasi.

## Ringkasan per modul

| Modul | Status | Yang sudah ada | Gap utama |
|---|---|---|---|
| Reservasi | Sebagian | Buat (multi-kamar), check-in, check-out, batal, no-show, quick-book dan drag-move di tape chart | Halaman detail; ubah tanggal, kamar, tamu, rate plan dengan hitung ulang harga; catatan; sumber dan segmen; add-on; booking grup; kebijakan batal dan deposit |
| Front desk | Sebagian | Angka arrivals, departures, in-house di dashboard | Daftar kerja arrivals, departures, in-house; wizard check-in (identitas, assign kamar, deposit); check-out dengan settle folio; early/late check-out |
| Kalender dan tape chart | Ada | Matriks 100 kamar x 90 hari, drag-move, quick-book, realtime Reverb | Tampilan blok OOO dan status housekeeping di grid; filter tipe kamar |
| Folio dan billing | Sebagian | Charge, pembayaran manual dan online, reversal, split, transfer entry, invoice, payment link, card hold (backend) | UI card hold; katalog item dan add-on (POS sederhana); diskon; kuitansi; invoice PDF dengan identitas properti |
| Tarif dan ketersediaan | Sebagian | Rate plan per tipe kamar (tarif dasar, meal plan, extra person), restriksi (CTA, CTD, min/max LOS, stop sell), inventaris harian | Edit dan nonaktifkan rate plan; rate turunan (persen atau nominal dari BAR); tarif musiman; update massal di kalender tarif; allotment |
| Kamar dan tipe kamar | Sebagian | Tambah tipe kamar, tambah kamar, aktif/nonaktif kamar (dengan sinkron inventaris) | Edit dan hapus tipe kamar; foto, fasilitas, deskripsi untuk booking engine; lantai dan fitur kamar |
| Profil tamu (CRM) | Sebagian | Tambah tamu, dokumen paspor terenkripsi, anonimisasi UU PDP, laporan APOA | Halaman profil; edit; riwayat menginap dan pengeluaran; preferensi; tag VIP/blacklist; gabung duplikat; cari |
| Housekeeping | Sebagian | Ubah status kamar | Penugasan per petugas; checklist; tampilan mobile petugas; laporan kebersihan harian |
| Maintenance | Sebagian | Buat dan selesaikan tiket OOO (dengan sinkron inventaris) | Daftar dan riwayat tiket; prioritas; penugasan; OOS (out of service) tanpa memblok inventaris |
| Kas dan night audit | Ada | Buka/tutup shift kas, night audit manual | Night audit otomatis terjadwal dengan checklist; laporan selisih kas |
| Laporan | Sebagian | Analytics (occupancy, ADR, RevPAR) dan export CSV | Manager's report harian; laporan arrivals, departures, in-house; laporan keuangan per metode bayar; laporan pajak dan service charge; laporan sumber booking; forecast |
| Pajak dan biaya | Sebagian | Kalkulasi pajak Bali compound (inklusif/eksklusif) | UI pengaturan pajak dan service charge per properti |
| Booking engine | Sebagian | Pencarian ketersediaan, checkout, konfirmasi, email konfirmasi, rate limit | Pilihan rate plan; add-on; kode promo; galeri dan deskripsi kamar; tamu ubah atau batalkan booking; widget untuk website hotel |
| Channel manager | Sebagian | Koneksi, mapping, push ARI, webhook masuk teruji (simulasi) | Log sinkronisasi yang bisa dibaca staf; status per channel (integrasi Channex menyusul) |
| Komunikasi tamu | Belum | Email konfirmasi booking engine | Template email (konfirmasi, pra-kedatangan, pasca-menginap); pengiriman otomatis terjadwal; log email |
| Pengguna dan peran | Sebagian | Tambah staf, ubah role, RBAC fail-closed, 2FA | Edit dan nonaktifkan staf; reset password; log aktivitas per user |
| Multi-properti | Ada | Ganti properti, cabang baru, isolasi tenant | - |
| Kebijakan properti | Belum | - | Kebijakan pembatalan, deposit, check-in/out time, anak, hewan; tampil di booking engine dan konfirmasi |

## Backlog Fase C (urutan pengerjaan)

Setiap butir adalah satu PR, ditulis test-first. Urutan mengikuti pemakaian harian staf hotel.

**C1. Siklus reservasi**
1. Halaman detail reservasi (tamu, kamar, tanggal, folio, riwayat status, audit). **Selesai.**
2. Ubah tanggal dan kamar dengan cek ketersediaan dan hitung ulang charge kamar. **Selesai** (pindah kamar di tengah masa inap/split stay belum). Harga tiap malam terkunci saat dipesan dan dipakai Night Audit, sehingga perubahan tarif atau upgrade gratis tidak mengubah tagihan tamu.
3. Ubah tamu (utama dan tambahan), jumlah dewasa/anak, catatan internal. **Selesai.**
4. Sumber dan segmen booking (walk-in, telepon, email, OTA, website). **Sebagian:** sumber booking bisa diubah dari daftar tetap; segmen pasar belum.
5. Kebijakan pembatalan dan deposit per rate plan; biaya batal dan no-show otomatis ke folio. **Sebagian:** kebijakan default per properti, ketentuan disalin ke tiap booking, biaya batal dan no-show otomatis ke folio (termasuk Night Audit), pembebasan biaya oleh peran keuangan. Deposit saat booking (tanpa deposit, malam pertama, persen, atau penuh) ditagih booking engine sesuai kebijakan, dan ketentuan tampil ke tamu sebelum membayar, di halaman konfirmasi, dan di email. Belum: kebijakan per rate plan (menunggu C3).
6. Booking grup (satu master, banyak kamar, satu atau banyak folio). **Selesai:** nama grup, tambah kamar (dengan harga grup per malam untuk peran tarif) dan lepas kamar pada reservasi yang sudah ada. Folio per kamar: tiap kamar dapat folio sendiri dan Night Audit memposting ke sana, folio induk tetap untuk tagihan bersama. Form reservasi baru memesan beberapa tipe dan jumlah kamar sekaligus, dengan nama grup, jumlah tamu, sumber, catatan, dan harga grup.

**C2. Front desk harian**
1. Daftar kerja arrivals, departures, in-house dengan aksi cepat. **Selesai:** halaman Front Desk per tanggal bisnis dengan kesiapan kamar dan saldo semua folio; check-in tidak bisa sebelum tanggal kedatangan; check-out mewajibkan semua folio lunas lalu menutup semuanya; check-in dan check-out dibatasi ke properti aktif.
2. Wizard check-in (verifikasi identitas, assign kamar bersih, deposit atau card hold). **Selesai:** wizard tiga langkah (kamar bersih sesuai tipe, dokumen identitas terenkripsi, ringkasan saldo dan deposit); properti bisa mewajibkan identitas; semua divalidasi sebelum ada perubahan. Pemasangan card hold dari wizard menunggu C2.4.
3. Check-out dengan settle folio, kuitansi, early/late check-out. **Selesai:** halaman check-out dengan pembayaran tunai/EDC per folio oleh front desk (tanpa lebih bayar), biaya late check-out, early check-out yang melepas malam sisa setelah dikonfirmasi, kuitansi cetak dan email.
4. UI card hold di folio (mode simulasi).

**C3. Kamar, tarif, dan ketersediaan**
1. Edit dan nonaktifkan tipe kamar dan rate plan; deskripsi dan foto kamar.
2. Rate turunan dari BAR (persen atau nominal).
3. Kalender tarif dengan update massal (rentang tanggal, hari tertentu).
4. Allotment untuk agen atau grup.

**C4. Folio dan billing**
1. Katalog item dan add-on (POS sederhana) per properti.
2. Diskon (persen atau nominal) dengan alasan dan izin.
3. Invoice dan kuitansi PDF dengan identitas properti.
4. UI pengaturan pajak dan service charge.

**C5. Profil tamu**
1. Halaman profil dan edit tamu, pencarian.
2. Riwayat menginap dan total pengeluaran, preferensi, tag VIP/blacklist.
3. Gabung profil duplikat.

**C6. Housekeeping dan maintenance**
1. Penugasan kamar ke petugas, tampilan mobile.
2. Daftar dan riwayat tiket maintenance, prioritas, OOS.

**C7. Laporan**
1. Manager's report harian.
2. Laporan keuangan per metode bayar, pajak dan service charge.
3. Laporan sumber booking dan forecast occupancy.

**C8. Booking engine**
1. Pilihan rate plan dan kebijakan di halaman pemesanan.
2. Add-on dan kode promo.
3. Galeri dan deskripsi kamar; tampilan mobile.
4. Tamu dapat melihat, mengubah, atau membatalkan booking sendiri.

**C9. Komunikasi tamu**
1. Template email per properti (konfirmasi, pra-kedatangan, pasca-menginap).
2. Pengiriman otomatis terjadwal dan log email.

**C10. Pengaturan dan pengguna**
1. Edit, nonaktifkan, dan reset password staf.
2. Kebijakan properti (jam check-in/out, anak, hewan).
3. Log aktivitas per user.

## Setelah Fase C (menjelang go-live)

Xendit live (aktivasi Cards dan manual capture), jaminan booking dengan tokenisasi kartu,
multi-currency Flywire, integrasi Channex, dan pengaman yang menolak link pembayaran
simulasi di produksi.
