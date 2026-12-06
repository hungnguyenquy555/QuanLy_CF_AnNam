<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('combo_deals', function (Blueprint $table) {
            $table->id();
            $table->string('name', 120);
            $table->unsignedBigInteger('price');
            $table->text('description')->nullable();
            $table->boolean('active')->default(true);
            $table->timestamps();
        });
        Schema::create('combo_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('combo_id')->constrained('combo_deals')->cascadeOnDelete();
            $table->foreignId('product_id')->constrained();
            $table->unsignedInteger('quantity')->default(1);
            $table->timestamps();
            $table->unique(['combo_id', 'product_id']);
        });
        Schema::create('attendance_records', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained();
            $table->date('work_date');
            $table->timestamp('check_in_at')->nullable();
            $table->timestamp('check_out_at')->nullable();
            $table->unsignedInteger('minutes')->default(0);
            $table->string('status', 20)->default('present');
            $table->string('note', 255)->nullable();
            $table->foreignId('created_by')->constrained('users');
            $table->timestamps();
            $table->unique(['user_id', 'work_date']);
        });
        Schema::create('salary_payments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained();
            $table->string('period', 7);
            $table->unsignedBigInteger('amount');
            $table->string('method', 20);
            $table->timestamp('paid_at');
            $table->string('note', 255)->nullable();
            $table->foreignId('created_by')->constrained('users');
            $table->timestamps();
        });
        Schema::create('business_expenses', function (Blueprint $table) {
            $table->id();
            $table->timestamp('occurred_at');
            $table->string('category', 60);
            $table->unsignedBigInteger('amount');
            $table->string('description', 255);
            $table->string('payment_method', 20)->default('cash');
            $table->foreignId('created_by')->constrained('users');
            $table->timestamps();
        });
        Schema::create('fund_transfers', function (Blueprint $table) {
            $table->id();
            $table->timestamp('occurred_at');
            $table->string('kind', 20);
            $table->unsignedBigInteger('amount');
            $table->string('from_account', 80);
            $table->string('to_account', 80);
            $table->string('note', 255)->nullable();
            $table->foreignId('created_by')->constrained('users');
            $table->timestamps();
        });
        Schema::create('business_assets', function (Blueprint $table) {
            $table->id();
            $table->string('name', 120);
            $table->string('category', 60);
            $table->date('acquired_on');
            $table->unsignedInteger('quantity')->default(1);
            $table->unsignedBigInteger('cost');
            $table->unsignedBigInteger('residual_value')->default(0);
            $table->string('status', 20)->default('in_use');
            $table->string('note', 255)->nullable();
            $table->timestamps();
        });
        Schema::create('business_debts', function (Blueprint $table) {
            $table->id();
            $table->string('party_name', 120);
            $table->string('kind', 20);
            $table->unsignedBigInteger('amount');
            $table->unsignedBigInteger('paid_amount')->default(0);
            $table->date('due_on')->nullable();
            $table->string('status', 20)->default('open');
            $table->string('note', 255)->nullable();
            $table->foreignId('created_by')->constrained('users');
            $table->timestamps();
        });
    }

    public function down(): void
    {
        foreach (['business_debts', 'business_assets', 'fund_transfers', 'business_expenses', 'salary_payments', 'attendance_records', 'combo_items', 'combo_deals'] as $table) {
            Schema::dropIfExists($table);
        }
    }
};
