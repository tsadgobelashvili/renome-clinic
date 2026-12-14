<?php

use App\Filament\Pages\DoctorCompensation;
use App\Models\Doctor;
use App\Models\PartnerFinanceTransaction;
use App\Models\Patient;
use App\Models\PatientGroup;
use App\Models\SalaryPayout;
use App\Models\SalarySettlement;
use App\Models\TreatmentCase;
use App\Models\User;
use App\Models\Visit;
use App\Services\DoctorCompensationCalculator;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->travelTo('2026-12-14 12:00:00');
    Http::preventStrayRequests();
    $this->actingAs(User::factory()->create(['role' => User::ROLE_OWNER]));
    $this->doctor = Doctor::create(['first_name' => 'Manual', 'last_name' => 'Currency', 'compensation_percentage' => 40,
        'israeli_visit_salary_type' => 'percent', 'israeli_visit_salary_rate' => 40, 'specialties' => ['therapy'], 'is_active' => true]);
    $this->patient = Patient::create(['first_name' => 'Synthetic', 'last_name' => 'Currency', 'patient_group_id' => PatientGroup::israelPartnerId()]);
    foreach (['GEL', 'USD'] as $currency) {
        $this->patient->partnerPayments()->create(['amount' => 100000, 'currency' => $currency, 'payment_method' => 'cash', 'paid_at' => today()]);
    }
    $this->case = TreatmentCase::create(['name' => 'Therapy', 'category' => 'therapy', 'is_active' => true]);
    $this->visits = collect([3000, 2460])->map(function ($value) {
        $visit = Visit::create(['doctor_id' => $this->doctor->id, 'patient_id' => $this->patient->id, 'visit_date' => today(),
            'currency' => 'GEL', 'total_price' => $value, 'israeli_without_payment' => true]);
        $visit->treatmentCaseItems()->create(['treatment_case_id' => $this->case->id, 'unit_price' => $value, 'quantity' => 1]);

        return $visit;
    });
    $this->open = fn () => Livewire::test(DoctorCompensation::class)->call('prepareDoctorSalary', $this->doctor->id)
        ->mountAction('calculateSalary', ['source' => 'israeli']);
});

it('defaults 2184 GEL and waits for an explicitly entered USD rate on every currency change', function () {
    Cache::forget('nbg:official-rate:USD:2026-12-14');
    $page = ($this->open)();
    $key = array_key_first($page->get('mountedActions.0.data.allocations'));
    $path = "mountedActions.0.data.allocations.$key";
    $page->assertSet($path.'.currency', 'GEL')->assertSet($path.'.amount', 2184.0)->assertSet($path.'.exchange_rate', null)
        ->set($path.'.currency', 'USD')->assertSet($path.'.exchange_rate', null)->assertSet($path.'.amount', null)
        ->callMountedAction()->assertHasActionErrors()
        ->set($path.'.exchange_rate', 2.5)->assertSet($path.'.amount', 873.6)
        ->set($path.'.amount', 874)->assertMountedActionModalSee(['2,185.00', '-1.00'])
        ->set($path.'.currency', 'GEL')->assertSet($path.'.amount', 2184.0)->assertSet($path.'.exchange_rate', null)
        ->set($path.'.currency', 'USD')->assertSet($path.'.exchange_rate', null)->assertSet($path.'.amount', null);
    expect(SalaryPayout::count())->toBe(0);
    Http::assertNothingSent();
});

it('resets a previous manual USD rate when changing source or opening a new calculation', function () {
    Cache::put('nbg:official-rate:USD:2026-12-14', 99);
    $page = ($this->open)();
    $key = array_key_first($page->get('mountedActions.0.data.allocations'));
    $page->set("mountedActions.0.data.allocations.$key.currency", 'USD')
        ->set("mountedActions.0.data.allocations.$key.exchange_rate", 2.5)
        ->set('mountedActions.0.data.patient_group', 'clinic')->set('mountedActions.0.data.patient_group', 'israel-partner');
    $row = collect($page->get('mountedActions.0.data.allocations'))->first();
    expect($row['currency'])->toBe('GEL')->and((float) $row['amount'])->toBe(2184.0)->and($row['exchange_rate'])->toBeNull();
    $page->unmountAction(false)->mountAction('calculateSalary', ['source' => 'israeli']);
    $row = collect($page->get('mountedActions.0.data.allocations'))->first();
    expect($row['currency'])->toBe('GEL')->and((float) $row['amount'])->toBe(2184.0)->and($row['exchange_rate'])->toBeNull();
    Http::assertNothingSent();
});

