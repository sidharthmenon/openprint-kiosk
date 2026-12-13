<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // A machine is one shop counter: the admin creates it, a PC pairs to it with a 6-digit code.
        Schema::create('machines', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->string('business_name');
            $table->string('branch_tag')->nullable();
            $table->string('address')->nullable();
            $table->string('phone')->nullable();
            $table->json('pricing')->nullable();
            $table->boolean('auto_paid')->default(false);
            $table->boolean('open')->default(false);
            $table->string('pairing_code', 6)->nullable()->index();
            $table->timestamp('pairing_expires_at')->nullable();
            $table->string('token_hash', 64)->nullable()->unique();
            $table->timestamp('paired_at')->nullable();
            $table->timestamp('last_heartbeat_at')->nullable();
            $table->string('client_version')->nullable();
            $table->timestamps();
        });

        Schema::create('printers', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('machine_id')->constrained()->cascadeOnDelete();
            $table->unsignedInteger('number');
            $table->string('name');
            $table->boolean('color')->default(true);
            $table->boolean('duplex')->default(true);
            $table->json('sizes')->nullable();
            $table->unsignedInteger('ppm')->default(20);
            $table->boolean('enabled')->default(true);
            $table->boolean('seen')->default(true);
            $table->timestamp('last_seen_at')->nullable();
            $table->timestamps();
            $table->unique(['machine_id', 'name']);
        });

        Schema::create('orders', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('machine_id')->constrained()->cascadeOnDelete();
            $table->string('status')->default('awaiting_payment')->index();
            $table->string('pickup_code', 4);
            $table->string('channel_key', 32)->unique();
            $table->string('customer_name')->nullable();
            $table->string('customer_phone')->nullable();
            $table->unsignedInteger('total_paise')->default(0);
            $table->timestamp('paid_at')->nullable();
            $table->timestamps();
            $table->index(['machine_id', 'paid_at']);
        });

        Schema::create('documents', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('order_id')->constrained()->cascadeOnDelete();
            $table->unsignedInteger('position');
            $table->string('name');
            $table->string('delivery')->default('hosted');
            $table->string('path')->nullable();
            $table->unsignedBigInteger('size_bytes');
            $table->string('sha256', 64);
            $table->string('color')->default('bw');
            $table->unsignedTinyInteger('copies')->default(1);
            $table->string('sides')->default('single');
            $table->string('page_range')->nullable();
            $table->unsignedInteger('pages_declared')->default(1);
            $table->string('printer_name')->nullable();
            $table->string('state')->default('awaiting_payment')->index();
            $table->unsignedInteger('pages_printed')->default(0);
            $table->unsignedInteger('total_pages')->default(0);
            $table->unsignedInteger('printed_pages')->nullable();
            $table->string('reason', 200)->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('documents');
        Schema::dropIfExists('orders');
        Schema::dropIfExists('printers');
        Schema::dropIfExists('machines');
    }
};
