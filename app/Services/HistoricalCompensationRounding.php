<?php
namespace App\Services;
use App\Models\Visit;
use Brick\Math\BigRational;
use Brick\Math\RoundingMode;
use Illuminate\Support\Collection;

/** A reproducible historical algorithm, not a monetary tolerance or write-off. */
class HistoricalCompensationRounding {
    public function prove(Visit $visit,array $row,array $health,Collection $history,array $reviews): ?array {
        if (!$history->count() || $history->contains(fn($i)=>(bool)$i->incremental_procedure_id)
            || array_diff($reviews,['entitlement_below_confirmed_allocations','counterpart_entitlement_below_allocations'])
            || !$reviews || $row['strict_doctor_residual']!=0 || $row['strict_counterpart_residual']!=0) return null;
        foreach(['base_total','paid_total','expense_total','work_total'] as $field)
            if(CompensationAllocation::minor($row[$field])!==CompensationAllocation::minor($health[$field]))return null;
        $items=collect($health['items'])->keyBy('id');
        if($items->count()!==$history->count())return null;
        $base=$history->sum(fn($i)=>CompensationAllocation::minor($i->base_snapshot));
        $work=$history->sum(fn($i)=>CompensationAllocation::minor($i->total_value_snapshot));
        if($base!==CompensationAllocation::minor($health['base_total']) || $work<=0)return null;
        $ordered=$history->sortBy('id')->values();$remaining=$base;
        foreach($ordered as $index=>$old){
            $current=$items->get($old->source_procedure_id);
            if(!$current)return null;
            foreach(['revenue'=>'total_value_snapshot','paid_amount'=>'paid_amount_snapshot','direct_expense'=>'expense_snapshot'] as $now=>$then)
                if($old->$then===null || CompensationAllocation::minor($current[$now])!==CompensationAllocation::minor($old->$then))return null;
            if((int)$current['quantity']!==(int)$old->quantity_snapshot
                || (float)$current['applied_percentage']!==(float)$old->salary_percentage_snapshot)return null;
            $part=$index===$ordered->count()-1 ? $remaining :
                CompensationAllocation::scaled($base,CompensationAllocation::minor($old->total_value_snapshot),$work);
            $remaining-=$part;
            if($part!==CompensationAllocation::minor($old->base_snapshot))return null;
            $expected=BigRational::of($part)->multipliedBy((string)$old->salary_percentage_snapshot)
                ->dividedBy(100)->toScale(0,RoundingMode::HalfUp)->toInt();
            if($expected!==CompensationAllocation::minor($old->doctor_share)
                || $expected!==CompensationAllocation::minor($old->doctor_share_snapshot))return null;
        }
        foreach($history->groupBy('salary_settlement_id') as $group){
            $s=$group->first()->settlement;
            if($s->status!=='confirmed' || $s->doctor_id!=$visit->doctor_id || $s->currency!==$visit->currency
                || $s->normal_salary_total===null
                || CompensationAllocation::minor($s->normal_salary_total)!==$s->items->sum(fn($i)=>CompensationAllocation::minor($i->doctor_share))
                || CompensationAllocation::minor($s->salary_total)!==CompensationAllocation::minor($s->normal_salary_total)+CompensationAllocation::minor($s->owner_split_received_total))return null;
        }
        $doctor=$history->sum(fn($i)=>CompensationAllocation::minor($i->doctor_share))-CompensationAllocation::minor($health['doctor_share']);
        $counterpart=CompensationAllocation::minor($row['previous_counterpart_compensation'])-CompensationAllocation::minor($health['counterpart_share']);
        if($doctor<0 || $counterpart<0 || $doctor+$counterpart<=0)return null;
        return ['classification'=>'proven_historical_independent_rounding','doctor_difference_minor'=>$doctor,
            'counterpart_difference_minor'=>$counterpart,'source_item_ids'=>$history->pluck('id')->values()->all()];
    }
}
