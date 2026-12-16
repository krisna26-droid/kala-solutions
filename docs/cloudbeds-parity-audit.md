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
| Profil tamu (CRM) | Sebagian | Tambah tamu, dokumen paspor terenkripsi, anonimisasi UU PDP, laporan APOA, pencarian berhalaman, halaman profil dengan riwayat menginap, edit data tamu (C5.1), nilai tamu, VIP, preferensi, blacklist dengan peringatan (C5.2), pilih tamu lama di form reservasi (C5.3a), gabung profil duplikat (C5.3b) | Pilih tamu lama di quick-book tape chart; pencocokan otomatis tamu booking engine |
| Housekeeping | Sebagian | Ubah status kamar; penugasan kamar per petugas dan daftar tugas ramah ponsel (C6.1) | Tugas stayover otomatis; checklist; laporan kebersihan harian |
| Maintenance | Sebagian | Tiket OOO dengan sinkron inventaris; halaman tiket dengan prioritas, penugasan, penyelesaian bercatatan, dan riwayat (C6.2a); OOS yang tetap dijual tapi tidak diberikan ke tamu (C6.2b) | Laporan maintenance per kamar dan biaya perbaikan |
| Kas dan night audit | Ada | Buka/tutup shift kas, night audit manual | Night audit otomatis terjadwal dengan checklist; laporan selisih kas |
| Laporan | Sebagian | Analytics (occupancy, ADR, RevPAR) dan export CSV | Manager's report harian; laporan arrivals, departures, in-house; laporan keuangan per metode bayar; laporan pajak dan service charge; laporan sumber booking; forecast |
| Pajak dan biaya | Sebagian | Kalkulasi pajak Bali compound; pengaturan pajak dan service charge per properti (nett atau ++, preset Bali, contoh perhitungan) | Pajak per sumber reservasi dan per item; biaya nominal tetap (per malam, per tamu); opsi pajak ikut deposit |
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
2. Wizard check-in (verifikasi identitas, assign kamar bersih, deposit atau card hold). **Selesai:** wizard tiga langkah (kamar bersih sesuai tipe, dokumen identitas terenkripsi, ringkasan saldo dan deposit); properti bisa mewajibkan identitas; semua divalidasi sebelum ada perubahan. Card hold untuk incidentals bisa diminta langsung dari wizard (lihat C2.4).
3. Check-out dengan settle folio, kuitansi, early/late check-out. **Selesai:** halaman check-out dengan pembayaran tunai/EDC per folio oleh front desk (tanpa lebih bayar), biaya late check-out, early check-out yang melepas malam sisa setelah dikonfirmasi, kuitansi cetak dan email.
4. UI card hold di folio (mode simulasi).
5. Tutup link pembayaran saat menginap berakhir. **Selesai:** check-out, pembatalan, dan no-show membatalkan semua link pembayaran yang masih pending pada folio reservasi, termasuk meng-expire invoice di Xendit (Flywire live dilaporkan ke staf untuk ditutup di portal Flywire). Jika gateway menolak, check-out tetap selesai dan staf mendapat peringatan berisi nomor link. Pembayaran yang tetap masuk setelah folio ditutup dicatat sebagai kredit di folio, folio tetap tertutup, dan tercatat di audit log untuk refund. Card hold tidak tersentuh. Staf (izin keuangan) juga bisa membatalkan satu link pending secara manual dari halaman folio, dengan konfirmasi dua langkah, misalnya link yang tertinggal dari masa sebelum fitur ini ada. Belum: no-show otomatis dari Night Audit belum membatalkan link (pembayaran yang masuk tetap tertangkap sebagai pembayaran terlambat).

**C3. Kamar, tarif, dan ketersediaan**
1. Edit dan nonaktifkan tipe kamar dan rate plan; deskripsi dan foto kamar. **Sebagian:** edit, nonaktifkan, deskripsi, dan validasi kode ganda selesai; foto kamar belum.
2. Rate turunan dari BAR (persen atau nominal). **Selesai:** rate plan bisa diturunkan dari plan bertarif tetap pada tipe kamar yang sama, per persen atau nominal, malam per malam termasuk harga musiman induk, dengan opsi mengikuti restriksi induk; dipakai booking engine dan push ARI ke channel.
3. Kalender tarif dengan update massal (rentang tanggal, hari tertentu). **Selesai:** halaman Kalender Tarif dengan ubah massal per isian, beberapa plan, dan hari tertentu.
4. Allotment untuk agen atau grup.

**C4. Folio dan billing**
1. Katalog item dan add-on (POS sederhana) per properti. **Selesai (dasar):** katalog per properti (kode tetap, nama, kategori, harga, kena pajak atau tidak, aktif atau nonaktif) dan penjualan item × jumlah ke folio dengan harga dari katalog. Front desk bisa menjual item katalog dari halaman check-out. Belum: outlet/POS terpisah, stok.
2. Diskon (persen atau nominal) dengan alasan dan izin. **Selesai:** diskon per baris tagihan (tarif kamar atau tambahan) oleh peran keuangan, persen atau nominal, alasan wajib, service charge dan pajak baris itu ikut dipotong sebanding, dibatalkan lewat reverse sekaligus.
3. Invoice dan kuitansi PDF dengan identitas properti. **Selesai (dasar):** identitas penagih (nama badan usaha, alamat, telepon, email, NPWP, catatan kaki, logo) dan dokumen cetak/PDF lewat browser yang menyebut jenis baris dalam kata-kata, merangkum service charge dan pajak, dan menjadi kuitansi saat folio lunas dan ditutup. Nomor invoice berurutan dan invoice atas nama perusahaan selesai di C4.4. Belum: credit note, pro forma.
4. UI pengaturan pajak dan service charge. **Sebagian (C4.4a):** daftar pajak dan service charge per properti (jenis, tarif persen dengan desimal, urutan, compound, aktif atau nonaktif; kode tetap, tidak bisa dihapus), mode harga nett atau ++ untuk seluruh properti, preset Bali (Service 10% lalu PB1 10% compound), contoh perhitungan di halaman pengaturan, audit log. Jenis baris folio diambil dari jenis aturan, bukan tebakan dari kode. Belum: pajak per sumber dan per item (C4.4b, setelah katalog item C4.1), biaya nominal tetap, opsi pajak ikut dihitung dalam deposit.

