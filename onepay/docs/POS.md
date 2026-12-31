# Rancangan POS Kasir v1 — Arsitektur Hybrid (Laravel Core + Siap Rust Client)

Dokumen spesifikasi teknis dan kontrak API untuk modul **Point of Sales (POS)** di Cantum OnePay.
Dirancang dengan pendekatan **Hybrid**: **Laravel (`onepay/`)** menjadi satu-satunya sumber kebenaran transaksi (harga, diskon, pajak, service, Kasera Pay, audit, laporan), sementara **UI Blade yang ada** maupun **aplikasi kasir Rust (`pos-rust/` / Tauri di VPS atau PC kasir)** memakai kontrak JSON API yang sama persis.

---

## 1. Arsitektur Hybrid

```mermaid
flowchart LR
    UI["UI Kasir Web\n(Blade - Bang Aji)"] -- "Session Cookie + CSRF" --> API["Laravel POS API\n/staff/api/pos/*"]
    RUST["Rust POS App / Local Bridge\n(Tauri / CLI - fase lanjut)"] -- "JSON API\n(siap Bearer Token)" --> API
    API --> SVC["PosService\n(reuse OrderService + DiscountService\n+ PaymentService + ActiveBranch)"]
    SVC --> DB[("MySQL / SQLite\norders, payments, audit_logs")]
    SVC --> KASERA["Kasera Pay\n(QRIS & VA)"]
    DB --> KDS["Denah Meja, Dapur/Bar,\nOverview & Laporan"]
```

### Kenapa Hybrid (Bukan Duplikasi Logika di 2 Bahasa)?
1. **Satu sumber kebenaran**: aturan harga khusus cabang, promo/happy hour, pajak, service charge, pembulatan, dan Kasera Pay tidak pernah ditulis dua kali di PHP dan Rust.
2. **Langsung nyambung ke UI OnePay sekarang**: Bang Aji bisa langsung tempel UI kasir di atas endpoint `/staff/api/pos/*` tanpa rombak auth.
3. **Siap untuk Rust di VPS / PC kasir**: kontrak JSON bersih, strongly-typed, dan deterministik sehingga sangat ramah di-deserialize ke struct Rust (`serde`) untuk desktop app (Tauri) atau local thermal printer bridge (ESC/POS).

---

## 2. Keputusan Produk POS v1 (Terkunci)

| Aspek | Keputusan |
|---|---|
| **Metode bayar** | 1. **Tunai (`cash`)** — input `cash_received`, server hitung `change`, langsung `paid`.<br>2. **EDC (`edc`)** — catat manual oleh kasir (prototype: bank/mesin + kode approval opsional), langsung `paid`.<br>3. **QRIS / VA (`qris`, `va_*`)** — lewat Kasera Pay (`PaymentService`), mulai `pending_payment`, masuk dapur hanya setelah webhook/sync konfirmasi `paid`. |
| **Tipe pesanan** | **Dine-in** (`dining_table_id` wajib, meja aktif milik cabang) & **Takeaway** (`dining_table_id = null`, `table_label = 'Takeaway'`). |
| **Pajak & service charge** | Keduanya (dine-in & takeaway) **mengikuti aturan cabang (`effectiveSettings()`)** agar owner tetap punya kendali penuh per cabang. |
| **Role akses (RBAC)** | **`Owner`, `Manager`, `Cashier`** (dibatasi `canAccessBranch()`). **`Kitchen`** dan **`Warehouse`** ditolak `403`. |
| **Anti double-submit** | Header/field **`Idempotency-Key`** wajib/didukung pada `POST /staff/api/pos/orders` (idempotent return `200` untuk payload identik, `409` untuk payload berbeda). |
| **Cetak struk** | Endpoint JSON data struk + tampilan HTML ramah print browser (58mm/80mm). |
| **Shift kas (modal/tutup kas)** | **Ditunda** (masuk Fase 3 sesuai `goal.md`). |
| **Ruang lingkup pengerjaan** | Fokus backend, kontrak API, dokumentasi, dan test. **Tidak menyentuh desain UI Bang Aji.** |

