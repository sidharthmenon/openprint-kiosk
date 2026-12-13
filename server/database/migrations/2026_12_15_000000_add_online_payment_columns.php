<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('machines', function (Blueprint $table) {
            $table->string('payment_mode')->default('counter')->after('free_printing');
        });

        Schema::table('orders', function (Blueprint $table) {
            $table->string('payment_method')->nullable()->after('total_paise');
            $table->string('razorpay_order_id')->nullable()->unique()->after('payment_method');
            $table->string('razorpay_payment_id')->nullable()->after('razorpay_order_id');
        });
    }

    public function down(): void
    {
        Schema::table('orders', function (Blueprint $table) {
            $table->dropColumn(['payment_method', 'razorpay_order_id', 'razorpay_payment_id']);
        });

        Schema::table('machines', function (Blueprint $table) {
            $table->dropColumn('payment_mode');
        });
    }
};