**C5. Profil tamu**
1. Halaman profil dan edit tamu, pencarian. **Selesai:** direktori tamu kini berhalaman (25 per halaman) dengan pencarian di server yang mencocokkan setiap kata ke nama, email, atau telepon, sehingga nama lengkap seperti "Liam Connor" ketemu, dan karakter `%` atau `_` dicari apa adanya. Halaman profil menampilkan data kontak, kewarganegaraan, jenis dan negara dokumen, apakah nomor identitas tersimpan (nomornya tidak pernah dikirim ke browser), dokumen identitas, dan riwayat menginap di properti aktif sebagai pemesan atau tamu pendamping. Front desk, manager, dan owner bisa mengubah data tamu. Nomor identitas hanya diganti bila diisi, dan jenis serta negara dokumen wajib ada selama nomor tersimpan, karena blind index dibentuk dari ketiganya. Tamu yang sudah dianonimkan tidak bisa diubah. Audit log `guest.updated` hanya mencatat nama field yang berubah, bukan isinya. Tamu tenant lain tidak ditemukan (404).
2. Riwayat menginap dan total pengeluaran, preferensi, tag VIP/blacklist. **Selesai:** profil tamu menampilkan nilai tamu di properti aktif: jumlah menginap selesai, malam menginap (yang sedang berjalan dan yang selesai, sebagai pemesan atau pendamping), check-out terakhir, serta total tagihan dan yang sudah dibayar per mata uang dari folio reservasi yang dipesan tamu itu, termasuk biaya pembatalan. Staf yang mengelola tamu bisa menandai VIP dan menyimpan preferensi. Blacklist hanya bisa dipasang, dicabut, atau diubah alasannya oleh owner atau manager, alasan wajib, dan hanya memunculkan peringatan di halaman reservasi dan wizard check-in tanpa memblokir apa pun. Badge VIP dan blacklist tampil di direktori, profil, reservasi, dan check-in. Audit log `guest.flags_updated` mencatat nama field dan status kedua tanda, tanpa isi preferensi atau alasan. Anonimisasi UU PDP ikut menghapus preferensi dan alasan blacklist. Butuh migrasi (kolom `is_vip`, `is_blacklisted`, `blacklist_reason`, `preferences` di `guests`). Peringatan saat booking tamu lama tersedia lewat C5.3a.
3. Gabung profil duplikat. **Sebagian (C5.3a):** form reservasi staf bisa mencari tamu lama (setiap kata dicocokkan ke nama, email, atau telepon, minimal 2 huruf, maksimal 10 hasil, tamu yang sudah dianonimkan tidak ditawarkan, nomor identitas tidak pernah dikirim) dan membuat reservasi atas profil itu, sehingga riwayat, nilai tamu, dan tanda VIP atau blacklist mengikuti tamu. Peringatan VIP, preferensi, dan blacklist langsung tampil saat tamu dipilih. Data yang diketik di form tidak menimpa profil yang dipilih. Bila booking gagal, profil tamu lama tidak ikut terhapus. Hanya tamu tenant sendiri yang bisa dipilih. **Selesai (C5.3b):** owner atau manager bisa menggabungkan profil duplikat dari halaman profil. Kemungkinan duplikat (email, telepon, atau nama lengkap sama, tidak peka huruf besar-kecil) disarankan otomatis, dan profil lain bisa dicari manual. Profil yang dibuka dipertahankan. Reservasi yang dipesan duplikat, baris tamu pendampingnya (satu baris per tamu per reservasi, status pemesan ikut terbawa), dan dokumen identitasnya dipindah lebih dulu, karena dokumen terhapus otomatis (cascade) bila profil dihapus. Data kosong diisi dari duplikat, identitas hanya pindah sebagai satu set (jenis, negara, nomor) bila profil yang dipertahankan belum punya, VIP dan blacklist beserta alasannya tidak hilang, preferensi digabung. Lalu duplikat dihapus, semuanya dalam satu transaksi dengan lock. Profil yang sudah dianonimkan, profil tenant lain, dan penggabungan ke diri sendiri ditolak. Audit `guest.merged` mencatat id dan jumlah saja. Belum: quick-book tape chart dan booking engine masih selalu membuat profil baru.

