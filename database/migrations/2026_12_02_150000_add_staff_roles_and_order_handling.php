<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Cashier and kitchen screens.
 *
 * kiosks.role: what a signed-in Shopify customer account may do — place orders
 * (kiosk), settle cash orders (cashier) or run the kitchen board (kitchen). Accounts
 * of the same branch see each other's orders.
 *
 * kiosk_checkouts: what the cashier did with a cash order, and where the order is
 * on the kitchen board (null = not in the kitchen: an unpaid or cancelled order).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('kiosks', function (Blueprint $table) {
            $table->string('role', 16)->default('kiosk')->after('name')->index();
        });

        Schema::table('kiosk_checkouts', function (Blueprint $table) {
            $table->timestamp('cash_paid_at')->nullable()->after('paid_at');
            $table->timestamp('cancelled_at')->nullable()->after('cash_paid_at');
            $table->foreignId('cashier_id')->nullable()->after('cancelled_at')->constrained('kiosks')->nullOnDelete();

            $table->string('kitchen_status', 16)->nullable()->after('cashier_id');
            $table->timestamp('kitchen_received_at')->nullable()->after('kitchen_status');
            $table->timestamp('kitchen_updated_at')->nullable()->after('kitchen_received_at');
            $table->timestamp('fulfilled_at')->nullable()->after('kitchen_updated_at');

            $table->index(['kitchen_status', 'created_at']);
            $table->index(['payment_method', 'status', 'cash_paid_at']);
        });
    }

    public function down(): void
    {
        Schema::table('kiosk_checkouts', function (Blueprint $table) {
            $table->dropIndex(['kitchen_status', 'created_at']);
            $table->dropIndex(['payment_method', 'status', 'cash_paid_at']);
            $table->dropConstrainedForeignId('cashier_id');
            $table->dropColumn(['cash_paid_at', 'cancelled_at', 'kitchen_status', 'kitchen_received_at', 'kitchen_updated_at', 'fulfilled_at']);
        });

        Schema::table('kiosks', function (Blueprint $table) {
            $table->dropIndex(['role']);
            $table->dropColumn('role');
        });
    }
};
