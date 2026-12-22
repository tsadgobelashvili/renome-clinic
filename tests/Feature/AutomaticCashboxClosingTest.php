<?php

use App\Filament\Pages\Cashbox;
use App\Models\CashboxClosingAudit;
use App\Models\CashboxDay;
use App\Models\CashboxTransaction;
use App\Models\Doctor;
use App\Models\FinanceOpeningBalance;
use App\Models\FinanceTransaction;
use App\Models\Patient;
use App\Models\Payment;
use App\Models\User;
use App\Models\Visit;
use App\Services\AutomaticCashboxClosing;
use App\Services\CashboxCorrection;
use App\Services\Finance\OriginalRecordEditor;
use App\Services\FinanceManager;
use App\Services\PaymentProcessor;
use App\Support\CashboxManager;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Symfony\Component\HttpKernel\Exception\HttpException;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->travelTo('2026-12-22 23:59:00');
    $this->actingAs(User::factory()->create(['role' => 'owner']));
    config(['cashbox.automatic_closing_enabled' => true]);
    $this->manager = app(CashboxManager::class);
    $this->automatic = app(AutomaticCashboxClosing::class);
});

function automaticCashPayment(string $date = '2026-12-22', float $amount = 100): Payment
{
    $patient = Patient::create(['first_name' => 'Synthetic', 'last_name' => 'Cash']);
    $doctor = Doctor::create(['first_name' => 'Synthetic', 'last_name' => 'Doctor']);
    $visit = Visit::create(['patient_id' => $patient->id, 'doctor_id' => $doctor->id, 'visit_date' => $date,
        'visit_type' => 'treatment', 'total_price' => 1000, 'currency' => 'GEL']);

    return app(PaymentProcessor::class)->process(['visit_id' => $visit->id, 'amount' => $amount,
        'currency' => 'GEL', 'payment_date' => $date], [['payment_method' => 'cash', 'currency' => 'GEL', 'amount' => $amount]]);
}

function correctAutomaticCash(Payment $payment, float $amount, array $options = []): Payment
{
    return app(PaymentProcessor::class)->correct($payment, ['correction_reason' => 'Synthetic correction', ...$options],
        [['payment_method' => 'cash', 'currency' => 'GEL', 'amount' => $amount]]);
}

test('automatic close uses system cash and zero carry without a second withdrawal and cash addition consumes the pool', function () {
    automaticCashPayment();
    $day = $this->manager->dayFor('2026-12-22');
    $day->transactions()->create(['type' => 'other_income', 'payment_method' => 'cash', 'currency' => 'USD', 'amount' => 25, 'transaction_date' => now()]);
    expect($this->automatic->run())->toBe(1)->and($this->automatic->run())->toBe(0);
    $day->refresh();
    expect($day->automatically_closed)->toBeTrue()->and($day->actual_closing_balance)->toBe('100.00')
        ->and($day->actual_closing_balance_usd)->toBe('25.00')->and($day->carry_forward_balance)->toBe('0.00')
        ->and($day->closed_by)->toBeNull()->and($day->cash_withdrawal_total)->toBe('0.00')
        ->and(CashboxTransaction::where('type', 'cash_withdrawal')->count())->toBe(0)
        ->and($this->manager->retainedCashByCurrency())->toBe(['GEL' => 100.0, 'USD' => 25.0]);
    $this->travelTo('2026-12-23 09:00:00');
    $next = $this->manager->today();
    expect($next->opening_balance)->toBe('0.00');
    $this->manager->addOpeningBalance($next, 20, 5);
    expect($next->fresh()->opening_balance)->toBe('20.00')
        ->and($this->manager->retainedCashByCurrency())->toBe(['GEL' => 80.0, 'USD' => 20.0])
        ->and(CashboxClosingAudit::where('action', 'automatic_close')->count())->toBe(1)
        ->and(CashboxClosingAudit::where('action', 'cash_addition')->count())->toBe(1);
});

