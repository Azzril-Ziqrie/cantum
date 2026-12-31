# Cantum POS (Rust Client & ESC/POS Thermal Engine)

Fondasi Rust untuk POS Cantum OnePay (arsitektur **Hybrid** sesuai `../onepay/docs/POS.md`):
- **Laravel (`../onepay`)** tetap menjadi satu-satunya sumber kebenaran transaksi (harga cabang, promo, pajak, service, Kasera Pay, audit log, dan laporan).
- **Crate Rust (`pos-rust`)** menyediakan:
  1. `src/models.rs`: struct `serde` strongly-typed 1:1 dengan kontrak JSON `/staff/api/pos/*`.
  2. `src/client.rs`: HTTP client (`PosClient`) dengan generator `Idempotency-Key` otomatis (`pos-<uuid-v4>`) untuk anti double-submit / retry jaringan.
  3. `src/receipt.rs`: formatter struk 58mm & 80mm + generator byte mentah **ESC/POS** siap kirim ke printer thermal USB/LAN (atau dibungkus ke app desktop **Tauri**).

## Persyaratan

Pasang toolchain Rust lewat [rustup](https://rustup.rs/):

```bash
rustc --version
cargo --version
```

## Menjalankan & Pengujian

```bash
cd CantumOnePay/pos-rust

# Jalankan unit test (format Rupiah, layout 58mm/80mm, byte ESC/POS)
cargo test

# Pratinjau struk 58mm / 80mm di terminal
cargo run -- demo-receipt 58
cargo run -- demo-receipt 80

# Uji generator payload ESC/POS
cargo run -- demo-escpos
```

## Integrasi Selanjutnya (Tauri / PC Kasir)

Crate ini dipisahkan sebagai library (`src/lib.rs`) + binary CLI (`src/main.rs`), sehingga dapat langsung dipakai sebagai dependency di backend **Tauri** atau dijalankan sebagai daemon local print-bridge di PC kasir / VPS tanpa mengubah kontrak JSON Laravel.
