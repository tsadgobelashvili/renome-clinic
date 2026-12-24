<?php

use App\Models\{User, Patient, PatientGroup, Doctor, Visit};
use App\Services\{ClinicalHistoryReader, ClinicalRecordExport, ClinicalTherapyProjection, ClinicalAccountManager};
use App\Support\ClinicalToothNumbers;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;

uses(RefreshDatabase::class);

test('unambiguous FDI notations normalize without admitting other numeric descriptions', function () {
    foreach (['21, 22, 23', '2.1 2.2 2.3', '2,1 2,2 2,3', '21 2.2 2,3'] as $text) {
        expect(ClinicalToothNumbers::parse($text))->toBe(['21','22','23']);
        $projection = app(ClinicalTherapyProjection::class)->describe((object)['name' => $text]);
        expect($projection['inferred'])->toBeTrue()->and($projection['type'])->toBe('root_canal');
    }
    foreach (['21', '2.1', '2,1'] as $text) expect(ClinicalToothNumbers::parse($text))->toBe(['21']);
    expect(ClinicalToothNumbers::parse('21 2.1 2,1'))->toBe(['21']);
    foreach (['2,1,2,2','2,10','21.00','2.10','21 GEL','price 21','99','39','2026','2','1,2,3','cleaning 21'] as $text) {
        expect(app(ClinicalTherapyProjection::class)->describe((object)['name' => $text])['inferred'])->toBeFalse();
    }
});

test('inferred visits export directly without confirmation or source mutation in both languages and paths', function (bool $partner, bool $restrictedUser) {
    $this->actingAs(User::factory()->create(['role' => 'owner']));
    $patient = Patient::create(['first_name' => 'Synthetic', 'last_name' => 'Endodontic',
        'first_name_latin'=>'David', 'last_name_latin'=>'Sharavi',
        'patient_group_id' => $partner ? PatientGroup::israelPartnerId() : PatientGroup::clinicId()]);
    $doctor = Doctor::create(['first_name' => 'Synthetic', 'last_name' => 'Therapist', 'is_active' => true, 'specialties' => ['therapy']]);
    $visit = Visit::create(['patient_id'=>$patient->id,'doctor_id'=>$doctor->id,'visit_date'=>$partner ? today()->subYears(3) : today(),
        'visit_type'=>'treatment','total_price'=>100,'currency'=>'GEL','treatment_notes'=>'2,1 2,2 2,3']);
    $original = $visit->fresh()->getRawOriginal();
    $reader = app(ClinicalHistoryReader::class);
    $entry = $reader->query($patient->id)->sole();
    if ($restrictedUser) {
        $restricted = app(ClinicalAccountManager::class)->save($doctor, ['enabled'=>true,'email'=>'endo@example.test','password'=>'Pass1234']);
        $this->actingAs($restricted)->withSession(['clinical_session_version'=>$restricted->clinicalAccess->session_version,
            'password_hash_web'=>$restricted->getAuthPassword()]);
    }
    if ($restrictedUser && !$partner) {
        $this->get(route('patients.clinical-record.pdf', [$patient,$entry->entry_key,'ka']))->assertNotFound();
        $this->get(route('patients.clinical-history.pdf', [$patient,'language'=>'ka']))->assertNotFound();
        return;
    }
    foreach (['ka','en'] as $language) {
        $response = $this->get(route('patients.clinical-record.pdf', [$patient,$entry->entry_key,$language]));
        expect($response->headers->get('Location'))->toBeNull();
        $response->assertOk()->assertHeader('Content-Type','application/pdf');
        $response->assertDownload('David Sharavi - History.pdf');
        expect($response->getContent())->toStartWith('%PDF-');
        $full = $this->get(route('patients.clinical-history.pdf', [$patient,'language'=>$language]));
        $full->assertOk()->assertHeader('Content-Type','application/pdf');
        $full->assertDownload('David Sharavi - History.pdf');
        expect($full->getContent())->toStartWith('%PDF-');
        $document = app(\App\Services\ClinicalHistoryExportService::class)->document($patient,['language'=>$language]);
        $row = $document['visits'][0]['procedures'][0];
        expect($row['provenance'])->toBe(__('clinical.derived_visit_provenance',[],$language))
            ->and($row['procedure'])->toBe(__('clinical.endodontics',[],$language))
            ->and($row['location'])->toBe('21, 22, 23')->and($row['quantity'])->toBe(3);
        $html = view('exports.clinical-history',[...$document,'logo'=>null,'fontFamily'=>'Segoe UI','clinic'=>['address'=>'Synthetic','telephone'=>'Synthetic']])->render();
        expect($html)->toContain(__('clinical.derived_visit_provenance',[],$language));
        expect(substr_count($html, 'data-clinical-source-note'))->toBe(1);
        preg_match_all('~<tbody>.*?</tbody>~s', $html, $bodies);
        expect(implode('', $bodies[0]))->not->toContain(__('clinical.derived_visit_provenance',[],$language));
        $document['filename_name'] = "../../David\r\nSharavi/\"";
        $safe = app(\App\Services\ClinicalHistoryExportService::class)->render($document);
        expect($safe->headers->get('Content-Disposition'))->toBe('attachment; filename="David Sharavi - History.pdf"');
    }
    expect($visit->fresh()->getRawOriginal())->toBe($original)
        ->and(\App\Models\ClinicalRecord::count())->toBe(0)
        ->and($reader->details($reader->query($patient->id)->sole())['procedures'][0]['inferred'])->toBeTrue();
})->with([false,true])->with([false,true]);
