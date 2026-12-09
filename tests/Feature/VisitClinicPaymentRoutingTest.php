<?php

use App\Filament\Pages\Dashboard;
use App\Filament\Resources\Visits\Pages\CreateVisit;
use App\Filament\Resources\Visits\Pages\EditVisit;
use App\Filament\Resources\Visits\Schemas\VisitForm;
use App\Models\CashboxTransaction;
use App\Models\PartnerPatientPayment;
use App\Models\Payment;
use App\Models\User;
use App\Models\Visit;
use App\Services\DoctorCompensationCalculator;
use App\Services\Finance\AccountingLedger;
use App\Services\IsraeliPatientPaymentService;
use App\Services\PartnerFinanceSummary;
use App\Services\VisitPaymentRouting;
use App\Services\VisitPaymentSubmission;
use App\Support\CashboxManager;
use App\Support\PaymentPresentation;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Tests\Support\VisitWithoutPaymentScenarios;

uses(RefreshDatabase::class);

test('shared visit accounting scenarios pass', function (string $case) {
    expect((new \Tests\Support\VisitClinicPaymentScenarios)->run($case)['checks'])->toBeGreaterThan(0);
})->with(\Tests\Support\VisitClinicPaymentScenarios::CASES);

beforeEach(function () {
    $this->travelTo('2026-12-08 12:00:00');
    Http::preventStrayRequests();
    $this->actingAs(User::factory()->create(['role' => User::ROLE_OWNER]));
});

function clinicRoutingDashboardData(Visit $visit, array $rows): array
{
    return ['payment_request_key' => (string) Str::uuid(), 'patient_id' => $visit->patient_id,
        'doctor_id' => $visit->doctor_id, 'visit_date' => today()->toDateString(), 'visit_type' => 'treatment',
        'treatmentCaseItems' => $visit->treatmentCaseItems->map->only(['treatment_case_id', 'quantity', 'unit_price'])->all(),
        'paymentSplits' => $rows, 'acknowledge_duplicate' => true];
}

test('visit receipts use Clinic accounting for each patient group currency and method', function (bool $clinic, string $currency, string $method) {
    $visit = (new VisitWithoutPaymentScenarios)->fixture(mode: false, clinic: $clinic, price: 150);
    $before = app(DoctorCompensationCalculator::class)->calculate($visit->doctor_id, '2026-12-01', '2026-12-08');
    $amount = $currency === 'USD' ? 57.92 : 150;
    $rows = [['amount' => $amount, 'currency' => $currency, 'payment_method' => $method,
        'exchange_rate' => $currency === 'USD' ? 2.59 : null]];
    $data = clinicRoutingDashboardData($visit, $rows);
    // Exercise the Dashboard writer and its actual split/routing mechanism.
    $paidVisit = VisitForm::createDashboardVisit($data);
    expect(VisitForm::createDashboardVisit($data)->id)->toBe($paidVisit->id);
    $payment = Payment::with('splits')->sole();
    $split = $payment->splits->sole();
    expect($payment->visit_id)->toBe($paidVisit->id)->and((float) $payment->amount)->toBe(150.0)
        ->and($split->currency)->toBe($currency)->and((float) $split->amount)->toBe((float) $amount)
        ->and($split->payment_method)->toBe($method)
        ->and($split->exchange_rate)->toBe($currency === 'USD' ? '2.590000' : null)
        ->and(PartnerPatientPayment::count())->toBe(0)->and(CashboxTransaction::count())->toBe(1)
        ->and(CashboxTransaction::sole()->payment_method)->toBe($method)
        ->and(CashboxTransaction::sole()->currency)->toBe($currency)
        ->and((float) CashboxTransaction::sole()->amount)->toBe((float) $amount)
        ->and(app(PartnerFinanceSummary::class)->receivedTotals()[$currency])->toBe(0.0)
        ->and(app(CashboxManager::class)->physicalCashBalances()[$currency])->toBe($method === 'cash' ? (float) $amount : 0.0)
        ->and($paidVisit->fresh()->remaining_amount)->toBe(0.0)
        ->and($paidVisit->patient->patient_group_id)->toBe($visit->patient->patient_group_id);
    $income = app(AccountingLedger::class)->pnl('2026-12-08', '2026-12-08', businessSource: 'clinic')
        ->where('metric', 'revenue')->get();
    expect($income)->toHaveCount(1)->and((float) $income->sole()->amount)->toBe((float) $amount)
        ->and($income->sole()->currency)->toBe($currency);
    if (! $clinic) {
        $after = app(DoctorCompensationCalculator::class)->calculate($paidVisit->doctor_id, '2026-12-01', '2026-12-08');
        $row = collect($after['details'])->firstWhere('visit_id', $paidVisit->id);
        expect($row['doctor_share'])->toBe($before['details'][0]['doctor_share'])
            ->and($row['base_total'])->toBe(150.0);
    }
})->with([false, true])->with(['GEL', 'USD'])->with(['cash', 'card', 'bank_transfer']);

