<?php

namespace App\Domains\Management\Services\D02_Product;

use App\Domains\Shared\AuditService;
use App\Support\ProductImage;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

/**
 * Product image & gallery management service (D02.09, D02.10).
 */
final class ProductMediaService
{
    /**
     * Add one or more images to a product's gallery. Sets primary image if product has none yet.
     *
     * @param  array<int, UploadedFile>  $files
     * @param  array<int, ?string>  $altTexts
     * @return list<int>
     */
    public function storeImages(int $productId, array $files, array $altTexts = [], ?int $actorId = null): array
    {
        $actorId ??= Auth::guard('web')->id();

        return DB::transaction(function () use ($productId, $files, $altTexts, $actorId): array {
            $product = DB::table('products')->where('id', $productId)->lockForUpdate()->first();
            abort_unless($product !== null, 404, 'Không tìm thấy sản phẩm.');

            $nextOrder = (int) DB::table('product_images')->where('product_id', $productId)->max('sort_order');
            $createdIds = [];
            $firstPath = null;

            foreach ($files as $idx => $file) {
                if (! $file instanceof UploadedFile) {
                    continue;
                }
                $nextOrder++;
                $path = ProductImage::store($file);
                $firstPath ??= $path;
                $alt = trim(strip_tags((string) ($altTexts[$idx] ?? $altTexts[0] ?? $product->name)));

                $imgId = (int) DB::table('product_images')->insertGetId([
                    'product_id' => $productId,
                    'path' => $path,
                    'alt_text' => $alt !== '' ? mb_substr($alt, 0, 160) : null,
                    'sort_order' => $nextOrder,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
                $createdIds[] = $imgId;
            }

            if ($product->image_path === null && $firstPath !== null) {
                DB::table('products')->where('id', $productId)->update([
                    'image_path' => $firstPath,
                    'updated_at' => now(),
                ]);
            }

            AuditService::record(
                'd02.product_images.added',
                'product',
                $productId,
                ['image_ids' => $createdIds],
                null,
                null,
                null,
                null,
                $actorId
            );

            return $createdIds;
        });
    }

    /**
     * Reorder product gallery images and update alt texts.
     *
     * @param  array<int, int|string>  $orderedIds
     * @param  array<int|string, ?string>  $altTexts
     */
    public function reorderImages(int $productId, array $orderedIds, array $altTexts = [], ?int $actorId = null): void
    {
        $actorId ??= Auth::guard('web')->id();

        DB::transaction(function () use ($productId, $orderedIds, $altTexts, $actorId): void {
            abort_unless(DB::table('products')->where('id', $productId)->exists(), 404, 'Không tìm thấy sản phẩm.');

            $ids = array_values(array_unique(array_map('intval', $orderedIds)));
            $order = 1;
            foreach ($ids as $imageId) {
                $row = DB::table('product_images')->where('id', $imageId)->where('product_id', $productId)->first();
                if (! $row) {
                    continue;
                }
                $update = ['sort_order' => $order++, 'updated_at' => now()];
                if (array_key_exists($imageId, $altTexts) || array_key_exists((string) $imageId, $altTexts)) {
                    $rawAlt = $altTexts[$imageId] ?? $altTexts[(string) $imageId] ?? '';
                    $cleanAlt = trim(strip_tags((string) $rawAlt));
                    $update['alt_text'] = $cleanAlt !== '' ? mb_substr($cleanAlt, 0, 160) : null;
                }
                DB::table('product_images')->where('id', $imageId)->update($update);
            }

            AuditService::record(
                'd02.product_images.reordered',
                'product',
                $productId,
                ['ordered_ids' => $ids],
                null,
                null,
                null,
                null,
                $actorId
            );
        });
    }

    /**
     * Promote a gallery image as the product's primary thumbnail (image_path).
     */
    public function setPrimaryImage(int $productId, int $imageId, ?int $actorId = null): void
    {
        $actorId ??= Auth::guard('web')->id();

        DB::transaction(function () use ($productId, $imageId, $actorId): void {
            $product = DB::table('products')->where('id', $productId)->lockForUpdate()->first();
            abort_unless($product !== null, 404, 'Không tìm thấy sản phẩm.');

            $image = DB::table('product_images')->where('id', $imageId)->where('product_id', $productId)->first();
            abort_unless($image !== null, 404, 'Không tìm thấy ảnh trong bộ ảnh.');

            $oldPath = $product->image_path;
            DB::table('products')->where('id', $productId)->update([
                'image_path' => $image->path,
                'updated_at' => now(),
            ]);

            if ($oldPath && $oldPath !== $image->path) {
                $stillInGallery = DB::table('product_images')->where('product_id', $productId)->where('path', $oldPath)->exists();
                if (! $stillInGallery) {
                    ProductImage::forget($oldPath);
                }
            }

            AuditService::record(
                'd02.product_images.primary_changed',
                'product',
                $productId,
                ['image_id' => $imageId, 'path' => $image->path],
                null,
                null,
                null,
                null,
                $actorId
            );
        });
    }

    /**
     * Delete a gallery image link (and clean up uploaded file when no longer referenced).
     */
    public function deleteImage(int $productId, int $imageId, ?int $actorId = null): void
    {
        $actorId ??= Auth::guard('web')->id();

        DB::transaction(function () use ($productId, $imageId, $actorId): void {
            $product = DB::table('products')->where('id', $productId)->lockForUpdate()->first();
            abort_unless($product !== null, 404, 'Không tìm thấy sản phẩm.');

            $image = DB::table('product_images')->where('id', $imageId)->where('product_id', $productId)->first();
            abort_unless($image !== null, 404, 'Không tìm thấy ảnh.');

            DB::table('product_images')->where('id', $imageId)->delete();

            if ($product->image_path === $image->path) {
                $next = DB::table('product_images')->where('product_id', $productId)->orderBy('sort_order')->orderBy('id')->first();
                DB::table('products')->where('id', $productId)->update([
                    'image_path' => $next?->path,
                    'updated_at' => now(),
                ]);
            }

            $stillUsed = DB::table('product_images')->where('path', $image->path)->exists()
                || DB::table('products')->where('image_path', $image->path)->exists();
            if (! $stillUsed) {
                ProductImage::forget($image->path);
            }

            AuditService::record(
                'd02.product_images.deleted',
                'product',
                $productId,
                ['image_id' => $imageId, 'path' => $image->path],
                null,
                null,
                null,
                null,
                $actorId
            );
        });
    }
}
