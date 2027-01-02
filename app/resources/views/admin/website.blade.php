@extends('layouts.metis')
@section('title', 'Website · '.$shop['shop_name'])
@section('topbar', 'Website')
@section('content')
@php
    $value = fn (string $key) => old($key, $settings[$key] ?? '');
    $aboutFields = [
        'about_history' => ['Lịch sử hình thành', 3000],
        'about_story' => ['Câu chuyện gia đình và thương hiệu', 3000],
        'about_style' => ['Phong cách của quán', 2000],
        'about_ingredients' => ['Nguồn gốc nguyên liệu', 2000],
        'about_space' => ['Không gian quán', 2000],
        'about_team' => ['Đội ngũ', 2000],
    ];
    $aboutHints = [
        'about_story' => 'Đoạn đầu nằm cạnh ảnh đầu trang. Cụm chữ đặt trong dấu “ ” ở các đoạn sau hiện thành chữ lớn. Cách các đoạn bằng một dòng trống.',
        'about_style' => 'Nằm trong khung cuối trang. Dòng đầu ngắn, không có dấu chấm, là tiêu đề; đoạn cuối hiện dưới địa chỉ.',
    ];
    $linkFields = [
        'social_facebook' => ['Facebook', 200, 'https://www.facebook.com/...'],
        'social_tiktok' => ['TikTok', 200, 'https://www.tiktok.com/@...'],
        'social_instagram' => ['Instagram', 200, 'https://www.instagram.com/...'],
        'social_zalo' => ['Zalo', 200, 'https://zalo.me/...'],
        'map_url' => ['Link chỉ đường (Google Maps)', 300, 'https://maps.app.goo.gl/...'],
    ];
    $policyPages = collect(\App\Support\Website::POLICIES)->mapWithKeys(fn ($policy, $slug) => [$policy['setting'] => ['title' => $policy['title'], 'slug' => $slug]]);
    $photoCount = $photos->sum(fn ($groupPhotos) => $groupPhotos->count());
    $reviewStatusLabels = ['pending' => 'Chờ duyệt', 'approved' => 'Đang hiện', 'hidden' => 'Đã ẩn'];
    $reviewStatusBadges = ['pending' => 'bg-warning-subtle text-warning-emphasis', 'approved' => 'bg-success-subtle text-success-emphasis', 'hidden' => 'bg-secondary-subtle text-secondary-emphasis'];
    $messageKindBadges = ['contact' => 'bg-info-subtle text-info-emphasis', 'feedback' => 'bg-primary-subtle text-primary-emphasis', 'complaint' => 'bg-danger-subtle text-danger-emphasis'];
    $today = now()->toDateString();
    $orderingOn = ($settings['online_order_enabled'] ?? '1') === '1';
    $bookingOn = ($settings['booking_enabled'] ?? '1') === '1';
    $upcomingClosed = collect(explode(',', $settings['closed_dates'] ?? ''))->filter(fn ($date) => $date !== '' && $date >= $today)->values();
    $tabs = [
        'noi-dung' => ['icon' => 'bi-house-door', 'label' => 'Nội dung & giờ mở cửa', 'badge' => null, 'badgeClass' => ''],
        'anh' => ['icon' => 'bi-images', 'label' => 'Ảnh', 'badge' => $photoCount, 'badgeClass' => 'text-bg-light border'],
        'bai-viet' => ['icon' => 'bi-newspaper', 'label' => 'Bài viết', 'badge' => $posts->count(), 'badgeClass' => 'text-bg-light border'],
        'danh-gia' => ['icon' => 'bi-star', 'label' => 'Đánh giá', 'badge' => $pendingReviewCount ?: null, 'badgeClass' => 'text-bg-warning'],
        'lien-he' => ['icon' => 'bi-envelope', 'label' => 'Liên hệ', 'badge' => $newMessageCount ?: null, 'badgeClass' => 'text-bg-danger'],
    ];
    // Open the tab the last action belongs to, or the one holding the fields that failed validation.
    $errorTab = $errors->hasAny(['group', 'photo', 'caption', 'move']) ? 'anh' : ($errors->hasAny(['status']) ? 'danh-gia' : ($errors->any() && ! $errors->has('action') ? 'noi-dung' : null));
    $forcedTab = session('website_tab') ?: $errorTab;
    $activeTab = array_key_exists((string) $forcedTab, $tabs) ? $forcedTab : 'noi-dung';
@endphp
<x-page-header title="Website" subtitle="Nội dung, giờ mở cửa, ảnh, bài viết, đánh giá và tin nhắn của website khách hàng.">
    <a class="btn btn-outline-secondary" href="{{ route('site.home') }}" target="_blank" rel="noopener"><i class="bi bi-box-arrow-up-right me-1"></i> Mở website</a>
    <a class="btn btn-primary" href="{{ route('admin.website.posts.create') }}"><i class="bi bi-plus-lg me-1"></i> Bài viết mới</a>
</x-page-header>

