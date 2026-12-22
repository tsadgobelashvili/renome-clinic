<?php

use App\Models\{User,Patient,Doctor,LabCase};
use App\Services\{ClinicalLaboratory,ClinicalRecordWriter};
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;
use Symfony\Component\Process\Process;

uses(RefreshDatabase::class);

test('laboratory Fill uses exact work shade and independent clinical edits never change laboratory sources', function () {
    $this->actingAs(User::factory()->create(['role'=>'owner']));
    $patient=Patient::create(['first_name'=>'Synthetic','last_name'=>'Patient']);
    $doctor=Doctor::create(['first_name'=>'Synthetic','last_name'=>'Doctor']);
    $case=LabCase::create(['patient_id'=>$patient->id,'doctor_id'=>$doctor->id,'source'=>'clinic','case_date'=>today(),'status'=>'open']);
    $works=[];
    foreach([['zircon','A1'],['pmma','BL1'],['zircon',null],['other','A2']] as [$material,$shade]) $works[]=$case->mainWorks()->create(['material'=>$material,'shade'=>$shade,'quantity'=>2]);
    $original=collect($works)->map(fn($w)=>$w->fresh()->getAttributes())->all();
    $jobs=app(ClinicalLaboratory::class)->discover(null,$patient->id);
    expect($jobs[$works[0]->id]['shade'])->toBe('A1')->and($jobs[$works[1]->id]['shade'])->toBe('BL1')->and($jobs[$works[2]->id]['shade'])->toBeNull();
    $dir=storage_path('framework/testing/clinical-lab-shade');File::ensureDirectoryExists($dir);
    File::put($dir.'/fixture.json',json_encode(['config'=>['patient'=>$patient->id,'doctor'=>null,'jawQuantities'=>true,'treatmentDate'=>today()->toDateString(),'today'=>today()->toDateString(),
        'jobs'=>array_map(fn($w)=>$jobs[$w->id],$works),'options'=>[],'labels'=>__('clinical')]],JSON_THROW_ON_ERROR));
    $process=new Process(['node',base_path('tests/Support/clinical-lab-shade.cjs'),$dir.'/fixture.json',$dir.'/rows.json'],base_path());$process->mustRun();
    $rows=json_decode(File::get($dir.'/rows.json'),true,flags:JSON_THROW_ON_ERROR);
    $writer=app(ClinicalRecordWriter::class);
    $record=$writer->save(['patient_id'=>$patient->id,'doctor_id'=>$doctor->id,'treatment_date'=>today()->toDateString(),'request_key'=>(string)Str::uuid(),'procedures'=>$rows]);
    expect($record->procedures[0]->details['shade'])->toBe('Manual A3')->and($record->procedures[1]->details['shade'])->toBe('BL1');
    $data=$writer->formData($record);$data['procedures'][0]['shade']='A2';$writer->save($data,$record->id);
    expect($record->fresh()->procedures[0]->details['shade'])->toBe('A2')
        ->and(collect($works)->map(fn($w)=>$w->fresh()->getAttributes())->all())->toBe($original);
});
