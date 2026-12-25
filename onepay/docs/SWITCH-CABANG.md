# Rancangan Switch Cabang & Hardening (Konteks Cabang Aktif)

Dokumen acuan tunggal untuk pengerjaan logika switch cabang di branch `onepay`. Dirancang **aman untuk produksi** (guard, rate limit, anti-enumeration, isolasi multi-tab) namun tetap **ringan dan tanpa over-engineering**.

---

## 1. Tujuan & Prinsip

- **Satu sumber kebenaran** (`App\Support\ActiveBranch`) untuk menentukan cabang aktif di halaman operasional staf/admin.
- **Model hybrid (URL + session)**:
  - Query `?branch=ID` tetap didukung dan menang atas session (aman untuk tautan dari *Semua cabang*, bookmark, dan multi-tab).
  - Cabang terpilih disimpan di session (`active_branch_id`, hanya integer ID) agar tidak reset saat berpindah antar menu.
- **Zero over-engineering**: tidak merombak seluruh route menjadi `/b/{slug}/...` dan tidak menambah paket/dependensi baru.
- **UI terpisah dari logika**: dokumen ini mengunci kontrak backend & keamanan; tampilan switcher dikerjakan terpisah di sisi UI.

---

## 2. Audit Lengkap Semua Controller

| Controller / Halaman | Kondisi Sebelumnya | Keputusan di Rancangan Ini |
|---|---|---|
| `DashboardController` | Baca `?branch=ID` (fallback `first()`), tidak disimpan | Pakai `ActiveBranch::resolve()` |
| `KitchenController` | Tidak baca `?branch=ID`, selalu `first()` | Pakai `ActiveBranch::resolve()` |
| `RefundController` | Tidak baca `?branch=ID`, selalu `first()` | Pakai `ActiveBranch::resolve()` |
| `TablesController` | Baca `?branch=ID` (fallback `first()`), tidak disimpan | Pakai `ActiveBranch::resolve()` |
| `MenuAdminController` | Baca `?branch=ID` (fallback `first()`), tidak disimpan | Pakai `ActiveBranch::resolve()` |
| `DiscountAdminController` | Menampilkan semua promo sesuai hak cabang user (checkbox cabang di form) | Tidak dipaksa single-branch (tetap seperti sekarang) |
| `ReportController` | Mendukung filter 1 cabang maupun "Semua cabang" (`null`) | Tetap dukung mode agregat (tidak dipaksa single-branch) |
| `OverviewController` | Ringkasan semua cabang khusus Owner | Tetap apa adanya |
| `StaffApiController`, `TableQrController`, `ExportController` | Endpoint API/aksi dengan ID cabang eksplisit | **Wajib tetap eksplisit** (tidak membaca session) |

---

## 3. Arsitektur & Protokol Resolusi `ActiveBranch`

### A. Urutan Prioritas `ActiveBranch::resolve(Request $request): ?Branch`

```mermaid
flowchart TD
    A["Cek cache request attributes\n(_onepay_active_branch)"] --> B{"Sudah ada di request ini?"}
    B -- "Ya" --> Z["Return hasil cache (0 query tambahan)"]
    B -- "Tidak" --> C["Ambil accessibleBranches() milik user\n(di-cache di request attributes)"]
    C --> D{"Koleksi kosong?"}
    D -- "Ya" --> E["Return null"]
    D -- "Tidak" --> F{"Ada ?branch=ID valid\ndan ada di accessibleBranches?"}
    F -- "Ya" --> G["Simpan active_branch_id ke session\n& return branch tersebut"]
    F -- "Tidak" --> H{"Session active_branch_id ada\ndi accessibleBranches?"}
    H -- "Ya" --> I["Return branch dari session"]
    H -- "Tidak" --> J["Simpan branch pertama ke session\n& return branch pertama"]
```

### B. Request-Scoped Caching (Anti Query Berulang)
- Controller dan view composer `layouts.staff` sama-sama membutuhkan `$accessibleBranches` dan `$activeBranch`.
- Keduanya disimpan di `$request->attributes` selama 1 siklus HTTP request.
- Hasilnya: **`accessibleBranches()` hanya query DB 1 kali per request**, bukan 2–3 kali.

### C. Session Hygiene
- Session hanya menyimpan **integer** (`active_branch_id`), bukan objek model `Branch` — selalu diverifikasi ulang terhadap `branches.is_active = true` dan hak akses user saat ini.
- Saat logout, `session()->invalidate()` (sudah ada di `LoginController`) otomatis membersihkan `active_branch_id`.

---

## 4. Protokol Guard, Rate Limit & Keamanan