it('converts only the selected visits and the unallocated part of a split payment', function () {
    $page = ($this->open)();
    $key = array_key_first($page->get('mountedActions.0.data.allocations'));
    $path = "mountedActions.0.data.allocations.$key";
    $page->set('mountedActions.0.data.selected_visit_ids', [(string) $this->visits[0]->id])
        ->set($path.'.currency', 'USD')->set($path.'.exchange_rate', 2.5)->assertSet($path.'.amount', 480.0)
        ->set('mountedActions.0.data.selected_visit_ids', $this->visits->map(fn ($visit) => (string) $visit->id)->all())
        ->set($path.'.currency', 'GEL')->set($path.'.amount', 1000)
        ->call('mountAction', 'add', [], ['schemaComponent' => 'mountedActionSchema0.allocations']);
    $new = array_key_last($page->get('mountedActions.0.data.allocations'));
    $path = "mountedActions.0.data.allocations.$new";
    $page->assertSet($path.'.currency', 'GEL')->assertSet($path.'.amount', 1184.0)
        ->set($path.'.currency', 'USD')->assertSet($path.'.exchange_rate', null)->assertSet($path.'.amount', null)
        ->set($path.'.exchange_rate', 2.5)->assertSet($path.'.amount', 473.6)
        ->callMountedAction()->assertHasNoActionErrors();
    expect((float) SalarySettlement::sole()->salary_total)->toBe(2184.0)
        ->and(SalaryPayout::sole()->allocations()->count())->toBe(2)
        ->and((float) PartnerFinanceTransaction::where('currency', 'GEL')->sum('amount'))->toBe(1000.0)
        ->and((float) PartnerFinanceTransaction::where('currency', 'USD')->sum('amount'))->toBe(473.6);
    Http::assertNothingSent();
});

it('loads full historical records only after the history action is opened', function () {
    $sql = [];
    DB::listen(function ($query) use (&$sql) { $sql[] = strtolower($query->sql); });
    $page = Livewire::test(DoctorCompensation::class)->call('prepareDoctorSalary', $this->doctor->id)
        ->mountAction('calculateSalary', ['source' => 'clinic']);
    $sql = [];
    $page->set('mountedActions.0.data.patient_group', 'israel-partner');
    $historyReads = function () use (&$sql) {
        return collect($sql)->filter(fn ($query) => str_starts_with($query, 'select * from "salary_settlements"')
            || str_starts_with($query, 'select * from "salary_payouts"') || str_starts_with($query, 'select * from "salary_payout_allocations"'))->count();
    };
    expect($historyReads())->toBe(0);
    $page->mountAction('israeliSalaryHistory');
    expect($page->instance()->getMountedAction()->getModalContent()->render())->toBeString();
    expect($historyReads())->toBeGreaterThan(0);
});

it('batches Israeli visit reads without changing the exact salary or growing per-visit SQL', function () {
    DB::enableQueryLog();
    $calculator = app(DoctorCompensationCalculator::class);
    $small = $calculator->calculate($this->doctor->id, '2026-12-01', '2026-12-14', patientGroup: 'israel-partner', israeliLabOnly: true);
    $smallQueries = count(DB::getQueryLog());
    for ($i = 0; $i < 18; $i++) {
        $visit = Visit::create(['doctor_id' => $this->doctor->id, 'patient_id' => $this->patient->id, 'visit_date' => today(),
            'currency' => 'GEL', 'total_price' => 150, 'israeli_without_payment' => true]);
        $visit->treatmentCaseItems()->create(['treatment_case_id' => $this->case->id, 'unit_price' => 150, 'quantity' => 1]);
    }
    DB::flushQueryLog();
    $large = $calculator->calculate($this->doctor->id, '2026-12-01', '2026-12-14', patientGroup: 'israel-partner', israeliLabOnly: true);
    $largeQueries = count(DB::getQueryLog());
    DB::disableQueryLog();
    expect((float) $small['totals']['GEL']['doctor_share'])->toBe(2184.0)
        ->and((float) $large['totals']['GEL']['doctor_share'])->toBe(3264.0)
        ->and($largeQueries)->toBeLessThanOrEqual($smallQueries + 3);
});

it('keeps preview reuse inside one request and invalidates it explicitly after a mutation', function () {
    $original = request();
    $calls = 0;
    $read = function () use (&$calls) { return ++$calls; };
    try {
        app()->instance('request', \Illuminate\Http\Request::create('/first-user'));
        expect(\App\Filament\Support\SalaryCalculationPreview::remember('same-inputs', $read))->toBe(1)
            ->and(\App\Filament\Support\SalaryCalculationPreview::remember('same-inputs', $read))->toBe(1);
        \App\Filament\Support\SalaryCalculationPreview::clear();
        expect(\App\Filament\Support\SalaryCalculationPreview::remember('same-inputs', $read))->toBe(2);
        app()->instance('request', \Illuminate\Http\Request::create('/second-user'));
        expect(\App\Filament\Support\SalaryCalculationPreview::remember('same-inputs', $read))->toBe(3);
    } finally {
        app()->instance('request', $original);
    }
});