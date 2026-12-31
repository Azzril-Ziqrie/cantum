<?php

namespace App\Services;

use App\Enums\OrderStatus;
use App\Enums\PrepStatus;
use App\Models\Branch;
use App\Models\Order;
use App\Models\User;
use App\Services\Reports\ReportService;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/** Ringkasan satu layar untuk semua cabang aktif. Hanya owner. Query di-batch agar tetap O(1) berapa pun jumlah cabangnya. */
class BranchOverviewService
{
    public function __construct(private readonly ReportService $reports)
    {
    }

    /** @return list<array<string, mixed>> */
    public function overview(User $user): array
    {
        if (!$user->role->canViewOverview()) {
            throw new OrderRejected('Tidak punya akses.');
        }

        $branches = $user->accessibleBranches();
        if ($branches->isEmpty()) {
            return [];
        }

        $branchIds = $branches->pluck('id')->map(fn ($id) => (int) $id)->all();

        $activeByBranch = Order::query()
            ->with('items')
            ->whereIn('branch_id', $branchIds)
            ->whereIn('status', OrderStatus::active())
            ->get()
            ->groupBy('branch_id');

        $reviewByBranch = DB::table('orders')
            ->whereIn('branch_id', $branchIds)
            ->where('needs_review', true)
            ->selectRaw('branch_id, COUNT(*) AS total')
            ->groupBy('branch_id')
            ->pluck('total', 'branch_id');

        $tablesByBranch = DB::table('dining_tables')
            ->whereIn('branch_id', $branchIds)
            ->where('is_active', true)
            ->selectRaw('branch_id, COUNT(*) AS total')
            ->groupBy('branch_id')
            ->pluck('total', 'branch_id');

        $revenueByBranch = $this->revenueTodayByBranch($user);

        return $branches->map(function (Branch $branch) use ($activeByBranch, $reviewByBranch, $tablesByBranch, $revenueByBranch): array {
            $active = $activeByBranch->get($branch->id, collect());

            return [
                'id' => $branch->id,
                'name' => $branch->name,
                'is_open' => $branch->is_open,
                'counts' => $this->countByStage($active),
                'active_total' => $active->count(),
                'review' => (int) ($reviewByBranch[$branch->id] ?? 0),
                'revenue_today' => (int) ($revenueByBranch[$branch->id] ?? 0),
                'tables_total' => (int) ($tablesByBranch[$branch->id] ?? 0),
                'tables_occupied' => $active->pluck('dining_table_id')->filter()->unique()->count(),
            ];
        })->values()->all();
    }

    /**
     * Tahap pesanan aktif: baru dibayar, diproses (ada item belum siap), siap disajikan (semua item siap), disajikan.
     *
     * @param Collection<int, Order> $orders
     */
    private function countByStage(Collection $orders): array
    {
        $counts = ['new' => 0, 'preparing' => 0, 'ready' => 0, 'served' => 0];
        foreach ($orders as $order) {
            $counts[$this->stage($order)]++;
        }
        return $counts;
    }

    private function stage(Order $order): string
    {
        return match ($order->status) {
            OrderStatus::Paid => 'new',
            OrderStatus::Served => 'served',
            default => $this->allItemsReady($order) ? 'ready' : 'preparing',
        };
    }

    private function allItemsReady(Order $order): bool
    {
        return $order->items->isNotEmpty() && $order->items->every(fn ($item) => $item->prep_status === PrepStatus::Ready);
    }

    /**
     * Omzet bersih hari ini untuk semua cabang dalam satu batch query melalui ReportService.
     *
     * @return array<int, int>
     */
    private function revenueTodayByBranch(User $user): array
    {
        $today = now()->toDateString();
        $filter = $this->reports->filterFor($user, 'all', $today, $today);

        return $this->reports->netRevenueByBranch($filter);
    }
}
