<?php

use App\Filament\Pages\DoctorCompensation;
use App\Models\CashboxTransaction;
use App\Models\Doctor;
use App\Models\FinanceTransaction;
use App\Models\IsraeliSalaryPayoutCarryEntry;
use App\Models\LabCase;
use App\Models\PartnerFinanceTransaction;
use App\Models\Patient;
use App\Models\PatientGroup;
use App\Models\SalaryPayout;
use App\Models\SalarySettlement;
use App\Models\User;
use App\Services\IsraeliSalaryCarryService;
use App\Services\IsraeliSalaryPayoutCarry;
use App\Services\IsraeliSalaryPayoutService;
use App\Services\PartnerFinanceSummary;
use App\Services\SalaryRoundingClosureService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Symfony\Component\HttpKernel\Exception\HttpException;

uses(RefreshDatabase::class);

function roundingApproval(float $amount): array
{
    return ['confirmed' => true, 'expected_adjustment' => $amount, 'reason' => 'Owner approved salary rounding', 'large_confirmed' => true];
}

test('historical requested GEL balances close only after explicit Owner approval with strict ten GEL warning threshold', function (float $balance) {
    $s = ($this->settlement)(round(3900 + $balance, 2));
    $p = ($this->pay)($s, 1560);
    $original = $p->fresh()->getRawOriginal();
    $movements = PartnerFinanceTransaction::count();
    $approval = [...roundingApproval($balance), 'large_confirmed' => false];
    expect($this->service->remaining($s))->toBe($balance);
    if ($balance > 10) {
        expect(fn () => app(SalaryRoundingClosureService::class)->closeOutstanding($s->id, $approval, $this->owner))->toThrow(ValidationException::class);
        expect($s->roundingClosure()->exists())->toBeFalse();
        $approval['large_confirmed'] = true;
    }
    $closure = app(SalaryRoundingClosureService::class)->closeOutstanding($s->id, $approval, $this->owner);
    expect((float)$closure->adjustment_gel)->toBe($balance)
        ->and((float)$closure->original_outstanding_gel)->toBe($balance)
        ->and($this->service->remaining($s))->toBe(0.0)
        ->and($p->fresh()->getRawOriginal())->toBe($original)
        ->and(PartnerFinanceTransaction::count())->toBe($movements)
        ->and($this->credits->balances($this->doctor->id)['GEL'])->toBe(0.0);
})->with([20.0, 10.0, 1.15, 22.05]);

test('rounding checkbox is unchecked by default and historical closure action requires Owner',function(){
    $page=Livewire::test(\App\Filament\Resources\Doctors\Pages\ViewDoctor::class,['record'=>$this->doctor->id])
        ->mountAction(\Filament\Actions\Testing\TestAction::make('calculateSalary')->schemaComponent('compensation'))
        ->set('mountedActions.0.data.patient_group','israel-partner');
    expect((bool)$page->get('mountedActions.0.data.close_salary_rounding'))->toBeFalse()
        ->and((bool)$page->get('mountedActions.0.data.closure_confirmed'))->toBeFalse();
    $s=($this->settlement)(3920);($this->pay)($s,1560);
    $history=Livewire::test(\App\Filament\Resources\Doctors\Pages\ViewDoctor::class,['record'=>$this->doctor->id])
        ->mountAction('closeSalaryRounding',arguments:['settlement'=>$s->id])->callMountedAction()->assertHasActionErrors();
    expect($s->roundingClosure()->exists())->toBeFalse();
    $history->fillForm(roundingApproval(20))->callMountedAction()->assertHasNoActionErrors();
    expect($this->service->remaining($s))->toBe(0.0);
});

test('owner explicitly closes signed USD rounding without fictitious money or future carry', function ($usd, $adjustment) {
    $s = ($this->settlement)(3920);
    $original = $s->fresh()->getRawOriginal();
    $p = $this->service->payRemaining($s->id, [['source' => 'israeli', 'currency' => 'USD', 'amount' => $usd, 'exchange_rate' => 2.5]], (string) Str::uuid(), $this->owner, closure: roundingApproval($adjustment));
    expect((float) $p->actual_paid_gel)->toBe($usd * 2.5)->and((float) $p->total_gel)->toBe(min(3920.0, $usd * 2.5))
        ->and($this->service->remaining($s))->toBe(0.0)->and($this->credits->balances($this->doctor->id)['GEL'])->toBe(0.0)
        ->and((float) $s->roundingClosure()->first()->adjustment_gel)->toBe((float) $adjustment)
        ->and((float) PartnerFinanceTransaction::whereNotNull('salary_payout_allocation_id')->sole()->amount)->toBe((float) $usd)
        ->and($s->fresh()->getRawOriginal())->toBe($original)->and(SalarySettlement::unpaidAllocations()->whereKey($s->id)->exists())->toBeFalse();
})->with([[1560.0, 20.0], [1580.0, -30.0]]);

