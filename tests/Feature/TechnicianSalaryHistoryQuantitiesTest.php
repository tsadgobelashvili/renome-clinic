<?php

use App\Models\Employee;
use App\Models\EmployeePosition;
use App\Models\EmployeeSalaryRate;
use App\Models\EmployeeSalarySettlement;
use App\Models\EmployeeSalarySettlementItem;
use App\Models\LabCase;
use App\Models\Patient;
use App\Models\User;
use App\Services\EmployeeSalaryFunding;
use App\Services\EmployeeSalaryService;
use App\Support\TechnicianSalaryHistoryQuantities;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;

uses(RefreshDatabase::class);

beforeEach(function () {
    app()->setLocale('ka');
    $this->actingAs(User::factory()->create(['role' => User::ROLE_OWNER]));
    $this->technician = Employee::create([
        'first_name' => 'History', 'last_name' => 'Technician',
        'position_id' => EmployeePosition::where('name', 'Technician')->sole()->id,
        'is_active' => true, 'salary_type' => 'performance', 'salary_active' => true,
    ]);
    $this->payout = function (array $attributes = [], array $items = []) {
        $settlement = $this->technician->salarySettlements()->create([
            'salary_type' => 'performance', 'total_gel' => 100, 'current_salary_gel' => 100,
            'opening_carry_gel' => 0, 'closing_carry_gel' => 0, 'actual_paid_gel' => 100,
            'settings_snapshot' => [], 'settled_at' => '2026-09-07 12:00:00',
            ...$attributes,
        ]);
        foreach ($items as $item) {
            $settlement->items()->create([
                'work_date' => '2026-09-01', 'patient_name' => 'Synthetic Patient',
                'work_type' => 'zircon', 'quantity' => 2, 'rate_amount' => 10,
                'rate_basis' => 'per_unit', 'amount_gel' => 20, ...$item,
            ]);
        }

        return $settlement->load('items');
    };
    $this->history = fn () => view('filament.resources.employees.salary-history', ['record' => $this->technician])->render();
});

test('history groups saved quantities using every registered type and retains unregistered historical types', function () {
    $items = collect(EmployeeSalaryRate::workTypes())->keys()->map(fn ($type) => ['work_type' => $type, 'quantity' => 2])->all();
    $items[] = ['work_type' => 'zircon', 'quantity' => 46];
    $items[] = ['work_type' => 'retired_work_type', 'quantity' => 9];
    $settlement = ($this->payout)(items: $items);
    $groups = collect(TechnicianSalaryHistoryQuantities::present($settlement)['groups'])->keyBy('label');
    $html = ($this->history)();

    expect($groups)->toHaveCount(count(EmployeeSalaryRate::workTypes()) + 1)
        ->and($groups[EmployeeSalaryRate::workTypes()['zircon']]['quantity'])->toEqual(48)
        ->and($html)->toContain('სამუშაოების რაოდენობა', EmployeeSalaryRate::workTypes()['zircon'].' — 48 ერთ.', 'retired_work_type — 9 ერთ.')
        ->not->toContain(__('employees.salary.included_quantities_note'));
    foreach (EmployeeSalaryRate::workTypes() as $type => $label) {
        expect($html)->toContain($label.' — '.($type === 'zircon' ? 48 : 2).' ერთ.');
    }
    expect(strpos($html, __('employees.salary.total')))->toBeLessThan(strpos($html, 'სამუშაოების რაოდენობა'));
    expect(strpos($html, 'სამუშაოების რაოდენობა'))->toBeLessThan(strpos($html, __('employees.salary.status')));
});

test('history uses saved quantities even after source laboratory quantities change', function () {
    $case = LabCase::create([
        'patient_id' => Patient::create(['first_name' => 'Synthetic', 'last_name' => 'Patient'])->id,
        'case_date' => '2026-09-01', 'source' => 'clinic', 'created_by' => auth()->id(),
    ]);
    $work = $case->mainWorks()->create(['material' => 'zircon', 'quantity' => 7, 'technician_id' => $this->technician->id]);
    ($this->payout)(items: [['lab_main_work_id' => $work->id, 'quantity' => 7]]);
    $work->update(['quantity' => 999]);

    expect(($this->history)())->toContain(EmployeeSalaryRate::workTypes()['zircon'].' — 7 ერთ.')
        ->not->toContain('999 ერთ.');
    expect($work->fresh()->quantity)->toBe(999);
});

test('fixed payments and missing historical items have explicit labels and retain existing warnings', function () {
    ($this->payout)(['salary_type' => 'fixed', 'salary_month' => '2026-09',
        'created_at' => \Illuminate\Support\Carbon::parse(config('technician_salary.finance_warning_from'))]);
    ($this->payout)(['actual_paid_gel' => null]);
    $html = ($this->history)();
    expect($html)->toContain('ფიქსირებული ხელფასი', 'მონაცემები არ არის', __('employees.salary.finance_unlinked_review'));
    app()->setLocale('en');
    expect(($this->history)())->toContain('Work quantities', 'Fixed salary', 'Data unavailable');
});