<div class="stat-strip">
    <a class="stat text-decoration-none {{ $orderingOn ? '' : 'is-alert' }}" href="#noi-dung" data-open-tab="noi-dung">
        <span class="stat-label">Đặt món mang đi</span>
        <span class="stat-value">{{ $orderingOn ? 'Đang nhận' : 'Tạm dừng' }}</span>
        <span class="stat-note">{{ $orderingOn ? 'Chuẩn bị tối thiểu '.($settings['pickup_lead_minutes'] ?? '15').' phút' : 'Khách chỉ xem được thực đơn' }}</span>
    </a>
    <a class="stat text-decoration-none {{ $bookingOn ? '' : 'is-alert' }}" href="#noi-dung" data-open-tab="noi-dung">
        <span class="stat-label">Đặt bàn</span>
        <span class="stat-value">{{ $bookingOn ? 'Đang nhận' : 'Tạm dừng' }}</span>
        <span class="stat-note">{{ $bookingOn ? 'Tối đa '.($settings['booking_capacity'] ?? '20').' khách mỗi khung giờ' : 'Khách cần gọi điện cho quán' }}</span>
    </a>
    <a class="stat text-decoration-none" href="#noi-dung" data-open-tab="noi-dung">
        <span class="stat-label">Giờ mở cửa</span>
        <span class="stat-value">{{ $settings['open_time'] ?? '' }} – {{ $settings['close_time'] ?? '' }}</span>
        <span class="stat-note">{{ $upcomingClosed->isEmpty() ? 'Không có ngày nghỉ sắp tới' : $upcomingClosed->count().' ngày nghỉ sắp tới, gần nhất '.\Carbon\Carbon::parse($upcomingClosed->first())->format('d/m') }}</span>
    </a>
    <a class="stat text-decoration-none {{ $pendingReviewCount > 0 ? 'is-alert' : '' }}" href="#danh-gia" data-open-tab="danh-gia">
        <span class="stat-label">Đánh giá chờ duyệt</span>
        <span class="stat-value">{{ $pendingReviewCount }}</span>
        <span class="stat-note">{{ $pendingReviewCount > 0 ? 'Khách chưa thấy cho tới khi bạn duyệt' : 'Đã duyệt hết' }}</span>
    </a>
    <a class="stat text-decoration-none {{ $newMessageCount > 0 ? 'is-alert' : '' }}" href="#lien-he" data-open-tab="lien-he">
        <span class="stat-label">Tin nhắn chưa xử lý</span>
        <span class="stat-value">{{ $newMessageCount }}</span>
        <span class="stat-note">Liên hệ, góp ý và khiếu nại</span>
    </a>
</div>

<ul class="nav page-tabs" role="tablist" id="website-tabs">
    @foreach($tabs as $tabId => $tab)
    <li class="nav-item" role="presentation">
        <button class="nav-link {{ $activeTab === $tabId ? 'active' : '' }}" id="tab-{{ $tabId }}" data-bs-toggle="tab" data-bs-target="#{{ $tabId }}" type="button" role="tab" aria-controls="{{ $tabId }}" aria-selected="{{ $activeTab === $tabId ? 'true' : 'false' }}">
            <i class="bi {{ $tab['icon'] }} me-1"></i>{{ $tab['label'] }}@if($tab['badge'] !== null)<span class="badge {{ $tab['badgeClass'] }} ms-1">{{ $tab['badge'] }}</span>@endif
        </button>
    </li>
    @endforeach
</ul>
<div class="tab-content">

