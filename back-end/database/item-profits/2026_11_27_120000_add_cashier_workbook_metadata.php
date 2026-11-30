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
        $schema->table('item_profit_reports', function (Blueprint $table): void {
            $table->string('cashier_printed_at', 120)->nullable();
            $table->char('import_file_hash', 64)->nullable();
            $table->char('import_payload_hash', 64)->nullable();
            $table->unique(['branch_id', 'import_file_hash'], 'item_profit_import_file_unique');
            $table->unique(['branch_id', 'import_payload_hash'], 'item_profit_import_payload_unique');
        });
        $schema->table('item_profit_report_lines', function (Blueprint $table): void {
            $table->string('extracted_unit', 80)->nullable();
        });
    }
};
