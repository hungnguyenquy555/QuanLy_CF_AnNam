<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        foreach (['orders.view', 'orders.pay', 'orders.discount', 'orders.refund', 'kitchen.operate', 'reports.view', 'audit.view'] as $permission) {
            if (in_array($permission, ['orders.view', 'orders.pay', 'orders.discount', 'orders.refund', 'kitchen.operate', 'reports.view', 'audit.view'], true)) {
                DB::table('role_permissions')->updateOrInsert(
                    ['role' => 'cashier', 'permission' => $permission],
                    ['allowed' => true, 'updated_at' => now(), 'created_at' => now()],
                );
            }
        }
        Schema::table('customers', function (Blueprint $table) {
            $table->timestamp('email_verified_at')->nullable()->after('email');
            $table->string('email_verification_code_hash', 255)->nullable()->after('email_verified_at');
            $table->timestamp('email_verification_sent_at')->nullable()->after('email_verification_code_hash');
        });

        Schema::table('ingredients', function (Blueprint $table) {
            $table->string('code', 30)->nullable()->after('id');
            $table->string('category', 60)->nullable()->after('name');
            $table->boolean('active')->default(true)->after('category');
        });
        Schema::table('product_recipes', function (Blueprint $table) {
            $table->unsignedInteger('version')->default(1)->after('quantity_milli');
            $table->boolean('takeaway')->default(false)->after('version');
        });
        Schema::table('order_items', function (Blueprint $table) {
            $table->unsignedInteger('reprepare_count')->default(0)->after('status');
            $table->string('reprepare_reason', 255)->nullable()->after('reprepare_count');
            $table->timestamp('reprepare_at')->nullable()->after('reprepare_reason');
        });
        Schema::create('recipe_versions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('product_id')->constrained()->cascadeOnDelete();
            $table->foreignId('product_size_id')->nullable()->constrained('product_sizes')->nullOnDelete();
            $table->unsignedInteger('version');
            $table->json('payload');
            $table->string('reason', 255)->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->unique(['product_id', 'product_size_id', 'version']);
        });

        Schema::table('orders', function (Blueprint $table) {
            $table->foreignId('voucher_id')->nullable()->after('discount_by')->constrained('marketing_vouchers')->nullOnDelete();
            $table->string('voucher_code', 40)->nullable()->after('voucher_id');
            $table->unsignedBigInteger('voucher_discount')->default(0)->after('voucher_code');
            $table->unsignedBigInteger('loyalty_points_awarded')->default(0)->after('voucher_discount');
        });
        Schema::table('loyalty_transactions', function (Blueprint $table) {
            $table->string('source_key', 80)->nullable()->after('note');
            $table->unique('source_key');
        });
        Schema::table('voucher_redemptions', function (Blueprint $table) {
            $table->string('source_key', 80)->nullable()->after('discount_amount');
            $table->unique('source_key');
        });

        Schema::create('finance_vouchers', function (Blueprint $table) {
            $table->id();
            $table->string('direction', 10);
            $table->string('category_code', 40);
            $table->unsignedBigInteger('amount');
            $table->string('fund', 20);
            $table->string('description', 255);
            $table->string('source_key', 100);
            $table->string('status', 20)->default('posted');
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->timestamps();
            $table->unique('source_key');
            $table->index(['status', 'created_at', 'category_code', 'fund']);
        });
        Schema::create('finance_cash_book', function (Blueprint $table) {
            $table->id();
            $table->timestamp('occurred_at');
            $table->string('fund', 20);
            $table->string('direction', 10);
            $table->unsignedBigInteger('amount');
            $table->string('category_code', 40);
            $table->string('description', 255);
            $table->string('source_key', 120);
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->timestamps();
            $table->unique('source_key');
            $table->index(['occurred_at', 'fund']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('finance_cash_book');
        Schema::dropIfExists('finance_vouchers');
        Schema::table('voucher_redemptions', function (Blueprint $table) {
            $table->dropUnique(['source_key']);
            $table->dropColumn('source_key');
        });
        Schema::table('loyalty_transactions', function (Blueprint $table) {
            $table->dropUnique(['source_key']);
            $table->dropColumn('source_key');
        });
        Schema::table('orders', function (Blueprint $table) {
            $table->dropConstrainedForeignId('voucher_id');
            $table->dropColumn(['voucher_code', 'voucher_discount', 'loyalty_points_awarded']);
        });
        Schema::dropIfExists('recipe_versions');
        Schema::table('product_recipes', function (Blueprint $table) {
            $table->dropColumn(['version', 'takeaway']);
        });
        Schema::table('order_items', function (Blueprint $table) {
            $table->dropColumn(['reprepare_count', 'reprepare_reason', 'reprepare_at']);
        });
        Schema::table('ingredients', function (Blueprint $table) {
            $table->dropColumn(['code', 'category', 'active']);
        });
        Schema::table('customers', function (Blueprint $table) {
            $table->dropColumn(['email_verified_at', 'email_verification_code_hash', 'email_verification_sent_at']);
        });
    }
};
