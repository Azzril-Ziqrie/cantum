<?php

namespace App\Http\Controllers\Staff;

use App\Http\Controllers\Controller;
use App\Models\Brand;
use App\Support\ActiveBranch;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

class DashboardController extends Controller
{
    public function index(Request $request): View|RedirectResponse
    {
        $user = $request->user();
        if (!$user->role->canViewFloor()) {
            return redirect()->route($user->role->landingRoute());
        }
        $branches = ActiveBranch::accessible($request);

        return view('staff.dashboard', [
            'brand' => Brand::current(),
            'branches' => $branches,
            'clientConfig' => [
                'snapshotUrl' => route('staff.api.snapshot'),
                'actionBase' => url('staff/api'),
                'canCancel' => $user->role->canCancelOrders(),
                'canRequestCancel' => $user->role->canRequestCancellation(),
                'canToggle' => $user->role->canToggleAvailability(),
                'canOpenClose' => $user->role->canOpenCloseBranch(),
                'staffBase' => url('staff'),
                'refundsUrl' => $user->role->canCancelOrders() ? route('staff.refunds') : null,
                'branch' => ActiveBranch::resolve($request)?->id,
            ],
        ]);
    }
}
