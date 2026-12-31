# Cantum OnePay

Pesan dan bayar dari meja (QR/NFC) sekaligus **POS Kasir (dine-in & takeaway)** untuk restoran dan kafe. Pelanggan memindai QR di meja atau memesan lewat kasir, membayar dengan tunai, EDC, QRIS, atau virtual account (Kasera Pay). Pesanan yang sudah dibayar muncul otomatis di dashboard staf pada denah meja dan layar dapur/bar. Satu instalasi untuk satu resto, dengan banyak cabang di dalamnya.

Laravel 12, PHP 8.2+, MySQL. Tujuan dan aturan produk ada di [`../goal.md`](../goal.md).

## Memasang (Produksi)

Panduan lengkap untuk Hostinger: [`docs/DEPLOY-HOSTINGER.md`](docs/DEPLOY-HOSTINGER.md).

```bash
composer install --no-dev --optimize-autoloader
php artisan onepay:install
```

`onepay:install` memeriksa server, menulis `.env` produksi, membuat tabel, brand, cabang pertama, dan akun owner. Aman dijalankan ulang.

Satu cron wajib, setiap menit:

```
* * * * * php /path/ke/onepay/artisan schedule:run >> /dev/null 2>&1
```

Jadwal otomatis yang berjalan lewat `schedule:run`:
- **Setiap menit**: `onepay:expire-orders` (menutup pesanan QR & POS gateway belum dibayar yang lewat batas waktu) dan heartbeat scheduler.
- **03:30 harian**: `onepay:backup` (backup DB terkompresi, retensi default 14 hari).
- **03:45 harian**: `onepay:prune-logs` (bersihkan log teknis lama saja; transaksi terbayar, refund, dan audit log tidak pernah dihapus).

## Perintah Artisan

| Perintah | Fungsi |
|---|---|
| `php artisan onepay:install` | Pemasangan awal (interaktif atau lewat opsi) |
| `php artisan onepay:doctor` | Periksa kesiapan produksi; `--json` untuk dipantau mesin |
| `php artisan onepay:backup` | Backup database ke `storage/app/backups` |
| `php artisan onepay:expire-orders` | Tutup pesanan belum dibayar yang lewat batas waktu (tiap menit) |
| `php artisan onepay:prune-logs` | Bersihkan log webhook (`>90h`), scan QR (`>180h`), dan order expired tanpa bayar (`>90h`); dukung `--dry-run` |
| `php artisan onepay:simulate-webhook KODE` | Kirim webhook Kasera palsu bertanda tangan (hanya non-produksi) |

Kartu **Kesehatan sistem** di Pengaturan (owner) menampilkan hasil `onepay:doctor`.

## Cara Penggunaan Fitur Backend Terbaru

### 1. Switch Cabang Aktif (`ActiveBranch`)
- Endpoint: `POST /staff/branch/switch` dengan payload `branch_id` (rate limit `30/menit`, CSRF aktif, anti-enumeration `403`, anti open-redirect).
- Variabel view otomatis di `layouts.staff`: `$activeBranch`, `$accessibleBranches`, `$canSwitchBranch`.
- Konteks cabang bertahan antar halaman (`Dashboard`, `Kitchen`, `Refund`, `Tables`, `Menu`) dan tetap mendukung `?branch=ID` di URL.
- Detail lengkap: [`docs/SWITCH-CABANG.md`](docs/SWITCH-CABANG.md).

### 2. POS Kasir REST API (`/staff/api/pos/*`)
Untuk role `owner`, `manager`, dan `cashier` (sesuai akses cabang):
- `GET /staff/api/pos/bootstrap?branch=ID` — ambil menu cabang, kategori, meja aktif, promo, aturan cabang, dan metode bayar (`cash`, `edc`, QRIS/VA aktif).
- `POST /staff/api/pos/quote` — hitung ulang subtotal, diskon, service, pajak, pembulatan, dan total tanpa menyimpan.
- `POST /staff/api/pos/orders` — buat transaksi `dine_in` / `takeaway` (`cash`, `edc`, atau `qris`/`va_*`). Kirim header `Idempotency-Key` untuk anti double-submit (`200` replay bila identik, `409` bila isi berbeda).
- `GET /staff/api/pos/orders/{order}/receipt` — ambil data struk siap cetak (browser 58mm/80mm maupun ESC/POS Rust di `../pos-rust`).
- Detail kontrak & contoh payload: [`docs/POS.md`](docs/POS.md).

## Dokumen

- [`../HANDOVER-UI.md`](../HANDOVER-UI.md): panduan lanjut untuk pengerjaan UI & integrasi Rust/VPS
- [`docs/SWITCH-CABANG.md`](docs/SWITCH-CABANG.md): rancangan & kontrak switcher cabang aktif
- [`docs/POS.md`](docs/POS.md): spesifikasi lengkap & kontrak API POS Kasir v1
- [`docs/HARDENING-ORDER-DAPUR.md`](docs/HARDENING-ORDER-DAPUR.md): hardening concurrency pembatalan/refund & dapur
- [`docs/DEPLOY-HOSTINGER.md`](docs/DEPLOY-HOSTINGER.md): pasang dari nol, uji dengan kunci tes, pindah ke live
- [`docs/UJI-KASERA.md`](docs/UJI-KASERA.md): checklist 12 skenario uji Kasera Pay (`kp_test_...`)
- [`docs/KEAMANAN.md`](docs/KEAMANAN.md): audit keamanan, CSP nonce, dan checklist produksi
- [`docs/PANDUAN-RESTO.md`](docs/PANDUAN-RESTO.md): panduan operasional harian staf & owner
- [`docs/UPDATE.md`](docs/UPDATE.md) & [`docs/PEMULIHAN.md`](docs/PEMULIHAN.md): update aman & restore backup

## Pengembangan Lokal

```bash
cp .env.example .env     # sesuaikan: APP_ENV=local, APP_DEBUG=true, DB lokal (MySQL/SQLite)
php artisan key:generate
php artisan migrate --seed
php artisan storage:link

# Opsional: tambah 2 cabang demo (Dago & Ubud) + akun Manager, Kasir, Dapur, Gudang
# Aman dijalankan ulang; tidak mengubah DatabaseSeeder asli.
php artisan db:seed --class=DemoMultiBranchSeeder

php artisan serve --port=8081
php artisan test
```

Pakai kunci `kp_test_...` untuk Kasera. Jangan pernah memasukkan kunci ke git; `.env` sudah diabaikan.
