# Niskala Loyalty Stamp System

Aplikasi Laravel 13 (PHP 8.3+) untuk loyalty stamp pelanggan, dipakai bersama oleh semua outlet. Aplikasi ini punya **database sendiri** (`niskala_loyalty`, tabel ber-prefix `loyalty_`). Setiap outlet punya POS dan database POS sendiri. Loyalty tidak pernah membaca database POS: POS mengirim data order lewat `/api/pos/*`. Stamp dari outlet mana pun masuk ke kartu yang sama dan hadiahnya bisa ditukar di semua outlet.

## Aturan database

- Tabel migrasi Laravel bernama `loyalty_migrations`.
- Tidak ada foreign key ke tabel POS (`orders`, `users`, `menu_items`). `order_id`, `created_by`, dan `promo_menu_item_id` hanyalah id milik POS outlet itu, jadi selalu dibaca bersama `loyalty_outlet_id`. Kode order dan nama kasir disimpan sebagai teks (`order_code`, `cashier_name`), jadi tetap tampil walau order atau user dihapus di POS.
- `migrate:fresh` dan `db:wipe` masih diblokir di `AppServiceProvider`, untuk berjaga kalau `.env` masih menunjuk database POS lama.
- Test memakai database `niskala_loyalty_testing` (di `phpunit.xml`) dengan trait `DatabaseTransactions`, jadi semua perubahan di-rollback.
- Session dan cache memakai file, queue memakai sync.

## Setup

```sh
composer install
cp .env.example .env      # DB_DATABASE=niskala_loyalty
php artisan key:generate
mysql -uroot -e "CREATE DATABASE niskala_loyalty; CREATE DATABASE niskala_loyalty_testing"
php artisan migrate
php artisan db:seed       # admin dashboard pertama (LOYALTY_ADMIN_EMAIL/PASSWORD; lokal tanpa password: "password")
DB_DATABASE=niskala_loyalty_testing php artisan migrate   # database test
php artisan loyalty:outlet PUSAT --name="Outlet Pusat"   # outlet pertama = pusat; token tampil sekali
php artisan test
```

## Outlet

Setiap POS memanggil API dengan token outletnya sendiri. Yang disimpan hanya hash SHA-256 token itu (`loyalty_outlets.api_token_hash`).

```sh
php artisan loyalty:outlet                            # daftar outlet, jumlah stamp dan penukarannya
php artisan loyalty:outlet VOKASI --name="Vokasi"     # tambah outlet, cetak tokennya
php artisan loyalty:outlet VOKASI --new-token         # token baru, token lama langsung mati
php artisan loyalty:outlet KEMANG --hq                # pindahkan status pusat
php artisan loyalty:outlet VOKASI --deactivate        # POS outlet itu ditolak (401); --activate untuk membuka lagi
```

Token dipasang di `LOYALTY_API_TOKEN` pada `pos-backend/.env` outlet itu.

**Outlet pusat** (`is_hq`, hanya satu) mengatur aturan Stamp Card dan hadiahnya dari POS (Pengaturan → Program Promo). Outlet lain melihat pengaturan yang sama, read-only. Mereka hanya boleh memilih menu POS-nya sendiri untuk tiap hadiah (`loyalty_reward_menus`), karena id menu berbeda di tiap POS.

## Struktur

```
loyalty_outlets   1──< loyalty_stamps, loyalty_redemptions, loyalty_reward_menus
loyalty_customers 1──< loyalty_cards 1──< loyalty_stamps
loyalty_customers 1──< loyalty_redemptions >──1 loyalty_rewards 1──< loyalty_reward_menus
loyalty_cards     1──< loyalty_redemptions
loyalty_programs  (satu baris: stamp_card, aktif/mati + aturannya)
```

