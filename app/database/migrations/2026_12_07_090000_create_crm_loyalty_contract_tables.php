<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Chief contract migration for E01 & E02 (docs/contract-requests/E01.md, E02.md).
 * - Makes customer email/password nullable for minimal phone-only CRM profiles and adds phone_verified_at.
 * - Creates append-only customer_consents, loyalty_programs, loyalty_adjustment_requests,
 *   loyalty_rewards, loyalty_reward_redemptions, loyalty_bonus_programs.
 * - Adds products.loyalty_excluded and loyalty_transactions.order_id/expires_at/approved_by.
 * - Converts customer FKs from cascadeOnDelete/nullOnDelete to restrictOnDelete (BR-04).
 */
return new class extends Migration
{
    public function up(): void
    {
        // E01.01, E01.04 — phone-only minimal profiles, phone verification timestamp, self-merge FK restrict.
        Schema::table('customers', function (Blueprint $table) {
            $table->string('email')->nullable()->change();
            $table->string('password')->nullable()->change();
            $table->timestamp('phone_verified_at')->nullable()->after('phone');
            $table->index('phone');
        });

        Schema::table('customers', function (Blueprint $table) {
            $table->dropForeign(['merged_into_id']);
        });
        Schema::table('customers', function (Blueprint $table) {
            $table->foreign('merged_into_id')->references('id')->on('customers')->restrictOnDelete();
        });

        // BR-04 — customer ledger, CRM notes, loyalty profile and addresses cannot be cascade-deleted.
        foreach (['loyalty_transactions', 'crm_interactions', 'customer_loyalty', 'customer_addresses'] as $tableName) {
            Schema::table($tableName, function (Blueprint $table) {
                $table->dropForeign(['customer_id']);
            });
            Schema::table($tableName, function (Blueprint $table) {
                $table->foreign('customer_id')->references('id')->on('customers')->restrictOnDelete();
            });
        }

        // E01.21 — append-only consent audit trail per channel/action.
        Schema::create('customer_consents', function (Blueprint $table) {
            $table->id();
            $table->foreignId('customer_id')->constrained('customers')->restrictOnDelete();
            $table->string('channel', 20);
            $table->string('action', 10);
            $table->string('source', 30);
            $table->string('policy_version', 30);
            $table->string('evidence', 255)->nullable();
            $table->foreignId('recorded_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('ip_address', 45)->nullable();
            $table->timestamp('created_at')->nullable();
            $table->index(['customer_id', 'channel', 'created_at']);
        });

        // E02.01, E02.03, E02.04, E02.06, E02.11 — configurable loyalty program parameters.
        Schema::create('loyalty_programs', function (Blueprint $table) {
            $table->id();
            $table->string('name', 120);
            $table->date('starts_on')->nullable();
            $table->date('ends_on')->nullable();
            $table->text('terms')->nullable();
            $table->unsignedInteger('earn_vnd_per_point')->default(1000);
            $table->string('earn_base', 20)->default('net_paid');
            $table->string('earn_rounding', 10)->default('down');
            $table->unsignedInteger('point_value_vnd')->default(100);
            $table->unsignedInteger('min_redeem_points')->default(10);
            $table->unsignedTinyInteger('max_order_percent')->default(50);
            $table->unsignedSmallInteger('points_valid_months')->nullable();
            $table->unsignedSmallInteger('tier_review_months')->default(12);
            $table->unsignedSmallInteger('voucher_valid_days')->default(30);
            $table->boolean('active')->default(true);
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->index(['active', 'starts_on', 'ends_on']);
        });

        // E02.06 — product-level loyalty earn exclusion.
        Schema::table('products', function (Blueprint $table) {
            $table->boolean('loyalty_excluded')->default(false)->after('available');
        });

        // E02.11, E02.12, E02.14 — explicit order trace, lot expiration and approver columns.
        Schema::table('loyalty_transactions', function (Blueprint $table) {
            $table->foreignId('order_id')->nullable()->after('customer_id')->constrained('orders')->nullOnDelete();
            $table->timestamp('expires_at')->nullable()->after('source_key');
            $table->foreignId('approved_by')->nullable()->after('created_by')->constrained('users')->nullOnDelete();
            $table->index('expires_at');
        });

        // E02.13 — dual-control adjustment requests.
        Schema::create('loyalty_adjustment_requests', function (Blueprint $table) {
            $table->id();
            $table->foreignId('customer_id')->constrained('customers')->restrictOnDelete();
            $table->string('direction', 10);
            $table->unsignedInteger('points');
            $table->string('reason', 255);
            $table->foreignId('requested_by')->constrained('users');
            $table->string('status', 20)->default('pending');
            $table->foreignId('decided_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('decided_at')->nullable();
            $table->string('decision_note', 255)->nullable();
            $table->foreignId('loyalty_transaction_id')->nullable()->constrained('loyalty_transactions')->nullOnDelete();
            $table->timestamps();
            $table->index(['customer_id', 'status']);
        });

        // E02.09 — loyalty reward catalog (voucher or free product) & redemptions.
        Schema::create('loyalty_rewards', function (Blueprint $table) {
            $table->id();
            $table->string('kind', 20)->default('voucher');
            $table->foreignId('product_id')->nullable()->constrained('products')->nullOnDelete();
            $table->string('name', 120);
            $table->unsignedInteger('points_cost');
            $table->unsignedBigInteger('value_vnd')->nullable();
            $table->unsignedInteger('stock_limit')->nullable();
            $table->unsignedInteger('redeemed_count')->default(0);
            $table->boolean('active')->default(true);
            $table->timestamps();
            $table->index(['active', 'kind']);
        });

        Schema::create('loyalty_reward_redemptions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('reward_id')->constrained('loyalty_rewards')->restrictOnDelete();
            $table->foreignId('customer_id')->constrained('customers')->restrictOnDelete();
            $table->foreignId('loyalty_transaction_id')->nullable()->constrained('loyalty_transactions')->nullOnDelete();
            $table->string('status', 20)->default('issued');
            $table->foreignId('order_id')->nullable()->constrained('orders')->nullOnDelete();
            $table->timestamp('used_at')->nullable();
            $table->timestamps();
            $table->index(['customer_id', 'status']);
        });

        // E02.19 — stored bonus event programs.
        Schema::create('loyalty_bonus_programs', function (Blueprint $table) {
            $table->id();
            $table->string('code', 40)->unique();
            $table->string('name', 120);
            $table->unsignedInteger('points');
            $table->unsignedInteger('max_recipients')->nullable();
            $table->unsignedInteger('issued_count')->default(0);
            $table->timestamp('starts_at')->nullable();
            $table->timestamp('ends_at')->nullable();
            $table->string('status', 20)->default('draft');
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->index(['status', 'starts_at', 'ends_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('loyalty_bonus_programs');
        Schema::dropIfExists('loyalty_reward_redemptions');
        Schema::dropIfExists('loyalty_rewards');
        Schema::dropIfExists('loyalty_adjustment_requests');

        Schema::table('loyalty_transactions', function (Blueprint $table) {
            $table->dropIndex(['expires_at']);
            $table->dropConstrainedForeignId('approved_by');
            $table->dropConstrainedForeignId('order_id');
            $table->dropColumn('expires_at');
        });

        Schema::table('products', function (Blueprint $table) {
            $table->dropColumn('loyalty_excluded');
        });

        Schema::dropIfExists('loyalty_programs');
        Schema::dropIfExists('customer_consents');

        foreach (['customer_addresses', 'customer_loyalty', 'crm_interactions', 'loyalty_transactions'] as $tableName) {
            Schema::table($tableName, function (Blueprint $table) {
                $table->dropForeign(['customer_id']);
            });
            Schema::table($tableName, function (Blueprint $table) {
                $table->foreign('customer_id')->references('id')->on('customers')->cascadeOnDelete();
            });
        }

        Schema::table('customers', function (Blueprint $table) {
            $table->dropForeign(['merged_into_id']);
            $table->dropIndex(['phone']);
            $table->dropColumn('phone_verified_at');
            $table->string('email')->nullable(false)->change();
            $table->string('password')->nullable(false)->change();
        });
        Schema::table('customers', function (Blueprint $table) {
            $table->foreign('merged_into_id')->references('id')->on('customers')->nullOnDelete();
        });
    }
};
