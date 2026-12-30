# Hardening Layanan Pesanan & Dapur (`StaffOrderService` & `KitchenService`)

Dokumen rancangan perbaikan integritas transaksi, concurrency, query ringan, dan kejelasan audit log pada layanan inti operasional cabang. **Tanpa perubahan UI, tanpa package baru, tanpa perubahan skema database.**

---

## 1. Tujuan

- Menutup celah **race condition / double refund** pada pembatalan pesanan aktif.
- Mencegah perubahan `prep_status` di layar dapur menimpa pesanan yang baru saja dibatalkan/diselesaikan.
- Menghilangkan query kosong berulang saat cabang belum memiliki pesanan aktif.
- Melengkapi konteks `old_value` dan ID cabang di `audit_logs` untuk aksi multi-cabang (`item.availability` dan `branch.open`).

---

## 2. Daftar Temuan & Solusi Minimal

### #1 (Kritis) — Atomic Conditional Update di `StaffOrderService::cancelWithRefund()`
- **Akar masalah**: pengecekan `$order->status->isActive()` dilakukan di luar transaksi sebelum `update()`, dan tidak ada syarat status pada query `UPDATE`. Dua request serentak (mis. Owner & Manager klik *Batalkan* bersamaan) bisa lolos keduanya dan menghasilkan **2 baris `refunds`** untuk 1 pesanan.
- **Solusi**:
  1. Di dalam `DB::transaction`, lakukan atomic update:
     ```php
     $activeValues = array_map(fn (OrderStatus $s) => $s->value, OrderStatus::active());
     $moved = Order::query()
         ->whereKey($order->id)
         ->whereIn('status', $activeValues)
         ->update(['status' => OrderStatus::Cancelled->value]);

     if ($moved === 0) {
         throw new OrderRejected('Pesanan sudah diubah oleh orang lain.');
     }
     ```
  2. Gunakan status aktual sebelum update (`$locked = Order::query()->whereKey($order->id)->lockForUpdate()->firstOrFail()`) agar `order_status_logs` dan `audit_logs` selalu mencatat status lama yang benar.
  3. Hanya setelah `$moved === 1`, masukkan baris `refunds`, `order_status_logs`, dan `audit_logs`.
- **Hasil**: secara matematis mustahil terjadi double refund walau ada 2 klik di milidetik yang sama.

### #2 (Sedang) — Transaksi & Re-check Status di `KitchenService::setPrep()`
- **Akar masalah**: `$item->update(['prep_status' => $status])` berjalan di luar transaksi tanpa memastikan ulang status pesanan di DB. Jika pesanan baru dibatalkan oleh kasir/manager di sela request, status item tetap berubah.
- **Solusi**:
  1. Bungkus `setPrep()` dengan `DB::transaction`.
  2. Ambil pesanan lewat `Order::query()->whereKey($item->order_id)->lockForUpdate()->firstOrFail()`.
  3. Cek ulang otorisasi cabang & `in_array($order->status, [OrderStatus::Paid, OrderStatus::Preparing], true)`.
  4. Baru update `$item->prep_status` dan jalankan `startPreparingOnFirstItem()`.

### #3 (Minor) — Early Return di `StaffOrderService::pendingRequestsByOrder()`
- **Akar masalah**: saat cabang belum memiliki pesanan aktif (`$orderIds === []`), dashboard polling tetap menjalankan query `WHERE order_id IN ()` tiap 2–3 detik.
- **Solusi**: tambahkan `if ($orderIds === []) { return []; }` di awal fungsi.

### #4 (Minor) — Audit Log Multi-Cabang yang Lengkap
- **`StaffOrderService::setItemAvailability()`**:
  - Baca status lama dari `branch_items` (default `true` bila belum ada override).
  - Simpan `old_value` (`cabang#ID: tersedia` / `habis`) dan `new_value` (`cabang#ID: tersedia` / `habis`).
- **`StaffOrderService::setBranchOpen()`**:
  - Catat `old_value` (`buka` / `tutup`) sebelum `update()` dan `new_value` (`buka` / `tutup`) sesudahnya.

---

## 3. Matriks File yang Disentuh (Minimal Diff)

| File | Aksi | Perubahan |
|---|---|---|
| `app/Services/StaffOrderService.php` | Ubah | Atomic `cancelWithRefund()`, early return `pendingRequestsByOrder()`, lengkapkan `AuditLog` pada `setItemAvailability()` & `setBranchOpen()` |
| `app/Services/KitchenService.php` | Ubah | Bungkus `setPrep()` dengan `DB::transaction` + `lockForUpdate()` |
| `tests/Feature/OrderKitchenHardeningTest.php` | Baru | Uji double-cancel protection, `setPrep` pada order non-aktif/cancelled, audit log `old_value`/`new_value` + konteks cabang |

---

## 4. Rencana Pengujian (`OrderKitchenHardeningTest.php`)

1. `cancelWithRefund()` pada pesanan yang sudah `cancelled` / `completed` → melempar `OrderRejected` dan **tidak menambah baris `refunds` baru**.
2. Simulasi stale model `$order` (status di memori masih `paid`, tapi di DB sudah `cancelled`) saat memanggil `cancelWithRefund()` → ditolak `OrderRejected`, jumlah baris `refunds` tetap 1.
3. Simulasi stale model `$item->order` (di memori masih `paid`, di DB sudah `cancelled`) saat memanggil `KitchenService::setPrep()` → ditolak `OrderRejected`, `prep_status` item tidak berubah.
4. `setItemAvailability()` mencatat `old_value` & `new_value` lengkap dengan `cabang#ID` di `audit_logs`.
5. `setBranchOpen()` mencatat `old_value` & `new_value` (`buka` → `tutup` / `tutup` → `buka`) di `audit_logs`.
6. Regresi: seluruh `KitchenRefundTest`, `StaffAccessTest`, `SecurityTest`, dan `BranchSwitchTest` tetap lulus.

---

## 5. Di Luar Lingkup

- Perubahan UI/Blade/CSS atau format JSON response API.
- Penambahan tabel/kolom database baru (skema tetap 100% kompatibel dengan instalasi yang ada).
- Modul Backoffice Fase 2 (stok, resep, shift, absensi).
