# Handover & Panduan Lanjut (untuk Bang Aji)

Catatan praktis mengenai apa saja yang **sudah siap di backend** pada branch `onepay`, serta **langkah konkret yang bisa langsung dilanjutkan** di sisi UI, VPS, dan Rust — tanpa perlu menebak-nebak kontrak datanya.

> **Prinsip selama pengerjaan backend:** tidak ada file UI/Blade/CSS yang diubah supaya gak bentrok sama desain lu, ji. Semua logika baru udah dilengkapi test otomatis & dokumentasi kontrak.

---

## Ringkasan yang Sudah Beres di Branch `onepay`

1. **Switch Cabang Aktif (`ActiveBranch`)** — `onepay/docs/SWITCH-CABANG.md`
   - Endpoint `POST /staff/branch/switch` (`throttle:30,1`, CSRF, anti-enumeration `403`, anti open-redirect, otomatis strip `?branch=` lama di referer, dan switch dari `Semua cabang` otomatis masuk ke `Denah meja`).
   - Konteks cabang nempel antar halaman: `Dashboard`, `Kitchen`, `Refund`, `Tables`, dan `Menu`.
   - Layout `layouts.staff` otomatis menerima `$activeBranch`, `$accessibleBranches`, dan `$canSwitchBranch`.
2. **Seeder Demo Multi-Cabang** — `DemoMultiBranchSeeder.php`
   - `DatabaseSeeder.php` asli tetap utuh.
   - Jalankan `php artisan db:seed --class=DemoMultiBranchSeeder` untuk langsung punya **3 cabang** (`Cabang Utama`, `Cabang Dago`, `Cabang Ubud`) + akun lengkap (`Manager` 2 cabang, `Cashier`, `Kitchen`, `Warehouse`).
3. **Performa & Maintenance Backend**
   - `BranchOverviewService` sudah bebas N+1 (batch query O(1), tetap ringan walau cabang >20).
   - `onepay:prune-logs` terjadwal harian `03:45` (hapus log webhook/scan/order expired tanpa bayar; laporan & transaksi terbayar aman selamanya).
   - `StaffOrderService` & `KitchenService` sudah di-harden (`lockForUpdate()` cegah double refund & update dapur pada order batal; audit log mencatat nilai lama & baru + konteks cabang).
4. **POS Kasir Hybrid v1 (Laravel API + Rust Crate)** — `onepay/docs/POS.md` & `pos-rust/README.md`
   - 4 endpoint JSON siap pakai di `/staff/api/pos/*` (`bootstrap`, `quote`, `orders`, `receipt`).
   - Mendukung **Dine-in + Takeaway**, **Tunai + EDC (catat manual) + QRIS/VA Kasera**, **anti double-submit `Idempotency-Key`**, dan otomatis masuk ke Denah Meja, Dapur/Bar, serta Laporan / Tutup Harian.
   - Crate Rust `pos-rust/` sudah punya struct `serde` 1:1 dengan kontrak JSON Laravel + formatter struk 58mm/80mm & builder byte mentah **ESC/POS**.

---

## Yang Bisa Langsung Lu Lanjutkan (Urutan Paling Enak)

### Langkah 1 — Pasang UI Switcher Cabang di `layouts.staff`
Variabel `$activeBranch`, `$accessibleBranches`, dan `$canSwitchBranch` **sudah otomatis tersedia** di `onepay/resources/views/layouts/staff.blade.php`.

Yang perlu ditambah di sidebar/topbar (bebas desain sesuai gaya lu):
```blade
@if ($canSwitchBranch)
  <form method="post" action="{{ route('staff.branch.switch') }}" data-branch-switch>
    @csrf
    <select name="branch_id" aria-label="Pilih cabang">
      @foreach ($accessibleBranches as $branch)
        <option value="{{ $branch->id }}" @selected($activeBranch?->id === $branch->id)>
          {{ $branch->name }}
        </option>
      @endforeach
    </select>
    <button type="submit">Pindah</button>
  </form>
@elseif ($activeBranch)
  <span class="branch-badge">{{ $activeBranch->name }}</span>
@endif
```
> **Penting (CSP `KEAMANAN.md`):** jangan pakai `onchange="this.form.submit()"` inline di HTML karena akan diblokir CSP nonce & gagal di `SecurityTest`. Kalau mau auto-submit saat pilih dropdown, pasang listener lewat `data-branch-switch` di `public/assets/ui.js`.

**Opsional di halaman `Semua cabang` (`staff/overview.blade.php`):**
- Kalau nanti klien punya >6–10 cabang, tinggal tambah toggle **Card ↔ Tabel/List** + search/filter cepat di JS client dari payload `staff.overview.data` yang udah ada.

---

### Langkah 2 — Bangun UI Layar Kasir POS (Web Blade)
Semua logik backend POS sudah aktif di `/staff/api/pos/*` (role `Owner`, `Manager`, `Cashier`).

