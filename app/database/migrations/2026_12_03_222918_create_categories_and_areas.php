<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Menu categories and seating areas become managed records; products get a photo.
     * The old name columns stay as a cached label kept in sync by the app.
     */
    public function up(): void
    {
        Schema::create('categories', function (Blueprint $table) {
            $table->id();
            $table->string('name', 80)->unique();
            $table->string('icon', 16)->nullable();
            $table->unsignedInteger('sort_order')->default(0);
            $table->timestamps();
        });
        Schema::create('areas', function (Blueprint $table) {
            $table->id();
            $table->string('name', 80)->unique();
            $table->string('description', 160)->nullable();
            $table->unsignedInteger('sort_order')->default(0);
            $table->timestamps();
        });
        Schema::table('products', function (Blueprint $table) {
            $table->foreignId('category_id')->nullable()->after('category')->constrained()->nullOnDelete();
            $table->string('image_path', 255)->nullable()->after('description');
        });
        Schema::table('cafe_tables', function (Blueprint $table) {
            $table->foreignId('area_id')->nullable()->after('area')->constrained()->nullOnDelete();
        });

        $categoryOrder = DB::table('products')->whereNotNull('category')->groupBy('category')
            ->selectRaw('category, min(sort_order) as first_position')->orderBy('first_position')->orderBy('category')->pluck('category');
        foreach ($categoryOrder->values() as $position => $name) {
            $id = DB::table('categories')->insertGetId(['name' => $name, 'sort_order' => $position + 1, 'created_at' => now(), 'updated_at' => now()]);
            DB::table('products')->where('category', $name)->update(['category_id' => $id]);
        }
        $areaNames = DB::table('cafe_tables')->whereNotNull('area')->where('area', '!=', '')->distinct()->orderBy('area')->pluck('area');
        foreach ($areaNames->values() as $position => $name) {
            $id = DB::table('areas')->insertGetId(['name' => $name, 'sort_order' => $position + 1, 'created_at' => now(), 'updated_at' => now()]);
            DB::table('cafe_tables')->where('area', $name)->update(['area_id' => $id]);
        }

        $photos = config('menu_photos.photos', []);
        foreach (config('menu_photos.products', []) as $productName => $photoKey) {
            $file = $photos[$photoKey]['file'] ?? null;
            if ($file) {
                $thumb = 'menu-images/thumbs/'.pathinfo($file, PATHINFO_FILENAME).'.jpg';
                DB::table('products')->where('name', $productName)->whereNull('image_path')
                    ->update(['image_path' => file_exists(public_path($thumb)) ? $thumb : $file]);
            }
        }
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('cafe_tables', function (Blueprint $table) {
            $table->dropConstrainedForeignId('area_id');
        });
        Schema::table('products', function (Blueprint $table) {
            $table->dropConstrainedForeignId('category_id');
            $table->dropColumn('image_path');
        });
        Schema::dropIfExists('areas');
        Schema::dropIfExists('categories');
    }
};
