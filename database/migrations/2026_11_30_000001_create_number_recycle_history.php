<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('number_recycle_history', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('user_esim_id')->unique();
            $table->unsignedBigInteger('esim_id')->index();
            $table->string('msisdn', 40);
            $table->unsignedBigInteger('former_user_id')->nullable();
            $table->unsignedBigInteger('recycled_by');
            $table->unsignedBigInteger('partner_bulk_order_id')->nullable();
            $table->uuid('number_assignment_request_id')->nullable()->unique();
            $table->string('reason', 500)->nullable();
            $table->json('assignment_snapshot');
            $table->json('partner_stock_snapshot')->nullable();
            $table->dateTime('recycled_at')->index();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('number_recycle_history');
    }
};
