<?php

namespace App\Domains\Operations\Services\C02_Ingredient;

use App\Domains\Shared\AuditService;
use App\Domains\Shared\RbacService;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Ingredient category management (C02.01) persisted in settings + synced with ingredients.category.
 */
final class IngredientCategoryService
{
    public const SETTINGS_KEY = 'c02.ingredient_categories';

    /**
     * Load all managed ingredient categories merged with distinct categories currently used on ingredients.
     *
     * @return Collection<int, array{code: string, name: string, description: string|null, ingredient_count: int, managed: bool}>
     */
    public function listAll(): Collection
    {
        $managed = $this->readStored();
        $counts = DB::table('ingredients')
            ->whereNotNull('category')
            ->where('category', '!=', '')
            ->selectRaw('category, count(*) as total')
            ->groupBy('category')
            ->pluck('total', 'category');

        $byName = [];
        foreach ($managed as $item) {
            $name = trim((string) ($item['name'] ?? ''));
            if ($name === '') {
                continue;
            }
            $byName[mb_strtolower($name)] = [
                'code' => (string) ($item['code'] ?? ''),
                'name' => $name,
                'description' => isset($item['description']) && $item['description'] !== '' ? (string) $item['description'] : null,
                'ingredient_count' => (int) ($counts[$name] ?? 0),
                'managed' => true,
            ];
        }

        foreach ($counts as $catName => $total) {
            $lower = mb_strtolower((string) $catName);
            if (! isset($byName[$lower])) {
                $byName[$lower] = [
                    'code' => $this->deriveCode((string) $catName),
                    'name' => (string) $catName,
                    'description' => null,
                    'ingredient_count' => (int) $total,
                    'managed' => false,
                ];
            }
        }

        return collect(array_values($byName))->sortBy('name', SORT_NATURAL | SORT_FLAG_CASE)->values();
    }

    /**
     * Create a new ingredient category (C02.01).
     *
     * @return array{code: string, name: string, description: string|null}
     */
    public function create(array $data): array
    {
        $code = strtoupper(trim((string) $data['code']));
        $name = trim((string) $data['name']);
        $description = isset($data['description']) && trim((string) $data['description']) !== ''
            ? trim((string) $data['description'])
            : null;

        return DB::transaction(function () use ($code, $name, $description): array {
            $items = $this->readStored();
            foreach ($items as $existing) {
                abort_if(
                    strtoupper((string) ($existing['code'] ?? '')) === $code,
                    422,
                    'Mã danh mục nguyên liệu '.$code.' đã tồn tại.'
                );
                abort_if(
                    mb_strtolower((string) ($existing['name'] ?? '')) === mb_strtolower($name),
                    422,
                    'Tên danh mục nguyên liệu "'.$name.'" đã tồn tại.'
                );
            }

            $entry = [
                'code' => $code,
                'name' => $name,
                'description' => $description,
            ];
            $items[] = $entry;
            $this->writeStored($items);

            AuditService::record(
                'ingredient_category.created',
                'ingredient_category',
                0,
                $entry,
                null,
                $entry,
                branchId: RbacService::defaultBranchId()
            );

            return $entry;
        }, 3);
    }

    /**
     * Update an existing ingredient category and keep ingredients.category synchronized.
     *
     * @return array{code: string, name: string, description: string|null}
     */
    public function update(string $currentCode, array $data): array
    {
        $lookupCode = strtoupper(trim($currentCode));
        $newCode = strtoupper(trim((string) $data['code']));
        $newName = trim((string) $data['name']);
        $newDescription = isset($data['description']) && trim((string) $data['description']) !== ''
            ? trim((string) $data['description'])
            : null;

        return DB::transaction(function () use ($lookupCode, $newCode, $newName, $newDescription): array {
            $items = $this->readStored();
            $targetIndex = null;
            $before = null;

            foreach ($items as $idx => $item) {
                if (strtoupper((string) ($item['code'] ?? '')) === $lookupCode) {
                    $targetIndex = $idx;
                    $before = $item;
                    break;
                }
            }
            abort_if($targetIndex === null, 404, 'Không tìm thấy danh mục nguyên liệu.');

            foreach ($items as $idx => $item) {
                if ($idx === $targetIndex) {
                    continue;
                }
                abort_if(
                    strtoupper((string) ($item['code'] ?? '')) === $newCode,
                    422,
                    'Mã danh mục nguyên liệu '.$newCode.' đã được sử dụng.'
                );
                abort_if(
                    mb_strtolower((string) ($item['name'] ?? '')) === mb_strtolower($newName),
                    422,
                    'Tên danh mục nguyên liệu "'.$newName.'" đã được sử dụng.'
                );
            }

            $oldName = (string) ($before['name'] ?? '');
            $after = [
                'code' => $newCode,
                'name' => $newName,
                'description' => $newDescription,
            ];
            $items[$targetIndex] = $after;
            $this->writeStored($items);

            if ($oldName !== '' && $oldName !== $newName) {
                DB::table('ingredients')
                    ->where('category', $oldName)
                    ->update(['category' => $newName, 'updated_at' => now()]);
            }

            AuditService::record(
                'ingredient_category.updated',
                'ingredient_category',
                0,
                ['diff' => AuditService::diff($before, $after)],
                $before,
                $after,
                branchId: RbacService::defaultBranchId()
            );

            return $after;
        }, 3);
    }

    /**
     * Delete an unused ingredient category. Blocks 409 if any ingredient belongs to it.
     */
    public function delete(string $code): void
    {
        $lookupCode = strtoupper(trim($code));

        DB::transaction(function () use ($lookupCode): void {
            $items = $this->readStored();
            $targetIndex = null;
            $target = null;

            foreach ($items as $idx => $item) {
                if (strtoupper((string) ($item['code'] ?? '')) === $lookupCode) {
                    $targetIndex = $idx;
                    $target = $item;
                    break;
                }
            }
            abort_if($targetIndex === null, 404, 'Không tìm thấy danh mục nguyên liệu.');

            $inUseCount = DB::table('ingredients')
                ->where('category', (string) ($target['name'] ?? ''))
                ->count();
            abort_if(
                $inUseCount > 0,
                409,
                'Danh mục "'.$target['name'].'" đang có '.$inUseCount.' nguyên liệu. Hãy chuyển sang danh mục khác trước khi xóa.'
            );

            array_splice($items, $targetIndex, 1);
            $this->writeStored($items);

            AuditService::record(
                'ingredient_category.deleted',
                'ingredient_category',
                0,
                $target,
                $target,
                null,
                branchId: RbacService::defaultBranchId()
            );
        }, 3);
    }

    /**
     * @return list<array{code: string, name: string, description: string|null}>
     */
    private function readStored(): array
    {
        $raw = DB::table('settings')->where('key', self::SETTINGS_KEY)->value('value');
        if (! is_string($raw) || trim($raw) === '') {
            return [];
        }
        $decoded = json_decode($raw, true);

        return is_array($decoded) ? array_values($decoded) : [];
    }

    /**
     * @param  list<array{code: string, name: string, description: string|null}>  $items
     */
    private function writeStored(array $items): void
    {
        DB::table('settings')->updateOrInsert(
            ['key' => self::SETTINGS_KEY],
            [
                'value' => json_encode(array_values($items), JSON_UNESCAPED_UNICODE),
                'created_at' => now(),
                'updated_at' => now(),
            ]
        );
    }

    private function deriveCode(string $name): string
    {
        $ascii = Str::upper(Str::slug($name, '_'));

        return mb_substr($ascii !== '' ? $ascii : 'NHOM', 0, 30);
    }
}
