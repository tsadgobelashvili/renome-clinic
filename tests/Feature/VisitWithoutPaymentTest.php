<?php

use App\Filament\Pages\Dashboard;
use App\Filament\Pages\FinanceReports;
use App\Filament\Resources\Visits\Pages\CreateVisit;
use App\Filament\Resources\Visits\Pages\EditVisit;
use App\Filament\Resources\Visits\Schemas\VisitForm;
use App\Filament\Resources\Visits\Widgets\VisitsOverview;
use App\Models\Doctor;
use App\Models\PartnerPatientPayment;
use App\Models\Patient;
use App\Models\PatientGroup;
use App\Models\Payment;
use App\Models\TreatmentCase;
use App\Models\User;
use App\Models\Visit;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Tests\Support\VisitWithoutPaymentScenarios;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->travelTo('2026-12-03 12:00:00');
    Http::preventStrayRequests();
    $this->actingAs(User::factory()->create(['role' => User::ROLE_OWNER]));
    if (($path = getenv('VISIT_WITHOUT_PAYMENT_PG_FIXTURE')) && ! file_exists($path)) {
        $tables = [];
        foreach (Schema::getTables() as $table) {
            $name = $table['name'];
            if ($name === 'sqlite_sequence') {
                continue;
            }
            if (! preg_match('/^[a-z_]+$/', $name)) {
                throw new RuntimeException('Unexpected synthetic table');
            }
            $tables[$name] = ['columns' => DB::select('PRAGMA table_info("'.$name.'")'), 'rows' => DB::table($name)->get()->all()];
        }
        file_put_contents($path, json_encode($tables, JSON_THROW_ON_ERROR));
    }
});

test('without-payment visit and compensation persist correctly', function (string $case) {
    expect((new VisitWithoutPaymentScenarios)->run($case)['checks'])->toBeGreaterThan(0);
})->with(VisitWithoutPaymentScenarios::CASES);

function withoutPaymentFormData(): array
{
    $patient = Patient::create(['first_name' => 'Synthetic', 'last_name' => 'Mode', 'patient_group_id' => PatientGroup::israelPartnerId()]);
    $doctor = Doctor::create(['first_name' => 'Synthetic', 'last_name' => 'Mode', 'specialties' => ['therapy'], 'is_active' => true,
        'israeli_visit_salary_type' => 'percent', 'israeli_visit_salary_rate' => 30]);
    $service = TreatmentCase::create(['name' => 'Synthetic therapy', 'category' => 'therapy', 'default_price' => 600, 'is_active' => true]);

    return ['patient_id' => $patient->id, 'doctor_id' => $doctor->id, 'visit_date' => today()->toDateString(), 'visit_type' => 'treatment',
        'currency' => 'GEL', 'discount_type' => 'amount', 'discount_value' => 0, 'israeli_without_payment' => true,
        'treatmentCaseItems' => [['treatment_case_id' => $service->id, 'quantity' => 1, 'unit_price' => 600, 'currency' => 'GEL']],
        'paymentSplits' => []];
}

test('administrator dashboard records services without a receipt and confirms clearing entered payments', function () {
    $this->actingAs(User::factory()->create(['role' => User::ROLE_ADMINISTRATOR]));
    $data = withoutPaymentFormData();
    $page = Livewire::test(Dashboard::class)->mountAction('newVisit')->fillForm([...$data, 'israeli_without_payment' => false,
        'paymentSplits' => [['amount' => 600, 'currency' => 'GEL', 'payment_method' => 'cash']]])
        ->set('mountedActions.0.data.israeli_without_payment', true)
        ->callMountedAction()->assertHasActionErrors(['confirm_clear_without_payment']);
    expect(Visit::count())->toBe(0);
    $page->set('mountedActions.0.data.confirm_clear_without_payment', true)->callMountedAction()->assertHasNoActionErrors();
    expect(Visit::sole()->israeli_without_payment)->toBeTrue()->and(Visit::sole()->paid_amount)->toBe(0.0)
        ->and(Visit::sole()->remaining_amount)->toBe(0.0)->and(Payment::count())->toBe(0)->and(PartnerPatientPayment::count())->toBe(0);
});

