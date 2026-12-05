<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('sales_orders', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('company_id')->constrained()->restrictOnDelete();
            $table->foreignId('branch_id')->constrained()->restrictOnDelete();
            $table->foreignId('stock_location_id')->constrained()->restrictOnDelete();
            $table->foreignId('customer_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('cancelled_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('reference', 32);
            $table->uuid('submission_key');
            $table->string('status', 24)->default('awaiting_payment');
            $table->string('customer_name')->nullable();
            $table->string('salesperson');
            $table->string('currency', 8);
            foreach (['subtotal', 'discount_amount', 'tax_amount', 'total_amount'] as $column) {
                $table->decimal($column, 15, 2);
            }
            $table->json('pricing');
            $table->timestamp('cancelled_at')->nullable();
            $table->text('cancellation_reason')->nullable();
            $table->timestamps();
            $table->unique(['company_id', 'reference']);
            $table->unique(['company_id', 'created_by', 'submission_key'], 'sales_orders_submission_uq');
            $table->index(['company_id', 'status', 'created_at'], 'sales_orders_status_date_ix');
            $table->index(['company_id', 'branch_id', 'created_at'], 'sales_orders_branch_date_ix');
        });
        Schema::create('sales_order_items', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('sales_order_id')->constrained()->cascadeOnDelete();
            $table->foreignId('stock_location_id')->constrained()->restrictOnDelete();
            $table->json('snapshot');
        });
        Schema::table('sales', function (Blueprint $table): void {
            $table->foreignId('source_order_id')->nullable()->unique()->constrained('sales_orders')->restrictOnDelete();
        });
    }
};
