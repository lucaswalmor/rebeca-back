<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('infinitepay_webhook_events', function (Blueprint $table) {
            $table->id();
            $table->string('transaction_nsu')->unique();
            $table->string('order_nsu')->index();
            $table->timestamp('processed_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('infinitepay_webhook_events');
    }
};