---

## 3. Perubahan Skema Database (1 Migrasi Tipis & Backward-Compatible)

### A. Tabel `orders` (migrasi `add_pos_fields_to_orders`)
| Kolom | Tipe | Default / Constraint | Keterangan |
|---|---|---|---|
| `dining_table_id` | `unsignedBigInteger` | **`nullable()`** | Diubah dari NOT NULL agar mendukung `takeaway`. Foreign key tetap terjaga. |
| `order_type` | `string(15)` | `'dine_in'` | `'dine_in'` atau `'takeaway'`. |
| `source` | `string(15)` | `'qr'` | `'qr'` (scan pelanggan) atau `'pos'` (input kasir). |
| `created_by` | `foreignId` | `nullable()`, `nullOnDelete()` | ID user kasir/manager/owner yang membuat pesanan POS. |
| `idempotency_key` | `string(80)` | `nullable()` | Kunci anti double-submit kasir. Unique index gabungan `(branch_id, idempotency_key)`. |
| `idempotency_hash` | `string(64)` | `nullable()` | SHA-256 fingerprint payload untuk mendeteksi reuse key dengan isi keranjang berbeda (`409`). |

> Semua pesanan QR lama otomatis bernilai `order_type = 'dine_in'`, `source = 'qr'`, `created_by = null`, `idempotency_key = null` — **nol gangguan untuk data produksi**.

### B. Tabel `payments` (TIDAK BERUBAH SKEMA)
Kolom `method` (`string(30)`) dan `details` (`json`) sudah tersedia. Struktur JSON `details` untuk POS:
- **`method = 'cash'`**:
  ```json
  {
    "cash_received": 50000,
    "change": 12000,
    "cashier_id": 5,
    "cashier_name": "Cut Mutia"
  }
  ```
- **`method = 'edc'`**:
  ```json
  {
    "edc_provider": "BCA",
    "approval_code": "839201",
    "card_last4": "4242",
    "note": "Debit BCA",
    "cashier_id": 5,
    "cashier_name": "Cut Mutia"
  }
  ```
  *(Field `edc_provider`, `approval_code`, `card_last4`, `note` bersifat opsional & disanitasi panjangnya untuk prototype.)*
- **`method = 'qris'` / `'va_*'`**: sama persis dengan struktur Kasera Pay yang sudah ada (`payment`, `instructions`, `expires_at`).

---

## 4. Alur Transaksi POS

```mermaid
sequenceDiagram
    actor Kasir
    participant API as PosController
    participant SVC as PosService
    participant DB as Database
    participant GW as Kasera Pay

    Kasir->>API: POST /staff/api/pos/orders (+ Idempotency-Key)
    API->>SVC: Validasi role, cabang, tipe, meja, metode, cart
    SVC->>DB: Cek idempotency_key (cabang + key)
    alt Key sudah ada & hash cocok
        SVC-->>API: Kembalikan order existing (HTTP 200)
    else Key sudah ada & hash beda
        SVC-->>API: Tolak 409 Conflict
    else Transaksi baru
        SVC->>SVC: Hitung ulang harga, promo, service, pajak, pembulatan dari DB
        alt Metode cash atau edc
            SVC->>DB: Transaction: reserve promo, insert order (status=paid, paid_at=now),<br/>insert items/modifiers, insert payment (status=paid),<br/>logStatus(null->paid), AuditLog
            SVC-->>API: 201 Created (order + receipt, langsung masuk dapur)
        else Metode qris / va_*
            SVC->>DB: Transaction: reserve promo, insert order (status=pending_payment),<br/>insert items/modifiers, insert payment (status=pending),<br/>logStatus(null->pending_payment), AuditLog
            SVC->>GW: PaymentService::ensureGatewayPayment(order)
            SVC-->>API: 201 Created (order + payment payload QR/VA + pay_url)
        end
    end
```

---

## 5. Protokol Keamanan, Guard & Integritas

