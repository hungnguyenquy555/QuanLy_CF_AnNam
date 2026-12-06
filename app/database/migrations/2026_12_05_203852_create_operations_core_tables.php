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
        Schema::create('suppliers', function (Blueprint $table) {
            $table->id();
            $table->string('code', 30)->unique();
            $table->string('name', 120);
            $table->string('phone', 25)->nullable();
            $table->string('email', 160)->nullable();
            $table->string('address', 255)->nullable();
            $table->string('tax_code', 30)->nullable();
            $table->text('note')->nullable();
            $table->boolean('active')->default(true);
            $table->timestamps();
        });
        Schema::create('supplier_quotes', function (Blueprint $table) {
            $table->id();
            $table->foreignId('supplier_id')->constrained();
            $table->foreignId('ingredient_id')->constrained();
            $table->unsignedBigInteger('quantity_milli');
            $table->unsignedBigInteger('total_cost');
            $table->foreignId('user_id')->constrained();
            $table->timestamps();
        });
        Schema::create('warehouses', function (Blueprint $table) {
            $table->id();
            $table->string('name', 100)->unique();
            $table->boolean('active')->default(true);
            $table->timestamps();
        });
        $mainWarehouse = DB::table('warehouses')->insertGetId(['name' => 'Kho chính', 'created_at' => now(), 'updated_at' => now()]);
        Schema::create('purchase_orders', function (Blueprint $table) {
            $table->id();
            $table->foreignId('supplier_id')->constrained();
            $table->foreignId('user_id')->constrained();
            $table->string('status', 20)->default('draft');
            $table->uuid('request_key')->unique();
            $table->date('due_on')->nullable();
            $table->text('note')->nullable();
            $table->timestamps();
        });
        Schema::create('purchase_order_lines', function (Blueprint $table) {
            $table->id();
            $table->foreignId('purchase_order_id')->constrained();
            $table->foreignId('ingredient_id')->constrained();
            $table->unsignedBigInteger('quantity_milli');
            $table->unsignedBigInteger('total_cost');
            $table->timestamps();
        });
        Schema::create('stock_documents', function (Blueprint $table) {
            $table->id();
            $table->string('kind', 20);
            $table->string('status', 20)->default('draft');
            $table->foreignId('warehouse_id')->constrained();
            $table->foreignId('target_warehouse_id')->nullable()->constrained('warehouses');
            $table->foreignId('purchase_order_id')->nullable()->constrained();
            $table->foreignId('supplier_id')->nullable()->constrained();
            $table->foreignId('user_id')->constrained();
            $table->uuid('request_key')->unique();
            $table->string('reason', 200);
            $table->timestamp('posted_at')->nullable();
            $table->timestamp('reversed_at')->nullable();
            $table->string('reverse_reason', 200)->nullable();
            $table->timestamps();
        });
        Schema::create('stock_lots', function (Blueprint $table) {
            $table->id();
            $table->foreignId('ingredient_id')->constrained();
            $table->foreignId('warehouse_id')->constrained();
            $table->foreignId('stock_document_id')->nullable()->constrained();
            $table->string('code', 80);
            $table->date('expires_on')->nullable();
            $table->bigInteger('quantity_milli');
            $table->timestamps();
        });
        DB::table('ingredients')->where('stock_milli', '>', 0)->orderBy('id')->each(function ($ingredient) use ($mainWarehouse) {
            DB::table('stock_lots')->insert(['ingredient_id' => $ingredient->id, 'warehouse_id' => $mainWarehouse, 'code' => 'TON-DAU-'.$ingredient->id, 'quantity_milli' => $ingredient->stock_milli, 'created_at' => now(), 'updated_at' => now()]);
        });
        Schema::create('stock_document_lines', function (Blueprint $table) {
            $table->id();
            $table->foreignId('stock_document_id')->constrained();
            $table->foreignId('ingredient_id')->constrained();
            $table->foreignId('purchase_order_line_id')->nullable()->constrained();
            $table->foreignId('stock_lot_id')->nullable()->constrained();
            $table->unsignedBigInteger('quantity_milli');
            $table->unsignedBigInteger('total_cost')->default(0);
            $table->string('lot_code', 80)->nullable();
            $table->date('expires_on')->nullable();
            $table->json('lot_snapshot')->nullable();
            $table->timestamps();
        });
        Schema::create('supplier_payments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('supplier_id')->constrained();
            $table->foreignId('user_id')->constrained();
            $table->unsignedBigInteger('amount');
            $table->string('method', 20);
            $table->string('direction', 10)->default('out');
            $table->string('reference', 100)->nullable();
            $table->uuid('request_key')->unique();
            $table->timestamps();
        });
        Schema::table('stock_movements', function (Blueprint $table) {
            $table->foreignId('stock_document_id')->nullable()->constrained();
            $table->foreignId('warehouse_id')->nullable()->constrained();
        });
        Schema::table('reservations', function (Blueprint $table) {
            $table->foreignId('cafe_table_id')->nullable()->constrained();
            $table->foreignId('table_session_id')->nullable()->constrained();
            $table->uuid('staff_request_key')->nullable()->unique();
        });
        Schema::create('waiting_guests', function (Blueprint $table) {
            $table->id();
            $table->string('name', 80);
            $table->string('phone', 25)->nullable();
            $table->unsignedSmallInteger('guests');
            $table->string('status', 20)->default('waiting');
            $table->timestamps();
        });
        Schema::create('delivery_zones', function (Blueprint $table) {
            $table->id();
            $table->string('name', 100)->unique();
            $table->string('description', 255)->nullable();
            $table->unsignedBigInteger('fee')->default(0);
            $table->boolean('active')->default(true);
            $table->timestamps();
        });
        Schema::table('orders', fn (Blueprint $table) => $table->unsignedBigInteger('delivery_fee')->default(0));
        Schema::create('deliveries', function (Blueprint $table) {
            $table->id();
            $table->foreignId('order_id')->unique()->constrained();
            $table->foreignId('delivery_zone_id')->constrained();
            $table->foreignId('assigned_to')->nullable()->constrained('users');
            $table->string('recipient', 80);
            $table->string('phone', 25);
            $table->string('address', 255);
            $table->string('status', 20)->default('waiting');
            $table->string('failure_reason', 255)->nullable();
            $table->unsignedBigInteger('cod_received')->default(0);
            $table->timestamp('dispatched_at')->nullable();
            $table->timestamp('delivered_at')->nullable();
            $table->timestamp('reconciled_at')->nullable();
            $table->timestamps();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('deliveries');
        Schema::table('orders', fn (Blueprint $table) => $table->dropColumn('delivery_fee'));
        Schema::dropIfExists('delivery_zones');
        Schema::dropIfExists('waiting_guests');
        Schema::table('reservations', function (Blueprint $table) {
            $table->dropConstrainedForeignId('cafe_table_id');
            $table->dropConstrainedForeignId('table_session_id');
            $table->dropUnique(['staff_request_key']);
            $table->dropColumn('staff_request_key');
        });
        Schema::table('stock_movements', function (Blueprint $table) {
            $table->dropConstrainedForeignId('stock_document_id');
            $table->dropConstrainedForeignId('warehouse_id');
        });
        foreach (['supplier_payments', 'stock_document_lines', 'stock_lots', 'stock_documents', 'purchase_order_lines', 'purchase_orders', 'warehouses', 'supplier_quotes', 'suppliers'] as $name) {
            Schema::dropIfExists($name);
        }
    }
};
