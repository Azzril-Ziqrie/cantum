<?php

namespace App\Http\Controllers\Staff;

use App\Http\Controllers\Controller;
use App\Support\ActiveBranch;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;

/**
 * Mengganti cabang aktif di session. Memakai validasi tanpa rule `exists` agar ID cabang
 * tidak bisa ditebak (anti-enumeration: cabang tak dikenal dan bukan hak akses sama-sama 403).
 */
class BranchSwitchController extends Controller
{
    public function __invoke(Request $request): JsonResponse|RedirectResponse
    {
        $data = $request->validate([
            'branch_id' => ['required', 'integer', 'min:1'],
        ]);

        $branchId = (int) $data['branch_id'];
        $branch = ActiveBranch::set($request, $branchId);

        if (!$branch) {
            $user = $request->user();
            Log::warning('Percobaan ganti cabang ditolak', [
                'user_id' => $user?->id,
                'role' => $user?->role?->value,
                'requested_branch_id' => $branchId,
                'ip' => $request->ip(),
            ]);

            if ($request->expectsJson()) {
                return response()->json(['error' => 'Tidak punya akses ke cabang ini.'], 403);
            }
            abort(403, 'Tidak punya akses ke cabang ini.');
        }

        if ($request->expectsJson()) {
            return response()->json([
                'branch_id' => $branch->id,
                'name' => $branch->name,
            ]);
        }

        return redirect()
            ->to($this->safeRedirectTarget($request))
            ->with('status', "Berpindah ke {$branch->name}.");
    }

    /**
     * Hanya izinkan redirect internal (same-host), hapus parameter ?branch= lama agar tidak
     * menimpa balik session, dan alihkan dari halaman overview ke dashboard cabang terpilih.
     */
    private function safeRedirectTarget(Request $request): string
    {
        $fallback = route($request->user()->role->landingRoute());
        $referer = (string) $request->headers->get('referer', '');
        if ($referer === '') {
            return $fallback;
        }

        $parsed = parse_url($referer);
        if ($parsed === false) {
            return $fallback;
        }

        if (isset($parsed['host']) && strcasecmp($parsed['host'], $request->getHost()) !== 0) {
            return $fallback;
        }

        $path = $parsed['path'] ?? '';
        if ($path === '' || !str_starts_with($path, '/')) {
            return $fallback;
        }

        $overviewPath = parse_url(route('staff.overview'), PHP_URL_PATH) ?: '/staff/overview';
        if (rtrim($path, '/') === rtrim($overviewPath, '/')) {
            return route('staff.dashboard');
        }

        $query = [];
        if (isset($parsed['query'])) {
            parse_str($parsed['query'], $query);
            unset($query['branch']);
        }

        return $query === [] ? $path : $path . '?' . http_build_query($query);
    }
}
