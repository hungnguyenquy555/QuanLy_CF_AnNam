<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * [chief] Thẻ thành viên trả phí (E02): khách mua thẻ tại quầy, thẻ có hạn, mỗi ngày giảm một khoản cố định cho một hóa đơn.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('member_cards', function (Blueprint $table) {
            $table->id();
            $table->string('code', 24)->unique();
            $table->foreignId('customer_id')->constrained('customers');
            $table->unsignedBigInteger('price');
            $table->unsignedBigInteger('daily_discount');
            $table->date('starts_on');
            $table->date('expires_on');
            $table->string('status', 20)->default('active');
            $table->string('payment_method', 20);
            $table->foreignId('cash_shift_id')->nullable()->constrained('cash_shifts')->nullOnDelete();
            $table->foreignId('sold_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('request_key', 100)->unique();
            $table->timestamp('cancelled_at')->nullable();
            $table->string('cancel_reason', 200)->nullable();
            $table->timestamps();
            $table->index(['customer_id', 'status']);
        });

        Schema::create('member_card_uses', function (Blueprint $table) {
            $table->id();
            $table->foreignId('member_card_id')->constrained('member_cards');
            $table->foreignId('order_id')->constrained('orders');
            $table->date('used_on');
            $table->unsignedBigInteger('amount');
            $table->foreignId('used_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('released_at')->nullable();
            $table->string('release_reason', 200)->nullable();
            $table->timestamps();
            $table->index(['member_card_id', 'used_on']);
            $table->index('order_id');
        });

        Schema::table('orders', function (Blueprint $table) {
            $table->unsignedBigInteger('member_card_discount')->default(0);
        });
    }

    public function down(): void
    {
        Schema::table('orders', function (Blueprint $table) {
            $table->dropColumn('member_card_discount');
        });
        Schema::dropIfExists('member_card_uses');
        Schema::dropIfExists('member_cards');
    }
};
