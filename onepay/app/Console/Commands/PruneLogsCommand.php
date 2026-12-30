<?php

namespace App\Console\Commands;

use App\Enums\OrderStatus;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Membersihkan log teknis yang menumpuk tanpa menyentuh data laporan keuangan.
 * Orders terbayar, refunds, dan audit_logs tidak pernah dihapus.
 */
class PruneLogsCommand extends Command
{
    protected $signature = 'onepay:prune-logs {--dry-run : Hanya tampilkan jumlah baris tanpa menghapus}';

    protected $description = 'Hapus log webhook mentah, scan QR lama, dan pesanan expired yang tidak dibayar';

    public function handle(): int
    {
        $dryRun = (bool) $this->option('dry-run');
        $webhookDays = max(7, (int) config('onepay.retention.webhooks_days', 90));
        $scanDays = max(30, (int) config('onepay.retention.scans_days', 180));
        $expiredDays = max(30, (int) config('onepay.retention.expired_orders_days', 90));

        $webhookCutoff = now()->subDays($webhookDays);
        $scanCutoff = now()->subDays($scanDays);
        $expiredCutoff = now()->subDays($expiredDays);

        $webhooksQuery = DB::table('payment_webhooks')->where('received_at', '<', $webhookCutoff);
        $scansQuery = DB::table('table_scans')->where('scanned_at', '<', $scanCutoff);
        $expiredQuery = DB::table('orders')
            ->where('status', OrderStatus::Expired->value)
            ->whereNull('paid_at')
            ->where('needs_review', false)
            ->where('created_at', '<', $expiredCutoff)
            ->whereNotExists(function ($query): void {
                $query->select(DB::raw(1))
                    ->from('refunds')
                    ->whereColumn('refunds.order_id', 'orders.id');
            });

        $webhooks = $dryRun ? $webhooksQuery->count() : $webhooksQuery->delete();
        $scans = $dryRun ? $scansQuery->count() : $scansQuery->delete();
        $expired = $dryRun ? $expiredQuery->count() : $expiredQuery->delete();

        $prefix = $dryRun ? '[dry-run] Akan menghapus' : 'Dihapus';
        $this->info("{$prefix}: {$webhooks} log webhook (>{$webhookDays}h), {$scans} scan QR (>{$scanDays}h), {$expired} pesanan expired (>{$expiredDays}h).");

        return self::SUCCESS;
    }
}