**C6. Housekeeping dan maintenance**
1. Penugasan kamar ke petugas, tampilan mobile. **Selesai:** front desk, manager, dan owner mencentang kamar di papan housekeeping lalu menugaskannya ke staf berperan housekeeping di tenant yang sama, atau melepas penugasannya. Kamar yang sudah punya tugas terbuka (misalnya turnover dari check-out, meski bertanggal kemarin) dipindah tugasnya, tidak dibuat ganda; kamar tanpa tugas mendapat tugas baru untuk tanggal bisnis. Penugasan bersifat semua-atau-tidak: kamar properti lain atau petugas yang bukan housekeeping ditolak. Petugas housekeeping melihat "Tugas saya hari ini" dalam kartu besar yang nyaman di ponsel, bisa menandai mulai lalu selesai (kamar menjadi bersih dan tugas ditutup), dan tidak bisa memulai tugas orang lain atau membagi tugas. Papan menampilkan petugas tiap kamar dan filter kotor belum ditugaskan. Label status diterjemahkan dan filter "Out of Order" yang tidak pernah terisi dihapus. Audit `housekeeping.assigned`. Belum: tugas stayover harian otomatis, checklist per kamar.
2. Daftar dan riwayat tiket maintenance, prioritas, OOS. **Sebagian (C6.2a):** halaman Maintenance (menu baru) untuk semua yang mengurus kamar (front desk, housekeeping, manager, owner). Laporan masalah per kamar dengan prioritas (mendesak, tinggi, sedang, rendah), keterangan, dan petugas. Daftar tiket terbuka diurutkan dari yang paling mendesak lalu yang paling lama. Triase langsung di kartu tiket (prioritas, petugas, status dikerjakan). Penyelesaian wajib dengan catatan apa yang dikerjakan, mencatat siapa dan kapan, dan tiket menjadi riwayat yang tidak bisa diubah lagi. Menutup kamar (OOO) dan membukanya kembali mengubah inventaris yang dijual, sehingga hanya front desk, manager, dan owner. Hanya tiket properti aktif yang terlihat dan bisa diubah. Petugas harus staf tenant yang mengurus kamar. Audit `maintenance.created`, `maintenance.updated`, `maintenance.resolved`. Butuh migrasi (kolom `resolved_by`, `resolution_note`). **Selesai (C6.2b):** tiket bisa ditandai out of service (OOS) oleh siapa pun yang mengurus kamar. Kamar OOS tetap dijual (inventaris tidak berubah, berbeda dengan OOO) tetapi tidak diberikan ke tamu: tidak ditawarkan di wizard check-in maupun sebagai tujuan pindah kamar, ditolak bila dipaksa, dan tamu yang sudah ditempatkan di kamar itu tidak bisa check-in sampai dipindah atau tiketnya diselesaikan (daftar Front Desk menyebut alasannya). Satu tiket hanya bisa OOO atau OOS. Badge OOS tampil di papan housekeeping dan kartu tiket. Butuh migrasi (kolom `out_of_service`).

**C7. Laporan**
1. Manager's report harian. **Selesai:** halaman Laporan Manajer (akses keuangan: owner, manager, finance) untuk satu tanggal bisnis, default hari terakhir yang ditutup night audit. Isinya okupansi, ADR, dan RevPAR; pendapatan per jenis (kamar, add-on dan biaya, diskon, service charge, pajak) yang dihitung bersih, yaitu reversal mengurangi jenis tagihan yang dibatalkannya, diskon kamar mengurangi pendapatan kamar untuk ADR dan RevPAR, dan transfer antar folio tidak dihitung; uang diterima per metode (tunai dikurangi refund, EDC, online, refund transfer); serta kedatangan, keberangkatan, menginap malam itu, no-show, dan kedatangan yang dibatalkan. Setiap angka dibandingkan dengan hari yang sama minggu lalu dan bulan berjalan. Bisa dicetak. Catatan: tabel reservasi belum menyimpan waktu pembatalan, jadi yang dihitung adalah kedatangan hari itu yang batal, bukan pembatalan yang dibuat hari itu. Laporan Analytics kini memakai aturan pendapatan bersih yang sama (kelas `NetRevenue`), sehingga kedua laporan tidak bisa berbeda: pendapatan kamar dan add-on sudah dikurangi reversal dan diskonnya, pajak termasuk service charge, dan total sama dengan total pendapatan di Laporan Manajer, begitu juga ekspor CSV-nya.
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

## Temuan dari eksplorasi Cloudbeds langsung (2026-12-10)

Dijelajahi dalam mode baca saja dari akun milik Kala (properti Kala Surf Camp, Cloudbeds 8.383).
Tidak ada data yang dibuat atau diubah. Data tamu tidak dicatat. Yang dicatat hanya struktur fitur.
Halaman Taxes and Fees tidak bisa dibuka karena role akun dibatasi, jadi rincian form pajak belum terlihat.

**Pajak dan biaya (C4.4, prioritas berikutnya)**
- Pajak dan biaya dikelola di satu halaman pusat. Setelah itu ditempelkan ke tiap sumber reservasi
  (Website, Walk-In, Phone, Email, OTA). Contoh di properti ini: "10% Tax (Inclusive); 6% Service Charge (Inclusive)".
- Pajak bisa bersifat inklusif (sudah termasuk dalam harga) atau eksklusif.
- Item dan layanan (POS) punya pilihan "Apply Tax or Fee" per item.
- Kebijakan deposit punya opsi "sertakan pajak dan biaya dalam deposit".
- Gap Kala: belum ada UI. Tenant baru tidak punya aturan pajak sama sekali. Pajak berlaku untuk semua
  sumber, belum bisa dibedakan per sumber atau per item.

**Kebijakan (C1.5, C10.2)**
- Deposit: persentase, nominal tetap per kamar per malam, harga malam pertama, atau tanpa deposit. Ada opsi
  simpan kartu untuk dijaminkan dan opsi sertakan pajak. Gap Kala: nominal tetap dan opsi sertakan pajak.
- Pembatalan: bisa teks bebas atau aturan standar berjenjang. Tiap jenjang berisi tingkat biaya (penuh,
  sebagian, tanpa biaya), dasar perhitungan (deposit penuh, seluruh masa inap, persen deposit, persen masa
  inap, malam pertama), nominal, dan batas waktu "jika dibatalkan dalam ...". Bisa punya banyak kebijakan,
  lalu kebijakan dipilih per rate plan. Gap Kala: satu jenjang saja, belum ada dasar "persen deposit", dan
  belum per rate plan.
