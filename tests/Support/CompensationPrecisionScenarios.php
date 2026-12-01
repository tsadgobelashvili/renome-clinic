<?php

namespace Tests\Support;

use App\Models\ClinicPayrollCycle;
use App\Models\Doctor;
use App\Models\OwnerSalaryShare;
use App\Models\Patient;
use App\Models\PatientGroup;
use App\Models\SalarySettlement;
use App\Models\TreatmentCase;
use App\Models\Visit;
use App\Services\ClinicPayrollCycleService;
use App\Services\CompensationAllocation;
use App\Services\DoctorCompensationCalculator;
use App\Services\IsraeliSalaryPayoutService;
use App\Services\SalarySettlementService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use RuntimeException;

/** Identical real calculator/settlement scenarios run on SQLite and native PostgreSQL. */
final class CompensationPrecisionScenarios
{
    public const CASES = ['owner even', 'owner odd levan', 'owner odd nodar', 'owner one tetri nodar',
        'ordinary 100.05', 'ordinary 100.02', 'weighted rates', 'different rates half tetri', 'discount expenses eligibility',
        'repeated partial settlement', 'historical preservation', 'Israeli fixed partial payouts', 'Israeli percent'];

    private int $checks = 0;

    private function check(bool $ok, string $message): void
    {
        if (! $ok) {
            throw new RuntimeException($message);
        }
        $this->checks++;
    }

    private function visit(Doctor $doctor, array $lines, string $paid, bool $israel = false, int $discount = 0): Visit
    {
        $patient = Patient::create(['first_name' => 'Synthetic', 'last_name' => 'Precision',
            'patient_group_id' => $israel ? PatientGroup::israelPartnerId() : PatientGroup::clinicId()]);
        $visit = Visit::create(['patient_id' => $patient->id, 'doctor_id' => $doctor->id, 'visit_date' => '2026-11-27',
            'currency' => 'GEL', 'total_price' => array_sum(array_map(fn ($line) => $line[0] * $line[1], $lines)),
            'discount_type' => 'percent', 'discount_value' => $discount]);
        foreach ($lines as $index => [$quantity, $price, $expense, $category]) {
            $catalog = TreatmentCase::create(['name' => 'Synthetic service '.$index, 'category' => $category,
                'triggers_owner_split' => $index === 0 && $doctor->isOwnerSplitDoctor(), 'is_active' => true]);
            $item = $visit->treatmentCaseItems()->create(['treatment_case_id' => $catalog->id,
                'quantity' => $quantity, 'unit_price' => $price, 'currency' => 'GEL']);
            if ($expense > 0) {
                $item->directExpenses()->create(['name' => 'Materials', 'amount' => $expense, 'currency' => 'GEL']);
            }
        }
        if ((float) $paid > 0) {
            $visit->payments()->create(['amount' => $paid, 'currency' => 'GEL', 'payment_date' => '2026-11-27', 'payment_method' => 'cash']);
        }

        return $visit->fresh();
    }

    private function report(Doctor $doctor, bool $israel = false): array
    {
        return app(DoctorCompensationCalculator::class)->calculate($doctor->id, '2026-11-01', '2026-12-01',
            patientGroup: $israel ? 'israel-partner' : 'clinic');
    }

    private function settle(Doctor $doctor, bool $israel = false): SalarySettlement
    {
        $cycle = $israel ? null : ClinicPayrollCycle::create(['payroll_date' => today(), 'status' => 'draft']);

        return app(SalarySettlementService::class)->settle($doctor->id, '2026-11-01', '2026-12-01',
            (float) $doctor->compensation_percentage, auth()->id(), patientGroup: $israel ? 'israel-partner' : 'clinic',
            israeliLabOnly: $israel, clinicPayrollCycleId: $cycle?->id, deferIsraeliPayment: $israel)[0];
    }

    private function reject(callable $operation): void
    {
        try {
            $operation();
        } catch (ValidationException) {
            $this->checks++;

            return;
        }
        throw new RuntimeException('Repeated settlement/payment was accepted');
    }

