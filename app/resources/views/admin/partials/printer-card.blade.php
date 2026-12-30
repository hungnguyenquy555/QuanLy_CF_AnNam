<div class="card mt-4" id="printer">
    <div class="card-header d-flex justify-content-between align-items-center gap-2">
        <h2 class="h6 mb-0"><i class="bi bi-printer me-2"></i>Máy in hóa đơn &amp; phiếu pha chế</h2>
        @if($printerReady)
            <span class="badge bg-success-subtle text-success-emphasis"><i class="bi bi-check-circle me-1"></i>Đang bật</span>
        @else
            <span class="badge bg-secondary-subtle text-secondary-emphasis">Chưa bật</span>
        @endif
    </div>
    <div class="card-body">
        <p class="small text-muted mb-3">Máy in phải ở cùng mạng với máy chủ: có sẵn Wi-Fi, hoặc nối dây mạng vào cục Wi-Fi hay <strong>cục kích sóng Wi-Fi</strong> đặt cạnh máy in. Phiếu gửi thẳng từ máy chủ, không cần cài gì trên máy POS hay điện thoại.</p>
        @if(session('printer_card'))
            @foreach(['success' => 'check-circle', 'warning' => 'exclamation-triangle'] as $kind => $icon)
                @if(session($kind))
                    <div class="alert alert-{{ $kind }} py-2" role="status"><i class="bi bi-{{ $icon }} me-2"></i>{{ session($kind) }}</div>
                @endif
            @endforeach
        @endif
        @unless($printerCanDraw)
            <div class="alert alert-warning small py-2">Máy chủ chưa bật phần vẽ chữ nên chưa in được. Đóng cửa sổ web trên máy chủ rồi mở lại.</div>
        @endunless
        @if($lastPrint?->status === 'failed' && ! (session('printer_card') && session('success')))
            <div class="alert alert-warning small py-2">Lần in gần nhất ({{ \Illuminate\Support\Carbon::parse($lastPrint->updated_at)->format('H:i d/m/Y') }}) bị lỗi: {{ $lastPrint->last_error }}</div>
        @endif
        <div class="row g-4">
            <div class="col-lg-7">
                <form method="post" action="{{ route('admin.settings.printer.find') }}" class="d-flex flex-wrap align-items-center gap-2 mb-2">@csrf
                    <button class="btn btn-outline-primary text-nowrap"><i class="bi bi-search me-1"></i>Tìm máy in</button>
                    <span class="small text-muted">Web tự tìm và điền địa chỉ, bạn không phải gõ. Mất khoảng 3 giây.</span>
                </form>
                <details class="small mb-3" @if(session('printer_card') && session('warning')) open @endif>
                    <summary class="fw-semibold">Không tìm thấy máy in?</summary>
                    <ol class="mt-2 mb-0 ps-3">
                        <li>Máy in đã bật, dây mạng cắm chặt hai đầu: một đầu ở máy in, đầu kia ở cục Wi-Fi hoặc cục kích sóng Wi-Fi.</li>
                        <li>Cục kích sóng Wi-Fi phải nối vào đúng Wi-Fi mà máy chủ đang dùng.</li>
                        <li>Tắt máy in, giữ nút FEED rồi bật lại, thấy giấy chạy thì thả tay.@if($network['lanIp']) Dòng <strong>IP Address</strong> trên tờ vừa in phải bắt đầu bằng <strong>{{ \Illuminate\Support\Str::beforeLast($network['lanIp'], '.') }}.</strong> Nếu khác, phải đổi địa chỉ trong máy in trước.@endif</li>
                    </ol>
                </details>
                <form method="post" action="{{ route('admin.settings.printer') }}">@csrf
                    <div class="row g-3 mb-3">
                        <div class="col-sm-6">
                            <label class="form-label" for="printer_host">Địa chỉ IP máy in</label>
                            <input class="form-control @error('printer_host') is-invalid @enderror" id="printer_host" name="printer_host" maxlength="15" inputmode="decimal" placeholder="{{ $network['lanIp'] ? preg_replace('/\d+$/', '50', $network['lanIp']) : '192.168.1.50' }}" value="{{ old('printer_host', $settings['printer_host']) }}">
                            @error('printer_host')<div class="invalid-feedback">{{ $message }}</div>@enderror
                        </div>
                        <div class="col-6 col-sm-3">
                            <label class="form-label" for="printer_port">Cổng</label>
                            <input class="form-control" id="printer_port" name="printer_port" type="number" min="1" max="65535" value="{{ old('printer_port', $settings['printer_port']) }}" required>
                        </div>
                        <div class="col-6 col-sm-3">
                            <label class="form-label" for="printer_paper_mm">Khổ giấy</label>
                            <select class="form-select" id="printer_paper_mm" name="printer_paper_mm">
                                @foreach(['80', '58'] as $paper)<option value="{{ $paper }}" @selected((string) old('printer_paper_mm', $settings['printer_paper_mm']) === $paper)>{{ $paper }} mm</option>@endforeach
                            </select>
                        </div>
                    </div>
                    @foreach([
                        'printer_enabled' => 'Bật máy in này',
                        'printer_auto_ticket' => 'Tự in phiếu pha chế khi gửi món',
                        'printer_auto_receipt' => 'Tự in hóa đơn khi khách trả đủ tiền',
                        'printer_open_drawer' => 'Tự mở két khi thu tiền mặt (két cắm vào máy in)',
                    ] as $name => $label)
                        <input type="hidden" name="{{ $name }}" value="0">
                        <div class="form-check form-switch mb-2">
                            <input class="form-check-input" type="checkbox" role="switch" id="{{ $name }}" name="{{ $name }}" value="1" @checked((string) old($name, $settings[$name]) === '1')>
                            <label class="form-check-label" for="{{ $name }}">{{ $label }}</label>
                        </div>
                    @endforeach
                    <button class="btn btn-primary mt-2"><i class="bi bi-save me-1"></i>Lưu máy in</button>
                </form>
            </div>
            <div class="col-lg-5">
                <form method="post" action="{{ route('admin.settings.printer.test') }}" class="border rounded-3 p-3 bg-body-tertiary">@csrf
                    <div class="fw-semibold small mb-2">In thử</div>
                    <div class="form-check mb-3">
                        <input class="form-check-input" type="checkbox" id="open_drawer" name="open_drawer" value="1">
                        <label class="form-check-label small" for="open_drawer">Mở két luôn để thử</label>
                    </div>
                    <button class="btn btn-outline-primary" @disabled($settings['printer_host'] === '' || ! $printerCanDraw)><i class="bi bi-printer me-1"></i>In phiếu thử</button>
                    @if($settings['printer_host'] === '')<div class="form-text">Lưu địa chỉ máy in trước thì nút mới bấm được.</div>@endif
                </form>
            </div>
        </div>
    </div>
</div>
