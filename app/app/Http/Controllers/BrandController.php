<?php

namespace App\Http\Controllers;

use App\Support\Brand;
use App\Support\ShopSettings;
use Closure;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

class BrandController extends Controller
{
    /**
     * Save the shop's short name, logo, browser icon and colours.
     */
    public function update(Request $request): RedirectResponse
    {
        $this->role(['owner']);
        $this->permission('settings.manage');
        $data = $request->validate([
            'brand_short_name' => 'nullable|string|max:24',
            'brand_color' => ['nullable', 'regex:/^#[0-9a-fA-F]{6}$/', function (string $attribute, mixed $value, Closure $fail): void {
                if (preg_match('/^#[0-9a-fA-F]{6}$/', (string) $value) === 1 && ! Brand::carriesWhiteText((string) $value)) {
                    $fail('Màu chính quá nhạt nên chữ trắng trên nút khó đọc. Thử màu đậm hơn, ví dụ '.Brand::readableOnWhite((string) $value).'.');
                }
            }],
            'brand_accent' => ['nullable', 'regex:/^#[0-9a-fA-F]{6}$/'],
            'brand_logo' => 'nullable|image|mimes:png,jpg,jpeg,webp|max:2048|dimensions:min_width=64,min_height=64',
            'brand_logo_light' => 'nullable|image|mimes:png,webp|max:2048|dimensions:min_width=64,min_height=64',
            'brand_favicon' => 'nullable|image|mimes:png,jpg,jpeg,webp|max:1024|dimensions:min_width=32,min_height=32',
            'remove_logo' => 'nullable|boolean',
            'reset_colors' => 'nullable|boolean',
        ], [
            'brand_color.regex' => 'Chọn màu chính trong bảng màu.',
            'brand_accent.regex' => 'Chọn màu nhấn trong bảng màu.',
            'brand_logo.dimensions' => 'Logo cần ít nhất 64 × 64 điểm ảnh.',
            'brand_logo_light.dimensions' => 'Logo sáng cần ít nhất 64 × 64 điểm ảnh.',
            'brand_favicon.dimensions' => 'Biểu tượng cần ít nhất 32 × 32 điểm ảnh.',
        ]);

        $before = ShopSettings::all();
        $values = ['brand_short_name' => $data['brand_short_name'] ?? ''];
        // The default colours are stored as "nothing chosen", so the pages keep exactly the look of their stylesheets.
        foreach (['brand_color' => Brand::DEFAULT_COLOR, 'brand_accent' => Brand::DEFAULT_ACCENT] as $key => $default) {
            $color = $request->boolean('reset_colors') ? '' : strtolower((string) ($data[$key] ?? $before[$key]));
            $values[$key] = $color === $default ? '' : $color;
        }
        foreach (['brand_logo', 'brand_logo_light', 'brand_favicon'] as $key) {
            if ($request->hasFile($key)) {
                $values[$key] = Brand::store($request->file($key));
            } elseif ($request->boolean('remove_logo')) {
                $values[$key] = '';
            }
        }

        $changes = ShopSettings::save($values);
        foreach (['brand_logo', 'brand_logo_light', 'brand_favicon'] as $key) {
            if (isset($changes[$key])) {
                Brand::forget($before[$key]);
            }
        }
        if ($changes !== []) {
            $this->audit('settings.brand_updated', 'settings', 0, $changes);
        }

        return redirect()->to(route('admin.settings').'#thuong-hieu')->with('success', 'Đã lưu thương hiệu của quán.');
    }
}
