<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class CrmMarketingTest extends TestCase
{
    use RefreshDatabase;

    public function test_owner_can_use_crm_loyalty_voucher_and_cms_seo_core(): void
    {
        $owner = User::factory()->create([
            'role' => 'owner',
            'two_factor_confirmed_at' => now(),
        ]);
        $customerId = DB::table('customers')->insertGetId([
            'name' => 'Khách CRM',
            'email' => 'crm@example.test',
            'phone' => '0901234567',
            'password' => Hash::make('password123'),
            'marketing_email' => true,
            'marketing_sms' => false,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->actingAs($owner)->get('/admin/crm')->assertOk()->assertSee('CRM & Marketing');

        $this->actingAs($owner)->post('/admin/crm/customers/'.$customerId.'/loyalty', [
            'action' => 'add',
            'points' => 500,
            'note' => 'Mua hàng',
        ]);
        $this->assertDatabaseHas('customer_loyalty', [
            'customer_id' => $customerId,
            'points' => 500,
        ]);

        $this->actingAs($owner)->post('/admin/crm/vouchers', [
            'code' => 'CRM10',
            'name' => 'Giảm CRM',
            'type' => 'percent',
            'value' => 10,
            'min_order' => 100000,
            'usage_limit' => 100,
            'per_customer_limit' => 1,
        ]);
        $this->assertDatabaseHas('marketing_vouchers', ['code' => 'CRM10', 'active' => true]);

        $this->post('/ma-giam-gia/kiem-tra', [
            'code' => 'CRM10',
            'subtotal' => 200000,
        ])->assertOk()->assertJson([
            'ok' => true,
            'discount' => 20000,
        ]);

        $this->actingAs($owner)->post('/admin/website/posts', [
            'type' => 'news',
            'title' => 'Bài viết SEO',
            'category' => 'Tin quán',
            'excerpt' => 'Tóm tắt SEO',
            'body' => 'Nội dung kiểm thử',
            'publish' => '1',
            'meta_title' => 'Tiêu đề SEO riêng',
            'meta_description' => 'Mô tả SEO riêng',
            'robots_index' => '1',
        ])->assertRedirect();
        $this->assertDatabaseHas('site_posts', [
            'title' => 'Bài viết SEO',
            'meta_title' => 'Tiêu đề SEO riêng',
            'meta_description' => 'Mô tả SEO riêng',
        ]);

        $this->get('/robots.txt')->assertOk()->assertSee('Sitemap:');
        $this->get('/sitemap.xml')->assertOk()->assertSee('urlset');
    }
}
