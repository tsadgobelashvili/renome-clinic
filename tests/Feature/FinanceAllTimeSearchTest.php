<?php

use App\Filament\Pages\Finance;
use App\Models\User;
use App\Services\BogBusinessApiService;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;
use Tests\Fixtures\FinanceSearchStorage;

beforeEach(function () {
    FinanceSearchStorage::create(); // Guarded, fresh in-memory SQL fixture; no application database.
    Http::preventStrayRequests();
    $this->travelTo('2026-12-17 12:00:00');
    $this->actingAs(User::forceCreate(['name'=>'Search Owner','email'=>'search@example.test','role'=>'owner','is_active'=>true]));
    $this->mock(BogBusinessApiService::class)->shouldReceive('currentBalance')->andReturn('0.00');
});

function financeSearchExpense(string $date, string $text, float $amount = 10, string $currency = 'GEL'): int {
    return DB::table('finance_transactions')->insertGetId(['type'=>'expense','transaction_date'=>$date,'category'=>'test_search',
        'amount'=>$amount,'currency'=>$currency,'payment_method'=>'cash','cash_source'=>'current_cashier','description'=>$text,'note'=>$text,'created_by'=>auth()->id()]);
}

function financeSearchPeriod($page) {
    return $page->set('dateFrom','2026-12-10')->set('dateUntil','2026-12-17');
}

test('legacy expense search paginates past 200 without changing selected-period totals or balances', function () {
    for ($i=0;$i<225;$i++) financeSearchExpense(Carbon::parse('2024-01-01')->addMinutes($i)->toDateTimeString(),'Needle '.$i);
    financeSearchExpense('2026-12-17 10:00:00','Needle current',7);
    financeSearchExpense('2024-01-01 10:00:00','Needle USD',11,'USD');
    $page = financeSearchPeriod(Livewire::test(Finance::class))->set('historyMode','expenses');
    $totals = $page->viewData('totalsByCurrency'); $balances = $page->viewData('balancesBySource');
    $cashOut = $page->viewData('cashOutByCurrency');
    expect($page->viewData('historyPagination')->total())->toBe(1);
    $page->set('search','Needle')->assertSet('dateFrom','2026-12-10')->assertSet('dateUntil','2026-12-17')
        ->assertViewHas('totalsByCurrency',$totals)->assertViewHas('balancesBySource',$balances)->assertViewHas('cashOutByCurrency',$cashOut)
        ->assertSee(__('search.all_dates'))->assertSee(__('search.period_totals'));
    expect($page->viewData('historyPagination')->total())->toBe(226)->and($page->viewData('entries')->count())->toBe(25);
    $page->call('setPage',10,'historyPage');
    expect($page->viewData('entries'))->toHaveCount(1);
    $page->set('paymentMethod','bank_transfer'); expect($page->viewData('historyPagination')->total())->toBe(0);
    $page->set('paymentMethod','')->set('search','')->assertViewHas('totalsByCurrency',$totals)->assertSet('paginators.historyPage',1);
    expect($page->viewData('historyPagination')->total())->toBe(1);
});

test('legacy patient payments and cash movements search all dates with SQL pagination', function (string $mode) {
    if ($mode === 'payments') {
        $patient=DB::table('patients')->insertGetId(['first_name'=>'Historical','last_name'=>'Needle']);
        $visit=DB::table('visits')->insertGetId(['patient_id'=>$patient,'visit_date'=>'2024-01-01','currency'=>'GEL','total_price'=>5000]);
        for($i=0;$i<205;$i++) {
            $id=DB::table('payments')->insertGetId(['visit_id'=>$visit,'payment_date'=>'2024-01-01','amount'=>1,'currency'=>'GEL']);
            DB::table('payment_splits')->insert(['payment_id'=>$id,'payment_method'=>'cash','amount'=>1,'currency'=>'GEL']);
        }
    } else {
        for($i=0;$i<205;$i++) DB::table('partner_finance_transactions')->insert(['source'=>'israeli','type'=>'owner_withdrawal','transacted_at'=>Carbon::parse('2024-01-01')->addMinutes($i),
            'from_account'=>'cash','currency'=>'GEL','amount'=>1,'notes'=>'Needle','recipient'=>'Synthetic','created_by'=>auth()->id()]);
    }
    $page=financeSearchPeriod(Livewire::test(Finance::class))->set('historyMode',$mode);
    $totals=$page->viewData('totalsByCurrency');
    expect($page->viewData('historyPagination')->total())->toBe(0);
    $page->set('search','Needle')->assertViewHas('totalsByCurrency',$totals);
    expect($page->viewData('historyPagination')->total())->toBe(205);
    $page->call('setPage',9,'historyPage'); expect($page->viewData('entries'))->toHaveCount(5);
    $page->set('search',''); expect($page->viewData('historyPagination')->total())->toBe(0);
})->with(['payments','cash_flow']);

