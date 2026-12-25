<?php

namespace App\Services;

use App\Models\Doctor;
use App\Models\LabMainWork;
use App\Models\OwnerSalaryShare;
use App\Models\PatientGroup;
use App\Models\SalarySettlement;
use App\Models\SalarySettlementItem;
use App\Models\Visit;
use App\Models\VisitTreatmentCase;
use App\Support\Currency;
use Brick\Math\BigRational;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;

class DoctorCompensationCalculator
{
    public array $clinicOwnerReviews = [];
    public const GROUP_ALL = 'all';
    public static function selectableVisitRows(array $report): Collection
    {
        return collect($report['details'] ?? [])->where('source_type','visit')
            ->filter(fn($row)=>empty($row['owner_review_reasons']) && empty($row['historical_rounding_information']));
    }

    /** Leave ordinary zero-payable work available for a later payment. Explicit
     * full-discount decisions still belong to the existing salary-fix snapshot. */
    public function finalizableClinicReport(array $report): array
    {
        $report['details'] = collect($report['details'])->map(function ($row) {
            if ($row['patient_group_slug'] === PatientGroup::CLINIC_SLUG) {
                $row['items'] = array_values(array_filter($row['items'], fn ($item) => $item['doctor_share'] > 0 || ($item['compensation_allocated'] ?? false) || ($item['is_full_discount'] ?? false)));
            }

            return $row;
        })->filter(fn ($row) => $row['items'] !== [])->values()->all();

        return $report;
    }

    public function defaultPeriodStart(int $doctorId, string $patientGroup = self::GROUP_ALL): string
    {
        if (ClinicReceiptCompensation::enabled() && $patientGroup === PatientGroup::CLINIC_SLUG) {
            $rows = $this->calculate($doctorId,'1900-01-01',today()->toDateString(),patientGroup:$patientGroup)['details'];
            return collect($rows)->map(fn ($row)=>$row['receipt_dates'][0] ?? date('Y-m-d',strtotime($row['visit_date'])))->min() ?: today()->toDateString();
        }
        $firstVisitDate = Visit::query()
            ->where('doctor_id', $doctorId)
            ->when($patientGroup !== self::GROUP_ALL, fn (Builder $query): Builder => $query
                ->whereHas('patient.patientGroup', fn (Builder $group): Builder => $group->where('slug', $patientGroup)))
            ->whereHas('treatmentCaseItems', fn (Builder $query): Builder => $this->unsettledItems($query))
            ->orderBy('visit_date')
            ->value('visit_date');

        $doctor = Doctor::query()->find($doctorId);
        $firstLabDate = in_array($patientGroup, [self::GROUP_ALL, PatientGroup::ISRAEL_PARTNER_SLUG], true)
            && $doctor
                ? app(IsraeliLabSalaryItems::class)->eligible($doctor)
                    ->map(fn (LabMainWork $work) => $work->labCase->case_date->toDateString())->min()
                : null;
        $firstManualDate = $doctor && in_array($patientGroup, [self::GROUP_ALL, PatientGroup::ISRAEL_PARTNER_SLUG], true)
            ? app(IsraeliManualLabSalaryCases::class)->eligible($doctor)
                ->map(fn (array $group): string => $group['root']->case_date->toDateString())->min() : null;

        $firstUnsettledDate = collect([$firstVisitDate, $firstLabDate, $firstManualDate])
            ->filter()
            ->sort()
            ->first();

        return $firstUnsettledDate
            ? date('Y-m-d', strtotime((string) $firstUnsettledDate))
            : today()->toDateString();
    }

    public function eligibleVisitsQuery(int $doctorId, string $from, string $until, string $patientGroup = self::GROUP_ALL): Builder
    {
        if (ClinicReceiptCompensation::enabled()) {
            return Visit::withCancelled()->where('doctor_id',$doctorId)->whereDate('visit_date','<=',min($until,today()->toDateString()))
                ->when($patientGroup !== self::GROUP_ALL,fn ($q)=>$q->where(fn ($group)=>$group
                    ->whereHas('patient.patientGroup',fn ($g)=>$g->where('slug',$patientGroup))
                    ->when($patientGroup === PatientGroup::CLINIC_SLUG,fn ($history)=>$history->orWhere(fn ($old)=>ClinicReceiptCompensation::historicalScope($old)))))
                ->where(function ($q) use ($from) {
                    $q->where(fn ($receipt)=>ClinicReceiptCompensation::visitScope($receipt))
                        ->orWhere(fn ($legacy)=>$legacy->whereNull('cancelled_at')->whereDate('visit_date','>=',$from)
                            ->whereHas('treatmentCaseItems',fn ($items)=>$this->unsettledItems($items)));
                })->where(fn ($eligible)=>$eligible->whereHas('treatmentCaseItems',fn ($items)=>$items->salaryEligible())
                    ->orWhere(fn ($historical)=>ClinicReceiptCompensation::historicalScope($historical)));
        }
        return Visit::query()
            ->where('doctor_id', $doctorId)
            ->whereDate('visit_date', '>=', $from)
            ->whereDate('visit_date', '<=', $until)
            ->when($patientGroup !== self::GROUP_ALL, fn (Builder $query): Builder => $query
                ->whereHas('patient.patientGroup', fn (Builder $group): Builder => $group->where('slug', $patientGroup)))
            ->whereHas('treatmentCaseItems', fn (Builder $query): Builder => $this->unsettledItems($query));
    }

