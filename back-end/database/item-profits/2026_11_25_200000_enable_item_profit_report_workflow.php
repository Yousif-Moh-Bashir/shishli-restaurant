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
        $schema->create('item_profit_report_locks', function (Blueprint $table): void {
            $table->unsignedBigInteger('branch_id')->primary();
        });
        $schema->table('item_profit_reports', function (Blueprint $table): void {
            $table->unsignedBigInteger('approved_by')->nullable();
            $table->timestamp('approved_at', 6)->nullable();
            $table->json('totals')->nullable();
        });
        $schema->create('item_profit_report_image_exclusions', function (Blueprint $table): void {
            $table->foreignId('report_id')->constrained('item_profit_reports')->restrictOnDelete();
            $table->foreignId('image_id')->constrained('item_profit_report_images')->restrictOnDelete();
            $table->primary(['report_id', 'image_id']);
        });
    }
};
