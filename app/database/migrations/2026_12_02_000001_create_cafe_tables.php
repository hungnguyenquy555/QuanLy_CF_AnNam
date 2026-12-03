<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('cafe_tables', function (Blueprint $table) {
            $table->id();
            $table->string('name', 40)->unique();
            $table->string('area', 80)->nullable();
            $table->string('qr_token', 64)->unique();
            $table->boolean('active')->default(true);
            $table->timestamps();
        });
        Schema::create('products', function (Blueprint $table) {
            $table->id();
            $table->string('name', 120);
            $table->string('category', 80)->default('Đồ uống');
            $table->text('description')->nullable();
            $table->unsignedBigInteger('price');
            $table->boolean('available')->default(true);
            $table->unsignedInteger('sort_order')->default(0);
            $table->timestamps();
        });
        Schema::create('table_sessions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('cafe_table_id')->constrained('cafe_tables');
            $table->string('status', 20)->default('pending');
            $table->timestamp('closed_at')->nullable();
            $table->timestamps();
            $table->index(['cafe_table_id', 'closed_at']);
        });
        Schema::create('orders', function (Blueprint $table) {
            $table->id();
            $table->foreignId('table_session_id')->unique()->constrained();
            $table->string('status', 20)->default('open');
            $table->timestamps();
        });
        Schema::create('order_batches', function (Blueprint $table) {
            $table->id();
            $table->foreignId('order_id')->constrained();
            $table->string('request_key', 64)->unique();
            $table->string('receipt_token', 64)->unique();
            $table->string('status', 20)->default('pending');
            $table->string('rejection_reason', 255)->nullable();
            $table->foreignId('confirmed_by')->nullable()->constrained('users');
            $table->timestamps();
        });
        Schema::create('order_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('order_batch_id')->constrained();
            $table->foreignId('product_id')->constrained();
            $table->string('name_snapshot', 120);
            $table->unsignedBigInteger('unit_price');
            $table->unsignedInteger('quantity');
            $table->unsignedBigInteger('line_total');
            $table->string('note', 300)->nullable();
            $table->string('status', 20)->default('pending');
            $table->timestamps();
        });
        Schema::create('payments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('order_id')->constrained();
            $table->foreignId('user_id')->constrained('users');
            $table->string('method', 20);
            $table->unsignedBigInteger('amount');
            $table->string('request_key', 64)->unique();
            $table->string('status', 20)->default('succeeded');
            $table->timestamps();
        });
        Schema::create('audit_logs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->nullable()->constrained('users');
            $table->string('action', 80);
            $table->string('subject_type', 80);
            $table->unsignedBigInteger('subject_id');
            $table->json('details')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        foreach (['audit_logs', 'payments', 'order_items', 'order_batches', 'orders', 'table_sessions', 'products', 'cafe_tables'] as $table) {
            Schema::dropIfExists($table);
        }
    }
};
