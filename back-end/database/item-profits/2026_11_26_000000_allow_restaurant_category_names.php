<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    protected $connection = 'item_profits';

    public function up(): void
    {
        $schema = Schema::connection($this->getConnection());
        $schema->table('item_profit_items', function (Blueprint $table): void {
            $table->string('category', 150)->change();
        });
        $schema->table('item_profit_report_lines', function (Blueprint $table): void {
            $table->string('category_snapshot', 150)->nullable()->change();
        });
    }
};