<section class="tab-pane fade {{ $activeTab === 'noi-dung' ? 'show active' : '' }}" id="noi-dung" role="tabpanel" aria-labelledby="tab-noi-dung" tabindex="0">
<form method="post" action="{{ route('admin.website.content') }}">@csrf
<div class="row g-4">
    <div class="col-lg-6">
        <div class="card mb-4">
            <div class="card-header"><h2 class="h6 mb-0"><i class="bi bi-house-door me-2"></i>Trang chủ</h2></div>
            <div class="card-body">
                <div class="mb-3">
                    <label class="form-label" for="site_tagline">Khẩu hiệu</label>
                    <input class="form-control @error('site_tagline') is-invalid @enderror" id="site_tagline" name="site_tagline" maxlength="160" value="{{ $value('site_tagline') }}" placeholder="Cà phê gia đình, pha bằng cả tấm lòng">
                    @error('site_tagline')<div class="invalid-feedback">{{ $message }}</div>@enderror
                    <div class="form-text">Hiện dưới tên quán ở chân trang, trang Giới thiệu và trong mô tả khi chia sẻ link.</div>
                </div>
                <div class="mb-3">
                    <label class="form-label" for="banner_title">Tiêu đề banner</label>
                    <input class="form-control @error('banner_title') is-invalid @enderror" id="banner_title" name="banner_title" maxlength="120" value="{{ $value('banner_title') }}" placeholder="{{ $shop['shop_name'] }}">
                    @error('banner_title')<div class="invalid-feedback">{{ $message }}</div>@enderror
                    <div class="form-text">Để trống sẽ dùng tên quán.</div>
                </div>
                <div>
                    <label class="form-label" for="banner_text">Lời giới thiệu trên banner</label>
                    <textarea class="form-control @error('banner_text') is-invalid @enderror" id="banner_text" name="banner_text" maxlength="300" rows="2">{{ $value('banner_text') }}</textarea>
                    @error('banner_text')<div class="invalid-feedback">{{ $message }}</div>@enderror
                    <div class="form-text">Để trống sẽ dùng khẩu hiệu. Ảnh nền banner là ảnh đầu tiên trong nhóm <a href="#anh" data-open-tab="anh">Banner trang chủ</a>.</div>
                </div>
            </div>
        </div>

        <div class="card mb-4">
            <div class="card-header"><h2 class="h6 mb-0"><i class="bi bi-search me-2"></i>SEO cơ bản</h2></div>
            <div class="card-body">
                <div class="mb-3">
                    <label class="form-label" for="seo_title">Tiêu đề website</label>
                    <input class="form-control" id="seo_title" name="seo_title" maxlength="160" value="{{ $value('seo_title') }}" placeholder="{{ $shop['shop_name'] }}">
                </div>
                <div class="mb-3">
                    <label class="form-label" for="seo_description">Mô tả tìm kiếm</label>
                    <textarea class="form-control" id="seo_description" name="seo_description" maxlength="300" rows="3" placeholder="Mô tả ngắn về quán, thực đơn và dịch vụ">{{ $value('seo_description') }}</textarea>
                </div>
                <div class="mb-3">
                    <label class="form-label" for="seo_keywords">Từ khóa</label>
                    <input class="form-control" id="seo_keywords" name="seo_keywords" maxlength="300" value="{{ $value('seo_keywords') }}" placeholder="cà phê, quán cà phê, ...">
                </div>
                <div class="mb-3">
                    <label class="form-label" for="seo_robots_index">Chỉ mục công cụ tìm kiếm</label>
                    <select class="form-select" id="seo_robots_index" name="seo_robots_index">
                        <option value="1" @selected((string) $value('seo_robots_index') === '1')>Cho phép index, follow</option>
                        <option value="0" @selected((string) $value('seo_robots_index') === '0')>Noindex, nofollow</option>
                    </select>
                </div>
                <div>
                    <label class="form-label" for="seo_og_image">Ảnh chia sẻ mặc định</label>
                    <input class="form-control" id="seo_og_image" name="seo_og_image" type="url" maxlength="300" value="{{ $value('seo_og_image') }}" placeholder="https://tenmien.com/anh-quan.jpg">
                </div>
            </div>
        </div>

        <div class="card mb-4">
            <div class="card-header"><h2 class="h6 mb-0"><i class="bi bi-clock me-2"></i>Giờ mở cửa và ngày nghỉ</h2></div>
            <div class="card-body">
                <div class="row g-3 mb-3">
                    <div class="col-sm-6">
                        <label class="form-label" for="open_time">Mở cửa lúc</label>
                        <input class="form-control @error('open_time') is-invalid @enderror" id="open_time" name="open_time" type="time" value="{{ $value('open_time') }}" required>
                        @error('open_time')<div class="invalid-feedback">{{ $message }}</div>@enderror
                    </div>
                    <div class="col-sm-6">
                        <label class="form-label" for="close_time">Đóng cửa lúc</label>
                        <input class="form-control @error('close_time') is-invalid @enderror" id="close_time" name="close_time" type="time" value="{{ $value('close_time') }}" required>
                        @error('close_time')<div class="invalid-feedback">{{ $message }}</div>@enderror
                    </div>
                    <div class="col-12 form-text mt-1">Website dùng giờ này để nhận đặt món và đặt bàn. Dòng giờ mở cửa khách nhìn thấy lấy từ <a href="{{ route('admin.settings') }}">Cấu hình quán</a> nếu bạn đã điền ở đó.</div>
                </div>
                <div class="mb-3">
                    <label class="form-label" for="closed_dates">Ngày nghỉ lễ</label>
                    <textarea class="form-control @error('closed_dates') is-invalid @enderror" id="closed_dates" name="closed_dates" rows="2" maxlength="2000" placeholder="Ví dụ: 01/01/2027, 28/01/2027 - 02/02/2027">{{ old('closed_dates', $closedDatesText) }}</textarea>
                    @error('closed_dates')<div class="invalid-feedback">{{ $message }}</div>@enderror
                    <div class="form-text">Ghi ngày/tháng/năm, cách nhau bằng dấu phẩy; khoảng ngày nối bằng dấu gạch. Những ngày này website không nhận đơn mang đi và đặt bàn. Ngày đã qua tự bỏ đi khi lưu.</div>
                </div>
                <div class="mb-3">
                    <label class="form-label" for="closed_note">Thông báo ngày nghỉ</label>
                    <input class="form-control @error('closed_note') is-invalid @enderror" id="closed_note" name="closed_note" maxlength="200" value="{{ $value('closed_note') }}" placeholder="Ví dụ: Quán nghỉ Tết từ 28/1 đến hết 2/2">
                    @error('closed_note')<div class="invalid-feedback">{{ $message }}</div>@enderror
                    <div class="form-text">Hiện cạnh giờ mở cửa trên website. Để trống khi quán mở bình thường.</div>
                </div>
                <div>
                    <label class="form-label" for="best_seller_days">Tính món bán chạy trong (ngày)</label>
                    <input class="form-control @error('best_seller_days') is-invalid @enderror" id="best_seller_days" name="best_seller_days" type="number" min="1" max="365" value="{{ $value('best_seller_days') }}" required>
                    @error('best_seller_days')<div class="invalid-feedback">{{ $message }}</div>@enderror
                    <div class="form-text">Mục "Bán chạy" trên trang chủ xếp theo số ly bán ra trong chừng ấy ngày gần nhất.</div>
                </div>
            </div>
        </div>

        <div class="card mb-4">
            <div class="card-header"><h2 class="h6 mb-0"><i class="bi bi-bag-check me-2"></i>Đặt món mang đi</h2></div>
            <div class="card-body">
                <div class="mb-3">
                    <label class="form-label" for="online_order_enabled">Nhận đặt món trên website</label>
                    <select class="form-select @error('online_order_enabled') is-invalid @enderror" id="online_order_enabled" name="online_order_enabled">
                        <option value="1" @selected((string) $value('online_order_enabled') === '1')>Đang nhận</option>
                        <option value="0" @selected((string) $value('online_order_enabled') === '0')>Tạm dừng</option>
                    </select>
                    <div class="form-text">Khi tạm dừng, khách vẫn xem được thực đơn nhưng không gửi được đơn.</div>
                </div>
                <div>
                    <label class="form-label" for="pickup_lead_minutes">Thời gian chuẩn bị tối thiểu (phút)</label>
                    <input class="form-control @error('pickup_lead_minutes') is-invalid @enderror" id="pickup_lead_minutes" name="pickup_lead_minutes" type="number" min="0" max="240" value="{{ $value('pickup_lead_minutes') }}" required>
                    @error('pickup_lead_minutes')<div class="invalid-feedback">{{ $message }}</div>@enderror
                    <div class="form-text">Giờ lấy món sớm nhất khách chọn được là sau lúc đặt chừng ấy phút.</div>
                </div>
                <div class="mt-3">
                    <label class="form-label" for="pickup_slot_capacity">Số đơn tối đa cho mỗi giờ lấy</label>
                    <input class="form-control @error('pickup_slot_capacity') is-invalid @enderror" id="pickup_slot_capacity" name="pickup_slot_capacity" type="number" min="0" max="200" value="{{ $value('pickup_slot_capacity') }}">
                    @error('pickup_slot_capacity')<div class="invalid-feedback">{{ $message }}</div>@enderror
                    <div class="form-text">Mỗi mốc 15 phút nhận tối đa chừng ấy đơn online. Để 0 nếu không giới hạn.</div>
                </div>
            </div>
        </div>

        <div class="card">
            <div class="card-header"><h2 class="h6 mb-0"><i class="bi bi-calendar-check me-2"></i>Đặt bàn</h2></div>
            <div class="card-body">
                <div class="mb-3">
                    <label class="form-label" for="booking_enabled">Nhận đặt bàn trên website</label>
                    <select class="form-select @error('booking_enabled') is-invalid @enderror" id="booking_enabled" name="booking_enabled">
                        <option value="1" @selected((string) $value('booking_enabled') === '1')>Đang nhận</option>
                        <option value="0" @selected((string) $value('booking_enabled') === '0')>Tạm dừng</option>
                    </select>
                </div>
                <div class="row g-3">
                    <div class="col-sm-4">
                        <label class="form-label" for="booking_capacity">Số khách tối đa</label>
                        <input class="form-control @error('booking_capacity') is-invalid @enderror" id="booking_capacity" name="booking_capacity" type="number" min="1" max="500" value="{{ $value('booking_capacity') }}" required>
                        @error('booking_capacity')<div class="invalid-feedback">{{ $message }}</div>@enderror
                    </div>
                    <div class="col-sm-4">
                        <label class="form-label" for="booking_duration_minutes">Mỗi lượt ngồi (phút)</label>
                        <input class="form-control @error('booking_duration_minutes') is-invalid @enderror" id="booking_duration_minutes" name="booking_duration_minutes" type="number" min="15" max="480" value="{{ $value('booking_duration_minutes') }}" required>
                        @error('booking_duration_minutes')<div class="invalid-feedback">{{ $message }}</div>@enderror
                    </div>
                    <div class="col-sm-4">
                        <label class="form-label" for="booking_days_ahead">Đặt trước tối đa (ngày)</label>
                        <input class="form-control @error('booking_days_ahead') is-invalid @enderror" id="booking_days_ahead" name="booking_days_ahead" type="number" min="0" max="90" value="{{ $value('booking_days_ahead') }}" required>
                        @error('booking_days_ahead')<div class="invalid-feedback">{{ $message }}</div>@enderror
                    </div>
                </div>
                <div class="form-text">Tổng số khách đặt trước trong cùng một khung giờ không vượt quá "Số khách tối đa"; hai lượt cách nhau ít hơn "Mỗi lượt ngồi" được tính là cùng khung giờ. Đặt 0 ngày để chỉ nhận đặt trong ngày. Yêu cầu đặt bàn xem ở <a href="{{ route('c07.index') }}">Đặt bàn</a>.</div>
            </div>
        </div>
    </div>

    <div class="col-lg-6">
        <div class="card mb-4">
            <div class="card-header d-flex justify-content-between align-items-center gap-2">
                <h2 class="h6 mb-0"><i class="bi bi-book me-2"></i>Trang Giới thiệu</h2>
                <a class="small" href="{{ route('site.about') }}" target="_blank" rel="noopener">Xem trang</a>
            </div>
            <div class="card-body">
                <p class="text-muted small">Mục nào để trống sẽ không hiện trên website. Xuống dòng để tách đoạn. Chỉ ghi những thông tin quán đã kiểm chứng, nhất là về nguồn gốc nguyên liệu.</p>
                @foreach($aboutFields as $key => [$label, $max])
                <div class="{{ $loop->last ? '' : 'mb-3' }}">
                    <label class="form-label" for="{{ $key }}">{{ $label }}</label>
                    <textarea class="form-control @error($key) is-invalid @enderror" id="{{ $key }}" name="{{ $key }}" maxlength="{{ $max }}" rows="4">{{ $value($key) }}</textarea>
                    @error($key)<div class="invalid-feedback">{{ $message }}</div>@enderror
                    @isset($aboutHints[$key])<div class="form-text">{{ $aboutHints[$key] }}</div>@endisset
                </div>
                @endforeach
            </div>
        </div>

        <div class="card">
            <div class="card-header"><h2 class="h6 mb-0"><i class="bi bi-share me-2"></i>Mạng xã hội & bản đồ</h2></div>
            <div class="card-body">
                @foreach($linkFields as $key => [$label, $max, $placeholder])
                <div class="mb-3">
                    <label class="form-label" for="{{ $key }}">{{ $label }}</label>
                    <input class="form-control @error($key) is-invalid @enderror" id="{{ $key }}" name="{{ $key }}" type="url" inputmode="url" maxlength="{{ $max }}" value="{{ $value($key) }}" placeholder="{{ $placeholder }}">
                    @error($key)<div class="invalid-feedback">{{ $message }}</div>@enderror
                </div>
                @endforeach
                <div class="form-text">Dán đường dẫn đầy đủ bắt đầu bằng https://. Mục nào để trống sẽ không hiện biểu tượng.</div>
            </div>
        </div>
    </div>

    <div class="col-12">
        <div class="card">
            <div class="card-header d-flex flex-wrap justify-content-between align-items-center gap-2">
                <h2 class="h6 mb-0"><i class="bi bi-shield-check me-2"></i>Chính sách</h2>
                @if($settings['policies_updated_on'] ?? '')
                    <small class="text-muted">Cập nhật lần cuối: {{ \Carbon\Carbon::parse($settings['policies_updated_on'])->format('d/m/Y') }}</small>
                @endif
            </div>
            <div class="card-body">
                <div class="row g-4">
                    @foreach($policyPages as $key => $policy)
                    <div class="col-xl-4">
                        <div class="d-flex justify-content-between align-items-baseline gap-2">
                            <label class="form-label" for="{{ $key }}">{{ $policy['title'] }}</label>
                            <a class="small" href="{{ route('site.policy', $policy['slug']) }}" target="_blank" rel="noopener">Xem trang</a>
                        </div>
                        <textarea class="form-control @error($key) is-invalid @enderror" id="{{ $key }}" name="{{ $key }}" maxlength="10000" rows="10" placeholder="{{ $defaults[$key] ?? '' }}">{{ $value($key) }}</textarea>
                        @error($key)<div class="invalid-feedback">{{ $message }}</div>@enderror
                        <div class="form-text">Để trống sẽ dùng nội dung mặc định (chữ mờ trong ô). Ngày cập nhật tự đổi khi bạn sửa chính sách.</div>
                    </div>
                    @endforeach
                </div>
            </div>
        </div>
    </div>
