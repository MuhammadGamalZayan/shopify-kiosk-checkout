<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * One row per "Place order" press on a kiosk. The same idempotency key from the same
 * kiosk always maps to the same row, so a resent request never creates a second order
 * or a second charge. Money is stored in piastres (485.00 EGP = 48500).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('kiosk_checkouts', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('kiosk_id')->constrained()->restrictOnDelete();
            $table->uuid('idempotency_key');
            $table->string('payment_method', 16);
            $table->string('status', 32)->index();

            $table->string('customer_name', 60);
            $table->string('customer_phone', 11);
            $table->json('lines');
            $table->unsignedBigInteger('total');
            $table->char('currency', 3);

            $table->string('error_code', 64)->nullable();
            $table->string('error_message')->nullable();

            // Card machine (Paymob POS)
            $table->string('paymob_order_id')->nullable()->index();
            $table->string('paymob_transaction_id')->nullable();
            $table->timestamp('payment_expires_at')->nullable();
            $table->timestamp('paid_at')->nullable();

            // Shopify order
            $table->string('shopify_order_id')->nullable()->unique();
            $table->string('shopify_order_name')->nullable();
            $table->unsignedBigInteger('order_tax')->nullable();
            $table->timestamp('order_created_at')->nullable();
            $table->unsignedSmallInteger('order_attempts')->default(0);
            $table->text('last_order_error')->nullable();

            // SMS to the customer
            $table->string('sms_status', 16)->default('pending');
            $table->unsignedSmallInteger('sms_attempts')->default(0);
            $table->timestamp('sms_sent_at')->nullable();

            $table->timestamps();

            $table->unique(['kiosk_id', 'idempotency_key']);
            $table->index(['sms_status', 'updated_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('kiosk_checkouts');
    }
};