    /** @return array<int, string> */
    public function cutoffVisitOptions(int $doctorId, string $from, string $until, ?string $search = null, string $patientGroup = self::GROUP_ALL): array
    {
        $query = $this->eligibleVisitsQuery($doctorId, $from, $until, $patientGroup);
        if (ClinicReceiptCompensation::enabled()) $query->whereKey(collect($this->calculate($doctorId,$from,$until,patientGroup:$patientGroup)['details'])->pluck('visit_id')->filter()->all());

        if (filled($search)) {
            $normalizedSearch = mb_strtolower(trim((string) $search));
            $pattern = '%'.$normalizedSearch.'%';
            preg_match('/(?:visit\s*#?\s*)?(\d+)/iu', $normalizedSearch, $idMatch);

            $query->where(function (Builder $query) use ($idMatch, $pattern): void {
                if (isset($idMatch[1])) {
                    $query->orWhere('id', (int) $idMatch[1]);
                }

                $query->orWhereHas('patient', fn (Builder $patient): Builder => $patient
                    ->whereRaw('LOWER(first_name) LIKE ?', [$pattern])
                    ->orWhereRaw('LOWER(last_name) LIKE ?', [$pattern])
                    ->orWhereRaw("LOWER(first_name || ' ' || last_name) LIKE ?", [$pattern])
                    ->orWhereRaw("LOWER(last_name || ' ' || first_name) LIKE ?", [$pattern]));
            });
        }

        return $this->orderedVisits($query)
            ->with(['patient', 'treatmentCaseItems' => fn ($query) => $query
                ->when(!ClinicReceiptCompensation::enabled(),fn ($q)=>$q->salaryUnsettled())->with('treatmentCase')])
            ->limit(50)
            ->get()
            ->mapWithKeys(fn (Visit $visit): array => [$visit->getKey() => $this->cutoffVisitLabelFromModel($visit)])
            ->all();
    }

    public function cutoffVisitLabel(int $doctorId, string $from, string $until, int $visitId, string $patientGroup = self::GROUP_ALL): ?string
    {
        $visit = $this->eligibleVisitsQuery($doctorId, $from, $until, $patientGroup)
            ->when(ClinicReceiptCompensation::enabled(),fn ($q)=>$q->whereKey(collect($this->calculate($doctorId,$from,$until,patientGroup:$patientGroup)['details'])->pluck('visit_id')->filter()->all()))
            ->whereKey($visitId)
            ->with('patient')
            ->first();

        return $visit ? $this->cutoffVisitLabelFromModel($visit) : null;
    }

