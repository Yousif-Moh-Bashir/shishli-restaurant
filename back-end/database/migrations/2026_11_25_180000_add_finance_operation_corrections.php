<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        foreach (['finance_revenue_days', 'finance_expenses', 'finance_purchases'] as $table) {
            $columns = Schema::getColumnListing($table);
            $hasKey = Schema::hasIndex($table, ['created_by', 'creation_key'], 'unique');
            Schema::table($table, function (Blueprint $table) use ($columns, $hasKey): void {
                if (! in_array('cancelled_at', $columns, true)) {
                    $table->timestamp('cancelled_at')->nullable();
                }
                if (! in_array('creation_key', $columns, true)) {
                    $table->uuid('creation_key')->nullable();
                }
                if (! in_array('creation_hash', $columns, true)) {
                    $table->char('creation_hash', 64)->nullable();
                }
                if (! $hasKey) {
                    $table->unique(['created_by', 'creation_key']);
                }
            });
        }
    }
};