test('historical closure preserves all payout and cash rows and never issues additional money', function () {
    $s = ($this->settlement)(3920);
    $p = ($this->pay)($s, 1560);
    $original = $p->fresh()->getRawOriginal();
    $tables = ['salary_payouts', 'salary_payout_allocations', 'partner_finance_transactions', 'finance_transactions', 'cashbox_transactions', 'israeli_salary_payout_carry_entries'];
    $snapshot = fn () => collect($tables)->mapWithKeys(fn ($t) => [$t => DB::table($t)->orderBy('id')->get()->toJson()])->all();
    $before = $snapshot();
    app(SalaryRoundingClosureService::class)->closeOutstanding($s->id, roundingApproval(20), $this->owner);
    expect($this->service->remaining($s))->toBe(0.0)->and($snapshot())->toBe($before)->and($p->fresh()->getRawOriginal())->toBe($original);
    $entry=app(\App\Services\IsraeliDoctorPayoutHistory::class)->forDoctor($this->doctor->id)->first();
    expect($entry['remaining'])->toBe(0.0)->and((float)$entry['paid_basis'])->toBe(3900.0)->and($entry['settlement_rounding_adjustment_gel'])->toBe(20.0);
    expect(fn () => app(SalaryRoundingClosureService::class)->closeOutstanding($s->id, roundingApproval(20), $this->owner))->toThrow(ValidationException::class);
    expect(fn () => ($this->pay)($s, 8))->toThrow(ValidationException::class);
});

test('closure requires exact fresh amount explicit confirmation reason and additional large difference approval', function ($override) {
    $s = ($this->settlement)(3920);
    $approval = [...roundingApproval(20), ...$override];
    expect(fn () => $this->service->payRemaining($s->id, [['source' => 'israeli', 'currency' => 'USD', 'amount' => 1560, 'exchange_rate' => 2.5]], (string) Str::uuid(), $this->owner, closure: $approval))->toThrow(ValidationException::class);
    expect($s->payouts()->count())->toBe(0)->and(PartnerFinanceTransaction::whereNotNull('salary_payout_allocation_id')->count())->toBe(0);
})->with([[['confirmed' => false]], [['expected_adjustment' => 19]], [['large_confirmed' => false]], [['reason' => '']]]);

test('administrators cannot approve closure but normal partial payments remain available', function () {
    $s = ($this->settlement)(3920);
    $admin = User::factory()->create(['role' => User::ROLE_ADMINISTRATOR]);
    expect(fn () => $this->service->payRemaining($s->id, [['source' => 'israeli', 'currency' => 'USD', 'amount' => 1560, 'exchange_rate' => 2.5]], (string) Str::uuid(), $admin, closure: roundingApproval(20)))->toThrow(HttpException::class);
    ($this->pay)($s, 1560);
    expect($this->service->remaining($s))->toBe(20.0)->and($s->roundingClosure()->exists())->toBeFalse();
    expect(fn () => app(SalaryRoundingClosureService::class)->closeOutstanding($s->id, roundingApproval(20), $admin))->toThrow(HttpException::class);
});

