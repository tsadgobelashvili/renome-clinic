<?php

namespace Tests\Support;

use App\Models\CashboxTransaction;
use App\Models\PartnerPatientPayment;
use App\Models\Payment;
use App\Models\TreatmentCase;
use App\Models\Visit;
use App\Services\DoctorCompensationCalculator;
use App\Services\Finance\AccountingLedger;
use App\Services\IsraeliPatientPaymentService;
use App\Services\PartnerFinanceSummary;
use App\Services\VisitPaymentRouting;
use App\Services\VisitPaymentSubmission;
use App\Support\CashboxManager;
use App\Support\PaymentPresentation;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use RuntimeException;

/** Shared accounting assertions for SQLite and the owned native PostgreSQL harness. */
final class VisitClinicPaymentScenarios
{
    public const CASES = ['israeli GEL cash', 'israeli GEL card', 'israeli GEL bank_transfer',
        'israeli USD cash', 'israeli USD card', 'israeli USD bank_transfer',
        'clinic GEL cash', 'clinic GEL card', 'clinic GEL bank_transfer',
        'clinic USD cash', 'clinic USD card', 'clinic USD bank_transfer',
        'mixed CT', 'clinic CT', 'without payment', 'direct Israeli', 'historical', 'rollback', 'fixed salary', 'ordinary salary'];

    private int $checks = 0;

    private function check(bool $ok, string $message): void
    {
        if (! $ok) {
            throw new RuntimeException($message);
        }
        $this->checks++;
    }

    private function post(Visit $visit, array $data): void
    {
        app(VisitPaymentSubmission::class)->run($visit->patient_id, $data, function ($submission) use ($visit, $data) {
            app(VisitPaymentRouting::class)->postCombined($visit, $data, $submission);
            return $visit;
        });
    }

    private function salary(Visit $visit): array
    {
        return app(DoctorCompensationCalculator::class)->calculate($visit->doctor_id,
            today()->startOfMonth()->toDateString(), today()->toDateString())['details'][0];
    }

