<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Customer website (SRS part A): public product details, CMS posts and photos, customer accounts,
 * online pickup orders, table bookings, reviews and contact messages.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('products', function (Blueprint $table) {
            $table->boolean('is_featured')->default(false)->after('available');
            $table->date('new_until')->nullable()->after('is_featured');
            $table->string('ingredients', 500)->nullable()->after('description');
            $table->string('allergens', 255)->nullable()->after('ingredients');
        });

        Schema::create('customers', function (Blueprint $table) {
            $table->id();
            $table->string('name', 80);
            $table->string('email', 160)->unique();
            $table->string('phone', 20)->nullable();
            $table->string('password');
            $table->boolean('marketing_email')->default(false);
            $table->boolean('marketing_sms')->default(false);
            $table->timestamp('marketing_consent_at')->nullable();
            $table->timestamp('terms_accepted_at')->nullable();
            $table->timestamp('deletion_requested_at')->nullable();
            $table->rememberToken();
            $table->timestamps();
        });
        Schema::create('customer_password_reset_tokens', function (Blueprint $table) {
            $table->string('email')->primary();
            $table->string('token');
            $table->timestamp('created_at')->nullable();
        });
        Schema::create('customer_favorites', function (Blueprint $table) {
            $table->foreignId('customer_id')->constrained()->cascadeOnDelete();
            $table->foreignId('product_id')->constrained()->cascadeOnDelete();
            $table->timestamp('created_at')->nullable();
            $table->primary(['customer_id', 'product_id']);
        });

        Schema::table('orders', function (Blueprint $table) {
            $table->string('source', 20)->default('pos')->after('channel');
            $table->foreignId('customer_id')->nullable()->after('source')->constrained()->nullOnDelete();
            $table->string('contact_name', 80)->nullable()->after('customer_id');
            $table->string('contact_phone', 20)->nullable()->after('contact_name');
            $table->timestamp('pickup_at')->nullable()->after('pickup_number');
            $table->string('pay_method', 20)->nullable()->after('pickup_at');
            $table->string('tracking_token', 64)->nullable()->unique()->after('pay_method');
            // SQLite does not index foreign key columns by itself; the account page lists a customer's orders.
            $table->index('customer_id');
        });

        Schema::create('site_posts', function (Blueprint $table) {
            $table->id();
            $table->string('type', 20);
            $table->string('title', 160);
            $table->string('slug', 180)->unique();
            $table->string('category', 80)->nullable();
            $table->string('excerpt', 300)->nullable();
            $table->text('body')->nullable();
            $table->string('image_path', 255)->nullable();
            $table->string('author_name', 80)->nullable();
            $table->timestamp('event_starts_at')->nullable();
            $table->string('event_location', 160)->nullable();
            $table->timestamp('published_at')->nullable();
            $table->date('expires_on')->nullable();
            $table->unsignedInteger('sort_order')->default(0);
            $table->timestamps();
            $table->index(['type', 'published_at']);
        });
        Schema::create('site_photos', function (Blueprint $table) {
            $table->id();
            $table->string('group', 20);
            $table->string('path', 255);
            $table->string('caption', 160)->nullable();
            $table->unsignedInteger('sort_order')->default(0);
            $table->timestamps();
        });

        Schema::create('reservations', function (Blueprint $table) {
            $table->id();
            $table->string('code', 12)->unique();
            $table->foreignId('customer_id')->nullable()->constrained()->nullOnDelete();
            $table->string('name', 80);
            $table->string('phone', 20);
            $table->string('email', 160)->nullable();
            // dateTime, not timestamp: MySQL 5.7 would otherwise reset the first NOT NULL timestamp on every update.
            $table->dateTime('reserved_at');
            $table->unsignedSmallInteger('guests');
            $table->foreignId('area_id')->nullable()->constrained()->nullOnDelete();
            $table->string('note', 300)->nullable();
            $table->string('status', 20)->default('pending');
            $table->string('staff_note', 255)->nullable();
            $table->foreignId('handled_by')->nullable()->constrained('users');
            $table->timestamp('handled_at')->nullable();
            $table->timestamps();
            $table->index(['status', 'reserved_at']);
        });

        Schema::create('reviews', function (Blueprint $table) {
            $table->id();
            $table->string('kind', 20);
            $table->foreignId('product_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('order_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('customer_id')->nullable()->constrained()->nullOnDelete();
            $table->unsignedTinyInteger('rating');
            $table->string('comment', 1000)->nullable();
            $table->string('author_name', 80);
            $table->boolean('verified')->default(false);
            $table->string('status', 20)->default('pending');
            $table->foreignId('moderated_by')->nullable()->constrained('users');
            $table->timestamps();
            $table->index(['status', 'kind']);
        });

        Schema::create('contact_messages', function (Blueprint $table) {
            $table->id();
            $table->string('code', 12)->unique();
            $table->string('kind', 20);
            $table->string('name', 80);
            $table->string('email', 160)->nullable();
            $table->string('phone', 20)->nullable();
            $table->string('order_code', 40)->nullable();
            $table->text('message');
            $table->string('status', 20)->default('new');
            $table->foreignId('handled_by')->nullable()->constrained('users');
            $table->timestamp('handled_at')->nullable();
            $table->timestamps();
            $table->index(['status', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('contact_messages');
        Schema::dropIfExists('reviews');
        Schema::dropIfExists('reservations');
        Schema::dropIfExists('site_photos');
        Schema::dropIfExists('site_posts');
        Schema::table('orders', function (Blueprint $table) {
            $table->dropForeign(['customer_id']);
            $table->dropIndex(['customer_id']);
            $table->dropUnique(['tracking_token']);
            $table->dropColumn(['source', 'customer_id', 'contact_name', 'contact_phone', 'pickup_at', 'pay_method', 'tracking_token']);
        });
        Schema::dropIfExists('customer_favorites');
        Schema::dropIfExists('customer_password_reset_tokens');
        Schema::dropIfExists('customers');
        Schema::table('products', function (Blueprint $table) {
            $table->dropColumn(['is_featured', 'new_until', 'ingredients', 'allergens']);
        });
    }
};
