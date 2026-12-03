<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Orders the kitchen sends back to the cashier, and card orders refunded there.
 *
 * returned_at: the kitchen pressed "Send to cashier"; the order left the board
 *              (kitchen_status null) and waits at the cashier for "Return to kitchen"
 *              or "Cancel" / "Refund". Cleared when it goes back to the kitchen.
 * refunded_at: a card order cancelled at the cashier; the money was given back in cash
 *              and Shopify recorded the refund.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('kiosk_checkouts', function (Blueprint $table) {
            $table->timestamp('returned_at')->nullable()->after('fulfilled_at')->index();
            $table->timestamp('refunded_at')->nullable()->after('returned_at');
        });
    }

    public function down(): void
    {
        Schema::table('kiosk_checkouts', function (Blueprint $table) {
            $table->dropIndex(['returned_at']);
            $table->dropColumn(['returned_at', 'refunded_at']);
        });
    }
};
