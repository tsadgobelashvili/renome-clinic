<?php

use App\Models\{User,Doctor,Patient,PatientGroup,ClinicalRecord};
use App\Services\{ClinicalAccountManager,ClinicalRecordWriter};
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;

uses(RefreshDatabase::class);

test('restricted workspace lands on histories with bilingual active tabs account controls and no sidebar', function (string $locale) {
    $owner=User::factory()->create(['role'=>'owner']); $this->actingAs($owner);
    $doctor=Doctor::create(['first_name'=>'Synthetic','last_name'=>'Navigation','is_active'=>true]);
    $user=app(ClinicalAccountManager::class)->save($doctor,['enabled'=>true,'email'=>'navigation@example.test','password'=>'SyntheticPassword42']);
    $user->update(['locale'=>$locale]); $this->actingAs($user); app()->setLocale($locale);
    session()->put('url.intended','/finance');
    $response=app(\App\Http\Responses\LoginResponse::class)->toResponse(request());
    expect($response->getTargetUrl())->toBe(\App\Filament\Pages\ClinicalHistory::getUrl())
        ->and(session('url.intended'))->toBeNull()
        ->and(Filament::getCurrentOrDefaultPanel()->hasNavigation())->toBeFalse()
        ->and(Filament::getCurrentOrDefaultPanel()->hasTopbar())->toBeTrue();
    foreach (['/clinical-history'=>'Histories','/partner-patients'=>'Patients'] as $path=>$active) {
        $html=$this->get($path)->assertOk()->assertSee('data-clinical-workspace-navigation',false)
            ->assertSee(__('clinical.histories_tab'))->assertSee(__('clinical.patients_tab'))->assertSee('/logout',false)
            ->assertDontSee('<aside',false)->getContent();
        $dom=new DOMDocument; @$dom->loadHTML('<?xml encoding="UTF-8">'.$html);
        $xpath=new DOMXPath($dom);
        $links=$xpath->query('//nav[@data-clinical-workspace-navigation]/a[@aria-current="page"]');
        expect($links->length)->toBe(1)->and($links->item(0)->textContent)->toBe($active==='Histories' ? __('clinical.histories_tab') : __('clinical.patients_tab'));
    }
    expect(Filament::getCurrentOrDefaultPanel()->getHomeUrl())->toBe(\App\Filament\Pages\ClinicalHistory::getUrl());
})->with(['ka','en']);

test('restricted workspace retains patient and own record boundaries and creation', function () {
    $owner=User::factory()->create(['role'=>'owner']); $this->actingAs($owner);
    $doctor=Doctor::create(['first_name'=>'Synthetic','last_name'=>'Navigation','is_active'=>true]);
    $israel=Patient::create(['first_name'=>'Allowed','last_name'=>'Patient','patient_group_id'=>PatientGroup::israelPartnerId()]);
    $clinic=Patient::create(['first_name'=>'Hidden','last_name'=>'Patient','patient_group_id'=>PatientGroup::clinicId()]);
    $input=['patient_id'=>$israel->id,'doctor_id'=>$doctor->id,'treatment_date'=>today()->toDateString(),'request_key'=>(string)Str::uuid(),'procedures'=>[['direction'=>'therapy','type'=>'check']]];
    $other=app(ClinicalRecordWriter::class)->save($input);
    $user=app(ClinicalAccountManager::class)->save($doctor,['enabled'=>true,'email'=>'boundary-navigation@example.test','password'=>'SyntheticPassword42']);
    $this->actingAs($user); session()->put('clinical_session_version',$user->clinicalAccess->session_version);
    expect(Gate::allows('create',ClinicalRecord::class))->toBeTrue()->and(Gate::allows('update',$other))->toBeFalse()
        ->and(Gate::allows('view',$clinic))->toBeFalse()->and(Gate::allows('view',$israel))->toBeTrue();
    $own=app(ClinicalRecordWriter::class)->save([...$input,'notes'=>'Own record','request_key'=>(string)Str::uuid()]);
    expect(Gate::allows('update',$own))->toBeTrue()->and(Gate::allows('delete',$own))->toBeFalse();
    foreach (['/finance','/users','/employees'] as $path) $this->get($path)->assertForbidden();
    $this->get('/patients/'.$clinic->id)->assertNotFound();
});

test('owner keeps the existing sidebar account controls and workspace', function () {
    $this->actingAs(User::factory()->create(['role'=>'owner']));
    $panel=Filament::getCurrentOrDefaultPanel();
    expect($panel->hasNavigation())->toBeTrue()->and($panel->hasTopbar())->toBeFalse()
        ->and($panel->getUserMenuPosition())->toBe(\Filament\Enums\UserMenuPosition::Sidebar);
    $this->get('/clinical-history')->assertOk()->assertDontSee('data-clinical-workspace-navigation',false)->assertSee('fi-body-has-navigation',false);
});
