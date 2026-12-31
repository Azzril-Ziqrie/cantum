<?php

namespace App\Services;

use App\Enums\OrderStatus;
use App\Models\AuditLog;
use App\Models\Branch;
use App\Models\Brand;
use App\Models\Category;
use App\Models\DiningTable;
use App\Models\Order;
use App\Models\User;
use App\Services\Kasera\KaseraException;
use App\Services\Kasera\PaymentMethods;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;

/**
 * Layanan inti POS Kasir (Arsitektur Hybrid).
 * Menjadi satu-satunya sumber kebenaran transaksi untuk UI web Blade maupun Rust POS client.
 */
class PosService
{
    public const ORDER_TYPE_DINE_IN = 'dine_in';
    public const ORDER_TYPE_TAKEAWAY = 'takeaway';
    public const METHOD_CASH = 'cash';
    public const METHOD_EDC = 'edc';
    public const MAX_INSTANT_AMOUNT = 100_000_000;

    public function __construct(
        private readonly OrderService $orders,
        private readonly DiscountService $discounts,
        private readonly PaymentService $payments,
        private readonly BranchSchedule $schedule,
    ) {
    }

    public function authorizePos(User $user, int $branchId): void
    {
        if (!$user->role->canUsePos() || !$user->canAccessBranch($branchId)) {
            throw new AuthorizationException('Tidak punya akses POS di cabang ini.');
        }
    }

    /** Data awal layar kasir untuk satu cabang (menu, kategori, meja, promo, metode bayar). */
    public function bootstrap(User $user, Branch $branch): array
    {
        $this->authorizePos($user, $branch->id);

        $settings = $branch->effectiveSettings();
        $categories = Category::query()
            ->where('is_active', true)
            ->orderBy('sort_order')->orderBy('id')
            ->get(['id', 'name', 'sort_order'])
            ->map(fn (Category $c) => ['id' => (int) $c->id, 'name' => $c->name, 'sort_order' => (int) $c->sort_order])
            ->all();

        $tables = DiningTable::query()
            ->leftJoin('floor_areas as a', 'a.id', '=', 'dining_tables.floor_area_id')
            ->where('dining_tables.branch_id', $branch->id)
            ->where('dining_tables.is_active', true)
            ->orderBy('dining_tables.label')
            ->get(['dining_tables.id', 'dining_tables.label', 'dining_tables.seats', DB::raw("COALESCE(a.name, 'Denah') as area")])
            ->map(fn ($t) => [
                'id' => (int) $t->id,
                'label' => $t->label,
                'seats' => (int) $t->seats,
                'area' => $t->area,
            ])->all();

        $paymentMethods = [
            ['code' => self::METHOD_CASH, 'label' => PaymentMethods::label(self::METHOD_CASH), 'kind' => 'pos_instant', 'min' => 1, 'max' => self::MAX_INSTANT_AMOUNT],
            ['code' => self::METHOD_EDC, 'label' => PaymentMethods::label(self::METHOD_EDC), 'kind' => 'pos_instant', 'min' => 1, 'max' => self::MAX_INSTANT_AMOUNT],
        ];
        foreach ($settings->enabledMethods as $code) {
            $spec = PaymentMethods::find($code);
            if ($spec !== null) {
                $paymentMethods[] = [
                    'code' => $code,
                    'label' => $spec['label'],
                    'kind' => 'gateway',
                    'min' => (int) $spec['min'],
                    'max' => (int) $spec['max'],
                ];
            }
        }

        return [
            'branch' => [
                'id' => (int) $branch->id,
                'name' => $branch->name,
                'is_open' => (bool) $branch->is_open,
                'rules' => $branch->ruleChips(),
            ],
            'settings' => [
                'tax_percent' => (float) $settings->taxPercent,
                'service_percent' => (float) $settings->servicePercent,
                'rounding_to' => (int) $settings->roundingTo,
            ],
            'categories' => $categories,
            'menu' => $this->orders->branchMenu($branch->id),
            'tables' => $tables,
            'order_types' => [
                ['code' => self::ORDER_TYPE_DINE_IN, 'label' => 'Dine-in'],
                ['code' => self::ORDER_TYPE_TAKEAWAY, 'label' => 'Takeaway'],
            ],
            'payment_methods' => $paymentMethods,
            'promos' => $this->discounts->publicPromos($branch->id),
        ];
    }

    /** Hitung ulang harga keranjang POS di server tanpa menyimpan transaksi. */
    public function quote(User $user, Branch $branch, array $cart, ?string $promoCode = null): array
    {
        $this->authorizePos($user, $branch->id);

        $lines = $this->orders->priceCart($branch->id, $cart);
        $applied = $this->discounts->resolve($lines, $branch->id, $promoCode);

        return $this->orders->totals($lines, $branch->effectiveSettings(), $applied?->amount ?? 0) + [
            'discount_label' => $applied?->label,
        ];
    }