beforeEach(function () {
    $this->travelTo('2026-11-17 12:00:00');
    Http::preventStrayRequests();
    Cache::put('nbg:official-rate:USD:2026-11-17', 2.5, now()->endOfDay());
    $this->actingAs($this->owner = User::factory()->create(['role' => User::ROLE_OWNER]));
    $this->doctor = Doctor::create(['first_name' => 'Rounded', 'last_name' => 'Doctor', 'is_active' => true,
        'compensation_percentage' => 40, 'israeli_lab_zircon_rate' => 4995]);
    $this->patient = Patient::create(['first_name' => 'Synthetic', 'last_name' => 'Israeli', 'patient_group_id' => PatientGroup::israelPartnerId()]);
    foreach (['cash', 'card'] as $method) {
        foreach (['USD', 'GEL'] as $currency) {
            $this->patient->partnerPayments()->create(['amount' => 20000, 'currency' => $currency,
                'payment_method' => $method, 'paid_at' => today()]);
        }
    }
    $this->service = app(IsraeliSalaryPayoutService::class);
    $this->credits = app(IsraeliSalaryPayoutCarry::class);
    $this->settlement = fn (float $gel, ?Doctor $doctor = null, string $method = 'cash') => SalarySettlement::create([
        'doctor_id' => ($doctor ?? $this->doctor)->id, 'period_start' => '2026-11-01', 'period_end' => '2026-11-17',
        'settled_at' => now(), 'patient_group_slug' => PatientGroup::ISRAEL_PARTNER_SLUG, 'currency' => 'GEL',
        'salary_total' => $gel, 'uses_allocations' => true, 'status' => 'confirmed', 'israeli_payment_method' => $method,
        'performed_total' => $gel, 'paid_amount' => 0, 'outstanding_amount' => 0, 'direct_expense_total' => 0,
        'base_total' => $gel, 'percentage' => 100,
    ]);
    $this->pay = fn (SalarySettlement $settlement, float $amount, string $currency = 'USD', float $rate = 2.5, ?string $key = null) => $this->service->payRemaining(
        $settlement->id, [['source' => 'israeli', 'currency' => $currency, 'amount' => $amount, 'exchange_rate' => $currency === 'USD' ? $rate : null]],
        $key ?? (string) Str::uuid(), $this->owner);
});

test('rounded USD payments settle only the salary and store the exact excess as a fixed GEL credit', function (float $dueUsd, float $advanceUsd, float $remainingUsd) {
    $settlement = ($this->settlement)($dueUsd * 2.5);
    $original = $settlement->fresh()->getRawOriginal();
    $payout = ($this->pay)($settlement, 2000);
    expect((float) $payout->actual_paid_gel)->toBe(5000.0)
        ->and((float) $payout->total_gel)->toBe(min($dueUsd, 2000) * 2.5)
        ->and((float) $payout->advance_created_gel)->toBe($advanceUsd * 2.5)
        ->and($this->credits->balances($this->doctor->id)['GEL'])->toBe($advanceUsd * 2.5)
        ->and($this->service->remaining($settlement))->toBe($remainingUsd * 2.5)
        ->and($settlement->fresh()->getRawOriginal())->toBe($original)
        ->and(PartnerFinanceTransaction::count())->toBe(1)
        ->and((float) PartnerFinanceTransaction::sole()->amount)->toBe(2000.0)
        ->and(app(PartnerFinanceSummary::class)->accountBalances()['cash']['USD'])->toBe(18000.0)
        ->and(FinanceTransaction::count())->toBe(0)->and(CashboxTransaction::count())->toBe(0);
})->with(['1998 paid 2000' => [1998.0, 2.0, 0.0], '2002 paid 2000' => [2002.0, 0.0, 2.0], '1995 paid 2000' => [1995.0, 5.0, 0.0]]);

test('future Israeli salary automatically uses the same doctors GEL credit without a second financial posting', function () {
    ($this->pay)(($this->settlement)(4995), 2000);
    $entry = IsraeliSalaryPayoutCarryEntry::sole()->getRawOriginal();
    $next = ($this->settlement)(3750);
    $payout = ($this->pay)($next, 1498);
    expect((float) $payout->advance_applied_gel)->toBe(5.0)->and((float) $payout->total_gel)->toBe(3750.0)
        ->and((float) $payout->actual_paid_gel)->toBe(3745.0)->and($this->service->remaining($next))->toBe(0.0)
        ->and($this->credits->balances($this->doctor->id)['GEL'])->toBe(0.0)
        ->and(IsraeliSalaryPayoutCarryEntry::oldest('id')->first()->getRawOriginal())->toBe($entry)
        ->and((float) PartnerFinanceTransaction::sum('amount'))->toBe(3498.0)
        ->and(PartnerFinanceTransaction::count())->toBe(2)->and(FinanceTransaction::count())->toBe(0);
});

