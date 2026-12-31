<?php

namespace Tests\Feature;

use App\Enums\OrderStatus;
use App\Enums\PaymentOutcome;
use App\Enums\Role;
use App\Models\AuditLog;
use App\Models\Branch;
use App\Models\Brand;
use App\Models\Category;
use App\Models\DiningTable;
use App\Models\Discount;
use App\Models\FloorArea;
use App\Models\Item;
use App\Models\Order;
use App\Models\User;
use App\Services\BranchOverviewService;
use App\Services\PaymentService;
use App\Services\Reports\ReportService;
use App\Services\StaffOrderService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class PosTest extends TestCase
{
    use RefreshDatabase;

    private Branch $kemang;
    private Branch $dago;
    private DiningTable $kemangTable;
    private DiningTable $dagoTable;
    private Item $latte;
    private Item $nasi;
    private int $largeModifierId;

    protected function setUp(): void
    {
        parent::setUp();
        Brand::create([
            'id' => 1,
            'name' => 'Cantum Kopi',
            'tax_percent' => 10,
            'service_percent' => 5,
            'rounding_to' => 100,
            'enabled_methods' => 'qris,va_bca',
        ]);

        $this->kemang = Branch::create(['name' => 'Cabang Kemang', 'address' => 'Jl. Kemang No. 10', 'is_open' => true]);
        $this->dago = Branch::create(['name' => 'Cabang Dago', 'address' => 'Jl. Dago No. 88', 'is_open' => true]);

        $areaK = FloorArea::create(['branch_id' => $this->kemang->id, 'name' => 'Denah']);
        $areaD = FloorArea::create(['branch_id' => $this->dago->id, 'name' => 'Denah']);
        $this->kemangTable = DiningTable::create(['branch_id' => $this->kemang->id, 'floor_area_id' => $areaK->id, 'label' => 'K1', 'seats' => 4, 'token' => DiningTable::newToken()]);
        $this->dagoTable = DiningTable::create(['branch_id' => $this->dago->id, 'floor_area_id' => $areaD->id, 'label' => 'D1', 'seats' => 4, 'token' => DiningTable::newToken()]);

        $coffee = Category::create(['name' => 'Kopi', 'sort_order' => 1]);
        $food = Category::create(['name' => 'Makanan', 'sort_order' => 2]);

        $this->latte = Item::create(['category_id' => $coffee->id, 'name' => 'Es Kopi Susu', 'price' => 20000, 'cost' => 7000, 'station' => 'bar']);
        $group = $this->latte->modifierGroups()->create(['name' => 'Ukuran', 'required' => true]);
        $group->modifiers()->create(['name' => 'Reguler', 'price_delta' => 0]);
        $this->largeModifierId = $group->modifiers()->create(['name' => 'Besar', 'price_delta' => 5000])->id;

        $this->nasi = Item::create(['category_id' => $food->id, 'name' => 'Nasi Goreng', 'price' => 30000, 'cost' => 12000, 'station' => 'kitchen']);
    }

    private function user(Role $role, Branch ...$branches): User
    {
        $user = User::factory()->create(['role' => $role, 'is_active' => true]);
        if ($branches !== []) {
            $user->branches()->sync(collect($branches)->pluck('id')->all());
        }

        return $user;
    }

    public function test_allowed_roles_can_bootstrap_and_kitchen_warehouse_are_denied(): void
    {
        $owner = $this->user(Role::Owner);
        $manager = $this->user(Role::Manager, $this->kemang);
        $cashier = $this->user(Role::Cashier, $this->kemang);
        $kitchen = $this->user(Role::Kitchen, $this->kemang);
        $warehouse = $this->user(Role::Warehouse, $this->kemang);

        foreach ([$owner, $manager, $cashier] as $allowed) {
            $this->actingAs($allowed)
                ->getJson(route('staff.pos.bootstrap', ['branch' => $this->kemang->id]))
                ->assertOk()
                ->assertJsonPath('branch.id', $this->kemang->id)
                ->assertJsonCount(2, 'order_types')
                ->assertJsonPath('payment_methods.0.code', 'cash')
                ->assertJsonPath('payment_methods.1.code', 'edc');
        }

        foreach ([$kitchen, $warehouse] as $denied) {
            $this->actingAs($denied)
                ->getJson(route('staff.pos.bootstrap', ['branch' => $this->kemang->id]))
                ->assertStatus(403);
        }
    }

    public function test_cross_branch_idor_is_rejected_for_all_pos_endpoints(): void
    {
        $cashierKemang = $this->user(Role::Cashier, $this->kemang);
        $owner = $this->user(Role::Owner);

        // Buat 1 order di Dago untuk uji receipt IDOR
        $created = $this->actingAs($owner)->postJson(route('staff.pos.orders.store'), [
            'branch_id' => $this->dago->id,
            'order_type' => 'takeaway',
            'cart' => [['item_id' => $this->nasi->id, 'qty' => 1]],
            'method' => 'cash',
            'cash_received' => 50000,
        ])->assertCreated();
        $code = $created->json('order.code');

        $this->actingAs($cashierKemang)
            ->getJson(route('staff.pos.bootstrap', ['branch' => $this->dago->id]))
            ->assertStatus(403);

        $this->actingAs($cashierKemang)
            ->postJson(route('staff.pos.quote'), [
                'branch_id' => $this->dago->id,
                'cart' => [['item_id' => $this->nasi->id, 'qty' => 1]],
            ])
            ->assertStatus(403);

        $this->actingAs($cashierKemang)
            ->postJson(route('staff.pos.orders.store'), [
                'branch_id' => $this->dago->id,
                'order_type' => 'takeaway',
                'cart' => [['item_id' => $this->nasi->id, 'qty' => 1]],
                'method' => 'cash',
                'cash_received' => 50000,
            ])
            ->assertStatus(403);

        $this->actingAs($cashierKemang)
            ->getJson(route('staff.pos.receipt', $code))
            ->assertStatus(403);
    }

    public function test_quote_calculates_promo_service_tax_and_rounding_without_saving(): void
    {
        Discount::create([
            'name' => 'Diskon 10%',
            'code' => 'HEMAT10',
            'type' => Discount::TYPE_PERCENT,
            'value' => 10,
            'scope' => Discount::SCOPE_ORDER,
            'all_branches' => true,
            'is_active' => true,
        ]);

        $cashier = $this->user(Role::Cashier, $this->kemang);
        $this->actingAs($cashier)
            ->postJson(route('staff.pos.quote'), [
                'branch_id' => $this->kemang->id,
                'order_type' => 'takeaway',
                'cart' => [['item_id' => $this->latte->id, 'qty' => 2, 'modifiers' => [$this->largeModifierId]]],
                'promo_code' => 'HEMAT10',
            ])
            ->assertOk()
            ->assertJson([
                'subtotal' => 50000,
                'discount' => 5000,
                'discount_label' => 'Diskon 10%',
                'service' => 2250,
                'tax' => 4725,
                'rounding' => 25,
                'total' => 52000,
            ]);

        $this->assertDatabaseCount('orders', 0);
    }

    public function test_cash_dine_in_order_is_paid_immediately_with_change_and_audit(): void
    {
        $cashier = $this->user(Role::Cashier, $this->kemang);

        // Nasi 30.000 + service 5% (1.500) + tax 10% (3.150) = 34.650 -> rounding 100 = 34.700
        $res = $this->actingAs($cashier)
            ->postJson(route('staff.pos.orders.store'), [
                'branch_id' => $this->kemang->id,
                'order_type' => 'dine_in',
                'dining_table_id' => $this->kemangTable->id,
                'customer' => ['name' => 'Satjan Lingga'],
                'cart' => [['item_id' => $this->nasi->id, 'qty' => 1, 'price' => 1]], // manipulasi harga harus diabaikan
                'method' => 'cash',
                'cash_received' => 50000,
            ])
            ->assertCreated()
            ->assertJsonPath('order.status', 'paid')
            ->assertJsonPath('order.source', 'pos')
            ->assertJsonPath('order.order_type', 'dine_in')
            ->assertJsonPath('order.table_label', 'K1')
            ->assertJsonPath('order.total', 34700)
            ->assertJsonPath('payment.method', 'cash')
            ->assertJsonPath('payment.details.cash_received', 50000)
            ->assertJsonPath('payment.details.change', 15300)
            ->assertJsonPath('payment.pay_url', null);

        $orderId = $res->json('order.id');
        $active = app(StaffOrderService::class)->activeOrders($this->kemang->id);
        $this->assertCount(1, $active);
        $this->assertSame($orderId, $active[0]['id']);

        $this->assertTrue(AuditLog::query()->where('action', 'pos.order_cash')->where('entity_id', $orderId)->exists());
    }

    public function test_cash_takeaway_enters_kitchen_but_does_not_occupy_floor_table(): void
    {
        $owner = $this->user(Role::Owner);

        $this->actingAs($owner)
            ->postJson(route('staff.pos.orders.store'), [
                'branch_id' => $this->kemang->id,
                'order_type' => 'takeaway',
                'dining_table_id' => null,
                'customer' => ['name' => 'Cut Mutia'],
                'cart' => [['item_id' => $this->nasi->id, 'qty' => 1]],
                'method' => 'cash',
                'cash_received' => 40000,
            ])
            ->assertCreated()
            ->assertJsonPath('order.order_type', 'takeaway')
            ->assertJsonPath('order.table_label', 'Takeaway')
            ->assertJsonPath('order.status', 'paid');

        // Masuk ke antrian dapur/aktif
        $active = app(StaffOrderService::class)->activeOrders($this->kemang->id);
        $this->assertCount(1, $active);
        $this->assertSame('Takeaway', $active[0]['table']);

        // Denah meja tetap kosong & BranchOverviewService tables_occupied = 0
        $floor = app(StaffOrderService::class)->floorPlan($this->kemang->id);
        $this->assertSame('empty', $floor[0]['tables'][0]['status']);

        $overview = collect(app(BranchOverviewService::class)->overview($owner))->keyBy('id');
        $this->assertSame(0, $overview[$this->kemang->id]['tables_occupied']);
        $this->assertSame(1, $overview[$this->kemang->id]['active_total']);
    }

    public function test_underpaid_cash_is_rejected_with_422(): void
    {
        $cashier = $this->user(Role::Cashier, $this->kemang);

        $this->actingAs($cashier)
            ->postJson(route('staff.pos.orders.store'), [
                'branch_id' => $this->kemang->id,
                'order_type' => 'takeaway',
                'cart' => [['item_id' => $this->nasi->id, 'qty' => 1]],
                'method' => 'cash',
                'cash_received' => 10000,
            ])
            ->assertStatus(422);

        $this->assertDatabaseCount('orders', 0);
    }

    public function test_edc_payment_marks_paid_and_records_edc_details(): void
    {
        $cashier = $this->user(Role::Cashier, $this->kemang);

        $res = $this->actingAs($cashier)
            ->postJson(route('staff.pos.orders.store'), [
                'branch_id' => $this->kemang->id,
                'order_type' => 'dine_in',
                'dining_table_id' => $this->kemangTable->id,
                'cart' => [['item_id' => $this->nasi->id, 'qty' => 1]],
                'method' => 'edc',
                'edc' => [
                    'provider' => 'BCA',
                    'approval_code' => '774120',
                    'card_last4' => '4242',
                    'note' => 'Debit BCA',
                ],
            ])
            ->assertCreated()
            ->assertJsonPath('order.status', 'paid')
            ->assertJsonPath('payment.method', 'edc')
            ->assertJsonPath('payment.details.edc_provider', 'BCA')
            ->assertJsonPath('payment.details.approval_code', '774120')
            ->assertJsonPath('payment.details.card_last4', '4242');

        $this->assertTrue(AuditLog::query()->where('action', 'pos.order_edc')->where('entity_id', $res->json('order.id'))->exists());
    }

    public function test_pos_qris_stays_pending_until_gateway_confirms_and_expires_via_cron(): void
    {
        config(['onepay.kasera.api_key' => 'kp_test_dummy']);
        Http::fake([
            'https://pay.kasera.id/*' => Http::response([
                'data' => [
                    'id' => 'txn_pos_001',
                    'payment_method' => 'qris',
                    'payment' => ['qr_string' => '000201010212MOCKQR'],
                    'instructions' => ['title' => 'Scan QRIS', 'steps' => ['Buka e-wallet']],
                    'expires_at' => now()->addMinutes(15)->toIso8601String(),
                ],
            ], 201),
        ]);

        $cashier = $this->user(Role::Cashier, $this->kemang);
        $res = $this->actingAs($cashier)
            ->postJson(route('staff.pos.orders.store'), [
                'branch_id' => $this->kemang->id,
                'order_type' => 'takeaway',
                'cart' => [['item_id' => $this->nasi->id, 'qty' => 1]],
                'method' => 'qris',
            ])
            ->assertCreated()
            ->assertJsonPath('order.status', 'pending_payment')
            ->assertJsonPath('payment.status', 'pending');

        $this->assertNotNull($res->json('payment.pay_url'));
        // Belum masuk dapur sebelum webhook konfirmasi!
        $this->assertCount(0, app(StaffOrderService::class)->activeOrders($this->kemang->id));

        // Simulasikan kadaluwarsa lewat cron `onepay:expire-orders`
        $order = Order::query()->findOrFail($res->json('order.id'));
        $order->update(['expires_at' => now()->subMinute()]);
        $this->artisan('onepay:expire-orders')->assertExitCode(0);
        $this->assertSame(OrderStatus::Expired, $order->refresh()->status);
    }

    public function test_dine_in_requires_active_table_belonging_to_same_branch(): void
    {
        $owner = $this->user(Role::Owner);

        // Tanpa meja
        $this->actingAs($owner)->postJson(route('staff.pos.orders.store'), [
            'branch_id' => $this->kemang->id,
            'order_type' => 'dine_in',
            'cart' => [['item_id' => $this->nasi->id, 'qty' => 1]],
            'method' => 'cash',
            'cash_received' => 50000,
        ])->assertStatus(422);

        // Meja milik cabang Dago dipakai di cabang Kemang
        $this->actingAs($owner)->postJson(route('staff.pos.orders.store'), [
            'branch_id' => $this->kemang->id,
            'order_type' => 'dine_in',
            'dining_table_id' => $this->dagoTable->id,
            'cart' => [['item_id' => $this->nasi->id, 'qty' => 1]],
            'method' => 'cash',
            'cash_received' => 50000,
        ])->assertStatus(422);
    }

    public function test_idempotency_key_replays_identical_order_and_rejects_conflicting_payload(): void
    {
        $cashier = $this->user(Role::Cashier, $this->kemang);
        $payload = [
            'branch_id' => $this->kemang->id,
            'order_type' => 'takeaway',
            'cart' => [['item_id' => $this->nasi->id, 'qty' => 1]],
            'method' => 'cash',
            'cash_received' => 50000,
        ];

        $first = $this->actingAs($cashier)
            ->withHeader('Idempotency-Key', 'pos-order-uuid-001')
            ->postJson(route('staff.pos.orders.store'), $payload)
            ->assertCreated()
            ->assertJsonPath('idempotent_replay', false);

        // Kirim ulang persis sama -> 200 dengan order sama, tetap 1 baris di DB
        $replay = $this->actingAs($cashier)
            ->withHeader('Idempotency-Key', 'pos-order-uuid-001')
            ->postJson(route('staff.pos.orders.store'), $payload)
            ->assertOk()
            ->assertJsonPath('idempotent_replay', true)
            ->assertJsonPath('order.id', $first->json('order.id'))
            ->assertJsonPath('order.code', $first->json('order.code'));

        $this->assertDatabaseCount('orders', 1);
        $this->assertDatabaseCount('payments', 1);

        // Key sama tapi keranjang beda -> 409 Conflict
        $differentPayload = $payload;
        $differentPayload['cart'] = [['item_id' => $this->nasi->id, 'qty' => 2]];
        $differentPayload['cash_received'] = 100000;

        $this->actingAs($cashier)
            ->withHeader('Idempotency-Key', 'pos-order-uuid-001')
            ->postJson(route('staff.pos.orders.store'), $differentPayload)
            ->assertStatus(409);

        $this->assertSame($first->json('order.code'), $replay->json('order.code'));
    }

    public function test_pos_order_endpoint_is_rate_limited(): void
    {
        $owner = $this->user(Role::Owner);

        for ($i = 0; $i < 30; $i++) {
            $this->actingAs($owner)
                ->postJson(route('staff.pos.orders.store'), [
                    'branch_id' => $this->kemang->id,
                    'order_type' => 'takeaway',
                    'cart' => [],
                    'method' => 'cash',
                ])
                ->assertStatus(422);
        }

        $this->actingAs($owner)
            ->postJson(route('staff.pos.orders.store'), [
                'branch_id' => $this->kemang->id,
                'order_type' => 'takeaway',
                'cart' => [],
                'method' => 'cash',
            ])
            ->assertStatus(429);
    }

    public function test_receipt_and_reports_include_pos_cash_and_edc_transactions(): void
    {
        $owner = $this->user(Role::Owner);

        $cashRes = $this->actingAs($owner)->postJson(route('staff.pos.orders.store'), [
            'branch_id' => $this->kemang->id,
            'order_type' => 'takeaway',
            'customer' => ['name' => 'Rangga Pratama'],
            'cart' => [['item_id' => $this->nasi->id, 'qty' => 1]],
            'method' => 'cash',
            'cash_received' => 50000,
        ])->assertCreated();

        $this->actingAs($owner)->postJson(route('staff.pos.orders.store'), [
            'branch_id' => $this->kemang->id,
            'order_type' => 'dine_in',
            'dining_table_id' => $this->kemangTable->id,
            'cart' => [['item_id' => $this->latte->id, 'qty' => 1, 'modifiers' => [$this->largeModifierId]]],
            'method' => 'edc',
            'edc' => ['provider' => 'Mandiri', 'approval_code' => '991122'],
        ])->assertCreated();

        // Uji endpoint receipt JSON
        $this->actingAs($owner)
            ->getJson(route('staff.pos.receipt', $cashRes->json('order.code')))
            ->assertOk()
            ->assertJsonPath('brand.name', 'Cantum Kopi')
            ->assertJsonPath('branch.name', 'Cabang Kemang')
            ->assertJsonPath('order.order_type', 'takeaway')
            ->assertJsonPath('order.customer_name', 'Rangga Pratama')
            ->assertJsonPath('lines.0.name', 'Nasi Goreng')
            ->assertJsonPath('payment.method', 'cash')
            ->assertJsonPath('payment.method_label', 'Tunai')
            ->assertJsonPath('payment.cash_received', 50000)
            ->assertJsonPath('payment.change', 15300);

        // Uji laporan penjualan (ReportService)
        $reports = app(ReportService::class);
        $today = now()->toDateString();
        $filter = $reports->filterFor($owner, (string) $this->kemang->id, $today, $today);
        $summary = $reports->summary($filter);
        $methods = collect($reports->byMethod($filter))->keyBy('method');

        $this->assertSame(2, $summary['paid_orders']);
        $this->assertTrue($methods->has('cash'));
        $this->assertTrue($methods->has('edc'));

        // Laporan meja tetap hanya menghitung order dine-in (bukan takeaway)
        $tables = collect($reports->tables($filter))->keyBy('label');
        $this->assertSame(1, $tables['K1']['orders']);
    }
}
