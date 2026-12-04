<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('company_sms_settings', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->unique()->constrained()->cascadeOnDelete();
            $table->boolean('enabled')->default(false);
            $table->string('provider', 24)->default('kadolab');
            $table->text('api_token')->nullable();
            $table->string('default_language', 2)->default('sw');
            $table->string('message_signature', 120)->nullable();
            $table->timestamps();
        });

        Schema::create('sms_notifications', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->foreignId('branch_id')->nullable()->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('customer_id')->nullable()->constrained()->nullOnDelete();
            $table->string('recipient_phone', 16);
            $table->text('message');
            $table->string('notification_type', 32);
            $table->string('related_model_type', 40)->nullable();
            $table->unsignedBigInteger('related_model_id')->nullable();
            $table->string('status', 16)->default('queued');
            $table->unsignedTinyInteger('attempts')->default(0);
            $table->string('dedupe_key', 64);
            $table->unsignedSmallInteger('provider_http_status')->nullable();
            $table->string('failure_reason', 32)->nullable();
            $table->timestamp('queued_at');
            $table->timestamp('attempted_at')->nullable();
            $table->timestamp('sent_at')->nullable();
            $table->timestamp('failed_at')->nullable();
            $table->timestamps();
            $table->unique(['company_id', 'dedupe_key']);
            $table->index(['company_id', 'created_at']);
            $table->index(['company_id', 'branch_id', 'created_at']);
            $table->index(['company_id', 'related_model_type', 'related_model_id', 'id'], 'sms_related_lookup');
            $table->index(['status', 'queued_at']);
            $table->index(['status', 'attempted_at']);
        });
    }
};