test('a GEL credit keeps its original value when a future USD exchange rate changes', function () {
    ($this->pay)(($this->settlement)(4995), 2000);
    $next = ($this->settlement)(4500);
    $payout = ($this->pay)($next, 1498.33, 'USD', 3);
    expect((float) $payout->advance_applied_gel)->toBe(5.0)->and((float) $payout->actual_paid_gel)->toBe(4494.99)
        ->and($this->service->remaining($next))->toBe(0.01)->and($this->credits->balances($this->doctor->id)['GEL'])->toBe(0.0);
});

test('multiple rounded payouts replace consumed credit without double applying it', function () {
    ($this->pay)(($this->settlement)(4995), 2000); // 5 GEL credit.
    ($this->pay)(($this->settlement)(3750), 1500); // Apply 5; create 5 again.
    ($this->pay)(($this->settlement)(3750), 1505); // Apply 5; create 17.50.
    expect($this->credits->balances($this->doctor->id)['GEL'])->toBe(17.5);
    $last = ($this->settlement)(250);
    ($this->pay)($last, 93);
    expect($this->credits->balances($this->doctor->id)['GEL'])->toBe(0.0)->and($this->service->remaining($last))->toBe(0.0)
        ->and((float) IsraeliSalaryPayoutCarryEntry::where('kind', 'applied')->sum('amount_gel'))->toBe(-27.5);
});

test('partial payments remain outstanding across new periods and can be paid later', function () {
    $old = ($this->settlement)(5005);
    ($this->pay)($old, 2000);
    $new = ($this->settlement)(3750);
    ($this->pay)($new, 1000);
    expect($this->service->remaining($old))->toBe(5.0)->and($this->service->remaining($new))->toBe(1250.0)
        ->and($this->credits->balances($this->doctor->id)['GEL'])->toBe(0.0);
    ($this->pay)($old, 2);
    ($this->pay)($new, 500);
    expect($this->service->remaining($old))->toBe(0.0)->and($this->service->remaining($new))->toBe(0.0)
        ->and(PartnerFinanceTransaction::count())->toBe(4)->and(IsraeliSalaryPayoutCarryEntry::count())->toBe(0);
});

test('credit is isolated by doctor and cannot be used on a Clinic settlement', function () {
    ($this->pay)(($this->settlement)(4995), 2000);
    $other = Doctor::create(['first_name' => 'Other', 'last_name' => 'Recipient', 'is_active' => true]);
    $payout = ($this->pay)(($this->settlement)(3750, $other), 1500);
    expect((float) $payout->advance_applied_gel)->toBe(0.0)->and($this->credits->balances($this->doctor->id)['GEL'])->toBe(5.0)
        ->and($this->credits->balances($other->id)['GEL'])->toBe(0.0);
    $clinic = SalarySettlement::create(['doctor_id' => $this->doctor->id, 'period_start' => today(), 'period_end' => today(),
        'settled_at' => now(), 'salary_total' => 100, 'currency' => 'GEL', 'patient_group_slug' => PatientGroup::CLINIC_SLUG,
        'performed_total' => 100, 'paid_amount' => 0, 'outstanding_amount' => 0, 'direct_expense_total' => 0, 'base_total' => 100, 'percentage' => 100,
        'status' => 'confirmed', 'uses_allocations' => false]);
    expect(fn () => ($this->pay)($clinic, 40))->toThrow(ValidationException::class);
    expect($this->credits->balances($this->doctor->id)['GEL'])->toBe(5.0);
});

test('GEL payment and advance-only payment have one exact effect per actual cash allocation', function () {
    $first = ($this->pay)(($this->settlement)(1995), 2000, 'GEL');
    $next = ($this->settlement)(3);
    $payout = $this->service->payRemaining($next->id, [], (string) Str::uuid(), $this->owner);
    expect((float) $first->advance_created_gel)->toBe(5.0)->and((float) $payout->actual_paid_gel)->toBe(0.0)
        ->and((float) $payout->advance_applied_gel)->toBe(3.0)->and($this->credits->balances($this->doctor->id)['GEL'])->toBe(2.0)
        ->and(PartnerFinanceTransaction::count())->toBe(1)->and($this->service->remaining($next))->toBe(0.0);
});

