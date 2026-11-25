<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Spatie\Permission\Models\Permission;

class ItemProfitPermissionsSeeder extends Seeder
{
    public function run(): void
    {
        foreach (['view', 'catalog.manage', 'reports.upload', 'reports.review', 'reports.approve', 'reports.correct', 'reports.export'] as $permission) {
            Permission::findOrCreate('finance.item_profits.'.$permission, 'web');
        }
    }
}
