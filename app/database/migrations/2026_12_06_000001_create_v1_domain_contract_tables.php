<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Phase 0 Contract Migration (SRS Section 7 & BR-01..BR-06).
 * Additive-only schema extensions and new domain tables so all existing 108 tests remain green
 * while providing complete schema coverage for all 54 modules (A01..F10).
 *
 * Money: integer VND (BIGINT).
 * Quantities: milli-units (BIGINT, exact 1/1000 of base unit) paired with DECIMAL(12,3) support.
 */
return new class extends Migration
{
    public function up(): void
    {
        // 1. Shared technical reliability tables (BR-06, F04, F09)
        Schema::create('idempotency_records', function (Blueprint $table) {
            $table->id();
            $table->string('scope', 60);
            $table->string('idempotency_key', 100);
            $table->string('actor_guard', 20)->default('web');
            $table->unsignedBigInteger('actor_id')->nullable();
            $table->string('payload_hash', 64);
            $table->string('resource_type', 60)->nullable();
            $table->unsignedBigInteger('resource_id')->nullable();
            $table->unsignedSmallInteger('status_code')->default(200);
            $table->json('response_payload')->nullable();
            $table->timestamp('expires_at')->nullable();
            $table->timestamps();
            $table->unique(['scope', 'idempotency_key']);
            $table->index(['expires_at']);
        });

        Schema::create('outbox_events', function (Blueprint $table) {
            $table->id();
            $table->uuid('event_uuid')->unique();
            $table->string('event_type', 80);
            $table->string('aggregate_type', 60);
            $table->unsignedBigInteger('aggregate_id');
            $table->unsignedBigInteger('branch_id')->nullable();
            $table->json('payload');
            $table->string('status', 20)->default('pending');
            $table->unsignedSmallInteger('attempts')->default(0);
            $table->timestamp('available_at')->nullable();
            $table->timestamp('processed_at')->nullable();
            $table->text('last_error')->nullable();
            $table->timestamps();
            $table->index(['status', 'available_at']);
            $table->index(['aggregate_type', 'aggregate_id']);
        });

        Schema::create('document_sequences', function (Blueprint $table) {
            $table->id();
            $table->string('prefix', 20);
            $table->unsignedBigInteger('branch_id')->default(0);
            $table->string('period', 20)->default('global');
            $table->unsignedBigInteger('current_number')->default(0);
            $table->timestamps();
            $table->unique(['prefix', 'branch_id', 'period']);
        });

        Schema::table('audit_logs', function (Blueprint $table) {
            $table->unsignedBigInteger('branch_id')->nullable();
            $table->string('request_id', 64)->nullable();
            $table->string('ip_address', 45)->nullable();
            $table->string('reason', 255)->nullable();
            $table->json('before_snapshot')->nullable();
            $table->json('after_snapshot')->nullable();
            $table->index(['action', 'created_at']);
        });

        // 2. Organization, Branches, Auth & RBAC, Security/Backup (F01, F02, F05, F07, F08)
        Schema::table('branches', function (Blueprint $table) {
            $table->string('timezone', 60)->default('Asia/Ho_Chi_Minh');
            $table->boolean('is_default')->default(false);
            $table->string('email', 160)->nullable();
            $table->json('opening_hours')->nullable();
            $table->unsignedBigInteger('manager_id')->nullable();
        });

        if (! DB::table('branches')->exists()) {
            DB::table('branches')->insert([
                'name' => 'An Nam Cafe - Cơ sở chính',
                'code' => 'MAIN',
                'timezone' => 'Asia/Ho_Chi_Minh',
                'active' => true,
                'is_default' => true,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }

        Schema::create('roles', function (Blueprint $table) {
            $table->id();
            $table->string('code', 30)->unique();
            $table->string('name', 80);
            $table->string('description', 255)->nullable();
            $table->boolean('active')->default(true);
            $table->boolean('is_system')->default(false);
            $table->timestamps();
        });

        foreach ([
            ['code' => 'owner', 'name' => 'Chủ quán', 'is_system' => true],
            ['code' => 'manager', 'name' => 'Quản lý', 'is_system' => true],
            ['code' => 'cashier', 'name' => 'Thu ngân', 'is_system' => true],
            ['code' => 'waiter', 'name' => 'Phục vụ', 'is_system' => true],
            ['code' => 'barista', 'name' => 'Pha chế', 'is_system' => true],
            ['code' => 'warehouse', 'name' => 'Thủ kho', 'is_system' => true],
            ['code' => 'accountant', 'name' => 'Kế toán', 'is_system' => true],
            ['code' => 'marketing', 'name' => 'Marketing / CMS', 'is_system' => true],
        ] as $role) {
            DB::table('roles')->insert($role + ['active' => true, 'created_at' => now(), 'updated_at' => now()]);
        }

        Schema::create('user_roles', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('role_code', 30);
            $table->foreignId('branch_id')->nullable()->constrained('branches')->nullOnDelete();
            $table->foreignId('assigned_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->unique(['user_id', 'role_code', 'branch_id']);
        });

        Schema::table('users', function (Blueprint $table) {
            $table->foreignId('branch_id')->nullable()->constrained('branches')->nullOnDelete();
            $table->string('phone', 25)->nullable();
            $table->string('avatar_path', 255)->nullable();
            $table->unsignedSmallInteger('failed_login_count')->default(0);
            $table->timestamp('locked_until')->nullable();
            $table->timestamp('last_login_at')->nullable();
        });

        Schema::create('backup_runs', function (Blueprint $table) {
            $table->id();
            $table->string('kind', 20)->default('manual');
            $table->string('status', 20)->default('succeeded');
            $table->string('file_path', 255)->nullable();
            $table->string('offsite_path', 255)->nullable();
            $table->unsignedBigInteger('size_bytes')->default(0);
            $table->string('checksum', 64)->nullable();
            $table->timestamp('verified_at')->nullable();
            $table->timestamp('restored_test_at')->nullable();
            $table->text('error_message')->nullable();
            $table->foreignId('triggered_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });

        Schema::create('privacy_requests', function (Blueprint $table) {
            $table->id();
            $table->foreignId('customer_id')->nullable()->constrained()->nullOnDelete();
            $table->string('kind', 20);
            $table->string('status', 20)->default('pending');
            $table->string('reason', 255)->nullable();
            $table->json('payload')->nullable();
            $table->foreignId('handled_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('handled_at')->nullable();
            $table->timestamps();
        });

        // 3. Website, Cart, Customer Addresses, CMS & SEO (A01..A09, E07, E08)
        Schema::create('carts', function (Blueprint $table) {
            $table->id();
            $table->string('cart_token', 64)->unique();
            $table->foreignId('customer_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('branch_id')->nullable()->constrained('branches')->nullOnDelete();
            $table->string('channel', 20)->default('dine_in');
            $table->string('voucher_code', 40)->nullable();
            $table->string('note', 255)->nullable();
            $table->timestamp('expires_at')->nullable();
            $table->timestamps();
            $table->index(['customer_id', 'channel']);
        });

        Schema::create('cart_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('cart_id')->constrained('carts')->cascadeOnDelete();
            $table->foreignId('product_id')->constrained()->cascadeOnDelete();
            $table->foreignId('product_size_id')->nullable()->constrained('product_sizes')->nullOnDelete();
            $table->json('topping_ids')->nullable();
            $table->json('option_value_ids')->nullable();
            $table->unsignedInteger('quantity')->default(1);
            $table->unsignedBigInteger('unit_price_estimate')->default(0);
            $table->string('note', 300)->nullable();
            $table->timestamps();
        });

        Schema::create('customer_addresses', function (Blueprint $table) {
            $table->id();
            $table->foreignId('customer_id')->constrained()->cascadeOnDelete();
            $table->string('label', 60)->nullable();
            $table->string('recipient_name', 80);
            $table->string('phone', 25);
            $table->string('address_line', 255);
            $table->string('ward', 80)->nullable();
            $table->string('district', 80)->nullable();
            $table->string('city', 80)->nullable();
            $table->string('note', 255)->nullable();
            $table->boolean('is_default')->default(false);
            $table->timestamps();
        });

        Schema::create('cms_banners', function (Blueprint $table) {
            $table->id();
            $table->string('title', 160);
            $table->string('subtitle', 255)->nullable();
            $table->string('image_desktop', 255);
            $table->string('image_mobile', 255)->nullable();
            $table->string('cta_label', 80)->nullable();
            $table->string('cta_url', 255)->nullable();
            $table->unsignedInteger('sort_order')->default(0);
            $table->boolean('active')->default(true);
            $table->timestamp('starts_at')->nullable();
            $table->timestamp('ends_at')->nullable();
            $table->timestamps();
        });

        Schema::create('cms_pages', function (Blueprint $table) {
            $table->id();
            $table->string('slug', 160)->unique();
            $table->string('title', 160);
            $table->string('kind', 30)->default('page');
            $table->string('status', 20)->default('draft');
            $table->text('draft_body')->nullable();
            $table->text('published_body')->nullable();
            $table->string('meta_title', 160)->nullable();
            $table->string('meta_description', 300)->nullable();
            $table->string('og_image', 255)->nullable();
            $table->unsignedInteger('current_version')->default(1);
            $table->timestamp('scheduled_at')->nullable();
            $table->timestamp('published_at')->nullable();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });

        Schema::create('cms_page_versions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('cms_page_id')->constrained('cms_pages')->cascadeOnDelete();
            $table->unsignedInteger('version');
            $table->string('title', 160);
            $table->text('body')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->unique(['cms_page_id', 'version']);
        });

        Schema::create('seo_redirects', function (Blueprint $table) {
            $table->id();
            $table->string('from_path', 255)->unique();
            $table->string('to_path', 255);
            $table->unsignedSmallInteger('status_code')->default(301);
            $table->boolean('active')->default(true);
            $table->timestamps();
        });

        Schema::create('analytics_events', function (Blueprint $table) {
            $table->id();
            $table->string('event_name', 60);
            $table->string('session_hash', 64)->nullable();
            $table->string('path', 255)->nullable();
            $table->string('referrer', 255)->nullable();
            $table->string('utm_source', 80)->nullable();
            $table->foreignId('product_id')->nullable()->constrained()->nullOnDelete();
            $table->boolean('consent_given')->default(false);
            $table->timestamps();
            $table->index(['event_name', 'created_at']);
        });

        // 4. Catalog, Modifiers, Combos & HR/Payroll (D01..D07)
        Schema::table('categories', function (Blueprint $table) {
            $table->string('code', 40)->nullable()->unique();
            $table->string('slug', 120)->nullable()->unique();
            $table->foreignId('parent_id')->nullable()->constrained('categories')->nullOnDelete();
            $table->string('description', 255)->nullable();
            $table->string('image_path', 255)->nullable();
            $table->string('image_alt', 160)->nullable();
            $table->boolean('active')->default(true);
            $table->boolean('is_featured')->default(false);
            $table->json('channels')->nullable();
        });

        Schema::table('products', function (Blueprint $table) {
            $table->string('sku', 40)->nullable()->unique();
            $table->string('short_description', 255)->nullable();
            $table->date('season_start')->nullable();
            $table->date('season_end')->nullable();
            $table->json('sale_hours')->nullable();
            $table->string('sold_out_reason', 255)->nullable();
            $table->string('station_code', 30)->nullable();
            $table->json('channel_prices')->nullable();
            $table->json('branch_prices')->nullable();
            $table->json('related_product_ids')->nullable();
            $table->timestamp('discontinued_at')->nullable();
        });

        Schema::create('product_images', function (Blueprint $table) {
            $table->id();
            $table->foreignId('product_id')->constrained()->cascadeOnDelete();
            $table->string('path', 255);
            $table->string('alt_text', 160)->nullable();
            $table->unsignedInteger('sort_order')->default(0);
            $table->timestamps();
        });

        Schema::create('product_price_histories', function (Blueprint $table) {
            $table->id();
            $table->foreignId('product_id')->constrained()->cascadeOnDelete();
            $table->foreignId('product_size_id')->nullable()->constrained('product_sizes')->nullOnDelete();
            $table->unsignedBigInteger('old_price');
            $table->unsignedBigInteger('new_price');
            $table->string('reason', 255)->nullable();
            $table->foreignId('changed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('effective_at')->nullable();
            $table->timestamps();
        });

        Schema::table('option_groups', function (Blueprint $table) {
            $table->string('code', 40)->nullable();
            $table->boolean('required')->default(false);
            $table->unsignedSmallInteger('min_select')->default(0);
            $table->unsignedSmallInteger('max_select')->default(1);
        });

        Schema::table('option_values', function (Blueprint $table) {
            $table->unsignedBigInteger('price_delta')->default(0);
            $table->foreignId('ingredient_id')->nullable()->constrained('ingredients')->nullOnDelete();
            $table->bigInteger('quantity_milli')->default(0);
        });

        Schema::table('product_toppings', function (Blueprint $table) {
            $table->string('code', 40)->nullable();
            $table->unsignedSmallInteger('max_quantity')->default(5);
        });

        Schema::table('combo_deals', function (Blueprint $table) {
            $table->string('code', 40)->nullable()->unique();
            $table->timestamp('starts_at')->nullable();
            $table->timestamp('ends_at')->nullable();
            $table->json('channels')->nullable();
            $table->json('choice_groups')->nullable();
            $table->unsignedInteger('version')->default(1);
        });

        Schema::create('employees', function (Blueprint $table) {
            $table->id();
            $table->string('code', 30)->unique();
            $table->foreignId('user_id')->nullable()->unique()->constrained('users')->nullOnDelete();
            $table->foreignId('branch_id')->nullable()->constrained('branches')->nullOnDelete();
            $table->string('full_name', 120);
            $table->string('phone', 25)->nullable();
            $table->string('email', 160)->nullable();
            $table->string('avatar_path', 255)->nullable();
            $table->date('hire_date')->nullable();
            $table->date('resigned_at')->nullable();
            $table->string('position', 80)->nullable();
            $table->string('department', 60)->nullable();
            $table->string('employment_type', 30)->default('full_time');
            $table->unsignedBigInteger('hourly_rate')->default(0);
            $table->unsignedBigInteger('shift_rate')->default(0);
            $table->unsignedBigInteger('monthly_salary')->default(0);
            $table->text('contract_note')->nullable();
            $table->string('status', 20)->default('active');
            $table->timestamps();
        });

        Schema::create('work_shifts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('branch_id')->nullable()->constrained('branches')->nullOnDelete();
            $table->string('code', 30)->unique();
            $table->string('name', 80);
            $table->string('start_time', 5);
            $table->string('end_time', 5);
            $table->boolean('overnight')->default(false);
            $table->unsignedSmallInteger('break_minutes')->default(0);
            $table->boolean('active')->default(true);
            $table->timestamps();
        });

        Schema::create('work_schedules', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->foreignId('work_shift_id')->constrained('work_shifts')->cascadeOnDelete();
            $table->foreignId('branch_id')->nullable()->constrained('branches')->nullOnDelete();
            $table->date('work_date');
            $table->string('status', 20)->default('scheduled');
            $table->string('note', 255)->nullable();
            $table->timestamps();
            $table->unique(['user_id', 'work_shift_id', 'work_date']);
        });

        Schema::create('leave_requests', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->string('kind', 30)->default('leave');
            $table->date('start_date');
            $table->date('end_date');
            $table->foreignId('swap_with_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('reason', 255)->nullable();
            $table->string('status', 20)->default('pending');
            $table->foreignId('approved_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('approved_at')->nullable();
            $table->timestamps();
        });

        Schema::create('attendance_adjustments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('attendance_record_id')->constrained('attendance_records')->cascadeOnDelete();
            $table->foreignId('requested_by')->constrained('users');
            $table->timestamp('proposed_check_in_at')->nullable();
            $table->timestamp('proposed_check_out_at')->nullable();
            $table->unsignedInteger('proposed_minutes')->default(0);
            $table->string('reason', 255);
            $table->string('status', 20)->default('pending');
            $table->foreignId('approved_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('approved_at')->nullable();
            $table->timestamps();
        });

        Schema::create('payroll_runs', function (Blueprint $table) {
            $table->id();
            $table->string('period', 7);
            $table->foreignId('branch_id')->nullable()->constrained('branches')->nullOnDelete();
            $table->string('status', 20)->default('draft');
            $table->unsignedBigInteger('total_gross')->default(0);
            $table->unsignedBigInteger('total_net')->default(0);
            $table->unsignedBigInteger('total_paid')->default(0);
            $table->json('snapshot')->nullable();
            $table->foreignId('created_by')->constrained('users');
            $table->foreignId('approved_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('approved_at')->nullable();
            $table->timestamp('locked_at')->nullable();
            $table->timestamps();
            $table->unique(['period', 'branch_id']);
        });

        Schema::create('payroll_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('payroll_run_id')->constrained('payroll_runs')->cascadeOnDelete();
            $table->foreignId('user_id')->constrained('users');
            $table->unsignedInteger('worked_minutes')->default(0);
            $table->unsignedInteger('overtime_minutes')->default(0);
            $table->unsignedBigInteger('base_amount')->default(0);
            $table->unsignedBigInteger('overtime_amount')->default(0);
            $table->unsignedBigInteger('allowance_amount')->default(0);
            $table->unsignedBigInteger('bonus_amount')->default(0);
            $table->unsignedBigInteger('tip_amount')->default(0);
            $table->unsignedBigInteger('deduction_amount')->default(0);
            $table->unsignedBigInteger('advance_amount')->default(0);
            $table->unsignedBigInteger('net_amount')->default(0);
            $table->unsignedBigInteger('paid_amount')->default(0);
            $table->string('note', 255)->nullable();
            $table->timestamps();
            $table->unique(['payroll_run_id', 'user_id']);
        });

        // 5. POS, Tables, Orders, Payments, Invoices & Cash Shifts (B01..B06, A05, C07)
        Schema::table('areas', function (Blueprint $table) {
            $table->string('code', 30)->nullable();
            $table->string('floor', 40)->nullable();
            $table->boolean('active')->default(true);
            $table->foreignId('branch_id')->nullable()->constrained('branches')->nullOnDelete();
        });

        Schema::table('cafe_tables', function (Blueprint $table) {
            $table->string('code', 30)->nullable();
            $table->integer('pos_x')->nullable();
            $table->integer('pos_y')->nullable();
            $table->string('lock_reason', 255)->nullable();
            $table->timestamp('locked_at')->nullable();
            $table->foreignId('branch_id')->nullable()->constrained('branches')->nullOnDelete();
        });

        Schema::table('table_sessions', function (Blueprint $table) {
            $table->foreignId('opened_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('closed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('session_token', 64)->nullable();
            $table->unsignedSmallInteger('guests_count')->nullable();
        });

        Schema::table('orders', function (Blueprint $table) {
            $table->string('order_code', 40)->nullable()->unique();
            $table->foreignId('branch_id')->nullable()->constrained('branches')->nullOnDelete();
            $table->foreignId('waiter_id')->nullable()->constrained('users')->nullOnDelete();
            $table->unsignedBigInteger('surcharge_amount')->default(0);
            $table->unsignedBigInteger('tax_amount')->default(0);
            $table->unsignedInteger('points_redeemed')->default(0);
            $table->unsignedBigInteger('points_discount')->default(0);
            $table->unsignedBigInteger('deposit_amount')->default(0);
            $table->unsignedInteger('version')->default(1);
            $table->string('note', 300)->nullable();
        });

        Schema::table('order_items', function (Blueprint $table) {
            $table->unsignedBigInteger('discount_allocated')->default(0);
            $table->unsignedInteger('recipe_version')->default(1);
            $table->unsignedBigInteger('cogs_amount')->default(0);
            $table->foreignId('started_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('started_at')->nullable();
            $table->timestamp('ready_at')->nullable();
            $table->foreignId('served_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('served_at')->nullable();
            $table->string('station_code', 30)->nullable();
            $table->smallInteger('priority')->default(0);
        });

        Schema::create('order_status_histories', function (Blueprint $table) {
            $table->id();
            $table->foreignId('order_id')->constrained('orders')->cascadeOnDelete();
            $table->foreignId('order_item_id')->nullable()->constrained('order_items')->nullOnDelete();
            $table->foreignId('actor_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('action', 60);
            $table->string('from_status', 30)->nullable();
            $table->string('to_status', 30)->nullable();
            $table->string('reason', 255)->nullable();
            $table->json('snapshot')->nullable();
            $table->timestamps();
            $table->index(['order_id', 'created_at']);
        });

        Schema::table('payments', function (Blueprint $table) {
            $table->timestamp('reconciled_at')->nullable();
            $table->foreignId('reconciled_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('reconcile_status', 20)->nullable();
            $table->foreignId('reservation_id')->nullable()->constrained('reservations')->nullOnDelete();
        });

        Schema::table('refunds', function (Blueprint $table) {
            $table->foreignId('approved_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('status', 20)->default('succeeded');
            $table->foreignId('order_item_id')->nullable()->constrained('order_items')->nullOnDelete();
        });

        Schema::create('invoices', function (Blueprint $table) {
            $table->id();
            $table->string('invoice_code', 40)->unique();
            $table->foreignId('order_id')->constrained('orders')->cascadeOnDelete();
            $table->foreignId('branch_id')->nullable()->constrained('branches')->nullOnDelete();
            $table->string('status', 20)->default('issued');
            $table->string('einvoice_provider', 40)->nullable();
            $table->string('einvoice_ref', 80)->nullable();
            $table->string('einvoice_status', 30)->nullable();
            $table->foreignId('adjusted_from_id')->nullable()->constrained('invoices')->nullOnDelete();
            $table->string('emailed_to', 160)->nullable();
            $table->timestamp('emailed_at')->nullable();
            $table->json('payload_snapshot');
            $table->foreignId('issued_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('issued_at')->nullable();
            $table->timestamps();
            $table->index(['order_id', 'status']);
        });

        Schema::create('print_jobs', function (Blueprint $table) {
            $table->id();
            $table->string('job_key', 80)->unique();
            $table->string('printer_name', 80)->default('default');
            $table->string('job_type', 30);
            $table->string('reference_type', 40);
            $table->unsignedBigInteger('reference_id');
            $table->unsignedSmallInteger('paper_mm')->default(80);
            $table->string('status', 20)->default('queued');
            $table->unsignedSmallInteger('attempts')->default(0);
            $table->text('last_error')->nullable();
            $table->json('payload')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->index(['status', 'job_type']);
        });

        Schema::table('cash_shifts', function (Blueprint $table) {
            $table->foreignId('branch_id')->nullable()->constrained('branches')->nullOnDelete();
            $table->string('register_name', 60)->default('Két chính');
            $table->foreignId('handover_to')->nullable()->constrained('users')->nullOnDelete();
            $table->unsignedBigInteger('handover_amount')->default(0);
            $table->foreignId('approved_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('approved_at')->nullable();
            $table->string('approval_note', 255)->nullable();
        });

        Schema::create('cash_shift_adjustments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('cash_shift_id')->constrained('cash_shifts')->cascadeOnDelete();
            $table->bigInteger('amount_delta');
            $table->string('reason', 255);
            $table->string('status', 20)->default('approved');
            $table->foreignId('requested_by')->constrained('users');
            $table->foreignId('approved_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('approved_at')->nullable();
            $table->timestamps();
        });

        Schema::table('reservations', function (Blueprint $table) {
            $table->unsignedBigInteger('deposit_required')->default(0);
            $table->unsignedBigInteger('deposit_paid')->default(0);
            $table->timestamp('checked_in_at')->nullable();
            $table->timestamp('no_show_at')->nullable();
            $table->timestamp('reminded_at')->nullable();
            $table->foreignId('branch_id')->nullable()->constrained('branches')->nullOnDelete();
        });

        // 6. Operations: KDS, Ingredients, BOM, Stocktakes & Purchasing (C01..C06)
        Schema::create('kitchen_stations', function (Blueprint $table) {
            $table->id();
            $table->string('code', 30)->unique();
            $table->string('name', 80);
            $table->foreignId('branch_id')->nullable()->constrained('branches')->nullOnDelete();
            $table->unsignedSmallInteger('sla_minutes')->default(10);
            $table->boolean('active')->default(true);
            $table->timestamps();
        });

        Schema::create('kitchen_events', function (Blueprint $table) {
            $table->id();
            $table->foreignId('order_item_id')->constrained('order_items')->cascadeOnDelete();
            $table->foreignId('actor_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('event_type', 40);
            $table->string('reason', 255)->nullable();
            $table->unsignedInteger('duration_seconds')->nullable();
            $table->timestamps();
            $table->index(['order_item_id', 'event_type']);
        });

        Schema::table('ingredients', function (Blueprint $table) {
            $table->bigInteger('max_stock_milli')->nullable();
            $table->decimal('stock_decimal', 12, 3)->default(0);
            $table->string('storage_location', 80)->nullable();
            $table->string('storage_condition', 160)->nullable();
            $table->string('image_path', 255)->nullable();
            $table->boolean('is_packaging')->default(false);
            $table->boolean('is_semi_finished')->default(false);
            $table->unsignedInteger('shelf_life_days')->nullable();
        });

        Schema::table('warehouses', function (Blueprint $table) {
            $table->string('code', 30)->nullable()->unique();
            $table->foreignId('branch_id')->nullable()->constrained('branches')->nullOnDelete();
            $table->boolean('is_default')->default(false);
        });

        Schema::table('product_recipes', function (Blueprint $table) {
            $table->decimal('quantity_decimal', 12, 3)->default(0);
            $table->decimal('waste_percent', 5, 2)->default(0);
            $table->text('instructions')->nullable();
            $table->unsignedInteger('sla_seconds')->nullable();
            $table->string('media_path', 255)->nullable();
        });

        Schema::create('stocktakes', function (Blueprint $table) {
            $table->id();
            $table->string('code', 40)->unique();
            $table->foreignId('warehouse_id')->constrained('warehouses');
            $table->string('kind', 20)->default('periodic');
            $table->string('status', 20)->default('draft');
            $table->string('reason', 255)->nullable();
            $table->uuid('request_key')->unique();
            $table->foreignId('created_by')->constrained('users');
            $table->foreignId('approved_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('approved_at')->nullable();
            $table->timestamp('posted_at')->nullable();
            $table->timestamps();
        });

        Schema::create('stocktake_lines', function (Blueprint $table) {
            $table->id();
            $table->foreignId('stocktake_id')->constrained('stocktakes')->cascadeOnDelete();
            $table->foreignId('ingredient_id')->constrained('ingredients');
            $table->bigInteger('system_milli');
            $table->bigInteger('counted_milli');
            $table->bigInteger('delta_milli');
            $table->bigInteger('value_delta')->default(0);
            $table->string('note', 255)->nullable();
            $table->timestamps();
            $table->unique(['stocktake_id', 'ingredient_id']);
        });

        Schema::create('waste_classifications', function (Blueprint $table) {
            $table->id();
            $table->foreignId('order_item_id')->nullable()->constrained('order_items')->nullOnDelete();
            $table->foreignId('ingredient_id')->nullable()->constrained('ingredients')->nullOnDelete();
            $table->foreignId('stock_movement_id')->nullable()->constrained('stock_movements')->nullOnDelete();
            $table->string('kind', 30);
            $table->bigInteger('quantity_milli')->default(0);
            $table->unsignedBigInteger('cost_amount')->default(0);
            $table->string('reason', 255);
            $table->string('source_key', 100)->unique();
            $table->foreignId('recorded_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });

        Schema::create('purchase_requests', function (Blueprint $table) {
            $table->id();
            $table->string('code', 40)->unique();
            $table->foreignId('ingredient_id')->constrained('ingredients');
            $table->unsignedBigInteger('quantity_milli');
            $table->string('reason', 255)->nullable();
            $table->string('status', 20)->default('pending');
            $table->foreignId('requested_by')->constrained('users');
            $table->foreignId('approved_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });

        Schema::create('supplier_evaluations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('supplier_id')->constrained('suppliers')->cascadeOnDelete();
            $table->unsignedTinyInteger('rating');
            $table->unsignedSmallInteger('late_deliveries')->default(0);
            $table->unsignedSmallInteger('defect_count')->default(0);
            $table->text('comment')->nullable();
            $table->foreignId('evaluated_by')->constrained('users');
            $table->timestamps();
        });

        Schema::table('purchase_orders', function (Blueprint $table) {
            $table->string('code', 40)->nullable()->unique();
            $table->foreignId('approved_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('approved_at')->nullable();
            $table->unsignedBigInteger('discount_amount')->default(0);
            $table->unsignedBigInteger('shipping_cost')->default(0);
            $table->foreignId('branch_id')->nullable()->constrained('branches')->nullOnDelete();
        });

        // 7. Finance, Cashbook, Debts & Assets (D08..D11)
        Schema::create('finance_categories', function (Blueprint $table) {
            $table->id();
            $table->string('code', 40)->unique();
            $table->string('name', 120);
            $table->string('direction', 10);
            $table->string('nature', 30)->default('operating');
            $table->boolean('active')->default(true);
            $table->timestamps();
        });

        Schema::create('finance_accounts', function (Blueprint $table) {
            $table->id();
            $table->string('code', 30)->unique();
            $table->string('name', 120);
            $table->string('kind', 20);
            $table->string('bank_name', 80)->nullable();
            $table->string('account_number_masked', 40)->nullable();
            $table->bigInteger('opening_balance')->default(0);
            $table->unsignedBigInteger('low_balance_threshold')->default(0);
            $table->foreignId('branch_id')->nullable()->constrained('branches')->nullOnDelete();
            $table->boolean('active')->default(true);
            $table->timestamps();
        });

        Schema::create('debt_payments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('business_debt_id')->constrained('business_debts')->cascadeOnDelete();
            $table->unsignedBigInteger('amount');
            $table->string('method', 20)->default('cash');
            $table->string('source_key', 100)->unique();
            $table->string('note', 255)->nullable();
            $table->foreignId('paid_by')->constrained('users');
            $table->timestamps();
        });

        Schema::create('asset_maintenances', function (Blueprint $table) {
            $table->id();
            $table->foreignId('business_asset_id')->constrained('business_assets')->cascadeOnDelete();
            $table->string('kind', 30)->default('maintenance');
            $table->date('scheduled_on')->nullable();
            $table->date('completed_on')->nullable();
            $table->unsignedBigInteger('cost')->default(0);
            $table->string('status', 20)->default('scheduled');
            $table->string('note', 255)->nullable();
            $table->foreignId('performed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });

        // 8. CRM, Loyalty, Promotions & Support Tickets (E01..E06)
        Schema::table('customers', function (Blueprint $table) {
            $table->string('code', 30)->nullable()->unique();
            $table->date('birthday')->nullable();
            $table->json('tags')->nullable();
            $table->text('notes')->nullable();
            $table->foreignId('merged_into_id')->nullable()->constrained('customers')->nullOnDelete();
        });

        Schema::create('membership_tiers', function (Blueprint $table) {
            $table->id();
            $table->string('code', 30)->unique();
            $table->string('name', 80);
            $table->unsignedInteger('min_points')->default(0);
            $table->unsignedBigInteger('min_spend')->default(0);
            $table->unsignedSmallInteger('discount_percent')->default(0);
            $table->json('benefits')->nullable();
            $table->unsignedSmallInteger('sort_order')->default(0);
            $table->boolean('active')->default(true);
            $table->timestamps();
        });

        Schema::create('promotions', function (Blueprint $table) {
            $table->id();
            $table->string('code', 40)->unique();
            $table->string('name', 120);
            $table->string('kind', 30);
            $table->unsignedBigInteger('value')->default(0);
            $table->unsignedBigInteger('max_discount')->nullable();
            $table->unsignedBigInteger('min_order')->default(0);
            $table->unsignedBigInteger('budget_limit')->nullable();
            $table->unsignedBigInteger('budget_used')->default(0);
            $table->unsignedInteger('usage_limit')->nullable();
            $table->unsignedInteger('usage_count')->default(0);
            $table->boolean('stackable')->default(false);
            $table->unsignedSmallInteger('priority')->default(10);
            $table->json('conditions')->nullable();
            $table->string('status', 20)->default('draft');
            $table->timestamp('starts_at')->nullable();
            $table->timestamp('ends_at')->nullable();
            $table->unsignedInteger('version')->default(1);
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });

        Schema::create('promotion_versions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('promotion_id')->constrained('promotions')->cascadeOnDelete();
            $table->unsignedInteger('version');
            $table->json('payload');
            $table->foreignId('changed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->unique(['promotion_id', 'version']);
        });

        Schema::table('marketing_vouchers', function (Blueprint $table) {
            $table->unsignedBigInteger('max_discount')->nullable();
            $table->foreignId('assigned_customer_id')->nullable()->constrained('customers')->nullOnDelete();
            $table->foreignId('assigned_segment_id')->nullable()->constrained('crm_segments')->nullOnDelete();
            $table->boolean('restore_on_cancel')->default(false);
        });

        Schema::table('reviews', function (Blueprint $table) {
            $table->text('reply_text')->nullable();
            $table->foreignId('replied_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('replied_at')->nullable();
            $table->string('hidden_reason', 255)->nullable();
        });

        Schema::create('support_tickets', function (Blueprint $table) {
            $table->id();
            $table->string('code', 20)->unique();
            $table->foreignId('customer_id')->nullable()->constrained('customers')->nullOnDelete();
            $table->foreignId('order_id')->nullable()->constrained('orders')->nullOnDelete();
            $table->string('category', 40)->default('service');
            $table->string('subject', 160);
            $table->text('description');
            $table->string('contact_name', 80)->nullable();
            $table->string('contact_phone', 25)->nullable();
            $table->string('status', 20)->default('new');
            $table->text('resolution')->nullable();
            $table->foreignId('assigned_to')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('due_at')->nullable();
            $table->timestamp('resolved_at')->nullable();
            $table->timestamps();
            $table->index(['status', 'category']);
        });
    }

    public function down(): void
    {
        foreach ([
            'support_tickets', 'promotion_versions', 'promotions', 'membership_tiers',
            'asset_maintenances', 'debt_payments', 'finance_accounts', 'finance_categories',
            'supplier_evaluations', 'purchase_requests', 'waste_classifications', 'stocktake_lines', 'stocktakes',
            'kitchen_events', 'kitchen_stations', 'cash_shift_adjustments', 'print_jobs', 'invoices',
            'order_status_histories', 'payroll_items', 'payroll_runs', 'attendance_adjustments',
            'leave_requests', 'work_schedules', 'work_shifts', 'employees',
            'product_price_histories', 'product_images',
            'analytics_events', 'seo_redirects', 'cms_page_versions', 'cms_pages', 'cms_banners',
            'customer_addresses', 'cart_items', 'carts', 'privacy_requests', 'backup_runs',
            'user_roles', 'roles', 'document_sequences', 'outbox_events', 'idempotency_records',
        ] as $table) {
            Schema::dropIfExists($table);
        }
    }
};
