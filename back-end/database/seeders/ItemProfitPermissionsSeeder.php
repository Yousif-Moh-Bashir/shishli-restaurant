<?php

namespace Database\Seeders;

use App\Services\Finance\FinancePermissions;
use Illuminate\Database\Seeder;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;

class ItemProfitPermissionsSeeder extends Seeder
{
    public function run(): void
    {
        foreach (['view', 'catalog.manage', 'reports.upload', 'reports.import', 'reports.review', 'reports.approve', 'reports.correct', 'reports.export'] as $permission) {
            Permission::findOrCreate('finance.item_profits.'.$permission, 'web');
        }
        $name = FinancePermissions::CASHIER_IMPORT_ROLE;
        Permission::findOrCreate('finance.access', 'web');
        Role::findOrCreate($name, 'web')->syncPermissions(FinancePermissions::roles()[$name]);
    }
}
