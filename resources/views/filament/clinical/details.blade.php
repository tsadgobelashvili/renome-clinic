<div class="clinical-details" x-data="{ fullHistoryOpen: false }" style="font-size:13px;line-height:1.45;min-width:0">
    <style>.clinical-details-modal .fi-modal-footer-actions{width:100%;justify-content:flex-start;display:flex;gap:8px}.clinical-details-modal .fi-modal-footer-actions>:last-child{margin-inline-start:auto}</style>
    <style>.clinical-details table{width:100%;border-collapse:collapse;font-size:12px;text-align:left}.clinical-details th,.clinical-details td{padding:6px 9px;border-bottom:1px solid #e2e8f0;vertical-align:top}.clinical-details th{background:#f1f5f9;font-weight:500}.dark .clinical-details th{background:#18252e}</style>
    <div style="display:flex;gap:8px 22px;flex-wrap:wrap;margin-bottom:10px">
        <strong>{{ $clinical['patient'] }}</strong><span>{{ __('clinical.doctor') }}: {{ $clinical['doctor'] ?? '—' }}</span>
        @if(isset($fullHistory))
            <button type="button" x-show="!fullHistoryOpen" @click="fullHistoryOpen = true" style="margin-inline-start:auto;color:#168692;font-weight:600">{{ __('clinical.view_full_history') }}</button>
            <button type="button" x-cloak x-show="fullHistoryOpen" @click="fullHistoryOpen = false" style="margin-inline-start:auto;color:#168692;font-weight:600">{{ __('clinical.back_to_record') }}</button>
        @endif
    </div>
    <div x-show="!fullHistoryOpen">
    @if(!empty($clinical['needs_confirmation']))<p role="status" style="margin-bottom:8px;color:#92400e">{{ __('clinical.confirm_inferred') }}</p>@endif
    <div style="overflow:auto;border:1px solid #e2e8f0;border-radius:6px"><table data-clinical-details-table>
        <thead><tr><th>{{ __('clinical.date') }}</th><th>{{ __('clinical.procedure') }}</th><th>{{ __('clinical.teeth_location') }}</th><th>{{ __('clinical.quantity') }}</th></tr></thead>
        <tbody>@foreach($clinical['procedures'] as $row)<tr><td>{{ $row['date'] }}</td><td>{{ $row['procedure'] }}@foreach($row['display_details'] as $detail)<div style="font-size:11px;color:#64748b;white-space:pre-wrap">{{ $detail }}</div>@endforeach</td><td>{{ $row['location'] }}</td><td>{{ $row['quantity'] }}@if(filled($row['jaw_quantities']))<div style="font-size:11px;color:#64748b">{{ $row['jaw_quantities'] }}</div>@endif</td></tr>@endforeach</tbody>
    </table></div>
    @foreach(['notes','recommendations'] as $field)
        @if(filled($clinical[$field] ?? null))<p style="font-size:12px;margin-top:7px;white-space:pre-wrap"><span style="color:#64748b">{{ __('clinical.'.$field) }}:</span> {{ $clinical[$field] }}</p>@endif
    @endforeach
    </div>
    @if(isset($fullHistory))
        <div x-cloak x-show="fullHistoryOpen" data-clinical-full-history>
            <div style="display:flex;gap:14px;margin-bottom:8px">
                @can('exportClinicalHistory', $historyPatient)
                    @foreach(['ka'=>'ქართული', 'en'=>'English'] as $language=>$label)
                        <a href="{{ route('patients.clinical-history.pdf', ['patient'=>$historyPatient, 'language'=>$language, 'period'=>'all']) }}" target="_blank" rel="noopener" style="color:#168692">PDF — {{ $label }}</a>
                    @endforeach
                @endcan
            </div>
            <div style="overflow:auto;border:1px solid #e2e8f0;border-radius:6px"><table>
                <thead><tr>@foreach(['date','doctor','direction','procedure','teeth_location','quantity'] as $heading)<th>{{ __('clinical.'.$heading) }}</th>@endforeach</tr></thead>
                <tbody>@foreach($fullHistory as $visit)@foreach($visit['procedures'] as $row)
                    <tr><td>{{ $row['date'] }}</td><td>{{ $visit['doctor'] }}</td><td>{{ $row['direction'] }}</td><td>{{ $row['procedure'] }}
                        @foreach($row['display_details'] as $detail)<div style="font-size:11px;color:#64748b;white-space:pre-wrap">{{ $detail }}</div>@endforeach
                        @if($visit['needs_confirmation'])<div style="font-size:11px;color:#92400e">{{ __('clinical.confirm_inferred') }}</div>@endif
                    </td><td>{{ $row['location'] }}</td><td>{{ $row['quantity'] }}@if(filled($row['jaw_quantities']))<div style="font-size:11px;color:#64748b">{{ $row['jaw_quantities'] }}</div>@endif</td></tr>
                @endforeach@endforeach</tbody>
            </table></div>
        </div>
    @endif
</div>