| Lapisan | Aturan | Implementasi |
|---|---|---|
| **RBAC Guard** | Hanya `Owner`, `Manager`, `Cashier` | Tambah `Role::canUsePos(): bool` → `in_array($this, [Owner, Manager, Cashier], true)`. `Kitchen` & `Warehouse` ditolak `403`. |
| **Branch Access Guard** | Isolasi antar cabang ketat (anti-IDOR) | Setiap endpoint wajib cek `$user->canAccessBranch($branchId)` + `abort_unless(..., 403)`. |
| **Table Ownership Guard** | Meja dine-in harus milik cabang & aktif | Cek `DiningTable::whereKey($tableId)->where('branch_id', $branchId)->where('is_active', true)->first()`. Meja cabang lain → `422`/`403`. |
| **Branch Open Guard** | Menghormati buka/tutup cabang | Cek `BranchSchedule::assertOrderable($branch)` (atau status `is_open`) agar cabang tutup tidak menerima pesanan baru. |
| **Server-Side Pricing** | Harga & total dari client tidak dipercaya | Reuse `OrderService::priceCart()`, `DiscountService::resolve()`, dan `OrderService::totals()`. |
| **Cash Integrity Guard** | Anti nominal negatif / kurang bayar | Untuk `cash`: `cash_received` wajib integer `>= total` dan `<= 100_000_000`. `change = cash_received - total` dihitung di server. |
| **Anti Double-Submit** | `Idempotency-Key` + SHA-256 hash | Header `Idempotency-Key` (max 80 char, `[A-Za-z0-9._:-]`). Duplikat hash sama → return order lama (`200`), hash beda → `409`. Tangani juga `UniqueConstraintViolationException` jika 2 klik datang di milidetik persis sama! |
| **Rate Limiting** | Cegah spam endpoint POS | `bootstrap` & `receipt`: `throttle:60,1`; `quote`: `throttle:60,1`; `orders` (create): `throttle:30,1`. |
| **Gateway Rule Guard** | Pesanan non-tunai tetap lewat konfirmasi | `qris`/`va_*` tidak pernah ditandai `paid` oleh POS; tetap `pending_payment` sampai webhook/sync Kasera. |
| **Audit Logging** | Jejak penuh kasir | Catat `pos.order_cash`, `pos.order_edc`, `pos.order_gateway` ke `audit_logs` dengan `user_id`, `order_id`, nominal, metode, & tipe pesanan. |
| **Refund & Pembatalan** | Ikut aturan RBAC yang sudah ada | Kasir tetap tidak bisa langsung cancel/refund pesanan `paid` sendiri (harus ajukan pembatalan ke Manager/Owner lewat alur `RefundService` yang sudah ada). |

---

## 6. Kompatibilitas dengan Layanan Existing (Zero Regression)

Perubahan kecil yang wajib ikut dicek/disesuaikan saat `dining_table_id` menjadi `nullable`:

1. **`StaffOrderService::floorPlan()`**: tambahkan `->whereNotNull('dining_table_id')` pada query `$activeByTable` dan `$pendingTables` agar order takeaway tidak membentuk grup key kosong di denah meja.
2. **`BranchOverviewService::overview()`**: pada `tables_occupied`, pakai `$active->pluck('dining_table_id')->filter()->unique()->count()` agar order takeaway (`null`) tidak dihitung sebagai "1 meja terisi".
3. **`StaffOrderService::activeOrders()` & `KitchenService`**: order takeaway langsung tampil normal dengan `table_label = 'Takeaway'` dan `table_id = null`.
4. **`ReportService`**:
   - `summary()`, `byHour()`, `byDay()`, `byCategory()`, `topItems()`, `byMethod()`, `dailyClose()`: otomatis mencakup order POS (`cash`, `edc`, `qris`, `va_*`).
   - `tables()`: sudah memakai `INNER JOIN dining_tables`, jadi order takeaway otomatis tidak merusak laporan performa meja.
   - Label metode bayar di laporan/export: kenali `'cash' => 'Tunai'` dan `'edc' => 'EDC / Kartu'` selain katalog `PaymentMethods`.
