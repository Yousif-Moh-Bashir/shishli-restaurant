<?php

namespace Tests\Feature;

use App\Services\Finance\ItemProfitAnalytics;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class ItemProfitAnalyticsTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        config(['database.connections.item_profits' => [
            'driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '', 'foreign_key_constraints' => false,
        ]]);
        DB::purge('item_profits');

        $schema = Schema::connection('item_profits');
        $schema->create('item_profit_reports', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('branch_id');
            $table->string('status');
            $table->date('sales_from');
            $table->date('sales_to');
        });
        $schema->create('item_profit_items', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('branch_id');
            $table->string('uuid');
            $table->string('name');
            $table->string('category')->nullable();
        });
        $schema->create('item_profit_report_lines', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('report_id');
            $table->unsignedBigInteger('item_id')->nullable();
            $table->boolean('excluded');
            $table->decimal('quantity', 14, 4);
            $table->decimal('sale_price_snapshot', 14, 2);
            $table->decimal('production_cost_snapshot', 14, 2);
            $table->string('category_snapshot')->nullable();
        });
    }

    public function test_category_profit_falls_back_to_catalog_without_overriding_snapshots_or_dropping_lines(): void
    {
        $db = DB::connection('item_profits');
        $db->table('item_profit_reports')->insert([
            'id' => 1, 'branch_id' => 7, 'status' => 'approved', 'sales_from' => '2026-01-01', 'sales_to' => '2026-01-01',
        ]);
        $db->table('item_profit_items')->insert([
            ['id' => 11, 'branch_id' => 7, 'uuid' => 'item-1', 'name' => 'صنف مصنف', 'category' => 'مشويات'],
            ['id' => 12, 'branch_id' => 8, 'uuid' => 'item-2', 'name' => 'صنف فرع آخر', 'category' => 'تصنيف فرع آخر'],
        ]);
        $db->table('item_profit_report_lines')->insert([
            ['report_id' => 1, 'item_id' => 11, 'excluded' => false, 'quantity' => '1.0000', 'sale_price_snapshot' => '300.00', 'production_cost_snapshot' => '47.90', 'category_snapshot' => null],
            ['report_id' => 1, 'item_id' => 11, 'excluded' => false, 'quantity' => '1.0000', 'sale_price_snapshot' => '20.00', 'production_cost_snapshot' => '5.00', 'category_snapshot' => 'تصنيف محفوظ'],
            ['report_id' => 1, 'item_id' => 11, 'excluded' => false, 'quantity' => '2.0000', 'sale_price_snapshot' => '10.00', 'production_cost_snapshot' => '6.00', 'category_snapshot' => '   '],
            ['report_id' => 1, 'item_id' => 12, 'excluded' => false, 'quantity' => '2.0000', 'sale_price_snapshot' => '10.00', 'production_cost_snapshot' => '6.00', 'category_snapshot' => '   '],
        ]);

        $categories = collect(app(ItemProfitAnalytics::class)->categories(7, ['from' => null, 'to' => null]))
            ->keyBy(fn (array $category): string => $category['category'] ?? 'uncategorized');

        $this->assertSame('260.100000', $categories['مشويات']['profit']);
        $this->assertSame('تصنيف محفوظ', $categories['تصنيف محفوظ']['category']);
        $this->assertSame('15.000000', $categories['تصنيف محفوظ']['profit']);
        $this->assertNull($categories['uncategorized']['category']);
        $this->assertSame('8.000000', $categories['uncategorized']['profit']);
        $profit = array_reduce($categories->all(), fn (string $total, array $category): string => bcadd($total, $category['profit'], 6), '0.000000');
        $this->assertSame('283.100000', $profit);
    }
}
