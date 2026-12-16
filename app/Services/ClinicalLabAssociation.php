<?php
namespace App\Services;

use App\Models\ClinicalRecord;
use App\Models\LabMainWork;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

final class ClinicalLabAssociation
{
    /** Caller holds the source-job lock in the clinical writer transaction. */
    public function confirm(LabMainWork $job, int $patientId, bool $confirmed): void
    {
        Gate::authorize('create', ClinicalRecord::class);
        $association = DB::table('clinical_lab_associations')->where('lab_main_work_id', $job->id)->first();
        $priorPatients = DB::table('clinical_lab_links as l')->join('clinical_procedures as p','p.id','=','l.clinical_procedure_id')
            ->join('clinical_records as r','r.id','=','p.clinical_record_id')->where('l.lab_main_work_id',$job->id)->distinct()->pluck('r.patient_id');
        if (($association && (int)$association->patient_id !== $patientId) || $priorPatients->contains(fn ($id) => (int)$id !== $patientId)
            || (!$association && (int)$job->labCase->patient_id !== $patientId && !$confirmed)) {
            throw ValidationException::withMessages(['procedures'=>__('clinical.association_required')]);
        }
        if (!$association) {
            DB::table('clinical_lab_associations')->insert(['lab_main_work_id'=>$job->id,'patient_id'=>$patientId,'confirmed_by'=>auth()->id(),'confirmed_at'=>now()]);
            DB::table('clinical_lab_association_audits')->insert(['lab_main_work_id'=>$job->id,'patient_id'=>$patientId,'user_id'=>auth()->id(),'created_at'=>now()]);
        }
    }

    /** Called inside an audited correction while the source job is locked. */
    public function releaseUnused(int $jobId, int $patientId, int $recordId): void
    {
        Gate::authorize('update', ClinicalRecord::findOrFail($recordId));
        if (DB::table('clinical_lab_links')->where('lab_main_work_id', $jobId)->exists()) return;
        $association = DB::table('clinical_lab_associations')->where('lab_main_work_id', $jobId)->where('patient_id', $patientId);
        if (! $association->exists()) return;
        DB::table('clinical_lab_association_audits')->insert(['lab_main_work_id'=>$jobId, 'patient_id'=>$patientId,
            'previous_patient_id'=>$patientId, 'user_id'=>auth()->id(), 'reason'=>__('clinical.association_released').' #'.$recordId, 'created_at'=>now()]);
        $association->delete();
    }

    public function recordAudits(ClinicalRecord $record): array
    {
        Gate::authorize('audit', $record);
        $ids = $record->audits->flatMap(fn ($audit) => collect([$audit->before, $audit->after])
            ->flatMap(fn ($snapshot) => collect($snapshot['procedures'] ?? [])->flatMap(fn ($p) => collect($p['lab_links'] ?? [])->pluck('lab_main_work_id'))))
            ->merge($record->procedures->flatMap(fn ($p) => $p->labLinks->pluck('lab_main_work_id')))->unique()->values();
        return DB::table('clinical_lab_association_audits as a')->leftJoin('users as u','u.id','=','a.user_id')
            ->whereIn('a.lab_main_work_id', $ids)->orderBy('a.created_at')->orderBy('a.id')->get(['a.*','u.name as actor'])
            ->map(fn ($a) => ['action'=>'association_correction','actor'=>$a->actor,
                'date'=>\Illuminate\Support\Carbon::parse($a->created_at)->format('d.m.Y H:i'),
                'before'=>$a->previous_patient_id ? ['lab_main_work_id'=>$a->lab_main_work_id,'patient_id'=>$a->previous_patient_id] : null,
                'after'=>['lab_main_work_id'=>$a->lab_main_work_id,'patient_id'=>$a->patient_id,'reason'=>$a->reason]])->all();
    }

    public function correct(int $jobId, int $patientId, string $reason): void
    {
        abort_unless(auth()->user()?->isOwner() && auth()->user()?->is_active,403);
        validator(['patient_id'=>$patientId,'reason'=>$reason],['patient_id'=>'required|exists:patients,id','reason'=>'required|string|min:5|max:2000'])->validate();
        DB::transaction(function () use ($jobId,$patientId,$reason) {
            LabMainWork::whereKey($jobId)->lockForUpdate()->firstOrFail();
            // Correct existing clinical records first; a reassignment must never contradict saved history.
            $conflict = DB::table('clinical_lab_links as l')->join('clinical_procedures as p','p.id','=','l.clinical_procedure_id')->join('clinical_records as r','r.id','=','p.clinical_record_id')
                ->where('l.lab_main_work_id',$jobId)->where('r.patient_id','!=',$patientId)->exists();
            if ($conflict) throw ValidationException::withMessages(['procedures'=>__('clinical.association_required')]);
            $old = DB::table('clinical_lab_associations')->where('lab_main_work_id',$jobId)->first();
            $previousPatient = $old?->patient_id ?? DB::table('clinical_lab_association_audits')->where('lab_main_work_id', $jobId)->orderByDesc('id')->value('patient_id');
            DB::table('clinical_lab_associations')->updateOrInsert(['lab_main_work_id'=>$jobId],['patient_id'=>$patientId,'confirmed_by'=>auth()->id(),'confirmed_at'=>now()]);
            DB::table('clinical_lab_association_audits')->insert(['lab_main_work_id'=>$jobId,'patient_id'=>$patientId,'previous_patient_id'=>$previousPatient,'user_id'=>auth()->id(),'reason'=>$reason,'created_at'=>now()]);
        });
    }
}
