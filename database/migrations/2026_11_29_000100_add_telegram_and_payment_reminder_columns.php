<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * users.telegram_*: the customer pressed Start in the shop's Telegram bot (order updates there).
 * orders.payment_reminded_at: the "pay before it is cancelled" reminder was sent (only once).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->string('telegram_chat_id', 32)->nullable()->unique();
            $table->string('telegram_username', 64)->nullable();
            $table->timestamp('telegram_linked_at')->nullable();
        });

        Schema::table('orders', function (Blueprint $table) {
            $table->timestamp('payment_reminded_at')->nullable()->after('payment_due_at');
        });
    }

    public function down(): void
    {
        Schema::table('orders', fn (Blueprint $table) => $table->dropColumn('payment_reminded_at'));
        Schema::table('users', function (Blueprint $table) {
            $table->dropUnique(['telegram_chat_id']);
            $table->dropColumn(['telegram_chat_id', 'telegram_username', 'telegram_linked_at']);
        });
    }
};