</div>
<div class="mt-4"><button class="btn btn-primary"><i class="bi bi-check-lg me-1"></i> Lưu nội dung website</button></div>
</form>
</section>

<section class="tab-pane fade {{ $activeTab === 'anh' ? 'show active' : '' }}" id="anh" role="tabpanel" aria-labelledby="tab-anh" tabindex="0">
    <div class="card">
        <div class="card-header d-flex justify-content-between align-items-center gap-2">
            <h2 class="h6 mb-0"><i class="bi bi-images me-2"></i>Ảnh website</h2>
            <span class="badge text-bg-light border">{{ $photoCount }} ảnh</span>
        </div>
        <div class="card-body">
            <form method="post" action="{{ route('admin.website.photos.store') }}" enctype="multipart/form-data" class="row g-2 align-items-end mb-2">@csrf
                <div class="col-md-3">
                    <label class="form-label small" for="photo-group">Nhóm ảnh</label>
                    <select class="form-select form-select-sm @error('group') is-invalid @enderror" id="photo-group" name="group" required>
                        @foreach($photoGroups as $groupKey => $groupLabel)<option value="{{ $groupKey }}" @selected(old('group') === $groupKey)>{{ $groupLabel }}</option>@endforeach
                    </select>
                </div>
                <div class="col-md-4">
                    <label class="form-label small" for="photo-file">Ảnh</label>
                    <input class="form-control form-control-sm @error('photo') is-invalid @enderror" id="photo-file" name="photo" type="file" accept="image/jpeg,image/png,image/webp" required>
                </div>
                <div class="col-md-3">
                    <label class="form-label small" for="photo-caption">Chú thích</label>
                    <input class="form-control form-control-sm @error('caption') is-invalid @enderror" id="photo-caption" name="caption" maxlength="160" value="{{ old('caption') }}" placeholder="Không bắt buộc">
                </div>
                <div class="col-md-2 d-grid"><button class="btn btn-sm btn-primary"><i class="bi bi-upload me-1"></i> Tải ảnh lên</button></div>
            </form>
            <p class="form-text mb-4">JPG, PNG hoặc WebP, tối đa 4 MB. Ảnh đầu tiên của nhóm Banner trang chủ là ảnh nền phần đầu trang chủ; các ảnh banner sau hiện thành dải ảnh bên dưới. Ảnh Không gian quán và Thư viện ảnh hiện ở trang chủ và trang Giới thiệu. Ảnh đầu tiên của nhóm Ảnh đầu trang Giới thiệu nằm cạnh câu chuyện của quán, kèm chú thích.@if($canEditPhotos) Dùng nút mũi tên để đổi thứ tự ảnh trong nhóm.@endif</p>

            @foreach($photoGroups as $groupKey => $groupLabel)
                @php $groupPhotos = $photos[$groupKey] ?? collect(); @endphp
                <h3 class="h6 d-flex align-items-center gap-2 {{ $loop->first ? '' : 'mt-4' }}">{{ $groupLabel }} <span class="badge text-bg-light border fw-normal">{{ $groupPhotos->count() }} ảnh</span></h3>
                @if($groupPhotos->isEmpty())
                    <p class="text-muted small mb-0">Chưa có ảnh trong nhóm này.</p>
                @else
                    <div class="row g-3">
                        @foreach($groupPhotos as $photo)
                        <div class="col-6 col-md-4 col-xl-3">
                            <figure class="border rounded-3 overflow-hidden mb-0 h-100 d-flex flex-column">
                                <div class="ratio ratio-4x3 bg-body-secondary">
                                    <img src="{{ asset($photo->path) }}" alt="{{ $photo->caption ?: $groupLabel }}" class="object-fit-cover" loading="lazy">
                                </div>
                                <figcaption class="p-2 small d-flex flex-column gap-2 flex-grow-1">
                                    <span class="text-break" style="min-width:0">
                                        @if($groupKey === 'banner' && $loop->first)<span class="badge bg-primary-subtle text-primary-emphasis d-inline-block mb-1">Nền trang chủ</span><br>@endif
                                        @if($photo->caption){{ $photo->caption }}@else<span class="text-muted">Không có chú thích</span>@endif
                                    </span>
                                    <div class="d-flex flex-wrap align-items-center gap-1 mt-auto">
                                        @if($canEditPhotos)
                                            @if(! $loop->first)
                                            <form method="post" action="{{ route('admin.website.photos.update', $photo->id) }}">@csrf
                                                <input type="hidden" name="move" value="up">
                                                <button class="btn btn-sm btn-outline-secondary" title="Đưa lên trước" aria-label="Đưa ảnh lên trước"><i class="bi bi-arrow-left"></i></button>
                                            </form>
                                            @endif
                                            @if(! $loop->last)
                                            <form method="post" action="{{ route('admin.website.photos.update', $photo->id) }}">@csrf
                                                <input type="hidden" name="move" value="down">
                                                <button class="btn btn-sm btn-outline-secondary" title="Đưa ra sau" aria-label="Đưa ảnh ra sau"><i class="bi bi-arrow-right"></i></button>
                                            </form>
                                            @endif
                                            @if($groupKey === 'banner' && ! $loop->first)
                                            <form method="post" action="{{ route('admin.website.photos.update', $photo->id) }}">@csrf
                                                <input type="hidden" name="move" value="first">
                                                <button class="btn btn-sm btn-outline-primary" title="Dùng ảnh này làm nền trang chủ"><i class="bi bi-star me-1"></i>Làm nền</button>
                                            </form>
                                            @endif
                                        @endif
                                        <form method="post" action="{{ route('admin.website.photos.delete', $photo->id) }}" class="ms-auto" onsubmit="return confirm('Xóa ảnh này khỏi website?')">@csrf
                                            <button class="btn btn-sm btn-outline-danger" title="Xóa ảnh" aria-label="Xóa ảnh"><i class="bi bi-trash"></i></button>
                                        </form>
                                    </div>
                                    @if($canEditPhotos)
                                    <details>
                                        <summary class="text-muted">Sửa chú thích</summary>
                                        <form method="post" action="{{ route('admin.website.photos.update', $photo->id) }}" class="d-flex gap-1 mt-1">@csrf
                                            <label class="visually-hidden" for="caption-{{ $photo->id }}">Chú thích ảnh</label>
                                            <input class="form-control form-control-sm" id="caption-{{ $photo->id }}" name="caption" maxlength="160" value="{{ $photo->caption }}" placeholder="Không bắt buộc">
                                            <button class="btn btn-sm btn-outline-primary" title="Lưu chú thích" aria-label="Lưu chú thích"><i class="bi bi-check-lg"></i></button>
                                        </form>
                                    </details>
                                    @endif
                                </figcaption>
                            </figure>
                        </div>
                        @endforeach
                    </div>
                @endif
            @endforeach
        </div>
    </div>