test('bank payouts check and reduce only the Israeli bank balance', function () {
    ($this->pay)(($this->settlement)(4995, method: 'bank_transfer'), 2000);
    $balances = app(PartnerFinanceSummary::class)->accountBalances();
    expect($balances['bank']['USD'])->toBe(18000.0)->and($balances['cash']['USD'])->toBe(20000.0)
        ->and(PartnerFinanceTransaction::sole()->from_account)->toBe('bank')
        ->and(FinanceTransaction::count())->toBe(0)->and(CashboxTransaction::count())->toBe(0);
});

test('insufficient funds and Clinic sources cannot be used to fund an Israeli rounded payout', function (string $source, float $amount, string $method) {
    $settlement = ($this->settlement)(4995, method: $method);
    expect(fn () => $this->service->payRemaining($settlement->id,
        [['source' => $source, 'currency' => 'USD', 'amount' => $amount, 'exchange_rate' => 2.5]], (string) Str::uuid(), $this->owner))
        ->toThrow(ValidationException::class);
    expect(SalaryPayout::count())->toBe(0)->and(PartnerFinanceTransaction::count())->toBe(0)
        ->and(IsraeliSalaryPayoutCarryEntry::count())->toBe(0)->and(FinanceTransaction::count())->toBe(0);
})->with(['cash shortfall' => ['israeli', 20001.0, 'cash'], 'bank shortfall' => ['israeli', 20001.0, 'bank_transfer'],
    'Clinic rejected' => ['clinic', 2000.0, 'cash']]);

test('retry cannot duplicate salary expenses or credits and a new request cannot overpay a closed obligation', function () {
    $settlement = ($this->settlement)(4995);
    $key = (string) Str::uuid();
    $first = ($this->pay)($settlement, 2000, key: $key);
    $retry = ($this->pay)($settlement, 2000, key: $key);
    expect($retry->id)->toBe($first->id)->and(SalaryPayout::count())->toBe(1)
        ->and(IsraeliSalaryPayoutCarryEntry::count())->toBe(1)->and(PartnerFinanceTransaction::count())->toBe(1);
    expect(fn () => ($this->pay)($settlement, 2001, key: $key))->toThrow(ValidationException::class);
    expect(fn () => ($this->pay)($settlement, 2000))->toThrow(ValidationException::class);
    expect(fn () => IsraeliSalaryPayoutCarryEntry::sole()->update(['amount_gel' => 999]))->toThrow(ValidationException::class);
});

test('a carry insertion failure rolls back payout allocation and financial movement together', function () {
    $settlement = ($this->settlement)(4995);
    $event = 'eloquent.creating: '.IsraeliSalaryPayoutCarryEntry::class;
    Event::listen($event, fn () => throw new RuntimeException('Synthetic carry failure'));
    try {
        expect(fn () => ($this->pay)($settlement, 2000))->toThrow(RuntimeException::class);
    } finally {
        Event::forget($event);
    }
    expect(SalaryPayout::count())->toBe(0)->and(PartnerFinanceTransaction::count())->toBe(0)
        ->and(IsraeliSalaryPayoutCarryEntry::count())->toBe(0)->and($this->service->remaining($settlement))->toBe(4995.0)
        ->and(app(PartnerFinanceSummary::class)->accountBalances()['cash']['USD'])->toBe(20000.0);
});

test('the real salary modal accepts a rounded payout and the next modal deducts the GEL credit', function () {
    $case = LabCase::create(['doctor_id' => $this->doctor->id, 'patient_id' => $this->patient->id, 'source' => 'israeli', 'case_date' => today()]);
    $case->mainWorks()->create(['material' => 'zircon', 'quantity' => 1]);
    $page = Livewire::test(DoctorCompensation::class)->call('openDoctorSalary', $this->doctor->id, 'israeli');
    $key = array_key_first($page->get('mountedActions')[0]['data']['allocations']);
    $page->set("mountedActions.0.data.allocations.$key.currency", 'USD')
        ->set("mountedActions.0.data.allocations.$key.exchange_rate", 2.5)
        ->set("mountedActions.0.data.allocations.$key.amount", 2000)
        ->assertMountedActionModalSee(['5.00', __('salary-payout.new_advance')])->callMountedAction()->assertHasNoActionErrors();
    expect((float) SalarySettlement::sole()->salary_total)->toBe(4995.0)->and($this->credits->balances($this->doctor->id)['GEL'])->toBe(5.0);
    $this->doctor->update(['israeli_lab_zircon_rate' => 3750]);
    $later = LabCase::create(['doctor_id' => $this->doctor->id, 'patient_id' => $this->patient->id, 'source' => 'israeli', 'case_date' => today()]);
    $later->mainWorks()->create(['material' => 'zircon', 'quantity' => 1]);
    $next = Livewire::test(DoctorCompensation::class)->call('openDoctorSalary', $this->doctor->id, 'israeli');
    $row = collect($next->get('mountedActions')[0]['data']['allocations'])->first();
    expect($row['currency'])->toBe('GEL')->and((float) $row['amount'])->toBe(3745.0)->and($row['exchange_rate'])->toBeNull();
    $next->assertMountedActionModalSee([__('salary-payout.previous_advance'), __('salary-payout.advance_applied')]);
});

