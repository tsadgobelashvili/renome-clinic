<?php

use App\Filament\Pages\Finance;
use App\Models\User;
use App\Services\BogBusinessApiService;
use App\Services\Finance\CashMovementSearch;
use App\Services\Finance\CashOutflowReport;
use App\Services\Finance\EntryDetails;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->travelTo('2026-12-02 12:00:00');
    Http::preventStrayRequests();
    $this->actingAs(User::factory()->create(['role' => User::ROLE_OWNER]));
    $this->mock(BogBusinessApiService::class)->shouldReceive('currentBalance')->andReturn('0.00');
    $category = DB::table('expense_categories')->insertGetId(['name' => 'ლაბორატორია search', 'classification_dimension' => 'direction', 'classification_code' => 'search']);
    $subcategory = DB::table('expense_subcategories')->insertGetId(['name' => 'მოწყობილობა', 'expense_category_id' => $category]);
    $group = DB::table('purchase_product_groups')->insertGetId(['name' => 'Synthetic titanium', 'normalized_name' => 'synthetic titanium']);
    for ($i = 0; $i < 30; $i++) {
        DB::table('partner_finance_transactions')->insert(['source' => 'israeli', 'type' => 'expense', 'category' => 'materials',
            'expense_category_id' => $category, 'expense_subcategory_id' => $subcategory, 'purchase_product_group_id' => $group,
            'transacted_at' => '2026-12-02 10:00:00', 'from_account' => 'cash', 'currency' => 'USD', 'amount' => 200,
            'recipient' => 'Synthetic Recipient', 'notes' => 'DigitalOcean invoice '.$i]);
    }
    DB::table('partner_finance_transactions')->insert(['source' => 'israeli', 'type' => 'expense', 'category' => 'materials',
        'transacted_at' => '2026-11-01', 'from_account' => 'cash', 'currency' => 'USD', 'amount' => 200,
        'recipient' => 'Outside period', 'notes' => 'DigitalOcean']);
    $this->query = fn () => app(EntryDetails::class)->query(app(CashOutflowReport::class)->movements('2026-12-02', '2026-12-02'), searchable: true);
});

test('cash movement search matches full related metadata and labels before pagination', function (string $term) {
    DB::enableQueryLog();
    DB::flushQueryLog();
    $rows = app(CashMovementSearch::class)->apply(($this->query)(), $term)->paginate(25);
    expect($rows->total())->toBe(30)->and($rows->count())->toBe(25)
        ->and(DB::getQueryLog())->toHaveCount(2);
    DB::disableQueryLog();
})->with(['DIGITAL', 'ლაბორატორია', 'მოწყობილობა', 'materials', 'titanium', 'ნაღდი', 'recipient', '200', 'USD', 'Expense']);

test('search combines filters resets pagination updates full totals and preserves actual balances', function () {
    $page = Livewire::test(Finance::class)->set('dateFrom', '2026-12-02')->set('dateUntil', '2026-12-02')
        ->call('selectOverviewCard', 'cash')->set('businessSource', 'israeli')->set('overviewCurrency', 'USD');
    $balance = $page->viewData('liquidity');
    $page->assertSeeHtml('placeholder="ძებნა..."')->call('setPage', 2, 'overviewPage')
        ->assertViewHas('overviewDetails', fn ($rows) => $rows->count() === 5)->set('overviewSearch', 'digital')
        ->assertSeeHtml('aria-label="ძებნის გასუფთავება"')
        ->assertViewHas('overviewDetails', fn ($rows) => $rows->currentPage() === 1 && $rows->count() === 25)
        ->assertViewHas('cashMovementTotals', fn ($rows) => (float) $rows->first()->outflow === 6000.0)
        ->assertViewHas('liquidity', fn ($current) => $current['cash'] == $balance['cash'] && $current['totals'] == $balance['totals'])
        ->set('cashDirection', 'inflow')->assertViewHas('overviewDetails', fn ($rows) => $rows->count() === 0)
        ->set('cashDirection', 'outflow')->set('overviewSearch', 'not found')->assertViewHas('overviewDetails', fn ($rows) => $rows->count() === 0)
        ->set('overviewSearch', '')->assertViewHas('overviewDetails', fn ($rows) => $rows->count() === 25);
});

test('search values remain bound parameters', function () {
    expect(app(CashMovementSearch::class)->apply(($this->query)(), "' OR 1=1 --")->count())->toBe(0);
});
