<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Columns the counter, kitchen, report, stock and history screens search by on every page load.
     *
     * @var array<string, list<list<string>>>
     */
    private const INDEXES = [
        'orders' => [['status', 'completed_at'], ['created_at']],
        'order_batches' => [['order_id', 'status']],
        'order_items' => [['order_batch_id', 'status'], ['product_id', 'status']],
        'payments' => [['order_id', 'status'], ['status', 'created_at'], ['cash_shift_id']],
        'stock_movements' => [['ingredient_id', 'created_at'], ['order_item_id']],
        'audit_logs' => [['subject_type', 'subject_id']],
        'cash_movements' => [['cash_shift_id']],
    ];

    public function up(): void
    {
        foreach (self::INDEXES as $tableName => $indexes) {
            Schema::table($tableName, function (Blueprint $table) use ($indexes): void {
                foreach ($indexes as $columns) {
                    $table->index($columns);
                }
            });
        }
    }

    public function down(): void
    {
        foreach (self::INDEXES as $tableName => $indexes) {
            $this->restoreForeignKeyIndexes($tableName, $indexes);
            Schema::table($tableName, function (Blueprint $table) use ($indexes): void {
                foreach ($indexes as $columns) {
                    $table->dropIndex($columns);
                }
            });
        }
    }

    /**
     * MySQL drops its own foreign key index once a wider one covers the column, then refuses to remove the wider one.
     *
     * @param  list<list<string>>  $indexes
     */
    private function restoreForeignKeyIndexes(string $tableName, array $indexes): void
    {
        if (Schema::getConnection()->getDriverName() !== 'mysql') {
            return;
        }
        $existing = array_column(Schema::getIndexes($tableName), 'name');
        foreach (Schema::getForeignKeys($tableName) as $foreignKey) {
            $isCovered = in_array($foreignKey['columns'][0], array_column($indexes, 0), true);
            if ($isCovered && ! in_array($foreignKey['name'], $existing, true)) {
                Schema::table($tableName, fn (Blueprint $table) => $table->index($foreignKey['columns'], $foreignKey['name']));
            }
        }
    }
};