- Kedatangan dan keberangkatan: jam check-in dan check-out standar, jam late check-out, biaya late
  check-out (persen tarif malam atau nominal tetap). Gap Kala: jam belum ada, dan biaya late check-out
  masih diketik manual.
- Status default reservasi langsung (Confirmed atau Confirmation Pending), dengan opsi otomatis Confirmed
  saat pembayaran masuk. Gap Kala: belum ada status pending.
- Syarat dan ketentuan serta kebijakan privasi berupa teks multibahasa.

**Rate plan dan paket (C3)**
- Nama publik dan nama internal. Malam atau day use. Bisa turunan dari Base Rates atau dari paket lain
  (persen atau nominal).
- Kode promo dan link promo. Add-on yang termasuk dalam paket. Segmen pasar. Sumber yang boleh memakai.
  Kebijakan pembatalan. Deskripsi isi paket dan gambar.
- Interval bernama berisi tipe kamar, rentang tanggal, hari dalam minggu, min dan max LOS, cut-off,
  last minute booking, CTA, CTD, harga per tipe kamar, dan harga tamu tambahan (dewasa dan anak).
- Base Rates (BAR) dikelola sebagai interval bernama per tipe kamar, dengan fitur salin interval.

**Folio dan pembayaran (C2.4, C4)**
- Konfigurasi folio per sumber: banyak folio per reservasi dengan routing jenis transaksi ke folio
  tertentu (misalnya tarif kamar ke folio rahasia agen).
- Aksi pembayaran: otorisasi kartu, capture, alokasi pembayaran ke tagihan, void, refund, kuitansi atau
  invoice dengan Bill To (nama, Tax ID, alamat), dan catat pembayaran lama tanpa menagih kartu.
- Dokumen: Invoice, Pro Forma, Credit Note, Receipt. Logo kop, bahasa default, dan buat invoice otomatis
  atau manual.
- Cash drawer ganda (buat, buka, tutup, akses drawer terbuka) dan House Accounts.

**Produk (C4.1)**
- Item dan layanan (SKU, jenis, kode, kategori, harga, stok, titik reorder) dan kategori item.
- Add-on dengan jenis biaya per reservasi, per tamu, per tamu per malam, atau per kuantitas, ditampilkan
  saat booking manual dan di booking engine.

**Tamu (C5)**
- Status tamu (kategori internal), custom field (reservasi atau profil; tampil di booking, booking engine,
  kartu registrasi, invoice; wajib atau tidak; tanda PII), kartu registrasi yang bisa dicetak dengan field
  pilihan dan tanda tangan.

**Housekeeping (C6)**
- Daftar per kamar: kondisi (bersih atau kotor), terisi atau kosong, jam kedatangan, status front desk
  (stayover, turnover, check-out), petugas, do not disturb, catatan, filter, dan aksi massal (assign
  petugas, ubah kondisi).

**Laporan (C7)**
- Kelompok harian: rekonsiliasi user, perpindahan kamar, assignment kamar, rekonsiliasi pembayaran,
  no-show, in-house, departures, daily revenue, cashier, cancellation, arrivals, account balances,
  room rate. Ada juga laporan per sumber, segmen, rate plan, booking window, forecast in-house 14 hari,
  ringkasan housekeeping, dan dashboard performa. Ada langganan laporan terjadwal.

**Lainnya**
- Segmen pasar dengan kode dan grup, ditautkan ke rate plan.
- Penjadwalan email: kirim saat reservasi baru atau status berubah, atau N hari sebelum atau sesudah
  check-in dan check-out pada jam tertentu, dengan log pengiriman (C9).
- Distribusi: closeout, allotment, dan pemetaan mata uang per channel.
- Log aktivitas dan log organisasi (C10.3). Tiket internal dengan aturan eskalasi.

## Temuan pengujian produksi (tenant Kala QA, 2026-12-09)

Satu alur penuh berhasil diuji di produksi: reservasi, check-in, charge, pembayaran, Night Audit, early check-out, dan kuitansi.
Bug kecil dari pengujian ini diperbaiki di PR perbaikan QA:
- teks `\n` di header;
- tanggal bisnis yang tampil dengan jam;
- hitungan properti di panel admin;
- tombol payment link;
- urutan baris kuitansi;
- konfirmasi Night Audit dengan tanggal yang dikunci di server;
- pesan kuitansi yang jujur saat mailer masih `log`.

Sisa temuan yang masuk backlog:
- **Syarat go-live.** Email produksi belum aktif (`MAIL_MAILER=log`) dan menunggu akun Resend atas nama email perusahaan. Reply-To email tamu harus mengarah ke email properti masing-masing tenant.
- **C4.4.** UI pengaturan pajak dan service charge. Tenant baru belum punya aturan pajak sama sekali.
- **C2.5.** Payment link yang masih pending harus di-expire saat check-out dan saat folio ditutup. **Selesai** (lihat C2.5 di backlog).
- **C1.5.** Nominal deposit di kartu kebijakan masih dihitung ulang dari total terkini. Seharusnya yang ditampilkan adalah deposit saat booking dibuat.
- **Kecil.** Link "kembali" di halaman folio, label yang masih berbahasa Inggris, dan judul kuitansi.

## Perbaikan dari bug hunting (2026-12-11)

