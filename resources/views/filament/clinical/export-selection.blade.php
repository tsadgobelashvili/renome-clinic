<x-dynamic-component :component="$getFieldWrapperView()" :field="$field">
<div data-clinical-export-selection x-data="{ selected: $wire.$entangle('{{ $getStatePath() }}').live, keys: @js(array_column($rows,'key')) }">
<p style="font-size:12px;margin:6px 0">არჩეულია: <strong x-text="(selected || []).length"></strong> / {{ count($rows) }}</p>
<div style="max-height:360px;overflow:auto;border:1px solid #d8e2e6;border-radius:6px">
<table style="width:100%;text-align:left;border-collapse:collapse;font-size:12px"><thead style="position:sticky;top:0;background:#f1f7f7"><tr>
<th style="padding:8px"><x-filament::input.checkbox aria-label="ყველა ჩანაწერის არჩევა" x-bind:checked="keys.length > 0 && (selected || []).length === keys.length" x-bind:indeterminate="(selected || []).length > 0 && (selected || []).length < keys.length" x-on:change="selected = $event.target.checked ? [...keys] : []" /></th>
@foreach(['თარიღი','ექიმი','მიმართულება','ჩატარებული მკურნალობა'] as $label)<th style="padding:8px">{{ $label }}</th>@endforeach
</tr></thead><tbody>
@foreach($rows as $row)<tr style="border-top:1px solid #e2e8f0"><td style="padding:8px"><x-filament::input.checkbox :value="$row['key']" x-model="selected" :aria-label="'არჩევა — '.$row['date'].' — '.$row['doctor']" /></td>
@foreach(['date','doctor','direction','treatment'] as $key)<td style="padding:7px 8px">{{ $row[$key] }}</td>@endforeach</tr>@endforeach
</tbody></table></div></div>
</x-dynamic-component>