    /**
     * Buat transaksi POS (tunai, EDC, atau QRIS/VA Kasera) dengan perlindungan Idempotency-Key.
     *
     * @return array{replay: bool, order: Order}
     */
    public function createOrder(User $user, Branch $branch, array $payload, ?string $idempotencyKey, string $clientIp): array
    {
        $this->authorizePos($user, $branch->id);

        $orderType = (string) ($payload['order_type'] ?? self::ORDER_TYPE_DINE_IN);
        if (!in_array($orderType, [self::ORDER_TYPE_DINE_IN, self::ORDER_TYPE_TAKEAWAY], true)) {
            throw new OrderRejected('Tipe pesanan harus dine_in atau takeaway.');
        }

        $method = strtolower(trim((string) ($payload['method'] ?? '')));
        $cart = (array) ($payload['cart'] ?? []);
        $promoCode = isset($payload['promo_code']) && is_string($payload['promo_code']) ? trim($payload['promo_code']) : null;
        if ($promoCode === '') {
            $promoCode = null;
        }
        $customer = (array) ($payload['customer'] ?? []);
        $tableId = isset($payload['dining_table_id']) && $payload['dining_table_id'] !== null && $payload['dining_table_id'] !== ''
            ? (int) $payload['dining_table_id']
            : null;

        $normalizedKey = $this->normalizeIdempotencyKey($idempotencyKey);
        $hash = $normalizedKey !== null ? $this->fingerprint($branch->id, $orderType, $tableId, $cart, $promoCode, $method, $payload) : null;

        if ($normalizedKey !== null) {
            $existing = $this->findIdempotent($branch->id, $normalizedKey, $hash);
            if ($existing !== null) {
                return ['replay' => true, 'order' => $existing];
            }
        }

        $this->schedule->assertOrderable($branch);

        $table = null;
        if ($orderType === self::ORDER_TYPE_DINE_IN) {
            if ($tableId === null) {
                throw new OrderRejected('Meja wajib dipilih untuk pesanan dine-in.');
            }
            $table = DiningTable::query()
                ->whereKey($tableId)
                ->where('branch_id', $branch->id)
                ->where('is_active', true)
                ->first();
            if ($table === null) {
                throw new OrderRejected('Meja tidak valid atau tidak aktif di cabang ini.');
            }
        }

        $settings = $branch->effectiveSettings();
        $lines = $this->orders->priceCart($branch->id, $cart);
        $applied = $this->discounts->resolve($lines, $branch->id, $promoCode);
        $totals = $this->orders->totals($lines, $settings, $applied?->amount ?? 0);

        $isInstant = in_array($method, [self::METHOD_CASH, self::METHOD_EDC], true);
        if (!$isInstant) {
            $this->orders->assertMethodAllowed($method, $totals['total'], $settings);
        } elseif ($totals['total'] > self::MAX_INSTANT_AMOUNT) {
            throw new OrderRejected('Total melebihi batas transaksi POS.');
        }

        $paymentDetails = $isInstant ? $this->buildInstantPaymentDetails($method, $totals['total'], $payload, $user) : null;

        try {
            $order = DB::transaction(function () use (
                $user,
                $branch,
                $table,
                $orderType,
                $customer,
                $totals,
                $applied,
                $lines,
                $method,
                $isInstant,
                $paymentDetails,
                $normalizedKey,
                $hash,
                $clientIp,
            ): Order {
                if ($applied !== null) {
                    $this->discounts->reserveUsage($applied);
                }

                $now = now();
                $status = $isInstant ? OrderStatus::Paid : OrderStatus::PendingPayment;

                $order = Order::create([
                    'code' => $this->orders->newCode(),
                    'branch_id' => $branch->id,
                    'dining_table_id' => $table?->id,
                    'table_label' => $table?->label ?? 'Takeaway',
                    'order_type' => $orderType,
                    'source' => 'pos',
                    'created_by' => $user->id,
                    'status' => $status,
                    'customer_name' => mb_substr(trim((string) ($customer['name'] ?? '')), 0, 80) ?: null,
                    'customer_phone' => mb_substr(trim((string) ($customer['phone'] ?? '')), 0, 30) ?: null,
                    'discount_label' => $applied?->label,
                    'discount_id' => $applied?->discountId,
                    'expires_at' => $now->copy()->addMinutes((int) config('onepay.order_expiry_minutes')),
                    'paid_at' => $isInstant ? $now : null,
                    'client_ip' => $clientIp,
                    'idempotency_key' => $normalizedKey,
                    'idempotency_hash' => $hash,
                ] + $totals);

                $this->orders->insertLines($order, $lines);

                $order->payment()->create([
                    'method' => $method,
                    'amount' => $totals['total'],
                    'status' => $isInstant ? 'paid' : 'pending',
                    'details' => $paymentDetails,
                    'paid_at' => $isInstant ? $now : null,
                ]);

                $actor = 'user:' . $user->id;
                $order->logStatus(null, $status, $actor, $isInstant ? "POS {$method}" : 'POS gateway');

                $auditAction = match ($method) {
                    self::METHOD_CASH => 'pos.order_cash',
                    self::METHOD_EDC => 'pos.order_edc',
                    default => 'pos.order_gateway',
                };
                AuditLog::record(
                    $user,
                    $auditAction,
                    'order',
                    $order->id,
                    null,
                    "{$order->code} ({$orderType}, {$method}, Rp {$totals['total']})",
                );

                return $order;
            });
        } catch (UniqueConstraintViolationException $conflict) {
            if ($normalizedKey !== null) {
                $existing = $this->findIdempotent($branch->id, $normalizedKey, $hash);
                if ($existing !== null) {
                    return ['replay' => true, 'order' => $existing];
                }
            }
            throw $conflict;
        }

        if (!$isInstant) {
            try {
                $this->payments->ensureGatewayPayment($order);
            } catch (KaseraException $error) {
                $this->payments->logGatewayFailure($order, $error);
            }
        }

        return [
            'replay' => false,
            'order' => $order->refresh()->load('payment', 'items.modifiers', 'branch', 'creator'),
        ];
    }