    public function run(string $case): array
    {
        DB::beginTransaction();
        try {
            $owner = str_starts_with($case, 'owner') || $case === 'historical preservation';
            $sourceKey = str_contains($case, 'nodar') ? 'nodar' : 'levan';
            $doctor = Doctor::create(['first_name' => 'Synthetic', 'last_name' => 'Source', 'is_active' => true,
                'compensation_percentage' => 30, ...($owner ? ['owner_split_key' => $sourceKey] : [])]);
            if ($owner) {
                $other = Doctor::create(['first_name' => 'Synthetic', 'last_name' => 'Other', 'is_active' => true,
                    'compensation_percentage' => 30, 'owner_split_key' => $sourceKey === 'levan' ? 'nodar' : 'levan']);
                $tiny = $case === 'owner one tetri nodar';
                $odd = str_contains($case, 'odd');
                $visit = $this->visit($doctor, $tiny ? [[1, 1, 0, 'surgery']]
                    : [[7, 2000, 4200, 'surgery'], [13, 50, 0, 'surgery']], $tiny ? '0.01' : ($odd ? '5000.01' : '5000.00'));
                $row = $this->report($doctor)['details'][0];
                $base = $tiny ? 1 : ($odd ? 80001 : 80000);
                $expected = CompensationAllocation::ownerTarget($base, $sourceKey);
                $this->check(CompensationAllocation::minor($row['base_total']) === $base, 'Owner base changed');
                $this->check(CompensationAllocation::minor($row['doctor_share']) === $expected, 'Wrong source owner amount');
                $this->check(CompensationAllocation::minor($row['counterpart_share']) === $base - $expected, 'Owner halves do not conserve base');
                $this->check(array_sum(array_map(fn ($i) => CompensationAllocation::minor($i['doctor_share']), $row['items'])) === $expected, 'Line sum differs');
                $compact = app(DoctorCompensationCalculator::class)->payableSummaries(collect([$doctor, $other]), true);
                $this->check(CompensationAllocation::minor($compact[$doctor->id]['clinic']['GEL']) === $expected, 'Compact source mismatch');
                $this->check(CompensationAllocation::minor($compact[$other->id]['clinic']['GEL']) === $base - $expected, 'Compact counterpart mismatch');
                if ($tiny) {
                    $review = app(ClinicPayrollCycleService::class)->preview();
                    $this->check(collect($review['doctors'])->contains('id', $doctor->id), 'Zero source with positive counterpart omitted');
                    // A deferred review may be reprojected after catalog imaging reclassification.
                    $imaging = TreatmentCase::create(['name' => 'Synthetic imaging', 'category' => 'tomography', 'is_active' => true]);
                    $excluded = $visit->treatmentCaseItems()->create(['treatment_case_id' => $imaging->id, 'quantity' => 1, 'unit_price' => 1, 'currency' => 'GEL']);
                    foreach ($review['doctors'] as &$reviewRow) {
                        if ($reviewRow['id'] === $doctor->id) {
                            $reviewRow['report']['details'][0]['items'][] = ['id' => $excluded->id, 'source_type' => 'visit', 'salary_approved' => null];
                        }
                    }
                    unset($reviewRow);
                    $method = new \ReflectionMethod(ClinicPayrollCycleService::class, 'refreshDeferredDoctorReports');
                    $refreshed = $method->invoke(app(ClinicPayrollCycleService::class), $review);
                    $this->check(collect($refreshed['doctors'])->contains('id', $doctor->id), 'Deferred review dropped the zero source owner');
                }
                if ($case === 'historical preservation') {
                    $old = SalarySettlement::create(['doctor_id' => $doctor->id, 'period_start' => '2026-01-01', 'period_end' => '2026-01-31',
                        'settled_at' => '2026-01-31', 'currency' => 'GEL', 'patient_group_slug' => 'clinic', 'salary_total' => '400.01', 'performed_total' => 800, 'direct_expense_total' => 0, 'base_total' => 800, 'percentage' => 50, 'status' => 'confirmed']);
                    $oldRaw = $old->fresh()->getRawOriginal();
                    $oldItem = $old->items()->create(['revenue' => 800, 'direct_expense' => 0, 'salary_base' => 800,
                        'doctor_share' => '400.01', 'doctor_share_snapshot' => '400.01', 'base_snapshot' => 800]);
                    $oldItemRaw = $oldItem->fresh()->getRawOriginal();
                    $oldMovementId = DB::table('finance_transactions')->insertGetId(['type' => 'expense', 'category' => 'salary',
                        'transaction_date' => '2026-01-31', 'amount' => '400.01', 'currency' => 'GEL', 'payment_method' => 'bank_transfer',
                        'salary_settlement_id' => $old->id]);
                    $oldMovement = DB::table('finance_transactions')->where('id', $oldMovementId)->first();
                }
                $settlement = $this->settle($doctor);
                $this->check(CompensationAllocation::minor($settlement->salary_total) === $expected, 'Persisted salary differs from preview');
                $this->check(CompensationAllocation::minor($settlement->items()->sum('doctor_share_snapshot')) === $expected, 'Stored line sum differs');
                $share = OwnerSalaryShare::where('visit_id', $visit->id)->sole();
                $this->check(CompensationAllocation::minor($share->amount) === $base - $expected, 'Persisted counterpart differs');
                $this->check(CompensationAllocation::minor($share->recipientSettlement->salary_total) === $base - $expected, 'Counterpart settlement differs');
                if (isset($old)) {
                    $this->check($old->fresh()->getRawOriginal() === $oldRaw, 'Historical salary changed');
                    $this->check($oldItem->fresh()->getRawOriginal() === $oldItemRaw, 'Historical line snapshot changed');
                    $this->check(DB::table('finance_transactions')->where('id', $oldMovementId)->first() == $oldMovement, 'Historical financial movement changed');
                }
                $this->check($this->report($doctor)['details'] === [], 'Settled lines reopened');
            } elseif (str_starts_with($case, 'Israeli')) {
                $fixed = $case === 'Israeli fixed partial payouts';
                $doctor->update(['israeli_visit_salary_type' => $fixed ? 'fixed' : 'percent', 'israeli_visit_salary_rate' => $fixed ? '100.05' : '33.33']);
                $visit = $this->visit($doctor, array_fill(0, 3, [1, 100, 0, 'surgery']), '0', true);
                $expected = $fixed ? 10005 : 9999;
                $row = $this->report($doctor, true)['details'][0];
                $this->check(CompensationAllocation::minor($row['doctor_share']) === $expected, 'Israeli rule changed');
                $settlement = $this->settle($doctor, true);
                $oldRaw = $settlement->fresh()->getRawOriginal();
                $this->check(CompensationAllocation::minor($settlement->salary_total) === $expected, 'Israeli snapshot differs');
                $visit->patient->partnerPayments()->create(['amount' => 1000, 'currency' => 'GEL', 'payment_method' => 'cash', 'paid_at' => today()]);
                $payouts = app(IsraeliSalaryPayoutService::class);
                foreach ([1, 1, $expected - 2] as $minor) {
                    $key = (string) Str::uuid();
                    $rows = [['source' => 'israeli', 'currency' => 'GEL', 'amount' => $minor / 100]];
                    $paid = $payouts->payRemaining($settlement->id, $rows, $key, auth()->user());
                    $this->check($payouts->payRemaining($settlement->id, $rows, $key, auth()->user())->id === $paid->id, 'Partial payout duplicated');
                }
                $this->check(CompensationAllocation::minor($settlement->payouts()->sum('total_gel')) === $expected, 'Partial payouts exceed earned salary');
                $this->check($payouts->remaining($settlement) === 0.0, 'Partial payout remainder not zero');
                $this->reject(fn () => $payouts->payRemaining($settlement->id, [['source' => 'israeli', 'currency' => 'GEL', 'amount' => '.01']], (string) Str::uuid(), auth()->user()));
                $this->check($settlement->fresh()->getRawOriginal() === $oldRaw, 'Immutable Israeli salary changed');
            } else {
                $partial = $case === 'repeated partial settlement';
                if ($case === 'different rates half tetri') {
                    $doctor->update(['compensation_category_percentages' => ['surgery' => 0, 'therapy' => 100]]);
                    $visit = $this->visit($doctor, [[1, 1, 0, 'surgery'], [1, 1, 0, 'therapy']], '0.01');
                    $target = 1;
                } elseif ($case === 'weighted rates') {
                    $doctor->update(['compensation_category_percentages' => ['surgery' => 20, 'therapy' => 30, 'orthopedics' => 40]]);
                    $visit = $this->visit($doctor, [[1, 100, 5, 'surgery'], [1, 200, 0, 'therapy'], [1, 300, 0, 'orthopedics']], '100.05');
                    $target = 3168;
                } elseif ($case === 'discount expenses eligibility') {
                    $visit = $this->visit($doctor, [[1, 1000, 100, 'surgery'], [1, 1000, 0, 'therapy'], [1, 1000, 0, 'tomography']], '1500', discount: 20);
                    $target = 27000;
                } else {
                    $paid = $partial ? '0.05' : (str_contains($case, '100.05') ? '100.05' : '100.02');
                    $visit = $this->visit($doctor, array_fill(0, 3, [1, 100, 0, 'surgery']), $paid);
                    $target = $partial ? 2 : ($paid === '100.05' ? 3002 : 3001);
                }
                $row = $this->report($doctor)['details'][0];
                $this->check(CompensationAllocation::minor($row['doctor_share']) === $target, 'Weighted aggregate incorrect');
                $this->check(array_sum(array_map(fn ($i) => CompensationAllocation::minor($i['doctor_share']), $row['items'])) === $target, 'Allocated lines differ');
                $snapshot = $this->settle($doctor);
                $this->check(CompensationAllocation::minor($snapshot->salary_total) === $target, 'Persisted ordinary salary differs');
                $this->check(CompensationAllocation::minor($snapshot->items()->sum('doctor_share_snapshot')) === $target, 'Ordinary snapshots differ');
                if ($partial) {
                    $this->check($snapshot->items()->count() === 3, 'Rounded zero line was left unsettled');
                    $before = $snapshot->fresh()->getRawOriginal();
                    $this->reject(fn () => app(SalarySettlementService::class)->settle($doctor->id, '2026-11-01', '2026-12-01', 30, auth()->id(), patientGroup: 'clinic'));
                    $visit->payments()->create(['amount' => '.01', 'currency' => 'GEL', 'payment_date' => today(), 'payment_method' => 'cash']);
                    $this->check($this->report($doctor)['details'] === [], 'Later payment reopened finalized lines');
                    $this->check($snapshot->fresh()->getRawOriginal() === $before, 'Earlier partial settlement changed');
                }
            }

            return ['case' => $case, 'checks' => $this->checks, 'passed' => true];
        } finally {
            DB::rollBack();
        }
    }
}