| Lapisan | Protokol | Mekanisme & Alasan |
|---|---|---|
| **Auth & Session Guard** | `auth` + `EnsureUserIsActive` + `authenticateSessions()` | Sudah aktif global di `bootstrap/app.php`. Akun nonaktif atau ganti password langsung mencabut sesi. |
| **Branch Access Guard** | Validasi server-side lewat `accessibleBranches()` | Setiap `resolve()` maupun `set()` mengecek apakah cabang aktif dan boleh diakses oleh user. |
| **Anti-Enumeration** | Status seragam `403` untuk cabang ilegal/tidak ada | Pada `POST /staff/branch/switch`, validasi input cukup `['branch_id' => ['required', 'integer', 'min:1']]`. Jangan pakai rule `exists:branches,id` agar ID cabang tidak bisa ditebak lewat perbedaan `422` vs `403`. |
| **Rate Limiting** | `throttle:30,1` pada `POST /staff/branch/switch` | Mencegah spam session write dan brute-force enumerasi ID cabang (30x/menit cukup lega untuk penggunaan normal, ketat untuk bot). |
| **Open Redirect Guard** | Sanitasi URL referer (same-host only) | Redirect pasca-switch hanya menerima URL internal dengan host yang sama (atau path relatif `/...`). Jika referer kosong, eksternal, atau tidak valid → fallback ke `route($user->role->landingRoute())`. |
| **Redirect Query Sanitizer** | Hapus/ganti `?branch=` lama pada referer | **Mencegah bug kritis**: jika user di `/staff?branch=1` lalu switch ke cabang `2`, query `branch=1` lama dihapus/diganti agar tidak menimpa balik session menjadi `1`. |
| **Overview Redirect Rule** | Switch dari `/staff/overview` → `/staff` | Jika owner mengganti cabang dari halaman *Semua cabang*, arahkan langsung ke `staff.dashboard` cabang tersebut agar aksi terlihat langsung efeknya. |
| **Multi-Tab Isolation Guard** | API polling & mutasi wajib ID cabang eksplisit | `snapshot`, `advance`, `cancel`, `setOpen`, `setAvailability`, `layout`, `prep` tetap membaca `branch` dari request/model eksplisit, **tidak pernah** dari session. Tab 1 (Jakarta) tidak akan pernah tercemar jika Tab 2 pindah ke Bandung. |
| **CSRF & CSP Guard** | CSRF wajib + tanpa inline JS handler | Route `staff.branch.switch` tetap dilindungi CSRF. UI wajib pakai tombol submit biasa atau event listener di `ui.js` dengan `data-*` (sesuai `KEAMANAN.md`). |
| **Anomaly Logging** | `Log::warning` saat `403` switch cabang | Mencatat `user_id`, `role`, `requested_branch_id`, dan `ip` saat ada percobaan pindah ke cabang ilegal tanpa membanjiri tabel `audit_logs`. |

---

## 5. Perilaku per Role

| Role | Akses Cabang | `$canSwitchBranch` | Opsi "Semua cabang" |
|---|---|---|---|
| **Owner** | Semua cabang aktif | `true` bila cabang aktif > 1 | Menu **Semua cabang** (`staff.overview`) & **Laporan** |
| **Manager** | Cabang yang ditugaskan | `true` bila > 1 cabang | Di **Laporan** (bila > 1 cabang) |
| **Cashier** | Cabang yang ditugaskan | `true` bila > 1 cabang | Tidak |
| **Kitchen (Dapur/Bar)** | Cabang yang ditugaskan | `true` bila > 1 cabang | Tidak |
| **Warehouse** | Halaman penyambut Gudang | `false` / belum dipakai (Fase 2) | Tidak |

User yang hanya punya 1 cabang otomatis terkunci di cabang tersebut tanpa perlu menampilkan dropdown switcher.

---

## 6. Kontrak Backend & Endpoint (untuk Integrasi UI)

### A. Endpoint Switch Cabang
- **Route**: `POST /staff/branch/switch`
- **Nama route**: `staff.branch.switch`
- **Middleware**: `['auth', 'throttle:30,1']` (+ CSRF web)
- **Payload**: `branch_id` (integer, wajib, `>= 1`)
- **Respons HTML (form submit)**:
  - `302 Found`: redirect ke URL referer yang sudah disanitasi (tanpa `?branch=` lama, atau ke `staff.dashboard` jika berasal dari `staff.overview`), dengan flash `status`.
  - `403 Forbidden`: cabang tidak ada / tidak aktif / bukan hak akses user.
  - `422 Unprocessable Content`: `branch_id` kosong atau bukan integer positif.
  - `429 Too Many Requests`: melewati batas 30 kali per menit.