- **`loyalty_customers.phone_number`**: UNIQUE, disimpan dalam bentuk ternormalisasi (`6281234567890`) oleh `App\Support\WhatsAppNumber`.
- **`loyalty_customers.pin`**: hash bcrypt PIN pelanggan untuk `/verify`. `NULL` berarti masih PIN awal, yaitu 4 angka terakhir nomor HP (`6283123555526` → `5526`). Untuk reset PIN yang lupa, set kembali ke `NULL`.
- **`loyalty_cards`**: setiap pelanggan maksimal punya 1 kartu aktif. Aturan ini dijaga database lewat kolom generated `active_flag` dan unique key.
- **`loyalty_cards.slots` / `reward_slots`**: aturan yang dipakai kartu itu, disalin dari program saat stamp pertamanya. `slots` adalah jumlah stamp per kartu, dan `reward_slots` (`[{id, stamps}]`) adalah posisi tiap hadiah. Kalau aturan diubah, kartu yang sudah berjalan tetap memakai aturan lamanya; aturan baru berlaku untuk kartu berikutnya. `NULL` berarti kartu belum punya stamp dan ikut aturan saat ini.
- **`loyalty_cards.expires_at`**: kartu berlaku sesuai masa berlaku di Program Promo (default 3 bulan), dihitung sejak stamp pertamanya terbit, yaitu `created_at` stamp itu (saat dicatat sistem), bukan tanggal order (`stamped_at`). Berlaku sampai pukul 23:59:59 di hari terakhir. Contoh: stamp pertama terbit 16 November → berlaku sampai 16 Februari 23:59:59. Kalau bulan tujuannya tidak punya tanggal itu, dipakai hari terakhir bulannya (30 November → 28 Februari). Kartu tanpa stamp nilainya `NULL`. Setelah lewat, kartu menjadi `expired` (lihat aturan stamp di bawah).
- **`loyalty_stamps (loyalty_outlet_id, order_id)`**: UNIQUE, jadi satu order maksimal dapat 1 stamp. Order #12 di Kemang dan order #12 di Vokasi adalah dua order yang berbeda.

## Logic yang sudah ada

`App\Services\Loyalty\LoyaltyRegistrationService::registerOrRetrieve($nomorWa, $nama)` menjalankan alur pendaftaran:

1. Normalisasi nomor WhatsApp.
2. Jika nomor belum terdaftar: buat pelanggan baru dan kartu pertamanya.
3. Jika nomor sudah terdaftar: kembalikan pelanggan dan kartu aktifnya. Data pelanggan tidak diubah.
4. Jika pelanggan tidak punya kartu aktif: terbitkan kartu baru.

Semua langkah berjalan dalam satu transaksi. Pendaftaran nomor yang sama secara bersamaan tetap menghasilkan satu pelanggan dan satu kartu.

## Halaman pelanggan (`loyalty.coffeeniskala.com`)

| Rute | Fungsi |
|---|---|
| `/` | Dialihkan ke `/verify` |
| `GET /verify` | Langkah 1: form nomor HP dan Cloudflare Turnstile |
| `POST /verify` | Mencari kartu untuk nomor itu, lalu lanjut ke PIN |
| `GET /verify/pin` | Langkah 2: form PIN untuk nomor dari langkah 1 |
| `POST /verify/pin` | Mencocokkan PIN |
| `/verify-success/{customer_code}` | Kartu stamp pelanggan |
| `POST /verify-success/{customer_code}/pin` | Mengganti PIN awal |
| `GET /verify-success/{customer_code}/pin` | Form ganti PIN (menu "Ganti PIN" di bawah kartu) |
| `PUT /verify-success/{customer_code}/pin` | Mengganti PIN yang sudah pernah diganti, dengan PIN lama |

Halaman membaca `loyalty_customers` dan memeriksa token Turnstile ke Cloudflare. Halaman kartu hanya terbuka di sesi browser yang memverifikasi nomornya, dan `POST /verify`, `POST /verify/pin`, serta kedua rute ganti PIN dibatasi `throttle:10,1`. Yang tampil adalah kartu aktif, ditambah kartu penuh yang hadiahnya belum ditukar.

- **PIN:** PIN awal adalah 4 angka terakhir nomor HP. Selama PIN awal masih dipakai, kartu tampil blur (tanpa tanggal stamp) dan pelanggan wajib membuat PIN baru dulu. Setelah itu PIN bisa diganti lagi lewat menu "Ganti PIN", dengan memasukkan PIN lama. PIN salah 5 kali (di langkah PIN maupun di form ganti PIN) mengunci nomor itu selama 15 menit.
- **Verifikasi hanya mencari data, tidak mendaftarkan.** Nomor yang belum terdaftar ditolak dengan pesan. Pendaftaran tetap lewat kasir.
- **Teks untuk pelanggan memakai "nomor HP", bukan "nomor WhatsApp" atau "didaftarkan".** Pelanggan tidak mendaftar sendiri; mereka hanya menyebutkan nomor HP ke kasir saat memesan.
- **Tampilan form:** satu tema dengan kartu stamp (kelas `paper-card`). Nomor ditulis seperti pulpen di atas garis.
- **Halaman sukses tidak di-cache dan tidak diindeks** (`Cache-Control: no-store`, `noindex`).
- **Turnstile:** `.env.example` berisi kunci uji resmi Cloudflare yang selalu lolos. Untuk produksi, buat widget di dashboard Cloudflare untuk domain `loyalty.coffeeniskala.com`, lalu isi `TURNSTILE_SITE_KEY` dan `TURNSTILE_SECRET_KEY`.
- **Pengaturan produksi:** `APP_URL=https://loyalty.coffeeniskala.com`, `APP_ENV=production`, `APP_DEBUG=false`. Jalankan `npm run build` sebelum deploy.