test('missed eligible closures include empty days in chronological order and never touch earlier days', function () {
    $older = $this->manager->dayFor('2026-12-21');
    $this->manager->close($older, 0, 0);
    $snapshot = $older->fresh()->getAttributes();
    $this->travelTo('2026-12-25 09:00:00');
    expect($this->automatic->run())->toBe(3)
        ->and(CashboxDay::where('automatically_closed', true)->orderBy('date')->get()->map(fn ($d) => $d->date->toDateString())->all())
        ->toBe(['2026-12-22', '2026-12-23', '2026-12-24'])
        ->and($older->fresh()->getAttributes())->toBe($snapshot)
        ->and(CashboxDay::whereDate('date', '2026-12-25')->exists())->toBeFalse();
});

test('activation and Tbilisi minute and midnight boundaries are explicit', function () {
    $this->travelTo('2026-12-21 23:59:00');
    expect($this->automatic->run())->toBe(0);
    $this->travelTo('2026-12-22 23:58:59');
    expect($this->automatic->run())->toBe(0);
    $this->travelTo('2026-12-22 23:59:00');
    expect($this->automatic->run(new DateTimeImmutable('2026-12-22 19:59:00 UTC')))->toBe(1);
    $this->travelTo('2026-12-23 00:00:01');
    expect($this->automatic->run())->toBe(0)->and(CashboxDay::whereDate('date', '2026-12-23')->exists())->toBeFalse();
});

test('disabled automation does not create days', function () {
    config(['cashbox.automatic_closing_enabled' => false]);
    expect($this->automatic->run())->toBe(0)->and(CashboxDay::count())->toBe(0);
    $this->artisan('cashbox:close-due')->assertSuccessful();
});

test('already manually closed days are skipped without rewriting their counts or discrepancy', function () {
    automaticCashPayment();
    $day = $this->manager->today();
    $this->manager->close($day, 90, 20, 'Original count');
    $snapshot = $day->fresh()->getAttributes();
    expect($this->automatic->run())->toBe(0)->and($day->fresh()->getAttributes())->toBe($snapshot)
        ->and($this->manager->retainedCashByCurrency()['GEL'])->toBe(70.0);
});

test('preactivation operational open days block catchup instead of being automatically backfilled', function () {
    automaticCashPayment('2026-12-21');
    expect(fn () => $this->automatic->run())->toThrow(ValidationException::class);
    expect(CashboxDay::whereDate('date', '2026-12-21')->sole()->status)->toBe('open')
        ->and(CashboxDay::where('automatically_closed', true)->count())->toBe(0);
});

test('negative balances stop catchup and sanitize failure logs', function () {
    Log::spy();
    $day = $this->manager->today();
    $day->transactions()->create(['type' => 'expense', 'payment_method' => 'cash', 'currency' => 'GEL', 'amount' => 10,
        'description' => 'Sensitive synthetic description', 'transaction_date' => now()]);
    $this->travelTo('2026-12-24 09:00:00');
    expect(fn () => $this->automatic->run())->toThrow(RuntimeException::class);
    expect($day->fresh()->status)->toBe('open')->and(CashboxDay::count())->toBe(1);
    Log::shouldHaveReceived('error')->once()->with('Cashbox automatic closing requires Owner review',
        ['business_date' => '2026-12-22', 'exception_class' => RuntimeException::class]);
});

test('stale manual closing cannot close an already automatically closed day twice', function () {
    automaticCashPayment();
    $stale = $this->manager->today();
    $this->automatic->run();
    expect(fn () => $this->manager->close($stale, 100, 50))->toThrow(ValidationException::class);
    expect($stale->fresh()->carry_forward_balance)->toBe('0.00')->and(CashboxClosingAudit::count())->toBe(1);
});

