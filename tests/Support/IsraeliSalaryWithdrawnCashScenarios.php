<?php

namespace Tests\Support;

use App\Models\CashboxDay;
use App\Models\CashboxTransaction;
use App\Models\Doctor;
use App\Models\FinanceTransaction;
use App\Models\PartnerFinanceTransaction;
use App\Models\Patient;
use App\Models\PatientGroup;
use App\Models\SalaryPayout;
use App\Models\SalarySettlement;
use App\Services\FinanceManager;
use App\Services\FinanceUsdUsageService;
use App\Services\IsraeliDoctorPayoutHistory;
use App\Services\IsraeliSalaryPayoutCarry;
use App\Services\IsraeliSalaryPayoutService;
use App\Services\PartnerFinanceSummary;
use App\Support\CashboxManager;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use RuntimeException;

/** The same persisted-money scenarios run on SQLite and native PostgreSQL. Synthetic data only. */
final class IsraeliSalaryWithdrawnCashScenarios
{
    public const CASES = ['Israeli GEL', 'withdrawn GEL', 'withdrawn with empty Israeli', 'split GEL', 'insufficient Israeli',
        'insufficient withdrawn', 'summed withdrawn', 'current drawer is not held cash', 'USD unchanged',
        'withdrawn USD forbidden', 'retry and changed request', 'advance and remaining', 'posting rollback',
        'history and immutable records', 'bank settlement withdrawn cash'];

    private int $checks = 0;

    public static function row(string $source, float $amount, string $currency = 'GEL'): array
    {
        return ['source' => $source, 'amount' => $amount, 'currency' => $currency,
            'exchange_rate' => $currency === 'USD' ? 2.5 : null];
    }

    public function fixture(float $held = 500, float $israeli = 500, bool $close = true, string $method = 'cash'): SalarySettlement
    {
        $patient = Patient::create(['first_name' => 'Synthetic', 'last_name' => 'Funding',
            'patient_group_id' => PatientGroup::israelPartnerId()]);
        foreach (['GEL', 'USD'] as $currency) {
            if ($israeli <= 0) {
                continue;
            }
            $patient->partnerPayments()->create(['amount' => $israeli, 'currency' => $currency,
                'payment_method' => 'cash', 'paid_at' => now()]);
        }
        app(FinanceManager::class)->create(['type' => 'income', 'category' => 'other_income', 'amount' => $held,
            'currency' => 'GEL', 'payment_method' => 'cash', 'cash_source' => 'current_cashier',
            'transaction_date' => $close ? today()->subDay() : today()]);
        if ($close) {
            CashboxDay::whereDate('date', today()->subDay())->update(['status' => 'closed',
                'actual_closing_balance' => $held, 'carry_forward_balance' => 0]);
        }
        $doctor = Doctor::create(['first_name' => 'Synthetic', 'last_name' => 'Funding', 'is_active' => true]);

        return $this->settlement($doctor->id, method: $method);
    }

    public function settlement(int $doctorId, float $salary = 100, string $method = 'cash'): SalarySettlement
    {
        return SalarySettlement::create(['doctor_id' => $doctorId, 'period_start' => today()->startOfMonth(),
            'period_end' => today(), 'settled_at' => now(), 'patient_group_slug' => 'israel-partner',
            'currency' => 'GEL', 'salary_total' => $salary, 'uses_allocations' => true, 'status' => 'confirmed',
            'israeli_payment_method' => $method, 'performed_total' => $salary, 'paid_amount' => 0,
            'outstanding_amount' => 0, 'direct_expense_total' => 0, 'base_total' => $salary, 'percentage' => 100]);
    }

    private function check(bool $condition, string $message): void
    {
        if (! $condition) {
            throw new RuntimeException($message);
        }
        $this->checks++;
    }

    private function reject(callable $operation): void
    {
        try {
            $operation();
        } catch (ValidationException) {
            $this->checks++;

            return;
        }
        throw new RuntimeException('Unsafe payout accepted');
    }