5. **`Order::table()` relation**: `belongsTo(DiningTable::class, 'dining_table_id')` otomatis mengembalikan `null` dengan aman untuk takeaway.

---

## 7. Kontrak REST API (untuk UI Bang Aji & Rust Client)

Prefix route: `/staff/api/pos` (didaftarkan di **`routes/staff/pos.php`**, otomatis ter-load di `routes/web.php` di dalam middleware `auth`).

### A. `GET /staff/api/pos/bootstrap`
Ambil semua data awal layar kasir untuk 1 cabang.
- **Query**: `?branch=ID` (opsional; fallback ke `ActiveBranch::resolve($request)`).
- **Rate limit**: `throttle:60,1`.
- **Response `200 OK`**:
  ```json
  {
    "branch": {
      "id": 1,
      "name": "Cabang Utama",
      "is_open": true,
      "rules": ["Service 5%"]
    },
    "settings": {
      "tax_percent": 10.0,
      "service_percent": 5.0,
      "rounding_to": 100
    },
    "categories": [
      { "id": 1, "name": "Kopi", "sort_order": 1 }
    ],
    "menu": [
      {
        "id": 1,
        "category_id": 1,
        "name": "Es Kopi Susu",
        "price": 22000,
        "is_best_seller": true,
        "is_bundle": false,
        "photo_url": "http://.../storage/menu/es-kopi-susu.svg",
        "groups": [
          {
            "id": 1,
            "name": "Ukuran",
            "required": true,
            "options": [
              { "id": 1, "name": "Reguler", "price_delta": 0 },
              { "id": 2, "name": "Besar", "price_delta": 5000 }
            ]
          }
        ]
      }
    ],
    "tables": [
      { "id": 1, "label": "A1", "seats": 4, "area": "Denah" }
    ],
    "order_types": [
      { "code": "dine_in", "label": "Dine-in" },
      { "code": "takeaway", "label": "Takeaway" }
    ],
    "payment_methods": [
      { "code": "cash", "label": "Tunai", "kind": "pos_instant", "min": 1, "max": 100000000 },
      { "code": "edc", "label": "EDC / Kartu", "kind": "pos_instant", "min": 1, "max": 100000000 },
      { "code": "qris", "label": "QRIS", "kind": "gateway", "min": 1000, "max": 10000000 }
    ],
    "promos": [
      { "name": "Diskon Siang", "description": "Diskon 10% (maks. Rp 15.000)" }
    ]
  }
  ```

### B. `POST /staff/api/pos/quote`
Pratinjau hitung ulang harga di server tanpa menyimpan apa pun.
- **Rate limit**: `throttle:60,1`.
- **Request JSON**:
  ```json
  {
    "branch_id": 1,
    "order_type": "takeaway",
    "cart": [
      { "item_id": 1, "qty": 2, "modifiers": [2], "note": "Es sedikit" }
    ],
    "promo_code": "HEMAT10"
  }
  ```
- **Response `200 OK`**:
  ```json
  {
    "subtotal": 54000,
    "discount": 5400,
    "discount_label": "HEMAT10",
    "service": 2430,
    "tax": 5103,
    "rounding": -33,
    "total": 56100
  }
  ```
- **Error**: `403` (bukan cabang/role), `422` (keranjang kosong, menu habis, kode promo tidak valid).

### C. `POST /staff/api/pos/orders`
Buat pesanan POS baru (tunai, EDC, atau QRIS/VA Kasera).
- **Rate limit**: `throttle:30,1`.
- **Header disarankan**: `Idempotency-Key: pos-<uuid-v4>` *(bisa juga lewat field body `idempotency_key`)*.
- **Request JSON (contoh Tunai Takeaway)**:
  ```json
  {
    "branch_id": 1,
    "order_type": "takeaway",
    "dining_table_id": null,
    "customer": { "name": "Satjan Lingga", "phone": "" },
    "cart": [
      { "item_id": 1, "qty": 1, "modifiers": [1], "note": "" }
    ],
    "promo_code": null,
    "method": "cash",
    "cash_received": 50000
  }
  ```