test('authorized increases and decreases reconcile an automatic closing and pool without changing later zero openings', function () {
    $payment = automaticCashPayment();
    $this->automatic->run();
    $this->travelTo('2026-12-24 09:00:00');
    $this->automatic->run();
    $next = $this->manager->today();
    foreach ([150, 80] as $amount) {
        correctAutomaticCash($payment, $amount);
        $day = $this->manager->dayFor('2026-12-22');
        expect($day->expected_closing_balance)->toBe(number_format($amount, 2, '.', ''))
            ->and($day->actual_closing_balance)->toBe(number_format($amount, 2, '.', ''))
            ->and($day->carry_forward_balance)->toBe('0.00')->and($next->fresh()->opening_balance)->toBe('0.00')
            ->and($this->manager->retainedCashByCurrency()['GEL'])->toBe((float) $amount);
    }
    expect(CashboxClosingAudit::where('action', 'owner_correction')->count())->toBe(2)
        ->and(CashboxTransaction::where('type', 'cash_withdrawal')->count())->toBe(0);
});

test('moving a corrected receipt reconciles both automatic closing dates', function () {
    $payment = automaticCashPayment();
    $this->travelTo('2026-12-23 23:59:00');
    $this->automatic->run();
    correctAutomaticCash($payment, 120, ['payment_date' => '2026-12-23']);
    expect($this->manager->dayFor('2026-12-22')->actual_closing_balance)->toBe('0.00')
        ->and($this->manager->dayFor('2026-12-23')->actual_closing_balance)->toBe('120.00')
        ->and($this->manager->retainedCashByCurrency()['GEL'])->toBe(120.0)
        ->and(CashboxTransaction::where('payment_id', $payment->id)->count())->toBe(1);
});

test('manual discrepancies block unreviewed corrections atomically and reviewed corrections preserve counted cash and audit evidence', function () {
    $payment = automaticCashPayment();
    $day = $this->manager->today();
    $this->manager->close($day, 90, 20);
    $this->travelTo('2026-12-23 09:00:00');
    $next = $this->manager->today();
    expect(fn () => correctAutomaticCash($payment, 120))->toThrow(ValidationException::class);
    expect($payment->fresh()->amount)->toBe('100.00')->and($day->fresh()->expected_closing_balance)->toBe('100.00');
    correctAutomaticCash($payment, 120, ['review_manual_closing' => true]);
    expect($day->fresh()->actual_closing_balance)->toBe('90.00')->and($day->fresh()->expected_closing_balance)->toBe('120.00')
        ->and($day->fresh()->summary()['difference'])->toBe(-30.0)->and($day->fresh()->carry_forward_balance)->toBe('20.00')
        ->and($next->fresh()->opening_balance)->toBe('20.00')->and($this->manager->retainedCashByCurrency()['GEL'])->toBe(70.0);
    $audit = CashboxClosingAudit::where('action', 'owner_correction')->sole();
    expect((float) $audit->before_values['days'][$day->id]['actual_closing_balance'])->toBe(90.0)
        ->and((float) $audit->before_values['days'][$day->id]['expected_closing_balance'])->toBe(100.0)
        ->and($audit->reason)->toBe('Synthetic correction')->and($audit->user_id)->toBe(auth()->id());
    expect(fn () => $audit->update(['reason' => 'erase']))->toThrow(LogicException::class);
});

test('creating a new manual discrepancy also requires explicit review', function () {
    $payment = automaticCashPayment();
    $this->manager->close($this->manager->today(), 100, 30);
    expect(fn () => correctAutomaticCash($payment, 150))->toThrow(ValidationException::class);
    expect($payment->fresh()->amount)->toBe('100.00');
});

test('corrections that invalidate an existing cash addition are rolled back', function () {
    $payment = automaticCashPayment();
    $this->automatic->run();
    $this->travelTo('2026-12-23 09:00:00');
    $next = $this->manager->today();
    $this->manager->addOpeningBalance($next, 80);
    expect(fn () => correctAutomaticCash($payment, 20))->toThrow(ValidationException::class);
    expect($payment->fresh()->amount)->toBe('100.00')->and($next->fresh()->opening_balance)->toBe('80.00')
        ->and(CashboxClosingAudit::where('action', 'owner_correction')->count())->toBe(0);
});

