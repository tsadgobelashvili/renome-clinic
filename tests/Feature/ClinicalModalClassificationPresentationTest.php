<?php

use App\Models\{Patient, User};
use App\Services\ClinicalHistoryPresentation;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

test('detail and full history hide inferred export prerequisites while preserving real source warnings', function (string $language, bool $changed) {
    app()->setLocale($language);
    $this->actingAs(User::factory()->create(['role'=>'owner']));
    $patient = Patient::create(['first_name'=>'Synthetic','last_name'=>'Modal']);
    $raw = ['patient'=>$patient->full_name,'doctor'=>'Synthetic Doctor','date'=>'24.12.2026',
        'notes'=>null,'recommendations'=>null,'procedures'=>[[
            'label'=>__('clinical.endodontics'),'suggested_type'=>'root_canal','inferred'=>true,
            'source_changed'=>$changed,'direction'=>'therapy','lab_links'=>[],
            'details'=>['teeth'=>['21','22'],'quantity'=>2],
        ]]];
    $before = $raw;
    $clinical = app(ClinicalHistoryPresentation::class)->visit($raw,$language);
    $clinical['procedures'][0]['direction'] = __('clinical.directions.therapy');
    $html = view('filament.clinical.details', [
        'clinical'=>$clinical,'fullHistory'=>[$clinical],'historyPatient'=>$patient,
    ])->render();
    expect($html)->toContain(__('clinical.endodontics'), '21, 22', 'PDF')
        ->not->toContain(__('clinical.confirm_inferred'), '('.__('clinical.inferred').')');
    expect($clinical['needs_confirmation'])->toBeTrue()
        ->and($raw)->toBe($before)->and($raw['procedures'][0]['inferred'])->toBeTrue();
    if ($changed) {
        expect($html)->toContain(__('clinical.source_changed'));
    } else {
        expect($html)->not->toContain(__('clinical.source_changed'));
        expect($clinical['procedures'][0]['procedure'])->toBe(__('clinical.endodontics'));
    }
    $pdfVisit = app(ClinicalHistoryPresentation::class)->visit($raw,$language,true);
    expect($pdfVisit['procedures'][0]['provenance'])->toBe(__('clinical.derived_visit_provenance'));
})->with(['ka','en'])->with([false,true]);