    public function run(string $case): array
    {
        $israeliOpening = $case === 'withdrawn with empty Israeli' ? 0.0 : 500.0;
        $settlement = $this->fixture(israeli: $israeliOpening, close: $case !== 'current drawer is not held cash',
            method: $case === 'bank settlement withdrawn cash' ? 'bank_transfer' : 'cash');
        $service = app(IsraeliSalaryPayoutService::class);
        $key = (string) Str::uuid();
        $rows = match ($case) {
            'Israeli GEL' => [self::row('israeli', 100)],
            'split GEL' => [self::row('israeli', 40), self::row('withdrawn_cash', 60)],
            'insufficient Israeli' => [self::row('israeli', 501)],
            'insufficient withdrawn' => [self::row('withdrawn_cash', 501)],
            'summed withdrawn' => [self::row('withdrawn_cash', 300), self::row('withdrawn_cash', 201)],
            'USD unchanged' => [self::row('israeli', 40, 'USD')],
            'withdrawn USD forbidden' => [self::row('withdrawn_cash', 40, 'USD')],
            'advance and remaining' => [self::row('withdrawn_cash', 100.01)],
            'posting rollback' => [self::row('israeli', 40), self::row('withdrawn_cash', 60)],
            default => [self::row('withdrawn_cash', 100)],
        };
        $pay = fn (array $allocations = [], ?string $requestKey = null) => $service->payRemaining(
            $settlement->id, $allocations ?: $rows, $requestKey ?? $key, auth()->user());
        $settlement = $settlement->fresh();
        $oldSettlement = $settlement->getRawOriginal();
        $cashboxCount = CashboxTransaction::count();
        $failed = in_array($case, ['insufficient Israeli', 'insufficient withdrawn', 'summed withdrawn',
            'current drawer is not held cash', 'withdrawn USD forbidden', 'posting rollback'], true);
        if ($case === 'posting rollback') {
            Event::listen('eloquent.creating: '.FinanceTransaction::class, function (FinanceTransaction $movement) {
                if ($movement->salary_payout_allocation_id) {
                    throw new RuntimeException('Synthetic posting failure');
                }
            });
            try {
                $pay();
                throw new RuntimeException('Failure not raised');
            } catch (RuntimeException $exception) {
                $this->check($exception->getMessage() === 'Synthetic posting failure', 'Wrong failure');
            } finally {
                Event::forget('eloquent.creating: '.FinanceTransaction::class);
            }
        } elseif ($failed) {
            $this->reject(fn () => $pay());
        } else {
            $payout = $pay();
            $this->check($payout->allocations->count() === count($rows), 'Missing allocation');
            $this->check($service->remaining($settlement) === 0.0, 'Salary not covered');
            $this->check((float) $payout->actual_paid_gel === ($case === 'advance and remaining' ? 100.01 : 100.0), 'Wrong actual payout');
            if ($case === 'retry and changed request') {
                $this->check($pay()->id === $payout->id, 'Retry created another payout');
                $this->reject(fn () => $pay([self::row('israeli', 100)]));
            }
            if ($case === 'history and immutable records') {
                $entry = app(IsraeliDoctorPayoutHistory::class)->forDoctor($settlement->doctor_id)->sole();
                $this->check($entry['payments'][0]['funding'] === 'withdrawn_cash', 'History lost source');
                $this->check($entry['payments'][0]['method'] === 'cash', 'History lost method');
                $this->reject(fn () => $payout->allocations->sole()->update(['amount' => 1]));
                $this->reject(fn () => FinanceTransaction::whereNotNull('salary_payout_allocation_id')->sole()->delete());
            }
        }
        $withdrawn = $failed ? 0.0 : collect($rows)->where('source', 'withdrawn_cash')->sum('amount');
        $israeliGel = $failed ? 0.0 : collect($rows)->where('source', 'israeli')->where('currency', 'GEL')->sum('amount');
        $israeliUsd = $failed ? 0.0 : collect($rows)->where('currency', 'USD')->sum('amount');
        $israeli = app(PartnerFinanceSummary::class)->accountBalances();
        $this->check($israeli['cash']['GEL'] === round($israeliOpening - $israeliGel, 2), 'Israeli GEL double/wrong deduction');
        $this->check($israeli['cash']['USD'] === round($israeliOpening - $israeliUsd, 2), 'Israeli USD changed');
        $this->check(app(FinanceUsdUsageService::class)->cashBalances('clinic')['GEL'] === round(500.0 - $withdrawn, 2), 'Wrong held/physical cash');
        $this->check(app(CashboxManager::class)->availableCashForOpening(app(CashboxManager::class)->today())['GEL']
            === ($case === 'current drawer is not held cash' ? 0.0 : round(500 - $withdrawn, 2)), 'Wrong retained cash');
        $this->check(CashboxTransaction::count() === $cashboxCount, 'Second drawer movement created');
        $this->check(SalaryPayout::count() === ($failed ? 0 : 1), 'Duplicate or partial payout');
        $this->check(PartnerFinanceTransaction::count() === ($failed ? 0 : collect($rows)->where('source', 'israeli')->count()), 'Wrong Israeli movement count');
        $expenses = FinanceTransaction::whereNotNull('salary_payout_allocation_id')->get();
        $this->check($expenses->count() === ($failed ? 0 : collect($rows)->where('source', 'withdrawn_cash')->count()), 'Wrong held movement count');
        foreach ($expenses as $expense) {
            $this->check($expense->cash_source === 'withdrawn_cash' && $expense->payment_method === 'cash'
                && $expense->funding_source === 'clinic' && $expense->cashboxTransaction === null, 'Incorrect accounting source');
        }
        $this->check($settlement->fresh()->getRawOriginal() === $oldSettlement, 'Historical settlement changed');
        if ($case === 'advance and remaining') {
            $carry = app(IsraeliSalaryPayoutCarry::class);
            $this->check($carry->balances($settlement->doctor_id)['GEL'] === 0.01, 'Wrong advance');
            $next = $this->settlement($settlement->doctor_id);
            $partial = $service->payRemaining($next->id, [self::row('withdrawn_cash', 40)], (string) Str::uuid(), auth()->user());
            $this->check((float) $partial->advance_applied_gel === 0.01 && $service->remaining($next) === 59.99, 'Advance/remainder changed');
            $service->payRemaining($next->id, [self::row('israeli', 59.99)], (string) Str::uuid(), auth()->user());
            $this->check($service->remaining($next) === 0.0 && $carry->balances($settlement->doctor_id)['GEL'] === 0.0, 'Partial completion changed');
        }

        return ['case' => $case, 'checks' => $this->checks];
    }
}