test('explicit Owner closing correction preserves cash additions and updates a dependent automatic day', function () {
    automaticCashPayment();
    $day = $this->manager->today();
    $this->manager->close($day, 100, 20);
    $this->travelTo('2026-12-23 23:59:00');
    $next = $this->manager->today();
    $this->manager->addOpeningBalance($next, 10);
    $this->automatic->run();
    app(CashboxCorrection::class)->correctClosing($day, ['actual_closing_balance' => 100, 'actual_closing_balance_usd' => 0,
        'carry_forward_balance' => 30, 'carry_forward_balance_usd' => 0, 'correction_reason' => 'Reviewed carry', 'review_manual_closing' => true]);
    expect($day->fresh()->actual_closing_balance)->toBe('100.00')->and($day->fresh()->carry_forward_balance)->toBe('30.00')
        ->and($next->fresh()->opening_balance)->toBe('40.00')->and($next->fresh()->actual_closing_balance)->toBe('40.00')
        ->and($next->fresh()->carry_forward_balance)->toBe('0.00')->and($this->manager->retainedCashByCurrency()['GEL'])->toBe(100.0);
});

test('invalid carry and missing reasons never change a closing', function () {
    $payment = automaticCashPayment();
    $this->automatic->run();
    expect(fn () => app(PaymentProcessor::class)->correct($payment, [], [['payment_method' => 'cash', 'currency' => 'GEL', 'amount' => 120]]))
        ->toThrow(ValidationException::class);
    $day = $this->manager->today();
    expect(fn () => app(CashboxCorrection::class)->correctClosing($day, ['correction_reason' => 'Not reviewed']))->toThrow(ValidationException::class);
    expect($day->fresh()->actual_closing_balance)->toBe('100.00');
});

test('closed day corrections are Owner only and direct source writes cannot bypass reconciliation', function () {
    $payment = automaticCashPayment();
    $this->automatic->run();
    $this->actingAs(User::factory()->create(['role' => 'administrator']));
    expect(fn () => correctAutomaticCash($payment, 120))->toThrow(HttpException::class);
    $this->actingAs(User::factory()->create(['role' => 'owner']));
    expect(fn () => $payment->fresh()->update(['amount' => 120]))->toThrow(ValidationException::class);
    expect(fn () => $payment->fresh()->splits()->first()->update(['amount' => 120]))->toThrow(ValidationException::class);
    expect($payment->fresh()->amount)->toBe('100.00');
});

test('existing original record workflow corrects closed cash finance with reason and preserves unrelated records', function () {
    automaticCashPayment();
    $finance = app(FinanceManager::class)->create(['type' => 'income', 'category' => 'other_income', 'amount' => 50,
        'currency' => 'GEL', 'cash_source' => 'current_cashier', 'payment_method' => 'cash', 'transaction_date' => now()]);
    $unrelated = FinanceTransaction::create(['type' => 'income', 'category' => 'other_income', 'amount' => 55,
        'currency' => 'GEL', 'payment_method' => 'bank_transfer', 'transaction_date' => now()->subDays(2)]);
    $snapshot = $unrelated->fresh()->getAttributes();
    $this->automatic->run();
    app(OriginalRecordEditor::class)->update('finance:'.$finance->id, ['amount' => 70, 'correction_reason' => 'Receipt corrected']);
    expect($this->manager->today()->actual_closing_balance)->toBe('170.00')
        ->and($finance->fresh()->amount)->toBe('70.00')->and($unrelated->fresh()->getAttributes())->toBe($snapshot);
});

test('voiding a closed receipt is an audited soft delete with automatic reconciliation', function () {
    $payment = automaticCashPayment();
    $this->automatic->run();
    app(PaymentProcessor::class)->void($payment, ['correction_reason' => 'Duplicate receipt reviewed']);
    expect(Payment::withTrashed()->find($payment->id)->trashed())->toBeTrue()
        ->and($this->manager->today()->actual_closing_balance)->toBe('0.00')
        ->and(CashboxClosingAudit::where('action', 'owner_correction')->count())->toBe(1);
});