test('incomplete historical quantities are not estimated or partially summed', function () {
    $settlement = new EmployeeSalarySettlement(['salary_type' => 'performance']);
    $settlement->setRelation('items', collect([
        new EmployeeSalarySettlementItem(['work_type' => 'zircon', 'quantity' => 20]),
        new EmployeeSalarySettlementItem(['work_type' => 'zircon', 'quantity' => null]),
        new EmployeeSalarySettlementItem(['work_type' => 'milling', 'quantity' => 0]),
    ]));
    $groups = TechnicianSalaryHistoryQuantities::present($settlement)['groups'];
    expect($groups[0]['quantity'])->toBeNull()->and($groups[1]['quantity'])->toEqual(0);
});

test('partial payouts qualify included units without inventing paid units and retain details and undo', function () {
    $settlement = ($this->payout)(['actual_paid_gel' => 50, 'closing_carry_gel' => 50], [['quantity' => 20]]);
    $html = ($this->history)();
    expect($html)->toContain(EmployeeSalaryRate::workTypes()['zircon'].' — 20 ერთ.', __('employees.salary.included_quantities_note'),
        '<details>', 'colspan="6"', __('employees.salary.remaining'), '50.00 GEL', "mountAction('undoSalary', { settlement: {$settlement->id} })")
        ->not->toContain(' — 10 ერთ.');
});

test('credited modeling quantities remain historical included units rather than newly paid units', function (string $type, int $quantity, int $credit, int $net) {
    $settlement = ($this->payout)([
        'total_gel' => $net + 10, 'current_salary_gel' => $net + 10, 'actual_paid_gel' => $net + 10,
        'settings_snapshot' => [
            'modeling_credits' => ['snapshot-key' => ['material_credit_gel' => $credit, 'overpayment_gel' => 5]],
            'modeling_carry_reductions' => [1 => 40],
        ],
    ], [
        ['work_type' => $type, 'quantity' => $quantity, 'amount_gel' => $net],
        ['work_type' => 'milling', 'quantity' => 1, 'amount_gel' => 10],
    ]);
    $html = ($this->history)();
    expect(TechnicianSalaryHistoryQuantities::present($settlement)['qualified'])->toBeTrue()
        ->and($html)->toContain(EmployeeSalaryRate::workTypes()[$type].' — '.$quantity.' ერთ.',
            __('employees.salary.included_quantities_note'), __('employees.salary.material_credit'),
            __('employees.salary.material_carry_reduction', ['amount' => '40.00']),
            __('employees.salary.material_overpayment', ['amount' => '5.00']));
})->with([
    'Zirconia net of PMMA credit' => ['zircon_modeling', 28, 140, 140],
    'fully credited modeling alongside paid milling' => ['zircon_modeling', 20, 100, 0],
]);

test('real partial PMMA payouts and reconciled Zirconia snapshots display included quantities without allocating cash to units', function (int $zirconRate, int $zirconQuantity, int $due) {
    $this->technician->update(['salary_modeler' => true]);
    foreach (['pmma_modeling' => 5, 'zircon_modeling' => $zirconRate] as $type => $rate) {
        $this->technician->salaryRates()->create([
            'work_type' => $type, 'amount' => $rate, 'basis' => 'per_unit',
            'is_active' => true, 'effective_from' => '2026-01-01',
        ]);
    }
    // Exercise real eligibility, credit reconciliation and saved item snapshots;
    // replace only the cash movement boundary with an isolated fixture writer.
    $this->mock(EmployeeSalaryFunding::class, function ($mock) {
        $mock->shouldReceive('pay')->twice()->andReturnUsing(function ($settlement, $allocation) {
            $settlement->update([
                'actual_paid_gel' => $allocation['actual_paid_gel'],
                'closing_carry_gel' => (float) $settlement->total_gel - $allocation['actual_paid_gel'],
            ]);
        });
    });
    $case = LabCase::create([
        'patient_id' => Patient::create(['first_name' => 'Synthetic', 'last_name' => 'Credit'])->id,
        'case_date' => '2026-09-01', 'source' => 'clinic', 'created_by' => auth()->id(),
    ]);
    $case->mainWorks()->create(['material' => 'pmma', 'quantity' => 28, 'technician_id' => $this->technician->id]);
    $service = app(EmployeeSalaryService::class);
    $prior = $service->settle($this->technician, $service->pending($this->technician)->keys()->all(), allocation: ['actual_paid_gel' => 70]);
    $case->mainWorks()->create(['material' => 'zircon', 'quantity' => $zirconQuantity, 'technician_id' => $this->technician->id]);
    $next = $service->settle($this->technician, $service->pending($this->technician)->keys()->all(), allocation: ['actual_paid_gel' => $due]);
    $snapshots = EmployeeSalarySettlementItem::all()->toArray();
    $html = ($this->history)();

    expect($html)->toContain(EmployeeSalaryRate::workTypes()['pmma_modeling'].' — 28 ერთ.',
        EmployeeSalaryRate::workTypes()['zircon_modeling'].' — '.$zirconQuantity.' ერთ.',
        __('employees.salary.included_quantities_note'))
        ->and((float) $prior->fresh()->actual_paid_gel)->toBe(70.0)
        ->and((float) $next->total_gel)->toBe((float) $due)
        ->and((float) $next->closing_carry_gel)->toBe(0.0)
        ->and($next->items()->sole()->quantity)->toBe($zirconQuantity)
        ->and(EmployeeSalarySettlementItem::all()->toArray())->toBe($snapshots);
    if ($zirconRate === 5) {
        expect((float) $next->items()->sole()->amount_gel)->toBe(0.0);
    }
})->with(['net new entitlement and old carry' => [10, 28, 210], 'fully credited item with reduced carry' => [5, 20, 30]]);