test('overview search expands only paginated details and leaves all selected-period figures unchanged', function (string $card) {
    financeSearchExpense('2026-12-17 10:00:00','Current expense',7);
    for($i=0;$i<205;$i++) financeSearchExpense(Carbon::parse('2024-01-01')->addMinutes($i)->toDateTimeString(),'Needle '.$i);
    $page=financeSearchPeriod(Livewire::test(Finance::class))->call('selectOverviewCard',$card);
    $keys=['figures','liquidity','expenseGroups','expenseSubgroups','outflowGroups','cashMovementTotals'];
    $snapshots=[]; foreach($keys as $key) $snapshots[$key]=json_encode($page->viewData($key));
    $page->set('overviewSearch','Needle')->assertSet('dateFrom','2026-12-10')->assertSet('dateUntil','2026-12-17');
    foreach($keys as $key) expect(json_encode($page->viewData($key)))->toBe($snapshots[$key]);
    $seen=[];
    for($n=1;$n<=9;$n++) {
        $page->call('setPage',$n,'overviewPage');
        foreach($page->viewData('overviewDetails') as $row) $seen[]=$row->entry_key;
    }
    expect(array_unique($seen))->toHaveCount(205);
    $page->set('overviewCurrency','USD'); expect($page->viewData('overviewDetails'))->toHaveCount(0);
    $page->set('overviewCurrency','')->set('overviewSearch','');
    foreach($keys as $key) expect(json_encode($page->viewData($key)))->toBe($snapshots[$key]);
})->with(['cash','expenses','cash_outflow']);

test('all-time Finance results remain forbidden to unauthorized staff',function () {
    $this->actingAs(User::forceCreate(['name'=>'Restricted','email'=>'restricted@example.test','role'=>'assistant','is_active'=>true]));
    Livewire::test(Finance::class)->assertForbidden();
});

test('legacy search keeps real exchange groups together without grouping unrelated expenses',function () {
    $category = array_key_first(App\Models\PartnerFinanceTransaction::USD_USAGE_CATEGORIES);
    for($i=0;$i<30;$i++) {
        $id=financeSearchExpense('2024-01-01 10:00:00','Needle '.$i,1);
        DB::table('finance_transactions')->where('id',$id)->update(['category'=>$category]);
    }
    $page=financeSearchPeriod(Livewire::test(Finance::class))->set('historyMode','expenses')->set('search','Needle');
    expect($page->viewData('historyPagination')->total())->toBe(30)->and($page->viewData('entries'))->toHaveCount(25);
    DB::table('partner_finance_transactions')->insert(['source'=>'clinic','type'=>'currency_exchange','transacted_at'=>'2024-01-01 10:00:00',
        'from_account'=>'cash','to_account'=>'cash','from_currency'=>'USD','from_amount'=>100,'to_currency'=>'GEL','to_amount'=>270,
        'exchange_rate'=>2.7,'notes'=>'Context parent','created_by'=>auth()->id()]);
    $page->call('$refresh');
    expect($page->viewData('historyPagination')->total())->toBe(1)->and($page->viewData('entries'))->toHaveCount(31)
        ->and($page->viewData('entries')->where('is_group_parent',true))->toHaveCount(1)
        ->and($page->viewData('entries')->where('is_group_child',true))->toHaveCount(30);
});

test('overview revenue card and exchange searches preserve period figures and restore dates', function (string $card) {
    if ($card === 'cash_outflow') {
        foreach (['2024-01-01','2026-12-17'] as $date) DB::table('partner_finance_transactions')->insert(['source'=>'israeli','type'=>'currency_exchange',
            'transacted_at'=>$date.' 10:00:00','from_account'=>'cash','to_account'=>'cash','from_currency'=>'USD','from_amount'=>10,
            'to_currency'=>'GEL','to_amount'=>27,'exchange_rate'=>2.7,'notes'=>'Needle exchange']);
    } else {
        $patient=DB::table('patients')->insertGetId(['first_name'=>'Needle','last_name'=>'Patient']);
        $visit=DB::table('visits')->insertGetId(['patient_id'=>$patient,'visit_date'=>'2024-01-01','currency'=>'GEL','total_price'=>5000]);
        foreach (['2024-01-01','2026-12-17'] as $date) {
            $id=DB::table('payments')->insertGetId(['visit_id'=>$visit,'payment_date'=>$date,'amount'=>10,'currency'=>'GEL','comment'=>'Needle payment']);
            DB::table('payment_splits')->insert(['payment_id'=>$id,'payment_method'=>'card','amount'=>10,'currency'=>'GEL']);
        }
    }
    $page=financeSearchPeriod(Livewire::test(Finance::class))->call('selectOverviewCard',$card);
    $figures=$page->viewData('figures');$balance=$page->viewData('liquidity');
    $key=$card==='cash_outflow'?'exchangeOperations':'overviewDetails';
    expect($page->viewData($key))->toHaveCount(1);
    $page->set('overviewSearch','Needle')->assertViewHas('figures',$figures)->assertViewHas('liquidity',$balance)
        ->assertSet('dateFrom','2026-12-10')->assertSet('dateUntil','2026-12-17');
    expect($page->viewData($key))->toHaveCount(2);
    $page->set('overviewSearch','')->assertViewHas('figures',$figures);
    expect($page->viewData($key))->toHaveCount(1);
})->with(['revenue','card','cash_outflow']);