test('automatic labels and Owner correction controls render without exposing them to other users', function () {
    automaticCashPayment();
    $this->automatic->run();
    app()->setLocale('en');
    Livewire::test(Cashbox::class)->assertSee('Automatic closing')->assertSee('Closing audit history');
    app()->setLocale('ka');
    Livewire::test(Cashbox::class)->assertSee('ავტომატური დახურვა');
});

test('catchup removes a proven inherited carry from a workspace created before the missed day', function () {
    $older = $this->manager->dayFor('2026-12-21');
    $older->update(['opening_balance' => 100]);
    $this->manager->close($older, 100, 40);
    $this->travelTo('2026-12-24 09:00:00');
    $later = $this->manager->today();
    $this->manager->addOpeningBalance($later, 10);
    expect($later->fresh()->opening_balance)->toBe('50.00');
    expect($this->automatic->run())->toBe(2);
    expect($this->manager->dayFor('2026-12-22')->actual_closing_balance)->toBe('40.00')
        ->and($this->manager->dayFor('2026-12-23')->actual_closing_balance)->toBe('0.00')
        ->and($later->fresh()->opening_balance)->toBe('10.00')
        ->and($this->manager->retainedCashByCurrency()['GEL'])->toBe(90.0);
});

test('catchup never rewrites a subsequent manual count with a carry dependency', function () {
    $older = $this->manager->dayFor('2026-12-21');
    $older->update(['opening_balance' => 100]);
    $this->manager->close($older, 100, 40);
    $this->travelTo('2026-12-23 23:59:00');
    $later = $this->manager->today();
    $this->manager->close($later, 40, 0);
    $before = $later->fresh()->getAttributes();
    expect(fn () => $this->automatic->run())->toThrow(ValidationException::class);
    expect($later->fresh()->getAttributes())->toBe($before)
        ->and(CashboxDay::whereDate('date', '2026-12-22')->exists())->toBeFalse();
});

test('cash additions survive closing a prior day and actual withdrawals remain original movements', function () {
    $reserve = $this->manager->dayFor('2026-12-20');
    $reserve->update(['opening_balance' => 200]);
    $this->manager->close($reserve, 200, 0);
    $prior = $this->manager->dayFor('2026-12-21');
    $prior->transactions()->create(['type' => 'other_income', 'amount' => 100, 'currency' => 'GEL', 'payment_method' => 'cash', 'transaction_date' => $prior->date]);
    $today = $this->manager->today();
    $this->manager->addOpeningBalance($today, 30);
    $this->manager->close($prior, 100, 20);
    expect($today->fresh()->opening_balance)->toBe('50.00');
    $withdrawal = $today->transactions()->create(['type' => 'cash_withdrawal', 'amount' => 10, 'currency' => 'GEL', 'payment_method' => 'cash', 'transaction_date' => now()]);
    $before = $withdrawal->fresh()->getAttributes();
    $this->automatic->run();
    expect($today->fresh()->actual_closing_balance)->toBe('40.00')
        ->and($today->fresh()->cash_withdrawal_total)->toBe('10.00')
        ->and($withdrawal->fresh()->getAttributes())->toBe($before)
        ->and(CashboxTransaction::where('type', 'cash_withdrawal')->count())->toBe(1);
});

test('explicit reviewed physical count correction retains the original count and discrepancy in immutable evidence', function () {
    automaticCashPayment();
    $day = $this->manager->today();
    $this->manager->close($day, 90, 10, 'Original counted cash');
    $data = ['actual_closing_balance' => 95, 'actual_closing_balance_usd' => 0, 'carry_forward_balance' => 10,
        'carry_forward_balance_usd' => 0, 'correction_reason' => 'Owner verified original counting error', 'review_manual_closing' => true];
    app(CashboxCorrection::class)->correctClosing($day, $data);
    expect($day->fresh()->actual_closing_balance)->toBe('95.00')->and($day->fresh()->summary()['difference'])->toBe(-5.0);
    $audit = CashboxClosingAudit::where('action', 'owner_correction')->sole();
    expect((float) $audit->before_values['source']['attributes']['actual_closing_balance'])->toBe(90.0)
        ->and((float) $audit->before_values['source']['attributes']['expected_closing_balance'])->toBe(100.0);
    expect(fn () => app(CashboxCorrection::class)->correctClosing($day, [...$data, 'carry_forward_balance' => 96]))->toThrow(ValidationException::class);
    expect($day->fresh()->carry_forward_balance)->toBe('10.00');
});