</section>

<section class="tab-pane fade {{ $activeTab === 'bai-viet' ? 'show active' : '' }}" id="bai-viet" role="tabpanel" aria-labelledby="tab-bai-viet" tabindex="0">
    <div class="card">
        <div class="card-header d-flex justify-content-between align-items-center gap-2">
            <h2 class="h6 mb-0"><i class="bi bi-newspaper me-2"></i>Bài viết</h2>
            <a class="btn btn-sm btn-primary" href="{{ route('admin.website.posts.create') }}"><i class="bi bi-plus-lg me-1"></i> Bài viết mới</a>
        </div>
        @if($posts->isEmpty())
            <div class="card-body">
                <div class="empty-state">
                    <i class="bi bi-newspaper"></i>
                    <strong>Chưa có bài viết nào</strong>
                    <span>Đăng tin tức, sự kiện, khuyến mãi hoặc câu hỏi thường gặp để khách xem trên website.</span>
                    <a class="btn btn-sm btn-primary mt-2" href="{{ route('admin.website.posts.create') }}"><i class="bi bi-plus-lg me-1"></i> Viết bài đầu tiên</a>
                </div>
            </div>
        @else
            <div class="table-responsive">
                <table class="table table-hover align-middle mb-0">
                    <thead><tr><th>Tiêu đề</th><th>Loại</th><th>Trạng thái</th><th>Cập nhật</th><th class="text-end">Thao tác</th></tr></thead>
                    <tbody>
                    @foreach($posts as $post)
                        @php
                            $isPublished = $post->published_at !== null;
                            $expiresOn = $post->expires_on ? \Carbon\Carbon::parse($post->expires_on) : null;
                        @endphp
                        <tr>
                            <td style="min-width:14rem">
                                <a class="fw-semibold text-decoration-none" href="{{ route('admin.website.posts.edit', $post->id) }}">{{ $post->title }}</a>
                                @if($post->category)<div class="small text-muted">{{ $post->category }}</div>@endif
                            </td>
                            <td class="text-nowrap">
                                {{ $postTypes[$post->type] ?? $post->type }}
                                @if($post->type === 'event' && $post->event_starts_at)<div class="small text-muted"><i class="bi bi-calendar-event me-1"></i>{{ \Carbon\Carbon::parse($post->event_starts_at)->format('H:i d/m/Y') }}</div>@endif
                            </td>
                            <td class="text-nowrap">
                                <span class="badge {{ $isPublished ? 'bg-success-subtle text-success-emphasis' : 'bg-secondary-subtle text-secondary-emphasis' }}">{{ $isPublished ? 'Đã đăng' : 'Bản nháp' }}</span>
                                @if($expiresOn)<div class="small {{ $expiresOn->toDateString() < $today ? 'text-danger' : 'text-muted' }}">{{ $expiresOn->toDateString() < $today ? 'Đã hết hạn' : 'Hết hạn' }} {{ $expiresOn->format('d/m/Y') }}</div>@endif
                            </td>
                            <td class="small text-muted text-nowrap">{{ \Carbon\Carbon::parse($post->updated_at ?? $post->created_at)->format('d/m/Y H:i') }}</td>
                            <td class="text-end text-nowrap">
                                <a class="btn btn-sm btn-outline-secondary" href="{{ route('admin.website.posts.edit', $post->id) }}"><i class="bi bi-pencil me-1"></i>Sửa</a>
                                @if($isPublished && $post->type !== 'faq')
                                    <a class="btn btn-sm btn-outline-secondary" href="{{ route('site.post', $post->slug) }}" target="_blank" rel="noopener"><i class="bi bi-eye me-1"></i>Xem</a>
                                @elseif($isPublished)
                                    <a class="btn btn-sm btn-outline-secondary" href="{{ route('site.faq') }}" target="_blank" rel="noopener"><i class="bi bi-eye me-1"></i>Xem</a>
                                @endif
                                <form method="post" action="{{ route('admin.website.posts.delete', $post->id) }}" class="d-inline" onsubmit="return confirm('Xóa bài viết này? Không thể khôi phục.')">@csrf
                                    <button class="btn btn-sm btn-outline-danger"><i class="bi bi-trash me-1"></i>Xóa</button>
                                </form>
                            </td>
                        </tr>
                    @endforeach
                    </tbody>
                </table>
            </div>
        @endif
    </div>
