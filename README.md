# Cantum OnePay

Repository kerja khusus **Cantum OnePay** (branch `onepay`): sistem pemesanan dine-in QR/NFC + **POS Kasir Hybrid** untuk bisnis F&B dengan model jual putus (1 instalasi per resto, banyak cabang di dalamnya).

## Struktur Folder

| Folder / Berkas | Isi |
|---|---|
| [`onepay/`](onepay/) | Aplikasi utama **Laravel 12** (PHP 8.2+, MySQL) — halaman pelanggan, dashboard staf, layar dapur/bar, admin, laporan, integrasi Kasera Pay, Switch Cabang, dan POS API |
| [`pos-rust/`](pos-rust/) | Crate **Rust** (`cantum-pos`) — HTTP client 1:1 dengan kontrak POS Laravel + generator struk thermal 58mm/80mm & ESC/POS (siap untuk Tauri / local print-bridge) |
| [`HANDOVER-UI.md`](HANDOVER-UI.md) | **Panduan lanjut untuk pengerjaan UI & VPS** (apa yang sudah siap di backend dan langkah konkret menyambungkannya) |
| [`goal.md`](goal.md) | Blueprint produk, aturan bisnis, pembagian fase 1–3, dan integrasi Kasera Pay |
| `stiker/`, `video/`, `penawaran-cantum-onepay.pptx` | Aset pemasaran dan materi penawaran |

## Arsitektur Hybrid (Laravel + Rust)

- **Laravel (`onepay/`)** adalah satu-satunya sumber kebenaran transaksi (harga cabang, modifier, promo/happy hour, pajak, service charge, pembulatan, Kasera Pay, RBAC, audit log, dan laporan).
- **UI Web Blade** maupun **aplikasi kasir Rust (`pos-rust/`)** memakai kontrak JSON API yang sama di `/staff/api/pos/*` — nol duplikasi aturan bisnis.

## Mulai Cepat (Pengembangan Lokal)

### 1. Jalankan Laravel (`onepay/`)
```bash
cd onepay
composer install
cp .env.example .env            # ubah ke APP_ENV=local, APP_DEBUG=true, DB lokal
php artisan key:generate
php artisan migrate --seed
php artisan db:seed --class=DemoMultiBranchSeeder   # opsional: 3 cabang + 5 role demo
php artisan storage:link
php artisan serve --port=8081
```

### 2. Jalankan Pengujian Laravel
```bash
cd onepay
php artisan test
```

### 3. Jalankan Crate Rust (`pos-rust/`)
Pastikan Rust (`rustup`) sudah terpasang di mesin/VPS:
```bash
cd pos-rust
cargo test
cargo run -- demo-receipt 58
cargo run -- demo-escpos
```

## Dokumen Penting

- [`HANDOVER-UI.md`](HANDOVER-UI.md) — **Mulai dari sini untuk lanjut UI & integrasi Rust/VPS**
- [`onepay/README.md`](onepay/README.md) — Perintah Artisan, cron, dan penggunaan aplikasi Laravel
- [`onepay/docs/SWITCH-CABANG.md`](onepay/docs/SWITCH-CABANG.md) — Kontrak switcher cabang aktif (`ActiveBranch`)
- [`onepay/docs/POS.md`](onepay/docs/POS.md) — Spesifikasi lengkap & kontrak JSON API POS v1
- [`onepay/docs/HARDENING-ORDER-DAPUR.md`](onepay/docs/HARDENING-ORDER-DAPUR.md) — Hardening concurrency batal/refund & dapur
- [`onepay/docs/DEPLOY-HOSTINGER.md`](onepay/docs/DEPLOY-HOSTINGER.md), [`onepay/docs/KEAMANAN.md`](onepay/docs/KEAMANAN.md), [`onepay/docs/UJI-KASERA.md`](onepay/docs/UJI-KASERA.md)
