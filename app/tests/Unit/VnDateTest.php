<?php

namespace Tests\Unit;

use App\Support\VnDate;
use Tests\TestCase;

class VnDateTest extends TestCase
{
    public function test_stored_dates_read_the_vietnamese_way_and_labels_pass_through(): void
    {
        $this->assertSame('16/12/2026', VnDate::show('2026-12-16'));
        $this->assertSame('16/12/2026 21:14', VnDate::show('2026-12-16 21:14:13'));
        $this->assertSame('17/12/2026 01:30', VnDate::show('2026-12-16T18:30:00Z'));
        $this->assertSame('—', VnDate::show(null));
        $this->assertSame('Đang mở', VnDate::show('', 'Đang mở'));
        $this->assertSame('Ngay lập tức', VnDate::show('Ngay lập tức'));
    }
}