test('regular creation and editing preserve Israeli rules and replay only Clinic receipts', function () {
    $fixture = (new VisitWithoutPaymentScenarios)->fixture(mode: false, price: 150);
    $form = clinicRoutingDashboardData($fixture, []);
    $payment = ['payment_request_key' => (string) Str::uuid(), 'amount' => 50, 'currency' => 'GEL',
        'splits' => [['amount' => 50, 'currency' => 'GEL', 'payment_method' => 'card']]];
    Livewire::test(CreateVisit::class)->fillForm([...$form, 'currency' => 'GEL', 'discount_type' => 'amount', 'discount_value' => 0])
        ->call('submitPaymentAndCreate', $payment)->assertHasNoErrors();
    $visit = Visit::latest('id')->firstOrFail();
    $payment['payment_request_key'] = (string) Str::uuid();
    $payment['splits'][0]['payment_method'] = 'bank_transfer';
    $editor = Livewire::test(EditVisit::class, ['record' => $visit->id]);
    $editor->call('submitPayment', $payment)->assertHasNoErrors()
        ->call('submitPayment', $payment)->assertHasNoErrors();
    expect(Payment::count())->toBe(2)->and((float) Payment::sum('amount'))->toBe(100.0)
        ->and(PartnerPatientPayment::count())->toBe(0)->and(CashboxTransaction::count())->toBe(2)
        ->and($visit->fresh()->remaining_amount)->toBe(0.0);
});

test('explicit Israeli Finance entry remains exclusively Israeli after a Clinic visit payment', function () {
    $visit = (new VisitWithoutPaymentScenarios)->fixture(mode: false, price: 150);
    $data = clinicRoutingDashboardData($visit, [['amount' => 150, 'currency' => 'GEL', 'payment_method' => 'cash']]);
    VisitForm::createDashboardVisit($data);
    app(IsraeliPatientPaymentService::class)->create(['patient_id' => $visit->patient_id, 'amount' => 200,
        'currency' => 'USD', 'payment_method' => 'cash', 'paid_at' => today()->toDateString()]);
    expect(Payment::count())->toBe(1)->and(PartnerPatientPayment::count())->toBe(1)
        ->and(PartnerPatientPayment::sole()->visit_id)->toBeNull()
        ->and(CashboxTransaction::count())->toBe(1)
        ->and(app(PartnerFinanceSummary::class)->receivedTotals()['USD'])->toBe(200.0)
        ->and(app(CashboxManager::class)->physicalCashBalances()['GEL'])->toBe(150.0);
});

