<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Discounts, as Shopify priced them when the order was placed.
 *
 * subtotal:       the lines before discounts (total = subtotal - discount_total).
 * discount_total: everything taken off (coupon + automatic + app discounts).
 * discount_code:  the coupon the customer typed or scanned (one per order).
 * discounts:      [{label, code, amount}], one entry per discount, for the receipt.
 * Each line in `lines` also keeps its own `discount` and `discounts`.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('kiosk_checkouts', function (Blueprint $table) {
            $table->unsignedBigInteger('subtotal')->nullable()->after('total');
            $table->unsignedBigInteger('discount_total')->default(0)->after('subtotal');
            $table->string('discount_code', 64)->nullable()->after('discount_total')->index();
            $table->json('discounts')->nullable()->after('discount_code');
        });
    }

    public function down(): void
    {
        Schema::table('kiosk_checkouts', function (Blueprint $table) {
            $table->dropIndex(['discount_code']);
            $table->dropColumn(['subtotal', 'discount_total', 'discount_code', 'discounts']);
        });
    }
};
