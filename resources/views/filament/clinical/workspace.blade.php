@php($script = trim(file_get_contents(resource_path('views/filament/clinical/workspace.js'))))
<x-dynamic-component :component="$getFieldWrapperView()" :field="$field">
@php($workspaceErrors = collect($errors->getMessages())->reject(fn ($messages, $key) => preg_match('/^mountedActions\.\d+\.data\.(patient_id|doctor_id|treatment_date|procedures)$/', $key))->flatten()->unique())
@if($workspaceErrors->isNotEmpty())
    <ul role="alert" style="color:#b91c1c;font-size:13px;margin-bottom:8px">
        @foreach($workspaceErrors as $message)<li>{{ $message }}</li>@endforeach
    </ul>
@endif
<div class="clinical-workspace" wire:key="clinical-workspace-{{ $getStatePath() }}-{{ $workspaceConfig['patient'] }}-{{ $workspaceConfig['doctor'] }}-{{ md5(json_encode($workspaceConfig['jobs'])) }}-{{ $workspaceConfig['treatmentDate'] }}" x-data="{{ $script }}($wire.$entangle('{{ $getStatePath() }}'), @js($workspaceConfig), $wire.$entangle('{{ preg_replace('/procedures$/', 'clinical_procedure_draft', $getStatePath()) }}'), (doctor, work, draft) => { if ($wire.get('{{ preg_replace('/procedures$/', 'doctor_id', $getStatePath()) }}')) return; $wire.set('{{ preg_replace('/procedures$/', 'clinical_procedure_draft', $getStatePath()) }}', JSON.parse(JSON.stringify(draft)), false); $wire.set('{{ preg_replace('/procedures$/', 'lab_auto_work_id', $getStatePath()) }}', work, false); $wire.set('{{ preg_replace('/procedures$/', 'doctor_id', $getStatePath()) }}', doctor); }, (pending, draft) => { $wire.set('{{ preg_replace('/procedures$/', 'clinical_procedure_draft', $getStatePath()) }}', draft, false); $wire.set('{{ preg_replace('/procedures$/', 'clinical_draft_pending', $getStatePath()) }}', pending, false); })"
    x-init="$watch('dirty', value => $wire.set('{{ preg_replace('/procedures$/', 'clinical_draft_pending', $getStatePath()) }}', value, false)); $wire.set('{{ preg_replace('/procedures$/', 'clinical_draft_pending', $getStatePath()) }}', dirty, false)"
    x-on:beforeunload.window="if(rows.length || dirty) $event.preventDefault()"
    x-on:clinical-config.window="config = $event.detail">
    <style>
        .clinical-record-modal .fi-modal-header{display:none}.clinical-record-modal .fi-modal-heading{font-size:16px}
        .clinical-record-modal .fi-modal-content{padding:8px 18px}.clinical-record-modal .fi-modal-footer{padding:8px 18px}
        .clinical-record-modal .fi-sc{gap:10px}.clinical-record-modal .fi-modal-footer-actions .fi-btn{font-size:12px;padding:6px 12px;min-height:30px}
        .clinical-meta-row > .fi-sc{grid-template-columns:repeat(3,minmax(0,1fr))!important;gap:8px 12px!important;justify-content:start}
        .clinical-meta-row .fi-fo-field-label-content{font-size:12px}.clinical-meta-row .fi-input{font-size:13px;padding-block:5px}
        .clinical-meta-row .fi-input-wrp{min-height:32px}.clinical-meta-row .fi-sc-component{min-width:0}
        .clinical-workspace{--clinical-accent:#289eaa;font-size:12px;line-height:1.4;min-width:0}
        .clinical-workspace button,.clinical-workspace input,.clinical-workspace select,.clinical-workspace textarea{font:inherit}
        .clinical-workspace .cw-toolbar{display:flex;align-items:center;gap:6px;flex-wrap:wrap;margin:5px 0}
        .clinical-workspace button{width:auto;cursor:pointer;padding:4px 9px;border:1px solid #cbd5e1;border-radius:6px;background:transparent;white-space:normal}
        .clinical-workspace button:hover{background:#edf8f8}.clinical-workspace button.active,.clinical-workspace .cw-primary{background:var(--clinical-accent);color:white;border-color:var(--clinical-accent)}
        .clinical-workspace button:disabled{opacity:.45;cursor:default}.clinical-workspace .cw-directions{display:inline-flex;background:#f1f5f9;padding:2px;border-radius:7px;gap:2px}
        .clinical-workspace .cw-directions button{border:0;flex:1 1 0;min-width:100px}.clinical-workspace .cw-directions{min-width:315px}.clinical-workspace label{display:flex;flex-direction:column;gap:3px;font-size:11px;color:#475569}
        .clinical-workspace input:not([type=checkbox]),.clinical-workspace select,.clinical-workspace textarea{width:100%;min-width:0;height:30px;border:1px solid #cbd5e1;border-radius:6px;padding:3px 7px;background:transparent;color:inherit}
        .clinical-workspace .cw-grid{display:flex;align-items:flex-end;flex-wrap:wrap;gap:7px 10px;margin:6px 0}
        .clinical-workspace .cw-grid > label{width:175px;max-width:100%}.clinical-workspace .cw-grid > .cw-short{width:90px}.clinical-workspace .cw-grid > .cw-medium{width:230px}
        .clinical-workspace .cw-editor{border-top:1px solid #e2e8f0;padding:5px 0}.clinical-workspace .cw-table-wrap{overflow:auto;max-height:185px;border:1px solid #e2e8f0;border-radius:6px;margin:6px 0}
        .clinical-workspace table{width:100%;border-collapse:collapse;text-align:left;font-size:12px}.clinical-workspace th{font-weight:500;background:#f1f5f9;white-space:nowrap;position:sticky;top:0}
        .clinical-workspace td,.clinical-workspace th{padding:5px 8px;border-bottom:1px solid #e2e8f0;vertical-align:middle}
        .clinical-workspace td:last-child{white-space:normal}.clinical-workspace td button{padding:3px 7px;font-size:12px}
        .clinical-workspace .cw-muted{color:#64748b;font-size:11px}.clinical-workspace .cw-error{color:#b91c1c;margin:5px 0}
        .clinical-workspace .clinical-odontogram{overflow:auto;color:#334155}.clinical-tooth:focus{outline:none}.clinical-tooth:focus .tooth-focus{stroke:#168692;stroke-width:2}
        .clinical-workspace .cw-compact-select{width:220px;max-width:100%}.clinical-workspace .cw-check{display:flex;flex-direction:row;align-items:center;gap:5px;white-space:normal}
        .clinical-workspace .cw-row-actions{display:flex;gap:6px;padding-bottom:1px;margin-inline-start:auto}.clinical-workspace .cw-link-table{min-width:0;table-layout:fixed}.clinical-workspace .cw-link-table input{height:28px}
        .dark .clinical-workspace th,.dark .clinical-workspace .cw-directions{background:#18252e;color:#e2e8f0}
        @media(max-width:760px){.clinical-meta-row > .fi-sc{grid-template-columns:minmax(0,1fr) minmax(0,1fr)!important}.clinical-workspace .cw-grid > label{flex:1 1 140px}}
        @media(max-width:480px){.clinical-meta-row > .fi-sc{grid-template-columns:minmax(0,1fr)!important}.clinical-workspace .cw-grid > label{flex:1 1 100%}}
        .clinical-workspace .cw-procedure-table{table-layout:fixed;min-width:0}.clinical-workspace .cw-current-wrap{max-height:none}.clinical-workspace .cw-cell-fields{display:flex;flex-wrap:wrap;gap:4px}.clinical-workspace .cw-cell-fields>label{flex:1 1 90px;min-width:0}.clinical-workspace .cw-procedure-table .cw-row-actions{display:flex;flex-direction:column;gap:4px}.clinical-workspace .cw-procedure-table td{vertical-align:top}
        .clinical-workspace .cw-current-wrap td,.clinical-workspace .cw-current-wrap th{padding:4px 6px}.clinical-workspace .cw-current-wrap th{white-space:normal}.clinical-workspace .cw-current-wrap input,.clinical-workspace .cw-current-wrap select{height:28px}.clinical-workspace .cw-row-actions button{white-space:nowrap}.clinical-workspace .cw-row-actions{margin:0}.clinical-workspace .cw-cell-fields{gap:3px}.clinical-workspace .cw-cell-fields>label{flex-basis:75px}
        .clinical-workspace .cw-procedure-table td{overflow-wrap:anywhere}.clinical-workspace .cw-procedure-table th{white-space:normal}.clinical-workspace .cw-procedure-table td button{white-space:nowrap;padding:3px 5px}.clinical-workspace .cw-procedure-footer{flex-wrap:nowrap;gap:8px}.clinical-workspace .cw-procedure-table .cw-completed-actions{display:flex;flex-wrap:wrap;gap:3px}.clinical-workspace .cw-current-wrap label{font-size:10px}.clinical-workspace .cw-current-wrap td,.clinical-workspace .cw-current-wrap th{padding:3px 5px}
        .clinical-workspace .cw-current-wrap td{vertical-align:middle}.clinical-workspace .cw-current-wrap th{font-size:11px;padding:3px 4px}.clinical-workspace .cw-current-wrap input,.clinical-workspace .cw-current-wrap select{height:28px}.clinical-workspace .cw-procedure-footer{justify-content:space-between}.clinical-workspace .cw-procedure-footer .cw-row-actions{margin-inline-start:auto}
    </style>
    <div class="cw-editor" x-bind:key="config.patient">
        <div class="cw-toolbar"><div class="cw-directions" role="group" aria-label="{{ __('clinical.direction') }}">
            <template x-for="(label,key) in visibleDirections()" :key="key"><button type="button" x-text="label" :class="{active:draft.direction === key}" :aria-pressed="draft.direction === key" @click="changeDirection(key)"></button></template>
        </div></div>
        <div class="cw-toolbar" style="justify-content:space-between">
            <strong>{{ __('clinical.odontogram') }}</strong>
            <div class="cw-toolbar" style="margin:0">
                <button type="button" x-on:click="selectJaw('upper')">{{ __('clinical.jaws.upper') }}</button>
                <button type="button" x-on:click="selectJaw('lower')">{{ __('clinical.jaws.lower') }}</button>
                <button type="button" x-on:click="selectJaw('both')">{{ __('clinical.jaws.both') }}</button>
                <button type="button" x-on:click="selectJaw('clear')">{{ __('clinical.clear') }}</button>
            </div>
        </div>
        @include('filament.clinical.odontogram')
        <details x-show="draft.direction === 'orthopedics'" data-clinical-lab-suggestions :open="config.labExpanded || !!config.patient" @toggle="if($el.open !== config.labExpanded) { config.labExpanded=$el.open; $wire.set('mountedActions.0.data.lab_expanded', $el.open, false); }"><summary style="cursor:pointer;padding:5px 0">{{ __('clinical.lab_search') }}</summary>
            <div class="cw-toolbar">
                <input style="width:230px" aria-label="{{ __('clinical.lab_name_search') }}" placeholder="{{ __('clinical.lab_name_search') }}" wire:model.live.debounce.400ms="{{ preg_replace('/procedures$/', 'lab_search', $getStatePath()) }}">
                <button type="button" wire:click="$set('{{ preg_replace('/procedures$/', 'lab_page', $getStatePath()) }}', {{ max(1, (int)$workspaceConfig['labPage'] - 1) }})">‹</button>
                <span>{{ max(1,(int)$workspaceConfig['labPage']) }}</span>
                <button type="button" @disabled(count($workspaceConfig['jobs']) < 10) wire:click="$set('{{ preg_replace('/procedures$/', 'lab_page', $getStatePath()) }}', {{ max(1,(int)$workspaceConfig['labPage']) + 1 }})">›</button>
            </div>
            @if(!$errors->has('mountedActions.0.data.doctor_id'))<span class="cw-muted" x-show="!config.patient">{{ __('clinical.validation.patient') }}</span>@endif
            <div class="cw-table-wrap"><table><thead><tr><th>{{ __('clinical.patient') }}</th><th>{{ __('clinical.birth_date') }}</th><th>{{ __('clinical.doctor') }}</th><th>{{ __('clinical.date') }}</th><th>{{ __('clinical.lab_material') }}</th><th>{{ __('clinical.jaw') }}</th><th>{{ __('clinical.quantity') }}</th><th></th></tr></thead><tbody>
                <template x-for="job in config.jobs" :key="job.id"><tr><td x-text="job.patient_name"></td><td x-text="job.birth_date || '—'"></td><td x-text="job.doctor_name || '—'"></td><td x-text="job.case_date"></td><td x-text="job.material"></td><td x-text="job.jaw ? config.labels.jaws[job.jaw] || job.jaw : '—'"></td><td x-text="job.quantity"></td><td><button type="button" @click="selectJob(job)" :disabled="remaining(job) < 1 || draft.lab_links.some(l => Number(l.lab_main_work_id) === Number(job.id))" x-text="remaining(job) < 1 ? config.labels.fully_recorded : config.labels.prefill"></button></td></tr></template>
                <tr x-show="!config.jobs.length"><td colspan="8" class="cw-muted">{{ __('clinical.no_lab') }}</td></tr>
            </tbody></table></div>
            
        </details>
        <div x-show="draft.direction === 'therapy'" class="cw-muted">{{ __('clinical.reconcile_hint') }}</div>
        <label class="cw-check" x-show="draft.direction === 'therapy' && (draft.source_inferred || config.sources.some(s => Number(s.id) === Number(draft.source_visit_item_id) && s.inferred))"><input type="checkbox" x-model="draft.source_confirmed">{{ __('clinical.confirm_source') }}</label>
        <div x-show="isFixation() && draft.lab_links.length" class="cw-table-wrap">
            <table class="cw-link-table"><colgroup><col style="width:21%"><col style="width:21%"><col style="width:15%"><col style="width:12%"><col style="width:8%"><col style="width:19%"><col style="width:4%"></colgroup><thead><tr><th>{{ __('clinical.patient') }}</th><th>{{ __('clinical.doctor') }}</th><th>{{ __('clinical.material') }}</th><th>{{ __('clinical.jaw') }}</th><th>{{ __('clinical.quantity') }}</th><th>{{ __('clinical.notes') }}</th><th></th></tr></thead><tbody>
                <template x-for="(link,index) in draft.lab_links" :key="index"><tr>
                    <td x-text="link.patient_name || '—'" style="max-width:180px;overflow-wrap:anywhere"></td><td x-text="link.doctor_name || '—'" style="max-width:180px;overflow-wrap:anywhere"></td><td><input aria-label="{{ __('clinical.material') }}" x-model="link.material" maxlength="150"></td>
                    <td><select aria-label="{{ __('clinical.jaw') }}" x-model="link.jaw"><option value="">—</option><template x-for="(label,key) in config.labels.jaws"><option :value="key" x-show="key !== 'custom'" x-text="label"></option></template></select></td>
                    <td style="width:80px"><input aria-label="{{ __('clinical.quantity') }}" type="number" min="1" max="1000" x-model="link.quantity" @input="if(isCrown()) draft.quantity=draft.lab_links.reduce((n,l)=>n+Number(l.quantity||0),0)"></td>
                    <td><input aria-label="{{ __('clinical.notes') }}" x-model="link.notes" maxlength="5000"></td>
                    <td><button type="button" @click="draft.lab_links.splice(index,1)" aria-label="{{ __('clinical.remove') }}">×</button></td>
                </tr></template>
            </tbody></table>
        </div>
        <p x-show="error" x-text="error" role="alert" class="cw-error"></p>

    </div>
    <div class="cw-table-wrap cw-current-wrap"><table class="cw-procedure-table" data-clinical-current-procedure><colgroup><col style="width:12%"><col style="width:20%"><col x-show="draft.direction !== 'orthopedics' || draft.type === 'other'" style="width:20%"><col x-show="draft.direction === 'orthopedics'" style="width:12%"><col x-show="draft.direction === 'orthopedics'" style="width:14%"><col style="width:16%"><col x-show="needsLocation()" style="width:15%"><col x-show="usesJawQuantities()" style="width:10%"><col x-show="usesJawQuantities()" style="width:10%"><col style="width:10%"></colgroup>
        <thead><tr><th>{{ __('clinical.date') }}</th><th>{{ __('clinical.procedure') }}</th><th x-show="draft.direction !== 'orthopedics' || draft.type === 'other'" x-text="config.labels.material_details"></th><th x-show="draft.direction === 'orthopedics'">{{ __('clinical.shade') }}</th><th x-show="draft.direction === 'orthopedics'">{{ __('clinical.cement') }}</th><th>{{ __('clinical.teeth') }}</th><th x-show="needsLocation()">{{ __('clinical.jaw') }}</th><th x-show="usesJawQuantities()">{{ __('clinical.upper_quantity') }}</th><th x-show="usesJawQuantities()">{{ __('clinical.lower_quantity') }}</th><th x-text="usesJawQuantities() ? config.labels.total_quantity : config.labels.quantity"></th></tr></thead><tbody><tr>
        <td><input aria-label="{{ __('clinical.date') }}" type="text" placeholder="dd.mm.yyyy" :value="draft.date_entry ?? date(draft.treatment_date)" @input="setProcedureDate($event.target.value)"></td>
        <td><select x-model="draft.type" @change="procedureChanged()" aria-label="{{ __('clinical.procedure') }}"><option value="">{{ __('clinical.choose_procedure') }}</option><template x-for="(label,key) in availableProcedures()" :key="key"><option :value="key" x-text="label"></option></template></select></td>
        <td x-show="draft.direction !== 'orthopedics' || draft.type === 'other'"><div class="cw-cell-fields">            <template x-for="category in ['manufacturer','graft']" :key="category"><label x-show="category === 'manufacturer' ? draft.type === 'implantation' : ['sinus_lift','augmentation'].includes(draft.type)"><span x-text="config.labels[category]"></span><input type="text" x-model="draft[category+'_name']" @input="delete draft[category+'_id']" maxlength="300"></label></template>

            <label x-show="draft.type === 'other'">{{ __('clinical.description') }}<input x-model="draft.description" maxlength="1000"></label>
            <label x-show="draft.direction === 'therapy'">{{ __('clinical.catalog_reference') }}<select x-model="draft.catalog_treatment_case_id"><option value="">—</option><template x-for="item in config.catalog" :key="item.id"><option :value="item.id" x-text="item.name"></option></template></select></label>
            <label x-show="draft.direction === 'therapy'">{{ __('clinical.source_link') }}<select x-model="draft.source_visit_item_id" @change="sourceChanged()"><option value="">{{ __('clinical.independent_therapy') }}</option><template x-for="item in config.sources" :key="item.id"><option :value="item.id" x-text="item.label"></option></template></select></label>
</div></td>
        <td x-show="draft.direction === 'orthopedics'"><input aria-label="{{ __('clinical.shade') }}" x-model="draft.shade" maxlength="150"></td><td x-show="draft.direction === 'orthopedics'"><input aria-label="{{ __('clinical.cement') }}" x-model="draft.cement" maxlength="300"></td>
        <td><label><input aria-label="{{ __('clinical.teeth') }}" :value="draft.tooth_entry ?? draft.teeth.join(', ')" @input="enterTeeth($event.target.value)" :aria-invalid="!!draft.tooth_entry_invalid" placeholder="11, 12 / 1.1 1.2"></label></td><td x-show="needsLocation()"><label x-show="draft.type === 'sinus_lift'"><select aria-label="{{ __('clinical.side') }}" x-model="draft.side"><option value="">—</option><template x-for="(label,key) in config.labels.sides"><option :value="key" x-text="label"></option></template></select></label>
            <label x-show="draft.type === 'augmentation' || isDenture() || (draft.direction === 'orthopedics' && !isCrown() && !(isFixation() && draft.lab_links.length))"><select aria-label="{{ __('clinical.jaw') }}" x-model="draft.jaw" @change="jawQuantitiesChanged()"><option value="">—</option><template x-for="(label,key) in config.labels.jaws"><option :value="key" x-show="key !== 'custom' || draft.type === 'augmentation'" x-text="label"></option></template></select></label>
            <label x-show="draft.type === 'augmentation' && draft.jaw === 'custom'"><input aria-label="{{ __('clinical.location') }}" x-model="draft.location" maxlength="300"></label></td>
        <td x-show="usesJawQuantities()"><input aria-label="{{ __('clinical.upper_quantity') }}" type="number" min="1" step="1" max="1000" x-model="draft.upper_quantity" @input="jawQuantitiesChanged()"></td>
        <td x-show="usesJawQuantities()"><input aria-label="{{ __('clinical.lower_quantity') }}" type="number" min="1" step="1" max="1000" x-model="draft.lower_quantity" @input="jawQuantitiesChanged()"></td>
        <td>            <label class="cw-short" x-show="!usesJawQuantities() && !['denture','implant_denture','extraction','sinus_lift','augmentation','other','check'].includes(draft.type) && !(isFixation() && draft.lab_links.length)"><input aria-label="{{ __('clinical.quantity') }}" type="number" min="1" step="1" max="1000" x-model="draft.quantity" :disabled="draft.teeth.length && ['filling','restoration','root_canal'].includes(draft.type)" :placeholder="draft.teeth.length || ''"></label>
            <label class="cw-short" x-show="usesJawQuantities()"><input aria-label="{{ __('clinical.total_quantity') }}" type="number" min="1" step="1" :max="draft.type === 'implantation' ? 100 : 1000" x-model="draft.quantity" :readonly="hasJawQuantities()" @input="if(isCrown() && draft.lab_links.length === 1) draft.lab_links[0].quantity=draft.quantity"></label>
<span x-show="draft.type === 'extraction' || isDenture()" x-text="isDenture() ? (draft.quantity || '') : draft.teeth.length"></span></td>

        </tr></tbody></table></div>
    <div class="cw-toolbar cw-procedure-footer"><input aria-label="{{ __('clinical.notes') }}" placeholder="{{ __('clinical.notes') }}" x-model="draft.notes" maxlength="5000" style="flex:0 1 44%;min-width:0;width:44%;max-width:45%">            <div class="cw-row-actions">
                <button type="button" x-show="editing !== null" @click="if(!dirty || confirm(config.labels.discard_draft)) reset(draft.direction)">{{ __('clinical.cancel_edit') }}</button>
                <button type="button" class="cw-primary" @click="commit()" x-text="editing === null ? config.labels.add_procedure : config.labels.update_procedure"></button>
            </div>
</div>
    <div class="cw-toolbar" style="justify-content:space-between"><strong>{{ __('clinical.procedures_label') }} (<span x-text="rows.length"></span>)</strong><span class="cw-muted">{{ __('clinical.staged_hint') }}</span></div>
    <div class="cw-table-wrap"><table class="cw-procedure-table"><colgroup><col style="width:11%"><col style="width:12%"><col style="width:15%"><col style="width:23%"><col style="width:18%"><col style="width:11%"><col style="width:10%"></colgroup><thead><tr><th>{{ __('clinical.date') }}</th><th>{{ __('clinical.direction') }}</th><th>{{ __('clinical.procedure') }}</th><th>{{ __('clinical.material_details') }}</th><th>{{ __('clinical.teeth_location') }}</th><th>{{ __('clinical.quantity') }}</th><th></th></tr></thead><tbody>
        <template x-for="(row,index) in rows" :key="index"><tr><td x-text="date(row.treatment_date || config.treatmentDate)"></td><td x-text="config.directions[row.direction]"></td><td><span x-text="config.labels.procedures[row.type]"></span><template x-for="item in orthopedicDetails(row)" :key="item.label"><div class="cw-muted" x-text="item.label+': '+item.value"></div></template></td><td x-text="details(row)"></td><td x-text="location(row)"></td><td x-text="quantity(row)"></td><td><div class="cw-completed-actions"><button type="button" @click="edit(index)">{{ __('clinical.edit') }}</button> <button type="button" @click="remove(index)">{{ __('clinical.remove') }}</button></div></td></tr></template>
        <tr x-show="!rows.length"><td colspan="6" class="cw-muted">{{ __('clinical.no_procedures') }}</td></tr>
    </tbody></table></div>
</div>
</x-dynamic-component>