test('historical Israeli and Clinic display keeps source identities currencies and active receipts', function () {
    $visit = (new VisitWithoutPaymentScenarios)->fixture(mode: false, price: 150);
    $legacy = $visit->patient->partnerPayments()->create(['visit_id' => $visit->id, 'amount' => 57.92,
        'currency' => 'USD', 'payment_method' => 'cash', 'paid_at' => today(), 'notes' => 'Visit payment']);
    $before = $legacy->fresh()->getRawOriginal();
    foreach (['deleted', 'cancelled'] as $status) {
        $receipt = $visit->patient->partnerPayments()->create(['visit_id' => $visit->id, 'amount' => 99,
            'currency' => 'USD', 'payment_method' => 'card', 'paid_at' => today()]);
        DB::table('partner_patient_payments')->where('id', $receipt->id)
            ->update([$status === 'deleted' ? 'deleted_at' : 'cancelled_at' => now()]);
    }
    app(\App\Services\PaymentProcessor::class)->process(['visit_id' => $visit->id, 'amount' => 20,
        'currency' => 'GEL', 'payment_date' => today()], [['amount' => 20, 'currency' => 'GEL', 'payment_method' => 'bank_transfer']]);
    $loaded = Visit::withRoutedPaidAmount()->with(['patient.patientGroup', 'payments.splits', 'israeliReceipts', 'treatmentCaseItems.treatmentCase'])->findOrFail($visit->id);
    DB::enableQueryLog();
    DB::flushQueryLog();
    $html = PaymentPresentation::visitMethodAmountsHtml($loaded)->toHtml();
    $remaining = $loaded->remaining_amount;
    $queries = DB::getQueryLog();
    DB::disableQueryLog();
    expect($queries)->toBeEmpty()->and(substr_count($html, '$57.92'))->toBe(1)
        ->and($html)->toContain('20.00 ₾', 'renome-payment-method-cash', 'renome-payment-method-bank_transfer')
        ->and($html)->not->toContain('$99.00')->and($remaining)->toBe(0.0)
        ->and($legacy->fresh()->getRawOriginal())->toBe($before);
    Livewire::test(Dashboard::class)->assertSee('$57.92')->assertDontSee('$99.00');
});

test('Dashboard payment presentation and CT outstanding balances issue no per visit queries', function () {
    $visits = collect();
    foreach (range(1, 3) as $unused) {
        $visit = (new VisitWithoutPaymentScenarios)->fixture(mode: false, price: 150);
        $ct = \App\Models\TreatmentCase::create(['name' => 'CT', 'category' => 'tomography', 'is_active' => true]);
        $visit->treatmentCaseItems()->create(['treatment_case_id' => $ct->id, 'unit_price' => 50, 'quantity' => 1, 'currency' => 'GEL']);
        $visit->syncTreatmentItemsTotal();
        $data = ['payment_request_key' => (string) Str::uuid(), 'amount' => 100, 'ct_payment_amount' => 50, 'treatment_payment_amount' => 50];
        app(VisitPaymentSubmission::class)->run($visit->patient_id, $data, function ($submission) use ($visit, $data) {
            app(VisitPaymentRouting::class)->post($visit, $data, [['amount' => 100, 'currency' => 'GEL', 'payment_method' => 'cash']], $submission);
            return $visit;
        });
        $visits->push($visit->id);
    }
    $loaded = Visit::withRoutedPaidAmount()->with(['patient.patientGroup', 'payments.splits', 'israeliReceipts', 'treatmentCaseItems.treatmentCase'])->whereKey($visits)->get();
    DB::enableQueryLog();
    DB::flushQueryLog();
    foreach ($loaded as $visit) {
        expect(PaymentPresentation::visitMethodAmountsHtml($visit)->toHtml())->toContain('100.00 ₾');
        expect($visit->remaining_amount)->toBe(100.0);
    }
    $queries = DB::getQueryLog();
    DB::disableQueryLog();
    expect($queries)->toBeEmpty();
});

test('a failed Dashboard posting rolls back the visit receipt balance and submission together', function () {
    $fixture = (new VisitWithoutPaymentScenarios)->fixture(mode: false, price: 150);
    $data = clinicRoutingDashboardData($fixture, [['amount' => 150, 'currency' => 'GEL', 'payment_method' => 'cash']]);
    $event = 'eloquent.creating: '.CashboxTransaction::class;
    Event::listen($event, fn () => throw new RuntimeException('Synthetic drawer failure'));
    try {
        expect(fn () => VisitForm::createDashboardVisit($data))->toThrow(RuntimeException::class);
    } finally {
        Event::forget($event);
    }
    expect(Visit::count())->toBe(1)->and(Payment::count())->toBe(0)->and(CashboxTransaction::count())->toBe(0)
        ->and(PartnerPatientPayment::count())->toBe(0)->and(DB::table('visit_payment_submissions')->count())->toBe(0)
        ->and(DB::table('visit_payment_allocations')->count())->toBe(0);
    VisitForm::createDashboardVisit($data);
    expect(Payment::count())->toBe(1)->and(CashboxTransaction::count())->toBe(1);
});
