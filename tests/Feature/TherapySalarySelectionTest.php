<?php

use App\Filament\Actions\DoctorSalaryAction;
use App\Filament\Resources\Doctors\Pages\ViewDoctor;
use App\Models\Doctor;
use App\Models\FinanceTransaction;
use App\Models\PartnerFinanceTransaction;
use App\Models\Patient;
use App\Models\PatientGroup;
use App\Models\SalarySettlement;
use App\Models\TreatmentCase;
use App\Models\User;
use App\Models\Visit;
use App\Services\DoctorCompensationCalculator;
use App\Services\EmployeeAdvanceService;
use App\Services\FinanceManager;
use App\Services\IsraeliSalaryPayoutService;
use App\Services\SalarySettlementService;
use Filament\Actions\Testing\TestAction;
use Filament\Schemas\Components\Utilities\Get;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Illuminate\Support\ViewErrorBag;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;

uses(RefreshDatabase::class);
beforeEach(function () {
    Http::preventStrayRequests();
    $this->travelTo('2026-12-11');
    $this->actor = User::factory()->create(['role' => User::ROLE_OWNER]);
    $this->actingAs($this->actor);
});

function selectiveTherapyFixture(string $group, string $method): array
{
    $doctor = Doctor::create(['first_name' => 'Selective', 'last_name' => 'Therapy', 'compensation_percentage' => 40, 'specialties' => ['therapy'], 'clinic_salary_payment_method' => $method, 'israeli_visit_salary_type' => 'percent', 'israeli_visit_salary_rate' => 40, 'israeli_salary_payment_method' => $method]);
    $patient = Patient::create(['first_name' => 'Selective', 'last_name' => 'Patient', 'patient_group_id' => $group === 'clinic' ? PatientGroup::clinicId() : PatientGroup::israelPartnerId()]);
    $case = TreatmentCase::create(['name' => 'Selective therapy', 'category' => 'therapy', 'is_active' => true]);
    $visits = [];
    foreach ([1, 2] as $day) {
        $visit = Visit::create(['patient_id' => $patient->id, 'doctor_id' => $doctor->id, 'visit_date' => '2026-12-0'.$day, 'currency' => 'GEL', 'total_price' => 1000]);
        $visit->treatmentCaseItems()->create(['treatment_case_id' => $case->id, 'quantity' => 1, 'unit_price' => 1000]);
        $visit->payments()->create(['amount' => 1000, 'currency' => 'GEL', 'payment_method' => 'cash', 'payment_date' => '2026-12-0'.$day]);
        $visits[] = $visit;
    }

    return [$doctor, $patient, $visits];
}

test('selective therapy uses existing payouts and advances and preserves skipped visits', function (string $group, string $method, int $advance) {
    [$doctor,$patient,$visits] = selectiveTherapyFixture($group, $method);
    app(FinanceManager::class)->create(['type' => 'income', 'transaction_date' => now(), 'category' => 'other_income', 'amount' => 5000, 'currency' => 'GEL', 'payment_method' => 'cash', 'cash_source' => 'current_cashier']);
    if ($group !== 'clinic') {
        $patient->partnerPayments()->create(['amount' => 5000, 'currency' => 'GEL', 'payment_method' => $method === 'cash' ? 'cash' : 'card', 'paid_at' => today()]);
    }
    if ($advance) {
        app(EmployeeAdvanceService::class)->issue(['doctor_id' => $doctor->id, 'amount' => $advance, 'date' => '2026-12-01', 'source' => 'other', 'is_salary_advance' => true, 'posting_key' => (string) Str::uuid()], $this->actor);
    }
    $calc = app(DoctorCompensationCalculator::class);
    $report = $calc->calculate($doctor->id, '2026-12-01', '2026-12-11', patientGroup: $group, selectedVisitIds: [$visits[1]->id]);
    expect($report['totals']['GEL']['doctor_share'])->toBe(400.0)->and(array_column($report['details'], 'visit_id'))->toBe([$visits[1]->id]);
    $pay = function (array $ids, float $amount, string $key) use ($group, $doctor) {
        if ($group === 'clinic') {
            return app(SalarySettlementService::class)->settle($doctor->id, '2026-12-01', '2026-12-11', 40, $this->actor->id, patientGroup: $group, selectedVisitIds: $ids)[0];
        }
        $p = app(IsraeliSalaryPayoutService::class)->finalizeAndPay($doctor->id, '2026-12-01', '2026-12-11', [], [['source' => 'israeli', 'currency' => 'GEL', 'amount' => $amount]], $key, $this->actor, selectedVisitIds: $ids);

        return SalarySettlement::findOrFail($p->salary_settlement_id);
    };
    $key = (string) Str::uuid();
    $first = $pay([$visits[1]->id], 400 - $advance, $key);
    expect($first->items()->pluck('visit_id')->all())->toBe([$visits[1]->id])->and((float) $first->salary_advance_applied)->toBe((float) $advance)->and((float) $first->amount_payable)->toBe((float) (400 - $advance));
    $remaining = $calc->calculate($doctor->id, '2026-12-01', '2026-12-11', patientGroup: $group);
    expect(array_column($remaining['details'], 'visit_id'))->toBe([$visits[0]->id])->and($calc->defaultPeriodStart($doctor->id, $group))->toBe('2026-12-01');
    if ($group === 'clinic') {
        expect(fn () => $pay([$visits[1]->id], 400, (string) Str::uuid()))->toThrow(ValidationException::class);
    } else {
        expect($pay([$visits[1]->id], 400 - $advance, $key)->id)->toBe($first->id);
        expect(fn () => $pay([$visits[1]->id], 400 - $advance, (string) Str::uuid()))->toThrow(ValidationException::class);
        expect(fn () => $pay([$visits[0]->id], 400, $key))->toThrow(ValidationException::class);
    }
    $pay([$visits[0]->id], 400, (string) Str::uuid());
    expect(SalarySettlement::count())->toBe(2)->and($calc->calculate($doctor->id, '2026-12-01', '2026-12-11', patientGroup: $group)['details'])->toBe([]);
    if ($group === 'clinic') {
        expect((float) FinanceTransaction::whereNotNull('salary_settlement_id')->sum('amount'))->toBe($method === 'cash' ? (float) (800 - $advance) : 0.0);
    } else {
        expect((float) PartnerFinanceTransaction::whereNotNull('salary_payout_allocation_id')->sum('amount'))->toBe((float) (800 - $advance))
            ->and(PartnerFinanceTransaction::whereNotNull('salary_payout_allocation_id')->pluck('from_account')->unique()->all())->toBe([$method === 'cash' ? 'cash' : 'bank']);
    }
})->with([['clinic', 'cash', 0], ['clinic', 'bank_transfer', 25], ['israel-partner', 'cash', 25], ['israel-partner', 'bank_transfer', 0]]);

