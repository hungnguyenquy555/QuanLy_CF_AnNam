<?php

namespace Tests\Feature\D11;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Serial number, place, warranty and an own depreciation period of an asset (D11.03..D11.10, D11.16).
 */
class D11WarrantyAndDepreciationDetailsTest extends TestCase
{
    use D11AssetTestHelpers;
    use RefreshDatabase;

    public function test_the_details_are_saved_shown_searched_and_edited(): void
    {
        $owner = $this->makeStaff('owner');
        $id = (int) $this->createAsset($owner, [
            'model' => 'Linea PB', 'serial_number' => 'LM-2026-0091', 'location' => 'Quầy bar tầng 1',
            'warranty_until' => now()->addDays(20)->toDateString(), 'warranty_terms' => 'Hãng bảo hành 12 tháng',
        ])->assertCreated()->json('data.id');
        $this->createAsset($owner, ['name' => 'Ghế gỗ', 'category' => 'espresso_machine', 'warranty_until' => now()->addDays(200)->toDateString()])->assertCreated();

        $this->get(route('d11.assets.show', $id))->assertOk()
            ->assertSee('LM-2026-0091')->assertSee('Linea PB')->assertSee('Hãng bảo hành 12 tháng')->assertSee('Bảo hành còn 20 ngày');
        $this->get(route('d11.index'))->assertOk()->assertSee('Sắp hết bảo hành trong 30 ngày tới')->assertSee('Còn bảo hành');
        $this->assertSame([$id], $this->getJson('/mgmt/d11?q=LM-2026')->assertOk()->json('data.*.id'));
        $this->assertSame([$id], $this->getJson('/mgmt/d11')->assertOk()->json('warranties.*.id'));

        $basics = ['name' => 'Máy pha', 'category' => 'espresso_machine', 'acquired_on' => now()->subMonths(2)->toDateString(), 'quantity' => 1];
        // A form without the new boxes leaves them as they are; an emptied box clears the value.
        $this->postJson(route('d11.assets.update', $id), $basics)->assertOk();
        $this->assertDatabaseHas('business_assets', ['id' => $id, 'serial_number' => 'LM-2026-0091']);
        $this->postJson(route('d11.assets.update', $id), $basics + ['serial_number' => '', 'warranty_until' => now()->subDay()->toDateString()])->assertOk();
        $this->assertDatabaseHas('business_assets', ['id' => $id, 'serial_number' => null, 'model' => 'Linea PB']);
        $this->get(route('d11.assets.show', $id))->assertOk()->assertSee('Đã hết bảo hành');
        $this->assertSame([], $this->getJson('/mgmt/d11')->assertOk()->json('warranties'));

        $this->postJson(route('d11.assets.update', $id), $basics + ['warranty_until' => now()->subYear()->toDateString()])->assertUnprocessable();
    }

    public function test_depreciation_follows_the_own_period_and_the_day_of_first_use(): void
    {
        $owner = $this->makeStaff('owner');
        $id = (int) $this->createAsset($owner, [
            'cost' => 24_000_000, 'acquired_on' => now()->startOfMonth()->subMonths(5)->toDateString(),
            'in_service_on' => now()->startOfMonth()->subMonths(2)->toDateString(), 'useful_life_months' => 24,
        ])->assertCreated()->json('data.id');

        $page = $this->getJson(route('d11.assets.show', $id))->assertOk();
        $this->assertSame(24, $page->json('data.depreciation.months'));
        $this->assertSame(3, $page->json('data.depreciation.months_elapsed'));
        $this->assertSame(3_000_000, $page->json('data.depreciation.accumulated'));
        $this->assertSame(21_000_000, $page->json('data.depreciation.book_value'));
        $this->assertCount(24, $page->json('depreciation_schedule'));
        $this->assertSame(now()->startOfMonth()->subMonths(2)->format('Y-m'), $page->json('depreciation_schedule.0.period'));
    }

    public function test_a_manager_without_money_rights_edits_the_details_but_not_the_period(): void
    {
        $id = (int) $this->createAsset($this->makeStaff('owner'), ['useful_life_months' => 24])->assertCreated()->json('data.id');
        $this->grantAssetsToManagers();
        $basics = ['name' => 'Máy pha', 'category' => 'espresso_machine', 'acquired_on' => now()->subMonths(2)->toDateString(), 'quantity' => 1];
        $this->actingAs($this->makeStaff('manager'));

        $this->get(route('d11.assets.show', $id))->assertOk()->assertDontSee('name="useful_life_months"', false);
        $this->postJson(route('d11.assets.update', $id), $basics + ['location' => 'Kho'])->assertOk()->assertJsonMissingPath('data.useful_life_months');
        $this->postJson(route('d11.assets.update', $id), $basics + ['useful_life_months' => 12])->assertForbidden();
        $this->assertSame(24, (int) DB::table('business_assets')->where('id', $id)->value('useful_life_months'));
    }
}