- Daftar reservasi tidak lagi membuat folio setiap kali dibuka. Sebelumnya, setiap baris di daftar ikut membuat folio, termasuk untuk reservasi yang sudah batal. Saldo kini dijumlahkan dari semua folio menginap (termasuk folio per kamar), bukan hanya folio induk. Daftar dipaginasi 50 baris per halaman, dengan filter status dan pencarian (kode, nama tamu, nama grup, nomor kamar) yang berjalan di server.
- Halaman dan aksi folio kini dibatasi ke properti aktif: lihat, invoice, tambah charge, catat pembayaran, pisah folio, reversal, transfer entri, buat link pembayaran, dan batalkan link. Sebelumnya, staf yang sedang bekerja di satu properti pada tenant multi-properti bisa melakukan semua aksi itu pada folio properti lain hanya dengan mengetahui ID-nya.
- Front desk kini bisa membuka dan menutup shift kas miliknya sendiri. Sebelumnya, pembayaran tunai saat check-out mewajibkan shift terbuka, padahal halaman shift hanya bisa diakses staf keuangan, sehingga front desk praktis tidak bisa menerima tunai. Staf keuangan tetap satu-satunya yang bisa menutup shift kasir lain, melihat semua shift, dan menjalankan Night Audit. Shift kas dan status housekeeping kamar kini juga dibatasi ke properti aktif.
- Booking engine tidak lagi memposting seluruh malam kamar ke folio saat tamu memesan. Sebelumnya, reservasi online yang dibatalkan tetap menanggung tagihan seluruh malam ditambah biaya pembatalan, dan reservasi yang dipendekkan atau dipindah tanggal oleh staf tetap menyimpan tagihan malam yang sudah tidak ada. Kini malam kamar diposting oleh Night Audit seperti reservasi lainnya; total dan sisa tagihan yang dilihat tamu dihitung dari harga per malam yang dikunci ditambah pajak (`App\Support\ReservationTotals`). Halaman konfirmasi tidak lagi membuat folio saat dibuka, folio dibuat hanya ketika ada deposit yang harus ditagih, dan folio yang sudah dibayar di muka kembali `open` ketika malam yang diposting melebihi pembayaran. Booking engine juga menolak tanggal check-in sebelum tanggal bisnis properti dan menginap lebih dari 30 malam, serta halaman pencarian tidak lagi menawarkan tanggal yang sudah lewat.
- Night Audit kini juga membatalkan link pembayaran yang masih terbuka pada reservasi yang ditandainya no-show, sama seperti no-show manual oleh staf. Sebelumnya, tamu yang tidak datang masih bisa membayar link deposit lama setelah reservasinya ditutup. Pembatalan di gateway dilakukan setelah audit selesai disimpan, sehingga penolakan gateway tidak membatalkan audit; link yang gagal ditutup disebutkan di pesan hasil Night Audit agar staf menutupnya dari dashboard gateway.
- Folio yang ditutup saat check-out kini final. Sebelumnya staf masih bisa menambah charge, mencatat pembayaran, memindah entri, memecah folio, dan membuat link pembayaran baru pada folio yang sudah ditutup, sehingga invoice yang sudah final berubah diam-diam dan folio tetap berstatus closed dengan saldo. Kini folio closed hanya menerima reversal (agar kesalahan tetap bisa dikoreksi dengan jejak audit), sementara pembayaran online yang terlambat tetap dicatat sebagai kredit seperti sebelumnya. Halaman folio menyembunyikan form posting dan menampilkan keterangan bahwa folio sudah ditutup.
- Booking engine dan quick-book di tape chart tidak lagi meninggalkan data tamu tanpa reservasi. Sebelumnya profil tamu (nama, email, telepon) dibuat lebih dulu dan tetap tersimpan ketika pembuatan reservasi gagal, misalnya karena unit terakhir terjual sesaat sebelumnya. Kini tamu yang dibuat khusus untuk pemesanan itu dihapus kembali bila pemesanan gagal, sama seperti booking dari front desk. Booking engine publik juga tidak lagi menampilkan pesan error internal ke tamu; hanya pesan konflik ketersediaan yang ditampilkan apa adanya.
- Pembatalan dari OTA kini diterima. Sebelumnya webhook OTA hanya bisa membuat booking: ketika tamu membatalkan di channel, reservasi di Kala tetap confirmed, kamar tetap terblokir sehingga unitnya tidak bisa dijual lagi, dan front desk menunggu tamu yang tidak akan datang. Kini event bertanda tangan `{"external_booking_id": "...", "status": "cancelled"}` ke `/webhooks/ota/{channel}/{property}` membatalkan reservasi lewat jalur yang sama dengan pembatalan front desk (kamar, malam, dan inventori dilepas, link pembayaran terbuka ditutup, tanpa fee karena booking channel tidak memakai policy properti). Event yang diulang dijawab `already_cancelled`, booking yang tidak dikenal dijawab 404, dan tamu yang sudah check-in tidak dibatalkan dari luar (409). Perubahan booking dari OTA kini juga diterima lewat event bertanda tangan dengan `"status": "modified"` dan isi booking lengkap: reservasi dipindah ke tanggal baru hanya bila semua malamnya tersedia (bila tidak, dijawab 409 dan tidak ada yang berubah), data kontak tamu dan total dari channel diperbarui, setiap perubahan dicatat di audit log, dan event yang sama diulang dijawab `already_applied`. Perubahan tipe kamar dari channel ditolak (409) agar dipindahkan staf dari halaman reservasi.
- Card hold (C2.4) kini bisa dipakai dari halaman folio oleh staf keuangan. Sebelumnya layanan card hold Xendit (otorisasi, capture, release, refund) sudah lengkap tetapi tidak punya satu pun halaman atau tombol, jadi tidak bisa dipakai. Kini staf bisa meminta card hold (deposit atau jaminan booking) dan mendapat link untuk dikirim ke tamu, meng-capture sebagian atau seluruh dana yang diotorisasi (tercatat ke folio), melepas hold dengan konfirmasi dua langkah, dan me-refund sebagian pembayaran online yang sudah tertagih, maksimal sisa yang belum direfund. Hold yang kedaluwarsa dalam 24 jam ditandai "segera kedaluwarsa" dan tidak pernah di-capture otomatis, sesuai keputusan sebelumnya. Card hold untuk incidentals kini juga bisa diminta front desk langsung dari wizard check-in (lihat catatan di bawah).
- Tipe kamar dan rate plan (C3.1) kini bisa diubah dan dinonaktifkan dari halaman Tarif & Inventori oleh owner dan manager. Sebelumnya keduanya hanya bisa dibuat: salah ketik nama atau harga tidak bisa diperbaiki, plan yang tidak dijual lagi tetap tampil, dan kode atau nomor kamar ganda membuat halaman error 500. Kini nama, kapasitas, tarif dasar, dan deskripsi tipe kamar bisa diubah (kode tetap, karena dipakai mapping OTA dan laporan); nama, meal plan, dan harga rate plan bisa diubah (kode dan tipe kamar tetap). Tipe kamar baru bisa dinonaktifkan setelah semua kamarnya nonaktif, dan tipe yang nonaktif tidak dijual lagi di booking engine, form reservasi baru, tambah kamar, maupun booking multi-tipe. Rate plan yang nonaktif tidak dikutip dan ditolak di checkout booking engine walau dikirim langsung; tipe kamar yang semua plannya dinonaktifkan tidak lagi dijual dengan tarif dasar (tarif dasar hanya berlaku untuk tipe yang memang tidak punya plan). Kode dan nomor kamar ganda kini dijawab dengan pesan validasi, setiap perubahan dicatat di audit log, dan reservasi yang sudah ada tetap memakai harga saat dipesan. Butuh migrasi (`room_types.description`, `room_types.is_active`). Foto kamar dan deskripsi di halaman booking engine masih menjadi langkah berikutnya.
- Card hold untuk incidentals kini bisa diminta dari wizard check-in oleh front desk. Sebelumnya card hold hanya ada di halaman folio yang khusus peran keuangan, jadi saat tamu datang tidak ada cara mengamankan kartunya. Kini langkah pembayaran di wizard punya bagian card hold: staf mengisi jumlah (diisi otomatis sekitar tarif satu malam), Kala membuat folio utama bila belum ada, lalu menampilkan link otorisasi untuk dibuka tamu di tablet meja depan atau dikirim ke ponselnya, dengan tombol salin, buka, dan cek status. Setelah tamu mengotorisasi, wizard menampilkan jumlah yang ditahan dan sampai kapan berlaku. Hanya satu hold boleh terbuka per reservasi (link yang belum dipakai atau hold yang sudah terotorisasi), sehingga klik ganda atau dua staf tidak mengirim dua link ke tamu. Card hold tidak wajib untuk check-in; capture dan release tetap di tangan staf keuangan dari halaman folio, yang kini juga mengenal tujuan hold "incidentals".
- Check-out kini menyelesaikan card hold yang masih aktif. Sebelumnya front desk bisa check-out dan menutup folio sementara kartu tamu masih ditahan, sehingga dana tamu tertahan sampai tujuh hari dan hold itu masih bisa di-capture ke folio yang sudah ditutup. Kini halaman check-out menampilkan kartu yang ditahan untuk menginap itu. Front desk bisa menagih tagihan ke kartu tersebut, maksimal sebesar saldo folio dan dana yang diotorisasi (sisa yang tidak ditagih otomatis kembali ke kartu tamu), atau melepas hold dengan konfirmasi. Check-out ditolak selama masih ada hold terotorisasi yang belum kedaluwarsa, termasuk early check-out, yang dicek sebelum malam tersisa dilepas. Otorisasi yang sudah kedaluwarsa tidak menghalangi check-out, dan link hold yang belum dipakai tamu hanya diberi peringatan karena akan kedaluwarsa sendiri.
- Rate turunan (C3.2). Sebelumnya setiap rate plan punya harga tetap sendiri, jadi rate non-refundable 10% di bawah BAR atau rate dengan sarapan sebesar BAR ditambah suplemen harus diketik ulang dan disamakan manual setiap kali BAR atau harga musimannya berubah. Kini rate plan bisa diberi harga "turunan dari plan lain": pilih plan induk bertarif tetap pada tipe kamar yang sama, lalu penyesuaian persen (mis. -10%) atau nominal (mis. +150.000). Harga dihitung malam per malam dari harga induk pada tanggal itu, termasuk override musiman induk; override yang dipasang pada plan turunan sendiri untuk suatu tanggal tetap menang. Secara default plan turunan juga mengikuti restriksi induk (stop sell, CTA, CTD, min/max LOS); bila plan turunan punya baris restriksi sendiri untuk tanggal itu, barisnya sendiri yang dipakai, dan opsi mengikuti restriksi bisa dimatikan. Hanya satu tingkat: plan turunan tidak bisa menjadi induk, dan plan yang sedang jadi induk harus tetap bertarif tetap. Mengubah harga induk ikut memperbarui tarif dasar plan turunannya. Booking engine dan push ARI ke channel memakai harga dan restriksi efektif yang sama (`RateRestrictionService::effectiveNights`). Reservasi yang sudah ada tetap memakai harga saat dipesan. Butuh migrasi (`rate_plans.parent_rate_plan_id`, `derived_type`, `derived_value`, `inherit_restrictions`).
- Kalender tarif dengan ubah massal (C3.3). Sebelumnya harga dan restriksi hanya bisa diatur per satu plan dan satu rentang tanggal, dan setiap simpan menimpa semua isian pada tanggal itu; tidak ada tampilan harga yang benar-benar dijual per malam. Halaman baru Kalender Tarif (`/rates/calendar`, peran manage_rates) menampilkan per tipe kamar jumlah kamar tersedia per malam dan, per rate plan, harga efektif yang dijual malam itu (termasuk plan turunan dan harga musiman induk) beserta penanda harga khusus, stop sell, CTA, CTD, min/max LOS, dan restriksi yang diwarisi dari plan induk; tampilan 7, 14, atau 30 hari dengan navigasi maju-mundur. Ubah massal memilih beberapa rate plan sekaligus, rentang tanggal (maksimal 366 hari), hari dalam seminggu, dan hanya isian yang ingin diubah (harga per malam diatur atau dihapus, min LOS, max LOS diatur atau dihapus, CTA, CTD, stop sell dinyalakan atau dimatikan); isian lain pada malam itu tidak berubah. Malam yang semua isiannya kembali ke default dihapus barisnya, sehingga plan turunan kembali mengikuti induknya. Perubahan bersifat semua-atau-tidak-sama-sekali: bila hasilnya membuat max LOS di bawah min LOS di malam mana pun, tidak ada yang disimpan. Setiap ubah massal dicatat di audit log. Sekalian diperbaiki: form restriksi lama gagal dengan error 500 bila min LOS dikosongkan, karena kolomnya tidak boleh kosong; kini dianggap 1 malam. Push ARI ke OTA tetap manual dari halaman Channel Manager.
- Katalog item (C4.1). Sebelumnya setiap biaya tambahan diketik manual (keterangan dan nominal), sehingga bir minibar yang sama bisa ditagih dengan harga berbeda oleh staf berbeda, dan tidak ada yang menghubungkan baris folio dengan barang yang dijual. Kini properti punya Katalog Item (`/items`, untuk owner, manager, dan finance): kode tetap dan unik per properti, nama, kategori (makanan & minuman, minibar, laundry, transportasi, spa, aktivitas, lainnya), harga, dan apakah kena pajak & service; item bisa diubah dan dinonaktifkan, semua tercatat di audit log. Di halaman folio ada kotak "Jual item katalog": pilih item dan jumlah, total terlihat sebelum disimpan, lalu harga dan perlakuan pajaknya diambil dari katalog di server (harga yang dikirim dari browser diabaikan). Baris folio mencatat item dan jumlahnya (`folio_entries.catalog_item_id`, `quantity`) untuk laporan per item nanti; mengubah harga katalog tidak mengubah baris yang sudah ada. Biaya ketik manual tetap tersedia. Butuh migrasi (tabel `catalog_items`, dua kolom di `folio_entries`).
- Front desk menjual item katalog saat check-out. Minibar biasanya dihitung saat tamu pulang, tetapi katalog item hanya bisa dijual dari halaman folio yang khusus peran keuangan. Kini halaman check-out punya bagian "Minibar & tambahan": front desk memilih item (dikelompokkan per kategori), jumlah, dan folio tujuan bila menginap punya lebih dari satu folio, lalu baris masuk ke folio dengan harga dan pajak dari katalog. Front desk hanya memilih item dan jumlah; harga dari browser diabaikan, dan biaya ketik manual tetap khusus peran keuangan. Hanya untuk tamu in-house, hanya folio terbuka milik menginap itu, hanya item aktif properti aktif. Logika penjualan dipakai bersama dengan halaman folio (`FolioService::sellCatalogItem`). Tanpa migrasi.
- Diskon (C4.2). Sebelumnya satu-satunya cara memberi potongan adalah me-reverse tagihan lalu mengetik ulang dengan harga lebih rendah: alasannya hilang, dan service charge serta pajak tetap dihitung dari harga penuh. Kini staf dengan izin keuangan (owner, manager, finance) bisa mendiskon satu baris tagihan (tarif kamar atau tambahan) dari halaman folio, per persen dari harga baris (sampai dua desimal) atau nominal, dengan alasan wajib. Kala memposting baris `discount` bernilai negatif yang terhubung ke baris tagihannya, plus potongan service charge dan pajak sebanding untuk baris pajak milik tagihan itu, semuanya dengan alasan, dan mencatatnya di audit log. Diskon tidak bisa melebihi sisa baris setelah diskon sebelumnya. Untuk membatalkan, reverse baris diskonnya: potongan pajaknya ikut dibatalkan; potongan pajak tidak bisa di-reverse sendirian, dan baris yang masih berdiskon tidak bisa di-reverse atau dipindah ke folio lain sebelum diskonnya dibatalkan. Agar ini mungkin, baris service charge dan pajak kini menyimpan baris induknya (`folio_entries.parent_entry_id`, butuh migrasi); baris lama yang belum terhubung tetap bisa didiskon, tetapi hanya baris tagihannya. Sekalian diperbaiki: halaman check-out serta kuitansi dan invoice menghitung "dibayar" dari tanda minus, sehingga diskon, pemindahan, dan reverse tagihan terbaca sebagai pembayaran; kini hanya pembayaran, refund, dan reverse-nya yang dihitung sebagai dibayar, selebihnya mengurangi total tagihan. Front desk tidak bisa memberi diskon.
- Invoice dan kuitansi dengan identitas properti (C4.3). Sebelumnya dokumen cetak folio hanya memuat nama dan kode internal properti, menampilkan kode jenis baris mentah (`payment_edc`, `room_charge`), dan berbahasa Inggris saja, sehingga tidak layak diserahkan ke tamu atau perusahaan. Kini owner mengisi Identitas invoice & kuitansi di Pengaturan: nama badan usaha, alamat, telepon, email penagihan, NPWP (15 atau 16 digit), catatan kaki seperti rekening transfer, dan logo (PNG, JPG, atau WEBP, maksimal 512 KB). Logo disimpan privat di volume storage dan disisipkan ke dokumen sebagai data URI, tidak pernah disajikan sebagai file publik; logo lama dihapus saat diganti. Dokumen kini dwibahasa Indonesia dan Inggris, siap cetak A4 atau simpan PDF dari browser, menyebut jenis setiap baris dalam kata-kata, merangkum service charge dan pajak yang termasuk dalam tagihan, menampilkan kamar dan tanggal menginap, dan berjudul KUITANSI bila folio sudah ditutup dan lunas, selain itu INVOICE. Email kuitansi saat check-out memakai dokumen yang sama tanpa tombol cetak. Semua isian identitas di-escape dan perubahannya dicatat di audit log. Butuh migrasi (tujuh kolom di `properties`). Catatan operasional: backup harian saat ini hanya database; logo ada di volume storage dan perlu ikut dibackup.
- Invoice resmi bernomor (C4.4). Sebelumnya dokumen folio berubah setiap kali dibuka dan hanya memakai nomor folio, jadi tidak ada invoice yang bisa dibukukan perusahaan: tidak bernomor urut, isinya tidak tetap, dan tidak bisa ditujukan ke perusahaan. Kini staf keuangan menerbitkan invoice dari halaman folio, atas nama tamu atau perusahaan (nama wajib, alamat, NPWP 15 atau 16 digit, email). Invoice mendapat nomor berikutnya per properti per tahun tanggal bisnis dengan format `INV-<KODE>-<TAHUN>-<00001>`, dikunci lewat baris properti sehingga dua penerbitan bersamaan tidak mendapat nomor sama, dan dijaga unique constraint. Isi dokumen dibekukan saat terbit (tabel `invoices`, kolom `document`), sehingga tagihan yang masuk belakangan tidak mengubahnya. Satu folio hanya boleh punya satu invoice yang berlaku; kesalahan diperbaiki dengan membatalkan (alasan wajib) lalu menerbitkan ulang dengan nomor baru, dan nomor tidak pernah dipakai ulang. Invoice batal tetap bisa dibuka dengan tanda BATAL dan alasannya. Penerbitan dan pembatalan dicatat di audit log. Dokumen folio biasa kini disebut "Cetak folio (draf)". Butuh migrasi (tabel `invoices`).
- Kredit tamu di folio kini bisa dikembalikan. Sebelumnya folio yang kelebihan bayar (deposit lebih besar dari tagihan setelah tamu pulang lebih awal atau menginap dipendekkan, atau pembayaran online yang masuk setelah check-out) tidak bisa diselesaikan: check-out menolaknya sebagai "saldo belum dibayar" dan staf tidak punya cara mencatat uang yang dikembalikan. Kini staf keuangan bisa mencatat refund tunai (keluar dari laci shift kasnya sendiri dan mengurangi kas yang diharapkan saat shift ditutup), EDC, atau transfer bank, maksimal sebesar kredit, termasuk pada folio yang sudah ditutup. Check-out kini menyebut kredit tamu secara jelas dan mengarahkan ke Refund.
- Total menginap (`estimated_total_minor`) kini selalu berisi yang dibayar tamu: harga per malam yang dikunci ditambah pajak dan service properti, dihitung per malam seperti Night Audit memposting. Sebelumnya hanya booking online yang menyimpan total termasuk pajak, sedangkan booking staf dan setiap perubahan tanggal atau kamar menyimpan harga kamar saja, sehingga fee pembatalan, fee no-show, dan deposit untuk menginap yang sama bisa berbeda tergantung cara dipesan atau diubah. Keputusan bisnis (2026-12-11): fee dan deposit dihitung dari total termasuk pajak. Untuk properti dengan harga nett (pajak sudah termasuk), total tetap sama dengan harga kamar. Booking OTA tetap memakai total dari channel. Reservasi lama yang masih confirmed atau in-house diselaraskan sekali dengan `php artisan kala:recompute-stay-totals` (tanpa opsi hanya melaporkan; `--apply` menulis dan mencatat audit log per reservasi; `--property=KODE` untuk satu properti). Reservasi yang harga per malamnya belum pernah dikunci dilewati dan dilaporkan.

## Temuan smoke test produksi (2026-12-13)

Setelah deploy PR57 sampai PR66, halaman baru diuji langsung di tenant Kala QA.

- Jam di halaman Maintenance tampil dalam UTC (laporan pukul 13:48 WITA terbaca 05:48). Hal yang sama terjadi pada waktu sinkronisasi dan log Channel Manager, batas waktu dan waktu bayar di halaman konfirmasi booking tamu, serta waktu purge dokumen dan kirim laporan APOA. Semua kini ditampilkan dalam zona waktu properti lewat `App\Support\LocalTime` (zona tidak dikenal jatuh ke UTC). Waktu yang dikirim sebagai ISO tetap dikonversi oleh browser.
- Sisa label bahasa Inggris di Direktori Tamu (aksi per baris, dialog hapus permanen dan anonimisasi, form tamu baru, unggah dokumen, tab APOA) kini mengikuti pilihan bahasa.
- Link pembayaran uji `KQA-20261209090549-IBX4BU` yang tertinggal pending di Kala QA dibatalkan dari halaman folio.

