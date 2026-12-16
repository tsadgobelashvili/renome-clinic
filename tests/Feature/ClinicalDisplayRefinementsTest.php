<?php

use App\Filament\Support\ClinicalRecordForm;
use App\Models\{Doctor, Employee, EmployeePosition, Patient, PatientGroup, User};
use App\Services\{ClinicalAccountManager, ClinicalHistoryExportService, ClinicalHistoryPresentation};
use Filament\Schemas\Components\Grid;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

function clinicalDisplayPatientSelect() {
    $grid = collect(ClinicalRecordForm::schema())->first(fn ($component) => $component instanceof Grid);
    return collect($grid->getDefaultChildComponents())->first(fn ($component) => $component->getName() === 'patient_id');
}

test('clinical patient search and selected labels share optional formatted birth date', function () {
    $this->actingAs(User::factory()->create(['role'=>'owner']));
    $dated = Patient::create(['first_name'=>'Display','last_name'=>'Dated','birth_date'=>'1980-03-07']);
    $undated = Patient::create(['first_name'=>'Display','last_name'=>'Undated']);
    $select = clinicalDisplayPatientSelect();
    $selected = (new ReflectionProperty($select, 'getOptionLabelUsing'))->getValue($select);
    $results = $select->getSearchResults('Display');
    expect($results[$dated->id])->toBe('Display Dated · 07.03.1980')
        ->and($results[$undated->id])->toBe('Display Undated')
        ->and($selected($dated->id))->toBe($results[$dated->id])
        ->and($selected($undated->id))->toBe($results[$undated->id]);
    expect($select->getSearchResults((string)$dated->patient_number))->toHaveKey($dated->id);
});

test('clinical patient labels retain Israeli scope for restricted staff', function (bool $assistant) {
    $this->actingAs(User::factory()->create(['role'=>'owner']));
    $clinic = Patient::create(['first_name'=>'Display','last_name'=>'Clinic','patient_group_id'=>PatientGroup::clinicId()]);
    $israel = Patient::create(['first_name'=>'Display','last_name'=>'Israeli','patient_group_id'=>PatientGroup::israelPartnerId(),'birth_date'=>'1990-12-21']);
    $person = $assistant ? Employee::create(['first_name'=>'Display','last_name'=>'Assistant','is_active'=>true,'position_id'=>EmployeePosition::firstOrCreate(['name'=>'assistant'],['is_active'=>true,'is_technician'=>false])->id]) : Doctor::create(['first_name'=>'Display','last_name'=>'Doctor','is_active'=>true]);
    $account = app(ClinicalAccountManager::class)->save($person,['email'=>'display@example.test','password'=>'SyntheticPassword42','enabled'=>true]);
    $this->actingAs($account);
    $select = clinicalDisplayPatientSelect();
    expect($select->getSearchResults('Display'))->toBe([$israel->id=>'Display Israeli · 21.12.1990']);
    $selected = (new ReflectionProperty($select, 'getOptionLabelUsing'))->getValue($select);
    expect($selected($clinic->id))->toBeNull();
})->with([false, true]);

test('clinical modal and PDFs show four columns and only populated procedure-specific materials', function (string $language) {
    app()->setLocale($language);
    $raw = ['patient'=>'Synthetic Patient','doctor'=>'Synthetic Doctor','date'=>'16.12.2026','notes'=>null,'recommendations'=>null,'translation_confirmed'=>true,'procedures'=>[]];
    foreach ([
        ['implantation',['manufacturer_name'=>'Exact System Alpha','quantity'=>2]],
        ['augmentation',['jaw'=>'upper','graft_name'=>'Exact Product Beta']],
        ['sinus_lift',['side'=>'right','graft_name'=>'Exact Product Gamma']],
        ['implantation',['quantity'=>1]],
        ['augmentation',['jaw'=>'lower']],
        ['check',['material'=>'Unrelated generic material','description'=>'Hidden generic description']],
    ] as [$type,$details]) $raw['procedures'][] = ['type'=>$type,'details'=>$details,'lab_links'=>[]];
    $visit = app(ClinicalHistoryPresentation::class)->visit($raw,$language);
    $system = __('clinical.manufacturer',[],$language).': Exact System Alpha';
    $bone = __('clinical.bone_graft_material',[],$language).': Exact Product Beta';
    expect($visit['procedures'][0]['display_details'])->toBe([$system])
        ->and($visit['procedures'][1]['display_details'])->toBe([$bone])
        ->and($visit['procedures'][3]['display_details'])->toBe([])
        ->and($visit['procedures'][4]['display_details'])->toBe([])
        ->and($visit['procedures'][5]['display_details'])->toBe([]);
    $modal = view('filament.clinical.details',['clinical'=>$visit])->render();
    expect(substr_count($modal,'<th>'))->toBe(4);
    $document = ['language'=>$language,'patient'=>['name'=>'Synthetic Patient','number'=>'000001','birth_date'=>'07.03.1980'],'visits'=>[$visit],'period'=>'all','labels'=>__('clinical',[],$language)];
    $html = view('exports.clinical-history',[...$document,'logo'=>null,'fontFamily'=>'DejaVu Sans','clinic'=>['address'=>'Synthetic Address','telephone'=>'Synthetic Telephone']])->render();
    foreach ([$modal,$html] as $rendered) {
        expect($rendered)->toContain($system,$bone,'Exact Product Gamma')
            ->not->toContain(__('clinical.material_details',[],$language),'Unrelated generic material','Hidden generic description','colspan="5"');
    }
    expect(substr_count($html,'<th'))->toBe(5); // four th cells plus thead
    $folder = storage_path('framework/testing/display-refinements');
    Illuminate\Support\Facades\File::ensureDirectoryExists($folder);
    file_put_contents($folder.'/clinical-'.$language.'.pdf', app(ClinicalHistoryExportService::class)->render($document)->getContent());
})->with(['ka','en']);
