<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class SystemCoreTest extends TestCase
{
    use RefreshDatabase;

    public function test_owner_can_manage_system_core_modules(): void
    {
        $owner = User::factory()->create([
            'role' => 'owner',
            'two_factor_confirmed_at' => now(),
        ]);

        $this->actingAs($owner)
            ->get('/admin/system')
            ->assertOk()
            ->assertSee('Ma trận phân quyền')
            ->assertSee('Sao lưu');

        $this->actingAs($owner)->post('/admin/system/branches', [
            'name' => 'Chi nhánh Trung tâm',
            'code' => 'CENTER',
            'address' => '123 Đường Test',
            'phone' => '0901234567',
        ]);
        $this->assertDatabaseHas('branches', ['code' => 'CENTER']);

        $this->actingAs($owner)->post('/admin/system/permissions', [
            'allowed' => ['cashier|orders.pay', 'barista|kitchen.operate'],
        ]);
        $this->assertDatabaseHas('role_permissions', [
            'role' => 'cashier',
            'permission' => 'orders.pay',
            'allowed' => true,
        ]);

        $this->actingAs($owner)->post('/admin/system/notifications', [
            'title' => 'Thông báo kiểm thử',
            'message' => 'Hệ thống hoạt động bình thường.',
            'level' => 'success',
        ]);
        $this->assertDatabaseHas('system_notifications', [
            'title' => 'Thông báo kiểm thử',
            'level' => 'success',
        ]);

        Storage::fake('local');
        $this->actingAs($owner)->post('/admin/system/documents', [
            'kind' => 'invoice',
            'title' => 'Hóa đơn thử',
            'file' => UploadedFile::fake()->create('hoa-don.pdf', 20, 'application/pdf'),
        ]);
        $this->assertDatabaseHas('document_records', [
            'kind' => 'invoice',
            'title' => 'Hóa đơn thử',
            'status' => 'pending',
        ]);

        $this->actingAs($owner)->post('/admin/system/ai', [
            'kind' => 'daily_summary',
            'input_summary' => 'Doanh thu 10 triệu, 100 đơn.',
        ]);
        $this->assertDatabaseHas('ai_insights', [
            'kind' => 'daily_summary',
            'source' => 'rules',
        ]);
    }

    public function test_a_document_photo_is_read_with_the_ocr_program_named_in_the_config(): void
    {
        Storage::fake('local');
        // A stand-in for Tesseract that always reads the same text.
        $windows = PHP_OS_FAMILY === 'Windows';
        $program = Storage::disk('local')->path($windows ? 'ocr-thu.bat' : 'ocr-thu.sh');
        Storage::disk('local')->put(basename($program), $windows ? "@echo HOA DON 113000\r\n" : "#!/bin/sh\necho HOA DON 113000\n");
        chmod($program, 0755);
        config(['cafe.tesseract' => $program]);
        $owner = User::factory()->create(['role' => 'owner', 'two_factor_confirmed_at' => now()]);

        $this->actingAs($owner)->post('/admin/system/documents', [
            'kind' => 'invoice', 'title' => 'Hóa đơn chụp', 'file' => UploadedFile::fake()->createWithContent('hoa-don.png', base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg==')),
        ])->assertSessionHasNoErrors();

        $this->assertDatabaseHas('document_records', ['title' => 'Hóa đơn chụp', 'status' => 'extracted', 'extracted_text' => 'HOA DON 113000']);
    }
}