Alur UI kasir yang tinggal lu buat (1 halaman baru mis. `/staff/pos` + 1 entri di `config/onepay_nav.php` dengan izin `'canUsePos'`):
1. **Saat halaman dibuka**: panggil `GET /staff/api/pos/bootstrap` → dapat `categories`, `menu` (termasuk modifier), `tables`, `order_types`, `payment_methods`, dan `promos`.
2. **Saat keranjang / promo berubah**: panggil `POST /staff/api/pos/quote` → tampilkan `subtotal`, `discount`, `service`, `tax`, `rounding`, dan `total` hasil hitung server.
3. **Saat kasir klik Bayar**:
   - Generate UUID unik di JS (`crypto.randomUUID()`) dan simpan di state sampai transaksi sukses/diubah.
   - Kirim `POST /staff/api/pos/orders` dengan header:
     - `X-CSRF-TOKEN`
     - `Idempotency-Key: pos-<uuid>` *(aman kalau kasir kepencet 2x atau sinyal kedip — gak akan dobel order!)*
   - Payload ringkas:
     - **Tunai**: `method: "cash"`, `cash_received: 50000` → langsung `201`, status `paid`, tampilkan kembalian (`payment.details.change`) + tombol cetak struk.
     - **EDC**: `method: "edc"`, `edc: { provider, approval_code, card_last4, note }` → langsung `201`, status `paid`.
     - **QRIS / VA**: `method: "qris"` / `"va_bca"` → status `pending_payment`, tampilkan QR/VA dari `payment.details` atau arahkan ke `payment.pay_url`.
4. **Cetak struk (58mm/80mm)**: ambil `GET /staff/api/pos/orders/{code}/receipt` lalu render template print CSS (`@media print`) dan panggil `window.print()`.

Referensi lengkap struktur request/response ada di [`onepay/docs/POS.md`](onepay/docs/POS.md).

---

### Langkah 3 — Uji & Lanjutkan Rust POS (`pos-rust/`) di VPS / PC Kasir
Karena di laptop dev lokal Rust belum terpasang, langkah pertama di VPS atau PC lu:
```bash
cd pos-rust
cargo test
cargo run -- demo-receipt 58
cargo run -- demo-escpos
```

Kalau mau lanjutkan `pos-rust/` jadi **aplikasi kasir desktop (Tauri)** atau **daemon local thermal print-bridge**:
1. **Auth untuk client di luar browser**: tambahkan 1 mekanisme Bearer Token tipis (mis. token per user/device di Laravel) pada middleware grup `/staff/api/pos` — `PosClient::new(base_url, Some(token))` di `pos-rust/src/client.rs` sudah siap mengirim header `Authorization: Bearer ...`.
2. **Printer fisik USB/LAN**: pipe output `Vec<u8>` dari `cantum_pos::receipt::build_escpos(&receipt, PaperWidth::Mm58)` langsung ke TCP `printer_ip:9100` (printer LAN) atau USB serial/spooler.
3. **Offline retry queue** (opsional nanti): simpan `CreateOrderRequest` + `Idempotency-Key` lokal saat internet putus, lalu kirim ulang saat nyambung — server Laravel otomatis menjamin nol duplikat.

---

### Langkah 4 — Sebelum Go-Live ke Klien Pertama
1. Jalankan migrasi baru di server: `php artisan migrate --force` (otomatis menambah kolom POS di `orders` tanpa mengganggu data lama).
2. Jalankan seluruh checklist uji sandbox Kasera (`kp_test_...`) di [`onepay/docs/UJI-KASERA.md`](onepay/docs/UJI-KASERA.md), termasuk 1 skenario QRIS dari POS.
3. Pastikan cron `schedule:run` aktif (cek kartu **Kesehatan sistem** hijau + `php artisan schedule:list` menampilkan `onepay:expire-orders`, `onepay:backup`, `onepay:prune-logs`).
4. Setelah edit Blade/JS, wajib jalankan:
   ```bash
   php artisan test tests/Feature/SecurityTest.php tests/Feature/PosTest.php tests/Feature/BranchSwitchTest.php
   ```
   untuk memastikan tidak ada inline JS handler yang melanggar CSP maupun regresi akses cabang.

---

## Ringkasan File Referensi Cepat

| Butuh Cek Apa | Buka Berkas |
|---|---|
| Kontrak API & payload POS | [`onepay/docs/POS.md`](onepay/docs/POS.md) |
| Kontrak Switcher Cabang | [`onepay/docs/SWITCH-CABANG.md`](onepay/docs/SWITCH-CABANG.md) |
| Aturan CSP & Keamanan | [`onepay/docs/KEAMANAN.md`](onepay/docs/KEAMANAN.md) |
| Checklist Uji Kasera Pay | [`onepay/docs/UJI-KASERA.md`](onepay/docs/UJI-KASERA.md) |
| Crate Rust & ESC/POS | [`pos-rust/README.md`](pos-rust/README.md) |