- **Request JSON (contoh EDC Dine-in)**:
  ```json
  {
    "branch_id": 1,
    "order_type": "dine_in",
    "dining_table_id": 3,
    "customer": { "name": "Meja A3" },
    "cart": [
      { "item_id": 3, "qty": 1, "modifiers": [] }
    ],
    "method": "edc",
    "edc": {
      "provider": "BCA",
      "approval_code": "774120",
      "card_last4": "4242",
      "note": "Debit BCA"
    }
  }
  ```
- **Response `201 Created`** *(atau `200 OK` bila idempotent replay)*:
  ```json
  {
    "idempotent_replay": false,
    "order": {
      "id": 42,
      "code": "K8M2P9QR",
      "branch_id": 1,
      "order_type": "takeaway",
      "source": "pos",
      "table_label": "Takeaway",
      "status": "paid",
      "subtotal": 22000,
      "discount": 0,
      "discount_label": null,
      "service": 0,
      "tax": 0,
      "rounding": 0,
      "total": 22000,
      "paid_at": "2026-12-31T23:15:00+07:00"
    },
    "payment": {
      "method": "cash",
      "status": "paid",
      "amount": 22000,
      "details": {
        "cash_received": 50000,
        "change": 28000,
        "cashier_id": 3,
        "cashier_name": "Cut Mutia"
      },
      "pay_url": null
    },
    "receipt_url": "http://.../staff/api/pos/orders/K8M2P9QR/receipt"
  }
  ```
  *(Untuk `qris`/`va_*`, `order.status` adalah `"pending_payment"`, `payment.details` berisi `qr_string` / `payment_code` & `instructions`, dan `payment.pay_url` mengarah ke halaman bayar `/pay/{code}`.)*
- **Error status codes**:
  - `403` — role tidak diizinkan atau bukan cabang user.
  - `409` — `Idempotency-Key` dipakai ulang dengan payload berbeda.
  - `422` — validasi gagal (meja tidak valid untuk dine-in, `cash_received < total`, menu habis, promo gagal, metode tidak aktif, cabang tutup).
  - `429` — melewati batas 30 transaksi/menit.

### D. `GET /staff/api/pos/orders/{order}/receipt`
Ambil data struk siap cetak (58mm/80mm) untuk order di cabang yang boleh diakses user.
- **Rate limit**: `throttle:60,1`.
- **Response `200 OK`** (JSON, ramah browser print & Rust ESC/POS generator):
  ```json
  {
    "brand": { "name": "Kopi Contoh", "tagline": null },
    "branch": { "id": 1, "name": "Cabang Utama", "address": "Jl. Contoh No. 1" },
    "order": {
      "code": "K8M2P9QR",
      "order_type": "takeaway",
      "source": "pos",
      "table_label": "Takeaway",
      "customer_name": "Satjan Lingga",
      "cashier_name": "Cut Mutia",
      "status": "paid",
      "created_at": "2026-12-31T23:15:00+07:00",
      "paid_at": "2026-12-31T23:15:00+07:00"
    },
    "lines": [
      {
        "name": "Es Kopi Susu",
        "qty": 1,
        "unit_price": 22000,
        "line_total": 22000,
        "modifiers": ["Reguler"],
        "note": null
      }
    ],
    "totals": {
      "subtotal": 22000,
      "discount": 0,
      "discount_label": null,
      "service": 0,
      "tax": 0,
      "rounding": 0,
      "total": 22000
    },
    "payment": {
      "method": "cash",
      "method_label": "Tunai",
      "status": "paid",
      "amount": 22000,
      "cash_received": 50000,
      "change": 28000,
      "edc": null
    }
  }
  ```

---

## 8. Antisipasi Integrasi Rust (`pos-rust/` di VPS / PC Kasir)

