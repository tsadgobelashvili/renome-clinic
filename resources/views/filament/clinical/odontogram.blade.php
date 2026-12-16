@php
    $upper = [18,17,16,15,14,13,12,11,21,22,23,24,25,26,27,28];
    $lower = [48,47,46,45,44,43,42,41,31,32,33,34,35,36,37,38];
    $filter = $filter ?? false;
@endphp
<div class="clinical-odontogram" aria-label="{{ __('clinical.odontogram') }}">
    <svg viewBox="0 0 1040 220" role="group" aria-label="{{ __('clinical.teeth') }}" style="width:100%;display:block;min-width:640px;max-width:900px;height:180px;margin:0 auto">
        <path d="M520 8V212" stroke="#cbd5e1" stroke-dasharray="3 4"/>
        @foreach([$upper, $lower] as $jawIndex => $jawTeeth)
            @foreach($jawTeeth as $index => $tooth)
                @php
                    $position = $tooth % 10;
                    $x = 16 + $index * 63 + ($index > 7 ? 10 : 0);
                    $y = $jawIndex === 0 ? 8 : 117;
                    $silhouette = match(true) {
                        $position >= 6 => 'M10 7 Q14 2 23 6 Q29 2 36 7 Q42 4 45 13 L44 34 Q42 40 40 43 L40 69 Q38 82 34 69 L29 47 L25 70 Q21 82 19 69 L17 45 L12 68 Q7 78 7 63 L8 38 Q3 28 5 16 Q5 10 10 7Z',
                        $position >= 4 => 'M12 8 Q24 1 35 8 Q42 15 39 30 L34 42 L31 68 Q27 81 24 67 L20 45 L15 69 Q10 78 11 63 L12 41 Q6 29 7 19 Q7 12 12 8Z',
                        $position === 3 => 'M22 3 Q35 8 36 21 L32 39 L28 68 Q24 83 21 67 L17 42 Q10 33 10 23 Q11 10 22 3Z',
                        default => 'M12 6 Q23 3 34 6 L35 23 Q34 34 30 41 L27 69 Q23 81 20 68 L17 41 Q12 34 11 23Z',
                    };
                @endphp
                <g transform="translate({{ $x }},{{ $y }})" role="button" tabindex="0" aria-label="{{ __('clinical.tooth') }} {{ $tooth }}"
                    x-bind:aria-pressed="{{ $filter ? "selected === '$tooth'" : "draft.teeth.includes('$tooth')" }}"
                    x-on:click.stop="toggleTooth('{{ $tooth }}')" x-on:keydown.enter.prevent.stop="toggleTooth('{{ $tooth }}')" x-on:keydown.space.prevent.stop="toggleTooth('{{ $tooth }}')"
                    class="clinical-tooth" style="cursor:pointer">
                    <title>{{ __('clinical.tooth') }} {{ $tooth }}</title>
                    <rect x="0" y="0" width="54" height="96" rx="7" fill="transparent" class="tooth-focus"/>
                    <g transform="{{ $jawIndex === 0 ? 'translate(49 79) rotate(180)' : 'translate(3 19)' }}">
                        <path d="{{ $silhouette }}" x-bind:fill="{{ $filter ? "selected === '$tooth'" : "draft.teeth.includes('$tooth')" }} ? '#b9eeeb' : '#f8fafc'" stroke="#708892" stroke-width="1.6"/>
                        <path d="M13 22 Q23 29 34 22 M23 12L23 31" fill="none" stroke="#b0c4cb" stroke-width="1"/>
                    </g>
                    <text x="26" y="{{ $jawIndex === 0 ? 95 : 12 }}" text-anchor="middle" font-size="13" font-weight="600" fill="currentColor">{{ $tooth }}</text>
                </g>
            @endforeach
        @endforeach
    </svg>
</div>
