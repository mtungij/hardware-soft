<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('goods_receiving_notes', 'submission_payload_hash')) {
            Schema::table('goods_receiving_notes', function (Blueprint $table): void {
                $table->char('submission_payload_hash', 64)->nullable();
            });
        }
    }
};