    public function run(string $case): array
    {
        DB::beginTransaction();
        try {
            $clinic = str_starts_with($case, 'clinic ');
            $visit = (new VisitWithoutPaymentScenarios)->fixture(mode: $case === 'without payment', clinic: $clinic,
                price: 150, type: $case === 'fixed salary' ? 'fixed' : ($case === 'ordinary salary' ? 'ordinary' : 'percent'));
            $group = $visit->patient->patient_group_id;
            $salary = $this->salary($visit);
            $currency = str_contains($case, ' USD ') ? 'USD' : 'GEL';
            $method = str_ends_with($case, 'card') ? 'card' : (str_ends_with($case, 'bank_transfer') ? 'bank_transfer' : 'cash');
            $value = $currency === 'USD' ? 57.92 : 150.0;
            $data = ['payment_request_key' => (string) Str::uuid(), 'amount' => 150, 'currency' => 'GEL',
                'splits' => [['amount' => $value, 'currency' => $currency, 'payment_method' => $method,
                    'exchange_rate' => $currency === 'USD' ? 2.59 : null]]];
            if (in_array($case, ['mixed CT', 'clinic CT', 'rollback'])) {
                $ct = TreatmentCase::create(['name' => 'Synthetic CT', 'category' => 'tomography', 'is_active' => true]);
                $visit->treatmentCaseItems()->create(['treatment_case_id' => $ct->id, 'quantity' => 1, 'unit_price' => 60, 'currency' => 'GEL']);
                $visit->syncTreatmentItemsTotal();
                $visit->refresh();
                $data = [...$data, 'amount' => 210, 'ct_payment_amount' => 60, 'treatment_payment_amount' => 150,
                    'splits' => [['amount' => 84, 'currency' => 'USD', 'exchange_rate' => 2.5, 'payment_method' => 'cash']]];
                $currency = 'USD';
                $value = 84.0;
            }
            if ($case === 'without payment') {
                try {
                    $this->post($visit, $data);
                    throw new RuntimeException('Without-payment visit accepted a receipt');
                } catch (ValidationException) {
                    $this->checks++;
                }
                $this->check(Payment::count() === 0 && PartnerPatientPayment::count() === 0 && CashboxTransaction::count() === 0, 'Without-payment income');
                $this->check($visit->fresh()->remaining_amount === 0.0 && $visit->fresh()->paid_amount === 0.0, 'Without-payment debt or receipt');
                $this->check((float) $visit->fresh()->total_price === 150.0 && $salary['doctor_share'] === 45.0, 'Without-payment service/compensation lost');
            } elseif ($case === 'direct Israeli') {
                app(IsraeliPatientPaymentService::class)->create(['patient_id' => $visit->patient_id, 'amount' => 57.92,
                    'currency' => 'USD', 'payment_method' => 'cash', 'paid_at' => today()->toDateString()]);
                $this->check(PartnerPatientPayment::count() === 1 && Payment::count() === 0 && CashboxTransaction::count() === 0, 'Explicit Israeli route changed');
                $this->check(app(PartnerFinanceSummary::class)->receivedTotals()['USD'] === 57.92, 'Israeli balance wrong');
            } elseif ($case === 'historical') {
                $receipt = $visit->patient->partnerPayments()->create(['visit_id' => $visit->id, 'amount' => 57.92,
                    'currency' => 'USD', 'payment_method' => 'cash', 'paid_at' => now()]);
                $before = $receipt->fresh()->getRawOriginal();
                $loaded = Visit::with('israeliReceipts')->findOrFail($visit->id);
                $this->check($loaded->israeliReceipts->sole()->currency === 'USD' && (float) $loaded->israeliReceipts->sole()->amount === 57.92, 'Historical display data lost');
                $this->check($receipt->fresh()->getRawOriginal() === $before && Payment::count() === 0, 'Historical receipt reclassified');
            } else {
                if ($case === 'rollback') {
                    $event = 'eloquent.creating: '.Payment::class;
                    $events = Payment::getEventDispatcher();
                    $attempts = 0;
                    $events->listen($event, function () use (&$attempts): void {
                        if (++$attempts === 2) {
                            throw new RuntimeException('Synthetic posting failure');
                        }
                    });
                    try {
                        $this->post($visit, $data);
                        throw new RuntimeException('Failure injection did not run');
                    } catch (RuntimeException $exception) {
                        $this->check($exception->getMessage() === 'Synthetic posting failure', $exception->getMessage());
                    } finally {
                        $events->forget($event);
                    }
                    $this->check(Payment::count() === 0 && CashboxTransaction::count() === 0 && PartnerPatientPayment::count() === 0, 'Partial posting survived');
                    $this->check(DB::table('visit_payment_allocations')->count() === 0 && DB::table('visit_payment_submissions')->count() === 0, 'Failed claim survived');
                }
                $this->post($visit, $data);
                $this->post($visit, $data);
                $this->check(PartnerPatientPayment::count() === 0, 'Visit payment leaked into Israeli Finance');
                $this->check(Payment::count() === (in_array($case, ['mixed CT', 'rollback']) ? 2 : 1), 'Duplicate Clinic receipts');
                $this->check((float) Payment::sum('amount') === (float) $data['amount'], 'Wrong settlement value');
                $this->check((float) CashboxTransaction::sum('amount') === $value, 'Wrong native received value');
                $this->check(CashboxTransaction::where('currency', '!=', $currency)->count() === 0
                    && CashboxTransaction::where('payment_method', '!=', $method)->count() === 0, 'Currency/method lost');
                $this->check(app(PartnerFinanceSummary::class)->receivedTotals()[$currency] === 0.0, 'Israeli balance changed');
                $this->check(app(CashboxManager::class)->physicalCashBalances()[$currency] === ($method === 'cash' ? $value : 0.0), 'Physical cash wrong');
                $income = app(AccountingLedger::class)->pnl(today()->toDateString(), today()->toDateString(), businessSource: 'clinic')->where('metric', 'revenue')->where('currency', $currency)->sum('amount');
                $this->check(round((float) $income, 2) === $value, 'Duplicate or missing accounting income');
                $this->check($visit->fresh()->remaining_amount === 0.0 && $visit->patient->fresh()->patient_group_id === $group, 'Debt/group changed');
                if (! $clinic) {
                    $after = $this->salary($visit->fresh());
                    $this->check($salary['doctor_share'] === $after['doctor_share'] && $salary['base_total'] === $after['base_total'], 'Israeli compensation rule changed');
                }
                if (in_array($case, ['mixed CT', 'clinic CT', 'rollback'])) {
                    $this->check(PaymentPresentation::tomographyAmountsByCurrency(Payment::with(['splits', 'visit.treatmentCaseItems.treatmentCase'])->get())->all() === ['USD' => 24.0], 'Treatment counted as CT income');
                    $loaded = Visit::withRoutedPaidAmount()->with(['patient.patientGroup', 'payments.splits', 'israeliReceipts', 'treatmentCaseItems.treatmentCase'])->findOrFail($visit->id);
                    $this->check($loaded->remaining_amount === $visit->fresh()->remaining_amount, 'Batch settlement differs');
                }
                $this->check(DB::table('visit_payment_submissions')->count() === 1, 'Duplicate request claim');
            }
            return ['case' => $case, 'checks' => $this->checks];
        } finally {
            DB::rollBack();
        }
    }
}
