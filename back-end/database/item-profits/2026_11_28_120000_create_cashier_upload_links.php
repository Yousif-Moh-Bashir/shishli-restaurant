<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    protected $connection = 'item_profits';

    public function up(): void
    {
        Schema::connection($this->getConnection())->create('item_profit_upload_links', function (Blueprint $table): void {
            $table->unsignedBigInteger('branch_id')->primary();
            $table->char('key_hash', 64)->nullable()->unique();
            $table->unsignedBigInteger('changed_by');
            $table->timestamps();
        });
    }
};
