<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('sales_orders', function (Blueprint $table): void {
            $table->string('customer_phone', 30)->nullable();
            $table->text('notes')->nullable();
            $table->string('paper_size', 2)->nullable();
        });
    }
};
