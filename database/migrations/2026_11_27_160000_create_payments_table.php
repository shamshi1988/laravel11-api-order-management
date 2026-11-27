<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('payments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('order_id')->constrained()->restrictOnDelete();
            // Idempotency key: the DB guarantees a transaction is recorded at most once
            $table->string('transaction_id', 191)->unique();
            $table->decimal('amount', 12, 2);
            $table->string('status', 20);   // provider status: succeeded | failed
            $table->string('outcome', 30);  // what we did: applied | ignored_*
            $table->json('payload');
            $table->timestamps();

            $table->index('order_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('payments');
    }
};