</section>

<section class="tab-pane fade {{ $activeTab === 'danh-gia' ? 'show active' : '' }}" id="danh-gia" role="tabpanel" aria-labelledby="tab-danh-gia" tabindex="0">
    <div class="card">
        <div class="card-header d-flex justify-content-between align-items-center gap-2">
            <h2 class="h6 mb-0"><i class="bi bi-star me-2"></i>Đánh giá của khách</h2>
            <span class="badge {{ $pendingReviewCount > 0 ? 'bg-warning-subtle text-warning-emphasis' : 'text-bg-light border' }}">{{ $pendingReviewCount }} chờ duyệt</span>
        </div>
        @if($reviews->isEmpty())
            <div class="card-body"><div class="empty-state compact"><i class="bi bi-star"></i><span>Chưa có đánh giá nào. Đánh giá mới cần bạn duyệt trước khi hiện trên website.</span></div></div>
        @else
            <ul class="list-group list-group-flush">
                @foreach($reviews as $review)
                <li class="list-group-item">
                    <div class="d-flex flex-wrap justify-content-between align-items-start gap-3">
                        <div class="flex-grow-1" style="min-width:0">
                            <div class="d-flex flex-wrap align-items-center gap-2">
                                <span class="text-warning text-nowrap" role="img" aria-label="{{ $review->rating }} trên 5 sao">@for($star = 1; $star <= 5; $star++)<i class="bi {{ $star <= $review->rating ? 'bi-star-fill' : 'bi-star' }}"></i>@endfor</span>
                                <strong>{{ $review->author_name ?: 'Khách' }}</strong>
                                @if($review->verified)<span class="badge bg-success-subtle text-success-emphasis"><i class="bi bi-check2 me-1"></i>Đã dùng món</span>@endif
                            </div>
                            <div class="small text-muted mt-1">
                                {{ $review->kind === 'product' ? 'Món: '.($review->product_name ?? 'món đã xóa') : 'Đánh giá dịch vụ của quán' }}
                                · {{ \Carbon\Carbon::parse($review->created_at)->format('H:i d/m/Y') }}
                            </div>
                            @if($review->comment)<p class="mb-0 mt-2" style="white-space:pre-line">{{ $review->comment }}</p>@endif
                        </div>
                        <div class="d-flex flex-column align-items-end gap-2">
                            <span class="badge {{ $reviewStatusBadges[$review->status] ?? '' }}">{{ $reviewStatusLabels[$review->status] ?? $review->status }}</span>
                            <div class="d-flex gap-1">
                                @if($review->status !== 'approved')
                                <form method="post" action="{{ route('admin.website.reviews.moderate', $review->id) }}">@csrf
                                    <input type="hidden" name="status" value="approved">
                                    <button class="btn btn-sm btn-outline-success"><i class="bi bi-check2 me-1"></i>Duyệt</button>
                                </form>
                                @endif
                                @if($review->status !== 'hidden')
                                <form method="post" action="{{ route('admin.website.reviews.moderate', $review->id) }}">@csrf
                                    <input type="hidden" name="status" value="hidden">
                                    <button class="btn btn-sm btn-outline-secondary"><i class="bi bi-eye-slash me-1"></i>Ẩn</button>
                                </form>
                                @endif
                            </div>
                        </div>
                    </div>
                </li>
                @endforeach
            </ul>
            @if($reviews->count() >= 50)<div class="card-footer small text-muted">Đang hiện 50 đánh giá gần nhất, ưu tiên đánh giá chờ duyệt.</div>@endif
        @endif
    </div>
