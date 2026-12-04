<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Spatie\Permission\PermissionRegistrar;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('quotations', function (Blueprint $table): void {
            $table->unsignedBigInteger('customer_id')->nullable()->change();
            $table->date('valid_until')->nullable()->change();
            $table->string('customer_name_snapshot')->nullable();
            $table->string('recipient_phone', 16)->nullable();
            $table->string('currency_snapshot', 8)->nullable();
            $table->json('pos_pricing')->nullable();
            $table->uuid('delivery_key')->nullable();
            $table->unsignedBigInteger('whatsapp_text_id')->nullable();
            $table->unsignedBigInteger('whatsapp_pdf_id')->nullable();
            $table->index(['company_id', 'quotation_date'], 'quotes_company_date_ix');
        });

        Schema::table('quotation_items', function (Blueprint $table): void {
            $table->foreignId('stock_location_id')->nullable()->constrained()->restrictOnDelete();
            $table->json('pos_pricing')->nullable();
        });

        Schema::table('sales', function (Blueprint $table): void {
            $table->foreignId('source_quotation_id')->nullable()->unique()->constrained('quotations')->restrictOnDelete();
        });

        $viewPermission = DB::table('permissions')->where('guard_name', 'web')->where('name', 'quotations.view')->value('id');
        DB::table('permissions')->insertOrIgnore([
            'guard_name' => 'web', 'name' => 'quotations.print', 'created_at' => now(), 'updated_at' => now(),
        ]);
        $printPermission = DB::table('permissions')->where('guard_name', 'web')->where('name', 'quotations.print')->value('id');
        if ($viewPermission) {
            DB::table('role_has_permissions')->insertOrIgnoreUsing(['permission_id', 'role_id'],
                DB::table('role_has_permissions')->selectRaw('? as permission_id, role_id', [$printPermission])->where('permission_id', $viewPermission));
            DB::table('model_has_permissions')->insertOrIgnoreUsing(['permission_id', 'model_type', 'model_id'],
                DB::table('model_has_permissions')->selectRaw('? as permission_id, model_type, model_id', [$printPermission])->where('permission_id', $viewPermission));
        }
        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }
};