test('the existing legacy USD carry ledger remains separate from rounded GEL credits', function () {
    ($this->pay)(($this->settlement)(4995), 2000);
    expect(app(IsraeliSalaryCarryService::class)->balance($this->doctor->id))->toBe(0.0)
        ->and(DB::table('israeli_salary_carry_entries')->count())->toBe(0)
        ->and($this->credits->balances($this->doctor->id)['GEL'])->toBe(5.0);
});

test('partial work composition counts an applied rounding credit exactly once across later payouts', function () {
    ($this->pay)(($this->settlement)(4995), 2000);
    $this->doctor->update(['israeli_lab_zircon_rate' => 3750]);
    $case = LabCase::create(['doctor_id' => $this->doctor->id, 'patient_id' => $this->patient->id, 'source' => 'israeli', 'case_date' => today()]);
    $work = $case->mainWorks()->create(['material' => 'zircon', 'quantity' => 1]);
    $first = $this->service->finalizeAndPay($this->doctor->id, '2026-11-01', '2026-11-17', [$work->id],
        [['source' => 'israeli', 'currency' => 'USD', 'amount' => 1000, 'exchange_rate' => 2.5]], (string) Str::uuid(), $this->owner);
    $snapshot = $first->composition_snapshot;
    expect((float) $snapshot['items'][0]['rounding_advance_applied'])->toBe(5.0)
        ->and((float) $snapshot['items'][0]['remaining'])->toBe(1245.0);
    $last = ($this->pay)($first->settlement, 1245, 'GEL');
    expect((float) $last->composition_snapshot['items'][0]['paid'])->toBe(1245.0)
        ->and((float) $last->composition_snapshot['items'][0]['remaining'])->toBe(0.0)
        ->and((float) $last->composition_snapshot['remaining_after'])->toBe(0.0)
        ->and($first->fresh()->composition_snapshot)->toBe($snapshot);
});

it('opens nested Israeli history, payment details and explicit closure from both salary entry points', function (string $surface) {
    $settlement = ($this->settlement)(3920);
    $payout = ($this->pay)($settlement, 1560);
    $movements = PartnerFinanceTransaction::count();
    if ($surface === 'profile') {
        $page = Livewire::test(\App\Filament\Resources\Doctors\Pages\ViewDoctor::class, ['record' => $this->doctor->id])
            ->mountAction(\Filament\Actions\Testing\TestAction::make('calculateSalary')->schemaComponent('compensation'), ['source' => 'israeli']);
    } else {
        $page = Livewire::test(DoctorCompensation::class)->call('prepareDoctorSalary', $this->doctor->id)
            ->mountAction('calculateSalary', ['source' => 'israeli']);
    }
    $page->assertMountedActionModalDontSee('data-salary-settlement=', escape: false)
        ->mountAction('israeliSalaryHistory')
        ->assertSet('mountedActions.1.name', 'israeliSalaryHistory');
    expect($page->instance()->getMountedAction()->getModalContent()->render())->toContain('20.00');
    $page->mountAction('israeliPayoutDetails', ['key' => 'payout:'.$payout->id])
        ->assertSet('mountedActions.2.name', 'israeliPayoutDetails');
    expect($page->instance()->getMountedAction()->getModalContent()->render())->toContain('1,560.00');
    $page->unmountAction(false)
        ->mountAction('closeSalaryRounding', ['settlement' => $settlement->id])
        ->assertSet('mountedActions.2.name', 'closeSalaryRounding')
        ->assertMountedActionModalSee('ვადასტურებ 20 GEL კორექტირებას')
        ->unmountAction(false);
    expect($settlement->roundingClosure()->exists())->toBeFalse()
        ->and(PartnerFinanceTransaction::count())->toBe($movements);
    $page->mountAction('closeSalaryRounding', ['settlement' => $settlement->id])
        ->callMountedAction()->assertHasActionErrors()
        ->fillForm(roundingApproval(20))->callMountedAction()->assertHasNoErrors()
        ->assertSet('mountedActions.1.name', 'israeliSalaryHistory');
    expect($page->instance()->getMountedAction()->getModalContent()->render())->toContain('სრულად დახურული');
    expect($this->service->remaining($settlement))->toBe(0.0)
        ->and(PartnerFinanceTransaction::count())->toBe($movements)
        ->and(FinanceTransaction::count())->toBe(0)
        ->and(CashboxTransaction::count())->toBe(0);
    $page->mountAction('closeSalaryRounding', ['settlement' => $settlement->id])
        ->fillForm(roundingApproval(20))->callMountedAction()->assertHasActionErrors();
    expect($settlement->roundingClosure()->count())->toBe(1);
})->with(['profile', 'payroll']);

