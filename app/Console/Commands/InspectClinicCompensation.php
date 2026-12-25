<?php
namespace App\Console\Commands;

use App\Models\{Doctor, PatientGroup, Visit};
use App\Services\{ClinicReceiptCompensation, DoctorCompensationCalculator};
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class InspectClinicCompensation extends Command
{
    protected $signature = 'clinic-compensation:inspect {--visit= : Limit to one visit}';
    protected $description = 'Read-only PostgreSQL preview of unpaid Clinic compensation and review flags';

    public function handle(): int
    {
        if (DB::getDriverName() !== 'pgsql' || !ClinicReceiptCompensation::installed()) {
            $this->error('PostgreSQL and the additive migration are required; activation is not required.');
            return self::FAILURE;
        }
        $id = $this->option('visit');
        if ($id !== null && (!ctype_digit((string)$id) || (int)$id < 1)) {
            $this->error('Invalid visit ID.');
            return self::FAILURE;
        }
        $previous = config('clinic_compensation.incremental_receipts');
        DB::beginTransaction();
        try {
            DB::statement('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ, READ ONLY');
            DB::statement("SET LOCAL statement_timeout = '60s'");
            config(['clinic_compensation.incremental_receipts'=>true]);
            $ids = $id === null ? Doctor::orderBy('id')->pluck('id')
                : Visit::withCancelled()->whereKey((int)$id)->pluck('doctor_id')->filter();
            $found = false;
            foreach ($ids as $doctorId) {
                $report = app(DoctorCompensationCalculator::class)->calculate(
                    (int)$doctorId, '1900-01-01', today()->toDateString(),
                    patientGroup: PatientGroup::CLINIC_SLUG,
                    selectedVisitIds: $id === null ? null : [(int)$id],
                );
                foreach ($report['details'] as $row) {
                    if (empty($row['receipt_based'])) continue;
                    $found = true;
                    $this->line(json_encode([
                        'visit_id'=>$row['visit_id'], 'doctor_id'=>$doctorId,
                        'visit_date'=>$row['visit_date'], 'receipt_dates'=>$row['receipt_dates'],
                        'currency'=>$row['currency'], 'payable'=>$row['doctor_share'],
                        'counterpart_payable'=>$row['counterpart_share'],
                        'owner_review_reasons'=>$row['owner_review_reasons'],
                        'historical_rounding_information'=>$row['historical_rounding_information'],
                        'cumulative_expense_total'=>$row['cumulative_expense_total'],
                        'cumulative_distributable'=>$row['cumulative_distributable'],
                        'cumulative_doctor_entitlement'=>$row['cumulative_doctor_entitlement'],
                        'cumulative_counterpart_entitlement'=>$row['cumulative_counterpart_entitlement'],
                        'previous_counterpart_compensation'=>$row['previous_counterpart_compensation'],
                        'strict_doctor_residual'=>$row['strict_doctor_residual'],
                        'strict_counterpart_residual'=>$row['strict_counterpart_residual'],
                        'period_mathematical_doctor_entitlement'=>$row['period_mathematical_doctor_entitlement'],
                        'period_mathematical_counterpart_entitlement'=>$row['period_mathematical_counterpart_entitlement'],
                        'legacy_owner_evidence'=>$row['legacy_owner_evidence'],
                        'expense_evidence'=>$row['expense_evidence'],
                        'accepted_expense_evidence'=>$row['accepted_expense_evidence'],
                        'procedures'=>array_map(fn ($item)=>[
                            'id'=>$item['id'], 'percentage'=>$item['applied_percentage'],
                            'cumulative_entitlement'=>$item['cumulative_entitlement'],
                            'confirmed_allocations'=>$item['previous_compensation'],
                            'payable'=>$item['doctor_share'],
                        ],$row['items']),
                    ],JSON_THROW_ON_ERROR));
                }
            }
            if (!$found) $this->info('No unpaid entitlement or review flags found. Missing or ineligible visits are not certified as settled.');
            return self::SUCCESS;
        } finally {
            DB::rollBack();
            config(['clinic_compensation.incremental_receipts'=>$previous]);
        }
    }
}
