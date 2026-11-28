<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Optional map pin for delivery: the customer drops it on the map (or uses GPS),
 * it is saved with the address and copied onto the order like the rest of the address.
 * 7 decimals = about 1 cm, more than any phone GPS gives.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('addresses', function (Blueprint $table) {
            $table->decimal('latitude', 10, 7)->nullable()->after('address');
            $table->decimal('longitude', 10, 7)->nullable()->after('latitude');
        });

        Schema::table('orders', function (Blueprint $table) {
            $table->decimal('ship_latitude', 10, 7)->nullable()->after('ship_address');
            $table->decimal('ship_longitude', 10, 7)->nullable()->after('ship_latitude');
        });
    }

    public function down(): void
    {
        Schema::table('orders', fn (Blueprint $table) => $table->dropColumn(['ship_latitude', 'ship_longitude']));
        Schema::table('addresses', fn (Blueprint $table) => $table->dropColumn(['latitude', 'longitude']));
    }
};
