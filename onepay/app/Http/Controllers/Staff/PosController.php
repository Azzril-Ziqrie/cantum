<?php

namespace App\Http\Controllers\Staff;

use App\Http\Controllers\Controller;
use App\Models\Branch;
use App\Models\Order;
use App\Services\OrderRejected;
use App\Services\PosConflictException;
use App\Services\PosService;
use App\Support\ActiveBranch;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Endpoint REST API POS Kasir. Memakai kontrak JSON yang sama untuk UI Blade maupun Rust client. */
class PosController extends Controller
{
    public function __construct(private readonly PosService $pos)
    {
    }

    public function bootstrap(Request $request): JsonResponse
    {
        $branch = $this->resolveTargetBranch($request, $request->query('branch'));
        if ($branch === null) {
            return response()->json(['error' => 'Cabang tidak ditemukan atau tidak punya akses.'], 403);
        }

        return $this->guarded(fn () => response()->json($this->pos->bootstrap($request->user(), $branch)));
    }

    public function quote(Request $request): JsonResponse
    {
        $branch = $this->resolveTargetBranch($request, $request->input('branch_id'));
        if ($branch === null) {
            return response()->json(['error' => 'Cabang tidak ditemukan atau tidak punya akses.'], 403);
        }

        return $this->guarded(fn () => response()->json(
            $this->pos->quote(
                $request->user(),
                $branch,
                (array) $request->input('cart', []),
                is_scalar($request->input('promo_code')) ? (string) $request->input('promo_code') : null,
            )
        ));
    }

    public function store(Request $request): JsonResponse
    {
        $branch = $this->resolveTargetBranch($request, $request->input('branch_id'));
        if ($branch === null) {
            return response()->json(['error' => 'Cabang tidak ditemukan atau tidak punya akses.'], 403);
        }

        $key = $request->header('Idempotency-Key');
        if ($key === null && is_scalar($request->input('idempotency_key'))) {
            $key = (string) $request->input('idempotency_key');
        }

        return $this->guarded(function () use ($request, $branch, $key): JsonResponse {
            $result = $this->pos->createOrder(
                $request->user(),
                $branch,
                $request->all(),
                $key,
                (string) $request->ip(),
            );

            return response()->json(
                $this->pos->presentOrderResponse($result['order'], $result['replay']),
                $result['replay'] ? 200 : 201,
            );
        });
    }

    public function receipt(Request $request, Order $order): JsonResponse
    {
        return $this->guarded(fn () => response()->json($this->pos->receipt($request->user(), $order)));
    }

    private function resolveTargetBranch(Request $request, mixed $rawBranchId): ?Branch
    {
        if ($rawBranchId === null || $rawBranchId === '') {
            return ActiveBranch::resolve($request);
        }

        $id = is_scalar($rawBranchId) && ctype_digit((string) $rawBranchId) ? (int) $rawBranchId : 0;
        if ($id <= 0) {
            return null;
        }

        return Branch::query()->whereKey($id)->where('is_active', true)->first();
    }

    private function guarded(callable $action): JsonResponse
    {
        try {
            return $action();
        } catch (AuthorizationException $denied) {
            return response()->json(['error' => $denied->getMessage() ?: 'Tidak punya akses.'], 403);
        } catch (PosConflictException $conflict) {
            return response()->json(['error' => $conflict->getMessage()], 409);
        } catch (OrderRejected $rejected) {
            return response()->json(['error' => $rejected->getMessage()], 422);
        }
    }
}