Karena Bang Aji sudah menyiapkan VPS dan tertarik memakai **Rust**, kontrak JSON di Bagian 7 sengaja dibuat **strongly-typed & stabil** agar di fase Rust nanti:
1. Semua nominal uang menggunakan **integer (`i64` / `u64` Rupiah)** — tidak ada floating point untuk uang.
2. Semua field nullable eksplisit (`Option<T>` di Rust `serde`).
3. `Idempotency-Key` siap dipakai untuk **offline retry queue** di sisi Rust client (kalau internet resto putus lalu nyambung, Rust cukup kirim ulang payload yang sama dengan `Idempotency-Key` yang sama tanpa risiko double order!).
4. Payload `/receipt` sudah terstruktur per baris (`brand`, `branch`, `lines`, `totals`, `payment`) sehingga tinggal diterjemahkan ke perintah **ESC/POS thermal printer (58mm/80mm)** oleh crate Rust tanpa parsing HTML.
5. **Auth fase Rust**: sementara POS v1 memakai session Laravel (untuk UI web Bang Aji); saat Rust client mulai dibangun, cukup tambahkan 1 token auth tipis (API token per perangkat kasir/user) di middleware grup `/staff/api/pos` tanpa mengubah 1 baris pun di `PosService` atau kontrak payload.

---

## 9. Matriks File & Rencana Eksekusi Bertahap

### File yang Disentuh (Minimal Diff)
| File | Aksi | Tanggung Jawab |
|---|---|---|
| `database/migrations/2026_12_31_000001_add_pos_fields_to_orders.php` | Baru | `dining_table_id` nullable + `order_type`, `source`, `created_by`, `idempotency_key`, `idempotency_hash` |
| `app/Enums/Role.php` | Ubah | Tambah `canUsePos(): bool` (`Owner`, `Manager`, `Cashier`) |
| `app/Models/Order.php` | Ubah | Tambah relasi `creator()` (`created_by`) + helper `isTakeaway()` / `isPos()` |
| `app/Services/OrderService.php` | Ubah | Buka akses helper `totals()` & `assertMethodAllowed()` (atau method shared) agar `PosService` reuse tanpa duplikasi |
| `app/Services/PosService.php` | Baru | `bootstrap()`, `quote()`, `createOrder()`, `receipt()`, idempotency handling, validasi `cash`/`edc`/gateway, `AuditLog` |
| `app/Http/Controllers/Staff/PosController.php` | Baru | Controller tipis untuk 4 endpoint JSON (`bootstrap`, `quote`, `store`, `receipt`) |
| `routes/staff/pos.php` | Baru | Daftarkan 4 route `/staff/api/pos/*` dengan rate limit |
| `app/Services/StaffOrderService.php` | Ubah | Guard `whereNotNull('dining_table_id')` di `floorPlan()` |
| `app/Services/BranchOverviewService.php` | Ubah | Filter `null` di `tables_occupied` untuk order takeaway |
| `app/Services/Kasera/PaymentMethods.php` | Ubah | Helper `label(string $code): string` yang juga mengenali `cash` & `edc` |
| `tests/Feature/PosTest.php` | Baru | 16 skenario uji menyeluruh |

### Milestone Bertahap & Rekomendasi Model Agent

| Milestone | Scope | Rekomendasi Model Agent | Thinking Level | Alasan |
|---|---|---|---|---|
| **M1 — Migrasi, Model, & RBAC** | Migrasi `add_pos_fields_to_orders`, `Role::canUsePos()`, `Order::creator()`, kompatibilitas `floorPlan` & `BranchOverviewService` | **Gemini Helium** | `Medium` | Perubahan skema & guard kecil, jelas, hemat token |
| **M2 — Core `PosService.php`** | Reuse `OrderService` + `DiscountService` + `PaymentService`, logika `cash`/`edc`/gateway, `dine_in`/`takeaway`, `Idempotency-Key` + hash + race handling, `AuditLog` | **Gemini 4 Neon** | `High` | Logika transaksi uang, idempotency, & integritas data berlapis |
| **M3 — Route & `PosController.php`** | `routes/staff/pos.php` + 4 endpoint JSON + validasi + rate limit + `PaymentMethods::label()` | **Gemini Helium** | `Medium` | Wiring controller tipis di atas `PosService` |
| **M4 — Pengujian & Regresi (`PosTest.php`)** | 16 test POS + jalankan seluruh test suite (`php artisan test`) | **Gemini Helium** | `Low`–`Medium` | Verifikasi menyeluruh cepat & efisien |
| **M5 — *(Opsional, setelah Bang Aji konfirmasi)*** | Scaffold Rust client / local print bridge (`CantumOnePay/pos-rust/`) yang nembak kontrak JSON di atas | **Gemini 4 Carbon** | `Medium`–`High` | Proyek Rust baru (`serde`, HTTP client, ESC/POS / Tauri) |

