<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Chief contract for D11 (docs/contract-requests/D11.md, 2026-12-07).
 * Asset register fields, warranty, per-asset depreciation and disposal facts as real columns;
 * maintenance rows keep their voucher link and can no longer be cascade-deleted with the asset (BR-04).
 * Money is integer VND (BR-02).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('business_assets', function (Blueprint $table) {
            $table->string('code', 30)->nullable()->unique()->after('id');
            $table->foreignId('branch_id')->nullable()->constrained('branches')->nullOnDelete();
            $table->string('model', 80)->nullable();
            $table->string('serial_number', 80)->nullable()->index();
            $table->string('location', 120)->nullable();
            $table->json('specs')->nullable();
            $table->string('device_code', 60)->nullable()->unique();
            $table->string('pos_station', 60)->nullable();
            $table->string('document_ref', 60)->nullable();
            $table->unsignedBigInteger('related_cost')->default(0);
            $table->date('in_service_on')->nullable();
            $table->foreignId('warranty_supplier_id')->nullable()->constrained('suppliers')->nullOnDelete();
            $table->date('warranty_until')->nullable()->index();
            $table->string('warranty_terms', 255)->nullable();
            $table->unsignedSmallInteger('maintenance_interval_days')->nullable();
            $table->string('depreciation_method', 20)->default('straight_line');
            $table->unsignedSmallInteger('useful_life_months')->nullable();
            $table->foreignId('depreciation_approved_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('depreciation_approved_at')->nullable();
            $table->date('disposed_on')->nullable();
            $table->unsignedBigInteger('disposal_book_value')->nullable();
            $table->unsignedBigInteger('disposal_proceeds')->nullable();
            $table->string('disposal_reason', 255)->nullable();
            $table->foreignId('disposed_by')->nullable()->constrained('users')->nullOnDelete();
        });

        // Existing rows get the code D11 already displays (TS-000001).
        DB::table('business_assets')->whereNull('code')->orderBy('id')->select('id')->get()
            ->each(fn (object $asset) => DB::table('business_assets')->where('id', $asset->id)
                ->update(['code' => 'TS-'.str_pad((string) $asset->id, 6, '0', STR_PAD_LEFT)]));

        Schema::table('asset_maintenances', function (Blueprint $table) {
            $table->dropForeign(['business_asset_id']);
        });
        Schema::table('asset_maintenances', function (Blueprint $table) {
            $table->foreign('business_asset_id')->references('id')->on('business_assets')->restrictOnDelete();
            $table->string('issue', 255)->nullable();
            $table->text('work_done')->nullable();
            $table->string('vendor_name', 120)->nullable();
            $table->foreignId('finance_voucher_id')->nullable()->unique()->constrained('finance_vouchers')->nullOnDelete();
            $table->string('cancel_reason', 255)->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('asset_maintenances', function (Blueprint $table) {
            $table->dropConstrainedForeignId('created_by');
            $table->dropUnique(['finance_voucher_id']);
            $table->dropConstrainedForeignId('finance_voucher_id');
            $table->dropColumn(['issue', 'work_done', 'vendor_name', 'cancel_reason']);
            $table->dropForeign(['business_asset_id']);
        });
        Schema::table('asset_maintenances', function (Blueprint $table) {
            $table->foreign('business_asset_id')->references('id')->on('business_assets')->cascadeOnDelete();
        });
        Schema::table('business_assets', function (Blueprint $table) {
            $table->dropUnique(['code']);
            $table->dropUnique(['device_code']);
            $table->dropIndex(['serial_number']);
            $table->dropIndex(['warranty_until']);
            foreach (['branch_id', 'warranty_supplier_id', 'depreciation_approved_by', 'disposed_by'] as $foreign) {
                $table->dropConstrainedForeignId($foreign);
            }
            $table->dropColumn([
                'code', 'model', 'serial_number', 'location', 'specs', 'device_code', 'pos_station', 'document_ref',
                'related_cost', 'in_service_on', 'warranty_until', 'warranty_terms', 'maintenance_interval_days',
                'depreciation_method', 'useful_life_months', 'depreciation_approved_at', 'disposed_on',
                'disposal_book_value', 'disposal_proceeds', 'disposal_reason',
            ]);
        });
    }
};
