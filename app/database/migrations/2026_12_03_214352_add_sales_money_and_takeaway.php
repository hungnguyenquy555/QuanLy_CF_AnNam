<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Add takeaway orders, order discounts, cash shifts, flexible payments and refunds.
     */
    public function up(): void
    {
        Schema::table('orders', function (Blueprint $table) {
            $table->foreignId('table_session_id')->nullable()->change();
            $table->string('channel', 20)->default('dine_in')->after('table_session_id');
            $table->date('pickup_date')->nullable()->after('channel');
            $table->unsignedInteger('pickup_number')->nullable()->after('pickup_date');
            $table->boolean('is_demo')->default(false)->after('pickup_number');
            $table->unsignedBigInteger('discount_amount')->default(0)->after('status');
            $table->string('discount_reason', 255)->nullable()->after('discount_amount');
            $table->foreignId('discount_by')->nullable()->after('discount_reason')->constrained('users');
            $table->timestamp('completed_at')->nullable()->after('discount_by');
            $table->unique(['pickup_date', 'pickup_number']);
            $table->index(['status', 'channel']);
            $table->index('completed_at');
        });
        DB::table('orders')->whereNotNull('table_session_id')->orderBy('id')->each(function (object $order): void {
            $isDemo = (bool) DB::table('table_sessions as s')->join('cafe_tables as t', 't.id', '=', 's.cafe_table_id')
                ->where('s.id', $order->table_session_id)->value('t.is_demo');
            DB::table('orders')->where('id', $order->id)->update([
                'is_demo' => $isDemo,
                'completed_at' => $order->status === 'completed' ? $order->updated_at : null,
            ]);
        });

        Schema::table('order_batches', function (Blueprint $table) {
            $table->timestamp('confirmed_at')->nullable()->after('confirmed_by');
        });
        DB::table('order_batches')->where('status', 'confirmed')->update(['confirmed_at' => DB::raw('updated_at')]);

        Schema::create('cash_shifts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('opened_by')->constrained('users');
            $table->timestamp('opened_at');
            $table->unsignedBigInteger('opening_cash');
            $table->foreignId('closed_by')->nullable()->constrained('users');
            $table->timestamp('closed_at')->nullable();
            $table->bigInteger('expected_cash')->nullable();
            $table->unsignedBigInteger('counted_cash')->nullable();
            $table->bigInteger('difference')->nullable();
            $table->string('close_note', 255)->nullable();
            $table->string('status', 20)->default('open');
            $table->boolean('open_marker')->nullable()->unique();
            $table->timestamps();
        });

        Schema::create('cash_movements', function (Blueprint $table) {
            $table->id();
            $table->foreignId('cash_shift_id')->constrained();
            $table->foreignId('user_id')->constrained('users');
            $table->string('type', 10);
            $table->unsignedBigInteger('amount');
            $table->string('reason', 200);
            $table->timestamps();
        });

        Schema::table('payments', function (Blueprint $table) {
            $table->foreignId('cash_shift_id')->nullable()->after('user_id')->constrained();
            $table->unsignedBigInteger('tendered')->nullable()->after('amount');
            $table->unsignedBigInteger('change_given')->nullable()->after('tendered');
            $table->string('reference', 80)->nullable()->after('change_given');
        });

        Schema::create('refunds', function (Blueprint $table) {
            $table->id();
            $table->foreignId('order_id')->constrained();
            $table->foreignId('cash_shift_id')->nullable()->constrained();
            $table->foreignId('user_id')->constrained('users');
            $table->string('method', 20);
            $table->unsignedBigInteger('amount');
            $table->string('reason', 255);
            $table->string('request_key', 64)->unique();
            $table->timestamps();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('refunds');
        Schema::table('payments', function (Blueprint $table) {
            $table->dropConstrainedForeignId('cash_shift_id');
            $table->dropColumn(['tendered', 'change_given', 'reference']);
        });
        Schema::dropIfExists('cash_movements');
        Schema::dropIfExists('cash_shifts');
        Schema::table('order_batches', function (Blueprint $table) {
            $table->dropColumn('confirmed_at');
        });
        Schema::table('orders', function (Blueprint $table) {
            $table->dropUnique(['pickup_date', 'pickup_number']);
            $table->dropIndex(['status', 'channel']);
            $table->dropIndex(['completed_at']);
            $table->dropConstrainedForeignId('discount_by');
            $table->dropColumn(['channel', 'pickup_date', 'pickup_number', 'is_demo', 'discount_amount', 'discount_reason', 'completed_at']);
        });
    }
};