</section>

<section class="tab-pane fade {{ $activeTab === 'lien-he' ? 'show active' : '' }}" id="lien-he" role="tabpanel" aria-labelledby="tab-lien-he" tabindex="0">
    <div class="card">
        <div class="card-header d-flex justify-content-between align-items-center gap-2">
            <h2 class="h6 mb-0"><i class="bi bi-envelope me-2"></i>Liên hệ, góp ý & khiếu nại</h2>
            <span class="badge {{ $newMessageCount > 0 ? 'bg-danger-subtle text-danger-emphasis' : 'text-bg-light border' }}">{{ $newMessageCount }} chưa xử lý</span>
        </div>
        @if($messages->isEmpty())
            <div class="card-body"><div class="empty-state compact"><i class="bi bi-inbox"></i><span>Chưa có tin nhắn nào từ trang Liên hệ.</span></div></div>
        @else
            <ul class="list-group list-group-flush">
                @foreach($messages as $contactMessage)
                @php $isHandled = $contactMessage->status === 'handled'; @endphp
                <li class="list-group-item {{ $isHandled ? 'bg-body-tertiary' : '' }}">
                    <div class="d-flex flex-wrap justify-content-between align-items-start gap-3">
                        <div class="flex-grow-1" style="min-width:0">
                            <div class="d-flex flex-wrap align-items-center gap-2">
                                <span class="badge {{ $messageKindBadges[$contactMessage->kind] ?? 'text-bg-light border' }}">{{ $messageKinds[$contactMessage->kind] ?? $contactMessage->kind }}</span>
                                <strong>{{ $contactMessage->name }}</strong>
                                <span class="small text-muted">{{ $contactMessage->code }} · {{ \Carbon\Carbon::parse($contactMessage->created_at)->format('H:i d/m/Y') }}</span>
                            </div>
                            <div class="small mt-1 d-flex flex-wrap gap-3">
                                @if($contactMessage->email)<a href="mailto:{{ $contactMessage->email }}"><i class="bi bi-envelope me-1"></i>{{ $contactMessage->email }}</a>@endif
                                @if($contactMessage->phone)<a href="{{ \App\Support\Website::telHref($contactMessage->phone) }}"><i class="bi bi-telephone me-1"></i>{{ $contactMessage->phone }}</a>@endif
                                @if($contactMessage->order_code)<span class="text-muted"><i class="bi bi-receipt me-1"></i>Mã đơn: {{ $contactMessage->order_code }}</span>@endif
                            </div>
                            <p class="mb-0 mt-2" style="white-space:pre-line">{{ $contactMessage->message }}</p>
                        </div>
                        <div class="d-flex flex-column align-items-end gap-2">
                            @if($isHandled)
                                <span class="badge bg-success-subtle text-success-emphasis">Đã xử lý</span>
                                @if($contactMessage->handled_at)<small class="text-muted">{{ \Carbon\Carbon::parse($contactMessage->handled_at)->format('H:i d/m/Y') }}</small>@endif
                            @else
                                <span class="badge bg-warning-subtle text-warning-emphasis">Chưa xử lý</span>
                                <form method="post" action="{{ route('admin.website.messages.handle', $contactMessage->id) }}">@csrf
                                    <button class="btn btn-sm btn-outline-success"><i class="bi bi-check2 me-1"></i>Đã xử lý</button>
                                </form>
                            @endif
                        </div>
                    </div>
                </li>
                @endforeach
            </ul>
            @if($messages->count() >= 50)<div class="card-footer small text-muted">Đang hiện 50 tin gần nhất, ưu tiên tin chưa xử lý.</div>@endif
        @endif
    </div>
