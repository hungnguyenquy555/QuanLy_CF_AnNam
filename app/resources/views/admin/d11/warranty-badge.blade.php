@if($asset->warranty_days_left !== null)
    @if($asset->warranty_days_left < 0)
        <span class="badge bg-secondary-subtle text-secondary-emphasis">Đã hết bảo hành</span>
    @elseif($asset->warranty_days_left <= \App\Domains\Management\Services\D11_Asset\AssetService::WARRANTY_NOTICE_DAYS)
        <span class="badge bg-warning-subtle text-warning-emphasis">Bảo hành còn {{ $asset->warranty_days_left }} ngày</span>
    @else
        <span class="badge bg-success-subtle text-success-emphasis">Còn bảo hành</span>
    @endif
@endif
