<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (DB::getDriverName() !== 'mysql') {
            return;
        }

        if (! Schema::hasTable('stock_projection_states')) {
            Schema::create('stock_projection_states', function (Blueprint $table): void {
                $table->string('name', 100)->primary();
                $table->boolean('is_ready')->default(false);
                $table->timestamp('verified_at')->nullable();
                $table->timestamps();
            });
        }

        DB::table('stock_projection_states')->updateOrInsert(
            ['name' => 'stock_balances'],
            [
                'is_ready' => false,
                'verified_at' => null,
                'created_at' => now(),
                'updated_at' => now(),
            ]
        );
    }

    public function down(): void
    {
        if (DB::getDriverName() !== 'mysql') {
            return;
        }

        Schema::dropIfExists('stock_projection_states');
    }
};