</section>

</div>
<script>
(() => {
    // Keep the owner on the tab they were using: the tab of the last action wins, then the link's #hash, then the last tab opened.
    const key = 'cafe-website-tab';
    const forced = '{{ $forcedTab ? $activeTab : '' }}';
    const show = (id) => {
        const button = id ? document.querySelector('#website-tabs [data-bs-target="#' + CSS.escape(id) + '"]') : null;
        if (button && ! button.classList.contains('active')) { button.click(); }
        return button !== null;
    };
    const hashTab = () => location.hash.length > 1 ? decodeURIComponent(location.hash.slice(1)) : '';
    document.addEventListener('DOMContentLoaded', () => {
        if (forced) { sessionStorage.setItem(key, forced); return; }
        if (show(hashTab())) { return; }
        show(sessionStorage.getItem(key) || '');
    });
    window.addEventListener('hashchange', () => show(hashTab()));
    document.querySelectorAll('#website-tabs [data-bs-toggle="tab"]').forEach((button) => button.addEventListener('shown.bs.tab', () => sessionStorage.setItem(key, button.dataset.bsTarget.slice(1))));
    document.querySelectorAll('[data-open-tab]').forEach((link) => link.addEventListener('click', (event) => {
        if (show(link.dataset.openTab)) {
            event.preventDefault();
            document.getElementById('website-tabs').scrollIntoView({ behavior: 'smooth', block: 'start' });
        }
    }));
})();
</script>
@endsection