test('rendering many payouts has bounded eager loaded queries and performs no writes or lab lookups', function () {
    ($this->payout)(items: [['quantity' => 7]]);
    DB::enableQueryLog();
    ($this->history)(); // Warm view/component caches before comparing queries.
    DB::flushQueryLog();
    ($this->history)();
    $single = DB::getQueryLog();
    DB::disableQueryLog();
    foreach (range(1, 20) as $index) {
        ($this->payout)(items: [['work_type' => 'milling', 'quantity' => $index]]);
    }
    $before = EmployeeSalarySettlement::all()->toArray();
    $beforeItems = EmployeeSalarySettlementItem::all()->toArray();
    DB::enableQueryLog();
    DB::flushQueryLog();
    ($this->history)();
    $many = DB::getQueryLog();
    DB::disableQueryLog();

    expect($single)->toHaveCount(3)->and($many)->toHaveCount(3);
    foreach ($many as $query) {
        expect(strtolower($query['query']))->toStartWith('select ')->not->toContain('lab_main_works', 'lab_additional_works', 'lab_cases');
    }
    expect(EmployeeSalarySettlement::all()->toArray())->toBe($before)
        ->and(EmployeeSalarySettlementItem::all()->toArray())->toBe($beforeItems)
        ->and(DB::table('finance_transactions')->count())->toBe(0);
});

test('empty history retains the empty state spanning all columns', function () {
    expect(($this->history)())->toContain('colspan="6"', __('employees.salary.no_history'));
});

test('historical payouts hide missing finance warnings even with later payment dates or edits', function () {
    $cutoff = \Illuminate\Support\Carbon::parse(config('technician_salary.finance_warning_from'));
    $settlement = ($this->payout)([
        'salary_type' => 'fixed', 'salary_month' => '2027-01',
        'created_at' => $cutoff->copy()->subSecond(), 'updated_at' => $cutoff->copy()->addDay(),
        'settled_at' => $cutoff->copy()->addDay(),
    ]);
    $before = $settlement->fresh()->toArray();
    expect(($this->history)())->not->toContain(__('employees.salary.finance_unlinked_review'));
    expect($settlement->fresh()->toArray())->toBe($before)
        ->and(DB::table('finance_transactions')->count())->toBe(0);
});

test('new missing finance warnings use creation time including the exact cutoff regardless of salary and payment dates', function (int $seconds) {
    $cutoff = \Illuminate\Support\Carbon::parse(config('technician_salary.finance_warning_from'));
    ($this->payout)([
        'salary_type' => 'fixed', 'salary_month' => '2020-01', 'settled_at' => '2020-01-31 12:00:00',
        'created_at' => $cutoff->copy()->addSeconds($seconds),
    ]);
    expect(($this->history)())->toContain(__('employees.salary.finance_unlinked_review'));
    expect(DB::table('finance_transactions')->count())->toBe(0);
})->with(['at cutoff' => 0, 'after cutoff' => 1]);

test('new payouts with a financial link and cancelled payouts do not show missing finance warnings', function () {
    $created = \Illuminate\Support\Carbon::parse(config('technician_salary.finance_warning_from'))->addSecond();
    $linked = ($this->payout)(['salary_type' => 'fixed', 'created_at' => $created]);
    // Synthetic linked expense, inserted without triggering financial movements.
    DB::table('finance_transactions')->insert([
        'employee_salary_settlement_id' => $linked->id, 'type' => 'expense',
        'category' => 'salary', 'transaction_date' => '2026-09-07 12:00:00',
        'amount' => 100, 'currency' => 'GEL', 'payment_method' => 'cash',
    ]);
    ($this->payout)(['salary_type' => 'fixed', 'created_at' => $created, 'status' => 'undone']);
    $before = DB::table('finance_transactions')->get()->toArray();
    expect(($this->history)())->not->toContain(__('employees.salary.finance_unlinked_review'));
    expect(DB::table('finance_transactions')->get()->toArray())->toEqual($before);
});
