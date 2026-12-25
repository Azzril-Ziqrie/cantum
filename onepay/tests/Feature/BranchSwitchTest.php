<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Models\Branch;
use App\Models\Brand;
use App\Models\DiningTable;
use App\Models\User;
use App\Support\ActiveBranch;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class BranchSwitchTest extends TestCase
{
    use RefreshDatabase;

    private Branch $kemang;
    private Branch $dago;
    private Branch $ubud;

    protected function setUp(): void
    {
        parent::setUp();
        Brand::create(['id' => 1, 'name' => 'Cantum Kopi', 'tax_percent' => 0, 'service_percent' => 0, 'rounding_to' => 1, 'enabled_methods' => 'qris']);
        $this->kemang = Branch::create(['name' => 'Cabang Kemang']);
        $this->dago = Branch::create(['name' => 'Cabang Dago']);
        $this->ubud = Branch::create(['name' => 'Cabang Ubud']);
    }

    private function owner(): User
    {
        return User::factory()->create(['role' => Role::Owner, 'is_active' => true]);
    }

    private function managerFor(Branch ...$branches): User
    {
        $user = User::factory()->create(['role' => Role::Manager, 'is_active' => true]);
        $user->branches()->sync(collect($branches)->pluck('id')->all());

        return $user;
    }

    public function test_owner_can_switch_branch_via_json_and_session_persists(): void
    {
        $owner = $this->owner();

        $this->actingAs($owner)
            ->postJson(route('staff.branch.switch'), ['branch_id' => $this->dago->id])
            ->assertOk()
            ->assertJson(['branch_id' => $this->dago->id, 'name' => 'Cabang Dago'])
            ->assertSessionHas(ActiveBranch::SESSION_KEY, $this->dago->id);
    }

    public function test_selected_branch_persists_across_operational_pages(): void
    {
        $owner = $this->owner();

        $this->actingAs($owner)
            ->postJson(route('staff.branch.switch'), ['branch_id' => $this->ubud->id])
            ->assertOk()
            ->assertSessionHas(ActiveBranch::SESSION_KEY, $this->ubud->id);

        $session = [ActiveBranch::SESSION_KEY => $this->ubud->id];

        $this->actingAs($owner)->withSession($session)->get(route('staff.dashboard'))
            ->assertOk()
            ->assertViewHas('clientConfig', fn (array $cfg) => $cfg['branch'] === $this->ubud->id);

        $this->actingAs($owner)->withSession($session)->get(route('staff.kitchen'))
            ->assertOk()
            ->assertViewHas('clientConfig', fn (array $cfg) => $cfg['branch'] === $this->ubud->id);

        $this->actingAs($owner)->withSession($session)->get(route('staff.refunds'))
            ->assertOk()
            ->assertViewHas('clientConfig', fn (array $cfg) => $cfg['branch'] === $this->ubud->id);

        $this->actingAs($owner)->withSession($session)->get(route('admin.tables'))
            ->assertOk()
            ->assertViewHas('config', fn (array $cfg) => $cfg['branch'] === $this->ubud->id);

        $this->actingAs($owner)->withSession($session)->get(route('admin.menu'))
            ->assertOk()
            ->assertViewHas('branch', fn (?Branch $branch) => $branch?->id === $this->ubud->id);
    }

    public function test_staff_layout_receives_active_branch_view_contract(): void
    {
        $captured = [];
        \Illuminate\Support\Facades\View::composer('layouts.staff', function ($view) use (&$captured): void {
            $captured = $view->getData();
        });

        $owner = $this->owner();
        $singleBranchManager = $this->managerFor($this->kemang);

        $this->actingAs($owner)->get(route('staff.dashboard'))->assertOk();
        $this->assertArrayHasKey('activeBranch', $captured);
        $this->assertCount(3, $captured['accessibleBranches']);
        $this->assertTrue($captured['canSwitchBranch']);

        $captured = [];
        $this->actingAs($singleBranchManager)->get(route('staff.dashboard'))->assertOk();
        $this->assertSame($this->kemang->id, $captured['activeBranch']?->id);
        $this->assertFalse($captured['canSwitchBranch']);
    }

    public function test_redirect_after_switch_strips_old_branch_query_param(): void
    {
        $owner = $this->owner();
        $referer = route('staff.dashboard', ['branch' => $this->kemang->id, 'tab' => 'floor']);

        $response = $this->actingAs($owner)
            ->from($referer)
            ->post(route('staff.branch.switch'), ['branch_id' => $this->dago->id]);

        $response->assertRedirect();
        $location = (string) $response->headers->get('Location');
        $this->assertStringNotContainsString('branch=', $location);
        $this->assertStringContainsString('tab=floor', $location);

        $this->actingAs($owner)->get($location)
            ->assertOk()
            ->assertViewHas('clientConfig', fn (array $cfg) => $cfg['branch'] === $this->dago->id);
    }

    public function test_switch_from_overview_redirects_to_dashboard(): void
    {
        $owner = $this->owner();

        $this->actingAs($owner)
            ->from(route('staff.overview'))
            ->post(route('staff.branch.switch'), ['branch_id' => $this->dago->id])
            ->assertRedirect(route('staff.dashboard'))
            ->assertSessionHas(ActiveBranch::SESSION_KEY, $this->dago->id);
    }

    public function test_query_param_overrides_and_updates_session(): void
    {
        $owner = $this->owner();

        $this->actingAs($owner)
            ->withSession([ActiveBranch::SESSION_KEY => $this->dago->id])
            ->get(route('staff.dashboard', ['branch' => $this->kemang->id]))
            ->assertOk()
            ->assertViewHas('clientConfig', fn (array $cfg) => $cfg['branch'] === $this->kemang->id)
            ->assertSessionHas(ActiveBranch::SESSION_KEY, $this->kemang->id);
    }

    public function test_unauthorized_or_nonexistent_branch_both_return_403(): void
    {
        $manager = $this->managerFor($this->kemang);

        $this->actingAs($manager)
            ->withSession([ActiveBranch::SESSION_KEY => $this->kemang->id])
            ->postJson(route('staff.branch.switch'), ['branch_id' => $this->dago->id])
            ->assertStatus(403)
            ->assertSessionHas(ActiveBranch::SESSION_KEY, $this->kemang->id);

        $this->actingAs($manager)
            ->postJson(route('staff.branch.switch'), ['branch_id' => 999999])
            ->assertStatus(403);
    }

    public function test_invalid_query_param_is_ignored_safely(): void
    {
        $manager = $this->managerFor($this->kemang);

        $this->actingAs($manager)
            ->get(route('staff.dashboard', ['branch' => $this->dago->id]))
            ->assertOk()
            ->assertViewHas('clientConfig', fn (array $cfg) => $cfg['branch'] === $this->kemang->id)
            ->assertSessionHas(ActiveBranch::SESSION_KEY, $this->kemang->id);

        $this->actingAs($manager)
            ->get(route('staff.dashboard', ['branch' => 'bukan-angka']))
            ->assertOk()
            ->assertViewHas('clientConfig', fn (array $cfg) => $cfg['branch'] === $this->kemang->id);
    }

    public function test_stale_session_falls_back_to_first_accessible_active_branch(): void
    {
        $owner = $this->owner();
        $inactive = Branch::create(['name' => 'Cabang Lama', 'is_active' => false]);

        $this->actingAs($owner)
            ->withSession([ActiveBranch::SESSION_KEY => $inactive->id])
            ->get(route('staff.dashboard'))
            ->assertOk()
            ->assertViewHas('clientConfig', fn (array $cfg) => $cfg['branch'] === $this->dago->id) // urut alfabet: Dago
            ->assertSessionHas(ActiveBranch::SESSION_KEY, $this->dago->id);
    }

    public function test_external_referer_is_blocked_against_open_redirect(): void
    {
        $owner = $this->owner();

        $this->actingAs($owner)
            ->withHeader('Referer', 'https://evil.example/phish')
            ->post(route('staff.branch.switch'), ['branch_id' => $this->dago->id])
            ->assertRedirect(route('staff.dashboard'));
    }

    public function test_switch_endpoint_is_rate_limited(): void
    {
        $owner = $this->owner();

        for ($i = 0; $i < 30; $i++) {
            $this->actingAs($owner)
                ->postJson(route('staff.branch.switch'), ['branch_id' => $this->dago->id])
                ->assertOk();
        }

        $this->actingAs($owner)
            ->postJson(route('staff.branch.switch'), ['branch_id' => $this->dago->id])
            ->assertStatus(429);
    }

    public function test_snapshot_api_stays_isolated_per_explicit_branch(): void
    {
        $owner = $this->owner();
        $areaKemang = \App\Models\FloorArea::create(['branch_id' => $this->kemang->id, 'name' => 'Utama']);
        $areaDago = \App\Models\FloorArea::create(['branch_id' => $this->dago->id, 'name' => 'Utama']);
        DiningTable::create(['branch_id' => $this->kemang->id, 'floor_area_id' => $areaKemang->id, 'label' => 'K1', 'token' => DiningTable::newToken()]);
        DiningTable::create(['branch_id' => $this->dago->id, 'floor_area_id' => $areaDago->id, 'label' => 'D1', 'token' => DiningTable::newToken()]);

        $this->actingAs($owner)
            ->withSession([ActiveBranch::SESSION_KEY => $this->dago->id])
            ->getJson(route('staff.api.snapshot', ['branch' => $this->kemang->id]))
            ->assertOk()
            ->assertJsonPath('floor.0.tables.0.label', 'K1');
    }
}