test('a later explicit opening anchor remains independent from a reviewed carry change', function () {
    automaticCashPayment();
    $day = $this->manager->today();
    $this->manager->close($day, 100, 20);
    FinanceOpeningBalance::create(['source' => 'cash', 'bank' => '', 'account_identifier' => 'cashier',
        'effective_date' => '2026-12-23', 'currency' => 'GEL', 'amount' => 500]);
    $next = $this->manager->dayFor('2026-12-23');
    app(CashboxCorrection::class)->correctClosing($day, ['actual_closing_balance' => 100, 'actual_closing_balance_usd' => 0,
        'carry_forward_balance' => 30, 'carry_forward_balance_usd' => 0, 'correction_reason' => 'Carry reviewed', 'review_manual_closing' => true]);
    expect($next->fresh()->opening_balance)->toBe('500.00');
});

test('cashbox Owner review action requires explicit acknowledgement and preserves denied edits', function () {
    automaticCashPayment();
    $day = $this->manager->today();
    $this->manager->close($day, 90, 10);
    $page = Livewire::withQueryParams(['date' => '2026-12-22'])->test(Cashbox::class);
    $page->mountAction('correctClosing')->assertActionMounted('correctClosing');
    $page->setActionData(['actual_closing_balance' => 90, 'actual_closing_balance_usd' => 0,
        'carry_forward_balance' => 10, 'carry_forward_balance_usd' => 0, 'correction_reason' => 'Reviewed', 'review_manual_closing' => false])
        ->callMountedAction()->assertHasActionErrors(['review_manual_closing']);
    expect($day->fresh()->actual_closing_balance)->toBe('90.00');
    $this->actingAs(User::factory()->create(['role' => 'administrator']));
    Livewire::withQueryParams(['date' => '2026-12-22'])->test(Cashbox::class)->assertActionHidden('correctClosing');
});

test('inactive Owners cannot correct closed cash records', function () {
    $payment = automaticCashPayment();
    $this->automatic->run();
    $this->actingAs(User::factory()->create(['role' => 'owner', 'is_active' => false]));
    expect(fn () => correctAutomaticCash($payment, 150))->toThrow(HttpException::class);
});

test('preactivation history is corrected only by an explicit reviewed Owner action', function () {
    $payment = automaticCashPayment('2026-12-21');
    $older = $this->manager->dayFor('2026-12-21');
    $this->manager->close($older, 100, 20);
    $before = $older->fresh()->getAttributes();
    $this->automatic->run();
    expect($older->fresh()->getAttributes())->toBe($before);
    correctAutomaticCash($payment, 120, ['review_manual_closing' => true]);
    expect($older->fresh()->expected_closing_balance)->toBe('120.00')
        ->and($older->fresh()->actual_closing_balance)->toBe('100.00')
        ->and($older->fresh()->carry_forward_balance)->toBe('20.00')
        ->and($older->fresh()->automatically_closed)->toBeFalse();
});

test('negative historical corrections cannot overdraw a closed automatic drawer', function () {
    $payment = automaticCashPayment();
    $day = $this->manager->today();
    $day->transactions()->create(['type' => 'expense', 'amount' => 90, 'currency' => 'GEL', 'payment_method' => 'cash', 'transaction_date' => now()]);
    $this->automatic->run();
    expect(fn () => correctAutomaticCash($payment, 80))->toThrow(ValidationException::class);
    expect($payment->fresh()->amount)->toBe('100.00')->and($day->fresh()->actual_closing_balance)->toBe('10.00');
});

