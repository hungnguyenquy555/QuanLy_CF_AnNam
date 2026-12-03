<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Free drink options (sugar, ice, hot/cold): one choice per group, attached per product.
     */
    public function up(): void
    {
        Schema::create('option_groups', function (Blueprint $table) {
            $table->id();
            $table->string('name', 60)->unique();
            $table->unsignedInteger('sort_order')->default(0);
            $table->timestamps();
        });
        Schema::create('option_values', function (Blueprint $table) {
            $table->id();
            $table->foreignId('option_group_id')->constrained()->cascadeOnDelete();
            $table->string('name', 40);
            $table->boolean('is_default')->default(false);
            $table->boolean('available')->default(true);
            $table->unsignedInteger('sort_order')->default(0);
            $table->timestamps();
            $table->unique(['option_group_id', 'name']);
        });
        Schema::create('product_option_groups', function (Blueprint $table) {
            $table->foreignId('product_id')->constrained()->cascadeOnDelete();
            $table->foreignId('option_group_id')->constrained()->cascadeOnDelete();
            $table->primary(['product_id', 'option_group_id']);
        });
        Schema::table('order_items', function (Blueprint $table) {
            $table->json('option_value_ids')->nullable()->after('toppings_snapshot');
            $table->json('options_snapshot')->nullable()->after('option_value_ids');
        });

        $defaults = [
            'Nhiệt độ' => ['Lạnh', 'Nóng'],
            'Đường' => ['100% đường', '70% đường', '50% đường', '30% đường', 'Không đường'],
            'Đá' => ['Đá bình thường', 'Ít đá', 'Không đá', 'Đá riêng'],
        ];
        $groupOrder = 0;
        foreach ($defaults as $groupName => $values) {
            $groupId = DB::table('option_groups')->insertGetId(['name' => $groupName, 'sort_order' => $groupOrder++, 'created_at' => now(), 'updated_at' => now()]);
            foreach ($values as $index => $valueName) {
                DB::table('option_values')->insert([
                    'option_group_id' => $groupId, 'name' => $valueName, 'is_default' => $index === 0, 'sort_order' => $index,
                    'created_at' => now(), 'updated_at' => now(),
                ]);
            }
        }
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('order_items', function (Blueprint $table) {
            $table->dropColumn(['option_value_ids', 'options_snapshot']);
        });
        Schema::dropIfExists('product_option_groups');
        Schema::dropIfExists('option_values');
        Schema::dropIfExists('option_groups');
    }
};
