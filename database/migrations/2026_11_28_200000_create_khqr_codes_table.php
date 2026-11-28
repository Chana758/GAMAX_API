<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * One row per KHQR shown to a customer (an order can get several: the QR expired,
 * or the customer switched between USD and riel). Bakong finds the payment by the
 * MD5 of the QR string, so the MD5 is unique.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('khqr_codes', function (Blueprint $table) {
            $table->id();
            $table->foreignId('order_id')->index()->constrained()->cascadeOnDelete();
            $table->string('currency', 3);                       // USD | KHR
            $table->decimal('amount', 14, 2);                    // exactly what the QR asks
            $table->decimal('exchange_rate', 10, 4)->nullable(); // riel per dollar, for KHR
            $table->string('account_id', 64);                    // Bakong account that receives it
            $table->text('qr');
            $table->char('md5', 32)->unique();
            $table->timestamp('expires_at');
            $table->timestamp('checked_at')->nullable();         // last time Bakong was asked
            $table->timestamp('paid_at')->nullable();
            $table->string('transaction_hash', 100)->nullable()->unique();
            $table->string('payer_account', 100)->nullable();
            $table->string('problem', 255)->nullable();          // paid, but not as asked (amount, currency, account)
            $table->timestamps();

            $table->index(['paid_at', 'expires_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('khqr_codes');
    }
};
