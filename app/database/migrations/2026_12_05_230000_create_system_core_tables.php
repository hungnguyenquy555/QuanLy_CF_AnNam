<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('branches', function (Blueprint $table) {
            $table->id();
            $table->string('name', 120);
            $table->string('code', 30)->unique();
            $table->string('address', 255)->nullable();
            $table->string('phone', 30)->nullable();
            $table->boolean('active')->default(true);
            $table->timestamps();
        });
        Schema::create('role_permissions', function (Blueprint $table) {
            $table->id();
            $table->string('role', 20);
            $table->string('permission', 80);
            $table->boolean('allowed')->default(false);
            $table->timestamps();
            $table->unique(['role', 'permission']);
        });
        Schema::create('system_notifications', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->string('title', 160);
            $table->string('message', 500);
            $table->string('level', 20)->default('info');
            $table->string('link', 255)->nullable();
            $table->timestamp('read_at')->nullable();
            $table->timestamps();
            $table->index(['user_id', 'read_at']);
        });
        Schema::create('system_integrations', function (Blueprint $table) {
            $table->id();
            $table->string('kind', 40);
            $table->string('name', 120);
            $table->json('config')->nullable();
            $table->boolean('active')->default(false);
            $table->timestamp('last_synced_at')->nullable();
            $table->string('last_status', 80)->nullable();
            $table->text('last_error')->nullable();
            $table->timestamps();
            $table->unique(['kind', 'name']);
        });
        Schema::create('document_records', function (Blueprint $table) {
            $table->id();
            $table->string('kind', 30);
            $table->string('title', 160);
            $table->string('file_path', 255);
            $table->string('mime_type', 100)->nullable();
            $table->string('status', 20)->default('pending');
            $table->text('extracted_text')->nullable();
            $table->json('structured_data')->nullable();
            $table->text('review_note')->nullable();
            $table->foreignId('uploaded_by')->constrained('users');
            $table->foreignId('reviewed_by')->nullable()->constrained('users');
            $table->timestamp('reviewed_at')->nullable();
            $table->timestamps();
        });
        Schema::create('ai_insights', function (Blueprint $table) {
            $table->id();
            $table->string('kind', 40);
            $table->text('input_summary');
            $table->text('output');
            $table->string('source', 30)->default('rules');
            $table->foreignId('created_by')->constrained('users');
            $table->timestamps();
        });
        $permissions = [
            'cashier' => ['orders.view', 'orders.pay', 'orders.discount', 'orders.refund', 'kitchen.operate', 'reports.view', 'audit.view'],
            'barista' => ['orders.view', 'kitchen.operate'],
        ];
        foreach ($permissions as $role => $allowed) {
            foreach (['orders.view', 'orders.pay', 'orders.discount', 'orders.refund', 'kitchen.operate', 'inventory.manage', 'reports.view', 'users.manage', 'settings.manage', 'audit.view'] as $permission) {
                DB::table('role_permissions')->insert([
                    'role' => $role,
                    'permission' => $permission,
                    'allowed' => in_array($permission, $allowed, true),
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
            }
        }
    }

    public function down(): void
    {
        foreach (['ai_insights', 'document_records', 'system_integrations', 'system_notifications', 'role_permissions', 'branches'] as $table) {
            Schema::dropIfExists($table);
        }
    }
};