    /** @return array<string, mixed> */
    public function calculate(
        int $doctorId,
        string $from,
        string $until,
        ?float $percentage = null,
        ?int $cutoffVisitId = null,
        string $patientGroup = self::GROUP_ALL,
        ?array $selectedLabWorkIds = null,
        bool $israeliLabOnly = false,
        array $approvedFullDiscountItemIds = [],
        array $manualCaseAmounts = [],
        ?array $selectedManualCaseIds = null,
        ?array $selectedVisitItemIds = null,
        ?array $selectedOwnerShareIds = null,
        ?array $selectedVisitIds = null,
    ): array {
        if (ClinicReceiptCompensation::enabled()) {
            validator(['from'=>$from,'until'=>$until],['from'=>'required|date_format:Y-m-d','until'=>'required|date_format:Y-m-d|after_or_equal:from'])->validate();
        }
        $approvedFullDiscountItems = array_fill_keys(array_map('intval', array_filter(
            $approvedFullDiscountItemIds,
            fn (mixed $id): bool => (is_int($id) || (is_string($id) && ctype_digit($id))) && (int) $id > 0,
        )), true);
        $israeliLabOnly = $israeliLabOnly && $patientGroup === PatientGroup::ISRAEL_PARTNER_SLUG;
        if ($israeliLabOnly) {
            $cutoffVisitId = null;
        }
        $doctor = Doctor::query()->findOrFail($doctorId);
        $defaultPercentage = (float) ($doctor->compensation_percentage ?? 0);
        $percentage ??= $defaultPercentage;
        $categoryPercentages = collect($doctor->compensation_category_percentages ?? [])
            ->map(fn (mixed $value): float => (float) $value);
        $useCategoryPercentages = $categoryPercentages->isNotEmpty()
            && abs($percentage - $defaultPercentage) < 0.00001;

        if ($percentage < 0 || $percentage > 100) {
            throw ValidationException::withMessages(['percentage' => 'ექიმის პროცენტი უნდა იყოს 0-დან 100-მდე.']);
        }

        $visitsQuery = $this->eligibleVisitsQuery($doctorId, $from, $until, $patientGroup);
        if ($selectedVisitIds !== null) {
            $visitsQuery->whereKey($selectedVisitIds);
        }
        if ($selectedVisitItemIds !== null) {
            $visitsQuery->whereHas('treatmentCaseItems', fn (Builder $query) => $query
                ->when(!ClinicReceiptCompensation::enabled(),fn ($q)=>$this->unsettledItems($q))->whereKey($selectedVisitItemIds));
        }
        if ($israeliLabOnly) {
            if (! $doctor->israeli_visit_salary_type) {
                $visitsQuery->whereRaw('1 = 0');
            } else {
                $visitsQuery->where('currency', 'GEL');
            }
        }

        if ($cutoffVisitId !== null) {
            $cutoffVisit = $this->eligibleVisitsQuery($doctorId, $from, $until, $patientGroup)
                ->whereKey($cutoffVisitId)
                ->first();

            if (! $cutoffVisit) {
                throw ValidationException::withMessages([
                    'cutoff_visit_id' => 'არჩეული საბოლოო Visit აღარ არის ხელმისაწვდომი.',
                ]);
            }

            $this->applyCutoff($visitsQuery, $cutoffVisit);
        }

        $visits = $this->orderedVisits($visitsQuery)
            ->with(['doctor', 'patient.patientGroup', 'payments', 'treatmentCaseItems' => fn ($query) => $query
                ->when($selectedVisitItemIds !== null, fn ($query) => $query->whereKey($selectedVisitItemIds))
                ->when(!ClinicReceiptCompensation::enabled(),fn ($q)=>$q->salaryUnsettled())
                ->withSalaryEligibility()->with(['treatmentCase', 'directExpenses','salarySettlementItem.settlement'])])
            ->get();

        $this->preloadIsraeliVisitSalary($visits);
        $receipt = app(ClinicReceiptCompensation::class);
        if (ClinicReceiptCompensation::enabled()) $receipt->prepare($visits);
        $details = $visits->map(function (Visit $visit) use ($receipt,$from,$until,$percentage,$categoryPercentages,$useCategoryPercentages,$approvedFullDiscountItems) {
            if (ClinicReceiptCompensation::applies($visit)) {
                return $receipt->residual($visit,$until,fn ($asOf)=>$this->calculateVisit($asOf,$percentage,$categoryPercentages,$categoryPercentages->isNotEmpty(),$approvedFullDiscountItems),$from);
            }
            if (ClinicReceiptCompensation::enabled()) $visit->setRelation('treatmentCaseItems',$visit->treatmentCaseItems
                ->filter(fn ($item)=>$item->salarySettlementItem?->settlement?->status !== 'confirmed'));
            return $this->calculateVisit($visit,$percentage,$categoryPercentages,$useCategoryPercentages,$approvedFullDiscountItems);
        })->filter(fn ($row)=>empty($row['receipt_based']) || $row['doctor_share']>0 || $row['counterpart_share']>0 || !empty($row['owner_review_reasons']) || !empty($row['historical_rounding_information']))->values()->all();

        if (in_array($patientGroup, [self::GROUP_ALL, PatientGroup::ISRAEL_PARTNER_SLUG], true)) {
            $labDetails = app(IsraeliLabSalaryItems::class)->eligible($doctor, $from, $until)
                ->map(function (LabMainWork $work) use ($doctor): array {
                    $unitRate = app(IsraeliLabSalaryItems::class)->unitRate($work, $doctor);
                    $name = $work->material === 'pmma' ? 'PMMA' : 'Zircon';
                    $amount = app(IsraeliLabSalaryItems::class)->amount($work, $doctor);
                    $item = [
                        'id' => $work->getKey(), 'source_type' => 'lab', 'name' => $name,
                        'quantity' => $work->payableQuantity(), 'unit_rate' => $unitRate,
                        'revenue' => $amount, 'direct_expense' => 0.0, 'expenses' => [],
                        'paid_amount' => $amount, 'outstanding_amount' => 0.0,
                        'salary_base' => $amount, 'applied_percentage' => null,
                        'doctor_share' => $amount,
                    ];

                    return [
                        'visit_id' => null, 'lab_case_id' => $work->lab_case_id,
                        'source_key' => 'lab-'.$work->getKey(),
                        'visit_date' => $work->labCase->case_date->format('d.m.Y'),
                        'patient' => $work->labCase->patient?->lab_name ?? '—',
                        'manipulations' => $name, 'patient_group_slug' => PatientGroup::ISRAEL_PARTNER_SLUG,
                        'patient_group_name' => 'Israeli', 'items' => [$item], 'currency' => Currency::DEFAULT,
                        'work_total' => $amount, 'total_value' => $amount, 'discount_total' => 0.0,
                        'final_payable' => $amount, 'paid_total' => $amount, 'outstanding_total' => 0.0,
                        'expense_total' => 0.0, 'base_total' => $amount, 'doctor_share' => $amount,
                        'owner_split' => false, 'owner_split_override' => null, 'source_type' => 'lab',
                    ];
                })->all();

            $details = [...$details, ...$labDetails,
                ...app(IsraeliManualLabSalaryCases::class)->details($doctor, $from, $until, $manualCaseAmounts, $selectedManualCaseIds)];
        }

        if ($patientGroup !== self::GROUP_ALL) {
            $details = collect($details)
                ->where('patient_group_slug', $patientGroup)
                ->values()
                ->all();
        }

        if ($selectedLabWorkIds !== null && $patientGroup === PatientGroup::ISRAEL_PARTNER_SLUG) {
            $selectedLabWorkIds = array_map('intval', $selectedLabWorkIds);
            $details = collect($details)->filter(fn (array $row): bool => $row['source_type'] !== 'lab'
                || in_array((int) $row['items'][0]['id'], $selectedLabWorkIds, true))->values()->all();
        }

        $incomingOwnerShares = OwnerSalaryShare::query()
            ->when($selectedOwnerShareIds !== null, fn (Builder $query) => $query->whereKey($selectedOwnerShareIds))
            ->when($israeliLabOnly, fn (Builder $query): Builder => $query->whereRaw('1 = 0'))
            ->where('recipient_doctor_id', $doctorId)
            ->where('status', 'pending')
            ->when($patientGroup !== self::GROUP_ALL, fn (Builder $query): Builder => $query
                ->where('patient_group_slug', $patientGroup))
            ->with(['visit.patient', 'sourceDoctor'])
            ->orderBy('created_at')
            ->orderBy('id')
            ->get()
            ->map(fn (OwnerSalaryShare $share): array => [
                'id' => $share->getKey(),
                'visit_id' => $share->visit_id,
                'visit_date' => $share->visit?->visit_date?->format('d.m.Y'),
                'patient' => $share->visit?->patient?->full_name ?? '—',
                'source_doctor' => $share->sourceDoctor?->full_name ?? '—',
                'patient_group_slug' => $share->patient_group_slug,
                'currency' => $share->currency,
                'amount' => round((float) $share->amount, 2),
            ])->values()->all();

        $aggregate = function ($rows): array {
            $sum = fn ($field)=>$rows->sum(fn ($row)=>CompensationAllocation::minor($row[$field]))/100.0;
            $work = $sum('work_total');
            $totalValue = $sum('total_value');
            $finalPayable = $sum('final_payable');
            $paid = $sum('paid_total');
            $outstanding = $sum('outstanding_total');
            $expense = $sum('expense_total');
            $base = $sum('base_total');
            $doctorShare = $sum('doctor_share');

            return ['visits_count' => $rows->count(), 'work_total' => $work, 'total_value' => $totalValue,
                'discount_total' => round($totalValue - $finalPayable, 2), 'final_payable' => $finalPayable,
                'paid_total' => $paid, 'outstanding_total' => $outstanding, 'expense_total' => $expense,
                'base_total' => $base, 'normal_doctor_share' => $doctorShare,
                'owner_split_received' => 0.0, 'doctor_share' => $doctorShare];
        };
        $totals = collect($details)->groupBy('currency')->map($aggregate)->all();
        $totalsByGroup = collect($details)->groupBy('patient_group_slug')->map(
            fn ($rows): array => $rows->groupBy('currency')->map($aggregate)->all()
        )->all();

        foreach (collect($incomingOwnerShares)->groupBy(fn (array $share): string => $share['patient_group_slug'].'|'.$share['currency']) as $key => $shares) {
            [$groupSlug, $currency] = explode('|', $key, 2);
            $amount = $shares->sum(fn ($share)=>CompensationAllocation::minor($share['amount']))/100.0;
            $empty = ['visits_count' => 0, 'work_total' => 0.0, 'total_value' => 0.0, 'discount_total' => 0.0,
                'final_payable' => 0.0, 'paid_total' => 0.0, 'outstanding_total' => 0.0, 'expense_total' => 0.0,
                'base_total' => 0.0, 'normal_doctor_share' => 0.0, 'owner_split_received' => 0.0, 'doctor_share' => 0.0];
            $totals[$currency] ??= $empty;
            $totals[$currency]['owner_split_received'] = CompensationAllocation::add($totals[$currency]['owner_split_received'],$amount);
            $totals[$currency]['doctor_share'] = CompensationAllocation::add($totals[$currency]['doctor_share'],$amount);
            $totalsByGroup[$groupSlug][$currency] ??= $empty;
            $totalsByGroup[$groupSlug][$currency]['owner_split_received'] = CompensationAllocation::add($totalsByGroup[$groupSlug][$currency]['owner_split_received'],$amount);
            $totalsByGroup[$groupSlug][$currency]['doctor_share'] = CompensationAllocation::add($totalsByGroup[$groupSlug][$currency]['doctor_share'],$amount);
        }

        $counterpart = $doctor->isOwnerSplitDoctor()
            ? Doctor::query()->whereKeyNot($doctorId)->whereNotNull('owner_split_key')->first()
            : null;
        $ownerSplitPreview = $counterpart
            ? collect($details)->where('owner_split', true)->groupBy('currency')->map(
                fn ($rows, string $currency): array => [
                    'source_doctor' => $doctor->full_name,
                    'counterpart_doctor' => $counterpart->full_name,
                    'counterpart_key' => $counterpart->owner_split_key,
                    'currency' => $currency,
                    'net_basis' => $rows->sum(fn ($r)=>CompensationAllocation::minor($r['base_total']))/100.0,
                    'source_share' => $rows->sum(fn ($r)=>CompensationAllocation::minor($r['doctor_share']))/100.0,
                    'counterpart_share' => $rows->sum(fn ($r)=>CompensationAllocation::minor($r['counterpart_share']))/100.0,
                    'visits' => $rows->map(fn (array $row): array => [
                        'visit_id' => $row['visit_id'],
                        'manipulations' => $row['manipulations'],
                        'net_basis' => $row['base_total'],
                        'counterpart_share' => $row['counterpart_share'],
                    ])->values()->all(),
                ],
            )->values()->all()
            : [];

        return ['doctor_id' => $doctor->getKey(), 'doctor_name' => $doctor->full_name, 'from' => $from,
            'until' => $until, 'cutoff_visit_id' => $cutoffVisitId, 'percentage' => $percentage,
            'patient_group' => $patientGroup, 'totals' => $totals,
            'totals_by_group' => $totalsByGroup, 'details' => $details,
            'owner_split_income' => $incomingOwnerShares, 'owner_split_preview' => $ownerSplitPreview];
    }

