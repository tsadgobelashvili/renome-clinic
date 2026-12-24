<!DOCTYPE html>
<html lang="{{ $language }}"><head><meta charset="UTF-8"><title>{{ $labels['title'] }}</title>
<style>
    @page{margin:32px 34px 90px}body{font-family:"{{ $fontFamily }}",sans-serif;color:#24313d;font-size:10px;line-height:1.4}
    .brand{width:100%;border-bottom:2px solid #159b8d;margin-bottom:10px}.brand td{vertical-align:middle;padding:0 0 8px}.brand-name{font-size:18px;color:#128578;font-weight:bold}.title{font-size:14px}
    .meta{font-size:10px;margin-bottom:12px}.meta span{margin-right:18px}.visit{width:100%;border-collapse:collapse;table-layout:auto;margin-top:10px;margin-bottom:5px}
    thead{display:table-header-group;page-break-inside:avoid}thead tr{page-break-after:avoid}.visit tr{page-break-inside:avoid}.visit th,.visit td{border:1px solid #d8e2e6;padding:5px 6px;vertical-align:top;word-wrap:break-word}
    .visit th{background:#f1f7f7;font-weight:normal;text-align:left}.visit .visit-meta{background:#eaf6f4;font-weight:bold;padding:6px}.note{white-space:pre-wrap;font-size:9px;margin:4px 0 6px}
    .signature{page-break-inside:avoid;margin-top:22px;padding-top:12px;font-size:10px}.original{color:#64748b}.empty{padding:14px 0;color:#64748b}
</style></head><body>
<table class="brand"><tr><td style="width:38px">@if($logo)<img src="{{ $logo }}" style="height:40px;width:30px">@endif</td><td><div class="brand-name">{{ $labels['clinic_identity'] }}</div><div><strong>{{ $labels['address'] }}:</strong> {{ $clinic['address'] }}</div><div><strong>{{ $labels['telephone'] }}:</strong> {{ $clinic['telephone'] }}</div><div class="title">{{ $labels['title'] }}</div></td></tr></table>
<div class="meta"><strong>{{ $labels['patient'] }}:</strong> {{ $patient['name'] }}<br><strong>{{ $labels['birth_date'] }}:</strong> {{ $patient['birth_date'] ?: '—' }}<br><strong>{{ $labels['history_number'] }}:</strong> {{ $patient['number'] }}
@if($period === 'range')<br>{{ $labels['period'] }}: {{ \Carbon\Carbon::parse($from)->format('d.m.Y') }} - {{ \Carbon\Carbon::parse($until)->format('d.m.Y') }}@endif</div>
@forelse($visits as $visit)
<table class="visit"><colgroup><col style="width:16%"><col style="width:49%"><col style="width:23%"><col style="width:12%"></colgroup><thead><tr><td colspan="4" class="visit-meta"><strong>{{ $labels['pdf_doctor'] }}:</strong> {{ $visit['doctor'] ?? '—' }}<br><strong>{{ $labels['pdf_date'] }}:</strong> {{ $visit['date'] }}</td></tr><tr><th>{{ __('clinical.date', [], $language) }}</th><th style="width:49%">{{ $labels['procedure'] }}</th><th style="width:23%">{{ $labels['teeth_location'] }}</th><th style="width:12%">{{ $labels['quantity'] }}</th></tr></thead><tbody>
@foreach($visit['procedures'] as $row)
    @php($chunks = mb_str_split(implode("\n", $row['display_details']), 600) ?: [''])
    @foreach($chunks as $chunk)<tr @if($loop->last && $loop->parent->last && (filled($visit['notes']) || filled($visit['recommendations']))) style="page-break-after:avoid" @endif><td>{{ $loop->first ? $row['date'] : '' }}</td><td>{{ $loop->first ? $row['procedure'] : '' }}@if(filled($chunk))<div style="font-size:9px;color:#64748b;white-space:pre-wrap">{{ $chunk }}</div>@endif</td><td>{{ $loop->first ? $row['location'] : '' }}</td><td>{{ $loop->first ? $row['quantity'] : '' }}@if($loop->first && filled($row['jaw_quantities']))<div style="font-size:9px;color:#64748b">{{ $row['jaw_quantities'] }}</div>@endif</td></tr>@endforeach
@endforeach
@foreach(['notes','recommendations'] as $field)
    @if(filled($visit[$field]))
        @foreach(mb_str_split($visit[$field], 600) as $chunk)
            <tr><td colspan="4" class="note">@if($loop->first)<strong>{{ $labels[$field] }}@if($language === 'en' && empty($visit['translation_confirmed'])) <span class="original">({{ $labels['original_text'] }})</span>@endif:</strong> @endif{{ $chunk }}</td></tr>
        @endforeach
    @endif
@endforeach
</tbody></table>
@empty<div class="empty">{{ $labels['empty_history'] }}</div>@endforelse
@if(collect($visits)->flatMap(fn ($visit) => $visit['procedures'])->contains(fn ($row) => !empty($row['provenance'])))
<p class="note original" data-clinical-source-note>{{ __('clinical.derived_visit_provenance', [], $language) }}</p>
@endif

</body></html>
