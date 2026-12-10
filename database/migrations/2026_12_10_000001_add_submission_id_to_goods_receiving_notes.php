<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('goods_receiving_notes', 'submission_id')) {
            Schema::table('goods_receiving_notes', function (Blueprint $table): void {
                $table->uuid('submission_id')->nullable();
            });
        }

        if (! Schema::hasIndex('goods_receiving_notes', 'grn_purchase_submission_unique', 'unique')) {
            Schema::table('goods_receiving_notes', function (Blueprint $table): void {
                $table->unique(['company_id', 'purchase_id', 'submission_id'], 'grn_purchase_submission_unique');
            });
        }
    }
};
