{{-- The shop's own logo and colours (App\Support\Brand). --}}
@php
    $brandColor = old('brand_color', $settings['brand_color'] ?: \App\Support\Brand::DEFAULT_COLOR);
    $brandAccent = old('brand_accent', $settings['brand_accent'] ?: \App\Support\Brand::DEFAULT_ACCENT);
@endphp
<div class="card mt-4" id="thuong-hieu">
    <div class="card-header"><h2 class="h6 mb-0"><i class="bi bi-palette me-2"></i>Logo &amp; màu của quán</h2></div>
    <div class="card-body">
        <p class="small text-muted mb-3">Áp dụng cho trang đăng nhập, trang nhân viên, menu QR, website và tem QR trên bàn. Tên quán đổi ở ô <strong>Tên quán</strong> phía trên.</p>
        <form method="post" action="{{ route('admin.settings.brand') }}" enctype="multipart/form-data">@csrf
            <div class="row g-4">
                <div class="col-lg-6">
                    <div class="d-flex align-items-center gap-3 mb-3">
                        <img src="{{ \App\Support\Brand::logoUrl() }}" alt="Logo đang dùng" width="64" height="64" class="border rounded-3 p-1 bg-white" style="object-fit:contain">
                        <div class="flex-grow-1">
                            <label class="form-label" for="brand_logo">Logo</label>
                            <input class="form-control @error('brand_logo') is-invalid @enderror" id="brand_logo" name="brand_logo" type="file" accept="image/png,image/jpeg,image/webp">
                            @error('brand_logo')<div class="invalid-feedback">{{ $message }}</div>@enderror
                            <div class="form-text">Ảnh vuông PNG, JPG hoặc WebP, tối đa 2 MB.</div>
                        </div>
                    </div>
                    <div class="d-flex align-items-center gap-3 mb-3">
                        <img src="{{ \App\Support\Brand::lightLogoUrl() }}" alt="Logo sáng đang dùng" width="64" height="64" class="border rounded-3 p-1" style="object-fit:contain;background:var(--brand)">
                        <div class="flex-grow-1">
                            <label class="form-label" for="brand_logo_light">Logo sáng cho nền đậm</label>
                            <input class="form-control @error('brand_logo_light') is-invalid @enderror" id="brand_logo_light" name="brand_logo_light" type="file" accept="image/png,image/webp">
                            @error('brand_logo_light')<div class="invalid-feedback">{{ $message }}</div>@enderror
                            <div class="form-text">Hình màu sáng, nền trong suốt, hiện cạnh tên quán ở đầu và cuối website. Để trống thì dùng logo ở trên.</div>
                        </div>
                    </div>
                    <div class="mb-3">
                        <label class="form-label" for="brand_favicon">Biểu tượng trên thẻ trình duyệt</label>
                        <input class="form-control @error('brand_favicon') is-invalid @enderror" id="brand_favicon" name="brand_favicon" type="file" accept="image/png,image/jpeg,image/webp">
                        @error('brand_favicon')<div class="invalid-feedback">{{ $message }}</div>@enderror
                        <div class="form-text">Để trống thì dùng luôn logo.</div>
                    </div>
                    @if($settings['brand_logo'].$settings['brand_logo_light'].$settings['brand_favicon'] !== '')
                        <div class="form-check"><input class="form-check-input" type="checkbox" id="remove_logo" name="remove_logo" value="1"><label class="form-check-label" for="remove_logo">Bỏ logo, dùng hình có sẵn</label></div>
                    @endif
                </div>
                <div class="col-lg-6">
                    <div class="mb-3">
                        <label class="form-label" for="brand_short_name">Tên ngắn</label>
                        <input class="form-control" id="brand_short_name" name="brand_short_name" maxlength="24" value="{{ old('brand_short_name', $settings['brand_short_name']) }}" placeholder="{{ $settings['shop_name'] }}">
                        <div class="form-text">Hiện ở thanh menu bên trái khi tên quán quá dài. Để trống thì dùng tên quán.</div>
                    </div>
                    <div class="row g-3 mb-3">
                        <div class="col-6">
                            <label class="form-label" for="brand_color">Màu chính</label>
                            <input class="form-control form-control-color w-100 @error('brand_color') is-invalid @enderror" id="brand_color" name="brand_color" type="color" value="{{ $brandColor }}">
                            @error('brand_color')<div class="invalid-feedback">{{ $message }}</div>@enderror
                        </div>
                        <div class="col-6">
                            <label class="form-label" for="brand_accent">Màu nhấn</label>
                            <input class="form-control form-control-color w-100 @error('brand_accent') is-invalid @enderror" id="brand_accent" name="brand_accent" type="color" value="{{ $brandAccent }}">
                            @error('brand_accent')<div class="invalid-feedback">{{ $message }}</div>@enderror
                        </div>
                    </div>
                    <div class="d-flex align-items-center gap-2 mb-3" aria-hidden="true">
                        <span class="small text-muted">Xem trước:</span>
                        <span class="badge rounded-pill px-3 py-2 text-white" id="brand_color_sample" style="background:{{ $brandColor }}">Gọi món</span>
                        <span class="rounded-circle border" id="brand_accent_sample" style="width:22px;height:22px;background:{{ $brandAccent }}"></span>
                    </div>
                    @if($settings['brand_color'] !== '' || $settings['brand_accent'] !== '')
                        <div class="form-check"><input class="form-check-input" type="checkbox" id="reset_colors" name="reset_colors" value="1"><label class="form-check-label" for="reset_colors">Dùng lại màu ban đầu</label></div>
                    @endif
                </div>
            </div>
            <button class="btn btn-primary mt-3"><i class="bi bi-save me-1"></i>Lưu logo và màu</button>
        </form>
    </div>
</div>
<script>
    ['brand_color', 'brand_accent'].forEach(function (id) {
        document.getElementById(id).addEventListener('input', function () { document.getElementById(id + '_sample').style.background = this.value; });
    });
</script>