    /**
     * Compact current payable totals. Confirmed item snapshots are the cutoff, rather
     * than a calendar-day exclusion that would lose later same-day or unpaid work.
     * Numeric visit inputs are processed in bounded batches; no modal details are loaded.
     */
    public function payableSummaries(Collection $doctors, bool $clinicCycle = false): array
    {
        if ($doctors->isEmpty()) {
            return [];
        }
        $doctors = $doctors->keyBy('id');
        $totals = [];
        $add = function (int $doctorId, string $source, string $currency, float $amount) use (&$totals): void {
            $totals[$doctorId][$source][$currency] = (CompensationAllocation::minor($totals[$doctorId][$source][$currency] ?? 0)
                + CompensationAllocation::minor($amount))/100.0;
        };

        if (ClinicReceiptCompensation::enabled()) {
            $this->clinicOwnerReviews = [];
            Visit::withCancelled()->whereIn('doctor_id',$doctors->keys())->whereDate('visit_date','<=',today())
                ->where(fn ($q)=>ClinicReceiptCompensation::visitScope($q))
                ->with(['doctor','patient.patientGroup','payments','treatmentCaseItems'=>fn ($q)=>$q->withSalaryEligibility()->with(['treatmentCase','directExpenses'])])
                ->chunkById(100,function ($visits) use ($doctors,$add,$clinicCycle) {
            $receipt = app(ClinicReceiptCompensation::class);
            $receipt->prepare($visits);
            foreach ($visits as $visit) {
                $doctor = $doctors[$visit->doctor_id];
                $categories = collect($doctor->compensation_category_percentages ?? []);
                $row = $receipt->residual($visit,today()->toDateString(),fn ($asOf)=>$this->calculateVisit($asOf,(float)$doctor->compensation_percentage,$categories,$categories->isNotEmpty()));
                if ($row['owner_review_reasons']) $this->clinicOwnerReviews[$doctor->id][$visit->id] = $row['owner_review_reasons'];
                $add($doctor->id,'clinic',$row['currency'],$row['doctor_share']);
                if ($clinicCycle && $row['owner_split']) {
                    $other = $doctors->first(fn ($candidate)=>$candidate->id !== $doctor->id && $candidate->owner_split_key !== null);
                    if ($other) $add($other->id,'clinic',$row['currency'],$row['counterpart_share']);
                }
            }
                });
        }

        Visit::query()
            ->select(['id', 'doctor_id', 'currency', 'total_price', 'discount_type', 'discount_value', 'discount_amount', 'cancelled_at', 'owner_split_override'])
            ->selectSub(DB::table('payments')
                ->selectRaw('COALESCE(SUM(amount), 0)')->whereColumn('visit_id', 'visits.id')
                ->whereColumn('currency', 'visits.currency')->whereNull('deleted_at'), 'salary_paid')
            ->whereIn('doctor_id', $doctors->keys())
            ->when($clinicCycle, fn ($query) => $query->whereHas('doctor', fn ($query) => $query->where('is_active', true)))
            ->whereDate('visit_date', '<=', today())
            ->whereHas('patient.patientGroup', fn (Builder $query) => $query->where('slug', PatientGroup::CLINIC_SLUG))
            ->when(ClinicReceiptCompensation::enabled(),fn ($q)=>$q->where(fn ($legacy)=>$legacy
                ->where('visit_type','!=','treatment')->orWhere(fn ($full)=>$full->where('discount_type','percent')->where('discount_value',100)
                    ->whereDoesntHave('treatmentCaseItems.incrementalSalaryItems')))->whereNot(fn ($historical)=>ClinicReceiptCompensation::historicalScope($historical)))
            ->whereHas('treatmentCaseItems', fn (Builder $query) => $this->unsettledItems($query))
            ->with(['treatmentCaseItems' => fn ($query) => $query->salaryUnsettled()
                ->select(['id', 'visit_id', 'treatment_case_id', 'lab_main_work_id', 'quantity', 'unit_price'])
                ->withSalaryEligibility()
                ->selectSub(DB::table('direct_expenses')
                    ->join('visits as expense_visits', 'expense_visits.id', '=', 'visit_treatment_cases.visit_id')
                    ->selectRaw('COALESCE(SUM(direct_expenses.amount), 0)')
                    ->whereColumn('visit_treatment_case_id', 'visit_treatment_cases.id')
                    ->whereColumn('direct_expenses.currency', 'expense_visits.currency'), 'salary_expense')
                ->with('treatmentCase:id,category,triggers_owner_split')])
            ->chunkById(200, function ($visits) use ($doctors, $add, $clinicCycle): void {
                foreach ($visits as $visit) {
                    $doctor = $doctors->get($visit->doctor_id);
                    $visit->setRelation('doctor', $doctor);
                    $visit->setAttribute('salary_group', PatientGroup::CLINIC_SLUG);
                    $categories = collect($doctor->compensation_category_percentages ?? [])->map(fn ($value): float => (float) $value);
                    $row = $this->calculateVisit($visit, (float) $doctor->compensation_percentage, $categories, $categories->isNotEmpty(), compact: true);
                    $add($doctor->id, 'clinic', $row['currency'], $row['doctor_share']);
                    if ($clinicCycle && $row['owner_split']) {
                        $counterpart = $doctors->first(fn ($other) => $other->id !== $doctor->id && $other->owner_split_key !== null);
                        if ($counterpart) {
                            $add($counterpart->id, 'clinic', $row['currency'], $row['counterpart_share']);
                        }
                    }
                }
            });

        if (! $clinicCycle) {
            foreach ($doctors->filter(fn ($doctor) => filled($doctor->israeli_visit_salary_type)) as $doctor) {
                $this->eligibleVisitsQuery($doctor->id, '1900-01-01', today()->toDateString(), PatientGroup::ISRAEL_PARTNER_SLUG)
                    ->where('currency', 'GEL')->with(['patient.patientGroup', 'payments', 'treatmentCaseItems' => fn ($q) => $q->salaryUnsettled()->withSalaryEligibility()->with(['treatmentCase', 'directExpenses'])])
                    ->chunkById(200, function ($visits) use ($doctor, $add): void {
                        foreach ($visits as $visit) {
                            $visit->setRelation('doctor', $doctor);
                        }
                        $this->preloadIsraeliVisitSalary($visits);
                        foreach ($visits as $visit) {
                            $row = $this->calculateVisit($visit, 0, collect(), false);
                            $add($doctor->id, 'israeli', $row['currency'], $row['doctor_share']);
                        }
                    });
            }
        }
        $lab = app(IsraeliLabSalaryItems::class);
        if (! $clinicCycle) {
            $pending = SalarySettlement::query()->unpaidAllocations()->whereIn('doctor_id', $doctors->keys())
                ->selectRaw('doctor_id, SUM(salary_total - salary_advance_applied - COALESCE((SELECT SUM(total_gel) FROM salary_payouts WHERE salary_settlement_id = salary_settlements.id), 0)) AS remaining_gel')
                ->groupBy('doctor_id')->get();
            foreach ($pending as $salary) {
                $add($salary->doctor_id, 'israeli', 'GEL', (float) $salary->remaining_gel);
            }
        }
        foreach ($clinicCycle ? [] : $lab->eligibleForDoctors($doctors, until: today()->toDateString(), compact: true) as $work) {
            $doctor = $doctors->get($work->labCase->doctor_id);
            $add($doctor->id, 'israeli', Currency::DEFAULT, $lab->amount($work, $doctor));
        }
        // The Israeli modal is lab-only, and therefore does not include owner shares.
        $shares = OwnerSalaryShare::query()->whereIn('recipient_doctor_id', $clinicCycle ? $doctors->where('is_active', true)->keys() : $doctors->keys())
            ->where('status', 'pending')->where('patient_group_slug', PatientGroup::CLINIC_SLUG)
            ->selectRaw('recipient_doctor_id, currency, SUM(amount) as amount')
            ->groupBy('recipient_doctor_id', 'currency')->get();
        foreach ($shares as $share) {
            $add($share->recipient_doctor_id, 'clinic', $share->currency, (float) $share->amount);
        }

        return $totals;
    }

