<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::table('order_batches', function (Blueprint $table) {
            $table->string('source', 12)->default('pos');
        });
        DB::table('order_batches')->whereNull('confirmed_by')->update(['source' => 'qr']);
        DB::table('order_batches')->whereIn('order_id', DB::table('orders')->where('source', 'web')->select('id'))->update(['source' => 'web']);
        Schema::create('pos_drafts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained();
            $table->string('cart_key', 100);
            $table->json('lines');
            $table->uuid('request_key');
            $table->timestamps();
            $table->unique(['user_id', 'cart_key']);
        });
        Schema::table('cash_shifts', function (Blueprint $table) {
            $table->json('close_snapshot')->nullable();
        });
        Schema::create('receipt_snapshots', function (Blueprint $table) {
            $table->id();
            $table->foreignId('order_id')->unique()->constrained();
            $table->json('payload');
            $table->timestamps();
        });
        Schema::table('payments', function (Blueprint $table) {
            $table->string('failure_reason', 255)->nullable();
            $table->string('bank_transaction_id', 80)->nullable()->unique();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('payments', function (Blueprint $table) {
            $table->dropUnique(['bank_transaction_id']);
            $table->dropColumn(['failure_reason', 'bank_transaction_id']);
        });
        Schema::dropIfExists('receipt_snapshots');
        Schema::dropIfExists('pos_drafts');
        Schema::table('cash_shifts', fn (Blueprint $table) => $table->dropColumn('close_snapshot'));
        Schema::table('order_batches', fn (Blueprint $table) => $table->dropColumn('source'));
    }
};