### Tampilan kartu stamp

- **Komponen:** `<x-loyalty.stamp-card>` di `resources/views/components/loyalty/stamp-card.blade.php`, dengan style di `resources/css/app.css`.
- **Konsep:** kartu stamp cetak yang dicap barista, mengikuti desain `Kartu Loyalti Niskala 1.pdf`: kertas cokelat bata (`rust-600`, #89402D) dengan cetakan krem (`cream-100`, #FFEEDC), judul Fraunces. Halaman verifikasi/PIN memakai kertas dan warna yang sama. Hindari gradien, glow, dan efek 3D hiasan (tilt mengikuti kursor, kilau). Satu-satunya gerak 3D adalah membalik kartu, seperti kartu kertas yang dibalik.
  - Bagian cetak diam: bintang stamp, gambar hadiah di slotnya (roti kukus, gelas minuman; SVG di `public/images/card/`, diambil dari PDF), bagian "Kumpulkan", dan kotak "Pemilik kartu".
  - Yang ditambahkan orang bergerak: stiker produk ditempel satu per satu, tanggal ditulis pulpen (font Kalam), dan cap krem "Tukar" dihentakkan terakhir.
- **Interaksi:** tap atau hover slot untuk melihat keterangannya. Stiker produk bisa "dipegang": ditekan dan ditahan, stiker terangkat dari kartu; dilepas, stiker ditekan kembali sampai menempel. Script-nya di `resources/js/stamp-card.js`; tanpa JS kartu tetap tampil lengkap.
- **Voucher di belakang kartu:** kartu yang punya hadiah *Siap ditukar* punya dua sisi. Voucher (QR) dicetak di belakang. Kodenya tetap selama kartu berlaku (`NSKV1.<nomor kartu>.<stamp>.<tanda tangan>`, lihat `RewardVoucher`), dan saat dipindai kasir, POS otomatis mengisi nama dan nomor HP pelanggan. Tombol Tukar membalik kartu ke voucher hadiah itu. Ketuk sisi belakang (atau tekan Esc) untuk membaliknya lagi, dan kartu juga bisa dibalik dengan digeser ke samping. Tombol "Balik ke depan kartu" hanya untuk keyboard dan screen reader, dan baru terlihat saat difokus. Script-nya di `resources/js/card-flip.js`. Kartu tanpa hadiah siap ditukar hanya punya satu sisi dan tidak bisa dibalik. Tanpa JS, voucher tampil di bawah kartu.
- **Logo:** bunga Niskala ada di `public/images/brand/niskala-logo.png`, dibuat dari `Logo Niskala.png` di proyek `andalan-migration`.
  - Tampil lewat `<x-brand.logo class="size-12 text-rust-600" />`. File PNG dipakai sebagai mask, jadi warnanya mengikuti warna teks.
  - `public/favicon.ico` dan `public/images/brand/apple-touch-icon.png` dibuat dari logo yang sama.
- **Gambar stamp:** foto produk 400px WebP transparan di `public/images/stamps/`: latar putihnya dihapus (bayangan dan tutup gelas bening dibuat semi-transparan), jadi produk langsung menyatu dengan bintang stamp tanpa lingkaran putih. Foto baru perlu diproses dengan cara yang sama. Foto tiap slot mengikuti jenis hadiah yang dituju slot itu. Contoh: slot 1–5 menuju roti kukus di stamp ke-5, jadi pakai foto roti; slot 6–10 menuju minuman, jadi pakai foto minuman. Kalau tidak ada hadiah roti/minuman, dipakai urutan `stamp_images` di `config/loyalty.php`. Grid menyesuaikan jumlah slot (maksimal 5 per baris, baris dibuat rata).
- **Hadiah:** tersimpan di tabel `loyalty_rewards` dan diatur outlet pusat dari POS (Pengaturan → Program Promo): nama, posisi stamp, jenis (`kind`: roti / minuman / lainnya), dan aktif/mati. `config/loyalty.php` (`rewards`) hanya daftar awal. Bawaannya stamp ke-5 membuka **roti kukus gratis** dan stamp ke-10 membuka **minuman gratis**.
  - Hadiah ditukar terpisah. Mengambil hadiah pertama tidak mereset kartu; stamp tetap lanjut sampai kartu penuh.
  - Slot hadiah ditandai gambar jenisnya di kartu (gelas untuk minuman, roti kukus untuk roti; hadiah lain tetap bintang dengan namanya). Di bawah grid ada bagian "Kumpulkan" (*5 stamp untuk Roti Kukus GRATIS*), dengan status tiap hadiah di bawahnya: *x stamp lagi*, *Siap diambil* + tombol Tukar, atau *Sudah ditukar* / tanggal ditukar.
  - Hadiah yang belum pernah ditukar bisa dihapus. Yang sudah pernah ditukar hanya bisa dimatikan, supaya riwayatnya tetap utuh.
- **Pratinjau:** semua keadaan kartu bisa dilihat di `/preview/stamp-card`. Rute ini hanya ada di environment `local`.

## API untuk POS (`/api/pos/*`)

Dipanggil oleh pos-backend tiap outlet, dari server ke server, tidak pernah dari browser. Header: `Authorization: Bearer <token outlet>` (lihat [Outlet](#outlet)). Token yang tidak dikenal ditolak 401. Kalau belum ada satu pun outlet ber-token, jawabannya 503.

| Endpoint | Dipanggil saat | Hasil |
|---|---|---|
| `GET /api/pos/customers/{phone}` | Kasir mengetik nomor HP | `registered`, kartu (`stamps`/`slots`), `ready_rewards` (`id`, `stamps`, `label`, `count`, `promo_menu_item_id` outlet ini), `next_reward`, `stamp_min_order_total`. Tidak mendaftarkan nomor |
| `POST /api/pos/stamps` | Setelah order tersimpan | 201 untuk stamp baru, 200 kalau order itu sudah pernah dapat stamp. Nomor baru didaftarkan di sini |
| `POST /api/pos/redemptions` `{phone, reward_id, cashier_id?, cashier_name?, order_id?, order_code?, menu_name?}` | Kasir menukar hadiah | 201. Diambil dari kartu terlama yang hadiahnya siap. `reward_stamps` masih diterima sebagai pengganti `reward_id` |
| `GET /api/pos/vouchers/{code}` | Kasir memindai QR voucher | Pelanggan dan hadiah voucher itu |
| `GET /api/pos/program`, `PUT /api/pos/program` | Program Promo | Aturan, hadiah, `outlet`, `can_manage` (pusat atau bukan). `PUT` hanya untuk pusat |
| `POST /api/pos/rewards`, `PUT/DELETE /api/pos/rewards/{id}` | Program Promo | Tambah/ubah/hapus hadiah (pusat). `promo_menu_item_id` boleh diisi tiap outlet untuk menunya sendiri |
| `GET /api/pos/stamps`, `GET /api/pos/redemptions`, `GET /api/pos/members` | Riwayat dan daftar member | Per halaman, dengan kolom outlet; `?outlet=KODE` untuk satu outlet |

Isi `POST /api/pos/stamps` adalah salinan order dari POS, karena loyalty tidak bisa membaca database outlet:

```json
{
  "order_id": 1234, "order_code": "ORD-...", "order_type": "Offline",
  "order_date": "2026-12-09T10:15:00+07:00",
  "customer_phone": "0812...", "customer_name": "Budi",
  "total_with_tax": 125000, "lines_total": 110000,
  "bundle_lines_total": 0, "bundle_lines": [],
  "cashier_id": 7, "cashier_name": "fuad"
}
```

Penolakan dikirim sebagai `{message, reason}` dengan status 4xx. Contoh `reason`: `no_phone`, `order_type`, `below_minimum`, `daily_limit`, `invalid_phone`, `reward_not_ready`, `not_registered`, `not_hq` (403), `reward_in_use`.

**Aturan stamp** (diatur outlet pusat di Program Promo, tersimpan di `loyalty_programs`; nilai `.env` hanya nilai awal):

- Order bertipe `Offline` (hanya tipe ini yang menyimpan nomor HP), punya nomor HP, dan `total_with_tax` (yang dibayar pelanggan) ≥ minimal belanja. Status order tidak diperiksa.
- Satu order dapat satu stamp. Batas stamp per hari (menurut tanggal order, WIB) dihitung dari semua outlet; 0 berarti tanpa batas.
- Kartu yang mencapai jumlah stamp per kartu (2–20) menjadi `completed`, dan stamp berikutnya masuk ke kartu baru. Kartu `completed` berubah menjadi `redeemed` setelah semua hadiahnya ditukar. Order yang dibuat saat kartu masih penuh dan belum ditukar tidak dapat stamp (`last_blocked_at`).
- Posisi hadiah tidak boleh melewati jumlah stamp per kartu. Untuk memperpendek kartu, pindahkan atau hapus dulu hadiah yang ada di stamp terakhir.
- **Kedaluwarsa:** kartu `active` atau `completed` yang lewat `expires_at` menjadi `expired`. Stamp di kartu itu tidak dihitung lagi, jadi hitungannya mulai dari 0. Order berikutnya menjadi stamp 1 di kartu baru dengan masa berlaku yang baru. Hadiah yang belum ditukar di kartu itu hangus: tidak muncul di `ready_rewards`, penukarannya ditolak (`reward_not_ready`), dan voucher QR-nya berstatus `expired`.
  - Statusnya diperbarui saat kartu dipakai (stamp, penukaran, halaman kartu, scan voucher, cek nomor di POS). Selain itu `php artisan loyalty:expire-cards` dijalankan tiap jam lewat scheduler, jadi produksi butuh cron `* * * * * php artisan schedule:run`.
  - Di halaman pelanggan, kartu tampil dengan cap "Kedaluwarsa", tulisan "Berakhir <tanggal>", dan catatan bahwa stamp mulai lagi dari 0 di order berikutnya.

**Stamp yang terlewat:** pos-backend tidak menunggu jawaban loyalty saat menyimpan order. Order yang belum terkirim ditandai di POS (`orders.loyalty_synced_at` masih kosong) dan dikirim ulang oleh pos-backend tiap 5 menit, untuk order beberapa hari terakhir (`LOYALTY_SYNC_DAYS` di pos-backend). Karena stamp per order idempoten, kiriman ulang tidak menggandakan stamp.

**Lokal:** jalankan `php artisan serve` (port 8000). pos-backend memakai `LOYALTY_API_URL=http://127.0.0.1:8000/api/pos` dan token outletnya di `LOYALTY_API_TOKEN`.

**Produksi:** `LOYALTY_API_URL=https://loyalty.coffeeniskala.com/api/pos`, dengan token tiap outlet dari `php artisan loyalty:outlet`. Kalau domain ini diproteksi Cloudflare, buat WAF rule *skip* untuk path `/api/pos/*`, karena server tidak bisa melewati bot challenge.

## Pindah dari database POS

Dulu tabel `loyalty_*` ada di dalam database POS. Untuk memindahkannya (sekali saja, per server):

1. Backup database POS: `mysqldump --single-transaction --routines --triggers <db_pos> > backup.sql`.
2. Dengan `.env` yang masih menunjuk database POS, isi `LOYALTY_DEFAULT_OUTLET_CODE`/`NAME` (outlet yang memiliki data lama) dan `LOYALTY_POS_API_TOKEN` (token POS yang sekarang), lalu jalankan `php artisan migrate`. Migration ini melepas semua foreign key ke tabel POS, membuat outlet pusat dengan token itu, dan menyalin kode order serta nama kasir ke tabel loyalty.
3. Salin tabelnya ke database baru:
   ```sh
   mysql -e "CREATE DATABASE niskala_loyalty"
   mysqldump --single-transaction <db_pos> $(mysql -N -e "SHOW TABLES FROM <db_pos> LIKE 'loyalty\_%'") | mysql niskala_loyalty
   ```
4. Ganti `DB_DATABASE=niskala_loyalty`, jalankan `php artisan optimize`, lalu periksa (`php artisan loyalty:outlet`, cek nomor HP dari POS).
5. Pasang versi pos-backend yang mengirim data order, lalu jalankan migration-nya (`orders.loyalty_synced_at`).
6. Setelah semuanya jalan, hapus tabel `loyalty_*` dari database POS.

**Belum dibuat (menunggu spesifikasi bisnis):**

- item hadiah gratis di order POS (harga 0, stok dan HPP tetap terhitung). Saat ini tombol Tukar di kasir hanya mencatat penukaran di loyalty;
- aturan status order (saat ini semua status dapat stamp).