    /** Batch the same full-item and confirmed-share reads used by the per-visit rule. */
    private function preloadIsraeliVisitSalary(Collection $visits): void
    {
        $visits = $visits->filter(fn (Visit $visit): bool => $visit->currency === 'GEL'
            && filled($visit->doctor?->israeli_visit_salary_type)
            && $visit->patient?->patientGroup?->slug === PatientGroup::ISRAEL_PARTNER_SLUG);
        if ($visits->isEmpty()) {
            return;
        }

        $ids = $visits->modelKeys();
        $items = VisitTreatmentCase::query()->whereIn('visit_id', $ids)
            ->withSalaryEligibility()->with('treatmentCase')->get()->groupBy('visit_id');
        $paid = SalarySettlementItem::query()->whereIn('visit_id', $ids)
            ->whereHas('settlement', fn ($query) => $query->where('status', 'confirmed'))
            ->selectRaw('visit_id, SUM(doctor_share) AS paid_share')->groupBy('visit_id')->pluck('paid_share', 'visit_id');
        foreach ($visits as $visit) {
            $visit->setRelation('israeliSalaryItems', $items->get($visit->id, collect()));
            $visit->setAttribute('israeli_salary_already_paid', (float) ($paid[$visit->id] ?? 0));
        }
    }

    /** The shared per-visit rules used by both the modal and compact overview. */
    private function calculateVisit(Visit $visit, float $percentage, Collection $categoryPercentages, bool $useCategoryPercentages, array $approvedFullDiscountItems = [], bool $compact = false): array
    {
        $currency = $visit->currency ?: Currency::DEFAULT;
        $allWork = $visit->treatmentCaseItems->sum(fn ($item)=>CompensationAllocation::minor($item->manipulation_total))/100.0;
        $items = $visit->treatmentCaseItems
            ->filter(fn (VisitTreatmentCase $item): bool => $item->isSalaryEligible())
            ->map(function (VisitTreatmentCase $item) use ($currency, $compact): array {
                $revenue = round($item->manipulation_total, 2);
                $expense = $item->getAttribute('clinic_expense_basis_minor') !== null
                    ? $item->getAttribute('clinic_expense_basis_minor')/100.0
                    : ($compact ? CompensationAllocation::minor($item->salary_expense)
                        : $item->directExpenses->where('currency',$currency)->sum(fn ($expense)=>CompensationAllocation::minor($expense->amount)))/100.0;

                return ['id' => $item->getKey(), 'source_type' => 'visit', 'name' => $compact ? '' : $item->display_name, 'quantity' => (int) $item->quantity,
                    'category' => $item->treatmentCase?->category,
                    'revenue' => $revenue, 'direct_expense' => $expense,
                    'expenses' => $compact ? [] : $item->directExpenses->where('currency', $currency)->map(fn ($expense): array => [
                        'id' => $expense->getKey(), 'name' => $expense->name, 'amount' => (float) $expense->amount,
                    ])->values()->all()];
            })->values();
        $workMinor = $items->sum(fn ($item)=>CompensationAllocation::minor($item['revenue']));
        $work = $workMinor/100.0;
        $visitFullValue = round((float) ($visit->gross_amount ?? $allWork), 2);
        $visitFinalPayable = round((float) ($visit->net_amount ?? $allWork), 2);
        $visitPaid = round(min($visitFinalPayable, max(0, ($compact ? (float) $visit->salary_paid : $visit->paid_amount))), 2);
        $fullValue = $work;
        $grossMinor = CompensationAllocation::minor($visitFullValue);
        $finalMinor = min($workMinor,CompensationAllocation::scaled(CompensationAllocation::minor($visitFinalPayable),min($workMinor,$grossMinor),$grossMinor));
        $paidMinor = min($finalMinor,CompensationAllocation::scaled(CompensationAllocation::minor($visitPaid),min($workMinor,$grossMinor),$grossMinor));
        $finalPayable = $finalMinor/100.0;
        $paid = $paidMinor/100.0;
        $outstanding = $visit->israeli_without_payment ? 0.0 : max($finalMinor-$paidMinor,0)/100.0;
        $expenseMinor = $items->sum(fn ($item)=>CompensationAllocation::minor($item['direct_expense']));
        $expense = $expenseMinor/100.0;
        $groupSlug = $compact ? $visit->salary_group : ($visit->patient?->patientGroup?->slug ?? PatientGroup::CLINIC_SLUG);
        $isPartner = $groupSlug === PatientGroup::ISRAEL_PARTNER_SLUG;
        $ownerSplit = $visit->usesOwnerSplit();
        $isFullDiscount = $visit->discount_type === 'percent' && (float) $visit->discount_value === 100.0;
        $requiresSalaryApproval = $isFullDiscount && ! $isPartner && ! $ownerSplit;
        $salaryFromOriginalValue = $requiresSalaryApproval
            && $visitFinalPayable === 0.0 && $visitPaid === 0.0 && $work > 0;
        $baseMinor = max(($ownerSplit ? $paidMinor : ($isPartner ? ($visit->israeli_without_payment ? $finalMinor : $workMinor) : $paidMinor))-$expenseMinor,0);
        $base = $baseMinor/100.0;
        if ($salaryFromOriginalValue) {
            $base = round(max($work - $expense, 0), 2);
            $baseMinor = max($workMinor-$expenseMinor,0);
        }
        // New snapshots reconcile to the authoritative totals; historical snapshots are never rewritten.
        $weights = $items->mapWithKeys(fn ($item)=>[$item['id']=>CompensationAllocation::minor($item['revenue'])])->all();
        $paidParts = CompensationAllocation::proportional($paidMinor,$weights);
        $baseParts = CompensationAllocation::proportional($baseMinor,$weights);
        $items = $items->map(function (array $item, int $index) use (
            $work,
            $paid,
            $base,
            $ownerSplit,
            $percentage,
            $categoryPercentages,
            $useCategoryPercentages,
            $isFullDiscount,
            $requiresSalaryApproval,
            $approvedFullDiscountItems,
            $paidParts,
            $baseParts,
        ): array {
            $itemPaid = ($paidParts[$item['id']] ?? 0)/100.0;
            $itemBase = ($baseParts[$item['id']] ?? 0)/100.0;
            $itemPercentage = $ownerSplit
                ? 50.0
                : ($useCategoryPercentages
                ? (float) $categoryPercentages->get($item['category'], $percentage)
                : $percentage);

            $salaryApproved = $requiresSalaryApproval ? isset($approvedFullDiscountItems[$item['id']]) : null;

            return [...$item,
                'paid_amount' => $itemPaid,
                'outstanding_amount' => round(max($item['revenue'] - $itemPaid, 0), 2),
                'salary_base' => $itemBase,
                'applied_percentage' => $itemPercentage,
                'is_full_discount' => $isFullDiscount,
                'requires_salary_approval' => $requiresSalaryApproval,
                'salary_approved' => $salaryApproved,
                'doctor_share' => 0.0];
        });
        $baseMinor = CompensationAllocation::minor($base);
        $workMinor = CompensationAllocation::minor($work);
        $exact = [];
        foreach ($items as $item) {
            $exact[$item['id']] = $workMinor > 0
                ? BigRational::of($baseMinor)->multipliedBy(CompensationAllocation::minor($item['revenue']))
                    ->dividedBy($workMinor)->multipliedBy((string) $item['applied_percentage'])->dividedBy(100)
                : BigRational::of(0);
        }
        $ownerTarget = $ownerSplit ? CompensationAllocation::ownerTarget($baseMinor, $visit->doctor->owner_split_key) : null;
        $potential = CompensationAllocation::allocate($exact, $ownerTarget);
        $approved = $exact;
        foreach ($items as $item) {
            if ($item['salary_approved'] === false) {
                unset($approved[$item['id']]);
            }
        }
        $actual = count($approved) === count($exact) ? $potential : CompensationAllocation::allocate($approved);
        $shareMinor = array_sum($actual);
        $items = $items->map(fn ($item) => array_replace($item, [
            ...($visit->israeli_without_payment ? ['outstanding_amount' => 0.0] : []),
            'potential_doctor_share' => $potential[$item['id']] / 100.0,
            'doctor_share' => ($actual[$item['id']] ?? 0) / 100.0,
            // Fractional earnings consumed by this target must not reappear as unsettled work.
            'compensation_allocated' => isset($approved[$item['id']]) && $exact[$item['id']]->isPositive()
                && ($shareMinor > 0 || ($ownerSplit && $baseMinor > 0)),
        ]));
        $share = $shareMinor / 100.0;

        if ($isPartner && $visit->doctor?->israeli_visit_salary_type && $currency === 'GEL') {
            // Allocate the visit-level rule to its unsettled eligible items so each
            // work item retains an immutable salary snapshot and cannot be paid twice.
            $allItems = $visit->relationLoaded('israeliSalaryItems') ? $visit->getRelation('israeliSalaryItems')
                : $visit->treatmentCaseItems()->withSalaryEligibility()->with('treatmentCase')->get();
            $eligibleItems = $allItems->filter(fn ($item) => $item->isSalaryEligible());
            $allValue = $allItems->sum(fn ($item)=>CompensationAllocation::minor($item->manipulation_total));
            $eligibleValue = $eligibleItems->sum(fn ($item)=>CompensationAllocation::minor($item->manipulation_total));
            $rate = (float) $visit->doctor->israeli_visit_salary_rate;
            $fixed = $visit->doctor->israeli_visit_salary_type === 'fixed';
            $visitBasis = CompensationAllocation::minor($visit->israeli_without_payment ? $visit->net_amount : $visit->total_price);
            $visitBasis = max(0,$allValue > 0 ? CompensationAllocation::scaled($visitBasis,$eligibleValue,$allValue) : $visitBasis);
            $visitSalary = $fixed ? CompensationAllocation::minor($rate) : BigRational::of($visitBasis)->multipliedBy((string)$rate)
                ->dividedBy(100)->toScale(0,\Brick\Math\RoundingMode::HalfUp)->toInt();
            $alreadyPaid = (float) ($visit->israeli_salary_already_paid ?? SalarySettlementItem::query()->where('visit_id', $visit->id)
                ->whereHas('settlement', fn ($q) => $q->where('status', 'confirmed'))->sum('doctor_share'));
            $alreadyPaid = CompensationAllocation::minor($alreadyPaid);
            $visitSalary = $fixed && $alreadyPaid > 0 ? $alreadyPaid : $visitSalary;
            $remaining = max(0,$visitSalary-$alreadyPaid);
            $base = ($eligibleValue > 0 ? CompensationAllocation::scaled($visitBasis,$workMinor,$eligibleValue) : $visitBasis)/100.0;
            $israeliWeights = $items->mapWithKeys(fn ($item)=>[$item['id']=>$workMinor > 0 ? CompensationAllocation::minor($item['revenue']) : 1])->all();
            $salaryParts = CompensationAllocation::proportional($remaining,$israeliWeights);
            $visitBaseParts = CompensationAllocation::proportional(CompensationAllocation::minor($base),$israeliWeights);
            $items = $items->map(function ($item) use ($fixed,$rate,$salaryParts,$visitBaseParts) {
                $amount = $salaryParts[$item['id']]/100.0;
                $itemBase = $visitBaseParts[$item['id']]/100.0;

                return array_replace($item, ['doctor_share' => $amount, 'potential_doctor_share' => $amount, 'compensation_allocated' => false,
                    'salary_base' => $itemBase, 'applied_percentage' => $fixed ? null : $rate]);
            });
            $share = round((float) $items->sum('doctor_share'), 2);
            $ownerSplit = false;
        }

        if ($compact) {
            return ['doctor_share' => $share, 'counterpart_share' => $ownerSplit ? ($baseMinor - CompensationAllocation::minor($share)) / 100.0 : 0.0, 'currency' => $currency, 'patient_group_slug' => $groupSlug, 'owner_split' => $ownerSplit];
        }

        return ['visit_id' => $visit->getKey(), 'source_key' => 'visit-'.$visit->getKey(),
            'source_type' => 'visit', 'visit_date' => $visit->visit_date->format('d.m.Y'),
            'patient' => $visit->patient?->full_name ?? '—', 'manipulations' => $items->pluck('name')->implode(', '),
            'patient_group_slug' => $groupSlug,
            'salary_from_original_value' => $salaryFromOriginalValue,
            'discount_reason' => $salaryFromOriginalValue
                ? (Visit::DISCOUNT_REASONS[$visit->discount_reason] ?? null) : null,
            'patient_group_name' => $visit->patient?->patientGroup?->name ?? 'Clinic',
            'items' => $items->all(), 'currency' => $currency, 'work_total' => $work, 'total_value' => $fullValue,
            'discount_total' => round($fullValue - $finalPayable, 2), 'final_payable' => $finalPayable,
            'paid_total' => $paid, 'outstanding_total' => $outstanding,
            'expense_total' => $expense, 'base_total' => $base,
            'doctor_share' => $share, 'counterpart_share' => $ownerSplit ? ($baseMinor - CompensationAllocation::minor($share)) / 100.0 : 0.0, 'owner_split' => $ownerSplit,
            'owner_split_override' => $visit->owner_split_override];
    }

