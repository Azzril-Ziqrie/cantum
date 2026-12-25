<?php

namespace App\Support;

use App\Models\Branch;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\Request;

/**
 * Satu sumber kebenaran untuk menentukan cabang aktif pada halaman operasional staf/admin.
 * Model hybrid: query ?branch=ID menang atas session, lalu hasil di-cache per request agar DB hanya ditanya sekali.
 */
final class ActiveBranch
{
    public const SESSION_KEY = 'active_branch_id';

    private const ATTR_BRANCHES = '_onepay_accessible_branches';
    private const ATTR_ACTIVE = '_onepay_active_branch';

    /** @return Collection<int, Branch> */
    public static function accessible(Request $request): Collection
    {
        $user = $request->user();
        if (!$user) {
            return new Collection();
        }

        if ($request->attributes->has(self::ATTR_BRANCHES)) {
            return $request->attributes->get(self::ATTR_BRANCHES);
        }

        $branches = $user->accessibleBranches();
        $request->attributes->set(self::ATTR_BRANCHES, $branches);

        return $branches;
    }

    public static function resolve(Request $request): ?Branch
    {
        if ($request->attributes->has(self::ATTR_ACTIVE)) {
            return $request->attributes->get(self::ATTR_ACTIVE);
        }

        $branches = self::accessible($request);
        if ($branches->isEmpty()) {
            $request->attributes->set(self::ATTR_ACTIVE, null);
            return null;
        }

        $branch = self::fromQuery($request, $branches)
            ?? self::fromSession($request, $branches)
            ?? self::store($request, $branches->first());

        $request->attributes->set(self::ATTR_ACTIVE, $branch);

        return $branch;
    }

    /**
     * Mengganti cabang aktif secara eksplisit. Mengembalikan null bila cabang tidak ada, nonaktif,
     * atau bukan hak akses user (pemanggil wajib membalas 403 agar tidak bisa di-enumerasi).
     */
    public static function set(Request $request, int $branchId): ?Branch
    {
        $branch = self::accessible($request)->firstWhere('id', $branchId);
        if (!$branch) {
            return null;
        }

        return self::store($request, $branch);
    }

    public static function clear(Request $request): void
    {
        $request->session()->forget(self::SESSION_KEY);
        $request->attributes->remove(self::ATTR_ACTIVE);
    }

    /** @param Collection<int, Branch> $branches */
    private static function fromQuery(Request $request, Collection $branches): ?Branch
    {
        $raw = $request->query('branch');
        if (!is_scalar($raw) || !ctype_digit((string) $raw)) {
            return null;
        }

        $branch = $branches->firstWhere('id', (int) $raw);
        if (!$branch) {
            return null;
        }

        return self::store($request, $branch);
    }

    /** @param Collection<int, Branch> $branches */
    private static function fromSession(Request $request, Collection $branches): ?Branch
    {
        if (!$request->hasSession()) {
            return null;
        }

        $id = (int) $request->session()->get(self::SESSION_KEY, 0);
        if ($id <= 0) {
            return null;
        }

        return $branches->firstWhere('id', $id);
    }

    private static function store(Request $request, Branch $branch): Branch
    {
        if ($request->hasSession()) {
            $request->session()->put(self::SESSION_KEY, $branch->id);
        }
        $request->attributes->set(self::ATTR_ACTIVE, $branch);

        return $branch;
    }
}