- **Respons JSON (`Accept: application/json`)**:
  - `200 OK`: `{ "branch_id": 2, "name": "Cabang Bandung" }`
  - `403 Forbidden`: `{ "error": "Tidak punya akses ke cabang ini." }`
  - `422 Unprocessable Content`: error validasi standar Laravel.

### B. Variabel View di `layouts.staff`
Disediakan otomatis melalui view composer di `AppServiceProvider` (memakai cache request dari `ActiveBranch`):
- `$activeBranch`: `?Branch` — cabang aktif saat ini.
- `$accessibleBranches`: `Collection<int, Branch>` — daftar cabang yang boleh diakses user.
- `$canSwitchBranch`: `bool` — `true` bila `$accessibleBranches->count() > 1`.

**Catatan UI**: tampilkan nama `$activeBranch->name` secara jelas di header/sidebar agar pengguna multi-tab selalu sadar sedang berada di cabang mana.

---

## 7. Matriks Perubahan File (Minimal Diff)

| File | Aksi | Keterangan |
|---|---|---|
| `app/Support/ActiveBranch.php` | Baru | `accessible()`, `resolve()`, `set()`, `clear()`, dengan request-scoped cache |
| `app/Http/Controllers/Staff/BranchSwitchController.php` | Baru | Validasi, guard `403`, anomaly log, sanitasi redirect (anti open-redirect & strip `?branch=`) |
| `routes/web.php` | Ubah | Daftarkan `POST /staff/branch/switch` dengan `throttle:30,1` |
| `app/Http/Controllers/Staff/DashboardController.php` | Ubah | Pakai `ActiveBranch::resolve($request)` |
| `app/Http/Controllers/Staff/KitchenController.php` | Ubah | Pakai `ActiveBranch::resolve($request)` |
| `app/Http/Controllers/Staff/RefundController.php` | Ubah | Pakai `ActiveBranch::resolve($request)` |
| `app/Http/Controllers/Admin/TablesController.php` | Ubah | Pakai `ActiveBranch::resolve($request)` |
| `app/Http/Controllers/Admin/MenuAdminController.php` | Ubah | Pakai `ActiveBranch::resolve($request)` |
| `app/Providers/AppServiceProvider.php` | Ubah | View composer untuk `layouts.staff` |
| `tests/Feature/BranchSwitchTest.php` | Baru | 12 skenario pengujian alur, guard, rate limit, dan sanitasi redirect |

---

## 8. Rencana Pengujian (`tests/Feature/BranchSwitchTest.php`)

1. Owner switch ke cabang B via `POST /staff/branch/switch` → tersimpan di session, respons JSON `200` dan HTML `302` bekerja.
2. Konteks cabang B bertahan saat membuka `Dashboard`, `Kitchen`, `Refund`, `Tables`, dan `Menu`.
3. **Fix bug referer `?branch=`**: user di `/staff?branch=1` lalu switch ke cabang `2` → redirect tidak membawa `?branch=1`, halaman berikutnya benar-benar memuat cabang `2`.
4. Switch dari `/staff/overview` mengarahkan ke `/staff` (dashboard cabang terpilih).
5. Query `?branch=A` pada URL menimpa session sementara dan memperbarui `active_branch_id` ke A.
6. **Anti-enumeration & IDOR**: manager/kasir switch ke cabang lain **atau** ID cabang yang tidak ada → sama-sama dibalas `403` (tidak `422`), session tidak berubah.
7. Query `?branch=999` atau cabang milik orang lain di URL → diabaikan secara aman (fallback ke session / cabang pertama).
8. **Session basi**: cabang di session dinonaktifkan atau akses user dicabut → `resolve()` otomatis fallback ke cabang valid pertama.
9. **Open Redirect Guard**: header `Referer: https://evil.example/phish` ditolak, fallback aman ke landing route internal.
10. **Rate Limit Guard**: > 30 request `POST /staff/branch/switch` dalam 1 menit dibalas `429`.
11. **Multi-Tab Isolation**: endpoint `staff.api.snapshot?branch=1` tetap mengembalikan data cabang `1` meski session sudah pindah ke cabang `2`.
12. **Regresi**: seluruh `SecurityTest` dan Feature test yang ada tetap lulus.

---

## 9. Di Luar Lingkup (Saat Ini)

- Refactor seluruh route menjadi `/b/{slug}/...`.
- Perubahan desain visual sidebar/header/card (dikerjakan di sisi UI).
- POS Web & modul Backoffice Fase 2 (stok, resep, karyawan, shift).
