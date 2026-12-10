<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('nuvion_payments', function (Blueprint $table) {
            $table->id();
            $table->string('key')->unique();                    // the app's own, such as order-42
            $table->string('method', 20);                       // open-banking or bank-transfer
            $table->string('reference', 20)->unique();          // what Nuvion or the payer's bank sees
            $table->unsignedBigInteger('amount');               // smallest unit
            $table->string('currency', 10);
            $table->string('account_id');
            $table->string('status', 12)->index();
            $table->string('payer_name')->nullable();
            $table->string('session_id')->nullable()->unique();
            $table->text('checkout_url')->nullable();
            $table->string('deposit_id')->nullable()->unique(); // one deposit pays one payment
            $table->json('review_deposits')->nullable();
            $table->timestamp('paid_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('nuvion_payments');
    }
};
