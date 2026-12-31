<?php

namespace App\Support;

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

/**
 * Product photos: bundled sample photos live under public/menu-images, uploads on the public disk.
 */
class ProductImage
{
    /**
     * Validation rules for an uploaded product photo.
     *
     * @return array<int, string>
     */
    public static function rules(): array
    {
        return ['nullable', 'image', 'mimes:jpg,jpeg,png,webp', 'max:4096'];
    }

    /**
     * Public URL of a stored product photo, or null when the product has none.
     */
    public static function url(?string $path): ?string
    {
        return $path ? asset($path) : null;
    }

    /**
     * Store an uploaded photo and return the path to save on the product.
     */
    public static function store(UploadedFile $file): string
    {
        return 'storage/'.Storage::disk('public')->putFile('products', $file);
    }

    /**
     * Delete a previously uploaded photo; bundled sample photos are never deleted.
     */
    public static function forget(?string $path): void
    {
        if ($path && str_starts_with($path, 'storage/products/')) {
            Storage::disk('public')->delete(substr($path, strlen('storage/')));
        }
    }

    /**
     * Bundled sample photo for a menu item by name (resized copy when available), or null.
     */
    public static function bundledFor(string $productName): ?string
    {
        $photo = config('menu_photos.photos')[config('menu_photos.products')[$productName] ?? ''] ?? null;
        if (! $photo) {
            return null;
        }
        $thumb = 'menu-images/thumbs/'.pathinfo($photo['file'], PATHINFO_FILENAME).'.jpg';

        // Copies of this software handed to other shops leave out the photos that belong to one shop.
        return collect([$thumb, $photo['file']])->first(fn (string $path): bool => is_file(public_path($path)));
    }

    /**
     * Photo URL and category emoji for a product, for the small dish thumbnails on staff and guest screens.
     * The whole menu is loaded once per request because every screen shows many dishes.
     *
     * @return array{image: string|null, icon: string}
     */
    public static function thumbFor(?int $productId): array
    {
        $menu = once(fn (): array => DB::table('products as p')->leftJoin('categories as c', 'c.id', '=', 'p.category_id')
            ->get(['p.id', 'p.image_path', 'c.icon'])
            ->mapWithKeys(fn ($product) => [$product->id => ['image' => self::url($product->image_path), 'icon' => $product->icon ?: '☕']])
            ->all());

        return $menu[$productId] ?? ['image' => null, 'icon' => '☕'];
    }

    /**
     * Credits for the bundled sample photos among the given product photo paths.
     *
     * @param  iterable<int, string|null>  $paths
     * @return Collection<int, array<string, string|null>>
     */
    public static function credits(iterable $paths): Collection
    {
        $byPath = [];
        foreach (config('menu_photos.photos', []) as $photo) {
            $byPath[$photo['file']] = $photo;
            $byPath['menu-images/thumbs/'.pathinfo($photo['file'], PATHINFO_FILENAME).'.jpg'] = $photo;
        }

        return collect($paths)->filter()->map(fn (string $path) => $byPath[$path] ?? null)->filter()->unique('file')->values();
    }
}
