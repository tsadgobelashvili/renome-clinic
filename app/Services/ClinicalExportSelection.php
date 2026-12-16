<?php
namespace App\Services;
use App\Models\Patient;
final class ClinicalExportSelection
{
 public function entries(Patient $patient,?array $keys=null){
  \Illuminate\Support\Facades\Gate::authorize('exportClinicalHistory',$patient);
  if($keys!==null)validator(['record_keys'=>$keys],['record_keys'=>'required|array|min:1','record_keys.*'=>'required|string|max:100|distinct'])->validate();
  $q=app(ClinicalHistoryReader::class)->query($patient->id);
  if($keys!==null)$q->whereIn('entry_key',$keys);
  $entries=$q->orderByDesc('treatment_date')->orderByDesc('entry_key')->get();
  if($keys!==null && $entries->count()!==count($keys))throw \Illuminate\Validation\ValidationException::withMessages(['record_keys'=>'არჩეული ჩანაწერი მიუწვდომელია ან სხვა პაციენტს ეკუთვნის.']);
  return $entries;
 }
 public function rows(Patient $patient): array {
  $entries=$this->entries($patient);
  $details=app(ClinicalHistoryReader::class)->detailsForEntries($patient,$entries->pluck('entry_key')->all());
  return $entries->map(function($entry)use($details){$visit=app(ClinicalHistoryPresentation::class)->visit($details[$entry->entry_key],'ka');return ['key'=>$entry->entry_key,'date'=>$visit['date'],'doctor'=>$visit['doctor'],'direction'=>__('clinical.directions.'.$entry->direction),'treatment'=>collect($visit['procedures'])->map(fn($p)=>$p['procedure'].' · '.$p['quantity'].' · '.$p['location'])->join('; ')];})->all();
 }
}
