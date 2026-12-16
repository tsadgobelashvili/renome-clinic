<div style="padding:12px 16px;max-width:1050px" x-data="{selected:$wire.$entangle('clinicalTooth').live,toggleTooth(tooth){this.selected = this.selected === tooth ? null : tooth}}">
    <div style="display:flex;align-items:center;justify-content:space-between;gap:12px;font-size:13px"><strong>{{ __('clinical.tooth_history') }}</strong><button type="button" x-on:click="selected = null" style="cursor:pointer;color:#168692">{{ __('clinical.complete_history') }}</button></div>
    <div style="overflow:auto;color:#334155">@include('filament.clinical.odontogram', ['filter' => true])</div>
    <style>.clinical-tooth:focus{outline:none}.clinical-tooth:focus .tooth-focus{stroke:#168692;stroke-width:2}</style>
    <p style="font-size:12px;color:#64748b">{{ __('clinical.history_tooth_hint') }} <strong x-show="selected" x-text="selected"></strong></p>
</div>
