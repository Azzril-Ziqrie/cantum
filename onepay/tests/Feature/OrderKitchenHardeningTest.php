<?php

namespace Tests\Feature;

use App\Enums\OrderStatus;
use App\Enums\PaymentOutcome;
use App\Enums\PrepStatus;
use App\Enums\Role;
use App\Models\AuditLog;
use App\Models\Branch;
use App\Models\Brand;
use App\Models\Category;
use App\Models\DiningTable;
use App\Models\Item;
use App\Models\Order;
use App\Models\User;
use App\Services\KitchenService;
use App\Services\OrderRejected;
use App\Services\OrderService;
use App\Services\PaymentService;
use App\Services\StaffOrderService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class OrderKitchenHardeningTest extends TestCase
{
    use RefreshDatabase;

    private Branch $branch;
    private DiningTable $table;
    private Item $item;
    private User $owner;

    protected function setUp(): void
    {
        parent::setUp();
        Brand::create(['id' => 1, 'name' => 'Cantum Kopi', 'tax_percent' => 0, 'service_percent' => 0, 'rounding_to' => 1, 'enabled_methods' => 'qris']);
        $this->branch = Branch::create(['name' => 'Cabang Kemang', 'is_open' => true]);
        $this->table = DiningTable::create(['branch_id' => $this->branch->id, 'label' => 'K1', 'token' => DiningTable::newToken()]);
        $category = Category::create(['name' => 'Kopi']);
        $this->item = Item::create(['category_id' => $category->id, 'name' => 'Es Kopi Susu', 'price' => 22000, 'station' => 'bar']);
        $this->owner = User::factory()->create(['role' => Role::Owner, 'is_active' => true]);
    }

    private function paidOrder(): Order
    {
        $order = app(OrderService::class)->create($this->table->load('branch'), [['item_id' => $this->item->id, 'qty' => 1]], [], 'qris', '127.0.0.1');
        app(PaymentService::class)->applyOutcome($order, PaymentOutcome::Paid, 'test');

        return $order->refresh()->load('items');
    }

    public function test_stale_order_cannot_create_double_refund_on_concurrent_cancel(): void
    {
        $order = $this->paidOrder();
        $staleCopy = Order::query()->findOrFail($order->id);

        $staff = app(StaffOrderService::class);
        $staff->cancelWithRefund($this->owner, $order, 'Bahan habis');

        $this->expectException(OrderRejected::class);
        try {
            $staff->cancelWithRefund($this->owner, $staleCopy, 'Klik kedua');
        } finally {
            $this->assertSame(1, DB::table('refunds')->where('order_id', $order->id)->count());
        }
    }

    public function test_kitchen_cannot_update_prep_status_when_order_was_cancelled_in_db(): void
    {
        $order = $this->paidOrder();
        $orderItem = $order->items->first();
        // Pastikan relasi di memori masih memuat status lama (`paid`)
        $orderItem->setRelation('order', clone $order);

        Order::query()->whereKey($order->id)->update(['status' => OrderStatus::Cancelled->value]);

        $this->expectException(OrderRejected::class);
        try {
            app(KitchenService::class)->setPrep($this->owner, $orderItem, PrepStatus::Making);
        } finally {
            $this->assertSame(PrepStatus::Queued, $orderItem->refresh()->prep_status);
        }
    }

    public function test_availability_and_branch_open_audit_logs_record_old_and_new_values(): void
    {
        $staff = app(StaffOrderService::class);

        $staff->setItemAvailability($this->owner, $this->branch->id, $this->item->id, false);
        $staff->setItemAvailability($this->owner, $this->branch->id, $this->item->id, true);

        $availLogs = AuditLog::query()->where('action', 'item.availability')->orderBy('id')->get();
        $this->assertCount(2, $availLogs);
        $this->assertSame("cabang#{$this->branch->id}: tersedia", $availLogs[0]->old_value);
        $this->assertSame("cabang#{$this->branch->id}: habis", $availLogs[0]->new_value);
        $this->assertSame("cabang#{$this->branch->id}: habis", $availLogs[1]->old_value);
        $this->assertSame("cabang#{$this->branch->id}: tersedia", $availLogs[1]->new_value);

        $staff->setBranchOpen($this->owner, $this->branch, false);
        $openLog = AuditLog::query()->where('action', 'branch.open')->latest('id')->firstOrFail();
        $this->assertSame('buka', $openLog->old_value);
        $this->assertSame('tutup', $openLog->new_value);
    }
}
