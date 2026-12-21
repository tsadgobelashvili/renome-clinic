@if(auth()->user()?->isClinicalUser())
    <nav aria-label="{{ __('clinical.title') }}" data-clinical-workspace-navigation style="display:flex;gap:6px;align-items:center">
        @foreach([
            [\App\Filament\Pages\ClinicalHistory::getUrl(), __('clinical.histories_tab'), request()->routeIs('filament.admin.pages.clinical-history')],
            [\App\Filament\Resources\PartnerPatients\PartnerPatientResource::getUrl(), __('clinical.patients_tab'), request()->routeIs('filament.admin.resources.partner-patients.*') || request()->routeIs('filament.admin.resources.patients.*')],
        ] as [$url,$label,$active])
            <a href="{{ $url }}" @if($active) aria-current="page" @endif
               style="padding:9px 18px;border-radius:7px;font-size:14px;font-weight:600;border:1px solid #0f9f8f;{{ $active ? 'background:#0f9f8f;color:white' : 'color:#0f9f8f' }}">{{ $label }}</a>
        @endforeach
    </nav>
@endif
