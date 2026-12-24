<?php

use App\Models\{User, Patient, PatientGroup, Doctor};
use App\Services\{ClinicalAccountManager, ClinicalHistoryReader, ClinicalRecordWriter};
use App\Filament\Pages\ClinicalHistory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Symfony\Component\Process\Process;

uses(RefreshDatabase::class);

function contextPdfTextStreams(string $pdf): string
{
    preg_match_all('~stream\r?\n(.*?)\r?\nendstream~s', $pdf, $matches);
    $streams = implode("\n", array_map(fn ($stream) => @gzuncompress($stream) ?: $stream, $matches[1]));
    // PDF literal strings may contain binary UTF-16BE or octal escapes,
    // rather than hex strings. Decode those forms without touching the PDF.
    return preg_replace_callback('/\\\\([0-7]{1,3})/', fn ($m) => chr(octdec($m[1])), $streams);
}

test('bottom PDF links switch scope and back with matching actual bilingual PDF contents', function (bool $restricted) {
    $this->actingAs(User::factory()->create(['role'=>'owner']));
    $patient = Patient::create(['first_name'=>'Synthetic','last_name'=>'Scope','patient_group_id'=>PatientGroup::israelPartnerId()]);
    $doctor = Doctor::create(['first_name'=>'First','last_name'=>'Doctor','is_active'=>true]);
    $otherDoctor = Doctor::create(['first_name'=>'Other','last_name'=>'Doctor','is_active'=>true]);
    $writer = app(ClinicalRecordWriter::class);
    $opened = $writer->save(['patient_id'=>$patient->id,'doctor_id'=>$doctor->id,'treatment_date'=>'2020-01-02','request_key'=>(string)Str::uuid(),
        'notes'=>'OPENEDMARKER','procedures'=>[['direction'=>'surgery','type'=>'extraction','teeth'=>['11']]]]);
    $writer->save(['patient_id'=>$patient->id,'doctor_id'=>$otherDoctor->id,'treatment_date'=>'2023-01-02','request_key'=>(string)Str::uuid(),
        'notes'=>'ORTHOMARKER','procedures'=>[['direction'=>'orthopedics','type'=>'permanent_fixation','quantity'=>2,'jaw'=>'upper','material'=>'zircon']]]);
    $writer->save(['patient_id'=>$patient->id,'doctor_id'=>$otherDoctor->id,'treatment_date'=>today()->toDateString(),'request_key'=>(string)Str::uuid(),
        'notes'=>'THERAPYMARKER','procedures'=>[['direction'=>'therapy','type'=>'check']]]);
    if ($restricted) {
        $user = app(ClinicalAccountManager::class)->save($doctor,['enabled'=>true,'email'=>'scope@example.test','password'=>'Pass1234']);
        $this->actingAs($user)->withSession(['clinical_session_version'=>$user->clinicalAccess->session_version,'password_hash_web'=>$user->getAuthPassword()]);
    }
    $entry = app(ClinicalHistoryReader::class)->query($patient->id)->where('source','clinical')->where('source_id',$opened->id)->sole();
    $page = Livewire::test(ClinicalHistory::class)->mountTableAction('viewClinical',$entry);
    $actions = $page->instance()->getMountedAction()->getExtraModalFooterActions();
    foreach (['ka'=>'recordPdfKa','en'=>'recordPdfEn'] as $language=>$actionName) {
        $action = $actions[$actionName];
        $expression = $action->getExtraAttributes()['x-bind:href'];
        // Execute the actual Alpine destination expression against this modal's
        // reactive state, including the back transition. No global state is used.
        $process = new Process(['node','-e','
            const state={fullHistoryOpen:false};
            const Alpine={$data:()=>state};
            const $el={closest:(s)=>{if(s!==".clinical-details-modal")throw Error(s);return {querySelector:(s)=>{if(s!==".clinical-details")throw Error(s);return {};}}}};
            const resolve=new Function("Alpine","$el","return "+process.argv[1]);
            console.log(JSON.stringify([false,true,false].map(mode=>{state.fullHistoryOpen=mode;return resolve(Alpine,$el)})));
        ', $expression]);
        $process->mustRun();
        $urls = json_decode($process->getOutput(),true,flags:JSON_THROW_ON_ERROR);
        $single = route('patients.clinical-record.pdf',[$patient,$entry->entry_key,$language]);
        $full = route('patients.clinical-history.pdf',['patient'=>$patient,'language'=>$language,'period'=>'all']);
        expect($urls)->toBe([$single,$full,$single])->and($action->getUrl())->toBe($single);
        foreach ($urls as $mode=>$url) {
            $response = $this->get($url)->assertOk()->assertHeader('Content-Type','application/pdf')->assertDownload('Synthetic Scope - History.pdf');
            expect($response->getContent())->toStartWith('%PDF-');
            $streams = contextPdfTextStreams($response->getContent());
            foreach (['OPENEDMARKER','ORTHOMARKER','THERAPYMARKER'] as $marker) {
                $encoded = mb_convert_encoding($marker,'UTF-16BE','UTF-8');
                $present = str_contains($streams,$marker) || str_contains($streams,$encoded) || str_contains(strtoupper($streams),strtoupper(bin2hex($encoded)));
                expect($present)->toBe($mode===1 || $marker==='OPENEDMARKER');
            }
        }
    }
    $html = $page->instance()->getMountedAction()->getModalContent()->render();
    expect($html)->not->toContain('target="_blank"',__('clinical.confirm_inferred'),'('.__('clinical.inferred').')');
})->with([false,true]);