test('unrelated bank original-record editing does not acquire cash correction requirements', function () {
    automaticCashPayment();
    $this->automatic->run();
    $bank = FinanceTransaction::create(['type' => 'income', 'category' => 'other_income', 'amount' => 55,
        'currency' => 'GEL', 'payment_method' => 'bank_transfer', 'transaction_date' => now()->subDay()]);
    app(OriginalRecordEditor::class)->update('finance:'.$bank->id, ['amount' => 60]);
    expect($bank->fresh()->amount)->toBe('60.00')->and(CashboxClosingAudit::where('action', 'owner_correction')->count())->toBe(0)
        ->and($this->manager->today()->actual_closing_balance)->toBe('100.00');
});

test('the console scheduler registers exactly one protected due-closing task and its command closes a due day', function () {
    $this->artisan('cashbox:close-due')->assertSuccessful();
    $events = collect(app(Schedule::class)->events())
        ->filter(fn ($event) => str_contains($event->command ?? '', 'cashbox:close-due'));
    expect($events)->toHaveCount(1)->and($events->sole()->expression)->toBe('* * * * *')
        ->and($events->sole()->timezone)->toBe('Asia/Tbilisi')->and($events->sole()->withoutOverlapping)->toBeTrue()
        ->and($this->manager->today()->automatically_closed)->toBeTrue();
});

test('closing and cash addition leave accounting profit totals and total physical cash unchanged', function () {
    automaticCashPayment();
    $ledger = app(\App\Services\Finance\AccountingLedger::class);
    $profit = $ledger->pnlTotals(null, null)->toJson();
    $physical = $this->manager->physicalCashBalances();
    $this->automatic->run();
    $this->travelTo('2026-12-23 09:00:00');
    $this->manager->addOpeningBalance($this->manager->today(), 20);
    expect($ledger->pnlTotals(null, null)->toJson())->toBe($profit)
        ->and($this->manager->physicalCashBalances())->toBe($physical)
        ->and(FinanceTransaction::count())->toBe(0);
});

test('legacy preactivation automatic flags never fabricate an unknown historical physical count', function () {
    $payment = automaticCashPayment('2026-12-21');
    $legacy = $this->manager->dayFor('2026-12-21');
    $legacy->update(['status' => 'closed', 'automatically_closed' => true, 'expected_closing_balance' => 100,
        'actual_closing_balance' => null, 'actual_closing_balance_usd' => null, 'closed_at' => now()]);
    $this->automatic->run();
    expect($legacy->fresh()->actual_closing_balance)->toBeNull();
    expect(fn () => correctAutomaticCash($payment, 150))->toThrow(ValidationException::class);
    correctAutomaticCash($payment, 150, ['review_manual_closing' => true]);
    expect($legacy->fresh()->expected_closing_balance)->toBe('150.00')
        ->and($legacy->fresh()->actual_closing_balance)->toBeNull()
        ->and($legacy->fresh()->actual_closing_balance_usd)->toBeNull()
        ->and($legacy->fresh()->carry_forward_balance)->toBe('0.00')
        ->and(CashboxClosingAudit::where('action', 'owner_correction')->sole()->before_values['days'][$legacy->id]['actual_closing_balance'])->toBeNull();
});

test('an Owner can explicitly record a reviewed legacy count without losing its original unknown value', function () {
    automaticCashPayment('2026-12-21');
    $legacy = $this->manager->dayFor('2026-12-21');
    $legacy->update(['status' => 'closed', 'automatically_closed' => true, 'expected_closing_balance' => 100,
        'actual_closing_balance' => null, 'closed_at' => now()]);
    app(CashboxCorrection::class)->correctClosing($legacy, ['actual_closing_balance' => 90, 'actual_closing_balance_usd' => 0,
        'carry_forward_balance' => 0, 'carry_forward_balance_usd' => 0,
        'correction_reason' => 'Owner reviewed original counting evidence', 'review_manual_closing' => true]);
    expect($legacy->fresh()->actual_closing_balance)->toBe('90.00')->and($legacy->fresh()->summary()['difference'])->toBe(-10.0)
        ->and(CashboxClosingAudit::where('action', 'owner_correction')->sole()->before_values['source']['attributes']['actual_closing_balance'])->toBeNull();
});