    private function orderedVisits(Builder $query): Builder
    {
        $query->orderByDesc('visit_date');

        if ($this->hasVisitTime()) {
            $query->orderByRaw('visit_time DESC NULLS LAST');
        }

        return $query->orderByDesc('id');
    }

    private function unsettledItems(Builder $query): Builder
    {
        return $query->salaryUnsettled()->salaryEligible();
    }

    private function cutoffVisitLabelFromModel(Visit $visit): string
    {
        $parts = [$visit->patient?->full_name ?? '—'];

        if ($this->hasVisitTime() && filled($visit->getAttribute('visit_time'))) {
            $parts[] = substr((string) $visit->getAttribute('visit_time'), 0, 5);
        }

        $parts[] = 'Visit #'.$visit->getKey();

        return implode(' — ', $parts);
    }

    private function applyCutoff(Builder $query, Visit $cutoffVisit): void
    {
        $cutoffDate = $cutoffVisit->visit_date->toDateString();

        $query->where(function (Builder $query) use ($cutoffVisit, $cutoffDate): void {
            $query->whereDate('visit_date', '<', $cutoffDate)
                ->orWhere(function (Builder $query) use ($cutoffVisit, $cutoffDate): void {
                    $query->whereDate('visit_date', $cutoffDate);

                    if (! $this->hasVisitTime()) {
                        $query->where('id', '<=', $cutoffVisit->getKey());

                        return;
                    }

                    $cutoffTime = $cutoffVisit->getAttribute('visit_time');
                    $query->where(function (Builder $query) use ($cutoffVisit, $cutoffTime): void {
                        if (filled($cutoffTime)) {
                            $query->where('visit_time', '<', $cutoffTime)
                                ->orWhere(fn (Builder $query): Builder => $query
                                    ->where('visit_time', $cutoffTime)
                                    ->where('id', '<=', $cutoffVisit->getKey()));

                            return;
                        }

                        $query->whereNotNull('visit_time')
                            ->orWhere(fn (Builder $query): Builder => $query
                                ->whereNull('visit_time')
                                ->where('id', '<=', $cutoffVisit->getKey()));
                    });
                });
        });
    }

    private function hasVisitTime(): bool
    {
        return once(fn (): bool => Schema::hasColumn('visits', 'visit_time'));
    }

    /** @return array<string, mixed> */
    public function summary(Doctor $doctor): array
    {
        $report = $this->calculate($doctor->getKey(), '1900-01-01', today()->toDateString());
        $last = $doctor->salarySettlements()
            ->with(['items.visit.patient'])
            ->latest('settled_at')
            ->latest('id')
            ->first();
        $lastItem = $last?->last_included_item;

        return ['totals' => $report['totals'], 'last_settled_at' => $last?->settled_at,
            'last_salary' => $last ? Currency::format((float) $last->salary_total, $last->currency) : '—',
            'last_patient' => $lastItem?->visit?->patient?->full_name ?? '—',
            'last_visit_id' => $lastItem?->visit_id];
    }
}
