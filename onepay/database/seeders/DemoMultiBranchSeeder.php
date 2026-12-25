<?php

namespace Database\Seeders;

use App\Enums\Role;
use App\Models\Branch;
use App\Models\Brand;
use App\Models\DiningTable;
use App\Models\User;
use Illuminate\Database\Seeder;
use Illuminate\Support\Str;

/**
 * Data contoh multi-cabang & variasi role untuk pengembangan/demo manual.
 * Aman dijalankan ulang (idempotent) dan tidak mengubah DatabaseSeeder asli.
 *
 * Cara pakai: php artisan db:seed --class=DemoMultiBranchSeeder
 */
class DemoMultiBranchSeeder extends Seeder
{
    public function run(): void
    {
        if (Brand::query()->doesntExist()) {
            $this->call(DatabaseSeeder::class);
        }

        $primary = Branch::query()->orderBy('id')->firstOrFail();
        $dago = $this->seedBranch('Cabang Dago', 'Jl. Ir. H. Juanda No. 88, Bandung', 'D', 6);
        $ubud = $this->seedBranch('Cabang Ubud', 'Jl. Raya Ubud No. 14, Gianyar', 'U', 4);

        $this->seedStaff('Rangga Pratama', 'manager@contoh.test', Role::Manager, [$primary->id, $dago->id]);
        $this->seedStaff('Cut Mutia', 'kasir@contoh.test', Role::Cashier, [$primary->id]);
        $this->seedStaff('I Made Suardana', 'dapur@contoh.test', Role::Kitchen, [$primary->id]);
        $this->seedStaff('Alamsyah Siregar', 'gudang@contoh.test', Role::Warehouse, [$primary->id]);

        $this->command?->newLine();
        $this->command?->info('Ringkasan cabang aktif: ' . Branch::query()->where('is_active', true)->pluck('name')->join(', '));
        $this->command?->line('Contoh QR ' . $dago->name . ': ' . route('menu.show', $dago->tables()->orderBy('id')->first()->token));
        $this->command?->line('Contoh QR ' . $ubud->name . ': ' . route('menu.show', $ubud->tables()->orderBy('id')->first()->token));
    }

    private function seedBranch(string $name, string $address, string $prefix, int $tableCount): Branch
    {
        $branch = Branch::query()->firstOrCreate(
            ['name' => $name],
            ['address' => $address, 'is_active' => true, 'is_open' => true],
        );

        if ($branch->areas()->exists()) {
            return $branch;
        }

        $floor = $branch->defaultArea();
        foreach (range(1, $tableCount) as $n) {
            $column = ($n - 1) % 3;
            $row = intdiv($n - 1, 3);
            DiningTable::create([
                'branch_id' => $branch->id,
                'floor_area_id' => $floor->id,
                'label' => $prefix . $n,
                'seats' => $n % 2 === 0 ? 4 : 2,
                'shape' => $n % 3 === 0 ? 'round' : 'square',
                'pos_x' => 100 + $column * 200,
                'pos_y' => 130 + $row * 160,
                'token' => DiningTable::newToken(),
            ]);
        }

        $floor->elements()->createMany([
            ['type' => 'bar', 'label' => 'Bar', 'pos_x' => 90, 'pos_y' => 30, 'width' => 260, 'height' => 44],
            ['type' => 'cashier', 'label' => 'Kasir', 'pos_x' => 520, 'pos_y' => 30, 'width' => 120, 'height' => 44],
            ['type' => 'door', 'label' => 'Pintu', 'pos_x' => 320, 'pos_y' => 480, 'width' => 100, 'height' => 16],
        ]);

        return $branch;
    }

    /** @param array<int, int> $branchIds */
    private function seedStaff(string $name, string $email, Role $role, array $branchIds): void
    {
        if (User::query()->where('email', $email)->exists()) {
            $this->command?->line("Lewati {$email} (sudah ada).");
            return;
        }

        $password = Str::random(10);
        $user = User::create([
            'name' => $name,
            'email' => $email,
            'password' => $password,
            'role' => $role,
            'is_active' => true,
        ]);
        $user->branches()->sync($branchIds);

        $branchNames = Branch::query()->whereIn('id', $branchIds)->pluck('name')->join(', ');
        $this->command?->info("Akun {$role->value}: {$email} / {$password} (cabang: {$branchNames})");
    }
}
