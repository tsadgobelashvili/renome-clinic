<span x-data="{ selected: $wire.$entangle('{{ $getStatePath() }}').live, ids: @js(array_map('strval',array_keys($getOptions()))) }">
    <x-filament::input.checkbox x-bind:checked="ids.length > 0 && ids.every(id => (selected || []).map(String).includes(id))" x-bind:indeterminate="(selected || []).length > 0 && !ids.every(id => selected.map(String).includes(id))" x-on:change="selected = $event.target.checked ? [...ids] : []" aria-label="ყველა ვიზიტის არჩევა" />
</span>
