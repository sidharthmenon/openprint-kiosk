<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Blank sheets the PC app prints around each document (SRS 7.9), 0 to 3.
        Schema::table('machines', function (Blueprint $table) {
            $table->unsignedTinyInteger('separators_before')->default(1)->after('payment_mode');
            $table->unsignedTinyInteger('separators_after')->default(1)->after('separators_before');
        });
    }

    public function down(): void
    {
        Schema::table('machines', function (Blueprint $table) {
            $table->dropColumn(['separators_before', 'separators_after']);
        });
    }
};