it('pays the remaining salary inside nested Israeli history and refreshes that history', function () {
    $settlement = ($this->settlement)(3920);
    ($this->pay)($settlement, 1560);
    $page = Livewire::test(DoctorCompensation::class)->call('prepareDoctorSalary', $this->doctor->id)
        ->mountAction('calculateSalary', ['source' => 'israeli'])
        ->mountAction('israeliSalaryHistory')
        ->mountAction('payIsraeliSalary', ['settlement' => $settlement->id])
        ->assertSet('mountedActions.2.name', 'payIsraeliSalary')
        ->callMountedAction()->assertHasNoErrors()
        ->assertSet('mountedActions.1.name', 'israeliSalaryHistory');
    expect($page->instance()->getMountedAction()->getModalContent()->render())->not->toContain('ნაშთის დახურვა');
    expect($this->service->remaining($settlement))->toBe(0.0)
        ->and($settlement->payouts()->count())->toBe(2)
        ->and((float) PartnerFinanceTransaction::where('currency', 'USD')->sum('amount'))->toBe(1560.0)
        ->and((float) PartnerFinanceTransaction::where('currency', 'GEL')->sum('amount'))->toBe(20.0)
        ->and($settlement->roundingClosure()->exists())->toBeFalse();
});

it('rejects unauthorized history mounting even when the hidden action name is submitted directly', function () {
    $admin = User::factory()->create(['role' => User::ROLE_ADMINISTRATOR]);
    $page = Livewire::actingAs($admin)->test(DoctorCompensation::class)->call('prepareDoctorSalary', $this->doctor->id)
        ->mountAction('calculateSalary', ['source' => 'israeli'])
        ->mountAction('israeliSalaryHistory');
    expect($page->get('mountedActions'))->toHaveCount(1);
    expect(\App\Models\SalaryRoundingClosure::count())->toBe(0);
});

it('rejects a settlement belonging to another doctor from the nested history closure action', function () {
    $other = Doctor::create(['first_name' => 'Another', 'last_name' => 'Doctor']);
    $settlement = ($this->settlement)(3920, $other);
    $page = Livewire::test(DoctorCompensation::class)->call('prepareDoctorSalary', $this->doctor->id)
        ->mountAction('calculateSalary', ['source' => 'israeli'])
        ->mountAction('israeliSalaryHistory');
    expect(fn () => $page->mountAction('closeSalaryRounding', ['settlement' => $settlement->id]))
        ->toThrow(\Illuminate\Database\Eloquent\ModelNotFoundException::class);
    expect($settlement->roundingClosure()->exists())->toBeFalse();
});

it('renders Israeli settlements newest first in the separate history modal', function () {
    $older = ($this->settlement)(100);
    $this->travel(1)->seconds();
    $newer = ($this->settlement)(200);
    $page = Livewire::test(DoctorCompensation::class)->call('prepareDoctorSalary', $this->doctor->id)
        ->mountAction('calculateSalary', ['source' => 'israeli'])->mountAction('israeliSalaryHistory');
    $html = $page->instance()->getMountedAction()->getModalContent()->render();
    expect(strpos($html, 'data-salary-settlement="'.$newer->id.'"'))->toBeLessThan(strpos($html, 'data-salary-settlement="'.$older->id.'"'));
});