---

## 10. Rencana Pengujian (`tests/Feature/PosTest.php` — 16 Skenario)

1. `Owner`, `Manager`, dan `Cashier` dapat mengakses `bootstrap` untuk cabang mereka; `Kitchen` dan `Warehouse` ditolak `403`.
2. Manager/Kasir cabang A tidak bisa mengakses `bootstrap`, `quote`, `store`, maupun `receipt` milik cabang B (`403` anti-IDOR).
3. `quote` menghitung ulang subtotal, promo otomatis/kode, service, pajak, dan pembulatan dari DB tanpa menyimpan order.
4. `store` **Tunai + Dine-in**: status langsung `paid`, kembalian dihitung server, muncul di `StaffOrderService::activeOrders()` dan layar dapur, tercatat di `audit_logs`.
5. `store` **Tunai + Takeaway**: `dining_table_id = null`, `table_label = 'Takeaway'`, status `paid`, **tetap masuk dapur**, dan **tidak** dihitung sebagai meja terisi di `floorPlan()` / `BranchOverviewService`.
6. `store` **Tunai kurang bayar** (`cash_received < total`) ditolak `422` (tidak ada order/payment tersimpan).
7. `store` **EDC + Dine-in**: status langsung `paid`, detail EDC tersimpan di `payments.details`, tercatat di `audit_logs`.
8. `store` **QRIS Kasera via POS**: status tetap `pending_payment`, **tidak masuk dapur** sebelum webhook Kasera konfirmasi `paid`, memanggil gateway dengan benar.
9. **Dine-in tanpa meja** atau **meja milik cabang lain / meja nonaktif** ditolak `422`.
10. **Harga/total manipulasi dari client** diabaikan; total selalu dihitung dari harga cabang di DB.
11. **Anti double-submit (`Idempotency-Key`) — payload identik**: kirim ulang request yang sama mengembalikan `200` dengan `order.id` & `code` yang sama persis (`idempotent_replay: true`), hanya ada **1 order & 1 payment** di DB.
12. **Anti double-submit (`Idempotency-Key`) — payload berbeda**: reuse key yang sama dengan keranjang/total berbeda ditolak `409 Conflict`.
13. **Rate limit**: > 30 request `POST /staff/api/pos/orders` per menit dibalas `429`.
14. **`receipt`**: mengembalikan payload struk lengkap (brand, branch, lines, totals, cash/edc details) dan menolak akses lintas cabang (`403`).
15. **Laporan & Tutup Harian**: transaksi `cash` dan `edc` dari POS otomatis terhitung di `ReportService::summary()`, `byMethod()`, dan `dailyClose()`, tanpa merusak `tables()`.
16. **Regresi penuh**: `php artisan test` (seluruh suite termasuk `SecurityTest`, `BranchSwitchTest`, `OverviewTest`, `ReportTest`, `OrderKitchenHardeningTest`) **100% hijau**.

---

## 11. Di Luar Lingkup POS v1

- Desain UI layar kasir (Blade/CSS — dikerjakan Bang Aji).
- Buka/tutup shift kas & rekonsiliasi laci kasir (Fase 3).
- Split bill / merge bill (sesuai `goal.md`: bill dipisah per pesanan).
- Bridge printer thermal USB/Bluetooth fisik (masuk fase Rust M5).
