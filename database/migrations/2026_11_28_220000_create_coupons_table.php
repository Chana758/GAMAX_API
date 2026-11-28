<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Promo codes typed at checkout. How many times a code was used is counted from the
 * orders (cancelled ones don't count), so a cancelled order gives the use back.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('coupons', function (Blueprint $table) {
            $table->id();
            $table->string('code', 32)->unique();                     // stored in CAPITALS
            $table->string('description', 255)->nullable();           // for staff: what it is for
            $table->string('type', 10);                               // percent | fixed
            $table->decimal('value', 10, 2);                          // 10 = 10% or $10 off the items
            $table->decimal('max_discount', 10, 2)->nullable();       // percent codes: at most $X off
            $table->decimal('min_subtotal', 10, 2)->nullable();       // items total needed to use it
            $table->boolean('free_shipping')->default(false);
            $table->timestamp('starts_at')->nullable();
            $table->timestamp('ends_at')->nullable();
            $table->unsignedInteger('usage_limit')->nullable();       // all customers together
            $table->unsignedInteger('per_customer_limit')->nullable(); // each customer
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });

        Schema::table('orders', function (Blueprint $table) {
            $table->foreignId('coupon_id')->nullable()->after('discount')->constrained()->nullOnDelete();
            $table->string('coupon_code', 32)->nullable()->after('coupon_id'); // kept if the coupon is deleted
        });
    }

    public function down(): void
    {
        Schema::table('orders', function (Blueprint $table) {
            $table->dropConstrainedForeignId('coupon_id');
            $table->dropColumn('coupon_code');
        });

        Schema::dropIfExists('coupons');
    }
};
