<?php

namespace Tests\Feature;

use App\Enums\OrderStatus;
use App\Models\Branch;
use App\Models\Brand;
use App\Models\DiningTable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class PruneLogsTest extends TestCase
{
    use RefreshDatabase;

    private Branch $branch;
    private DiningTable $table;

    protected function setUp(): void
    {
        parent::setUp();
        Brand::create(['id' => 1, 'name' => 'Cantum Kopi', 'tax_percent' => 0, 'service_percent' => 0, 'rounding_to' => 1, 'enabled_methods' => 'qris']);
        $this->branch = Branch::create(['name' => 'Cabang Utama']);
        $this->table = DiningTable::create(['branch_id' => $this->branch->id, 'label' => 'A1', 'token' => DiningTable::newToken()]);
    }

    private function insertOrder(string $code, string $status, ?string $paidAt, bool $needsReview, string $createdAt): int
    {
        return DB::table('orders')->insertGetId([
            'code' => $code,
            'branch_id' => $this->branch->id,
            'dining_table_id' => $this->table->id,
            'table_label' => 'A1',
            'status' => $status,
            'subtotal' => 20000,
            'service' => 0,
            'tax' => 0,
            'rounding' => 0,
            'total' => 20000,
            'paid_at' => $paidAt,
            'expires_at' => now()->addMinutes(15)->toDateTimeString(),
            'needs_review' => $needsReview,
            'created_at' => $createdAt,
            'updated_at' => $createdAt,
        ]);
    }

    public function test_dry_run_reports_counts_without_deleting_anything(): void
    {
        $old = now()->subDays(120)->toDateTimeString();
        DB::table('payment_webhooks')->insert(['event' => 'payment.paid', 'signature_valid' => true, 'body' => '{}', 'result' => 'applied', 'received_at' => $old]);
        DB::table('table_scans')->insert(['branch_id' => $this->branch->id, 'dining_table_id' => $this->table->id, 'scanned_at' => now()->subDays(200)->toDateTimeString()]);
        $this->insertOrder('EXPOLD01', OrderStatus::Expired->value, null, false, $old);

        $this->artisan('onepay:prune-logs', ['--dry-run' => true])
            ->expectsOutputToContain('[dry-run] Akan menghapus: 1 log webhook')
            ->assertExitCode(0);

        $this->assertDatabaseCount('payment_webhooks', 1);
        $this->assertDatabaseCount('table_scans', 1);
        $this->assertDatabaseCount('orders', 1);
    }

    public function test_prunes_only_expired_technical_logs_and_protects_financial_data(): void
    {
        $oldWebhook = now()->subDays(100)->toDateTimeString();
        $freshWebhook = now()->subDays(10)->toDateTimeString();
        $oldScan = now()->subDays(200)->toDateTimeString();
        $freshScan = now()->subDays(30)->toDateTimeString();
        $oldOrder = now()->subDays(120)->toDateTimeString();

        DB::table('payment_webhooks')->insert([
            ['event' => 'payment.paid', 'signature_valid' => true, 'body' => '{}', 'result' => 'applied', 'received_at' => $oldWebhook],
            ['event' => 'payment.paid', 'signature_valid' => true, 'body' => '{}', 'result' => 'applied', 'received_at' => $freshWebhook],
        ]);
        DB::table('table_scans')->insert([
            ['branch_id' => $this->branch->id, 'dining_table_id' => $this->table->id, 'scanned_at' => $oldScan],
            ['branch_id' => $this->branch->id, 'dining_table_id' => $this->table->id, 'scanned_at' => $freshScan],
        ]);

        // Boleh dihapus: expired, paid_at null, needs_review false, tanpa refund
        $this->insertOrder('EXPOLD01', OrderStatus::Expired->value, null, false, $oldOrder);
        // Harus aman: masih baru, sudah paid, needs_review true
        $this->insertOrder('EXPNEW01', OrderStatus::Expired->value, null, false, $freshWebhook);
        $this->insertOrder('PAIDOLD1', OrderStatus::Completed->value, $oldOrder, false, $oldOrder);
        $this->insertOrder('REVOLD01', OrderStatus::Expired->value, $oldOrder, true, $oldOrder);

        $this->artisan('onepay:prune-logs')->assertExitCode(0);

        $this->assertDatabaseCount('payment_webhooks', 1);
        $this->assertDatabaseCount('table_scans', 1);
        $this->assertDatabaseMissing('orders', ['code' => 'EXPOLD01']);
        $this->assertDatabaseHas('orders', ['code' => 'EXPNEW01']);
        $this->assertDatabaseHas('orders', ['code' => 'PAIDOLD1']);
        $this->assertDatabaseHas('orders', ['code' => 'REVOLD01']);
    }
}
