<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    protected $connection = 'item_profits';

    public function up(): void
    {
        Schema::connection($this->getConnection())->table('item_profit_reports', function (Blueprint $table): void {
            $table->char('content_hash', 64)->nullable();
            $table->index(['branch_id', 'status', 'content_hash'], 'item_profit_report_content_index');
        });
    }
};
