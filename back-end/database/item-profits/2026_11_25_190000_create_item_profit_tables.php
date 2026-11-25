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
        $schema->create('item_profit_items', function (Blueprint $table): void {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->unsignedBigInteger('branch_id');
            $table->string('name', 160);
            $table->string('category', 120);
            $table->boolean('is_active')->default(true);
            $table->unsignedInteger('version')->default(1);
            $table->timestamps(6);
            $table->index(['branch_id', 'is_active', 'name']);
        });
        $schema->create('item_profit_item_aliases', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('item_id')->constrained('item_profit_items')->restrictOnDelete();
            $table->unsignedBigInteger('branch_id');
            $table->string('name', 160);
            $table->char('match_key', 64);
            $table->boolean('is_primary');
            $table->boolean('is_active')->default(true);
            $table->unique(['branch_id', 'match_key']);
        });
        foreach (['item_profit_sale_prices', 'item_profit_production_costs'] as $name) {
            $schema->create($name, function (Blueprint $table): void {
                $table->id();
                $table->foreignId('item_id')->constrained('item_profit_items')->restrictOnDelete();
                $table->decimal('amount', 14, 2);
                $table->dateTime('effective_from', 6);
                $table->dateTime('effective_until', 6)->nullable();
                $table->unsignedBigInteger('changed_by');
                $table->string('reason', 500)->nullable();
                $table->unique(['item_id', 'effective_from']);
            });
        }
        $schema->create('item_profit_reports', function (Blueprint $table): void {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->unsignedBigInteger('branch_id');
            $table->string('source', 80);
            $table->string('external_reference', 160)->nullable();
            $table->date('sales_from');
            $table->date('sales_to');
            $table->string('status', 20)->default('draft');
            $table->foreignId('replaces_id')->nullable()->constrained('item_profit_reports')->restrictOnDelete();
            $table->unsignedBigInteger('created_by');
            $table->uuid('creation_key');
            $table->char('creation_hash', 64);
            $table->unsignedInteger('version')->default(1);
            $table->timestamps(6);
            $table->unique(['created_by', 'creation_key']);
            $table->index(['branch_id', 'status', 'sales_from', 'sales_to']);
        });
        $schema->create('item_profit_report_images', function (Blueprint $table): void {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('report_id')->constrained('item_profit_reports')->restrictOnDelete();
            $table->unsignedBigInteger('branch_id');
            $table->string('storage_path');
            $table->char('sha256', 64);
            $table->unsignedInteger('page');
            $table->unsignedInteger('width');
            $table->unsignedInteger('height');
            $table->unsignedInteger('size_bytes');
            $table->string('extraction_status', 20)->default('pending');
            $table->timestamps(6);
            $table->unique(['branch_id', 'sha256']);
            $table->unique(['report_id', 'page']);
        });
        $schema->create('item_profit_report_lines', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('report_id')->constrained('item_profit_reports')->restrictOnDelete();
            $table->foreignId('image_id')->nullable()->constrained('item_profit_report_images')->restrictOnDelete();
            $table->foreignId('item_id')->nullable()->constrained('item_profit_items')->restrictOnDelete();
            $table->unsignedInteger('position');
            $table->string('extracted_name', 240)->nullable();
            $table->decimal('extracted_quantity', 14, 4)->nullable();
            $table->decimal('quantity', 14, 4)->nullable();
            $table->decimal('confidence', 5, 2)->nullable();
            $table->boolean('excluded')->default(false);
            $table->string('item_name_snapshot', 160)->nullable();
            $table->string('category_snapshot', 120)->nullable();
            $table->decimal('sale_price_snapshot', 14, 2)->nullable();
            $table->decimal('production_cost_snapshot', 14, 2)->nullable();
            $table->timestamps(6);
            $table->unique(['report_id', 'position']);
        });
        $schema->create('item_profit_approval_events', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('report_id')->constrained('item_profit_reports')->restrictOnDelete();
            $table->unsignedBigInteger('actor_id');
            $table->string('action', 40);
            $table->unsignedInteger('report_version');
            $table->string('reason', 2000)->nullable();
            $table->json('old_values')->nullable();
            $table->json('new_values')->nullable();
            $table->timestamp('created_at', 6)->useCurrent();
            $table->unique(['report_id', 'report_version', 'action'], 'item_profit_approval_version_action_unique');
        });
    }
};
