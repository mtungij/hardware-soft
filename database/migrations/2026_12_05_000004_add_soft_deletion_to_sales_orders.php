<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('sales_orders', function (Blueprint $table): void {
            // Keep the audit ID even when the staff account is removed.
            $table->unsignedBigInteger('deleted_by')->nullable();
            $table->softDeletes();
        });
    }
};