test('dashboard no-payment replay is idempotent and a forged receipt cannot be submitted', function () {
    $data = [...withoutPaymentFormData(), 'payment_request_key' => (string) Str::uuid()];
    $visit = VisitForm::createDashboardVisit($data);
    expect(VisitForm::createDashboardVisit($data)->id)->toBe($visit->id)->and(Visit::count())->toBe(1);
    expect(fn () => VisitForm::createDashboardVisit([...$data, 'payment_request_key' => (string) Str::uuid(),
        'paymentSplits' => [['amount' => 600, 'currency' => 'GEL', 'payment_method' => 'cash']]]))->toThrow(ValidationException::class);
    expect(PartnerPatientPayment::count())->toBe(0)->and(Payment::count())->toBe(0);
});

test('regular create persists the mode and repeated creation does not create a second visit', function () {
    $data = withoutPaymentFormData();
    $page = Livewire::test(CreateVisit::class)->fillForm($data)->call('create')->assertHasNoFormErrors();
    expect(Visit::sole()->israeli_without_payment)->toBeTrue();
    $page->call('create');
    expect(Visit::count())->toBe(1)->and(Payment::count())->toBe(0)->and(PartnerPatientPayment::count())->toBe(0);
});

test('edit persists the mode while forged Livewire payment submissions are rejected', function () {
    $visit = (new VisitWithoutPaymentScenarios)->fixture(mode: false);
    $page = Livewire::test(EditVisit::class, ['record' => $visit->getRouteKey()])
        ->fillForm(['israeli_without_payment' => true])->call('save')->assertHasNoFormErrors();
    expect($visit->fresh()->israeli_without_payment)->toBeTrue();
    $page->call('submitPayment', ['payment_request_key' => (string) Str::uuid(), 'amount' => 100,
        'splits' => [['amount' => 100, 'currency' => 'GEL', 'payment_method' => 'cash']]])->assertHasErrors(['israeli_without_payment']);
    expect(Payment::count())->toBe(0)->and(PartnerPatientPayment::count())->toBe(0);
    $page->fillForm(['israeli_without_payment' => false])->call('save')->assertHasNoFormErrors();
    expect($visit->fresh()->israeli_without_payment)->toBeFalse();
});

test('pending regular visit allocations require explicit clearing before the mode can save', function () {
    $data = withoutPaymentFormData();
    $page = Livewire::test(CreateVisit::class)->fillForm([...$data, 'israeli_without_payment' => false])
        ->call('submitPayment', ['payment_request_key' => (string) Str::uuid(), 'amount' => 100,
            'splits' => [['amount' => 100, 'currency' => 'GEL', 'payment_method' => 'cash']]])
        ->set('data.israeli_without_payment', true)->call('create')->assertHasErrors();
    expect(Visit::count())->toBe(0);
    $page->set('data.confirm_clear_without_payment', true)->call('create')->assertHasNoFormErrors();
    expect(Visit::sole()->paid_amount)->toBe(0.0)->and(Payment::count())->toBe(0)->and(PartnerPatientPayment::count())->toBe(0);
});

test('mode status appears in patient details and contributes no dashboard debt', function () {
    $visit = (new VisitWithoutPaymentScenarios)->fixture();
    $html = view('filament.resources.patients.visit-details', ['visit' => $visit, 'payments' => collect()])->render();
    expect($html)->toContain(__('visit-without-payment.status'));
    $widget = app(VisitsOverview::class);
    $method = new ReflectionMethod(VisitsOverview::class, 'remainingTotals');
    expect((float) $method->invoke($widget)->sum('amount'))->toBe(0.0);
    Livewire::test(FinanceReports::class)->call('selectSectionTab', 'doctors')
        ->assertViewHas('doctorStatistics', fn (array $stats) => $stats['totalRevenue'] === 0.0);
});

test('the mode defaults off and is available only for eligible Israeli treatment visits', function () {
    $data = withoutPaymentFormData();
    $page = Livewire::test(CreateVisit::class)->assertSet('data.israeli_without_payment', false)
        ->fillForm([...$data, 'israeli_without_payment' => false])->assertFormFieldIsVisible('israeli_without_payment');
    $clinic = Patient::create(['first_name' => 'Synthetic', 'last_name' => 'Clinic', 'patient_group_id' => PatientGroup::clinicId()]);
    $page->fillForm(['patient_id' => $clinic->id])->assertFormFieldIsHidden('israeli_without_payment');
    $ct = TreatmentCase::create(['name' => 'Synthetic CT', 'category' => 'tomography', 'is_active' => true]);
    $page->fillForm(['patient_id' => $data['patient_id'], 'treatmentCaseItems' => [
        ['treatment_case_id' => $ct->id, 'quantity' => 1, 'unit_price' => 60, 'currency' => 'GEL'],
    ]])->assertFormFieldIsHidden('israeli_without_payment');
});
