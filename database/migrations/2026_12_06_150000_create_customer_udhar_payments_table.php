<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('customer_udhar_payments')) {
            Schema::create('customer_udhar_payments', function (Blueprint $table) {
                $table->id();
                $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
                $table->foreignId('order_id')->nullable()->constrained('orders')->nullOnDelete();
                $table->foreignId('received_by')->nullable()->constrained('users')->nullOnDelete();
                $table->decimal('amount', 10, 2);
                $table->decimal('previous_pending', 10, 2)->default(0.00);
                $table->decimal('remaining_pending', 10, 2)->default(0.00);
                $table->string('payment_method', 30)->default('cash');
                $table->date('payment_date')->index();
                $table->text('notes')->nullable();
                $table->json('allocated_orders')->nullable();
                $table->timestamps();

                $table->index(['user_id', 'payment_date']);
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('customer_udhar_payments');
    }
};