test('cash result count follows all-time filtered rows on every page including zero results and clearing', function () {
    for ($i=0; $i<55; $i++) financeSearchExpense(Carbon::parse('2024-01-01')->addMinutes($i)->toDateTimeString(), 'CountNeedle '.$i);
    financeSearchExpense('2026-12-17 10:00:00', 'Period only', 7);
    $records = DB::table('finance_transactions')->orderBy('id')->get()->toJson();
    $page = financeSearchPeriod(Livewire::test(Finance::class))->call('selectOverviewCard','cash');
    $unchanged = [];
    foreach (['figures','liquidity','cashMovementTotals'] as $key) {
        $unchanged[$key] = json_encode($page->viewData($key));
    }
    expect($page->viewData('cashResultCount'))->toBe(1);
    $page->set('overviewSearch','CountNeedle');
    $seen = [];
    foreach ([1=>25, 2=>25, 3=>5] as $number=>$size) {
        $page->call('setPage',$number,'overviewPage');
        $details = $page->viewData('overviewDetails');
        expect($details)->toHaveCount($size)->and($page->viewData('cashResultCount'))->toBe(55);
        foreach ($unchanged as $key=>$snapshot) expect(json_encode($page->viewData($key)))->toBe($snapshot);
        $page->assertSee(__('finance-overview.cash_page', ['page'=>$number,'from'=>$details->firstItem(),'to'=>$details->lastItem(),'total'=>55]));
        foreach ($details as $row) $seen[] = $row->entry_key;
    }
    expect(array_unique($seen))->toHaveCount(55);
    $page->set('overviewSearch','NoSuchCashResult');
    expect($page->viewData('cashResultCount'))->toBe(0)->and($page->viewData('overviewDetails'))->toHaveCount(0);
    $page->assertSet('paginators.overviewPage',1)
        ->assertSee(__('finance-overview.cash_page', ['page'=>1,'from'=>0,'to'=>0,'total'=>0]));
    $page->set('overviewSearch','CountNeedle')->call('setPage',3,'overviewPage')->set('overviewSearch','');
    expect($page->viewData('cashResultCount'))->toBe(1)->and($page->viewData('overviewDetails'))->toHaveCount(1);
    $page->assertSet('paginators.overviewPage',1)->assertSet('dateFrom','2026-12-10')->assertSet('dateUntil','2026-12-17');
    foreach ($unchanged as $key=>$snapshot) expect(json_encode($page->viewData($key)))->toBe($snapshot);
    expect(DB::table('finance_transactions')->orderBy('id')->get()->toJson())->toBe($records);
});

test('cash result count preserves currency business direction type and classification filters', function () {
    for ($i=0; $i<5; $i++) financeSearchExpense('2024-01-01 10:00:00','FilterNeedle '.$i);
    financeSearchExpense('2024-01-01 10:00:00','FilterNeedle USD',10,'USD');
    $otherCategory = financeSearchExpense('2024-01-01 10:00:00','FilterNeedle different category');
    DB::table('finance_transactions')->where('id',$otherCategory)->update(['category'=>'rent']);
    $income = financeSearchExpense('2024-01-01 10:00:00','FilterNeedle inflow');
    DB::table('finance_transactions')->where('id',$income)->update(['type'=>'income']);
    DB::table('partner_finance_transactions')->insert(['source'=>'israeli','type'=>'expense','transacted_at'=>'2024-01-01 10:00:00',
        'from_account'=>'cash','currency'=>'GEL','amount'=>10,'category'=>'test_search','notes'=>'FilterNeedle Israeli']);
    $page = financeSearchPeriod(Livewire::test(Finance::class))->call('selectOverviewCard','cash')
        ->set('businessSource','clinic')->set('cashDirection','outflow')->set('overviewCurrency','GEL')
        ->set('overviewType','expense')->set('overviewClassification','test_search')->set('overviewSearch','FilterNeedle');
    expect($page->viewData('cashResultCount'))->toBe(5)->and($page->viewData('overviewDetails'))->toHaveCount(5);
    foreach ($page->viewData('overviewDetails') as $row) {
        expect($row->business_source)->toBe('clinic')->and($row->currency)->toBe('GEL')
            ->and($row->metric)->toBe('outflow')->and($row->detail_type)->toBe('expense')->and($row->detail_category)->toBe('test_search');
    }
    $page->set('overviewSearch','')->assertSet('businessSource','clinic')->assertSet('cashDirection','outflow')
        ->assertSet('overviewCurrency','GEL')->assertSet('overviewType','expense')->assertSet('overviewClassification','test_search');
    expect($page->viewData('cashResultCount'))->toBe(0);
});
