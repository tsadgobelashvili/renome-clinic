@php
    $entry = $getRecord();
    $clinicalSummary = $entry->summary;
    if ($entry->source === 'visit') {
        $clinicalSummary = collect(app(\App\Services\ClinicalHistoryReader::class)->therapyProcedures($entry->source_id))
            ->map(fn ($p) => $p['label'].' — '.implode(', ', $p['details']['teeth']).(!empty($p['inferred']) ? ' ('.__('clinical.inferred').')' : ''))->join("\n");
    }
    if ($entry->source === 'clinical' && $entry->clinicalRecord) {
        $clinicalSummary = $entry->clinicalRecord->procedures
            ->filter(fn ($p) => ($p->details['treatment_date'] ?? $entry->clinicalRecord->treatment_date->toDateString()) === $entry->treatment_date->toDateString())
            ->map(fn ($p) => $entry->treatment_date->format('d.m.Y').' · '.__('clinical.procedures.'.$p->type).' · '.implode(', ', $p->details['teeth'] ?? []).' · '.($p->labLinks->isNotEmpty() ? $p->labLinks->sum('quantity') : ($p->details['quantity'] ?? '')).' '.\App\Support\ClinicalJawQuantities::description($p->details,app()->getLocale()).(in_array($p->type,['denture','implant_denture'],true) ? ' '.__('clinical.jaws.'.($p->details['jaw'] ?? '')) : ''))->join("\n");
    }
@endphp
<div style="max-width:32rem;padding:.25rem 0">
    <div style="white-space:normal">{{ \Illuminate\Support\Str::limit($clinicalSummary, 110) }}</div>
    <div style="font-size:.8rem;padding:.35rem 0;color:#64748b">
        @if($entry->source === 'clinical' && $entry->clinicalRecord)
            @foreach($entry->clinicalRecord->procedures->filter(fn ($p) => ($p->details['treatment_date'] ?? $entry->clinicalRecord->treatment_date->toDateString()) === $entry->treatment_date->toDateString()) as $procedure)
                @foreach(['manufacturer_name','graft_name'] as $productField)
                    @if(filled($procedure->details[$productField] ?? null))<div>{{ $procedure->details[$productField] }}</div>@endif
                @endforeach
            @endforeach
        @endif
    </div>
</div>