test('therapy modal selects all and recalculates after individual deselection and deselect all', function (string $group) {
    [$doctor,$patient,$visits] = selectiveTherapyFixture($group, 'cash');
    $page = Livewire::test(ViewDoctor::class, ['record' => $doctor->id])->mountAction(TestAction::make('calculateSalary')->schemaComponent('compensation'));
    if ($group !== 'clinic') {
        $page->set('mountedActions.0.data.patient_group', $group);
    }
    expect($page->get('mountedActions.0.data.selected_visit_ids'))->toHaveCount(2);
    $report = function () use ($page, $doctor) {
        $c = $page->instance();
        $field = collect($c->getSchema($c->getMountedActionSchemaName())->getFlatFields())->first(fn ($f) => $f->getName() === 'selected_visit_ids');

        return (new ReflectionMethod(DoctorSalaryAction::class, 'salaryReport'))->invoke(null, $doctor, new Get($field));
    };
    $page->set('mountedActions.0.data.selected_visit_ids', [(string) $visits[0]->id]);
    expect($report()['totals']['GEL']['doctor_share'])->toBe(400.0);
    $page->set('mountedActions.0.data.selected_visit_ids', []);
    expect($report()['totals'])->toBe([]);
    $page->set('mountedActions.0.data.selected_visit_ids', array_map(fn ($v) => (string) $v->id, $visits));
    expect($report()['totals']['GEL']['doctor_share'])->toBe(800.0);
    $page->assertMountedActionModalSee('ყველა ვიზიტის არჩევა', escape: false);
    $c = $page->instance();
    view()->share('errors', new ViewErrorBag);
    $html = $c->getSchema($c->getMountedActionSchemaName())->toHtml();
    $dom = new DOMDocument;
    @$dom->loadHTML('<?xml encoding="UTF-8">'.$html);
    $xpath = new DOMXPath($dom);
    $header = $xpath->query('//span[@x-data][.//input[@aria-label="ყველა ვიზიტის არჩევა"]]')->item(0);
    expect($header)->not->toBeNull();
    \Illuminate\Support\Facades\File::ensureDirectoryExists(storage_path('framework/testing/payroll-selection'));
    file_put_contents(storage_path('framework/testing/payroll-selection/therapy-select-all-'.$group.'.json'), json_encode(['data' => $header->getAttribute('x-data'), 'change' => $header->getElementsByTagName('input')->item(0)->getAttribute('x-on:change')], JSON_THROW_ON_ERROR));
})->with(['clinic', 'israel-partner']);

test('forged duplicate out of period wrong doctor and wrong group selections are rejected atomically', function () {
    [$doctor,$patient,$visits] = selectiveTherapyFixture('clinic', 'bank_transfer');
    [$other,$otherPatient,$otherVisits] = selectiveTherapyFixture('clinic', 'bank_transfer');
    [$partner,$partnerPatient,$partnerVisits] = selectiveTherapyFixture('israel-partner', 'bank_transfer');
    $partnerVisits[0]->update(['doctor_id' => $doctor->id]);
    $visits[1]->update(['visit_date' => '2026-12-12']);
    foreach ([[$otherVisits[0]->id], [$visits[1]->id], [$partnerVisits[0]->id], [$visits[0]->id, $visits[0]->id], [99999], ['bad']] as $ids) {
        expect(fn () => app(SalarySettlementService::class)->settle($doctor->id,'2026-12-01','2026-12-11',40,$this->actor->id,patientGroup: 'clinic',selectedVisitIds: $ids))->toThrow(ValidationException::class);
    }
    expect(SalarySettlement::count())->toBe(0);
});