    /** Data struk siap cetak (58mm/80mm browser print maupun ESC/POS Rust). */
    public function receipt(User $user, Order $order): array
    {
        $this->authorizePos($user, $order->branch_id);
        $order->loadMissing('branch', 'creator', 'items.modifiers', 'payment');

        $brand = Brand::current();
        $payment = $order->payment;
        $details = is_array($payment?->details) ? $payment->details : [];
        $method = (string) ($payment?->method ?? '');

        return [
            'brand' => [
                'name' => $brand->name,
                'tagline' => $brand->tagline,
            ],
            'branch' => [
                'id' => (int) $order->branch_id,
                'name' => $order->branch?->name ?? '',
                'address' => $order->branch?->address,
            ],
            'order' => [
                'code' => $order->code,
                'order_type' => (string) ($order->order_type ?: self::ORDER_TYPE_DINE_IN),
                'source' => (string) ($order->source ?: 'qr'),
                'table_label' => $order->table_label,
                'customer_name' => $order->customer_name,
                'cashier_name' => $order->creator?->name ?? ($details['cashier_name'] ?? null),
                'status' => $order->status->value,
                'created_at' => $order->created_at?->toIso8601String(),
                'paid_at' => $order->paid_at?->toIso8601String(),
            ],
            'lines' => $order->items->map(fn ($line) => [
                'name' => $line->name,
                'qty' => (int) $line->qty,
                'unit_price' => (int) $line->unit_price,
                'line_total' => (int) ($line->unit_price * $line->qty),
                'modifiers' => $line->modifiers->pluck('name')->values()->all(),
                'note' => $line->note,
            ])->values()->all(),
            'totals' => [
                'subtotal' => (int) $order->subtotal,
                'discount' => (int) ($order->discount ?? 0),
                'discount_label' => $order->discount_label,
                'service' => (int) $order->service,
                'tax' => (int) $order->tax,
                'rounding' => (int) $order->rounding,
                'total' => (int) $order->total,
            ],
            'payment' => [
                'method' => $method,
                'method_label' => PaymentMethods::label($method),
                'status' => (string) ($payment?->status ?? 'pending'),
                'amount' => (int) ($payment?->amount ?? $order->total),
                'cash_received' => $method === self::METHOD_CASH ? (int) ($details['cash_received'] ?? 0) : null,
                'change' => $method === self::METHOD_CASH ? (int) ($details['change'] ?? 0) : null,
                'edc' => $method === self::METHOD_EDC ? [
                    'provider' => $details['edc_provider'] ?? null,
                    'approval_code' => $details['approval_code'] ?? null,
                    'card_last4' => $details['card_last4'] ?? null,
                    'note' => $details['note'] ?? null,
                ] : null,
            ],
        ];
    }

    /** Format respons standar untuk `POST /staff/api/pos/orders`. */
    public function presentOrderResponse(Order $order, bool $replay): array
    {
        $order->loadMissing('payment');
        $payment = $order->payment;
        $method = (string) ($payment?->method ?? '');
        $isInstant = in_array($method, [self::METHOD_CASH, self::METHOD_EDC], true);

        return [
            'idempotent_replay' => $replay,
            'order' => [
                'id' => (int) $order->id,
                'code' => $order->code,
                'branch_id' => (int) $order->branch_id,
                'order_type' => (string) ($order->order_type ?: self::ORDER_TYPE_DINE_IN),
                'source' => (string) ($order->source ?: 'pos'),
                'table_label' => $order->table_label,
                'status' => $order->status->value,
                'subtotal' => (int) $order->subtotal,
                'discount' => (int) ($order->discount ?? 0),
                'discount_label' => $order->discount_label,
                'service' => (int) $order->service,
                'tax' => (int) $order->tax,
                'rounding' => (int) $order->rounding,
                'total' => (int) $order->total,
                'paid_at' => $order->paid_at?->toIso8601String(),
            ],
            'payment' => [
                'method' => $method,
                'method_label' => PaymentMethods::label($method),
                'status' => (string) ($payment?->status ?? 'pending'),
                'amount' => (int) ($payment?->amount ?? $order->total),
                'details' => $payment?->details,
                'pay_url' => $isInstant ? null : route('pay.show', $order),
            ],
            'receipt_url' => route('staff.pos.receipt', $order),
        ];
    }

    private function buildInstantPaymentDetails(string $method, int $total, array $payload, User $user): array
    {
        if ($method === self::METHOD_CASH) {
            $raw = $payload['cash_received'] ?? null;
            if (!is_numeric($raw) || (int) $raw != $raw) {
                throw new OrderRejected('Nominal tunai diterima wajib berupa angka Rupiah bulat.');
            }
            $received = (int) $raw;
            if ($received < $total) {
                throw new OrderRejected('Uang tunai yang diterima kurang dari total pembayaran.');
            }
            if ($received > self::MAX_INSTANT_AMOUNT) {
                throw new OrderRejected('Nominal tunai diterima melebihi batas wajar.');
            }

            return [
                'cash_received' => $received,
                'change' => $received - $total,
                'cashier_id' => $user->id,
                'cashier_name' => $user->name,
            ];
        }

        $edc = is_array($payload['edc'] ?? null) ? $payload['edc'] : [];
        $last4 = preg_replace('/\D+/', '', (string) ($edc['card_last4'] ?? ''));

        return [
            'edc_provider' => mb_substr(trim((string) ($edc['provider'] ?? '')), 0, 40) ?: null,
            'approval_code' => mb_substr(trim((string) ($edc['approval_code'] ?? '')), 0, 40) ?: null,
            'card_last4' => $last4 !== '' ? substr($last4, -4) : null,
            'note' => mb_substr(trim((string) ($edc['note'] ?? '')), 0, 120) ?: null,
            'cashier_id' => $user->id,
            'cashier_name' => $user->name,
        ];
    }

    private function normalizeIdempotencyKey(?string $key): ?string
    {
        if ($key === null) {
            return null;
        }
        $key = trim($key);
        if ($key === '') {
            return null;
        }
        if (strlen($key) > 80 || !preg_match('/^[A-Za-z0-9._:-]+$/', $key)) {
            throw new OrderRejected('Format Idempotency-Key tidak valid.');
        }
        return $key;
    }

    private function fingerprint(int $branchId, string $orderType, ?int $tableId, array $cart, ?string $promoCode, string $method, array $payload): string
    {
        $canonicalCart = array_map(function ($entry): array {
            $entry = (array) $entry;
            $mods = array_map('intval', (array) ($entry['modifier_ids'] ?? $entry['modifiers'] ?? []));
            sort($mods);

            return [
                'item_id' => (int) ($entry['item_id'] ?? 0),
                'qty' => (int) ($entry['qty'] ?? 0),
                'modifiers' => $mods,
                'note' => trim((string) ($entry['note'] ?? '')),
            ];
        }, $cart);

        return hash('sha256', json_encode([
            'branch_id' => $branchId,
            'order_type' => $orderType,
            'dining_table_id' => $tableId,
            'cart' => $canonicalCart,
            'promo_code' => $promoCode !== null ? mb_strtolower($promoCode) : null,
            'method' => $method,
            'cash_received' => $method === self::METHOD_CASH ? (int) ($payload['cash_received'] ?? 0) : null,
        ], JSON_THROW_ON_ERROR));
    }

    private function findIdempotent(int $branchId, string $key, string $hash): ?Order
    {
        $existing = Order::query()
            ->with('payment', 'items.modifiers', 'branch', 'creator')
            ->where('branch_id', $branchId)
            ->where('idempotency_key', $key)
            ->first();

        if ($existing === null) {
            return null;
        }
        if ($existing->idempotency_hash !== $hash) {
            throw new PosConflictException('Idempotency-Key sudah dipakai untuk transaksi dengan isi berbeda.');
        }
        return $existing;
    }
}
